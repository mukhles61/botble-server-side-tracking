<?php

namespace BotbleServerSideTracking\Plugin\Tests\Feature;

use Botble\Base\Supports\BaseTestCase;
use BotbleServerSideTracking\Plugin\Support\TrackingSettings;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\View;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The settings page hides controls that cannot have any effect (browser Purchase triggers while Browser Purchase is OFF, the Pixel
 * base / manage-Meta switches while GTM owns the Meta Pixel) and tucks the non-default server Purchase triggers under "Advanced".
 * That is display only: TrackingSettings::save() stores a missing checkbox as OFF, so every hidden input must still be posted.
 * Each test renders the real page, submits its settings form exactly as rendered, and asserts that no stored value changed.
 */
#[RunTestsInSeparateProcesses]
class SettingsPageVisibilityTest extends BaseTestCase
{
    use DatabaseTransactions;

    protected const BROWSER_TRIGGERS = ['browser_purchase_on_payment_completed', 'browser_purchase_on_order_processing', 'browser_purchase_on_order_completed', 'browser_purchase_manual_only', 'browser_purchase_track_free_orders'];

    protected const GTM_IGNORED = ['browser_inject_pixel_base', 'browser_plugin_manage_meta'];

    protected const SERVER_ADVANCED = ['purchase_on_order_processing', 'purchase_on_order_completed', 'purchase_manual_only', 'purchase_track_free_orders'];

    protected function activatePlugins(): void
    {
    }

    public function testBrowserPurchaseOffAndGtmOwningMetaHideTheControlsThatHaveNoEffect(): void
    {
        $page = $this->page(['disable_browser_purchase' => true, 'strip_native_meta_pixel' => true]);

        foreach (array_merge(self::BROWSER_TRIGGERS, self::GTM_IGNORED) as $key) {
            $this->assertTrue($this->hidden($page, $key), $key . ' is hidden');
        }

        $this->assertStringContainsString('Browser Purchase is OFF, so the browser Purchase triggers have no effect', $this->visibleText($page));
        $this->assertStringContainsString('Google Tag Manager owns the browser Meta Pixel, so', $this->visibleText($page));
        $this->assertStringNotContainsString('Prevent duplicate Browser Purchase', $this->visibleText($page), 'browser-only built-in protection is hidden with its switch');
        $this->assertStringNotContainsString('arm-browser-purchase', $page->saveHTML(), 'the Arm tool is not offered while Browser Purchase is OFF');

        foreach (['enabled', 'environment', 'enable_event_logs', 'meta_enabled', 'meta_server_page_view', 'meta_server_view_content', 'meta_server_add_to_cart',
            'meta_server_initiate_checkout', 'meta_server_purchase', 'purchase_on_payment_completed', 'browser_purchase', 'strip_native_meta_pixel', 'dedupe_gtm_loader',
            'browser_inject_events', 'browser_add_event_id', 'browser_send_server_copy', 'secret_endpoint_token', 'allowed_domains', 'require_json_post'] as $key) {
            $this->assertFalse($this->hidden($page, $key), $key . ' stays visible');
        }
    }

    public function testBrowserPurchaseOnAndNativePixelShowEverything(): void
    {
        $page = $this->page(['disable_browser_purchase' => false, 'strip_native_meta_pixel' => false]);

        foreach (array_merge(self::BROWSER_TRIGGERS, self::GTM_IGNORED) as $key) {
            $this->assertFalse($this->hidden($page, $key), $key . ' is visible');
        }

        $this->assertStringNotContainsString('Browser Purchase is OFF', $this->visibleText($page));
        $this->assertStringNotContainsString('Google Tag Manager owns the browser Meta Pixel, so', $this->visibleText($page));
        $this->assertStringContainsString('Prevent duplicate Browser Purchase', $this->visibleText($page));
        $this->assertStringContainsString('arm-browser-purchase', $page->saveHTML());
    }

    public function testNonDefaultServerTriggersAreUnderAdvancedWhichOpensWhenOneIsOn(): void
    {
        $closed = $this->page([]);
        $advanced = (new DOMXPath($closed))->query('//details[@id="sst-advanced-server-purchase-protection"]')->item(0);

        $this->assertInstanceOf(DOMElement::class, $advanced);
        $this->assertFalse($advanced->hasAttribute('open'), 'closed while every advanced trigger is off (the defaults)');

        foreach (self::SERVER_ADVANCED as $key) {
            $this->assertTrue($this->inside($closed, $key, $advanced), $key . ' is under Advanced');
        }

        $this->assertFalse($this->inside($closed, 'purchase_on_payment_completed', $advanced), 'the normal trigger stays in the main list');

        foreach (self::SERVER_ADVANCED as $key) {
            $open = $this->page([$key => true]);
            $this->assertTrue((new DOMXPath($open))->query('//details[@id="sst-advanced-server-purchase-protection"]')->item(0)->hasAttribute('open'), 'Advanced opens when ' . $key . ' is on');
        }
    }

    /**
     * The guarantee: hiding is display only. Every combination of the controlling switches and of the hidden values themselves,
     * submitted exactly as rendered, stores back the very same settings.
     */
    public function testSavingThePageUnchangedNeverChangesAStoredValue(): void
    {
        foreach ([true, false] as $browserOff) {
            foreach ([true, false] as $gtmOwns) {
                foreach ([true, false] as $hiddenValue) {
                    $stored = ['disable_browser_purchase' => $browserOff, 'strip_native_meta_pixel' => $gtmOwns]
                        + array_fill_keys(array_merge(self::BROWSER_TRIGGERS, self::GTM_IGNORED, self::SERVER_ADVANCED), $hiddenValue);

                    $page = $this->page($stored);
                    $settings = app(TrackingSettings::class);
                    $before = $this->normalized($settings);

                    $settings->save($this->submit($page));

                    $this->assertSame($before, $this->normalized($settings), sprintf('browser off=%d, gtm owns=%d, hidden values=%d', $browserOff, $gtmOwns, $hiddenValue));
                }
            }
        }
    }

    public function testNoSettingsInputIsDisabled(): void
    {
        $page = $this->page(['disable_browser_purchase' => true, 'strip_native_meta_pixel' => true]);

        foreach ((new DOMXPath($page))->query('//form[contains(@action, "/settings") and not(contains(@action, "/test")) and not(contains(@action, "arm-browser-purchase"))]//*[@name][@disabled]') as $node) {
            $this->fail($node->getAttribute('name') . ' is disabled: a disabled input is not posted and would be saved as OFF');
        }

        $this->addToAssertionCount(1);
    }

    /* ---------------------------------------------------------------------- helpers */

    protected function page(array $overrides): DOMDocument
    {
        $defaults = [
            'enabled' => true, 'meta_enabled' => true, 'secret_endpoint_token' => 'token',
            'disable_browser_purchase' => true, 'strip_native_meta_pixel' => false,
        ];

        foreach ($overrides + $defaults as $key => $value) {
            setting()->set('botble_sst_' . $key, $value);
        }

        $layouts = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sst-layout-' . getmypid();

        if (! is_dir($layouts . '/layouts')) {
            mkdir($layouts . '/layouts', 0777, true);
            file_put_contents($layouts . '/layouts/master.blade.php', "@yield('content')");
        }

        View::prependNamespace('core/base', $layouts);
        request()->setLaravelSession(app('session.store'));

        $html = view('plugins/botble-server-side-tracking::settings.index', [
            'settings' => app(TrackingSettings::class)->forForm(),
            'duplicateRisk' => false,
        ])->render();

        $document = new DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?><html><body>' . $html . '</body></html>');
        libxml_clear_errors();

        return $document;
    }

    protected function row(DOMDocument $page, string $key): DOMElement
    {
        $input = $page->getElementById($key);
        $this->assertInstanceOf(DOMElement::class, $input, $key . ' is rendered');

        $node = $input;

        while ($node && ! ($node instanceof DOMElement && preg_match('/\bcol-md-6\b/', $node->getAttribute('class')))) {
            $node = $node->parentNode;
        }

        return $node;
    }

    protected function hidden(DOMDocument $page, string $key): bool
    {
        return (bool) preg_match('/\bd-none\b/', $this->row($page, $key)->getAttribute('class'));
    }

    protected function inside(DOMDocument $page, string $key, DOMElement $container): bool
    {
        for ($node = $page->getElementById($key); $node; $node = $node->parentNode) {
            if ($node->isSameNode($container)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Stored values as the plugin reads them (bool() for switches, strings otherwise): the form posts numbers as strings, which is how
     * save() has always stored them.
     */
    protected function normalized(TrackingSettings $settings): array
    {
        $values = [];

        foreach ($settings->all() as $key => $value) {
            $values[$key] = is_bool(TrackingSettings::DEFAULTS[$key]) ? $settings->bool($key) : (string) $value;
        }

        return $values;
    }

    /** Text of every element not hidden with d-none. */
    protected function visibleText(DOMDocument $page): string
    {
        $copy = clone $page;

        foreach (iterator_to_array((new DOMXPath($copy))->query('//*[contains(concat(" ", normalize-space(@class), " "), " d-none ")]')) as $node) {
            $node->parentNode->removeChild($node);
        }

        return preg_replace('/\s+/', ' ', $copy->textContent);
    }

    /** What a browser posts for the settings form as rendered: enabled named controls, checkboxes only when checked. */
    protected function submit(DOMDocument $page): array
    {
        $form = (new DOMXPath($page))->query('//form[.//input[@name="browser_purchase"]]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $form);

        $data = [];

        foreach ((new DOMXPath($page))->query('.//*[@name][not(@disabled)]', $form) as $control) {
            $name = $control->getAttribute('name');

            if ($control->nodeName === 'input' && $control->getAttribute('type') === 'checkbox') {
                if ($control->hasAttribute('checked')) {
                    $data[$name] = $control->getAttribute('value');
                }
            } elseif ($control->nodeName === 'select') {
                foreach ($control->getElementsByTagName('option') as $option) {
                    if ($option->hasAttribute('selected')) {
                        $data[$name] = $option->getAttribute('value');
                    }
                }
            } elseif ($control->nodeName === 'textarea') {
                $data[$name] = $control->textContent;
            } else {
                $data[$name] = $control->getAttribute('value');
            }
        }

        return $data;
    }
}
