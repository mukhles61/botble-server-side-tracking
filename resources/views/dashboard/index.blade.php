@extends('core/base::layouts.master')

@php
    // Card meta: [label, icon, tabler color, logs-page filter params (null = not linkable)].
    // Params mirror the exact queries DashboardController uses for each count:
    // duplicates are stored success=1 + duplicate_skipped=1, so success=0 alone means failed.
    // "Pending payloads" counts the botble_sst_payloads table, which the Logs page
    // does not list — that card stays a plain (non-link) card.
    $today = \Carbon\Carbon::today()->toDateString();
    $cardMeta = [
        'events_today' => ['Events sent today', 'ti ti-activity', 'blue', ['date_from' => $today, 'date_to' => $today]],
        'meta_success' => ['Meta success count', 'ti ti-brand-facebook', 'green', ['platform' => 'meta', 'success' => 1]],
        'ga4_success' => ['GA4 success count', 'ti ti-chart-line', 'green', ['platform' => 'ga4', 'success' => 1]],
        'failed' => ['Failed event count', 'ti ti-alert-triangle', 'red', ['success' => 0]],
        'pending_payloads' => ['Pending payload count', 'ti ti-clock', 'yellow', null],
        'purchases_sent' => ['Purchases sent', 'ti ti-shopping-cart', 'green', ['event_name' => 'Purchase', 'success' => 1, 'duplicate' => 0]],
        'duplicates_skipped' => ['Duplicates skipped', 'ti ti-copy', 'secondary', ['duplicate' => 1]],
    ];
@endphp

@section('content')
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <h2 class="mb-0">Server Side Tracking</h2>
        <div class="d-flex gap-2">
            <a class="btn btn-primary" href="{{ route('botble-server-side-tracking.settings') }}"><x-core::icon name="ti ti-settings" /> Settings</a>
            <a class="btn btn-light" href="{{ route('botble-server-side-tracking.logs') }}"><x-core::icon name="ti ti-list-details" /> Logs</a>
        </div>
    </div>

    <div class="row g-3 mb-3">
        @foreach ($cardMeta as $key => [$label, $icon, $color, $filters])
            @php $value = $cards[$key] ?? 0; @endphp
            <div class="col-sm-6 col-lg-3">
                @if ($filters !== null)
                    <a class="card h-100 card-link card-link-pop" href="{{ route('botble-server-side-tracking.logs', $filters) }}" title="View these logs">
                @else
                    <div class="card h-100">
                @endif
                    <div class="card-body d-flex align-items-center gap-3">
                        <span class="avatar bg-{{ $color }}-lt"><x-core::icon :name="$icon" no-margin /></span>
                        <div>
                            <div class="subheader">{{ $label }}</div>
                            <div class="h2 mb-0 {{ $key === 'failed' && $value > 0 ? 'text-danger' : '' }}">{{ number_format($value) }}</div>
                        </div>
                        @if ($filters !== null)
                            <span class="ms-auto text-secondary"><x-core::icon name="ti ti-arrow-up-right" no-margin /></span>
                        @endif
                    </div>
                @if ($filters !== null)
                    </a>
                @else
                    </div>
                @endif
            </div>
        @endforeach
    </div>

    <div class="card">
        <div class="card-header">
            <h3 class="card-title"><x-core::icon name="ti ti-history" class="text-secondary" /> Recent events</h3>
            <div class="card-actions">
                <a class="btn btn-sm btn-light" href="{{ route('botble-server-side-tracking.logs') }}">View all logs</a>
            </div>
        </div>
        <div class="table-responsive">
            <table class="table table-vcenter card-table mb-0">
                <thead>
                    <tr>
                        <th>Time</th>
                        <th>Event</th>
                        <th>Platform</th>
                        <th>Order</th>
                        <th>Status</th>
                        <th>Response</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($logs as $log)
                        <tr>
                            <td class="text-secondary text-nowrap">{{ $log->created_at }}</td>
                            <td>
                                <div class="fw-medium">{{ $log->event_name }}</div>
                                <div class="font-monospace small text-secondary">{{ $log->event_id }}</div>
                            </td>
                            <td>
                                <span class="badge {{ $log->platform === 'meta' ? 'bg-blue-lt' : 'bg-purple-lt' }}">{{ strtoupper($log->platform) }}</span>
                            </td>
                            <td>{{ $log->order_code ?: '-' }}</td>
                            <td>
                                @if ($log->duplicate_skipped)
                                    <span class="badge bg-secondary-lt">Duplicate skipped</span>
                                @elseif ($log->success)
                                    <span class="badge bg-success-lt">Success</span>
                                @else
                                    <span class="badge bg-danger-lt">Failed</span>
                                @endif
                            </td>
                            <td>{{ $log->response_status ?: '-' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="text-center text-secondary py-5">
                                <x-core::icon name="ti ti-database-off" size="lg" class="d-block mx-auto mb-2" />
                                No logs yet.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endsection
