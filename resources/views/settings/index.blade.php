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
        'Server Purchase Protection' => [
            'icon' => 'ti ti-shield-check',
            'description' => 'Controls when the SERVER-side Purchase (Meta Conversions API and GA4) is sent. A Purchase is never sent before payment is confirmed: the switches below only choose which additional condition qualifies, they can never replace a confirmed payment.',
            'fields' => [
                ['purchase_on_payment_completed', 'Trigger Purchase on payment completed', 'checkbox', null, 'Sends when the order\'s payment is confirmed (Payment status completed): an admin\'s Confirm payment, the courier delivered automation, or an instant gateway that confirms the charge itself. This is the normal trigger for COD.'],
                ['purchase_on_order_processing', 'Trigger Purchase on order status processing', 'checkbox', null, 'An additional condition, not an override: the order must ALSO have a confirmed payment. It sends nothing while payment is pending.'],
                ['purchase_on_order_completed', 'Trigger Purchase on order status completed', 'checkbox', null, 'An additional condition, not an override: the order must ALSO have a confirmed payment. It sends nothing while payment is pending.'],
                ['purchase_manual_only', 'Manual trigger only', 'checkbox', null, 'Never send Purchase automatically. It can then only be re-sent from the Logs with Retry, and only for an order whose payment is confirmed. (The Send test Purchase tool below never sends a real Purchase.)'],
                ['purchase_track_free_orders', 'Track free orders as Purchase events', 'checkbox', null, 'Off by default. An order with a final amount of 0 (e.g. a 100%-off coupon) has no payment to confirm, so this switch is the one explicit exception to the confirmed-payment rule: turn it on to send a Purchase (value 0) for such orders. With it off, a free order sends no server Purchase.'],
            ],
        ],
        'Browser Purchase Protection' => [
            'icon' => 'ti ti-browser-check',
            'description' => 'Controls the BROWSER Purchase handed to the order-success page (Google Tag Manager Meta Purchase tag). "Browser Purchase" is the master ON/OFF switch: when it is OFF, every browser Purchase trigger below is disabled. When it is ON, the browser Purchase follows the same rule as the server: never before payment is confirmed. It has its own switches, so browser and server can differ, but both copies of one order carry the same event ID (the order code) so Meta pairs them. Server-side Meta and GA4 Purchase are never affected by this switch.',
            'fields' => [
                ['browser_purchase', 'Browser Purchase', 'checkbox', null, 'Send Purchase from the browser after payment confirmation. Server-side Meta and GA4 Purchase tracking is not affected. ON = the order-success page may hand out ONE browser Meta Purchase when every rule below approves it. OFF = the browser Meta Purchase is completely disabled (the default). Needs the GTM Meta Purchase tag (docs/META-DEDUPLICATION.md).'],
                ['browser_purchase_on_payment_completed', 'Trigger Browser Purchase on payment completed', 'checkbox', null, 'Approves the browser Purchase when the payment is confirmed at the moment the success page is shown: an instant gateway, or a customer who revisits their order-success link after an admin confirmed a COD payment. A COD customer who left before the confirmation cannot be reached from the server: the server Purchase covers that case, and no browser event is invented.'],
                ['browser_purchase_on_order_processing', 'Trigger Browser Purchase on order status processing', 'checkbox', null, 'An additional condition, not an override: the payment must ALSO be confirmed.'],
                ['browser_purchase_on_order_completed', 'Trigger Browser Purchase on order status completed', 'checkbox', null, 'An additional condition, not an override: the payment must ALSO be confirmed.'],
                ['browser_purchase_manual_only', 'Manual Browser Purchase only', 'checkbox', null, 'Blocks the automatic browser Purchase. It is then only sent for an order you arm below, once, on the customer\'s next order-success page view, and only if the payment is confirmed.'],
                ['browser_purchase_track_free_orders', 'Track free orders as Browser Purchase', 'checkbox', null, 'Off by default. The explicit exception for orders with a final amount of 0 (no payment to confirm). With it off, a free order sends no browser Purchase.'],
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
                ['browser_plugin_manage_meta', 'Let plugin manage Meta Pixel events', 'checkbox', null, 'Turn off if another integration already fires Meta Pixel events, to avoid double counting. Ignored (treated as off, together with Inject Meta Pixel base script) while "Google Tag Manager owns the browser Meta Pixel" is on: GTM then sends every browser Meta event.'],
                ['dedupe_gtm_loader', 'Prevent duplicate GTM loader', 'checkbox', null, 'Botble prints the Google Tag Manager loader twice on the checkout and order-success pages, which makes every GTM tag (GA4, Meta, Clarity…) fire twice. When on, the repeated loader is removed from the page output; the begin_checkout / purchase data layer pushes are kept. Other pages are not affected. Turn off only to restore Botble\'s default output.'],
                ['strip_native_meta_pixel', 'Google Tag Manager owns the browser Meta Pixel', 'checkbox', null, 'Removes the native Facebook Pixel code Botble prints from Ecommerce > Settings > Marketing (its base code runs a PageView with no event ID next to the GTM Meta tag, so Meta cannot pair it with the server copy). Turn on only when your GTM container fires the Meta Pixel tags; leave off if the native Pixel is your only browser Pixel. While on, the plugin itself never loads the Pixel or calls fbq (Let plugin manage Meta Pixel events and Inject Meta Pixel base script are ignored), so each browser event reaches Meta once, from GTM.'],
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
                ['rate_limit_per_minute', 'Rate limit browser event endpoint', 'number', null, 'Maximum event requests per minute per visitor.'],
            ],
        ],
    ];

    // Display-only rules: they never change a stored value. A hidden row stays in the form (d-none, or a closed <details>), never
    // `disabled` and never omitted, so saving posts its current value unchanged -- TrackingSettings::save() stores a missing
    // checkbox as OFF. key => '<the switch that controls it>=<on|off>', the state of that switch that SHOWS the row.
    $showWhen = [
        // Browser Purchase OFF: PurchaseEligibility denies the browser channel before reading any of these.
        'browser_purchase_on_payment_completed' => 'browser_purchase=on',
        'browser_purchase_on_order_processing' => 'browser_purchase=on',
        'browser_purchase_on_order_completed' => 'browser_purchase=on',
        'browser_purchase_manual_only' => 'browser_purchase=on',
        'browser_purchase_track_free_orders' => 'browser_purchase=on',
        // GTM owns the Meta Pixel: FrontendScriptRenderer forces both off.
        'browser_inject_pixel_base' => 'strip_native_meta_pixel=off',
        'browser_plugin_manage_meta' => 'strip_native_meta_pixel=off',
    ];

    // Still fully functional, but not part of the normal flow (courier Delivered -> payment confirmed -> server Purchase).
    $advanced = [
        'Server Purchase Protection' => ['purchase_on_order_processing', 'purchase_on_order_completed', 'purchase_manual_only', 'purchase_track_free_orders'],
    ];

    $gtmOwnsMeta = (bool) ($settings['strip_native_meta_pixel'] ?? false);
    $browserPurchase = (bool) ($settings['browser_purchase'] ?? false);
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
                    @unless ($gtmOwnsMeta)
                        or turn off <a href="#browser_plugin_manage_meta">"Let plugin manage Meta Pixel events"</a> below,
                    @endunless
                    to avoid double-counted events.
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
                        @php
                            $advancedKeys = $advanced[$title] ?? [];
                            $advancedFields = array_values(array_filter($group['fields'], fn ($field) => in_array($field[0], $advancedKeys, true)));
                        @endphp

                        @foreach ($group['fields'] as $field)
                            @continue(in_array($field[0], $advancedKeys, true))
                            @include('plugins/botble-server-side-tracking::settings.partials.field', ['field' => $field])
                        @endforeach

                        @if ($title === 'Browser Purchase Protection')
                            <div class="col-12 @if ($browserPurchase) d-none @endif" data-sst-show-when="browser_purchase" data-sst-show-value="0">
                                <div class="form-text mt-0">Browser Purchase is OFF, so the browser Purchase triggers have no effect and are hidden. Their saved values are kept. Server Purchase is not affected.</div>
                            </div>
                        @endif

                        @if ($title === 'Browser Events')
                            <div class="col-12 @unless ($gtmOwnsMeta) d-none @endunless" data-sst-show-when="strip_native_meta_pixel" data-sst-show-value="1">
                                <div class="form-text mt-0">Google Tag Manager owns the browser Meta Pixel, so "Inject Meta Pixel base script" and "Let plugin manage Meta Pixel events" are ignored and hidden. Their saved values are kept.</div>
                            </div>
                        @endif

                        @if ($title === 'Server Purchase Protection' || $title === 'Browser Purchase Protection')
                            @php $browserGroup = $title === 'Browser Purchase Protection'; @endphp
                            <div class="col-md-6 @if ($browserGroup && ! $browserPurchase) d-none @endif" @if ($browserGroup) data-sst-show-when="browser_purchase" data-sst-show-value="1" @endif>
                                <label class="form-check form-switch mb-0">
                                    <input class="form-check-input" type="checkbox" checked disabled>
                                    <span class="form-check-label fw-medium">Prevent duplicate {{ $title === 'Browser Purchase Protection' ? 'Browser ' : '' }}Purchase <span class="badge bg-success-lt ms-1">Always on</span></span>
                                </label>
                                <div class="form-text mt-1">
                                    @if ($title === 'Browser Purchase Protection')
                                        Built-in protection: each order can hand out only one browser Purchase, ever. The claim is stored in the database, so reloading, back/forward or clearing the cache cannot repeat it. A late browser copy is never sent once Meta could no longer pair it with the server Purchase (48-hour deduplication window minus a 12-hour safety margin). This cannot be disabled.
                                    @else
                                        Built-in protection: each order can produce only one Purchase per platform, and Meta and GA4 are tracked separately (if one fails only that one is retried). This cannot be disabled.
                                    @endif
                                </div>
                            </div>
                        @endif
                        @if ($advancedFields)
                            <div class="col-12">
                                <details id="sst-advanced-{{ \Illuminate\Support\Str::slug($title) }}" @if (collect($advancedFields)->contains(fn ($field) => (bool) ($settings[$field[0]] ?? false))) open @endif>
                                    <summary class="fw-medium">Advanced triggers</summary>
                                    <div class="form-text mt-1 mb-2">Not part of the normal flow (courier Delivered &rarr; payment confirmed &rarr; server Purchase). Leave them off unless you need them. This section opens by itself when any of them is on.</div>
                                    <div class="row g-3">
                                        @foreach ($advancedFields as $field)
                                            @include('plugins/botble-server-side-tracking::settings.partials.field', ['field' => $field])
                                        @endforeach
                                    </div>
                                </details>
                            </div>
                        @endif
                        @if ($title === 'Security')
                            <div class="col-md-6">
                                <label class="form-check form-switch mb-0">
                                    <input class="form-check-input" type="checkbox" checked disabled>
                                    <span class="form-check-label fw-medium">Block public Purchase requests <span class="badge bg-success-lt ms-1">Always on</span></span>
                                </label>
                                <div class="form-text mt-1">The browser event endpoint refuses Purchase (HTTP 403); a Purchase can only originate from the server. This cannot be disabled.</div>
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
                    <div class="form-text mt-0 mb-2">Sends a TEST Purchase for an order to Meta Test Events. It works only while Meta Test Mode is ON, sends nothing to GA4, uses the event ID <code>test_&lt;order code&gt;</code> and never counts as, or blocks, the order's real Purchase.</div>
                    <form method="post" action="{{ route('botble-server-side-tracking.settings.test') }}">
                        @csrf
                        <input type="hidden" name="event_name" value="Purchase">
                        <label class="form-label mb-1" for="test_order_code">Order code or ID</label>
                        <div class="input-group">
                            <input class="form-control" id="test_order_code" name="order_code" placeholder="Order code">
                            <button class="btn btn-primary" type="submit"><x-core::icon name="ti ti-send" /> Send test Purchase</button>
                        </div>
                        <div class="form-text mt-1">A real Purchase uses the order code as Meta event_id and GA4 transaction_id and is only sent for an order whose payment is confirmed (see Retry in the Logs).</div>
                    </form>
                    {{-- Arming is refused while Browser Purchase is OFF (PurchaseEligibility), so the tool is only shown once it is saved ON. --}}
                    @if ($browserPurchase)
                        <div class="fw-medium mt-4 mb-1">Arm a browser Purchase</div>
                        <div class="form-text mt-0 mb-2">For "Manual Browser Purchase only": approves ONE browser Purchase on the customer's next order-success page view. Refused unless the order's payment is confirmed.</div>
                        <form method="post" action="{{ route('botble-server-side-tracking.settings.arm-browser-purchase') }}">
                            @csrf
                            <div class="input-group">
                                <input class="form-control" name="order_code" placeholder="Order code" aria-label="Order code to arm">
                                <button class="btn btn-outline-primary" type="submit"><x-core::icon name="ti ti-shield-check" /> Arm browser Purchase</button>
                            </div>
                        </form>
                    @endif
                </div>
            </div>
        </div>
    </div>

    {{--
        Live show / hide while the page is edited. It only toggles the d-none class: every input stays enabled and inside the
        form, so Save posts exactly what is shown as stored. No `//` comments and a semicolon after every statement, like the
        storefront scripts (Botble's optimize package may collapse newlines).
    --}}
    <script>
    (function () {
        function sync() {
            var rows = document.querySelectorAll('[data-sst-show-when]');

            Array.prototype.forEach.call(rows, function (row) {
                var control = document.getElementById(row.getAttribute('data-sst-show-when'));

                if (!control) return;

                row.classList.toggle('d-none', control.checked !== (row.getAttribute('data-sst-show-value') === '1'));
            });
        }

        document.addEventListener('change', function (event) {
            if (event.target && event.target.type === 'checkbox') sync();
        });
    })();
    </script>
@endsection
