<?php

namespace BotbleServerSideTracking\Plugin\Http\Controllers;

use Botble\Base\Http\Controllers\BaseController;
use BotbleServerSideTracking\Plugin\Models\EventLog;
use BotbleServerSideTracking\Plugin\Models\TrackingPayload;
use BotbleServerSideTracking\Plugin\Services\LicenseService;
use Carbon\Carbon;

class DashboardController extends BaseController
{
    public function index(LicenseService $license)
    {
        $license->checkRemoteIfDue();

        page_title()->setTitle('Botble Server Side Tracking');

        $today = Carbon::today();
        $cards = [
            'events_today' => EventLog::query()->whereDate('created_at', $today)->count(),
            'meta_success' => EventLog::query()->where('platform', 'meta')->where('success', true)->count(),
            'ga4_success' => EventLog::query()->where('platform', 'ga4')->where('success', true)->count(),
            'failed' => EventLog::query()->where('success', false)->where('duplicate_skipped', false)->count(),
            'pending_payloads' => TrackingPayload::query()->where('status', 'pending')->count(),
            'purchases_sent' => EventLog::query()->whereIn('event_name', ['Purchase', 'purchase'])->where('success', true)->where('duplicate_skipped', false)->count(),
            'duplicates_skipped' => EventLog::query()->where('duplicate_skipped', true)->count(),
        ];

        $logs = EventLog::query()->latest()->limit(10)->get();

        $licenseWarning = $license->warning();

        return view('plugins/botble-server-side-tracking::dashboard.index', compact('cards', 'logs', 'licenseWarning'));
    }
}
