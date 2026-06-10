@extends('core/base::layouts.master')

@php
    $groups = [
        'General' => [
            ['enabled', 'Enable plugin', 'checkbox'],
            ['debug_mode', 'Debug mode', 'checkbox'],
            ['environment', 'Environment', 'select', ['production' => 'Production', 'testing' => 'Testing']],
            ['log_retention_days', 'Log retention days', 'number'],
            ['enable_event_logs', 'Enable event logs', 'checkbox'],
        ],
        'Meta/Facebook' => [
            ['meta_enabled', 'Enable Meta tracking', 'checkbox'],
            ['meta_pixel_id', 'Meta Pixel ID', 'text'],
            ['meta_capi_token', 'Meta CAPI access token', 'password'],
            ['meta_graph_version', 'Graph API version', 'text'],
            ['meta_test_event_code', 'Meta test event code', 'text'],
            ['meta_test_mode', 'Enable Meta test mode', 'checkbox'],
            ['meta_server_page_view', 'Enable server PageView', 'checkbox'],
            ['meta_server_view_content', 'Enable server ViewContent', 'checkbox'],
            ['meta_server_add_to_cart', 'Enable server AddToCart', 'checkbox'],
            ['meta_server_initiate_checkout', 'Enable server InitiateCheckout', 'checkbox'],
            ['meta_server_purchase', 'Enable server Purchase', 'checkbox'],
        ],
        'GA4' => [
            ['ga4_enabled', 'Enable GA4', 'checkbox'],
            ['ga4_measurement_id', 'GA4 Measurement ID', 'text'],
            ['ga4_api_secret', 'GA4 API Secret', 'password'],
            ['ga4_debug_mode', 'Enable GA4 debug_mode', 'checkbox'],
            ['ga4_send_purchase', 'Send Purchase to GA4', 'checkbox'],
            ['ga4_send_non_purchase_server_events', 'Send non-purchase server GA4 events', 'checkbox'],
        ],
        'Purchase Protection' => [
            ['disable_browser_purchase', 'Disable browser Purchase', 'checkbox'],
            ['purchase_on_payment_completed', 'Trigger Purchase on payment completed', 'checkbox'],
            ['purchase_on_order_processing', 'Trigger Purchase on order status processing', 'checkbox'],
            ['purchase_on_order_completed', 'Trigger Purchase on order status completed', 'checkbox'],
            ['purchase_manual_only', 'Manual trigger only', 'checkbox'],
        ],
        'Browser Events' => [
            ['browser_inject_pixel_base', 'Inject Meta Pixel base script', 'checkbox'],
            ['browser_inject_events', 'Inject browser event scripts', 'checkbox'],
            ['browser_add_event_id', 'Add eventID to browser events', 'checkbox'],
            ['browser_send_server_copy', 'Send server copy for retargeting events', 'checkbox'],
            ['browser_plugin_manage_meta', 'Let plugin manage Meta Pixel events', 'checkbox'],
        ],
        'Security' => [
            ['secret_endpoint_token', 'Secret endpoint token', 'text'],
            ['allowed_domains', 'Allowed domains', 'textarea'],
            ['require_json_post', 'Require JSON POST', 'checkbox'],
            ['block_public_purchase', 'Block public Purchase requests', 'checkbox'],
            ['rate_limit_per_minute', 'Rate limit browser event endpoint', 'number'],
        ],
    ];
@endphp

@section('content')
    <style>
        .sst-settings { display: grid; gap: 16px; }
        .sst-section { background: #fff; border: 1px solid #dbe3ef; border-radius: 8px; overflow: hidden; }
        .sst-section h2 { margin: 0; padding: 14px 16px; font-size: 17px; font-weight: 800; border-bottom: 1px solid #edf2f7; }
        .sst-body { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; padding: 16px; }
        .sst-field label { display: block; font-weight: 700; margin-bottom: 6px; }
        .sst-check { display: flex; gap: 9px; align-items: center; min-height: 38px; }
        .sst-actions { display: flex; flex-wrap: wrap; gap: 8px; position: sticky; bottom: 0; background: #f6f8fb; padding: 12px 0; }
        .sst-alert { padding: 12px 14px; border-radius: 8px; background: #fff7ed; border: 1px solid #fed7aa; color: #9a3412; }
        .sst-tests { display: flex; flex-wrap: wrap; gap: 8px; }
        @media (max-width: 768px) { .sst-body { grid-template-columns: 1fr; } .sst-actions, .sst-tests { display: grid; } }
    </style>

    <form method="post" action="{{ route('botble-server-side-tracking.settings.update') }}" class="sst-settings">
        @csrf

        @if (!empty($duplicateRisk ?? null))
            <div class="sst-alert">
                Existing Botble Facebook Pixel settings may be enabled. Disable duplicate Pixel/event management there or turn off plugin-managed browser events here.
            </div>
        @endif

        @if (!empty($licenseWarning ?? null))
            <div class="sst-alert">{{ $licenseWarning }}</div>
        @endif

        @foreach ($groups as $title => $fields)
            <section class="sst-section">
                <h2>{{ $title }}</h2>
                <div class="sst-body">
                    @foreach ($fields as $field)
                        @php
                            [$key, $label, $type] = $field;
                            $options = $field[3] ?? [];
                            $value = old($key, $settings[$key] ?? null);
                        @endphp
                        <div class="sst-field">
                            @if ($type === 'checkbox')
                                <label class="sst-check">
                                    <input type="checkbox" name="{{ $key }}" value="1" @checked((bool) $value)>
                                    <span>{{ $label }}</span>
                                </label>
                            @else
                                <label for="{{ $key }}">{{ $label }}</label>
                                @if ($type === 'select')
                                    <select class="form-select" id="{{ $key }}" name="{{ $key }}">
                                        @foreach ($options as $optionValue => $optionLabel)
                                            <option value="{{ $optionValue }}" @selected($value === $optionValue)>{{ $optionLabel }}</option>
                                        @endforeach
                                    </select>
                                @elseif ($type === 'textarea')
                                    <textarea class="form-control" id="{{ $key }}" name="{{ $key }}" rows="4" placeholder="example.com">{{ $value }}</textarea>
                                @else
                                    <input class="form-control" id="{{ $key }}" type="{{ $type }}" name="{{ $key }}" value="{{ $value }}">
                                @endif
                            @endif
                        </div>
                    @endforeach
                    @if ($title === 'Purchase Protection')
                        <div class="sst-field">
                            <label class="sst-check">
                                <input type="checkbox" checked disabled>
                                <span>Prevent duplicate Purchase, always on</span>
                            </label>
                        </div>
                    @endif
                </div>
            </section>
        @endforeach

        <div class="sst-actions">
            <button class="btn btn-primary" type="submit"><i class="ti ti-device-floppy"></i> Save Settings</button>
            <a class="btn btn-light" href="{{ route('botble-server-side-tracking.dashboard') }}">Dashboard</a>
            <a class="btn btn-light" href="{{ route('botble-server-side-tracking.logs') }}">Logs</a>
        </div>
    </form>

    <section class="sst-section mt-4">
        <h2>Testing Tools</h2>
        <div class="sst-body">
            <div>
                <form method="post" action="{{ route('botble-server-side-tracking.settings.test') }}">
                    @csrf
                    <div class="sst-tests">
                        @foreach (['PageView', 'ViewContent', 'AddToCart', 'InitiateCheckout'] as $event)
                            <button class="btn btn-light" name="event_name" value="{{ $event }}" type="submit">Send test {{ $event }}</button>
                        @endforeach
                    </div>
                </form>
            </div>
            <div>
                <form method="post" action="{{ route('botble-server-side-tracking.settings.test') }}">
                    @csrf
                    <input type="hidden" name="event_name" value="Purchase">
                    <label for="test_order_code">Selected order code or ID</label>
                    <div class="input-group">
                        <input class="form-control" id="test_order_code" name="order_code" placeholder="Order code">
                        <button class="btn btn-primary" type="submit">Send test Purchase</button>
                    </div>
                    <small>Meta event_id and GA4 transaction_id use the order code. GA4 success is HTTP 204.</small>
                </form>
            </div>
        </div>
    </section>
@endsection
