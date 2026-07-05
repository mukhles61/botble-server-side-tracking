@extends('core/base::layouts.master')

@php
    // Card meta: [label, icon, tabler color]. Keys must match DashboardController::$cards.
    $cardMeta = [
        'events_today' => ['Events sent today', 'ti ti-activity', 'blue'],
        'meta_success' => ['Meta success count', 'ti ti-brand-facebook', 'green'],
        'ga4_success' => ['GA4 success count', 'ti ti-chart-line', 'green'],
        'failed' => ['Failed event count', 'ti ti-alert-triangle', 'red'],
        'pending_payloads' => ['Pending payload count', 'ti ti-clock', 'yellow'],
        'purchases_sent' => ['Purchases sent', 'ti ti-shopping-cart', 'green'],
        'duplicates_skipped' => ['Duplicates skipped', 'ti ti-copy', 'secondary'],
    ];
@endphp

@section('content')
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <h2 class="mb-0">Server Side Tracking</h2>
        <div class="d-flex gap-2">
            <a class="btn btn-primary" href="{{ route('botble-server-side-tracking.settings') }}"><i class="ti ti-settings me-1"></i> Settings</a>
            <a class="btn btn-light" href="{{ route('botble-server-side-tracking.logs') }}"><i class="ti ti-list-details me-1"></i> Logs</a>
        </div>
    </div>

    <div class="row g-3 mb-3">
        @foreach ($cardMeta as $key => [$label, $icon, $color])
            @php $value = $cards[$key] ?? 0; @endphp
            <div class="col-sm-6 col-lg-3">
                <div class="card h-100">
                    <div class="card-body d-flex align-items-center gap-3">
                        <span class="avatar bg-{{ $color }}-lt"><i class="{{ $icon }}"></i></span>
                        <div>
                            <div class="subheader">{{ $label }}</div>
                            <div class="h2 mb-0 {{ $key === 'failed' && $value > 0 ? 'text-danger' : '' }}">{{ number_format($value) }}</div>
                        </div>
                    </div>
                </div>
            </div>
        @endforeach
    </div>

    <div class="card">
        <div class="card-header">
            <h3 class="card-title"><i class="ti ti-history me-2 text-secondary"></i>Recent events</h3>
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
                                <i class="ti ti-database-off d-block mb-2" style="font-size: 1.5rem;"></i>
                                No logs yet.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endsection
