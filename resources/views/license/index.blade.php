@extends('core/base::layouts.master')

@php
    $status = (string) ($settings['license_status'] ?? 'inactive');
    $statusLabel = \Illuminate\Support\Str::headline($status);
    $statusClass = match ($status) {
        'active' => 'sst-badge--active',
        'grace' => 'sst-badge--grace',
        'expired', 'suspended', 'invalid', 'domain_not_activated', 'domain_mismatch', 'product_inactive', 'activation_limit_reached' => 'sst-badge--danger',
        default => 'sst-badge--inactive',
    };
    $canTrack = (bool) ($canTrack ?? false);
    $trackingClass = $canTrack ? 'sst-badge--tracking' : 'sst-badge--danger';
    $licenseType = 'No expiry information';

    if (! empty($settings['lifetime'])) {
        $licenseType = 'Lifetime';
    } elseif (! empty($settings['expires_at'])) {
        $licenseType = 'Expires on ' . substr((string) $settings['expires_at'], 0, 10);
    }

    $activationsUsed = (string) ($settings['activations_used'] ?? '');
    $activationLimit = (string) ($settings['activation_limit'] ?? '');
    $activationUsage = $activationsUsed !== '' ? $activationsUsed . ' / ' . ($activationLimit !== '' ? $activationLimit : 'Unlimited') : null;
    $lastVerified = $settings['last_successful_check_at'] ?: 'Never';
@endphp

@section('content')
    <style>
        .sst-license { display: grid; gap: 16px; color: #0f172a; }
        .sst-panel { background: #fff; border: 1px solid #dbe3ef; border-radius: 8px; overflow: hidden; }
        .sst-panel h2 { margin: 0; padding: 14px 16px; font-size: 17px; font-weight: 800; border-bottom: 1px solid #edf2f7; }
        .sst-body { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; padding: 16px; }
        .sst-field label { display: block; font-weight: 700; margin-bottom: 6px; }
        .sst-actions { display: flex; flex-wrap: wrap; gap: 8px; padding: 0 16px 16px; }
        .sst-alert { padding: 12px 14px; border-radius: 8px; background: #fff7ed; border: 1px solid #fed7aa; color: #9a3412; }
        .sst-note { margin: 0 16px 16px; color: #475569; font-size: 13px; }
        .sst-status-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; padding: 16px; }
        .sst-status-grid dt { font-weight: 800; color: #334155; margin-bottom: 4px; }
        .sst-status-grid dd { margin: 0; color: #0f172a; }
        .sst-badge { display: inline-flex; align-items: center; min-height: 28px; padding: 5px 11px; border-radius: 999px; font-size: 13px; font-weight: 800; line-height: 1; letter-spacing: 0; }
        .sst-badge--active { background: #166534; color: #fff; }
        .sst-badge--tracking { background: #2563eb; color: #fff; }
        .sst-badge--grace { background: #f59e0b; color: #111827; }
        .sst-badge--inactive { background: #64748b; color: #fff; }
        .sst-badge--danger { background: #b91c1c; color: #fff; }
        @media (max-width: 768px) {
            .sst-body, .sst-status-grid { grid-template-columns: 1fr; }
            .sst-actions { display: grid; }
        }
    </style>

    <div class="sst-license">
        @if (!empty($warning ?? null))
            <div class="sst-alert">{{ $warning }}</div>
        @endif

        <section class="sst-panel">
            <h2>Current Status</h2>
            <dl class="sst-status-grid">
                <div>
                    <dt>License Status</dt>
                    <dd><span class="sst-badge {{ $statusClass }}">{{ $statusLabel }}</span></dd>
                </div>
                <div>
                    <dt>Tracking Status</dt>
                    <dd><span class="sst-badge {{ $trackingClass }}">{{ $canTrack ? 'Allowed' : 'Disabled' }}</span></dd>
                </div>
                <div>
                    <dt>Licensed Domain</dt>
                    <dd>{{ $settings['licensed_domain'] ?: 'Not activated' }}</dd>
                </div>
                <div>
                    <dt>License Type</dt>
                    <dd>{{ $licenseType }}</dd>
                </div>
                @if ($activationUsage)
                    <div>
                        <dt>Activation Usage</dt>
                        <dd>{{ $activationUsage }}</dd>
                    </div>
                @endif
                <div>
                    <dt>Last Verified</dt>
                    <dd>{{ $lastVerified }}</dd>
                </div>
            </dl>
        </section>

        <section class="sst-panel">
            <h2>License Settings</h2>
            <form method="post" action="{{ route('botble-server-side-tracking.license.update') }}">
                @csrf
                <div class="sst-body">
                    <div class="sst-field">
                        <label for="license_key">License Key</label>
                        <input class="form-control" id="license_key" name="license_key" type="password" value="" placeholder="{{ empty($settings['license_key']) ? 'Enter license key' : 'Leave blank to keep current key' }}">
                    </div>
                    <div class="sst-field">
                        <label for="license_email">License Email</label>
                        <input class="form-control" id="license_email" name="license_email" value="{{ old('license_email', $settings['license_email'] ?? '') }}">
                    </div>
                </div>
                <p class="sst-note">License status is cached for performance and verified automatically. Normal tracking does not call the license server on every event.</p>
                <div class="sst-actions">
                    <button class="btn btn-primary" type="submit"><i class="ti ti-device-floppy"></i> Save License Settings</button>
                    <button class="btn btn-success" type="submit" formaction="{{ route('botble-server-side-tracking.license.activate') }}"><i class="ti ti-circle-check"></i> Activate License</button>
                    <button class="btn btn-info" type="submit" formaction="{{ route('botble-server-side-tracking.license.refresh') }}"><i class="ti ti-refresh"></i> Refresh License Status</button>
                    <button class="btn btn-warning" type="submit" formaction="{{ route('botble-server-side-tracking.license.deactivate') }}"><i class="ti ti-circle-x"></i> Deactivate License</button>
                </div>
            </form>
        </section>
    </div>
@endsection
