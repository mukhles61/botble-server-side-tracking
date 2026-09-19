<?php

use Botble\Base\Facades\AdminHelper;
use App\Http\Middleware\VerifyCsrfToken;
use BotbleServerSideTracking\Plugin\LicenseManager\Http\Middleware\RequireActiveLicense;
use Illuminate\Support\Facades\Route;

Route::group(['namespace' => 'BotbleServerSideTracking\Plugin\Http\Controllers'], function (): void {
    Route::post('botble-server-side-tracking/event', 'BrowserEventController@store')
        ->middleware([
            'web',
            'throttle:' . (int) setting('botble_sst_rate_limit_per_minute', 60) . ',1',
            RequireActiveLicense::class . ':botble-server-side-tracking',
        ])
        ->withoutMiddleware([VerifyCsrfToken::class])
        ->name('botble-server-side-tracking.event');

    AdminHelper::registerRoutes(function (): void {
        Route::group([
            'prefix' => 'botble-server-side-tracking',
            'as' => 'botble-server-side-tracking.',
            'permission' => 'botble-server-side-tracking.dashboard',
        ], function (): void {
            Route::get('dashboard', 'DashboardController@index')->name('dashboard');

            Route::get('views-analytics', [
                'uses' => 'ViewsAnalyticsController@index',
                'as' => 'views-analytics',
                'permission' => 'botble-server-side-tracking.views-analytics',
            ]);

            Route::get('logs', [
                'uses' => 'LogsController@index',
                'as' => 'logs',
                'permission' => 'botble-server-side-tracking.logs',
            ]);
            Route::get('logs/{log}', [
                'uses' => 'LogsController@show',
                'as' => 'logs.show',
                'permission' => 'botble-server-side-tracking.logs',
            ]);
            Route::post('logs/{log}/retry', [
                'uses' => 'LogsController@retry',
                'as' => 'logs.retry',
                'permission' => 'botble-server-side-tracking.logs',
            ]);
            Route::post('logs/{log}/ignore', [
                'uses' => 'LogsController@ignore',
                'as' => 'logs.ignore',
                'permission' => 'botble-server-side-tracking.logs',
            ]);
            Route::delete('logs/{log}', [
                'uses' => 'LogsController@destroy',
                'as' => 'logs.destroy',
                'permission' => 'botble-server-side-tracking.logs',
            ]);
            Route::delete('logs-old', [
                'uses' => 'LogsController@deleteOld',
                'as' => 'logs.delete-old',
                'permission' => 'botble-server-side-tracking.logs',
            ]);

            Route::get('settings', [
                'uses' => 'SettingsController@edit',
                'as' => 'settings',
                'permission' => 'botble-server-side-tracking.settings',
            ]);
            Route::post('settings', [
                'uses' => 'SettingsController@update',
                'as' => 'settings.update',
                'permission' => 'botble-server-side-tracking.settings',
            ]);
            Route::post('settings/test', [
                'uses' => 'SettingsController@test',
                'as' => 'settings.test',
                'permission' => 'botble-server-side-tracking.settings',
            ]);
            Route::post('settings/arm-browser-purchase', [
                'uses' => 'SettingsController@armBrowserPurchase',
                'as' => 'settings.arm-browser-purchase',
                'permission' => 'botble-server-side-tracking.settings',
            ]);

            Route::prefix('license')->group(function (): void {
                Route::get('/', [
                    'as' => 'license',
                    'uses' => 'LicenseManagerController@index',
                    'permission' => 'botble-server-side-tracking.settings',
                ]);

                Route::post('activate', [
                    'as' => 'license.activate',
                    'uses' => 'LicenseManagerController@activate',
                    'permission' => 'botble-server-side-tracking.settings',
                ]);

                Route::post('deactivate', [
                    'as' => 'license.deactivate',
                    'uses' => 'LicenseManagerController@deactivate',
                    'permission' => 'botble-server-side-tracking.settings',
                ]);

                Route::post('reverify', [
                    'as' => 'license.reverify',
                    'uses' => 'LicenseManagerController@reverify',
                    'permission' => 'botble-server-side-tracking.settings',
                ]);

                Route::get('download/{version}', [
                    'as' => 'license.download',
                    'uses' => 'LicenseManagerController@downloadUpdate',
                    'permission' => 'botble-server-side-tracking.settings',
                ]);
            });
        });
    });
});
