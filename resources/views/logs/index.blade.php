@extends('core/base::layouts.master')

@php
    // Chips control the (event_name, success, duplicate) trio and are mutually
    // exclusive; platform, order code and dates are preserved when switching chips.
    $keep = array_filter(
        request()->only(['platform', 'order_code', 'date_from', 'date_to']),
        fn ($value) => $value !== null && $value !== ''
    );
    $activeEvent = request('event_name');
    $hasStatus = request('success') !== null && request('success') !== '';
    $hasDuplicate = request('duplicate') !== null && request('duplicate') !== '';

    $dateKeep = array_filter(
        request()->except(['date_from', 'date_to', 'page']),
        fn ($value) => $value !== null && $value !== ''
    );
    $today = \Carbon\Carbon::today()->toDateString();
    $weekAgo = \Carbon\Carbon::today()->subDays(6)->toDateString();
@endphp

@section('content')
    <div class="card mb-3">
        <div class="card-body">
            <div class="d-flex flex-wrap gap-2 mb-3">
                <a class="btn btn-sm {{ ! $activeEvent && ! $hasStatus && ! $hasDuplicate ? 'btn-primary' : 'btn-outline-primary' }}"
                    href="{{ route('botble-server-side-tracking.logs', $keep) }}">All</a>
                @foreach ($eventNames as $eventName)
                    <a class="btn btn-sm {{ $activeEvent === $eventName ? 'btn-primary' : 'btn-outline-primary' }}"
                        href="{{ route('botble-server-side-tracking.logs', array_merge($keep, ['event_name' => $eventName])) }}">{{ $eventName }}</a>
                @endforeach
                <a class="btn btn-sm {{ request('success') === '0' ? 'btn-danger' : 'btn-outline-danger' }}"
                    href="{{ route('botble-server-side-tracking.logs', array_merge($keep, ['success' => 0])) }}">Failed</a>
                @if ($hasDuplicate)
                    <span class="btn btn-sm btn-secondary pe-none">Duplicates {{ request()->boolean('duplicate') ? 'only' : 'excluded' }}</span>
                @endif
            </div>

            <form method="get">
                @if ($hasDuplicate)
                    <input type="hidden" name="duplicate" value="{{ request('duplicate') }}">
                @endif
                <div class="row g-2">
                    <div class="col-6 col-md-2">
                        <label class="form-label mb-1" for="filter_event_name">Event name</label>
                        <input class="form-control" id="filter_event_name" name="event_name" value="{{ request('event_name') }}" placeholder="e.g. Purchase">
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label mb-1" for="filter_platform">Platform</label>
                        <select class="form-select" id="filter_platform" name="platform">
                            <option value="">All platforms</option>
                            <option value="meta" @selected(request('platform') === 'meta')>Meta</option>
                            <option value="ga4" @selected(request('platform') === 'ga4')>GA4</option>
                        </select>
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label mb-1" for="filter_success">Status</label>
                        <select class="form-select" id="filter_success" name="success">
                            <option value="">Any status</option>
                            <option value="1" @selected(request('success') === '1')>Success</option>
                            <option value="0" @selected(request('success') === '0')>Failed</option>
                        </select>
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label mb-1" for="filter_order_code">Order code</label>
                        <input class="form-control" id="filter_order_code" name="order_code" value="{{ request('order_code') }}" placeholder="Order code">
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label mb-1" for="filter_date_from">From</label>
                        <input class="form-control" id="filter_date_from" type="date" name="date_from" value="{{ request('date_from') }}">
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label mb-1" for="filter_date_to">To</label>
                        <input class="form-control" id="filter_date_to" type="date" name="date_to" value="{{ request('date_to') }}">
                    </div>
                </div>
                <div class="d-flex flex-wrap align-items-center gap-2 mt-3">
                    <button class="btn btn-primary" type="submit"><x-core::icon name="ti ti-filter" /> Filter</button>
                    @if (request()->hasAny(['event_name', 'platform', 'success', 'order_code', 'date_from', 'date_to', 'duplicate']))
                        <a class="btn btn-light" href="{{ route('botble-server-side-tracking.logs') }}"><x-core::icon name="ti ti-x" /> Clear filters</a>
                    @endif
                    <span class="ms-auto d-flex align-items-center gap-2 text-secondary small">
                        <x-core::icon name="ti ti-calendar-week" no-margin />
                        <a href="{{ route('botble-server-side-tracking.logs', array_merge($dateKeep, ['date_from' => $today, 'date_to' => $today])) }}">Today</a>
                        <a href="{{ route('botble-server-side-tracking.logs', array_merge($dateKeep, ['date_from' => $weekAgo, 'date_to' => $today])) }}">Last 7 days</a>
                    </span>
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
                                    <a class="btn btn-sm btn-light" href="{{ route('botble-server-side-tracking.logs.show', $log) }}"><x-core::icon name="ti ti-eye" /> View</a>
                                    @if (! $log->success && in_array($log->event_name, ['Purchase', 'purchase'], true))
                                        <form method="post" action="{{ route('botble-server-side-tracking.logs.retry', $log) }}">@csrf<button class="btn btn-sm btn-primary" title="Retry sending this Purchase"><x-core::icon name="ti ti-refresh" /> Retry</button></form>
                                    @endif
                                    <form method="post" action="{{ route('botble-server-side-tracking.logs.ignore', $log) }}">@csrf<button class="btn btn-sm btn-warning" title="Mark as ignored"><x-core::icon name="ti ti-eye-off" /> Ignore</button></form>
                                    <form method="post" action="{{ route('botble-server-side-tracking.logs.destroy', $log) }}">@csrf @method('delete')<button class="btn btn-sm btn-danger" title="Delete this log"><x-core::icon name="ti ti-trash" /> Delete</button></form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="text-center text-secondary py-5">
                                <x-core::icon name="ti ti-database-off" size="lg" class="d-block mx-auto mb-2" />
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
