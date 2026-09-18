<?php

namespace BotbleServerSideTracking\Plugin\Services;

use Botble\Theme\Supports\ThemeSupport;
use BotbleServerSideTracking\Plugin\Support\TrackingSettings;

/**
 * Keeps the Google Tag Manager loader to ONE copy on the ecommerce checkout layout
 * (checkout page and both thank-you pages).
 *
 * Why it is needed: that layout (plugins/ecommerce::orders.master) prints the loader twice.
 *   - <head>:  the `ecommerce_checkout_header` filter calls ThemeSupport::renderGoogleTagManagerScript().
 *   - footer:  GoogleTagManager::pushScriptsToFooter() (and FacebookPixel::pushScriptsToFooter()
 *              when the native pixel is on) prepend SeoHelper::meta()->getAnalytics()->render()
 *              -- a deprecated wrapper around the very same renderer -- to the same callback
 *              that also carries the begin_checkout / purchase dataLayer pushes.
 * Each loader snippet pushes `gtm.js` and injects its own <script src=gtm.js>, so the container
 * initialises twice and every tag on Initialization / All Pages fires twice.
 *
 * Botble's remove_filter() drops a whole hook, and the loader shares its callback with the
 * dataLayer pushes, so the callback cannot be unhooked. Instead this runs after every core
 * callback: the header pass records the exact loader string it contains, and the footer pass
 * removes only that exact string. Everything else in the footer output is left alone.
 *
 * It is a no-op whenever there is nothing to remove: if the header has no loader, or the footer
 * no longer repeats it (e.g. a future Botble fixes the duplicate), or the setting is off. The
 * footer copy is never removed unless the header already emitted the identical loader, so the
 * page can never end up with none.
 *
 * The string is whatever ThemeSupport::renderGoogleTagManagerScript() returns for the current
 * settings, so it works for every renderer type (GTM container, GA gtag, custom snippet) and with
 * debug mode on or off, and contains no site-specific value.
 */
class GtmLoaderDeduplicator
{
    /**
     * Must run after every core callback on both hooks (core uses priorities up to ~1000).
     */
    public const PRIORITY = 9999;

    protected const REQUEST_ATTRIBUTE = 'botble_sst_gtm_loader_emitted';

    public function __construct(protected TrackingSettings $settings)
    {
    }

    /**
     * `ecommerce_checkout_header` pass. Never changes the HTML.
     */
    public function rememberLoaderEmittedByHeader(?string $html): ?string
    {
        $loader = $this->settings->bool('dedupe_gtm_loader') ? ThemeSupport::renderGoogleTagManagerScript() : '';

        // Always (over)written, so state can never leak from an earlier render in a long-lived worker.
        request()->attributes->set(
            self::REQUEST_ATTRIBUTE,
            $loader !== '' && str_contains((string) $html, $loader) ? $loader : ''
        );

        return $html;
    }

    /**
     * `ecommerce_checkout_footer` pass. Removes only repeats of the loader the header already emitted.
     */
    public function removeLoaderRepeatedByFooter(?string $html): ?string
    {
        $loader = (string) request()->attributes->get(self::REQUEST_ATTRIBUTE, '');

        if ($html === null || $loader === '' || ! $this->settings->bool('dedupe_gtm_loader')) {
            return $html;
        }

        return str_replace($loader, '', $html);
    }
}
