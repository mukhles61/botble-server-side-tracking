<?php

namespace BotbleServerSideTracking\Plugin\Services;

use BotbleServerSideTracking\Plugin\Support\TrackingSettings;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class LicenseService
{
    protected TrackingSettings $settings;

    public function __construct(TrackingSettings $settings)
    {
        $this->settings = $settings;
    }

    public function shouldCheckRemote(): bool
    {
        $lastCheckedAt = $this->settings->get('last_checked_at');

        if (! $lastCheckedAt) {
            return true;
        }

        try {
            $lastCheckedAt = Carbon::parse($lastCheckedAt);
        } catch (\Throwable) {
            return true;
        }

        $hours = TrackingSettings::LICENSE_POLICY_DEFAULTS['check_interval_hours'];

        return $lastCheckedAt->lte(Carbon::now()->subHours($hours));
    }

    public function checkRemoteIfDue(): void
    {
        if (! $this->shouldCheckRemote()) {
            return;
        }

        try {
            $this->checkRemote();
        } catch (\Throwable $e) {
            Log::error('[SST License] Remote check failed', [
                'message' => $e->getMessage(),
            ]);
        }
    }

    public function checkRemote(): void
    {
        $server = $this->settings->get('license_server_url');
        $key = $this->settings->get('license_key');
        $email = $this->settings->get('license_email');
        $domain = request()->getHost();

        if (! $server || ! $key || ! $email) {
            return;
        }

        $response = Http::timeout(
            TrackingSettings::LICENSE_POLICY_DEFAULTS['request_timeout_seconds']
        )->post($server . '/api/check', [
            'license_key' => $key,
            'email' => $email,
            'domain' => $domain,
            'product' => TrackingSettings::PRODUCT_SLUG,
        ]);

        if (! $response->successful()) {
            throw new \RuntimeException('License server unreachable');
        }

        $data = $response->json();

        setting()->set([
            TrackingSettings::PREFIX . 'license_status' => $data['status'] ?? 'inactive',
            TrackingSettings::PREFIX . 'license_message' => $data['message'] ?? '',
            TrackingSettings::PREFIX . 'expires_at' => $data['expires_at'] ?? '',
            TrackingSettings::PREFIX . 'last_checked_at' => now()->toDateTimeString(),
            TrackingSettings::PREFIX . 'last_successful_check_at' => now()->toDateTimeString(),
        ])->save();
    }

    public function warning(): ?string
    {
        return null;
    }

    public function graceStatus(): array
    {
        return [];
    }

    public function canTrack(): bool
    {
        return true;
    }

    public function activate(): array
    {
        try {
            $this->checkRemote();

            return [
                'success' => true,
                'message' => 'License activated.',
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        }
    }

    public function refresh(): array
    {
        try {
            $this->checkRemote();

            return [
                'success' => true,
                'message' => 'License refreshed.',
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        }
    }

    public function deactivate(): array
    {
        return [
            'success' => true,
            'message' => 'License deactivated.',
        ];
    }


}