<?php

namespace BotbleServerSideTracking\Plugin\Tests\Feature;

use Botble\Base\Supports\BaseTestCase;

/**
 * Renders the real storefront script and runs tests/js/frontend-script.test.js against it in Node: PageView, ViewContent,
 * AddToCart (qty 1 / 3, rapid, failed), Buy Now (qty 1 / 3, reload, back/forward, expiry, malformed), InitiateCheckout,
 * Purchase, and _fbp / _fbc timing -- including that the browser-side event_id and the server-side event_id are the exact
 * same string. Skipped when Node is not installed.
 */
class FrontendScriptBehaviourTest extends BaseTestCase
{
    protected function activatePlugins(): void
    {
    }

    /**
     * The live AddToCart race: the gtm-script override sets window.botbleSstCartBridge while it is parsed, so its add_to_cart
     * listener must exist from that moment, not only after window.load. Renders the real override and the real storefront script
     * and runs tests/js/gtm-override-cart.test.js (an add dispatched before load, then load, then a second add).
     */
    public function testAnAddToCartBeforeWindowLoadIsTrackedOnceThroughTheGtmOverride(): void
    {
        $node = trim((string) shell_exec(PHP_OS_FAMILY === 'Windows' ? 'where node 2>NUL' : 'command -v node 2>/dev/null'));

        if ($node === '') {
            $this->markTestSkipped('Node.js is not available.');
        }

        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sst-override-' . bin2hex(random_bytes(4));
        mkdir($directory);

        preg_match('#<script>(.*)</script>#s', view('plugins/botble-server-side-tracking::theme-overrides.views.ecommerce.includes.gtm-script')->render(), $override);
        file_put_contents($directory . DIRECTORY_SEPARATOR . 'gtm-script.js', $override[1]);
        file_put_contents($directory . DIRECTORY_SEPARATOR . 'manage-off.js', $this->renderScript(false));

        $output = [];
        exec('node ' . escapeshellarg(dirname(__DIR__) . '/js/gtm-override-cart.test.js') . ' ' . escapeshellarg($directory) . ' 2>&1', $output, $status);

        array_map('unlink', glob($directory . DIRECTORY_SEPARATOR . '*'));
        rmdir($directory);

        $this->assertSame(0, $status, implode("\n", array_filter($output, fn ($line) => str_starts_with($line, 'FAIL'))) ?: implode("\n", $output));
    }

    public function testStorefrontScriptBehaviour(): void
    {
        $node = trim((string) shell_exec(PHP_OS_FAMILY === 'Windows' ? 'where node 2>NUL' : 'command -v node 2>/dev/null'));

        if ($node === '') {
            $this->markTestSkipped('Node.js is not available.');
        }

        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sst-script-' . bin2hex(random_bytes(4));
        mkdir($directory);

        foreach (['manage-off' => false, 'manage-on' => true] as $file => $manageMeta) {
            file_put_contents($directory . DIRECTORY_SEPARATOR . $file . '.js', $this->renderScript($manageMeta));
        }

        $output = [];
        exec('node ' . escapeshellarg(dirname(__DIR__) . '/js/frontend-script.test.js') . ' ' . escapeshellarg($directory) . ' 2>&1', $output, $status);

        array_map('unlink', glob($directory . DIRECTORY_SEPARATOR . '*'));
        rmdir($directory);

        $this->assertSame(0, $status, implode("\n", array_filter($output, fn ($line) => str_starts_with($line, 'FAIL'))) ?: implode("\n", $output));
    }

    protected function renderScript(bool $manageMeta): string
    {
        $html = view('plugins/botble-server-side-tracking::frontend.script', [
            'pixelId' => '',
            'endpoint' => 'https://shop.test/botble-server-side-tracking/event',
            'injectPixel' => false,
            'manageMeta' => $manageMeta,
            'sendServerCopy' => true,
            'addEventId' => true,
            'currency' => 'USD',
            'pageEvents' => [],
        ])->render();

        preg_match('#<script>(.*)</script>#s', $html, $match);

        return $match[1];
    }
}
