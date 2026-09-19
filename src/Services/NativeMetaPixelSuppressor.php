<?php

namespace BotbleServerSideTracking\Plugin\Services;

use Botble\Ecommerce\AdsTracking\FacebookPixel;
use Botble\Ecommerce\Facades\EcommerceHelper;
use BotbleServerSideTracking\Plugin\Support\TrackingSettings;

/**
 * Stops Botble's NATIVE Facebook Pixel (Ecommerce > Settings > Marketing > Facebook Pixel) from creating a
 * second browser Pixel when Google Tag Manager is the store's browser Meta owner and this plugin owns the
 * server copy.
 *
 * Why it matters: Botble prints the native base code in <head> whenever the Pixel ID field is filled -- the
 * "Enable Facebook Pixel" switch is not consulted for that block. That block runs fbq('init') and
 * fbq('track', 'PageView') without an eventID, next to the GTM Meta base tag that does the same, so the page
 * sends an un-paired PageView and Meta can never match it to the server copy.
 *
 * It is opt-in (setting strip_native_meta_pixel) because the plugin cannot know what a GTM container holds:
 * a store whose only browser Pixel is the native one must not lose it. Nothing is removed unless the exact
 * string Botble itself rendered is present, so a Pixel an administrator pasted into the theme is never touched.
 */
class NativeMetaPixelSuppressor
{
    /**
     * After every core callback on both hooks.
     */
    public const PRIORITY = 9999;

    public function __construct(protected TrackingSettings $settings)
    {
    }

    /**
     * THEME_FRONT_HEADER / ecommerce_checkout_header: the native base code.
     */
    public function stripHeader(?string $html): ?string
    {
        $pixelId = get_ecommerce_setting('facebook_pixel_id');

        if ($html === null || ! $pixelId || ! $this->settings->bool('strip_native_meta_pixel')) {
            return $html;
        }

        return str_replace(
            view('plugins/ecommerce::orders.partials.facebook-pixel', ['pixelID' => $pixelId])->render(),
            '',
            $html
        );
    }

    /**
     * THEME_FRONT_FOOTER / ecommerce_checkout_footer: the native ViewContent / AddToCart / InitiateCheckout /
     * Purchase calls, which exist only when "Enable Facebook Pixel" is on. Left in place they would call fbq
     * on the GTM-owned Pixel without an eventID and double every event.
     */
    public function stripFooter(?string $html): ?string
    {
        $pixel = app(FacebookPixel::class);

        if ($html === null || ! $this->settings->bool('strip_native_meta_pixel') || ! $pixel->isEnabled()) {
            return $html;
        }

        foreach ([
            view(EcommerceHelper::viewPath('includes.facebook-pixel-script'))->render(),
            $pixel->render(),
        ] as $nativeOutput) {
            if ($nativeOutput !== '') {
                $html = str_replace($nativeOutput, '', $html);
            }
        }

        return $html;
    }
}
