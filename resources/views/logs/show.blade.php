@extends('core/base::layouts.master')

@section('content')
    <style>
        .sst-alert { padding: 12px 14px; border-radius: 8px; background: #fff7ed; border: 1px solid #fed7aa; color: #9a3412; margin-bottom: 14px; }
    </style>

    @if (!empty($licenseWarning ?? null))
        <div class="sst-alert">{{ $licenseWarning }}</div>
    @endif

    <div class="card">
        <div class="card-body">
            <h3>Log #{{ $log->id }}</h3>
            <p><strong>Event:</strong> {{ $log->event_name }} / {{ strtoupper($log->platform) }}</p>
            <p><strong>Status:</strong> {{ $log->duplicate_skipped ? 'Duplicate skipped' : ($log->success ? 'Success' : 'Failed') }}</p>
            <p><strong>Order:</strong> {{ $log->order_code ?: '-' }}</p>
            <h4>Request payload</h4>
            <pre style="white-space: pre-wrap; overflow-x: auto;">{{ json_encode($log->request_payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
            <h4>Response</h4>
            <pre style="white-space: pre-wrap; overflow-x: auto;">{{ $log->response_body }}</pre>
            @if ($log->error_message)
                <h4>Error</h4>
                <pre style="white-space: pre-wrap; overflow-x: auto;">{{ $log->error_message }}</pre>
            @endif
        </div>
    </div>
@endsection
