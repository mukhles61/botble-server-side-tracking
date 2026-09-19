<?php

namespace BotbleServerSideTracking\Plugin\Tests\Feature;

use Botble\Base\Supports\BaseTestCase;
use Botble\Ecommerce\AdsTracking\FacebookPixel;
use Botble\Ecommerce\AdsTracking\GoogleTagManager;
use Botble\Ecommerce\Models\Order;
use Botble\Ecommerce\Models\Product;
use Botble\Theme\Supports\ThemeSupport;
use BotbleServerSideTracking\Plugin\Services\GtmLoaderDeduplicator;
use BotbleServerSideTracking\Plugin\Support\TrackingSettings;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Blade;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Rendered-output tests: one page request must produce exactly ONE Google Tag Manager loader.
 *
 * The checkout/thank-you layout registers its head hook while a route is matched and the GTM
 * singleton keeps its dataLayer for the whole process, so every test must start from a clean
 * process -- hence RunTestsInSeparateProcesses. Settings are only overridden in memory
 * (setting()->set() without save()); nothing is written to the database.
 */
#[RunTestsInSeparateProcesses]
class GtmLoaderDeduplicatorTest extends BaseTestCase
{
    /**
     * BaseTestCase force-saves the activated_plugins setting; these tests only need the classes.
     */
    protected function activatePlugins(): void
    {
    }

    public function testHomePageHasExactlyOneLoader(): void
    {
        $html = $this->renderPage('/');

        $this->assertSame(1, $this->loaders($html));
        $this->assertSame(1, $this->noscriptIframes($html));
    }

    public function testProductPageHasExactlyOneLoader(): void
    {
        $product = Product::query()->where('is_variation', 0)->where('status', 'published')->first();

        if (! $product) {
            $this->markTestSkipped('No published product to render.');
        }

        $html = $this->renderPage((string) parse_url($product->url, PHP_URL_PATH));

        $this->assertSame(1, $this->loaders($html));
        $this->assertSame(1, $this->noscriptIframes($html));
    }

    public function testCheckoutPageHasExactlyOneLoader(): void
    {
        $this->assertSame(1, $this->loaders($this->renderCheckout()));
    }

    public function testEcommerceThankYouPageHasExactlyOneLoader(): void
    {
        $this->assertSame(1, $this->loaders($this->renderThankYou('ecommerce')));
    }

    public function testMarketplaceThankYouPageHasExactlyOneLoader(): void
    {
        if (! is_plugin_active('marketplace')) {
            $this->markTestSkipped('Marketplace plugin is not active.');
        }

        $this->assertSame(1, $this->loaders($this->renderThankYou('marketplace')));
    }

    public function testDebugModeOnKeepsOneLoaderAndOneDebugWrapperOnCheckout(): void
    {
        setting()->set('gtm_debug_mode', true);

        $html = $this->renderCheckout();

        $this->assertSame(1, $this->loaders($html));
        $this->assertSame(1, $this->debugWrappers($html));
    }

    public function testDebugModeOnKeepsOneLoaderAndOneDebugWrapperOnThankYou(): void
    {
        setting()->set('gtm_debug_mode', true);

        $html = $this->renderThankYou('ecommerce');

        $this->assertSame(1, $this->loaders($html));
        $this->assertSame(1, $this->debugWrappers($html));
    }

    public function testDebugModeOffKeepsOneLoaderAndNoDebugWrapperOnCheckout(): void
    {
        setting()->set('gtm_debug_mode', false);

        $html = $this->renderCheckout();

        $this->assertSame(1, $this->loaders($html));
        $this->assertSame(0, $this->debugWrappers($html));
    }

    public function testDebugModeOffKeepsOneLoaderAndNoDebugWrapperOnThankYou(): void
    {
        setting()->set('gtm_debug_mode', false);

        $html = $this->renderThankYou('ecommerce');

        $this->assertSame(1, $this->loaders($html));
        $this->assertSame(0, $this->debugWrappers($html));
    }

    public function testBeginCheckoutPushIsPreservedOnCheckout(): void
    {
        $this->assertSame(1, substr_count($this->renderCheckout(), '"event":"begin_checkout"'));
    }

    public function testPurchasePushIsPreservedOnThankYou(): void
    {
        $html = $this->renderThankYou('ecommerce');

        $this->assertSame(1, substr_count($html, '"event":"purchase"'));
        $this->assertStringContainsString('if (typeof gtag !== "undefined")', $html);
    }

    public function testPurchasePushIsPreservedOnMarketplaceThankYou(): void
    {
        if (! is_plugin_active('marketplace')) {
            $this->markTestSkipped('Marketplace plugin is not active.');
        }

        $this->assertSame(1, substr_count($this->renderThankYou('marketplace'), '"event":"purchase"'));
    }

    public function testSettingOffRestoresThePreviousOutputOnCheckout(): void
    {
        setting()->set(TrackingSettings::PREFIX . 'dedupe_gtm_loader', false);

        $this->assertSame(2, $this->loaders($this->renderCheckout()));
    }

    public function testSettingOffRestoresThePreviousOutputOnThankYou(): void
    {
        setting()->set(TrackingSettings::PREFIX . 'dedupe_gtm_loader', false);

        $this->assertSame(2, $this->loaders($this->renderThankYou('ecommerce')));
    }

    public function testNativePixelFooterCopyIsRemovedWithoutDroppingPixelOutput(): void
    {
        $this->enableNativePixel();

        $checkout = $this->renderCheckout();

        $this->assertSame(1, $this->loaders($checkout));
        $this->assertSame(1, substr_count($checkout, "fbq('track', 'InitiateCheckout'"));
        $this->assertSame(1, substr_count($checkout, '"event":"begin_checkout"'));
    }

    public function testNativePixelWithSettingOffKeepsEveryCoreCopy(): void
    {
        setting()->set(TrackingSettings::PREFIX . 'dedupe_gtm_loader', false);
        $this->enableNativePixel();

        $this->assertSame(3, $this->loaders($this->renderCheckout()));
    }

    public function testWorksForAnyContainerId(): void
    {
        setting()->set('gtm_container_id', 'GTM-TESTGENERIC');

        $html = $this->renderCheckout();

        $this->assertSame(1, $this->loaders($html));
        $this->assertSame(1, substr_count($html, "'dataLayer','GTM-TESTGENERIC'"));
    }

    public function testWorksForTheGoogleAnalyticsRenderer(): void
    {
        setting()->set('google_tag_manager_type', 'id');
        setting()->set('google_tag_manager_id', 'G-TESTGENERIC');

        $html = $this->renderCheckout();

        $this->assertSame(1, substr_count($html, 'gtag/js?id=G-TESTGENERIC'));
    }

    public function testWorksForACustomSnippet(): void
    {
        setting()->set('google_tag_manager_type', 'custom');
        setting()->set('custom_tracking_header_js', '<script>window.sstCustomMarker = 1;</script>');

        $html = $this->renderCheckout();

        $this->assertSame(1, substr_count($html, 'sstCustomMarker'));
    }

    public function testItIsANoOpWhenThereIsNothingToRemove(): void
    {
        $deduplicator = new GtmLoaderDeduplicator(new TrackingSettings());
        $loader = ThemeSupport::renderGoogleTagManagerScript();

        $this->assertTrue($loader !== '');

        // Header emitted the loader, footer no longer repeats it (a fixed Botble): footer untouched.
        $deduplicator->rememberLoaderEmittedByHeader('<head>' . $loader . '</head>');
        $this->assertSame('<script>window.dataLayer.push({"event":"purchase"});</script>', $deduplicator->removeLoaderRepeatedByFooter('<script>window.dataLayer.push({"event":"purchase"});</script>'));

        // Header emitted no loader: the footer copy is the only one and must survive.
        $deduplicator->rememberLoaderEmittedByHeader('<head></head>');
        $this->assertSame('A' . $loader . 'B', $deduplicator->removeLoaderRepeatedByFooter('A' . $loader . 'B'));

        // Header emitted the loader and the footer repeats it: only the loader is removed.
        $deduplicator->rememberLoaderEmittedByHeader('<head>' . $loader . '</head>');
        $this->assertSame('AB', $deduplicator->removeLoaderRepeatedByFooter('A' . $loader . 'B'));
    }

    public function testLoaderCountingIsBasedOnTheRealLoaderNotOnALiteralWord(): void
    {
        $loader = ThemeSupport::renderGoogleTagManagerScript();

        $this->assertSame(0, $this->loaders('<script>if (layer[0]["gtm.start"]) { run(); }</script>'), 'unrelated JavaScript mentioning gtm.start is not a loader');
        $this->assertSame(1, $this->loaders('<head>' . $loader . '</head>'));
        $this->assertSame(2, $this->loaders('<head>' . $loader . '</head><body>' . $loader . '</body>'), 'two real loaders are two');
    }

    public function testNoSiteSpecificValueIsHardCoded(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Services/GtmLoaderDeduplicator.php');

        $this->assertSame(0, preg_match('/GTM-[A-Z0-9]{6,}|hafsamart|https?:\/\//i', $source));
    }

    protected function renderPage(string $path): string
    {
        return (string) $this->app->make(\Illuminate\Contracts\Http\Kernel::class)
            ->handle(Request::create($path, 'GET'))
            ->getContent();
    }

    protected function renderCheckout(): string
    {
        $this->startWebRequest();
        $this->resetGtmDataLayer()->beginCheckout([], 10.0);

        return Blade::render('@extends("plugins/ecommerce::orders.master") @section("content") CONTENT @endsection');
    }

    protected function renderThankYou(string $kind): string
    {
        $order = Order::query()->where('is_finished', true)->with(['products'])->latest('id')->first();

        if (! $order) {
            $this->markTestSkipped('No finished order to render.');
        }

        $this->startWebRequest();
        $this->resetGtmDataLayer()->purchase($order);

        if ($kind === 'marketplace') {
            $orders = Order::query()->where('id', $order->getKey())->with(['address', 'products'])->get();

            return view('plugins/marketplace::orders.thank-you', compact('orders'))->render();
        }

        return view('plugins/ecommerce::orders.thank-you', ['order' => $order, 'products' => $order->getOrderProducts()])->render();
    }

    /**
     * The checkout layout's head hook is registered from a RouteMatched listener, so a route has to
     * match first -- exactly what happens on a real web request.
     */
    protected function startWebRequest(): void
    {
        $request = Request::create('/checkout/token', 'GET');

        $this->app->instance('request', $request);

        event(new RouteMatched(new Route('GET', '/checkout/{token}', []), $request));

        view()->share('errors', new \Illuminate\Support\ViewErrorBag());
    }

    protected function resetGtmDataLayer(): GoogleTagManager
    {
        $gtm = app(GoogleTagManager::class);
        $dataLayer = new \ReflectionProperty($gtm, 'dataLayer');
        $dataLayer->setAccessible(true);
        $dataLayer->setValue($gtm, []);

        return $gtm;
    }

    protected function enableNativePixel(): void
    {
        setting()->set('ecommerce_facebook_pixel_enabled', '1');
        setting()->set('ecommerce_facebook_pixel_id', '111222333444555');

        $pixel = new FacebookPixel();
        $pixel->pushScriptsToFooter();
        $pixel->checkout([], 10.0);
    }

    /**
     * How many copies of the loader Botble renders for the current settings are on the page. It compares against the exact
     * string ThemeSupport::renderGoogleTagManagerScript() returns -- the same string GtmLoaderDeduplicator removes -- so it
     * counts real loaders, not a word that unrelated JavaScript on the page may also contain. Whitespace is ignored on both
     * sides because the optimize package collapses it in the page output.
     */
    protected function loaders(string $html): int
    {
        $loader = preg_replace('/\s+/', '', ThemeSupport::renderGoogleTagManagerScript());

        $this->assertTrue($loader !== '', 'a loader must be configured for these tests to mean anything');

        return substr_count(preg_replace('/\s+/', '', $html), $loader);
    }

    protected function debugWrappers(string $html): int
    {
        return substr_count($html, 'window.gtmDebugMode = true');
    }

    protected function noscriptIframes(string $html): int
    {
        return substr_count($html, 'googletagmanager.com/ns.html');
    }
}
