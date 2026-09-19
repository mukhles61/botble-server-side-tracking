<?php

namespace BotbleServerSideTracking\Plugin\Services;

use BotbleServerSideTracking\Plugin\Support\TrackingSettings;

/**
 * Stops Meta's own pixel from adding an extra, un-paired PageView every time a page calls history.pushState.
 *
 * Why it matters: fbevents.js watches history.pushState and, by itself, sends a NEW PageView (with its own generated
 * event ID) on every call. Botble's storefront calls pushState without loading a page -- product swatches and options
 * (change-product-swatches.js, change-product-options.js) and listing filters (front-ecommerce.js) -- so one visit can
 * produce several browser PageViews. None of them carries this plugin's page_view event ID, so none can be paired with
 * the server copy and Meta counts each as an extra PageView.
 *
 * The switch is Meta's documented `fbq.disablePushState = true`. It only works when it is set before the pixel
 * initialises (setting it afterwards is ignored -- verified against the live pixel), and the pixel is created later, by
 * Google Tag Manager or by another snippet. So this prints a tiny script at the very top of <head> that sets the flag on
 * the fbq function the moment anything assigns it, whoever creates it and whenever. It never creates fbq, never wraps
 * it, and never fires an event.
 *
 * Real page loads are unaffected: the load PageView is a normal fbq('track', 'PageView') call, not a history change.
 */
class MetaPixelHistoryGuard
{
    /**
     * Before every other header callback: it must run ahead of the GTM loader and any Pixel code.
     */
    public const PRIORITY = 1;

    public function __construct(protected TrackingSettings $settings)
    {
    }

    public function enabled(): bool
    {
        return $this->settings->bool('enabled')
            && $this->settings->bool('meta_enabled')
            && $this->settings->bool('meta_disable_history_pageview');
    }

    /**
     * THEME_FRONT_HEADER / ecommerce_checkout_header: prepend the guard once.
     */
    public function prepend(?string $html): ?string
    {
        if (! $this->enabled()) {
            return $html;
        }

        return $this->script() . $html;
    }

    /**
     * No `//` comments and every statement ends with a semicolon: the optimize package removes every newline.
     */
    public function script(): string
    {
        return '<script>(function () {'
            . ' var pixel = window.fbq;'
            . ' function guard(fn) { if (typeof fn === "function") { fn.disablePushState = true; } }'
            . ' guard(pixel);'
            . ' try {'
            . ' Object.defineProperty(window, "fbq", { configurable: true, enumerable: true,'
            . ' get: function () { return pixel; },'
            . ' set: function (value) { pixel = value; guard(value); } });'
            . ' } catch (error) {}'
            . ' })();</script>';
    }
}
