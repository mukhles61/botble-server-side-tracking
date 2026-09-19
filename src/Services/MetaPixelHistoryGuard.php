<?php

namespace BotbleServerSideTracking\Plugin\Services;

use BotbleServerSideTracking\Plugin\Support\TrackingSettings;

/**
 * Stops Meta's own pixel from adding an extra, un-paired PageView on history changes it makes up by itself.
 *
 * Two independent mechanisms of fbevents.js (signalsFBEventsSPANavigationUtil.setupSPANavigation) do it:
 *
 *   1. history.pushState / replaceState / popstate. fbevents.js sends a NEW PageView (with its own generated event ID) on
 *      every call. Botble's storefront calls pushState without loading a page -- product swatches and options
 *      (change-product-swatches.js, change-product-options.js) and listing filters (front-ecommerce.js) -- so one visit can
 *      produce several browser PageViews. The switch is Meta's documented `fbq.disablePushState = true`. It only works
 *      when it is set before the pixel initialises (setting it afterwards is ignored -- verified against the live
 *      pixel), and the pixel is created later, by Google Tag Manager or by another snippet. So this prints a tiny script
 *      at the very top of <head> that sets the flag on the fbq function the moment anything assigns it, whoever creates it
 *      and whenever. It never creates fbq and never wraps it.
 *
 *   2. bfcache restore. The same module registers `window.addEventListener('pageshow', e => e.persisted && automaticPageView
 *      .trigger())` OUTSIDE the disablePushState check, so pressing Back / Forward to a page the browser restored from its
 *      back/forward cache sends another PageView (event_id `ob3_plugin-set_...`). The restored page is the very page that
 *      already sent its PageView and its server copy: no script of this plugin runs again, so nothing pairs with it. There is
 *      no Meta switch for this, so the snippet wraps ONLY that one listener as it is registered (recognised by the
 *      `automaticPageView` call it makes) and makes it ignore persisted restores. Every other pageshow listener, every other
 *      event and every fbq call is left exactly as it was; if Meta renames the listener the snippet simply stops matching
 *      (the extra PageView returns, nothing breaks).
 *
 * Neither touches a real page load: the load PageView is a normal fbq('track', 'PageView') call.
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
            . ' try {'
            . ' var listen = window.addEventListener;'
            . ' if (typeof listen === "function") {'
            . ' window.addEventListener = function (type, listener) {'
            . ' var args = Array.prototype.slice.call(arguments);'
            . ' if (type === "pageshow" && typeof listener === "function" && Function.prototype.toString.call(listener).indexOf("automaticPageView") !== -1) {'
            . ' args[1] = function (event) { if (event && event.persisted) { return; } return listener.apply(this, arguments); };'
            . ' }'
            . ' return listen.apply(this, args);'
            . ' };'
            . ' }'
            . ' } catch (error) {}'
            . ' })();</script>';
    }
}
