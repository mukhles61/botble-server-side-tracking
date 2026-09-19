<?php

namespace BotbleServerSideTracking\Plugin\Tests\Feature;

use Botble\Base\Supports\BaseTestCase;
use Botble\Ecommerce\AdsTracking\GoogleTagManager;
use Botble\Ecommerce\Models\Order;
use BotbleServerSideTracking\Plugin\LicenseManager\Support\LicenseSettingsKeys;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use BotbleServerSideTracking\Plugin\Models\EventLog;
use BotbleServerSideTracking\Plugin\Models\TrackingPayload;
use Botble\Payment\Models\Payment;
use Botble\Ecommerce\Models\Product;
use BotbleServerSideTracking\Plugin\Services\PageEvents;
use BotbleServerSideTracking\Plugin\Services\PayloadBuilder;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * What GA4 (through GTM) and Meta read from the dataLayer on the product page and the checkout, and what the plugin guarantees about it.
 *
 *  - GA4 view_item / begin_checkout: core already pushes the complete GA4 shape (currency, value, items[]); the plugin only ADDS the Meta
 *    keys. The GA4 tags themselves live in the GTM container (docs/gtm/ga4-ecommerce-container.json); tests/js/ga4-container.test.js
 *    replays the real pushes captured here through that fragment.
 *  - The one-shot gate for GA4 begin_checkout is the same one Meta uses: the plugin's per-cart session signature decides whether a
 *    render carries an event_id, and the repeat render carries it BLANK. Core pushes begin_checkout on every GET (it cannot be
 *    stopped without editing core), so the GTM trigger is what stops the repeat.
 *  - GA4 purchase is server-only (Measurement Protocol, transaction_id = order code); see docs/META-DEDUPLICATION.md, section GA4.
 *  - Buy Now event order, and the cart-state matrix behind the "value 5600" observation.
 *
 * Runs through the real application; settings are overridden in memory only (setting()->set() without save()) and Meta/GA4 sending is
 * off in setUp, so nothing here can reach a real pixel or property.
 */
#[RunTestsInSeparateProcesses]
class Ga4CheckoutContractTest extends BaseTestCase
{
    use DatabaseTransactions;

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
            'botble_sst_meta_enabled' => false,
            'botble_sst_ga4_enabled' => false,
            'ecommerce_google_tag_manager_enabled' => '1',
            'google_tag_manager_type' => 'gtm',
            'gtm_container_id' => 'GTM-TESTGENERIC',
        ]);
    }

    /* ------------------------------------------------------------- Issue 1: view_item */

    public function testViewItemKeepsEveryKeyGa4ReadsAndOnlyAddsTheMetaKeys(): void
    {
        $product = $this->product();
        $push = $this->dataLayerEvent($this->visit($product->url), 'view_item');

        $this->assertSame(1, substr_count($this->visit($product->url), '"event":"view_item"'), 'one view_item per product page render');
        $this->assertSame(strtoupper((string) get_application_currency()->title), strtoupper((string) $push['currency']));
        $this->assertIsNumeric($push['value']);
        $this->assertNotEmpty($push['items']);
        $this->assertSame([$product->sku ?: $product->getKey()], array_map(fn ($item) => $item['item_id'], array_slice($push['items'], 0, 1)));

        foreach ($push['items'] as $item) {
            $this->assertArrayHasKey('item_id', $item);
            $this->assertArrayHasKey('price', $item);
            $this->assertSame([], array_intersect(['event_id', 'content_ids', 'contents', 'meta_value'], array_keys($item)), 'the Meta keys never leak into a GA4 item');
        }
    }

    public function testEnrichmentDoesNotChangeAnyCoreKey(): void
    {
        $this->visit('/');
        $product = $this->product();
        $items = [['item_id' => 'SKU-1', 'item_name' => 'A', 'price' => 12.5, 'quantity' => 2, 'item_category' => 'C']];
        $core = ['currency' => 'USD', 'value' => 25.0, 'items' => $items, 'coupon' => 'X'];

        app(PageEvents::class)->viewContent($product);
        $viewItem = app(PageEvents::class)->enrichDataLayer($core, 'view_item');
        $other = app(PageEvents::class)->enrichDataLayer($core, 'view_cart');

        foreach ($core as $key => $value) {
            $this->assertSame(json_encode($value), json_encode($viewItem[$key]), "view_item.{$key} is byte-identical to what core built");
        }

        $this->assertSame($core, $other, 'events the plugin does not pair are returned untouched');
        $this->assertNotEmpty($viewItem['event_id']);
    }

    /* ---------------------------------------------------- Issue 2: begin_checkout gate */

    public function testCheckoutRenderCarriesTheGa4ShapeAndTheRepeatRenderOnlyBlanksTheId(): void
    {
        $url = $this->buyNow($this->product(), 2);

        $first = $this->dataLayerEvent($this->visit($url), 'begin_checkout');
        $reload = $this->dataLayerEvent($this->visit($url), 'begin_checkout');

        $this->assertNotSame('', (string) ($first['event_id'] ?? ''));
        $this->assertNotEmpty($first['items']);
        $this->assertIsNumeric($first['value']);

        $this->assertSame('', $reload['event_id'], 'the repeat render closes the id gate (GTM keeps a key until it is overwritten, so blank, never omitted)');
        $this->assertSame($first['value'], $reload['value'], 'core\'s value is left alone -- the gate is the id, not the payload');
        $this->assertSame($first['items'], $reload['items']);
        $this->assertSame(1, substr_count($this->visit($url), '"event":"begin_checkout"'), 'core still pushes begin_checkout on every checkout GET; it is the trigger that stops the repeat');
    }

    public function testEveryReloadOfTheSameCheckoutStaysBlankAndAChangedCartOpensTheGateAgain(): void
    {
        $product = $this->product();
        $url = $this->buyNow($product, 1);

        $first = $this->dataLayerEvent($this->visit($url), 'begin_checkout');
        $ids = [];

        foreach ([1, 2, 3] as $reload) {
            $ids[] = $this->dataLayerEvent($this->visit($url), 'begin_checkout')['event_id'];
        }

        $this->assertSame(['', '', ''], $ids);

        $changed = $this->dataLayerEvent($this->visit($this->buyNow($product, 1)), 'begin_checkout');

        $this->assertNotSame('', (string) ($changed['event_id'] ?? ''), 'a different cart is a new checkout');
        $this->assertNotSame($first['event_id'], $changed['event_id']);
    }

    /* ------------------------------------------------------- Issue 3: GA4 purchase */

    public function testGa4PurchaseIsServerOnlyWithTheOrderCodeAsTheTransactionId(): void
    {
        $order = $this->order();
        $payload = app(PayloadBuilder::class)->fromOrder($order);
        $events = $payload['ga4']['events'];

        $this->assertCount(1, $events, 'one GA4 event per order');
        $this->assertSame('purchase', $events[0]['name']);
        $this->assertSame((string) $order->code, $events[0]['params']['transaction_id'], 'transaction_id is the order code');
        $this->assertSame($payload['meta']['event_id'], $events[0]['params']['transaction_id'], 'and it is the same string as Meta\'s Purchase event_id');
        $this->assertNotEmpty($events[0]['params']['items']);
    }

    public function testCoreRepeatsAnIdlessPurchasePushOnEveryThankYouLoad(): void
    {
        $order = $this->order();
        $html = $this->visit('/checkout/' . $order->token . '/success');
        $reload = $this->visit('/checkout/' . $order->token . '/success');

        // core's google-ads-conversion partial, collapsed to one line by the optimize package like every live page
        $purchase = "event:'purchase',ecommerce:{transaction_id:'" . $order->code . "'";

        foreach (['first load' => $html, 'reload' => $reload] as $name => $page) {
            $this->assertSame(1, substr_count(preg_replace('/\s+/', '', $page), preg_replace('/\s+/', '', $purchase)), $name . ': the partial pushes a purchase (no event_id) on every window load, whatever the plugin does');
        }
    }

    /* ---------------------------------------------------------- Issue 5: Buy Now order */

    public function testBuyNowReplayIsScriptedBeforeCoreBeginCheckoutSoTheBrowserOrderIsAddToCartThenInitiateCheckout(): void
    {
        $html = $this->visit($this->buyNow($this->product(), 1));

        $replay = strpos($html, 'trackRememberedBuyNows();');
        $begin = strpos($html, '"event":"begin_checkout"');

        $this->assertNotFalse($replay);
        $this->assertNotFalse($begin);
        $this->assertLessThan($begin, $replay, 'the queued Buy Now AddToCart is pushed when the SST script runs, ahead of core\'s begin_checkout push');
    }

    public function testTheInitiateCheckoutIdIsMintedByTheServerSoItsTimestampPredatesTheReplayedAddToCartId(): void
    {
        $descriptor = $this->pageEvents($this->visit($this->buyNow($this->product(), 1)))[0];

        $this->assertMatchesRegularExpression('/^sst_InitiateCheckout_\d{13}_[a-z0-9]{8}$/', $descriptor['event_id']);
        $this->assertLessThanOrEqual((int) (microtime(true) * 1000), (int) explode('_', $descriptor['event_id'])[2], 'minted during this render, i.e. before any browser script of the page ran');
    }

    /* ----------------------------------------------- Issue 6: cart states behind "5600" */

    public function testTheMetaValueEqualsTheServerCopyForACleanBuyNow(): void
    {
        $this->assertCheckoutInvariants($this->visit($this->buyNow($this->product(), 3)), 3);
    }

    public function testTheMetaValueEqualsTheServerCopyWhenTheSameProductIsAlreadyInTheCart(): void
    {
        $product = $this->product();
        $this->add($product, 2);

        $this->assertCheckoutInvariants($this->visit($this->buyNow($product, 1)), 3);
    }

    public function testTheMetaValueEqualsTheServerCopyWhenTheSameProductSitsOnTwoCartLines(): void
    {
        $product = $this->product();
        $this->add($product, 7, ['bundle' => 'x']);

        $html = $this->visit($this->buyNow($product, 1));
        $descriptor = $this->pageEvents($html)[0]['custom_data'];

        $this->assertCount(2, $descriptor['contents'], 'two cart lines -> two contents entries, none merged or dropped');
        $this->assertCheckoutInvariants($html, 8);
    }

    /* ------------------------------------------------------- GA4 container fragment (Node) */

    public function testTheGa4ContainerFragmentSendsExactlyTheRightEventsForTheRealPushes(): void
    {
        $node = trim((string) shell_exec(PHP_OS_FAMILY === 'Windows' ? 'where node 2>NUL' : 'command -v node 2>/dev/null'));

        if ($node === '') {
            $this->markTestSkipped('Node.js is not available.');
        }

        $product = $this->product();
        $order = $this->order();
        $currency = (string) get_application_currency()->title;

        $viewItem = $this->dataLayerEvent($this->visit($product->url), 'view_item');
        $viewItemReload = $this->dataLayerEvent($this->visit($product->url), 'view_item');

        $url = $this->buyNow($product, 2);
        $checkoutFirst = $this->dataLayerEvent($this->visit($url), 'begin_checkout');
        $checkoutReload = $this->dataLayerEvent($this->visit($url), 'begin_checkout');
        $checkoutChangedCart = $this->dataLayerEvent($this->visit($this->buyNow($product, 1)), 'begin_checkout');

        $this->resetBrowserClaim($order);
        $purchase = $this->renderPurchasePush($order);
        $purchaseRepeat = $this->renderPurchasePush($order);
        $this->resetBrowserClaim($order);

        $fixtures = [
            'pageView' => ['event' => 'page_view', 'event_id' => 'sst_PageView_1700000000000_abcd1234', 'currency' => $currency],
            'viewItem' => $viewItem,
            'viewItemReload' => $viewItemReload,
            'checkoutFirst' => $checkoutFirst,
            'checkoutReload' => $checkoutReload,
            'checkoutChangedCart' => $checkoutChangedCart,
            'purchase' => $purchase,
            'purchaseRepeat' => $purchaseRepeat,
            // what core's google-ads-conversion partial pushes on every load of the thank-you page (see the partial)
            'purchaseIdless' => ['event' => 'purchase', 'ecommerce' => ['transaction_id' => (string) $order->code, 'value' => (float) $order->sub_total, 'currency' => $currency, 'items' => []]],
        ];

        $file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sst-ga4-' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($file, json_encode($fixtures));

        $output = [];
        exec('node ' . escapeshellarg(dirname(__DIR__) . '/js/ga4-container.test.js') . ' ' . escapeshellarg($file) . ' 2>&1', $output, $status);
        unlink($file);

        $this->assertSame(0, $status, implode("\n", array_filter($output, fn ($line) => str_starts_with($line, 'FAIL'))) ?: implode("\n", $output));
    }

    /* ---------------------------------------------------------------------- helpers */

    /**
     * SST's own numbers for one checkout page render, cross-checked against each other. They must hold whatever the cart looks like:
     * the Meta browser value (meta_value) is the server copy's value by construction, it is the sum of the cart lines, and it never
     * inherits core's GA4-facing `value`.
     */
    protected function assertCheckoutInvariants(string $html, int $expectedQuantity): void
    {
        $events = $this->pageEvents($html);
        $push = $this->dataLayerEvent($html, 'begin_checkout');
        $data = $events[0]['custom_data'];
        $sum = round(array_sum(array_map(fn ($line) => $line['item_price'] * $line['quantity'], $data['contents'])), 2);

        $this->assertSame($expectedQuantity, array_sum(array_column($data['contents'], 'quantity')), 'every unit in the cart is counted once');
        $this->assertSame($expectedQuantity, $data['num_items']);
        $this->assertEqualsWithDelta($sum, (float) $data['value'], 0.001, 'server value = sum of the cart lines');
        $this->assertEqualsWithDelta((float) $data['value'], (float) $push['meta_value'], 0.001, 'the Meta browser value is the server copy\'s value');
        $this->assertSame($data['contents'], $push['contents']);
        $this->assertSame($events[0]['event_id'], $push['event_id']);
    }

    protected function product(): Product
    {
        $product = Product::query()
            ->where('is_variation', 0)
            ->where('status', 'published')
            ->where('price', '>', 0)
            ->where(fn ($query) => $query->where('with_storehouse_management', 0)->orWhere('quantity', '>', 20))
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

    protected function visit(string $uri): string
    {
        return $this->send('GET', $uri)->getContent();
    }

    protected function send(string $method, string $uri, array $data = [], array $headers = [])
    {
        $server = [];

        foreach ($headers as $name => $value) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }

        $response = app(Kernel::class)->handle(Request::create($uri, $method, $data, $this->jar, [], $server));

        foreach ($response->headers->getCookies() as $cookie) {
            $this->jar[$cookie->getName()] = $cookie->getValue();
        }

        if (preg_match('/<meta name="csrf-token" content="([^"]+)"/', (string) $response->getContent(), $token)) {
            $this->csrf = $token[1];
        }

        return $response;
    }

    /** POST /cart/add-to-cart the way the theme does; `$extras` makes the line distinct (its own rowId) from a plain add */
    protected function add(Product $product, int $quantity, array $extras = [], bool $checkout = false): string
    {
        $this->visit('/');

        $response = $this->send('POST', '/cart/add-to-cart', ['id' => $product->getKey(), 'qty' => $quantity] + ($checkout ? ['checkout' => 1] : []) + ($extras ? ['extras' => $extras] : []), [
            'X-CSRF-TOKEN' => $this->csrf,
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'application/json',
        ]);

        $json = json_decode($response->getContent(), true);

        if (! empty($json['error'])) {
            $this->markTestSkipped('The add was refused: ' . ($json['message'] ?? $response->getContent()));
        }

        return (string) ($json['data']['next_url'] ?? '');
    }

    protected function buyNow(Product $product, int $quantity): string
    {
        $url = $this->add($product, $quantity, [], true);

        if ($url === '') {
            $this->markTestSkipped('Buy Now returned no checkout URL.');
        }

        return $url;
    }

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
