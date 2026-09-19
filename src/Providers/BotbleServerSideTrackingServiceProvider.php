<?php

namespace BotbleServerSideTracking\Plugin\Providers;

use App\Http\Middleware\VerifyCsrfToken;
use Botble\Base\Facades\DashboardMenu;
use Botble\Base\Supports\ServiceProvider;
use Botble\Base\Traits\LoadAndPublishDataTrait;
use Botble\Ecommerce\Events\OrderPlacedEvent;
use Botble\Ecommerce\Models\Order;
use Botble\Ecommerce\Models\Product;
use Botble\Payment\Models\Payment;
use Botble\Theme\Facades\Theme;
use BotbleServerSideTracking\Plugin\Console\Commands\LicenseManagerVerifyCommand;
use BotbleServerSideTracking\Plugin\Listeners\CorrectAddToCartTrackingQuantity;
use BotbleServerSideTracking\Plugin\Listeners\SaveOrderTrackingPayload;
use BotbleServerSideTracking\Plugin\Listeners\SendPurchaseForFreeOrder;
use BotbleServerSideTracking\Plugin\Listeners\SendPurchaseOnInstantPayment;
use BotbleServerSideTracking\Plugin\Observers\OrderObserver;
use BotbleServerSideTracking\Plugin\Observers\PaymentObserver;
use BotbleServerSideTracking\Plugin\Services\FrontendScriptRenderer;
use BotbleServerSideTracking\Plugin\Services\GtmLoaderDeduplicator;
use BotbleServerSideTracking\Plugin\Services\MetaPixelHistoryGuard;
use BotbleServerSideTracking\Plugin\Services\NativeMetaPixelSuppressor;
use BotbleServerSideTracking\Plugin\Services\PageEvents;
use BotbleServerSideTracking\Plugin\Services\ProductViewsPanelRenderer;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Event;

class BotbleServerSideTrackingServiceProvider extends ServiceProvider
{
    use LoadAndPublishDataTrait;

    public function boot(): void
    {
        if (! is_plugin_active('ecommerce')) {
            return;
        }

        VerifyCsrfToken::except('botble-server-side-tracking/event');

        // Meta's pixel and Google Analytics write these cookies from JavaScript, in the clear. Laravel's
        // EncryptCookies drops any cookie it cannot decrypt, so $request->cookie() returned null for them and
        // no server event ever carried fbp / fbc / _ga.
        EncryptCookies::except(['_fbp', '_fbc', '_ga']);

        // Meta's pixel and Google Analytics write these cookies from JavaScript, in the clear. Laravel's
        // EncryptCookies drops any cookie it cannot decrypt, so ->cookie() returned null for them and
        // no server event ever carried fbp / fbc / _ga.
        EncryptCookies::except(['_fbp', '_fbc', '_ga']);

        $this
            ->setNamespace('plugins/botble-server-side-tracking')
            ->loadAndPublishConfigurations(['permissions', 'license-manager'])
            ->loadAndPublishViews()
            ->loadAndPublishTranslations()
            ->loadRoutes()
            ->loadMigrations();

        $this->commands([
            LicenseManagerVerifyCommand::class,
        ]);

        // Cached is_active is what feature gates should read -- this is the
        // only place verify() is called outside of an explicit admin action.
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('botble-server-side-tracking:license-verify')->hourly()->withoutOverlapping();
        });

        DashboardMenu::default()->beforeRetrieving(function (): void {
            DashboardMenu::registerItem([
                'id' => 'cms-plugins-botble-server-side-tracking',
                'priority' => 6,
                'parent_id' => null,
                'name' => 'Botble Server Side Tracking',
                'icon' => 'ti ti-chart-arrows-vertical',
                'url' => route('botble-server-side-tracking.dashboard'),
                'permissions' => ['botble-server-side-tracking.dashboard'],
            ]);

            foreach ([
                ['dashboard', 'Dashboard', 'ti ti-dashboard', 1, 'dashboard'],
                ['views-analytics', 'Views Analytics', 'ti ti-chart-histogram', 2, 'views-analytics'],
                ['logs', 'Logs', 'ti ti-list-details', 3, 'logs'],
                ['settings', 'Settings', 'ti ti-settings', 4, 'settings'],
                ['license', 'License & Updates', 'ti ti-license', 5, 'settings'],
            ] as [$route, $name, $icon, $priority, $permission]) {
                DashboardMenu::registerItem([
                    'id' => 'cms-plugins-botble-server-side-tracking-' . $route,
                    'priority' => $priority,
                    'parent_id' => 'cms-plugins-botble-server-side-tracking',
                    'name' => $name,
                    'icon' => $icon,
                    'url' => route('botble-server-side-tracking.' . $route),
                    'permissions' => ['botble-server-side-tracking.' . $permission],
                ]);
            }
        });

        $this->app->booted(function (): void {
            Event::listen(OrderPlacedEvent::class, SaveOrderTrackingPayload::class);
            Event::listen(OrderPlacedEvent::class, SendPurchaseOnInstantPayment::class);
            Event::listen(OrderPlacedEvent::class, SendPurchaseForFreeOrder::class);
            Event::listen(RequestHandled::class, CorrectAddToCartTrackingQuantity::class);

            if (is_plugin_active('payment')) {
                Payment::observe(PaymentObserver::class);
            }

            Order::observe(OrderObserver::class);

            $this->registerFrontendHooks();
            $this->registerGtmScriptOverride();
            $this->registerAdminHooks();
        });
    }

    /**
     * EcommerceHelper::viewPath() resolves "<active theme>::views.ecommerce.<view>"
     * before falling back to the ecommerce plugin's own view, and prependNamespace()
     * puts this plugin's directory first in that namespace, so
     * resources/views/theme-overrides/views/ecommerce/includes/gtm-script.blade.php
     * supersedes the core GTM browser script -- no core plugin or theme file is edited.
     *
     * The core script's `//` comments break once the optimize package collapses the
     * page onto one line (ecommerce 3.11.10), which silently kills every client-side
     * GTM event; see the override view's header for the rules that keep it safe.
     */
    protected function registerGtmScriptOverride(): void
    {
        $this->app['view']->prependNamespace(
            Theme::getThemeNamespace(),
            __DIR__ . '/../../resources/views/theme-overrides'
        );
    }

    protected function registerFrontendHooks(): void
    {
        $render = fn (?string $html): string => (string) $html . app(FrontendScriptRenderer::class)->render();

        if (defined('THEME_FRONT_FOOTER')) {
            add_filter(THEME_FRONT_FOOTER, $render, 980);
        }

        add_filter('ecommerce_checkout_footer', $render, 980);

        // The ecommerce checkout layout prints the GTM loader in <head> and again in the footer;
        // see GtmLoaderDeduplicator. Both passes run after every core callback.
        add_filter(
            'ecommerce_checkout_header',
            fn (?string $html): ?string => app(GtmLoaderDeduplicator::class)->rememberLoaderEmittedByHeader($html),
            GtmLoaderDeduplicator::PRIORITY
        );

        add_filter(
            'ecommerce_checkout_footer',
            fn (?string $html): ?string => app(GtmLoaderDeduplicator::class)->removeLoaderRepeatedByFooter($html),
            GtmLoaderDeduplicator::PRIORITY
        );

        // Meta's pixel sends an extra PageView on every history.pushState; the storefront calls pushState for swatches,
        // options and filters. See MetaPixelHistoryGuard.
        add_filter(
            array_filter([defined('THEME_FRONT_HEADER') ? THEME_FRONT_HEADER : null, 'ecommerce_checkout_header']),
            fn (?string $html): ?string => app(MetaPixelHistoryGuard::class)->prepend($html),
            MetaPixelHistoryGuard::PRIORITY
        );

        // GTM is the browser Meta owner: drop Botble's native Pixel copy (opt-in, see NativeMetaPixelSuppressor).
        add_filter(
            array_filter([defined('THEME_FRONT_HEADER') ? THEME_FRONT_HEADER : null, 'ecommerce_checkout_header']),
            fn (?string $html): ?string => app(NativeMetaPixelSuppressor::class)->stripHeader($html),
            NativeMetaPixelSuppressor::PRIORITY
        );

        add_filter(
            array_filter([defined('THEME_FRONT_FOOTER') ? THEME_FRONT_FOOTER : null, 'ecommerce_checkout_footer']),
            fn (?string $html): ?string => app(NativeMetaPixelSuppressor::class)->stripFooter($html),
            NativeMetaPixelSuppressor::PRIORITY
        );

        // One canonical event_id per ViewContent / InitiateCheckout / Purchase, shared by the dataLayer event
        // (GTM Meta tag) and the server copy. See PageEvents.
        add_action(
            BASE_ACTION_PUBLIC_RENDER_SINGLE,
            function ($screen, $object): void {
                if ($screen === PRODUCT_MODULE_SCREEN_NAME && $object instanceof Product) {
                    app(PageEvents::class)->viewContent($object);
                }
            },
            20,
            2
        );

        add_filter(
            'ecommerce.google_tag_manager.push_event',
            fn ($data, $event) => app(PageEvents::class)->enrichDataLayer((array) $data, (string) $event),
            20,
            2
        );
    }

    /**
     * core_layout_after_content fires on every admin page (see
     * platform/core/base/resources/views/layouts/master.blade.php) -- the
     * renderer itself checks Route::currentRouteName() and no-ops
     * everywhere except the product view page, so this is a genuine no-op
     * cost elsewhere, not a hidden global side effect.
     */
    protected function registerAdminHooks(): void
    {
        add_filter(
            'core_layout_after_content',
            fn (?string $html): string => app(ProductViewsPanelRenderer::class)->append($html),
            999
        );
    }
}
