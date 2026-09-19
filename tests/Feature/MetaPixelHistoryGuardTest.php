<?php

namespace BotbleServerSideTracking\Plugin\Tests\Feature;

use Botble\Base\Supports\BaseTestCase;
use Botble\Ecommerce\AdsTracking\GoogleTagManager;
use BotbleServerSideTracking\Plugin\Services\MetaPixelHistoryGuard;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Blade;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Meta's pixel sends an extra, un-paired PageView on every history.pushState. MetaPixelHistoryGuard sets Meta's own
 * `fbq.disablePushState` flag before the pixel exists. These tests check WHERE the guard is printed on real pages (it has to
 * precede the GTM loader), when it is not, and -- in Node -- what the printed JavaScript does.
 */
#[RunTestsInSeparateProcesses]
class MetaPixelHistoryGuardTest extends BaseTestCase
{
    protected function activatePlugins(): void
    {
    }

    protected function setUp(): void
    {
        parent::setUp();

        setting()->set([
            'botble_sst_enabled' => true,
            'botble_sst_meta_enabled' => true,
            'botble_sst_meta_disable_history_pageview' => true,
            'botble_sst_browser_inject_events' => true,
            'botble_sst_browser_inject_pixel_base' => false,
            'ecommerce_google_tag_manager_enabled' => '1',
            'google_tag_manager_type' => 'gtm',
            'gtm_container_id' => 'GTM-TESTGENERIC',
        ]);
    }

    public function testEveryPageGetsExactlyOneGuardAheadOfTheGtmLoader(): void
    {
        foreach (['home' => $this->page('/'), 'checkout' => $this->checkout()] as $name => $html) {
            $flat = $this->flat($html);

            $this->assertSame(1, substr_count($flat, $this->guard()), $name . ': exactly one guard');
            $this->assertTrue(strpos($flat, $this->guard()) < strpos($flat, "'dataLayer','GTM-TESTGENERIC'"), $name . ': the guard is printed before the GTM loader');
        }
    }

    public function testTheGuardIsAlsoAheadOfAnySnippetThatCreatesTheNativePixel(): void
    {
        setting()->set('ecommerce_facebook_pixel_id', '555666777888999');

        $flat = $this->flat($this->page('/'));

        $this->assertSame(1, substr_count($flat, "fbq('init',555666777888999)"), 'native pixel present in this scenario');
        $this->assertTrue(strpos($flat, $this->guard()) < strpos($flat, "fbq('init'"), 'guard precedes the native Pixel code');
    }

    public function testSwitchingItOffRemovesItEverywhere(): void
    {
        setting()->set('botble_sst_meta_disable_history_pageview', false);

        $this->assertSame(0, substr_count($this->flat($this->page('/')), $this->guard()));
        $this->assertSame(0, substr_count($this->flat($this->checkout()), $this->guard()));
    }

    public function testItDoesNothingWhenThePluginOrItsMetaSideIsOff(): void
    {
        setting()->set('botble_sst_enabled', false);
        $this->assertSame(0, substr_count($this->flat($this->page('/')), $this->guard()), 'plugin disabled');

        setting()->set(['botble_sst_enabled' => true, 'botble_sst_meta_enabled' => false]);
        $this->assertSame(0, substr_count($this->flat($this->page('/')), $this->guard()), 'Meta side disabled');
    }

    public function testItIsOnByDefaultForAStoreThatNeverSavedTheSetting(): void
    {
        $this->assertSame(true, \BotbleServerSideTracking\Plugin\Support\TrackingSettings::DEFAULTS['meta_disable_history_pageview']);
    }

    public function testThePrintedJavaScriptBehavesAsDesigned(): void
    {
        $node = trim((string) shell_exec(PHP_OS_FAMILY === 'Windows' ? 'where node 2>NUL' : 'command -v node 2>/dev/null'));

        if ($node === '') {
            $this->markTestSkipped('Node.js is not available.');
        }

        $file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sst-guard-' . bin2hex(random_bytes(4)) . '.js';
        file_put_contents($file, preg_replace('#^<script>|</script>$#', '', app(MetaPixelHistoryGuard::class)->script()));

        $output = [];
        exec('node ' . escapeshellarg(dirname(__DIR__) . '/js/pixel-history-guard.test.js') . ' ' . escapeshellarg($file) . ' 2>&1', $output, $status);
        unlink($file);

        $this->assertSame(0, $status, implode("\n", array_filter($output, fn ($line) => str_starts_with($line, 'FAIL'))) ?: implode("\n", $output));
    }

    protected function guard(): string
    {
        return preg_replace('/\s+/', '', app(MetaPixelHistoryGuard::class)->script());
    }

    /** the optimize package collapses whitespace on live pages, so compare without it */
    protected function flat(string $html): string
    {
        return preg_replace('/\s+/', '', $html);
    }

    protected function page(string $path): string
    {
        return (string) app(Kernel::class)->handle(Request::create($path, 'GET'))->getContent();
    }

    /** the ecommerce checkout layout, rendered the way a real checkout request does */
    protected function checkout(): string
    {
        $request = Request::create('/checkout/token', 'GET');

        $this->app->instance('request', $request);
        event(new RouteMatched(new Route('GET', '/checkout/{token}', []), $request));
        view()->share('errors', new \Illuminate\Support\ViewErrorBag());

        $gtm = app(GoogleTagManager::class);
        (new \ReflectionProperty($gtm, 'dataLayer'))->setValue($gtm, []);
        $gtm->beginCheckout([], 10.0);

        return Blade::render('@extends("plugins/ecommerce::orders.master") @section("content") CONTENT @endsection');
    }
}
