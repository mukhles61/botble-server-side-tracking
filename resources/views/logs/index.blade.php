@extends('core/base::layouts.master')

@section('content')
    <div class="card mb-3">
        <div class="card-body">
            <form method="get">
                <div class="row g-2 align-items-end">
                    <div class="col-md-3">
                        <label class="form-label mb-1" for="filter_event_name">Event name</label>
                        <input class="form-control" id="filter_event_name" name="event_name" value="{{ request('event_name') }}" placeholder="e.g. Purchase">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label mb-1" for="filter_platform">Platform</label>
                        <select class="form-select" id="filter_platform" name="platform">
                            <option value="">All platforms</option>
                            <option value="meta" @selected(request('platform') === 'meta')>Meta</option>
                            <option value="ga4" @selected(request('platform') === 'ga4')>GA4</option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label mb-1" for="filter_success">Status</label>
                        <select class="form-select" id="filter_success" name="success">
                            <option value="">Any status</option>
                            <option value="1" @selected(request('success') === '1')>Success</option>
                            <option value="0" @selected(request('success') === '0')>Failed</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label mb-1" for="filter_order_code">Order code</label>
                        <input class="form-control" id="filter_order_code" name="order_code" value="{{ request('order_code') }}" placeholder="Order code">
                    </div>
                    <div class="col-md-2 d-flex gap-2">
                        <button class="btn btn-primary flex-fill" type="submit"><i class="ti ti-filter me-1"></i> Filter</button>
                        @if (request()->hasAny(['event_name', 'platform', 'success', 'order_code']))
                            <a class="btn btn-light" href="{{ route('botble-server-side-tracking.logs') }}" title="Clear filters"><i class="ti ti-x"></i></a>
                        @endif
                    </div>
                </div>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="table-responsive">
            <table class="table table-vcenter card-table table-hover mb-0">
                <thead>
                    <tr>
                        <th class="w-1">ID</th>
                        <th>Event</th>
                        <th>Platform</th>
                        <th>Order</th>
                        <th>Status</th>
                        <th>Response</th>
                        <th>Created</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($logs as $log)
                        <tr>
                            <td class="text-secondary">{{ $log->id }}</td>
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
                            <td>
                                {{ $log->response_status ?: '-' }}
                                @if ($log->error_message)
                                    <div class="small text-danger">{{ \Illuminate\Support\Str::limit((string) $log->error_message, 80) }}</div>
                                @endif
                            </td>
                            <td class="text-secondary text-nowrap">{{ $log->created_at }}</td>
                            <td class="text-end">
                                <div class="d-inline-flex flex-wrap justify-content-end gap-1">
                                    <a class="btn btn-sm btn-light" href="{{ route('botble-server-side-tracking.logs.show', $log) }}"><i class="ti ti-eye me-1"></i>View</a>
                                    @if (! $log->success && in_array($log->event_name, ['Purchase', 'purchase'], true))
                                        <form method="post" action="{{ route('botble-server-side-tracking.logs.retry', $log) }}">@csrf<button class="btn btn-sm btn-primary" title="Retry sending this Purchase"><i class="ti ti-refresh me-1"></i>Retry</button></form>
                                    @endif
                                    <form method="post" action="{{ route('botble-server-side-tracking.logs.ignore', $log) }}">@csrf<button class="btn btn-sm btn-warning" title="Mark as ignored"><i class="ti ti-eye-off me-1"></i>Ignore</button></form>
                                    <form method="post" action="{{ route('botble-server-side-tracking.logs.destroy', $log) }}">@csrf @method('delete')<button class="btn btn-sm btn-danger" title="Delete this log"><i class="ti ti-trash me-1"></i>Delete</button></form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="text-center text-secondary py-5">
                                <i class="ti ti-database-off d-block mb-2" style="font-size: 1.5rem;"></i>
                                No logs found.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="mt-3">{{ $logs->links() }}</div>
@endsection
