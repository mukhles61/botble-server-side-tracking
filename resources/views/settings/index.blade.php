@extends('core/base::layouts.master')

@php
    // Field tuple: [key, label, type, options, help]. Keys must match TrackingSettings::DEFAULTS —
    // booleans are saved by key presence, so checkboxes must not get hidden fallback inputs.
    $groups = [
        'General' => [
            'icon' => 'ti ti-adjustments-horizontal',
            'description' => 'Master switches, environment and log housekeeping.',
            'fields' => [
                ['enabled', 'Enable plugin', 'checkbox', null, 'Master switch. When off, no server events are sent and no browser scripts are injected.'],
                ['debug_mode', 'Debug mode', 'checkbox', null, 'Writes verbose request/response details to the Laravel log. Turn off in production.'],
                ['environment', 'Environment', 'select', ['production' => 'Production', 'testing' => 'Testing'], 'Use Testing while validating your setup; switch to Production for live traffic.'],
                ['log_retention_days', 'Log retention days', 'number', null, 'How long event logs are kept before they are eligible for cleanup.'],
                ['enable_event_logs', 'Enable event logs', 'checkbox', null, 'Store every sent event in the database so it shows up in Logs and on the Dashboard.'],
            ],
        ],
        'Meta / Facebook' => [
            'icon' => 'ti ti-brand-facebook',
            'description' => 'Conversions API credentials and per-event server sending.',
            'fields' => [
                ['meta_enabled', 'Enable Meta tracking', 'checkbox', null, 'Send events to the Meta Conversions API.'],
                ['meta_pixel_id', 'Meta Pixel ID', 'text', null, null],
                ['meta_capi_token', 'Meta CAPI access token', 'password', null, 'Leave blank to keep the currently saved token.'],
                ['meta_graph_version', 'Graph API version', 'text', null, 'For example v21.0. Only change if Meta deprecates the current version.'],
                ['meta_test_event_code', 'Meta test event code', 'text', null, 'From Events Manager → Test events. Used only while test mode is on.'],
                ['meta_test_mode', 'Enable Meta test mode', 'checkbox', null, 'Tags events with the test event code so they appear in Test Events instead of live reporting.'],
                ['meta_server_page_view', 'Enable server PageView', 'checkbox', null, null],
                ['meta_server_view_content', 'Enable server ViewContent', 'checkbox', null, null],
                ['meta_server_add_to_cart', 'Enable server AddToCart', 'checkbox', null, null],
                ['meta_server_initiate_checkout', 'Enable server InitiateCheckout', 'checkbox', null, null],
                ['meta_server_purchase', 'Enable server Purchase', 'checkbox', null, null],
            ],
        ],
        'GA4' => [
            'icon' => 'ti ti-chart-line',
            'description' => 'Google Analytics 4 Measurement Protocol.',
            'fields' => [
                ['ga4_enabled', 'Enable GA4', 'checkbox', null, 'Send events to GA4 via the Measurement Protocol.'],
                ['ga4_measurement_id', 'GA4 Measurement ID', 'text', null, 'Looks like G-XXXXXXXXXX.'],
                ['ga4_api_secret', 'GA4 API Secret', 'password', null, 'Leave blank to keep the currently saved secret.'],
                ['ga4_debug_mode', 'Enable GA4 debug_mode', 'checkbox', null, 'Flags events with debug_mode so they show up in GA4 DebugView.'],
                ['ga4_send_purchase', 'Send Purchase to GA4', 'checkbox', null, null],
                ['ga4_send_non_purchase_server_events', 'Send non-purchase server GA4 events', 'checkbox', null, 'Also send PageView, ViewContent, AddToCart and InitiateCheckout to GA4 from the server.'],
            ],
        ],
        'Purchase Protection' => [
            'icon' => 'ti ti-shield-check',
            'description' => 'Controls when the server-side Purchase event fires.',
            'fields' => [
                ['disable_browser_purchase', 'Server-only Purchase (no browser Purchase)', 'checkbox', null, 'On (default): Purchase fires from the server only. Turn OFF to also hand the order-success page a browser Purchase whose event ID is the order code, the same ID the server Purchase uses, so Meta pairs the two copies. Requires the Google Tag Manager Meta Purchase tag (see docs/META-DEDUPLICATION.md).'],
                ['purchase_on_payment_completed', 'Trigger Purchase on payment completed', 'checkbox', null, 'Fires when a payment record is marked completed.'],
                ['purchase_on_order_processing', 'Trigger Purchase on order status processing', 'checkbox', null, 'Useful for COD stores that confirm orders manually.'],
                ['purchase_on_order_completed', 'Trigger Purchase on order status completed', 'checkbox', null, null],
                ['purchase_manual_only', 'Manual trigger only', 'checkbox', null, 'Never fire Purchase automatically — only via the testing tools or a log retry.'],
                ['purchase_track_free_orders', 'Track free orders as Purchase events', 'checkbox', null, 'Off by default. Orders with a final amount of 0 (e.g. 100%-off coupons) either never create a Payment record, or create one that never gets confirmed since there\'s no payment to collect — either way the triggers above can\'t see them. Turn this on to send a Purchase event (value 0) for those orders anyway.'],
            ],
        ],
        'Browser Events' => [
            'icon' => 'ti ti-browser',
            'description' => 'What the plugin injects into the storefront.',
            'fields' => [
                ['browser_inject_pixel_base', 'Inject Meta Pixel base script', 'checkbox', null, 'Prints the fbq base snippet. Turn off if the theme or another plugin already loads the Pixel.'],
                ['browser_inject_events', 'Inject browser event scripts', 'checkbox', null, 'Fires browser-side PageView, ViewContent, AddToCart and InitiateCheckout.'],
                ['browser_add_event_id', 'Add eventID to browser events', 'checkbox', null, 'Attaches the shared eventID so Meta can deduplicate browser and server copies of the same event.'],
                ['browser_send_server_copy', 'Send server copy for retargeting events', 'checkbox', null, 'Mirrors browser events through the Conversions API for better match quality.'],
                ['browser_plugin_manage_meta', 'Let plugin manage Meta Pixel events', 'checkbox', null, 'Turn off if another integration already fires Meta Pixel events, to avoid double counting.'],
                ['dedupe_gtm_loader', 'Prevent duplicate GTM loader', 'checkbox', null, 'Botble prints the Google Tag Manager loader twice on the checkout and order-success pages, which makes every GTM tag (GA4, Meta, Clarity…) fire twice. When on, the repeated loader is removed from the page output; the begin_checkout / purchase data layer pushes are kept. Other pages are not affected. Turn off only to restore Botble\'s default output.'],
                ['strip_native_meta_pixel', 'Google Tag Manager owns the browser Meta Pixel', 'checkbox', null, 'Removes the native Facebook Pixel code Botble prints from Ecommerce > Settings > Marketing (its base code runs a PageView with no event ID next to the GTM Meta tag, so Meta cannot pair it with the server copy). Turn on only when your GTM container fires the Meta Pixel tags; leave off if the native Pixel is your only browser Pixel.'],
                ['meta_disable_history_pageview', 'Prevent extra Meta PageViews on URL changes', 'checkbox', null, 'The Meta Pixel sends an additional PageView (with its own event ID, so it can never pair with the server copy) every time a page updates its URL without reloading (product swatches, options and listing filters) and every time the Back / Forward button shows a page straight from the browser cache. When on, the plugin stops both. The PageView of a real page load is unaffected. Needs Meta server events enabled.'],
            ],
        ],
        'Security' => [
            'icon' => 'ti ti-lock',
            'description' => 'Protection for the public browser event endpoint.',
            'fields' => [
                ['secret_endpoint_token', 'Secret endpoint token', 'text', null, 'Required by the browser event endpoint. Auto-generated when left empty.'],
                ['allowed_domains', 'Allowed domains', 'textarea', null, 'One domain per line (or comma separated). Requests from other origins are rejected.'],
                ['require_json_post', 'Require JSON POST', 'checkbox', null, 'Rejects non-JSON requests to the event endpoint.'],
                ['block_public_purchase', 'Block public Purchase requests', 'checkbox', null, 'Recommended. Purchase can then only originate from the server.'],
                ['rate_limit_per_minute', 'Rate limit browser event endpoint', 'number', null, 'Maximum event requests per minute per visitor.'],
            ],
        ],
    ];
@endphp

@section('content')
    <style>
        .sst-actions { position: sticky; bottom: 0; z-index: 5; padding: .75rem 0; background: var(--tblr-body-bg, #f6f8fb); border-top: 1px solid var(--tblr-border-color, #dbe3ef); }
    </style>

    <form method="post" action="{{ route('botble-server-side-tracking.settings.update') }}">
        @csrf

        @if (!empty($duplicateRisk ?? null))
            <div class="alert alert-warning d-flex align-items-start gap-2" role="alert">
                <x-core::icon name="ti ti-alert-triangle" class="mt-1" />
                <div>
                    <strong>Possible duplicate tracking.</strong>
                    Botble's built-in Facebook Pixel settings appear to be configured.
                    <a href="{{ route('settings.website-tracking') }}#ecommerce_facebook_pixel_enabled" target="_blank" rel="noopener">Disable the Pixel there</a>,
                    or turn off <a href="#browser_plugin_manage_meta">"Let plugin manage Meta Pixel events"</a> below, to avoid double-counted events.
                </div>
            </div>
        @endif

        @foreach ($groups as $title => $group)
            <div class="card mb-3">
                <div class="card-header">
                    <div>
                        <h3 class="card-title mb-1"><i class="{{ $group['icon'] }} me-2 text-secondary"></i>{{ $title }}</h3>
                        <div class="card-subtitle mb-0">{{ $group['description'] }}</div>
                    </div>
                </div>
                <div class="card-body">
                    <div class="row g-3">
                        @foreach ($group['fields'] as [$key, $label, $type, $options, $help])
                            @php $value = old($key, $settings[$key] ?? null); @endphp
                            <div class="col-md-6">
                                @if ($type === 'checkbox')
                                    <label class="form-check form-switch mb-0">
                                        <input class="form-check-input" id="{{ $key }}" type="checkbox" name="{{ $key }}" value="1" @checked((bool) $value)>
                                        <span class="form-check-label fw-medium">{{ $label }}</span>
                                    </label>
                                @else
                                    <label class="form-label mb-1" for="{{ $key }}">{{ $label }}</label>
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
                                @if ($help)
                                    <div class="form-text mt-1">{{ $help }}</div>
                                @endif
                            </div>
                        @endforeach

                        @if ($title === 'Purchase Protection')
                            <div class="col-md-6">
                                <label class="form-check form-switch mb-0">
                                    <input class="form-check-input" type="checkbox" checked disabled>
                                    <span class="form-check-label fw-medium">Prevent duplicate Purchase <span class="badge bg-success-lt ms-1">Always on</span></span>
                                </label>
                                <div class="form-text mt-1">Built-in protection: each order can produce only one Purchase per platform. This cannot be disabled.</div>
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        @endforeach

        <div class="sst-actions d-flex flex-wrap gap-2">
            <button class="btn btn-primary" type="submit"><x-core::icon name="ti ti-device-floppy" /> Save Settings</button>
            <a class="btn btn-light" href="{{ route('botble-server-side-tracking.dashboard') }}"><x-core::icon name="ti ti-dashboard" /> Dashboard</a>
            <a class="btn btn-light" href="{{ route('botble-server-side-tracking.logs') }}"><x-core::icon name="ti ti-list-details" /> Logs</a>
        </div>
    </form>

    <div class="card mt-4 border-primary">
        <div class="card-header bg-primary-lt">
            <div>
                <h3 class="card-title mb-1"><x-core::icon name="ti ti-test-pipe" />Testing Tools</h3>
                <div class="card-subtitle mb-0">Send real test events to verify your Meta and GA4 configuration end to end.</div>
            </div>
        </div>
        <div class="card-body">
            <div class="row g-4">
                <div class="col-md-6">
                    <div class="fw-medium mb-1">Server event tests</div>
                    <div class="form-text mt-0 mb-2">Sends a minimal test payload for the selected event through the Conversions API.</div>
                    <form method="post" action="{{ route('botble-server-side-tracking.settings.test') }}">
                        @csrf
                        <div class="d-flex flex-wrap gap-2">
                            @foreach (['PageView', 'ViewContent', 'AddToCart', 'InitiateCheckout'] as $event)
                                <button class="btn btn-outline-primary" name="event_name" value="{{ $event }}" type="submit">
                                    <x-core::icon name="ti ti-send" /> {{ $event }}
                                </button>
                            @endforeach
                        </div>
                    </form>
                </div>
                <div class="col-md-6">
                    <div class="fw-medium mb-1">Purchase test</div>
                    <div class="form-text mt-0 mb-2">Replays a real order as a Purchase event on Meta and GA4.</div>
                    <form method="post" action="{{ route('botble-server-side-tracking.settings.test') }}">
                        @csrf
                        <input type="hidden" name="event_name" value="Purchase">
                        <label class="form-label mb-1" for="test_order_code">Order code or ID</label>
                        <div class="input-group">
                            <input class="form-control" id="test_order_code" name="order_code" placeholder="Order code">
                            <button class="btn btn-primary" type="submit"><x-core::icon name="ti ti-send" /> Send test Purchase</button>
                        </div>
                        <div class="form-text mt-1">Meta event_id and GA4 transaction_id use the order code. GA4 reports success as HTTP 204.</div>
                    </form>
                </div>
            </div>
        </div>
    </div>
@endsection
