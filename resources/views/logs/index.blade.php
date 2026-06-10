@extends('core/base::layouts.master')

@section('content')
    <style>
        .sst-filters { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 10px; margin-bottom: 14px; }
        .sst-table-wrap { overflow-x: auto; background: #fff; border: 1px solid #dbe3ef; border-radius: 8px; }
        .sst-table { width: 100%; min-width: 900px; }
        .sst-table th, .sst-table td { padding: 10px 12px; border-bottom: 1px solid #edf2f7; vertical-align: top; }
        .sst-actions { display: flex; flex-wrap: wrap; gap: 6px; }
        .sst-alert { padding: 12px 14px; border-radius: 8px; background: #fff7ed; border: 1px solid #fed7aa; color: #9a3412; margin-bottom: 14px; }
        @media (max-width: 768px) { .sst-filters { grid-template-columns: 1fr; } }
    </style>

    @if (!empty($licenseWarning ?? null))
        <div class="sst-alert">{{ $licenseWarning }}</div>
    @endif

    <form class="sst-filters" method="get">
        <input class="form-control" name="event_name" value="{{ request('event_name') }}" placeholder="Event name">
        <select class="form-select" name="platform">
            <option value="">All platforms</option>
            <option value="meta" @selected(request('platform') === 'meta')>Meta</option>
            <option value="ga4" @selected(request('platform') === 'ga4')>GA4</option>
        </select>
        <select class="form-select" name="success">
            <option value="">Any status</option>
            <option value="1" @selected(request('success') === '1')>Success</option>
            <option value="0" @selected(request('success') === '0')>Failed</option>
        </select>
        <input class="form-control" name="order_code" value="{{ request('order_code') }}" placeholder="Order code">
        <button class="btn btn-primary" type="submit"><i class="ti ti-filter"></i> Filter</button>
    </form>

    <div class="sst-table-wrap">
        <table class="sst-table">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Event</th>
                    <th>Platform</th>
                    <th>Order</th>
                    <th>Status</th>
                    <th>Response</th>
                    <th>Created</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($logs as $log)
                    <tr>
                        <td>{{ $log->id }}</td>
                        <td>{{ $log->event_name }}<br><small>{{ $log->event_id }}</small></td>
                        <td>{{ strtoupper($log->platform) }}</td>
                        <td>{{ $log->order_code ?: '-' }}</td>
                        <td>{{ $log->duplicate_skipped ? 'Duplicate skipped' : ($log->success ? 'Success' : 'Failed') }}</td>
                        <td>{{ $log->response_status ?: '-' }}<br><small>{{ \Illuminate\Support\Str::limit((string) $log->error_message, 80) }}</small></td>
                        <td>{{ $log->created_at }}</td>
                        <td>
                            <div class="sst-actions">
                                <a class="btn btn-sm btn-light" href="{{ route('botble-server-side-tracking.logs.show', $log) }}">View</a>
                                @if (! $log->success && in_array($log->event_name, ['Purchase', 'purchase'], true))
                                    <form method="post" action="{{ route('botble-server-side-tracking.logs.retry', $log) }}">@csrf<button class="btn btn-sm btn-primary">Retry</button></form>
                                @endif
                                <form method="post" action="{{ route('botble-server-side-tracking.logs.ignore', $log) }}">@csrf<button class="btn btn-sm btn-warning">Ignore</button></form>
                                <form method="post" action="{{ route('botble-server-side-tracking.logs.destroy', $log) }}">@csrf @method('delete')<button class="btn btn-sm btn-danger">Delete</button></form>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="8">No logs found.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-3">{{ $logs->links() }}</div>
@endsection
