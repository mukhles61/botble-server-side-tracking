<?php

namespace BotbleServerSideTracking\Plugin\Tests\Feature;

use Botble\Base\Supports\BaseTestCase;
use Botble\Ecommerce\AdsTracking\FacebookPixel;
use Botble\Ecommerce\AdsTracking\GoogleTagManager;
use Botble\Ecommerce\Models\Order;
use BotbleServerSideTracking\Plugin\LicenseManager\Support\LicenseSettingsKeys;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use BotbleServerSideTracking\Plugin\Models\EventLog;
use BotbleServerSideTracking\Plugin\Models\TrackingPayload;
use Botble\Payment\Models\Payment;
use Botble\Ecommerce\Models\Product;
use Botble\Ecommerce\Models\ProductCategory;
use BotbleServerSideTracking\Plugin\Services\MetaCapiClient;
use BotbleServerSideTracking\Plugin\Services\PageEvents;
use BotbleServerSideTracking\Plugin\Services\PayloadBuilder;
use BotbleServerSideTracking\Plugin\Support\TrackingSettings;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Browser + server pairing for the five Meta events: ONE event_id per user action, the same event_name on both halves.
 *
 * Everything runs through the real application (the HTTP kernel, real routes and views, real Botble hooks), one process per
 * test. Settings are overridden in memory only (setting()->set() without save()), the only write is the session/cache the
 * requests themselves create, and the HTTP client is faked, so nothing reaches Meta.
 */
#[RunTestsInSeparateProcesses]
class MetaDeduplicationTest extends BaseTestCase
{
    use DatabaseTransactions;

    /** cookie jar of the simulated browser: name => value exactly as the server issued it */
    protected array $jar = [];

    protected string $csrf = '';

    protected function activatePlugins(): void
    {
    }

    protected function setUp(): void
    {
        parent::setUp();

        setting()->set(LicenseSettingsKeys::isActive('botble-server-side-tracking'), true);

        setting()->set([
            'botble_sst_enabled' => true,
            'botble_sst_browser_inject_events' => true,
            'botble_sst_browser_add_event_id' => true,
            'botble_sst_browser_send_server_copy' => true,
            'botble_sst_browser_plugin_manage_meta' => false,
            'botble_sst_disable_browser_purchase' => false,
            'botble_sst_strip_native_meta_pixel' => false,
            'botble_sst_meta_enabled' => false,
            'ecommerce_google_tag_manager_enabled' => '1',
            'google_tag_manager_type' => 'gtm',
            'gtm_container_id' => 'GTM-TESTGENERIC',
        ]);
    }

    /* ------------------------------------------------------------------ ViewContent */

    public function testProductPageHasExactlyOneViewContentSharedWithTheDataLayer(): void
    {
        $product = $this->product();
        $html = $this->visit($product->url);

        $events = $this->pageEvents($html);
        $viewContent = array_values(array_filter($events, fn ($event) => $event['event_name'] === 'ViewContent'));

        $this->assertSame(1, count($viewContent), 'exactly one ViewContent descriptor');
        $this->assertSame([], array_filter($events, fn ($event) => in_array($event['event_name'], ['InitiateCheckout', 'Purchase'], true)));

        $push = $this->dataLayerEvent($html, 'view_item');

        $this->assertSame($viewContent[0]['event_id'], $push['event_id'], 'browser (dataLayer) id equals server (beacon) id');
        $this->assertSame([(string) $product->getKey()], $push['content_ids']);
        $this->assertSame([(string) $product->getKey()], $viewContent[0]['custom_data']['content_ids']);
        $this->assertSame(round((float) ($product->front_sale_price ?: $product->price), 2), (float) $viewContent[0]['custom_data']['value'], 'the price the customer sees');
        $this->assertSame((float) $viewContent[0]['custom_data']['value'], (float) $push['meta_value']);
        $this->assertSame((string) $product->name, $viewContent[0]['custom_data']['content_name']);
        $this->assertSame('product', $viewContent[0]['custom_data']['content_type']);
        $this->assertSame(1, substr_count($html, '"event":"view_item"'), 'core still renders exactly one view_item');
        $this->assertTrue(str_starts_with($viewContent[0]['event_id'], 'sst_ViewContent_'));
    }

    public function testReloadingAProductPageMakesANewViewContentEachTime(): void
    {
        $product = $this->product();

        $first = $this->pageEvents($this->visit($product->url));
        $second = $this->pageEvents($this->visit($product->url));

        $this->assertNotSame($first[0]['event_id'], $second[0]['event_id'], 'a reload is a new page view: never reuse an id');
    }

    public function testHomeListingCategorySearchAndCartNeverProduceViewContent(): void
    {
        $category = ProductCategory::query()->where('status', 'published')->first();
        $pages = ['/', '/products', '/cart', '/products?q=a'];

        if ($category) {
            $pages[] = parse_url($category->url, PHP_URL_PATH);
        }

        foreach ($pages as $page) {
            $html = $this->visit($page);

            $this->assertTrue(str_contains($html, 'botbleSstLoaded'), $page . ' carries the SST script');
            $this->assertSame([], $this->pageEvents($html), $page . ' must have no ViewContent / InitiateCheckout / Purchase');
            $this->assertSame(0, substr_count($html, '"event":"view_item"'), $page . ' has no view_item either');
        }
    }

    /* ------------------------------------------------------------- InitiateCheckout */

    public function testCheckoutHasExactlyOneInitiateCheckoutSharedWithBeginCheckout(): void
    {
        $product = $this->product();
        $checkoutUrl = $this->buyNow($product, 2);

        $html = $this->visit($checkoutUrl);
        $events = $this->pageEvents($html);

        $this->assertSame(['InitiateCheckout'], array_column($events, 'event_name'));

        $push = $this->dataLayerEvent($html, 'begin_checkout');

        $this->assertSame($events[0]['event_id'], $push['event_id'], 'browser id equals server id');
        $this->assertSame(1, substr_count($html, '"event":"begin_checkout"'));
        $this->assertSame([(string) $product->getKey()], $events[0]['custom_data']['content_ids'], 'numeric catalog ids, not SKUs');
        $this->assertSame($events[0]['custom_data']['contents'], $push['contents']);
        $this->assertSame(2, $events[0]['custom_data']['contents'][0]['quantity']);
        $this->assertSame(2, $events[0]['custom_data']['num_items']);
        $this->assertSame(
            round(array_sum(array_map(fn ($line) => $line['item_price'] * $line['quantity'], $events[0]['custom_data']['contents'])), 2),
            (float) $events[0]['custom_data']['value'],
            'value is the sum of the cart lines'
        );
        $this->assertSame((float) $events[0]['custom_data']['value'], (float) $push['meta_value']);
        $this->assertTrue($events[0]['server_copy']);
    }

    public function testRepeatedNavigationToTheSameCheckoutProducesOneInitiateCheckout(): void
    {
        $checkoutUrl = $this->buyNow($this->product(), 1);

        $first = $this->visit($checkoutUrl);
        $second = $this->visit($checkoutUrl);
        $third = $this->visit($checkoutUrl);

        $this->assertSame(1, count($this->pageEvents($first)));
        $this->assertSame([], $this->pageEvents($second), 'reload: no second InitiateCheckout');
        $this->assertSame([], $this->pageEvents($third));
        $this->assertSame(1, substr_count($second, '"event":"begin_checkout"'), 'core still pushes begin_checkout for GA4');
        $this->assertBlankMetaFields($this->dataLayerEvent($second, 'begin_checkout'), 'but without an id, so the GTM Meta tag cannot fire');
    }

    public function testChangingTheCartStartsANewCheckoutInitiation(): void
    {
        $product = $this->product();
        $checkoutUrl = $this->buyNow($product, 1);

        $first = $this->pageEvents($this->visit($checkoutUrl));
        $again = $this->buyNow($product, 1);
        $second = $this->pageEvents($this->visit($again));

        $this->assertSame(1, count($first));
        $this->assertSame(1, count($second), 'a different cart is a new initiation');
        $this->assertNotSame($first[0]['event_id'], $second[0]['event_id']);
    }

    public function testCheckoutWithoutGtmStillEmitsTheServerCopy(): void
    {
        setting()->set('ecommerce_google_tag_manager_enabled', '0');

        $html = $this->visit($this->buyNow($this->product(), 1));
        $events = $this->pageEvents($html);

        $this->assertSame(['InitiateCheckout'], array_column($events, 'event_name'), 'GTM-less installs keep their server event');
        $this->assertSame(0, substr_count($html, '"event":"begin_checkout"'));
    }

    /* --------------------------------------------------------------------- Purchase */

    public function testPurchaseUsesTheOrderCodeOnBothSidesWithIdenticalPayload(): void
    {
        $order = $this->order();
        $sender = app(PayloadBuilder::class)->fromOrder($order);

        $data = $this->purchasePush($order);
        $browser = $this->purchaseDescriptor($order);

        $this->assertSame((string) $order->code, $sender['meta']['event_id'], 'server event_id is the order code');
        $this->assertSame($sender['meta']['event_id'], $browser['event_id'], 'browser eventID === server event_id');
        $this->assertSame($order->code, $data['transaction_id'], 'transaction_id is the same order code');
        $this->assertSame($sender['ga4']['events'][0]['params']['transaction_id'], $data['transaction_id']);
        $this->assertSame((float) $sender['meta']['custom_data']['value'], (float) $browser['custom_data']['value'], 'browser and server Purchase value are identical');
        $this->assertSame($sender['meta']['custom_data']['currency'], $browser['custom_data']['currency']);
        $this->assertSame($sender['meta']['custom_data']['content_ids'], $browser['custom_data']['content_ids']);
        $this->assertSame(json_decode(json_encode($sender['meta']['custom_data']['contents']), true), json_decode(json_encode($browser['custom_data']['contents']), true), 'contents identical after the JSON round trip the browser sees');
        $this->assertSame($sender['meta']['custom_data']['order_id'], $browser['custom_data']['order_id']);
        $this->assertSame(round((float) $order->amount, 2), (float) $browser['custom_data']['value'], 'value is the order amount the customer is charged');
        $this->assertSame((float) $order->sub_total, (float) $data['value'], 'the GA4-facing value key is left exactly as core built it');
        $this->assertBlankMetaFields($data, 'core push is inline HTML a history restore would replay: the id rides on the storefront script push only');
    }

    public function testPurchaseIsHandedToTheBrowserExactlyOncePerOrder(): void
    {
        $order = $this->order();
        $this->resetBrowserClaim($order);

        $first = $this->visit('/checkout/' . $order->token . '/success');
        $reload = $this->visit('/checkout/' . $order->token . '/success');
        $this->resetBrowserClaim($order);

        $this->assertSame(['Purchase'], array_column($this->pageEvents($first), 'event_name'));
        $this->assertSame($order->code, $this->pageEvents($first)[0]['event_id']);
        $this->assertFalse($this->pageEvents($first)[0]['server_copy'], 'the server Purchase comes from the order observers, never the beacon');
        $this->assertSame([], $this->pageEvents($reload), 'reloading the thank-you page never repeats the browser Purchase');
        $this->assertSame(false, in_array('InitiateCheckout', array_column($this->pageEvents($first), 'event_name'), true), 'the thank-you page is not a checkout initiation');
    }

    public function testServerOnlyPurchaseSettingRestoresTheOldBehaviour(): void
    {
        setting()->set('botble_sst_disable_browser_purchase', true);

        $order = $this->order();
        $this->resetBrowserClaim($order);

        $this->assertSame([], $this->pageEvents($this->visit('/checkout/' . $order->token . '/success')));
        $this->assertBlankMetaFields($this->purchasePush($order), 'server-only Purchase: the push carries no id for GTM to send');
    }

    /**
     * GTM keeps a dataLayer key until something overwrites it, so a push that has no id of its own must BLANK the Meta keys
     * rather than omit them: an omitted event_id is read back as the last one any earlier push (PageView...) left behind.
     */
    protected function assertBlankMetaFields(array $push, string $message): void
    {
        foreach (['event_id', 'content_ids', 'contents', 'content_type', 'content_name', 'num_items', 'meta_value', 'order_id'] as $key) {
            $this->assertSame('', $push[$key] ?? '', $message . " ({$key})");
            $this->assertArrayHasKey($key, $push, $message . " ({$key} must be present and blank, not omitted)");
        }
    }

    /* ---------------------------------------------------- server payload + attribution */

    public function testServerPayloadCarriesTheBrowserEventIdAndEveryRequiredField(): void
    {
        $request = $this->browserEventRequest('AddToCart', 'sst_AddToCart_1700000000000_abcd1234', [
            'content_ids' => ['16'],
            'content_type' => 'product',
            'contents' => [['id' => '16', 'quantity' => 3]],
            'currency' => 'BDT',
            'value' => 1020,
        ], ['_fbp' => 'fb.1.1700000000000.123456789', '_fbc' => 'fb.1.1700000000000.IwAR_abc']);

        $event = app(PayloadBuilder::class)->browserEvent($request);

        $this->assertSame('AddToCart', $event['event_name']);
        $this->assertSame('sst_AddToCart_1700000000000_abcd1234', $event['event_id']);
        $this->assertSame('website', $event['action_source']);
        $this->assertSame('https://shop.test/products/a', $event['event_source_url']);
        $this->assertTrue(is_int($event['event_time']) && $event['event_time'] > 1700000000);
        $this->assertSame('fb.1.1700000000000.123456789', $event['user_data']['fbp']);
        $this->assertSame('fb.1.1700000000000.IwAR_abc', $event['user_data']['fbc']);
        $this->assertSame('203.0.113.9', $event['user_data']['client_ip_address']);
        $this->assertSame('SST-Test-Agent', $event['user_data']['client_user_agent']);
        $this->assertSame(['16'], $event['custom_data']['content_ids']);
        $this->assertSame(1020, $event['custom_data']['value']);
        $this->assertSame('BDT', $event['custom_data']['currency']);
        $this->assertSame([['id' => '16', 'quantity' => 3]], $event['custom_data']['contents']);
    }

    public function testTheOutgoingCapiRequestContainsTheSameEventIdAndName(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1], 200)]);
        setting()->set(['botble_sst_meta_pixel_id' => '111222333', 'botble_sst_meta_capi_token' => 'TOKEN', 'botble_sst_meta_test_mode' => false]);

        $event = app(PayloadBuilder::class)->browserEvent($this->browserEventRequest('PageView', 'sst_PageView_1700000000000_zzzz9999', [], []));
        app(MetaCapiClient::class)->send($event);

        $recorded = Http::recorded();

        $this->assertSame(1, count($recorded));

        $request = $recorded[0][0];
        $sent = $request->data()['data'][0];

        $this->assertTrue(str_contains($request->url(), '/111222333/events'));
        $this->assertSame('PageView', $sent['event_name']);
        $this->assertSame('sst_PageView_1700000000000_zzzz9999', $sent['event_id']);
        $this->assertSame('website', $sent['action_source']);
    }

    public function testCookiesSetByMetaJavaScriptReachTheControllerDespiteCookieEncryption(): void
    {
        $request = Request::create('/x', 'POST', [], ['_fbp' => 'fb.1.1700000000000.123456789', '_fbc' => 'fb.1.1700000000000.IwAR_abc', '_ga' => 'GA1.1.111.222']);
        $seen = [];

        app(EncryptCookies::class)->handle($request, function ($request) use (&$seen) {
            $seen = ['_fbp' => $request->cookie('_fbp'), '_fbc' => $request->cookie('_fbc'), '_ga' => $request->cookie('_ga')];

            return response('ok');
        });

        $this->assertSame(['_fbp' => 'fb.1.1700000000000.123456789', '_fbc' => 'fb.1.1700000000000.IwAR_abc', '_ga' => 'GA1.1.111.222'], $seen);
    }

    public function testBodyValuesAreTheFallbackAndMalformedValuesAreDropped(): void
    {
        $builder = app(PayloadBuilder::class);

        $body = $builder->browserEvent($this->browserEventRequest('PageView', 'sst_PageView_1_a', [], [], ['fbp' => 'fb.1.1700000000000.555', 'fbc' => 'fb.1.1700000000000.IwAR_z']));
        $this->assertSame('fb.1.1700000000000.555', $body['user_data']['fbp']);
        $this->assertSame('fb.1.1700000000000.IwAR_z', $body['user_data']['fbc']);

        $junk = $builder->browserEvent($this->browserEventRequest('PageView', 'sst_PageView_1_a', [], [], ['fbp' => '<script>x</script>', 'fbc' => 'nope']));
        $this->assertSame(false, array_key_exists('fbp', $junk['user_data']));
        $this->assertSame(false, array_key_exists('fbc', $junk['user_data']));
    }

    public function testCookiesAbsentProducesNoAttributionAndNoError(): void
    {
        $event = app(PayloadBuilder::class)->browserEvent($this->browserEventRequest('PageView', 'sst_PageView_1_a', [], []));

        $this->assertSame(false, array_key_exists('fbp', $event['user_data']));
        $this->assertSame(false, array_key_exists('fbc', $event['user_data']));
        $this->assertSame('sst_PageView_1_a', $event['event_id']);
    }

    public function testFbcIsDerivedFromTheLandingUrlOnlyWhenAnFbclidIsPresent(): void
    {
        $builder = app(PayloadBuilder::class);

        $with = $builder->browserEvent($this->browserEventRequest('PageView', 'sst_PageView_1_a', [], [], ['source_url' => 'https://shop.test/?fbclid=IwAR_click-1']));
        $without = $builder->browserEvent($this->browserEventRequest('PageView', 'sst_PageView_1_a', [], [], ['source_url' => 'https://shop.test/?utm=x']));

        $this->assertTrue((bool) preg_match('/^fb\.1\.\d{13}\.IwAR_click-1$/', $with['user_data']['fbc']));
        $this->assertSame(false, array_key_exists('fbc', $without['user_data']));
    }

    /* ---------------------------------------------- native pixel + GA4 + generic code */

    public function testNativePixelHeadCodeIsRemovedOnlyWhenGtmIsDeclaredTheBrowserOwner(): void
    {
        setting()->set(['ecommerce_facebook_pixel_id' => '555666777888999']);

        $kept = $this->visit('/');
        $this->assertSame(1, substr_count($kept, "fbq('init', 555666777888999)"), 'off (default): the native pixel is untouched');

        setting()->set('botble_sst_strip_native_meta_pixel', true);

        $stripped = $this->visit('/');
        $this->assertSame(0, substr_count($stripped, "fbq('init'"), 'on: no native fbq init');
        $this->assertSame(0, substr_count($stripped, '<!-- Meta Pixel Code -->'));
        $this->assertSame(substr_count($kept, 'gtm.start'), substr_count($stripped, 'gtm.start'), 'the GTM loader is untouched');

        $checkout = $this->visit($this->buyNow($this->product(), 1));
        $this->assertSame(0, substr_count($checkout, "fbq('init'"), 'and on the checkout layout too');
    }

    public function testAnAdministratorsOwnPixelSnippetIsNeverTouched(): void
    {
        setting()->set(['ecommerce_facebook_pixel_id' => '555666777888999', 'botble_sst_strip_native_meta_pixel' => true]);

        $own = "<!-- Meta Pixel Code --><script>fbq('init', '999');</script><!-- End Meta Pixel Code -->";
        $result = app(\BotbleServerSideTracking\Plugin\Services\NativeMetaPixelSuppressor::class)->stripHeader('<head>' . $own . '</head>');

        $this->assertSame('<head>' . $own . '</head>', $result);
    }

    public function testNativeFooterEventsAreRemovedWithTheHeadCodeWhenTheNativePixelIsOn(): void
    {
        setting()->set(['ecommerce_facebook_pixel_id' => '555666777888999', 'ecommerce_facebook_pixel_enabled' => '1', 'botble_sst_strip_native_meta_pixel' => true]);

        $pixel = new FacebookPixel();
        app()->instance(FacebookPixel::class, $pixel);
        $pixel->checkout([], 10.0);
        $native = $pixel->render();

        $this->assertTrue(str_contains($native, "fbq('track', 'InitiateCheckout'"));

        $html = app(\BotbleServerSideTracking\Plugin\Services\NativeMetaPixelSuppressor::class)->stripFooter('A' . $native . 'B');

        $this->assertSame('AB', $html, 'exactly the native output is removed, nothing else');
    }

    public function testTheAddToCartResponseCarriesTheCatalogIdEveryOtherEventUses(): void
    {
        $variation = Product::query()
            ->where('is_variation', 1)
            ->where('price', '>', 0)
            ->where(fn ($query) => $query->where('with_storehouse_management', 0)->orWhere('quantity', '>', 5))
            ->get()
            ->first(fn (Product $product) => $product->original_product && $product->original_product->getKey() !== $product->getKey()
                && $product->original_product->status == 'published');

        if (! $variation) {
            $this->markTestSkipped('No purchasable product variation to add.');
        }

        $this->visit('/');

        $response = $this->send('POST', '/cart/add-to-cart', ['id' => $variation->getKey(), 'qty' => 2], [
            'X-CSRF-TOKEN' => $this->csrf,
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'application/json',
        ]);
        $json = json_decode($response->getContent(), true);

        if (! empty($json['error'])) {
            $this->markTestSkipped('The add was refused: ' . ($json['message'] ?? ''));
        }

        $parentId = (string) $variation->original_product->getKey();
        $catalog = app(PayloadBuilder::class)->catalogIds([$variation->getKey()]);

        $this->assertSame($parentId, $json['data']['extra_data']['sst_catalog_id'] ?? null, 'AddToCart content_ids = the parent catalog id, not the variation id');
        $this->assertSame($catalog[(string) $variation->getKey()], $json['data']['extra_data']['sst_catalog_id'], 'the same mapping InitiateCheckout and Purchase use');
        $this->assertSame(2, (int) $json['data']['extra_data']['quantity'], 'the quantity correction is unchanged');
    }

    public function testWhenGtmOwnsTheBrowserPixelThePluginNeverLoadsItOrCallsFbq(): void
    {
        setting()->set([
            'botble_sst_meta_enabled' => true,
            'botble_sst_meta_pixel_id' => '123456789012345',
            'botble_sst_browser_inject_pixel_base' => true,
            'botble_sst_browser_plugin_manage_meta' => true,
        ]);

        $renderer = app(\BotbleServerSideTracking\Plugin\Services\FrontendScriptRenderer::class);

        $owned = $renderer->render();
        $this->assertStringContainsString('var manageMeta = true;', $owned, 'GTM not declared the owner: the plugin switches keep working as before');
        $this->assertStringContainsString("fbq('init', '123456789012345')", $owned);

        setting()->set('botble_sst_strip_native_meta_pixel', true);

        $gtm = $renderer->render();
        $this->assertStringContainsString('var manageMeta = false;', $gtm, 'GTM owns the browser Meta Pixel: the plugin never calls fbq, so no event reaches Meta twice from the browser');
        $this->assertStringNotContainsString('fbevents.js', $gtm, 'and never initialises a second Pixel');
        $this->assertTrue((bool) setting('botble_sst_browser_plugin_manage_meta'), 'the stored setting is left as the administrator saved it');
    }

    public function testNonPurchaseGa4ServerSettingIsNeverReadByAnyCode(): void
    {
        $readers = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src')) as $file) {
            if ($file->isFile() && str_contains((string) file_get_contents($file->getPathname()), 'ga4_send_non_purchase_server_events')) {
                $readers[] = basename($file->getPathname());
            }
        }

        $this->assertSame(['TrackingSettings.php'], $readers, 'only its default is declared; no code sends non-purchase events to GA4 from the server');
    }

    public function testNoSiteSpecificValueIsHardCodedInTheNewCode(): void
    {
        foreach (['PageEvents.php', 'NativeMetaPixelSuppressor.php'] as $file) {
            $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Services/' . $file);

            $this->assertSame(0, preg_match('/hafsa|GTM-[A-Z0-9]{6,}|BDT|\b\d{15}\b|https?:\/\//', $source), $file);
        }

        $script = (string) file_get_contents(dirname(__DIR__, 2) . '/resources/views/frontend/script.blade.php');
        $this->assertSame(0, preg_match('/hafsa|BDT|GTM-[A-Z0-9]{6,}/i', str_replace('gtm-script', '', $script)));
    }

    /* -------------------------------------------------------------- GTM Meta tags */

    public function testGtmMetaTagsPairEveryEventWithTheServerCopy(): void
    {
        $node = trim((string) shell_exec(PHP_OS_FAMILY === 'Windows' ? 'where node 2>NUL' : 'command -v node 2>/dev/null'));

        if ($node === '') {
            $this->markTestSkipped('Node.js is not available.');
        }

        $product = $this->product();
        $order = $this->order();

        // ViewContent: the real product page
        $page = $this->visit($product->url);
        $viewContent = array_values(array_filter($this->pageEvents($page), fn ($event) => $event['event_name'] === 'ViewContent'))[0];
        $viewPush = $this->dataLayerEvent($page, 'view_item');
        $viewRepeat = $viewPush;
        unset($viewRepeat['event_id']);

        // InitiateCheckout: the real checkout page, then the same checkout again
        $checkoutUrl = $this->buyNow($product, 2);
        $first = $this->visit($checkoutUrl);
        $again = $this->visit($checkoutUrl);
        $checkout = $this->pageEvents($first)[0];

        // Purchase: what core renders for the order (first time, then after the browser copy was handed out)
        $this->resetBrowserClaim($order);
        $purchase = $this->renderPurchasePush($order);
        $purchaseRepeat = $this->renderPurchasePush($order);
        $this->resetBrowserClaim($order);
        $serverPurchase = app(PayloadBuilder::class)->fromOrder($order)['meta'];

        $fixtures = [
            'viewContent' => ['push' => $viewPush, 'descriptor' => $viewContent, 'suppressedPush' => $viewRepeat],
            'initiateCheckout' => ['push' => $this->dataLayerEvent($first, 'begin_checkout'), 'descriptor' => $checkout, 'suppressedPush' => $this->dataLayerEvent($again, 'begin_checkout')],
            'purchase' => ['push' => $purchase, 'descriptor' => ['event_name' => $serverPurchase['event_name'], 'event_id' => $serverPurchase['event_id'], 'custom_data' => json_decode(json_encode($serverPurchase['custom_data']), true)], 'suppressedPush' => $purchaseRepeat],
        ];

        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sst-gtm-' . bin2hex(random_bytes(4));
        mkdir($directory);
        file_put_contents($directory . DIRECTORY_SEPARATOR . 'fixtures.json', json_encode($fixtures));
        preg_match('#<script>(.*)</script>#s', view('plugins/botble-server-side-tracking::frontend.script', [
            'pixelId' => '', 'endpoint' => 'https://shop.test/e', 'injectPixel' => false, 'manageMeta' => false,
            'sendServerCopy' => true, 'addEventId' => true, 'currency' => 'USD', 'pageEvents' => [],
        ])->render(), $script);
        file_put_contents($directory . DIRECTORY_SEPARATOR . 'manage-off.js', $script[1]);

        $output = [];
        exec('node ' . escapeshellarg(dirname(__DIR__) . '/js/gtm-tags.test.js') . ' ' . escapeshellarg($directory . DIRECTORY_SEPARATOR . 'fixtures.json') . ' ' . escapeshellarg($directory) . ' 2>&1', $output, $status);

        array_map('unlink', glob($directory . DIRECTORY_SEPARATOR . '*'));
        rmdir($directory);

        $this->assertSame(0, $status, implode("\n", array_filter($output, fn ($line) => str_starts_with($line, 'FAIL'))) ?: implode("\n", $output));
    }

    /* ---------------------------------------------------------------------- helpers */

    protected function product(): Product
    {
        $product = Product::query()
            ->where('is_variation', 0)
            ->where('status', 'published')
            ->where('price', '>', 0)
            ->where(fn ($query) => $query->where('with_storehouse_management', 0)->orWhere('quantity', '>', 5))
            ->first();

        if (! $product) {
            $this->markTestSkipped('No published, purchasable product to render.');
        }

        return $product;
    }

    /** a finished order whose payment is CONFIRMED: the only kind of order a Purchase may be built from */
    protected function order(): Order
    {
        $order = Order::query()
            ->where('is_finished', true)
            ->whereNotNull('token')
            ->where('amount', '>', 0)
            ->whereIn('payment_id', Payment::query()->where('status', 'completed')->select('id'))
            ->with(['products'])
            ->latest('id')
            ->first();

        if (! $order) {
            $this->markTestSkipped('No finished order with a confirmed payment to render.');
        }

        // this order's real server Purchase (sent long ago) would make the deduplication-window rule refuse a browser copy; clear it
        // for the test -- inside the transaction, so nothing is deleted for real
        EventLog::query()->where('order_code', (string) $order->code)->delete();

        return $order;
    }

    /** the browser Purchase is claimed in the database (rolled back after each test); forget it to render the same order again */
    protected function resetBrowserClaim(Order $order): void
    {
        TrackingPayload::query()->where('order_id', $order->getKey())->update(['browser_purchase_at' => null]);
    }

    protected function browserEventRequest(string $name, string $eventId, array $customData, array $cookies, array $extra = []): Request
    {
        return Request::create('/botble-server-side-tracking/event', 'POST', array_merge([
            'event_name' => $name,
            'event_id' => $eventId,
            'source_url' => 'https://shop.test/products/a',
            'custom_data' => $customData,
        ], $extra), $cookies, [], ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_USER_AGENT' => 'SST-Test-Agent']);
    }

    /** the core dataLayer purchase push, as the thank-you page would render it (session flag present) */
    protected function purchasePush(Order $order): array
    {
        $this->resetBrowserClaim($order);

        $push = $this->renderPurchasePush($order);

        $this->resetBrowserClaim($order);

        return $push;
    }

    /** what the storefront script is handed for this order's Purchase (the descriptor the plugin recorded while core's push rendered) */
    protected function purchaseDescriptor(Order $order): array
    {
        $this->resetBrowserClaim($order);
        $this->renderPurchasePush($order);

        $pageEvents = app(PageEvents::class);
        $descriptor = (new \ReflectionMethod($pageEvents, 'events'))->invoke($pageEvents)['Purchase'];

        $this->resetBrowserClaim($order);

        return $descriptor;
    }

    /** one render of core's purchase dataLayer push -- does NOT reset the once-per-order cache */
    protected function renderPurchasePush(Order $order): array
    {
        $this->visit('/');

        $gtm = app(GoogleTagManager::class);
        (new \ReflectionProperty($gtm, 'dataLayer'))->setValue($gtm, []);
        $gtm->purchase($order);

        preg_match('/dataLayer\.push\((\{.*?\})\);/s', $gtm->render(), $match);

        return (array) json_decode($match[1] ?? '{}', true);
    }

    /** GET as the simulated browser (cookies + CSRF token kept between calls) */
    protected function visit(string $uri, array $headers = []): string
    {
        return $this->send('GET', $uri, [], $headers)->getContent();
    }

    protected function send(string $method, string $uri, array $data = [], array $headers = [])
    {
        $server = [];

        foreach ($headers as $name => $value) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }

        $request = Request::create($uri, $method, $data, $this->jar, [], $server);
        $response = app(Kernel::class)->handle($request);

        foreach ($response->headers->getCookies() as $cookie) {
            $this->jar[$cookie->getName()] = $cookie->getValue();
        }

        if (preg_match('/<meta name="csrf-token" content="([^"]+)"/', (string) $response->getContent(), $token)) {
            $this->csrf = $token[1];
        }

        return $response;
    }

    /** the Buy Now request the theme sends; returns the checkout URL the server answers with */
    protected function buyNow(Product $product, int $quantity): string
    {
        $this->visit('/');

        $response = $this->send('POST', '/cart/add-to-cart', ['id' => $product->getKey(), 'qty' => $quantity, 'checkout' => 1], [
            'X-CSRF-TOKEN' => $this->csrf,
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'application/json',
        ]);

        $json = json_decode($response->getContent(), true);

        if (! empty($json['error']) || empty($json['data']['next_url'])) {
            $this->markTestSkipped('Buy Now was refused: ' . ($json['message'] ?? $response->getContent()));
        }

        return (string) $json['data']['next_url'];
    }

    /** the descriptors the SST script on this page was given */
    protected function pageEvents(string $html): array
    {
        preg_match('/var pageEvents = (\[.*?\]);/s', $html, $match);

        return (array) json_decode($match[1] ?? '[]', true);
    }

    protected function dataLayerEvent(string $html, string $event): array
    {
        preg_match('/window\.dataLayer\.push\((\{"event":"' . preg_quote($event, '/') . '".*?\})\);/s', $html, $match);

        return (array) json_decode($match[1] ?? '{}', true);
    }
}
