@extends('core/base::layouts.master')

@section('content')
    <div class="card">
        <div class="card-header">
            <div>
                <h3 class="card-title mb-1">Log #{{ $log->id }}</h3>
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <span class="fw-medium">{{ $log->event_name }}</span>
                    <span class="badge {{ $log->platform === 'meta' ? 'bg-blue-lt' : 'bg-purple-lt' }}">{{ strtoupper($log->platform) }}</span>
                    @if ($log->duplicate_skipped)
                        <span class="badge bg-secondary-lt">Duplicate skipped</span>
                    @elseif ($log->success)
                        <span class="badge bg-success-lt">Success</span>
                    @else
                        <span class="badge bg-danger-lt">Failed</span>
                    @endif
                </div>
            </div>
            <div class="card-actions">
                <a class="btn btn-sm btn-light" href="{{ route('botble-server-side-tracking.logs') }}"><x-core::icon name="ti ti-arrow-left" /> Back to logs</a>
            </div>
        </div>
        <div class="card-body">
            <div class="row g-3 mb-3">
                <div class="col-sm-4">
                    <div class="subheader">Order</div>
                    <div>{{ $log->order_code ?: '-' }}</div>
                </div>
                <div class="col-sm-4">
                    <div class="subheader">Event ID</div>
                    <div class="font-monospace small">{{ $log->event_id ?: '-' }}</div>
                </div>
                <div class="col-sm-4">
                    <div class="subheader">Created</div>
                    <div>{{ $log->created_at }}</div>
                </div>
            </div>

            <div class="subheader mb-1">Request payload</div>
            <pre class="p-3 rounded border bg-light font-monospace small mb-3" style="white-space: pre-wrap; overflow-x: auto;">{{ json_encode($log->request_payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>

            <div class="subheader mb-1">Response @if ($log->response_status)<span class="badge bg-secondary-lt ms-1">HTTP {{ $log->response_status }}</span>@endif</div>
            <pre class="p-3 rounded border bg-light font-monospace small {{ $log->error_message ? 'mb-3' : 'mb-0' }}" style="white-space: pre-wrap; overflow-x: auto;">{{ $log->response_body ?: '-' }}</pre>

            @if ($log->error_message)
                <div class="subheader mb-1 text-danger">Error</div>
                <pre class="p-3 rounded border border-danger bg-danger-lt font-monospace small mb-0" style="white-space: pre-wrap; overflow-x: auto;">{{ $log->error_message }}</pre>
            @endif
        </div>
    </div>
@endsection
