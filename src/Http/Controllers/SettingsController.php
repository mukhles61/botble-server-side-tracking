<?php

namespace BotbleServerSideTracking\Plugin\Http\Controllers;

use Botble\Base\Http\Controllers\BaseController;
use Botble\Ecommerce\Models\Order;
use BotbleServerSideTracking\Plugin\Services\BrowserEventService;
use BotbleServerSideTracking\Plugin\Services\PayloadBuilder;
use BotbleServerSideTracking\Plugin\Services\PurchaseClaims;
use BotbleServerSideTracking\Plugin\Services\PurchaseEligibility;
use BotbleServerSideTracking\Plugin\Services\PurchaseSender;
use BotbleServerSideTracking\Plugin\Services\MetaCapiClient;
use BotbleServerSideTracking\Plugin\Support\TrackingSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class SettingsController extends BaseController
{
    public function edit(TrackingSettings $settings)
    {
        page_title()->setTitle('Server Side Tracking Settings');

        return view('plugins/botble-server-side-tracking::settings.index', [
            'settings' => $settings->forForm(),
            'duplicateRisk' => (bool) setting('ecommerce_facebook_pixel_enabled') && (bool) setting('ecommerce_facebook_pixel_id'),
        ]);
    }

    public function update(Request $request, TrackingSettings $settings)
    {
        $settings->save($request->all());

        return back()->with('success_msg', 'Settings saved.');
    }

    /**
     * "Manual browser Purchase only": let the NEXT order-success page render of this order hand out its one browser Purchase. Arming is not
     * a way round Purchase Protection: it needs the same approval a retry needs (payment confirmed and not denied, browser switch on),
     * and the render checks it all again, so an unpaid order can never be armed into a real Purchase.
     */
    public function armBrowserPurchase(Request $request, PurchaseEligibility $eligibility, PurchaseClaims $claims)
    {
        $order = Order::query()->where('code', $request->input('order_code'))->orWhere('id', $request->input('order_code'))->first();

        if (! $order) {
            return back()->with('error_msg', 'Order was not found.');
        }

        $decision = $eligibility->decide($order, PurchaseEligibility::CHANNEL_BROWSER, PurchaseEligibility::CONTEXT_RETRY);

        if (! $decision->allowed) {
            return back()->with('error_msg', 'Not armed: ' . $decision->message());
        }

        if ($claims->browserClaimed($order)) {
            return back()->with('error_msg', 'Not armed: this order has already had its one browser Purchase.');
        }

        $claims->arm($order);

        return back()->with('success_msg', 'Armed: the next order-success page view of ' . $order->code . ' sends its browser Purchase once.');
    }

    public function test(Request $request, PayloadBuilder $builder, MetaCapiClient $meta, PurchaseSender $sender)
    {
        $event = (string) $request->input('event_name', 'PageView');

        if ($event === 'Purchase') {
            $order = Order::query()->where('code', $request->input('order_code'))->orWhere('id', $request->input('order_code'))->first();

            if (! $order) {
                return back()->with('error_msg', 'Order was not found for test purchase.');
            }

            $result = $sender->sendTest($order);

            return back()->with($result['sent'] ? 'success_msg' : 'error_msg', $result['sent'] ? 'Test Purchase sent to Meta Test Events (event_id test_' . $order->code . ').' : ($result['reason'] ?? 'The test Purchase was not accepted by Meta.'));
        }

        if (! in_array($event, BrowserEventService::ALLOWED_EVENTS, true)) {
            return back()->with('error_msg', 'Unsupported test event.');
        }

        $currency = get_application_currency();

        $payload = [
            'event_name' => $event,
            'event_time' => time(),
            'event_id' => 'test_' . Str::uuid(),
            'action_source' => 'website',
            'event_source_url' => url('/'),
            'user_data' => [
                'client_ip_address' => $request->ip(),
                'client_user_agent' => (string) $request->userAgent(),
            ],
            'custom_data' => [
                'content_type' => 'product',
                'content_ids' => ['test-product'],
                'contents' => [['id' => 'test-product', 'quantity' => 1]],
                'currency' => $currency?->title ?: 'BDT',
                'value' => 1,
            ],
        ];

        $response = $meta->send($payload);

        return back()->with('success_msg', 'Meta response: ' . json_encode([
            'event_id' => $payload['event_id'],
            'status' => $response['status'] ?? null,
            'body' => $response['body'] ?? null,
        ]));
    }
}
