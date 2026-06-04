<?php

namespace BotbleServerSideTracking\Plugin\Http\Controllers;

use Botble\Base\Http\Controllers\BaseController;
use BotbleServerSideTracking\Plugin\Services\LicenseService;
use BotbleServerSideTracking\Plugin\Support\TrackingSettings;
use Illuminate\Http\Request;

class LicenseController extends BaseController
{
    public function edit(TrackingSettings $settings, LicenseService $license)
    {
        $license->checkRemoteIfDue();

        page_title()->setTitle('Server Side Tracking License');

        return view('plugins/botble-server-side-tracking::license.index', [
            'settings' => $settings->all(),
            'warning' => $license->warning(),
            'graceStatus' => $license->graceStatus(),
            'canTrack' => $license->canTrack(),
        ]);
    }

    public function update(Request $request, TrackingSettings $settings)
    {
        $data = [];

        foreach ($request->only([
            'license_key',
            'license_email',
        ]) as $key => $value) {
            $data[TrackingSettings::PREFIX . $key] = $value;
        }

        $data[TrackingSettings::PREFIX . 'license_server_url'] = config('botble-server-side-tracking.license_server_url', TrackingSettings::LICENSE_SERVER_URL);
        $data[TrackingSettings::PREFIX . 'product_slug'] = config('botble-server-side-tracking.product_slug', TrackingSettings::PRODUCT_SLUG);
        $data[TrackingSettings::PREFIX . 'check_interval_hours'] = TrackingSettings::LICENSE_POLICY_DEFAULTS['check_interval_hours'];
        $data[TrackingSettings::PREFIX . 'grace_period_days'] = TrackingSettings::LICENSE_POLICY_DEFAULTS['grace_period_days'];
        $data[TrackingSettings::PREFIX . 'hard_stop_days'] = TrackingSettings::LICENSE_POLICY_DEFAULTS['hard_stop_days'];
        $data[TrackingSettings::PREFIX . 'request_timeout_seconds'] = TrackingSettings::LICENSE_POLICY_DEFAULTS['request_timeout_seconds'];

        if (! app()->environment(['local', 'development', 'testing'])) {
            $data[TrackingSettings::PREFIX . 'license_enabled'] = true;
        }

        if (! $request->filled('license_key')) {
            unset($data[TrackingSettings::PREFIX . 'license_key']);
        }

        setting()->set($data)->save();

        return back()->with('success_msg', 'License settings saved.');
    }

    public function activate(Request $request, TrackingSettings $settings, LicenseService $license)
    {
        $this->update($request, $settings);
        $result = $license->activate();

        return back()->with(($result['success'] ?? false) ? 'success_msg' : 'error_msg', $result['message'] ?? 'License activation finished.');
    }

    public function refresh(LicenseService $license)
    {
        $result = $license->refresh();

        return back()->with(($result['success'] ?? false) ? 'success_msg' : 'error_msg', $result['message'] ?? 'License refresh finished.');
    }

    public function deactivate(LicenseService $license)
    {
        $result = $license->deactivate();

        return back()->with(($result['success'] ?? false) ? 'success_msg' : 'error_msg', $result['message'] ?? 'License deactivation finished.');
    }
}
