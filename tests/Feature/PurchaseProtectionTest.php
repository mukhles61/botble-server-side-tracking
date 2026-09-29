<?php

namespace BotbleServerSideTracking\Plugin\Tests\Feature;

use Botble\Base\Supports\BaseTestCase;
use Botble\Ecommerce\AdsTracking\GoogleTagManager;
use Botble\Ecommerce\Events\OrderPlacedEvent;
use Botble\Ecommerce\Models\Order;
use Botble\Payment\Models\Payment;
use BotbleServerSideTracking\Plugin\Http\Controllers\LogsController;
use BotbleServerSideTracking\Plugin\Http\Controllers\SettingsController;
use BotbleServerSideTracking\Plugin\LicenseManager\Support\LicenseSettingsKeys;
use BotbleServerSideTracking\Plugin\Listeners\SendPurchaseForFreeOrder;
use BotbleServerSideTracking\Plugin\Listeners\SendPurchaseOnInstantPayment;
use BotbleServerSideTracking\Plugin\Models\EventLog;
use BotbleServerSideTracking\Plugin\Models\TrackingPayload;
use BotbleServerSideTracking\Plugin\Services\PageEvents;
use BotbleServerSideTracking\Plugin\Services\PurchaseClaims;
use BotbleServerSideTracking\Plugin\Services\PurchaseEligibility;
use BotbleServerSideTracking\Plugin\Services\PurchaseSender;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Purchase Protection: a Purchase -- browser or server -- is NEVER sent before payment is confirmed.
 *
 * One decision (PurchaseEligibility) is asked by every path; these tests drive the real application to prove it: real success-page
 * renders through the HTTP kernel (browser), real Payment / Order saves that fire the plugin's observers and listeners (server), the real
 * PurchaseSender with Meta and GA4 faked at the HTTP layer, and the durable claims. Everything runs inside a database transaction that is
 * rolled back (a test may "confirm a payment" or "make an order free" without touching real data), settings are overridden in memory only,
 * and Http is faked, so nothing can reach Meta or GA4.
 */
#[RunTestsInSeparateProcesses]
class PurchaseProtectionTest extends BaseTestCase
{
    use DatabaseTransactions;

    protected array $jar = [];

    /** responses the faked Meta / GA4 endpoints hand out next (each call takes one); when empty they answer with success */
    protected array $metaResponses = [];

    protected array $ga4Responses = [];

    protected function activatePlugins(): void
    {
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->configure();

        Http::fake(function ($request) {
            if (str_contains($request->url(), 'graph.facebook.com')) {
                return array_shift($this->metaResponses) ?? Http::response(['events_received' => 1, 'messages' => [], 'fbtrace_id' => 'x'], 200);
            }

            return array_shift($this->ga4Responses) ?? Http::response('', 204);
        });
    }

    /* =============================================================== the mandatory payment rule */

    public function testAPendingPaymentSendsNothingOnEitherChannel(): void
    {
        $order = $this->order('pending');

        $this->assertDenied($order, 'payment_not_confirmed');
        $this->assertSame([], $this->pageEvents($this->success($order)), 'the success page hands out no Purchase');
        $this->assertFalse(app(PurchaseClaims::class)->browserClaimed($order), 'and the render did not use up the browser claim');

        $this->assertFalse(app(PurchaseSender::class)->send($order, 'payment_completed')['sent']);
        $this->assertSame(0, $this->httpCalls(), 'no request reached Meta or GA4');
    }

    public function testProcessingAndCompletedStatusTriggersCannotBypassAPendingPayment(): void
    {
        $this->configure([
            'purchase_on_payment_completed' => false, 'purchase_on_order_processing' => true, 'purchase_on_order_completed' => true,
            'browser_purchase_on_payment_completed' => false, 'browser_purchase_on_order_processing' => true, 'browser_purchase_on_order_completed' => true,
        ]);

        foreach (['processing', 'completed'] as $status) {
            $order = $this->order('pending', ['status' => $status]);

            $this->assertDenied($order, 'payment_not_confirmed');
            $this->assertSame([], $this->pageEvents($this->success($order)), "browser: pending payment + order {$status} + trigger on = no Purchase");
            $this->assertFalse(app(PurchaseSender::class)->send($order, 'order_' . $status)['sent'], "server: pending payment + order {$status} + trigger on = no Purchase");
        }

        $this->assertSame(0, $this->httpCalls());
    }

    public function testACompletedPaymentIsEligibleAccordingToEachChannelsOwnTriggers(): void
    {
        $order = $this->order('completed', ['status' => 'pending']);

        $this->assertAllowed($order, 'payment_completed');

        $this->configure(['purchase_on_payment_completed' => false, 'browser_purchase_on_payment_completed' => false]);
        $this->assertDenied($order, 'no_trigger_matches');

        $this->configure(['purchase_on_order_processing' => true, 'browser_purchase_on_order_processing' => true]);
        $this->assertDenied($order, 'no_trigger_matches', 'payment confirmed, but the order is not (yet) in a status the enabled trigger wants');

        $this->setOrder($order, ['status' => 'processing']);
        $this->assertAllowed($order, 'order_processing');

        $this->configure(['purchase_on_order_processing' => false, 'browser_purchase_on_order_processing' => false, 'purchase_on_order_completed' => true, 'browser_purchase_on_order_completed' => true]);
        $this->setOrder($order, ['status' => 'completed']);
        $this->assertAllowed($order, 'order_completed');

        // the channels have their own switches
        $this->configure(['browser_purchase_on_order_completed' => false]);
        $this->assertSame('order_completed', app(PurchaseEligibility::class)->decide($order, 'server')->reason);
        $this->assertSame('no_trigger_matches', app(PurchaseEligibility::class)->decide($order, 'browser')->reason);
    }

    public function testEveryDeniedStateBlocksAutomaticPurchaseEvenWithACompletedPayment(): void
    {
        foreach (['failed', 'canceled', 'refunded', 'refunding', 'fraud'] as $paymentStatus) {
            $this->assertDenied($this->order($paymentStatus), 'not_purchasable', "payment {$paymentStatus}");
        }

        foreach (['canceled', 'returned'] as $orderStatus) {
            $this->assertDenied($this->order('completed', ['status' => $orderStatus]), 'not_purchasable', "order {$orderStatus} with a completed payment");
        }
    }

    public function testFreeOrdersAreGovernedOnlyByTheirOwnPerChannelSwitch(): void
    {
        $order = $this->order('completed', ['amount' => 0]);

        $this->assertDenied($order, 'free_order_not_tracked', 'both switches off: a free order sends nothing, whatever its payment says');

        $this->configure(['purchase_track_free_orders' => true]);
        $this->assertSame('free_order', app(PurchaseEligibility::class)->decide($order, 'server')->reason);
        $this->assertSame('free_order_not_tracked', app(PurchaseEligibility::class)->decide($order, 'browser')->reason, 'only the configured channel');

        $this->configure(['purchase_track_free_orders' => false, 'browser_purchase_track_free_orders' => true]);
        $this->assertSame('free_order_not_tracked', app(PurchaseEligibility::class)->decide($order, 'server')->reason);
        $this->assertSame('free_order', app(PurchaseEligibility::class)->decide($order, 'browser')->reason);

        // a free order with no payment record at all is still a free order
        $this->setOrder($order, ['payment_id' => null]);
        $this->assertSame('free_order', app(PurchaseEligibility::class)->decide($order->refresh(), 'browser')->reason);

        // ...but the denied states still apply to it
        $this->setOrder($order, ['status' => 'canceled']);
        $this->assertSame('not_purchasable', app(PurchaseEligibility::class)->decide($order->refresh(), 'browser')->reason);
    }

    public function testTheFreeOrderListenerSendsOnlyWhenTheServerSwitchAllowsIt(): void
    {
        $order = $this->order('completed', ['amount' => 0]);

        app(SendPurchaseForFreeOrder::class)->handle(new OrderPlacedEvent($order));
        $this->assertSame(0, $this->httpCalls(), 'track-free off: nothing is sent');

        $this->configure(['purchase_track_free_orders' => true]);
        app(SendPurchaseForFreeOrder::class)->handle(new OrderPlacedEvent($order));

        $this->assertSame(1, $this->httpCalls('graph.facebook.com'));
        $this->assertSame(1, $this->httpCalls('google-analytics.com'));
    }

    /* ================================================================================== master switch, manual, license */

    public function testTheBrowserMasterSwitchAndThePluginAndLicenseStateApplyToTheirChannels(): void
    {
        $order = $this->order('completed');

        $this->configure(['disable_browser_purchase' => true]);
        $this->assertSame('browser_purchase_disabled', app(PurchaseEligibility::class)->decide($order, 'browser')->reason);
        $this->assertTrue(app(PurchaseEligibility::class)->decide($order, 'server')->allowed, 'Server-only Purchase switches off the browser copy only');
        $this->assertSame([], $this->pageEvents($this->success($order)));

        $this->configure(['disable_browser_purchase' => false]);
        setting()->set(LicenseSettingsKeys::isActive('botble-server-side-tracking'), false);
        $this->assertDenied($order, 'license_inactive');

        $this->configure(['enabled' => false]);
        $this->assertDenied($order, 'plugin_disabled');
    }

    /* ============================================================================ Browser Purchase ON / OFF */

    public function testBrowserPurchaseOnStillNeedsAConfirmedPayment(): void
    {
        $this->configure(['disable_browser_purchase' => false]);

        $decision = app(PurchaseEligibility::class)->decide($this->order('pending'), 'browser');
        $this->assertFalse($decision->allowed);
        $this->assertSame('payment_not_confirmed', $decision->reason);

        $decision = app(PurchaseEligibility::class)->decide($this->order('completed'), 'browser');
        $this->assertTrue($decision->allowed, $decision->reason);
        $this->assertSame('payment_completed', $decision->reason);
    }

    public function testBrowserPurchaseOffDeniesTheBrowserChannelWhateverThePaymentStateAndLeavesTheServerChannelUntouched(): void
    {
        $this->configure(['disable_browser_purchase' => true]);

        $pending = $this->order('pending');
        $paid = $this->order('completed');
        $eligibility = app(PurchaseEligibility::class);

        $this->assertSame('browser_purchase_disabled', $eligibility->decide($pending, 'browser')->reason);
        $this->assertSame('browser_purchase_disabled', $eligibility->decide($paid, 'browser')->reason);
        $this->assertSame('browser_purchase_disabled', $eligibility->decide($paid, 'browser', PurchaseEligibility::CONTEXT_RETRY)->reason, 'a retry / arm cannot get round the master switch either');

        $this->assertSame('payment_not_confirmed', $eligibility->decide($pending, 'server')->reason, 'the server decision is exactly what it was');
        $server = $eligibility->decide($paid, 'server');
        $this->assertTrue($server->allowed, $server->reason);
        $this->assertSame('payment_completed', $server->reason);
    }

    public function testBrowserPurchaseOffStillSendsServerMetaAndGa4AndNeverTouchesTheBrowserClaims(): void
    {
        $this->configure(['disable_browser_purchase' => true]);
        $order = $this->order('pending');

        $this->assertSame([], $this->pageEvents($this->success($order)), 'pending: nothing for the browser');

        $payment = Payment::query()->findOrFail($order->payment_id);
        $payment->status = 'completed';
        $payment->save();

        $this->assertSame(1, $this->httpCalls('graph.facebook.com'), 'server Meta Purchase at confirmation, unaffected');
        $this->assertSame(1, $this->httpCalls('google-analytics.com'), 'server GA4 Purchase at confirmation, unaffected');

        $html = $this->success($order);
        $this->assertSame([], $this->pageEvents($html), 'paid and eligible, but the browser switch is OFF: no descriptor, so no plugin push and no Meta tag');
        $this->assertStringNotContainsString('"event_name":"Purchase"', $html);

        $this->assertStringContainsString('Not armed', $this->arm($order), 'manual arming cannot bypass the switch');

        $payload = TrackingPayload::query()->where('order_id', $order->id)->first();
        $this->assertNull($payload->browser_purchase_at, 'no browser claim');
        $this->assertNull($payload->browser_purchase_armed_at, 'not armed');
        $this->assertNotNull($payload->meta_purchase_claimed_at, 'the server Meta claim is its own');
        $this->assertNotNull($payload->ga4_purchase_claimed_at, 'the server GA4 claim is its own');
        $this->assertFalse(app(PurchaseClaims::class)->browserClaimed($order));

        // a further trigger changes nothing: the server sends once, and still no browser claim appears
        app(PurchaseSender::class)->send($order->refresh(), PurchaseSender::TRIGGER_RETRY);
        $this->assertSame(1, $this->httpCalls('graph.facebook.com'));
        $this->assertSame(1, $this->httpCalls('google-analytics.com'));
        $this->assertNull(TrackingPayload::query()->where('order_id', $order->id)->value('browser_purchase_at'));
    }

    public function testTurningBrowserPurchaseOnAfterItWasOffGivesTheOneBrowserPurchaseOnce(): void
    {
        $this->configure(['disable_browser_purchase' => true]);
        $order = $this->order('completed');

        $this->assertSame([], $this->pageEvents($this->success($order)));
        $this->assertFalse(app(PurchaseClaims::class)->browserClaimed($order), 'the OFF render did not use the claim up');

        $this->configure(['disable_browser_purchase' => false]);
        $events = $this->pageEvents($this->success($order));

        $this->assertSame(['Purchase'], array_column($events, 'event_name'));
        $this->assertSame($order->code, $events[0]['event_id']);
        $this->assertTrue(app(PurchaseClaims::class)->browserClaimed($order));
        $this->assertSame([], $this->pageEvents($this->success($order)), 'reload');
    }

    public function testTheSettingsPageSavesThePositiveBrowserPurchaseSwitchAsTheStoredInverse(): void
    {
        $class = \BotbleServerSideTracking\Plugin\Support\TrackingSettings::class;
        $settings = app($class);

        $settings->save(['browser_purchase' => '1']);
        $this->assertFalse($settings->bool('disable_browser_purchase'), 'Browser Purchase ON = the stored disable flag is false');
        $this->assertTrue($settings->forForm()['browser_purchase']);

        $settings->save([]);
        $this->assertTrue($settings->bool('disable_browser_purchase'), 'Browser Purchase OFF (unchecked, absent) = the stored disable flag is true');
        $this->assertFalse($settings->forForm()['browser_purchase']);

        $this->assertTrue($class::DEFAULTS['disable_browser_purchase'], 'a fresh install has Browser Purchase OFF');
        $this->assertArrayNotHasKey('browser_purchase', $class::DEFAULTS, 'the positive switch is a view of the stored setting, not a second setting');
    }

    public function testServerManualOnlyBlocksAutomaticSendsAndStillAllowsARetryOfAPaidOrderOnly(): void
    {
        $paid = $this->order('completed');
        $this->configure(['purchase_manual_only' => true]);

        $this->assertSame('manual_only', app(PurchaseEligibility::class)->decide($paid, 'server')->reason);
        $this->assertFalse(app(PurchaseSender::class)->send($paid, 'payment_completed')['sent']);
        $this->assertSame(0, $this->httpCalls());

        $this->assertTrue(app(PurchaseSender::class)->send($paid, PurchaseSender::TRIGGER_RETRY)['sent'], 'a retry is the intended manual mechanism');

        $unpaid = $this->order('pending');
        $result = app(PurchaseSender::class)->send($unpaid, PurchaseSender::TRIGGER_RETRY);
        $this->assertFalse($result['sent'], 'a production retry can never turn an unpaid order into a Purchase');
        $this->assertSame('payment_not_confirmed', $result['decision']);
    }

    public function testBrowserManualOnlyNeedsAnArmedOrderAndArmingNeverBypassesPayment(): void
    {
        $this->configure(['browser_purchase_manual_only' => true]);
        $claims = app(PurchaseClaims::class);

        $paid = $this->order('completed');
        $this->assertSame('manual_only', app(PurchaseEligibility::class)->decide($paid, 'browser')->reason);
        $this->assertSame([], $this->pageEvents($this->success($paid)), 'automatic browser Purchase is blocked');

        // an unpaid order cannot be armed...
        $unpaid = $this->order('pending');
        $this->assertStringContainsString('Not armed', $this->arm($unpaid));
        $this->assertFalse($claims->armed($unpaid));

        // ...a paid one can, and then the next render hands out its one Purchase
        $this->assertStringContainsString('Armed', $this->arm($paid));
        $this->assertCount(1, $this->pageEvents($this->success($paid)));
        $this->assertSame([], $this->pageEvents($this->success($paid)), 'once');
        $this->assertStringContainsString('already had its one browser Purchase', $this->arm($paid));

        // an armed order whose payment is later reversed is not sent: the render re-checks everything
        $other = $this->order('completed');
        $claims->arm($other);
        $this->setPayment($other, 'pending');
        $this->assertSame([], $this->pageEvents($this->success($other)));
    }

    /* ==================================================================================== COD and instant payment */

    public function testCodBeforeAndAfterConfirmation(): void
    {
        $order = $this->order('pending');

        // order placed, payment pending, customer on the thank-you page
        $this->assertSame([], $this->pageEvents($this->success($order)));
        $this->assertSame(0, $this->httpCalls());

        // the admin confirms the payment (a real save: the plugin's PaymentObserver reacts)
        $payment = Payment::query()->findOrFail($order->payment_id);
        $payment->status = 'completed';
        $payment->save();

        $this->assertSame(1, $this->httpCalls('graph.facebook.com'), 'server Purchase to Meta at confirmation');
        $this->assertSame(1, $this->httpCalls('google-analytics.com'), 'server Purchase to GA4 at confirmation');
        $this->assertFalse(app(PurchaseClaims::class)->browserClaimed($order), 'no browser event is invented at confirmation');

        // the customer comes back later (a new session) to the order-success link
        $this->jar = [];
        $events = $this->pageEvents($this->success($order));

        $this->assertSame(['Purchase'], array_column($events, 'event_name'));
        $this->assertSame($order->code, $events[0]['event_id']);
        $this->assertArrayNotHasKey('push_datalayer', $events[0], 'the plugin\'s script is the only id-bearing pusher, in every session');
        $this->assertSame([], $this->pageEvents($this->success($order)), 'and only once');
    }

    public function testAnInstantlyPaidOrderSendsBothCopiesWithTheSameCanonicalId(): void
    {
        $order = $this->order('completed');

        app(SendPurchaseOnInstantPayment::class)->handle(new OrderPlacedEvent($order));
        $events = $this->pageEvents($this->success($order));

        $meta = $this->recordedBodies('graph.facebook.com')[0]['data'][0];
        $ga4 = $this->recordedBodies('google-analytics.com')[0]['events'][0]['params'];

        $this->assertSame(['Purchase'], array_column($events, 'event_name'));
        $this->assertSame($order->code, $events[0]['event_id'], 'browser event_id = the order code');
        $this->assertSame($order->code, $meta['event_id'], 'server Meta event_id = the same order code');
        $this->assertSame($order->code, $ga4['transaction_id'], 'GA4 transaction_id = the same order code');
        $this->assertSame('Purchase', $meta['event_name']);
        $this->assertEquals($events[0]['custom_data']['value'], $meta['custom_data']['value'], 'and the same value');
        $this->assertEquals(json_decode(json_encode($events[0]['custom_data']['contents']), true), json_decode(json_encode($meta['custom_data']['contents']), true));
    }

    public function testAPaymentThatConfirmsAfterTheRedirectStillProducesOnePurchasePerChannel(): void
    {
        $order = $this->order('pending');

        $this->assertSame([], $this->pageEvents($this->success($order)), 'first render: still pending');

        $payment = Payment::query()->findOrFail($order->payment_id);
        $payment->status = 'completed';
        $payment->save();

        $this->assertCount(1, $this->pageEvents($this->success($order)), 'the next render, now confirmed');
        $this->assertSame(1, $this->httpCalls('graph.facebook.com'));
    }

    public function testConfirmingThePaymentSendsAnOrderThatWasAlreadyMovedToProcessingWhilePending(): void
    {
        // processing is the only enabled server trigger; the admin moved the COD order to processing BEFORE the payment was confirmed
        $this->configure(['purchase_on_payment_completed' => false, 'purchase_on_order_processing' => true]);
        $order = $this->order('pending', ['status' => 'processing']);

        $this->assertSame(0, $this->httpCalls());

        $payment = Payment::query()->findOrFail($order->payment_id);
        $payment->status = 'completed';
        $payment->save();

        $this->assertSame(1, $this->httpCalls('graph.facebook.com'), 'payment confirmation re-evaluates: the order is sent now, not never');
    }

    /* ================================================================================== duplicates: browser */

    public function testReloadBackForwardAndACacheClearNeverRepeatTheBrowserPurchase(): void
    {
        $order = $this->order('completed');

        $this->assertCount(1, $this->pageEvents($this->success($order)));

        foreach (['reload', 'back', 'forward'] as $navigation) {
            $this->assertSame([], $this->pageEvents($this->success($order)), $navigation);
        }

        Cache::flush();
        $this->assertSame([], $this->pageEvents($this->success($order)), 'the claim is in the database: a cache clear cannot forget it');

        $this->jar = [];
        $this->assertSame([], $this->pageEvents($this->success($order)), 'nor can a new session');
    }

    public function testAnIneligibleRenderNeverUsesTheClaimAndNeverInheritsAnEarlierId(): void
    {
        $order = $this->order('pending');
        $this->visit('/');

        $gtm = app(GoogleTagManager::class);
        (new \ReflectionProperty($gtm, 'dataLayer'))->setValue($gtm, []);
        $gtm->purchase($order);
        preg_match('/dataLayer\.push\((\{.*?\})\);/s', $gtm->render(), $match);
        $push = json_decode($match[1] ?? '{}', true);

        foreach (['event_id', 'content_ids', 'contents', 'content_type', 'content_name', 'num_items', 'meta_value', 'order_id'] as $key) {
            $this->assertArrayHasKey($key, $push, "{$key} is blanked, not omitted (GTM would otherwise reuse the PageView's)");
            $this->assertSame('', $push[$key], $key);
        }

        $this->assertFalse(app(PurchaseClaims::class)->browserClaimed($order));
    }

    public function testCoresInlinePurchasePushNeverCarriesTheIdSoOnlyTheGuardedScriptPushCanRepeatNothing(): void
    {
        $order = $this->order('completed');

        // core pushes `purchase` inline in the session that placed the order; a history restore would re-run it, so the id never rides on it
        $this->visit('/');
        $pageEvents = app(PageEvents::class);
        $data = $pageEvents->enrichDataLayer(['transaction_id' => $order->code, 'value' => 1, 'items' => []], 'purchase');

        $this->assertSame('', $data['event_id'], 'core\'s push carries blank Meta keys, never the id');
        $this->assertSame('', $data['content_ids']);
        $this->assertSame($order->code, $data['transaction_id'], 'GA4\'s own keys are untouched');

        $descriptor = (new \ReflectionMethod($pageEvents, 'events'))->invoke($pageEvents)['Purchase'];
        $this->assertSame($order->code, $descriptor['event_id'], 'the descriptor for the script exists, and only the script pushes the id');

        // the same for a session without a core push: exactly one descriptor, handed to the script
        $other = $this->order('completed');
        $events = $this->pageEvents($this->success($other));
        $this->assertSame([$other->code], array_column($events, 'event_id'));
    }

    /* ================================================================================== duplicates: server */

    public function testWhenMetaSucceedsAndGa4FailsARetrySendsGa4Only(): void
    {
        $this->ga4Responses = [Http::response('', 500), Http::response('', 204)];
        $order = $this->order('completed');
        $sender = app(PurchaseSender::class);

        $first = $sender->send($order, 'payment_completed');

        $this->assertTrue($first['results']['meta']['success']);
        $this->assertFalse($first['results']['ga4']['success']);

        $second = $sender->send($order, PurchaseSender::TRIGGER_RETRY);

        $this->assertTrue($second['results']['meta']['duplicate'] ?? false, 'Meta already succeeded: nothing is resent');
        $this->assertTrue($second['results']['ga4']['success']);
        $this->assertSame(1, $this->httpCalls('graph.facebook.com'), 'Meta was called once in total');
        $this->assertSame(2, $this->httpCalls('google-analytics.com'), 'GA4 was tried twice');
        $this->assertSame('sent', TrackingPayload::query()->where('order_id', $order->id)->value('status'), 'complete only once every enabled destination succeeded');
    }

    public function testRepeatedAndConcurrentServerTriggersSendOncePerPlatform(): void
    {
        $this->configure(['purchase_on_order_processing' => true, 'purchase_on_order_completed' => true]);
        $order = $this->order('completed');
        $sender = app(PurchaseSender::class);

        foreach (['payment_completed', 'order_processing', 'order_completed', 'payment_completed', PurchaseSender::TRIGGER_RETRY] as $trigger) {
            $sender->send($order, $trigger);
        }

        $this->assertSame(1, $this->httpCalls('graph.facebook.com'), 'one Meta send however many triggers');
        $this->assertSame(1, $this->httpCalls('google-analytics.com'));
        $this->assertSame(1, EventLog::query()->where('platform', 'meta')->where('order_code', $order->code)->where('success', true)->where('duplicate_skipped', false)->count());
    }

    public function testASendAlreadyInProgressInAnotherProcessStandsDownAndAStaleClaimIsTakenOver(): void
    {
        $order = $this->order('completed');
        $claims = app(PurchaseClaims::class);

        // another process is mid-send to Meta: this one must not send to Meta too (GA4 is independent and still goes)
        $this->assertTrue($claims->claimDestination($order, 'meta'));
        $result = app(PurchaseSender::class)->send($order, 'payment_completed');

        $this->assertTrue($result['results']['meta']['in_progress']);
        $this->assertSame(0, $this->httpCalls('graph.facebook.com'));
        $this->assertSame(1, $this->httpCalls('google-analytics.com'));

        // that process died: its claim goes stale and the next attempt takes over
        TrackingPayload::query()->where('order_id', $order->id)->update(['meta_purchase_claimed_at' => now()->subSeconds(PurchaseClaims::STALE_SECONDS + 5)]);
        app(PurchaseSender::class)->send($order, PurchaseSender::TRIGGER_RETRY);

        $this->assertSame(1, $this->httpCalls('graph.facebook.com'));
    }

    public function testAFailedSendGivesItsClaimBackSoItCanBeRetried(): void
    {
        $this->metaResponses = [Http::response(['error' => 'x'], 500), Http::response(['events_received' => 1], 200)];
        $order = $this->order('completed');

        $this->assertFalse(app(PurchaseSender::class)->send($order, 'payment_completed')['results']['meta']['success']);
        $this->assertNull(TrackingPayload::query()->where('order_id', $order->id)->value('meta_purchase_claimed_at'), 'released');
        $this->assertTrue(app(PurchaseSender::class)->send($order, PurchaseSender::TRIGGER_RETRY)['results']['meta']['success']);
    }

    public function testASentPurchaseIsNeverSentAgainEvenWhenItsLogsAreDeletedAndItsClaimIsStale(): void
    {
        $this->configure(['purchase_on_order_processing' => true, 'purchase_on_order_completed' => true]);
        $order = $this->order('completed');
        $sender = app(PurchaseSender::class);

        $sender->send($order, 'payment_completed');

        $row = TrackingPayload::query()->where('order_id', $order->id)->first();
        $this->assertNotNull($row->meta_purchase_sent_at, 'Meta success is recorded durably on the claims row');
        $this->assertNotNull($row->ga4_purchase_sent_at, 'GA4 success is recorded durably on the claims row');

        // an admin clears the logs (Logs > Delete / Delete old logs) and the claims are long past STALE_SECONDS
        EventLog::query()->where('order_code', $order->code)->delete();
        TrackingPayload::query()->where('order_id', $order->id)->update([
            'meta_purchase_claimed_at' => now()->subDays(3),
            'ga4_purchase_claimed_at' => now()->subDays(3),
        ]);

        foreach (['payment_completed', 'order_processing', 'order_completed', PurchaseSender::TRIGGER_RETRY] as $trigger) {
            $result = $sender->send($order, $trigger);

            $this->assertTrue($result['results']['meta']['duplicate'] ?? false, $trigger . ': Meta is a logged duplicate, not a second send');
            $this->assertTrue($result['results']['ga4']['duplicate'] ?? false, $trigger . ': GA4 is a logged duplicate, not a second send');
        }

        $this->assertSame(1, $this->httpCalls('graph.facebook.com'), 'one Meta Purchase for the order, ever');
        $this->assertSame(1, $this->httpCalls('google-analytics.com'), 'one GA4 purchase for the order, ever');
        $this->assertFalse(app(PurchaseClaims::class)->claimDestination($order, 'meta'), 'a sent destination can never be claimed again');
    }

    public function testARepeatedCourierDeliveredConfirmationSendsNoSecondPurchase(): void
    {
        $order = $this->order('pending');
        $payment = Payment::query()->findOrFail($order->payment_id);

        // courier status Delivered -> the courier automation confirms the COD payment (a real save: PaymentObserver reacts)
        $payment->status = 'completed';
        $payment->save();

        $this->assertSame(1, $this->httpCalls('graph.facebook.com'));

        // later: logs cleared, then the courier re-syncs / re-sends Delivered and the payment is saved as completed again
        EventLog::query()->where('order_code', $order->code)->delete();
        TrackingPayload::query()->where('order_id', $order->id)->update(['meta_purchase_claimed_at' => now()->subHour(), 'ga4_purchase_claimed_at' => now()->subHour()]);

        foreach (['pending', 'completed', 'completed'] as $status) {
            $payment->refresh();
            $payment->status = $status;
            $payment->save();
        }

        $this->assertSame(1, $this->httpCalls('graph.facebook.com'), 'Delivered twice is still one Meta Purchase');
        $this->assertSame(1, $this->httpCalls('google-analytics.com'), 'and one GA4 purchase');
    }

    public function testAnOrderSentBeforeTheSentMarkerExistedIsProtectedFromTheFirstTimeItIsSeenAgain(): void
    {
        $order = $this->order('completed');
        $sender = app(PurchaseSender::class);

        $sender->send($order, 'payment_completed');

        // the state of an order sent by the previous version: a successful log, no sent marker
        TrackingPayload::query()->where('order_id', $order->id)->update(['meta_purchase_sent_at' => null, 'ga4_purchase_sent_at' => null]);

        $sender->send($order, 'payment_completed');
        $this->assertNotNull(TrackingPayload::query()->where('order_id', $order->id)->value('meta_purchase_sent_at'), 'the successful log is turned into the durable marker');

        EventLog::query()->where('order_code', $order->code)->delete();
        TrackingPayload::query()->where('order_id', $order->id)->update(['meta_purchase_claimed_at' => now()->subHour(), 'ga4_purchase_claimed_at' => now()->subHour()]);
        $sender->send($order, 'payment_completed');

        $this->assertSame(1, $this->httpCalls('graph.facebook.com'));
        $this->assertSame(1, $this->httpCalls('google-analytics.com'));
    }

    public function testAnOrderWithTwoClaimsRowsStillGetsExactlyOnePurchase(): void
    {
        $order = $this->order('completed');

        // what two racing first triggers on an order without a tracking row can leave behind (order_id is not unique)
        TrackingPayload::query()->where('order_id', $order->id)->delete();
        foreach ([1, 2] as $copy) {
            TrackingPayload::query()->create(['order_id' => $order->id, 'order_code' => $order->code, 'payload' => ['claim_only' => true], 'status' => 'pending']);
        }

        $sender = app(PurchaseSender::class);
        $sender->send($order, 'payment_completed');
        $sender->send($order, 'payment_completed');

        $this->assertSame(1, $this->httpCalls('graph.facebook.com'), 'sent, and only once (a claim no longer needs exactly one row)');
        $this->assertSame(1, $this->httpCalls('google-analytics.com'));
        $this->assertTrue(app(PurchaseClaims::class)->claimBrowser($order), 'the browser claim is still available once');
        $this->assertFalse(app(PurchaseClaims::class)->claimBrowser($order));
    }

    public function testAFailedSendNeverSetsTheSentMarker(): void
    {
        $this->metaResponses = [Http::response(['error' => 'x'], 500)];
        $order = $this->order('completed');

        app(PurchaseSender::class)->send($order, 'payment_completed');

        $this->assertNull(TrackingPayload::query()->where('order_id', $order->id)->value('meta_purchase_sent_at'), 'a failure stays retryable');
        $this->assertNotNull(TrackingPayload::query()->where('order_id', $order->id)->value('ga4_purchase_sent_at'), 'the other destination is independent');
    }

    /* ============================================================== the browser copy and Meta's deduplication window */

    public function testTheBrowserDedupWindowStillHoldsWhenTheServerPurchaseLogsWereDeleted(): void
    {
        $eligibility = app(PurchaseEligibility::class);
        $order = $this->order('completed');

        app(PurchaseClaims::class)->markSent($order, 'meta');
        TrackingPayload::query()->where('order_id', $order->id)->update(['meta_purchase_sent_at' => now()->subSeconds($eligibility->safeDedupWindowSeconds() + 600)]);
        EventLog::query()->where('order_code', $order->code)->delete();

        $this->assertSame('meta_dedup_window_elapsed', $eligibility->decide($order, 'browser')->reason, 'the durable marker, not a deletable log, dates the server Purchase');
    }

    public function testALateBrowserCopyIsNeverSentOnceMetaCouldNoLongerPairItWithTheServerPurchase(): void
    {
        $eligibility = app(PurchaseEligibility::class);
        $window = $eligibility->safeDedupWindowSeconds();

        $this->assertSame((PurchaseEligibility::META_DEDUP_WINDOW_HOURS - PurchaseEligibility::META_DEDUP_SAFETY_MARGIN_HOURS) * 3600, $window);
        $this->assertLessThan(PurchaseEligibility::META_DEDUP_WINDOW_HOURS * 3600, $window, 'a safety margin below the documented 48 hours');

        $order = $this->order('completed');
        $this->assertTrue($eligibility->decide($order, 'browser')->allowed, 'no server Purchase yet: nothing to double-count');

        $this->serverPurchaseLog($order, now()->subSeconds($window - 600));
        $this->assertTrue($eligibility->decide($order, 'browser')->allowed, 'inside the safe window: Meta pairs the two copies');

        EventLog::query()->where('order_code', $order->code)->delete();
        $this->serverPurchaseLog($order, now()->subSeconds($window + 600));
        $this->assertSame('meta_dedup_window_elapsed', $eligibility->decide($order, 'browser')->reason, 'outside it: a browser copy would be a second Purchase');
        $this->assertTrue($eligibility->decide($order, 'server')->allowed, 'the server channel is not affected by the browser window');
        $this->assertSame([], $this->pageEvents($this->success($order)));
    }

    /* ========================================================================== admin tools: test and retry */

    public function testTheTestPurchaseToolIsIsolatedFromProductionPurchases(): void
    {
        $order = $this->order('pending');
        $sender = app(PurchaseSender::class);

        $refused = $sender->sendTest($order);
        $this->assertFalse($refused['sent']);
        $this->assertSame(0, $this->httpCalls(), 'Test Mode off: nothing is sent, not even for a paid order');

        $this->configure(['meta_test_mode' => true, 'meta_test_event_code' => 'TEST99999']);
        $result = $sender->sendTest($order);
        $body = $this->recordedBodies('graph.facebook.com')[0];

        $this->assertTrue($result['sent']);
        $this->assertSame('test_' . $order->code, $body['data'][0]['event_id'], 'its own event id');
        $this->assertSame('TEST99999', $body['test_event_code'], 'filed under Meta Test Events');
        $this->assertSame(0, $this->httpCalls('google-analytics.com'), 'GA4 has no test mode: nothing is sent');
        $this->assertNull(EventLog::query()->where('event_id', 'test_' . $order->code)->value('order_code'), 'carries no order code');

        // ...and it neither counts as nor blocks the real Purchase, which is still refused while the payment is pending
        $this->assertFalse($sender->send($order, 'payment_completed')['sent']);
        $this->setPayment($order, 'completed');
        $this->assertTrue($sender->send($order, 'payment_completed')['sent']);
        $this->assertSame($order->code, $this->recordedBodies('graph.facebook.com')[1]['data'][0]['event_id']);
    }

    public function testRetryOnlyAcceptsFailedLogsAndNeverPromotesAnUnpaidOrder(): void
    {
        $paid = $this->order('completed');
        $ok = EventLog::query()->create(['event_name' => 'Purchase', 'event_id' => $paid->code, 'platform' => 'meta', 'order_id' => $paid->id, 'order_code' => $paid->code, 'success' => true]);
        $this->assertSame('Only failed Purchase logs can be retried.', $this->flash(fn () => app(LogsController::class)->retry($ok, app(PurchaseSender::class))));

        $unpaid = $this->order('pending');
        $failed = EventLog::query()->create(['event_name' => 'Purchase', 'event_id' => $unpaid->code, 'platform' => 'meta', 'order_id' => $unpaid->id, 'order_code' => $unpaid->code, 'success' => false]);
        $this->assertStringContainsString('Not retried', $this->flash(fn () => app(LogsController::class)->retry($failed, app(PurchaseSender::class))));
        $this->assertSame(0, $this->httpCalls());
    }

    /* ====================================================================== settings + declared surface */

    public function testEverySettingTheEligibilityReadsIsDeclaredAndTheDeadOneIsGone(): void
    {
        $defaults = (new \ReflectionClass(\BotbleServerSideTracking\Plugin\Support\TrackingSettings::class))->getConstant('DEFAULTS');

        foreach (['purchase_on_payment_completed', 'purchase_on_order_processing', 'purchase_on_order_completed', 'purchase_manual_only', 'purchase_track_free_orders', 'disable_browser_purchase',
            'browser_purchase_on_payment_completed', 'browser_purchase_on_order_processing', 'browser_purchase_on_order_completed', 'browser_purchase_manual_only', 'browser_purchase_track_free_orders'] as $key) {
            $this->assertArrayHasKey($key, $defaults, $key);
        }

        $this->assertTrue($defaults['browser_purchase_on_payment_completed'], 'payment completed is the browser default');
        $this->assertFalse($defaults['browser_purchase_on_order_processing']);
        $this->assertFalse($defaults['browser_purchase_on_order_completed']);
        $this->assertFalse($defaults['browser_purchase_manual_only']);
        $this->assertFalse($defaults['browser_purchase_track_free_orders']);
        $this->assertArrayNotHasKey('block_public_purchase', $defaults, 'dead setting removed; the 403 is unconditional');

        $view = (string) file_get_contents(dirname(__DIR__, 2) . '/resources/views/settings/index.blade.php');

        foreach (array_keys($defaults) as $key) {
            if (str_starts_with($key, 'browser_purchase_') || str_starts_with($key, 'purchase_')) {
                $this->assertStringContainsString("['{$key}',", $view, "{$key} is rendered on the settings page (an unrendered checkbox would be saved as OFF)");
            }
        }

        $this->assertSame(1, substr_count($view, "['browser_purchase',"), 'the master switch is rendered once, as the positive Browser Purchase switch');
        $this->assertStringNotContainsString("['disable_browser_purchase',", $view, 'the inverted control is gone: no duplicate master switch');
    }

    /* ==================================================================================== helpers */

    /**
     * Settings for this test, in memory only. Meta and GA4 are configured with dummy credentials and every request is faked.
     */
    protected function configure(array $overrides = []): void
    {
        setting()->set(LicenseSettingsKeys::isActive('botble-server-side-tracking'), true);

        $settings = $overrides + [
            'enabled' => true,
            'browser_inject_events' => true,
            'browser_add_event_id' => true,
            'browser_plugin_manage_meta' => false,
            'disable_browser_purchase' => false,
            'meta_enabled' => true, 'meta_pixel_id' => '111222333', 'meta_capi_token' => 'TOKEN', 'meta_test_mode' => false, 'meta_server_purchase' => true,
            'ga4_enabled' => true, 'ga4_measurement_id' => 'G-TEST', 'ga4_api_secret' => 'SECRET', 'ga4_send_purchase' => true,
        ];

        foreach ($settings as $key => $value) {
            setting()->set('botble_sst_' . $key, $value);
        }

        setting()->set(['ecommerce_google_tag_manager_enabled' => '1', 'google_tag_manager_type' => 'gtm', 'gtm_container_id' => 'GTM-TESTGENERIC']);
    }

    /**
     * A finished order (real, from the local database) put into the given payment / order state. The changes are plain query updates (no
     * model events, so no observer runs by accident) inside the test's transaction, which is rolled back.
     */
    protected function order(string $paymentStatus, array $order = []): Order
    {
        $template = Order::query()
            ->where('is_finished', true)->whereNotNull('token')->where('amount', '>', 0)->whereNotNull('payment_id')
            ->whereHas('address')->whereHas('products')
            ->latest('id')->first();

        if (! $template) {
            $this->markTestSkipped('No finished order with a payment, an address and lines to work with.');
        }

        // a fresh, isolated order on every call (its own payment, address and lines, no history); nothing is saved outside the transaction
        $payment = Payment::query()->findOrFail($template->payment_id)->replicate();
        $payment->status = $paymentStatus;
        $payment->charge_id = 'T' . bin2hex(random_bytes(6));
        $payment->saveQuietly();

        $copy = $template->replicate();
        $copy->code = '#T' . random_int(100000, 999999);
        $copy->token = bin2hex(random_bytes(16));
        $copy->payment_id = $payment->id;
        $copy->saveQuietly();

        foreach ($template->products as $line) {
            $lineCopy = $line->replicate();
            $lineCopy->order_id = $copy->id;
            $lineCopy->saveQuietly();
        }

        $address = $template->address->replicate();
        $address->order_id = $copy->id;
        $address->saveQuietly();

        DB::table('payments')->where('id', $payment->id)->update(['order_id' => $copy->id, 'status' => $paymentStatus]);

        if ($order) {
            DB::table('ec_orders')->where('id', $copy->id)->update($order);
        }

        return Order::query()->with(['products'])->findOrFail($copy->id);
    }

    protected function setPayment(Order $order, string $status): void
    {
        DB::table('payments')->where('id', $order->payment_id)->update(['status' => $status]);
    }

    protected function setOrder(Order $order, array $attributes): void
    {
        DB::table('ec_orders')->where('id', $order->id)->update($attributes);
        $order->refresh();
    }

    protected function assertAllowed(Order $order, string $serverAndBrowserReason): void
    {
        foreach (['server', 'browser'] as $channel) {
            $decision = app(PurchaseEligibility::class)->decide($order->refresh(), $channel);

            $this->assertTrue($decision->allowed, $channel . ': ' . $decision->reason);
            $this->assertSame($serverAndBrowserReason, $decision->reason, $channel);
        }
    }

    protected function assertDenied(Order $order, string $reason, string $message = ''): void
    {
        foreach (['server', 'browser'] as $channel) {
            $decision = app(PurchaseEligibility::class)->decide($order->refresh(), $channel);

            $this->assertFalse($decision->allowed, trim($channel . ' ' . $message));
            $this->assertSame($reason, $decision->reason, trim($channel . ' ' . $message));
        }
    }

    protected function serverPurchaseLog(Order $order, $at): void
    {
        $log = EventLog::query()->create(['event_name' => 'Purchase', 'event_id' => $order->code, 'platform' => 'meta', 'order_id' => $order->id, 'order_code' => $order->code, 'success' => true, 'duplicate_skipped' => false]);
        EventLog::query()->whereKey($log->getKey())->update(['created_at' => $at]);
    }

    protected function httpCalls(string $host = ''): int
    {
        return Http::recorded(fn ($request) => $host === '' || str_contains($request->url(), $host))->count();
    }

    /** @return array<int, array> the JSON bodies posted to a host, in order */
    protected function recordedBodies(string $host): array
    {
        return Http::recorded(fn ($request) => str_contains($request->url(), $host))->map(fn ($pair) => $pair[0]->data())->values()->all();
    }

    protected function visit(string $uri): string
    {
        return (string) app(Kernel::class)->handle(Request::create($uri, 'GET', [], $this->jar))->getContent();
    }

    protected function success(Order $order): string
    {
        return (string) app(Kernel::class)->handle(Request::create('/checkout/' . $order->token . '/success', 'GET', [], $this->jar))->getContent();
    }

    protected function pageEvents(string $html): array
    {
        preg_match('/var pageEvents = (\[.*?\]);/s', $html, $match);

        return (array) json_decode($match[1] ?? '[]', true);
    }

    protected function arm(Order $order): string
    {
        return $this->flash(fn () => app(SettingsController::class)->armBrowserPurchase(Request::create('/x', 'POST', ['order_code' => $order->code]), app(PurchaseEligibility::class), app(PurchaseClaims::class)));
    }

    /** the flash message a controller action left in the session (success or error) */
    protected function flash(callable $action): string
    {
        session()->forget(['error_msg', 'success_msg']);

        $response = $action();
        $session = $response->getSession();

        return (string) ($session->get('error_msg') ?? $session->get('success_msg'));
    }
}
