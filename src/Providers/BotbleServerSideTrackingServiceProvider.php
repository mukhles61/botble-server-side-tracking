<?php

namespace BotbleServerSideTracking\Plugin\Providers;

use App\Http\Middleware\VerifyCsrfToken;
use Botble\Base\Facades\DashboardMenu;
use Botble\Base\Supports\ServiceProvider;
use Botble\Base\Traits\LoadAndPublishDataTrait;
use Botble\Ecommerce\Events\OrderPlacedEvent;
use Botble\Ecommerce\Models\Order;
use Botble\Payment\Models\Payment;
use BotbleServerSideTracking\Plugin\Listeners\SaveOrderTrackingPayload;
use BotbleServerSideTracking\Plugin\Console\Commands\LicenseCheckCommand;
use BotbleServerSideTracking\Plugin\Observers\OrderObserver;
use BotbleServerSideTracking\Plugin\Observers\PaymentObserver;
use BotbleServerSideTracking\Plugin\Services\FrontendScriptRenderer;
use Illuminate\Console\Scheduling\Schedule;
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

        $this
            ->setNamespace('plugins/botble-server-side-tracking')
            ->loadAndPublishConfigurations(['permissions'])
            ->loadAndPublishViews()
            ->loadAndPublishTranslations()
            ->loadRoutes()
            ->loadMigrations();

        if ($this->app->runningInConsole()) {
            $this->commands([LicenseCheckCommand::class]);
        }

        $this->app->afterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('botble-sst:license-check')->daily();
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
                ['dashboard', 'Dashboard', 'ti ti-dashboard', 1],
                ['logs', 'Logs', 'ti ti-list-details', 2],
                ['settings', 'Settings', 'ti ti-settings', 3],
                ['license', 'License', 'ti ti-key', 4],
            ] as [$route, $name, $icon, $priority]) {
                DashboardMenu::registerItem([
                    'id' => 'cms-plugins-botble-server-side-tracking-' . $route,
                    'priority' => $priority,
                    'parent_id' => 'cms-plugins-botble-server-side-tracking',
                    'name' => $name,
                    'icon' => $icon,
                    'url' => route('botble-server-side-tracking.' . $route),
                    'permissions' => ['botble-server-side-tracking.' . ($route === 'dashboard' ? 'dashboard' : $route)],
                ]);
            }
        });

        $this->app->booted(function (): void {
            Event::listen(OrderPlacedEvent::class, SaveOrderTrackingPayload::class);

            if (is_plugin_active('payment')) {
                Payment::observe(PaymentObserver::class);
            }

            Order::observe(OrderObserver::class);

            $this->registerFrontendHooks();
        });
    }

    protected function registerFrontendHooks(): void
    {
        $render = fn (?string $html): string => (string) $html . app(FrontendScriptRenderer::class)->render();

        if (defined('THEME_FRONT_FOOTER')) {
            add_filter(THEME_FRONT_FOOTER, $render, 980);
        }

        add_filter('ecommerce_checkout_footer', $render, 980);
    }
}
