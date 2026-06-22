<?php

namespace BotbleServerSideTracking\Plugin\Support;

use Illuminate\Support\Str;

class TrackingSettings
{
    public const PREFIX = 'botble_sst_';

    public const LICENSE_SERVER_URL = 'https://license.mshp.me';

    public const PRODUCT_SLUG = 'botble-server-side-tracking';

    /**
     * License policy defaults (used by LicenseService)
     */
    public const LICENSE_POLICY_DEFAULTS = [
        'check_interval_hours' => 24,
        'grace_period_days' => 7,
        'hard_stop_days' => 14,
        'request_timeout_seconds' => 5,
    ];

    /**
     * Keys that are controlled only by license system
     */
    public const LICENSE_KEYS = [
        'license_enabled',
        'license_server_url',
        'license_key',
        'license_email',
        'product_slug',
        'licensed_domain',
        'activation_id',
        'license_status',
        'license_message',
        'expires_at',
        'lifetime',
        'activation_limit',
        'activations_used',
        'last_checked_at',
        'last_successful_check_at',
        'check_interval_hours',
        'grace_period_days',
        'hard_stop_days',
        'request_timeout_seconds',
    ];

    /**
     * Global default settings
     */
    public const DEFAULTS = [
        'enabled' => false,
        'debug_mode' => false,
        'environment' => 'production',
        'log_retention_days' => 30,
        'enable_event_logs' => true,

        // Meta
        'meta_enabled' => false,
        'meta_pixel_id' => '',
        'meta_capi_token' => '',
        'meta_graph_version' => 'v21.0',
        'meta_test_event_code' => '',
        'meta_test_mode' => false,
        'meta_server_page_view' => true,
        'meta_server_view_content' => true,
        'meta_server_add_to_cart' => true,
        'meta_server_initiate_checkout' => true,
        'meta_server_purchase' => true,

        // GA4
        'ga4_enabled' => false,
        'ga4_measurement_id' => '',
        'ga4_api_secret' => '',
        'ga4_debug_mode' => false,
        'ga4_send_purchase' => true,
        'ga4_send_non_purchase_server_events' => false,

        // Purchase logic
        'disable_browser_purchase' => true,
        'purchase_on_payment_completed' => true,
        'purchase_on_order_processing' => false,
        'purchase_on_order_completed' => false,
        'purchase_manual_only' => false,

        // Browser behavior
        'browser_inject_pixel_base' => true,
        'browser_inject_events' => true,
        'browser_add_event_id' => true,
        'browser_send_server_copy' => true,
        'browser_plugin_manage_meta' => true,

        // Security
        'secret_endpoint_token' => '',
        'allowed_domains' => '',
        'require_json_post' => true,
        'block_public_purchase' => true,
        'rate_limit_per_minute' => 60,

        // License
        'license_enabled' => true,
        'license_server_url' => self::LICENSE_SERVER_URL,
        'license_key' => '',
        'license_email' => '',
        'product_slug' => self::PRODUCT_SLUG,
        'licensed_domain' => '',
        'activation_id' => '',
        'license_status' => 'inactive',
        'license_message' => '',
        'expires_at' => '',
        'lifetime' => false,
        'activation_limit' => '',
        'activations_used' => '',
        'last_checked_at' => '',
        'last_successful_check_at' => '',
        'check_interval_hours' => 24,
        'grace_period_days' => 7,
        'hard_stop_days' => 14,
        'request_timeout_seconds' => 5,
    ];

    /**
     * Get all settings with defaults
     */
    public function all(): array
    {
        $values = [];

        foreach (self::DEFAULTS as $key => $default) {
            $values[$key] = setting(self::PREFIX . $key, $default);
        }

        return $values;
    }

    /**
     * Get single setting
     */
    public function get(string $key, mixed $default = null): mixed
    {
        return setting(self::PREFIX . $key, self::DEFAULTS[$key] ?? $default);
    }

    public function bool(string $key, bool $default = false): bool
    {
        return filter_var($this->get($key, $default), FILTER_VALIDATE_BOOL);
    }

    public function int(string $key, int $default = 0): int
    {
        return (int) $this->get($key, $default);
    }

    /**
     * Save settings (license keys excluded)
     */
    public function save(array $input): void
    {
        $data = [];

        foreach (self::DEFAULTS as $key => $default) {
            if (in_array($key, self::LICENSE_KEYS, true)) {
                continue;
            }

            if (is_bool($default)) {
                $data[self::PREFIX . $key] = array_key_exists($key, $input);
                continue;
            }

            if (
                in_array($key, ['meta_capi_token', 'ga4_api_secret', 'license_key'], true)
                && empty($input[$key])
            ) {
                $data[self::PREFIX . $key] = $this->get($key, $default);
                continue;
            }

            $data[self::PREFIX . $key] = $input[$key] ?? $default;
        }

        if (! $data[self::PREFIX . 'secret_endpoint_token']) {
            $data[self::PREFIX . 'secret_endpoint_token'] = Str::random(40);
        }

        setting()->set($data)->save();
    }

    /**
     * Allowed domains list
     */
    public function allowedDomains(): array
    {
        return collect(
            preg_split('/[\r\n,]+/', (string) $this->get('allowed_domains', ''))
        )
            ->map(fn ($domain) => trim(Str::lower($domain)))
            ->filter()
            ->values()
            ->all();
    }
}