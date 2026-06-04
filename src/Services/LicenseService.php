<?php

namespace BotbleServerSideTracking\Plugin\Services;

use BotbleServerSideTracking\Plugin\Support\TrackingSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class LicenseService
{
    public const DENY_STATUSES = [
        'inactive',
        'invalid',
        'expired',
        'suspended',
        'domain_not_activated',
        'domain_mismatch',
        'product_inactive',
        'activation_limit_reached',
    ];

    public function __construct(protected TrackingSettings $settings)
    {
    }

    public function shouldCheckRemote(): bool
    {
        $lastCheckedAt = $this->date('last_checked_at');

        if (! $lastCheckedAt) {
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
            $this->refresh();
        } catch (\Throwable $exception) {
            Log::warning('Botble SST license due-check failed.', ['error' => $exception->getMessage()]);
        }
    }

    public function activate(): array
    {
        return $this->post('activate');
    }

    public function refresh(): array
    {
        return $this->post('check');
    }

    public function check(): array
    {
        return $this->refresh();
    }

    public function deactivate(): array
    {
        $result = $this->post('deactivate');

        if (($result['success'] ?? false) === true) {
            $this->saveState([
                'license_status' => 'inactive',
                'activation_id' => '',
                'license_message' => $result['message'] ?? 'License deactivated.',
            ]);
        }

        return $result;
    }

    public function canTrack(): bool
    {
        if (! $this->licenseRequired()) {
            return true;
        }

        if (! trim((string) $this->settings->get('license_key'))) {
            return false;
        }

        $status = $this->status();

        if ($status === 'active') {
            return true;
        }

        if ($status === 'grace') {
            return $this->lastSuccessWithin('hard_stop_days');
        }

        return false;
    }

    public function getStatus(): array
    {
        $canTrack = $this->canTrack();

        return [
            'status' => $this->status(),
            'can_track' => $canTrack,
            'message' => (string) $this->settings->get('license_message', ''),
            'licensed_domain' => (string) $this->settings->get('licensed_domain', ''),
            'activation_id' => (string) $this->settings->get('activation_id', ''),
            'expires_at' => (string) $this->settings->get('expires_at', ''),
            'lifetime' => $this->settings->bool('lifetime'),
            'activation_limit' => $this->settings->get('activation_limit', ''),
            'activations_used' => $this->settings->get('activations_used', ''),
            'last_checked_at' => (string) $this->settings->get('last_checked_at', ''),
            'last_successful_check_at' => (string) $this->settings->get('last_successful_check_at', ''),
            'skip_reason' => $canTrack ? null : $this->skipReason(),
        ];
    }

    public function skipReason(): string
    {
        $status = $this->status();

        if ($status === 'grace' && ! $this->lastSuccessWithin('hard_stop_days')) {
            return 'license_grace_expired';
        }

        return match ($status) {
            'invalid' => 'license_invalid',
            'expired' => 'license_expired',
            'suspended' => 'license_suspended',
            'domain_not_activated', 'domain_mismatch', 'product_inactive', 'activation_limit_reached' => 'license_invalid',
            default => 'license_inactive',
        };
    }

    public function warning(): ?string
    {
        $status = $this->status();
        $lastSuccess = $this->settings->get('last_successful_check_at');

        if ($status === 'active') {
            return null;
        }

        if ($status === 'grace') {
            if (! $this->lastSuccessWithin('hard_stop_days')) {
                return 'Grace period expired. Tracking is disabled. Last successful check: ' . ($lastSuccess ?: 'never') . '.';
            }

            return 'License server unreachable. Tracking is running in grace period. Last successful check: ' . ($lastSuccess ?: 'never') . '.';
        }

        if (! trim((string) $this->settings->get('license_key'))) {
            return 'License not activated. Tracking is disabled.';
        }

        return trim((string) $this->settings->get('license_message')) ?: 'License is not active. Tracking is disabled.';
    }

    public function graceStatus(): string
    {
        if ($this->status() !== 'grace') {
            return 'Not in grace period';
        }

        return $this->lastSuccessWithin('hard_stop_days') ? 'Within hard-stop window' : 'Expired';
    }

    protected function post(string $endpoint): array
    {
        if (! trim((string) $this->settings->get('license_key'))) {
            $this->saveState([
                'license_status' => 'inactive',
                'license_message' => 'License key is required.',
                'last_checked_at' => Carbon::now()->toDateTimeString(),
            ]);

            return ['success' => false, 'status' => 'inactive', 'message' => 'License key is required.'];
        }

        $server = $this->licenseServerUrl();

        if (! $server) {
            $this->saveState([
                'license_status' => 'inactive',
                'license_message' => 'License server URL is required.',
                'last_checked_at' => Carbon::now()->toDateTimeString(),
            ]);

            return ['success' => false, 'status' => 'inactive', 'message' => 'License server URL is required.'];
        }

        $payload = $this->payload($endpoint);
        $now = Carbon::now()->toDateTimeString();

        try {
            $response = Http::timeout(TrackingSettings::LICENSE_POLICY_DEFAULTS['request_timeout_seconds'])
                ->acceptJson()
                ->post($server . '/api/license/' . $endpoint, $payload);

            if ($response->serverError()) {
                return $this->handleUnavailable($endpoint, $now, 'License server returned HTTP ' . $response->status() . '.');
            }

            $body = $response->json() ?: [];

            if ($response->successful() && ($body['success'] ?? false) === true && ($body['status'] ?? null) === 'active') {
                $this->saveSuccessfulResponse($body, $now);

                return $body;
            }

            $status = $this->normalizeStatus((string) ($body['status'] ?? $body['error_code'] ?? 'invalid'));
            $this->saveState([
                'license_status' => $status,
                'license_message' => $body['message'] ?? 'License check failed.',
                'last_checked_at' => $now,
            ]);

            return $body + ['success' => false, 'status' => $status];
        } catch (\Throwable $exception) {
            Log::warning('Botble SST license server unavailable.', ['endpoint' => $endpoint, 'error' => $exception->getMessage()]);

            return $this->handleUnavailable($endpoint, $now, 'License server unreachable.');
        }
    }

    protected function handleUnavailable(string $endpoint, string $now, string $message): array
    {
        Log::warning('Botble SST license server unavailable.', ['endpoint' => $endpoint, 'message' => $message]);

        $status = $this->date('last_successful_check_at') ? 'grace' : 'inactive';
        $graceMessage = $this->lastSuccessWithin('grace_period_days')
            ? 'Grace period is active.'
            : ($this->lastSuccessWithin('hard_stop_days') ? 'Grace period exceeded; hard-stop window is active.' : 'Grace period expired.');

        $this->saveState([
            'license_status' => $status,
            'license_message' => $message . ' ' . $graceMessage,
            'last_checked_at' => $now,
        ]);

        return ['success' => false, 'status' => $status, 'message' => $this->settings->get('license_message')];
    }

    protected function saveSuccessfulResponse(array $body, string $now): void
    {
        $license = (array) ($body['license'] ?? []);

        $this->saveState([
            'license_status' => 'active',
            'license_message' => $body['message'] ?? 'License is active.',
            'activation_id' => $body['activation_id'] ?? $this->settings->get('activation_id', ''),
            'licensed_domain' => $license['domain'] ?? $this->getDomain(),
            'expires_at' => $license['expires_at'] ?? '',
            'lifetime' => (bool) ($license['lifetime'] ?? false),
            'activation_limit' => $license['activation_limit'] ?? '',
            'activations_used' => $license['activations_used'] ?? '',
            'last_checked_at' => $now,
            'last_successful_check_at' => $now,
        ]);
    }

    protected function payload(string $endpoint): array
    {
        $payload = [
            'license_key' => trim((string) $this->settings->get('license_key')),
            'product_slug' => $this->productSlug(),
            'domain' => $this->getDomain(),
        ];

        if ($endpoint === 'deactivate') {
            return $payload;
        }

        $payload['site_url'] = url('/');
        $payload['plugin_version'] = $this->pluginVersion();

        if ($endpoint === 'check' && $this->settings->get('activation_id')) {
            $payload['activation_id'] = $this->settings->get('activation_id');
        }

        return $payload;
    }

    protected function saveState(array $values): void
    {
        $data = [];

        foreach ($values as $key => $value) {
            $data[TrackingSettings::PREFIX . $key] = $value;
        }

        setting()->set($data)->save();
    }

    protected function normalizeStatus(string $status): string
    {
        $status = Str::of($status)->replace('license_', '')->replace('invalid_license', 'invalid')->toString();

        return match ($status) {
            'inactive' => 'inactive',
            'expired' => 'expired',
            'suspended' => 'suspended',
            'canceled' => 'suspended',
            'domain_not_activated', 'domain_mismatch' => 'domain_not_activated',
            'product_inactive', 'product_not_found' => 'product_inactive',
            'activation_limit_reached' => 'activation_limit_reached',
            default => 'invalid',
        };
    }

    protected function lastSuccessWithin(string $settingKey): bool
    {
        $lastSuccessful = $this->date('last_successful_check_at');

        if (! $lastSuccessful) {
            return false;
        }

        return $lastSuccessful->gt(Carbon::now()->subDays(TrackingSettings::LICENSE_POLICY_DEFAULTS[$settingKey]));
    }

    protected function date(string $key): ?Carbon
    {
        $value = $this->settings->get($key);

        if (! $value) {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    protected function status(): string
    {
        return (string) ($this->settings->get('license_status', 'inactive') ?: 'inactive');
    }

    public function getDomain(): string
    {
        return $this->normalizeDomain((string) parse_url(url('/'), PHP_URL_HOST));
    }

    public function normalizeDomain(string $domain): string
    {
        $domain = trim(Str::lower($domain));

        if (str_contains($domain, '://')) {
            $domain = (string) parse_url($domain, PHP_URL_HOST);
        }

        $domain = preg_replace('/:\d+$/', '', $domain) ?: $domain;

        return preg_replace('/^www\./', '', $domain) ?: $domain;
    }

    protected function pluginVersion(): string
    {
        $file = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'VERSION';

        return is_file($file) ? trim((string) file_get_contents($file)) : '1.0.0';
    }

    protected function isLocalOrDev(): bool
    {
        return app()->environment(['local', 'development', 'testing']);
    }

    protected function licenseRequired(): bool
    {
        if (! $this->isLocalOrDev()) {
            return true;
        }

        return $this->settings->bool('license_enabled', true);
    }

    protected function licenseServerUrl(): string
    {
        return rtrim((string) config('botble-server-side-tracking.license_server_url', TrackingSettings::LICENSE_SERVER_URL), '/') ?: TrackingSettings::LICENSE_SERVER_URL;
    }

    protected function productSlug(): string
    {
        return (string) config('botble-server-side-tracking.product_slug', TrackingSettings::PRODUCT_SLUG) ?: TrackingSettings::PRODUCT_SLUG;
    }
}
