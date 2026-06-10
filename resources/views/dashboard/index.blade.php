@extends('core/base::layouts.master')

@section('content')
    <style>
        .sst-wrap { display: grid; gap: 16px; color: #0f172a; }
        .sst-head { display: flex; justify-content: space-between; gap: 12px; align-items: center; }
        .sst-title { margin: 0; font-size: 24px; font-weight: 800; letter-spacing: 0; }
        .sst-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; }
        .sst-card { background: #fff; border: 1px solid #dbe3ef; border-radius: 8px; padding: 15px; }
        .sst-label { color: #64748b; font-size: 12px; font-weight: 700; }
        .sst-value { margin-top: 8px; font-size: 26px; font-weight: 850; }
        .sst-table-wrap { overflow-x: auto; background: #fff; border: 1px solid #dbe3ef; border-radius: 8px; }
        .sst-table { width: 100%; min-width: 760px; }
        .sst-table th, .sst-table td { padding: 10px 12px; border-bottom: 1px solid #edf2f7; vertical-align: top; }
        .sst-alert { padding: 12px 14px; border-radius: 8px; background: #fff7ed; border: 1px solid #fed7aa; color: #9a3412; }
        @media (max-width: 768px) { .sst-head { display: grid; } .sst-grid { grid-template-columns: 1fr; } }
    </style>

    <div class="sst-wrap">
        <div class="sst-head">
            <h1 class="sst-title">Botble Server Side Tracking</h1>
            <div>
                <a class="btn btn-light" href="{{ route('botble-server-side-tracking.license') }}"><i class="ti ti-key"></i> License</a>
                <a class="btn btn-primary" href="{{ route('botble-server-side-tracking.settings') }}"><i class="ti ti-settings"></i> Settings</a>
                <a class="btn btn-light" href="{{ route('botble-server-side-tracking.logs') }}"><i class="ti ti-list-details"></i> Logs</a>
            </div>
        </div>

        @if (!empty($licenseWarning ?? null))
            <div class="sst-alert">{{ $licenseWarning }}</div>
        @endif

        <div class="sst-grid">
            @foreach ([
                'Events sent today' => $cards['events_today'],
                'Meta success count' => $cards['meta_success'],
                'GA4 success count' => $cards['ga4_success'],
                'Failed event count' => $cards['failed'],
                'Pending payload count' => $cards['pending_payloads'],
                'Purchases sent' => $cards['purchases_sent'],
                'Duplicates skipped' => $cards['duplicates_skipped'],
            ] as $label => $value)
                <div class="sst-card">
                    <div class="sst-label">{{ $label }}</div>
                    <div class="sst-value">{{ number_format($value) }}</div>
                </div>
            @endforeach
        </div>

        <div class="sst-table-wrap">
            <table class="sst-table">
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
                            <td>{{ $log->created_at }}</td>
                            <td>{{ $log->event_name }}<br><small>{{ $log->event_id }}</small></td>
                            <td>{{ strtoupper($log->platform) }}</td>
                            <td>{{ $log->order_code ?: '-' }}</td>
                            <td>{{ $log->duplicate_skipped ? 'Duplicate skipped' : ($log->success ? 'Success' : 'Failed') }}</td>
                            <td>{{ $log->response_status ?: '-' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6">No logs yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endsection
