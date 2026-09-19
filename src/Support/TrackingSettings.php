<?php

namespace BotbleServerSideTracking\Plugin\Support;

use Illuminate\Support\Str;

class TrackingSettings
{
    public const PREFIX = 'botble_sst_';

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

        // Purchase Protection -- server. Payment confirmed is ALWAYS required for an automatic Purchase (except a free order that
        // 'track free orders' explicitly allows); these switches only choose which additional condition qualifies.
        'purchase_on_payment_completed' => true,
        'purchase_on_order_processing' => false,
        'purchase_on_order_completed' => false,
        'purchase_manual_only' => false,
        'purchase_track_free_orders' => false,

        // Purchase Protection -- browser (same mandatory payment rule, separate switches). disable_browser_purchase is the master switch
        // (stored inverted for compatibility; the settings page shows it as the positive "Browser Purchase" ON/OFF switch).
        'disable_browser_purchase' => true,
        'browser_purchase_on_payment_completed' => true,
        'browser_purchase_on_order_processing' => false,
        'browser_purchase_on_order_completed' => false,
        'browser_purchase_manual_only' => false,
        'browser_purchase_track_free_orders' => false,

        // Browser behavior
        'browser_inject_pixel_base' => true,
        'browser_inject_events' => true,
        'browser_add_event_id' => true,
        'browser_send_server_copy' => true,
        'browser_plugin_manage_meta' => true,
        'dedupe_gtm_loader' => true,
        'strip_native_meta_pixel' => false,
        'meta_disable_history_pageview' => true,

        // Security
        'secret_endpoint_token' => '',
        'allowed_domains' => '',
        'require_json_post' => true,
        'rate_limit_per_minute' => 60,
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
     * The values the settings page shows: everything stored, plus the positive "Browser Purchase" switch (the inverse of the stored
     * disable_browser_purchase flag).
     */
    public function forForm(): array
    {
        return $this->all() + ['browser_purchase' => ! $this->bool('disable_browser_purchase')];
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
     * Save settings
     */
    public function save(array $input): void
    {
        $data = [];

        foreach (self::DEFAULTS as $key => $default) {
            if ($key === 'disable_browser_purchase') {
                // the form posts the positive "Browser Purchase" switch: checked (present) = allowed = the stored disable flag is false
                $data[self::PREFIX . $key] = ! array_key_exists('browser_purchase', $input);
                continue;
            }

            if (is_bool($default)) {
                $data[self::PREFIX . $key] = array_key_exists($key, $input);
                continue;
            }

            if (
                in_array($key, ['meta_capi_token', 'ga4_api_secret'], true)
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