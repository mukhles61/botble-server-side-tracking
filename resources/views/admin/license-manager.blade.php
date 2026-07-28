@extends(BaseHelper::getAdminMasterLayoutTemplate())

@php
    $statusColor = ! $license['has_activation'] ? 'secondary' : ($license['is_active'] ? 'success' : 'danger');
    $statusLabel = ! $license['has_activation']
        ? trans("{$transPrefix}.license.status_inactive")
        : ($license['is_active']
            ? trans("{$transPrefix}.license.status_active")
            : trans("{$transPrefix}.license.status_invalid"));
    $lastVerified = $license['last_verified_at']
        ? \Carbon\Carbon::parse($license['last_verified_at'])->diffForHumans()
        : trans("{$transPrefix}.license.never_verified");
    $updateAvailable = ! empty($update['update_available']) && empty($update['error']);
    $canAutoUpdate = $updateAvailable && $license['is_active'] && ! empty($environment['can_auto_update']);

    $activateUrl = route("{$routePrefix}.license.activate");
    $deactivateUrl = route("{$routePrefix}.license.deactivate");
    $reverifyUrl = route("{$routePrefix}.license.reverify");
    $updateNowUrl = $canAutoUpdate ? route("{$routePrefix}.license.update-now") : null;
@endphp

@section('content')
    <div class="row">
        <div class="col-lg-6 mb-4">
            <div class="card h-100">
                <div class="card-header">
                    <h3 class="card-title">{{ trans("{$transPrefix}.license.activation_panel_title") }}</h3>
                    <div class="card-actions">
                        <span class="badge bg-{{ $statusColor }}-lt">{{ $statusLabel }}</span>
                    </div>
                </div>
                <div class="card-body">
                    <div class="mb-3">
                        <div class="subheader">{{ trans("{$transPrefix}.license.last_verified") }}</div>
                        <div>{{ $lastVerified }}</div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label" for="license-manager-code">
                            {{ trans("{$transPrefix}.license.license_code") }}
                        </label>
                        <input
                            type="text"
                            id="license-manager-code"
                            class="form-control"
                            placeholder="{{ trans("{$transPrefix}.license.license_code_placeholder") }}"
                            value="{{ $license['code'] }}"
                            {{ $license['is_active'] ? 'readonly' : '' }}
                        />
                    </div>

                    <div class="d-flex gap-2 flex-wrap">
                        @if (! $license['is_active'])
                            <button type="button" id="license-manager-activate" class="btn btn-primary">
                                <x-core::icon name="ti ti-key" />
                                {{ trans("{$transPrefix}.license.activate") }}
                            </button>
                        @endif

                        @if ($license['has_activation'])
                            <button type="button" id="license-manager-deactivate" class="btn btn-outline-danger">
                                <x-core::icon name="ti ti-x" />
                                {{ trans("{$transPrefix}.license.deactivate") }}
                            </button>
                            <button type="button" id="license-manager-reverify" class="btn btn-light">
                                <x-core::icon name="ti ti-refresh" />
                                {{ trans("{$transPrefix}.license.reverify") }}
                            </button>
                        @endif
                    </div>
                </div>
            </div>
        </div>

        <div class="col-lg-6 mb-4">
            <div class="card h-100">
                <div class="card-header">
                    <h3 class="card-title">{{ trans("{$transPrefix}.license.updates_panel_title") }}</h3>
                </div>
                <div class="card-body">
                    <div class="mb-3">
                        <div class="subheader">{{ trans("{$transPrefix}.license.current_version") }}</div>
                        <div>{{ $currentVersion }}</div>
                    </div>

                    @if (! empty($update['error']))
                        <div class="alert alert-warning mb-0">
                            {{ trans("{$transPrefix}.license.update_check_failed") }}
                        </div>
                    @elseif ($updateAvailable)
                        <div class="mb-3">
                            <div class="subheader">{{ trans("{$transPrefix}.license.latest_version") }}</div>
                            <div>{{ $update['version'] ?? '' }}</div>
                        </div>

                        @if (! empty($update['released_at']))
                            <div class="mb-3">
                                <div class="subheader">{{ trans("{$transPrefix}.license.released_at") }}</div>
                                <div>{{ $update['released_at'] }}</div>
                            </div>
                        @endif

                        @if (! empty($update['changelog']))
                            <div class="mb-3">
                                <div class="subheader mb-1">{{ trans("{$transPrefix}.license.changelog") }}</div>
                                <div class="border rounded p-2">{!! $update['changelog'] !!}</div>
                            </div>
                        @endif

                        @if (! $license['is_active'])
                            <div class="alert alert-info mb-0">
                                {{ trans("{$transPrefix}.license.download_requires_active_license") }}
                            </div>
                        @elseif ($canAutoUpdate)
                            <button type="button" id="license-manager-update-now" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#license-manager-update-now-modal">
                                <x-core::icon name="ti ti-bolt" />
                                {{ trans("{$transPrefix}.license.update_now") }}
                            </button>
                        @else
                            <a
                                class="btn btn-primary"
                                href="{{ route("{$routePrefix}.license.download", ['version' => $update['update_id'] ?? $update['version']]) }}"
                            >
                                <x-core::icon name="ti ti-download" />
                                {{ trans("{$transPrefix}.license.download_update") }}
                            </a>
                            @if ($environment && ! empty($environment['reason']))
                                <div class="text-secondary small mt-2">
                                    {{ trans("{$transPrefix}.license.auto_update_unavailable_note") }}
                                    {{ $environment['reason'] }}
                                </div>
                            @endif
                        @endif
                    @else
                        <div class="alert alert-success mb-0">
                            {{ trans("{$transPrefix}.license.up_to_date") }}
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>

    @if ($canAutoUpdate)
        <div class="modal modal-blur fade" id="license-manager-update-now-modal" tabindex="-1" role="dialog" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered" role="document">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title">{{ trans("{$transPrefix}.license.update_now_confirm_title") }}</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p>{{ trans("{$transPrefix}.license.update_now_confirm_body") }}</p>
                        <div id="license-manager-update-now-log" class="small text-secondary d-none" style="max-height: 220px; overflow-y: auto; white-space: pre-wrap;"></div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-link link-secondary" data-bs-dismiss="modal">
                            {{ trans("{$transPrefix}.license.update_now_cancel") }}
                        </button>
                        <button type="button" id="license-manager-update-now-confirm" class="btn btn-primary">
                            <x-core::icon name="ti ti-bolt" />
                            {{ trans("{$transPrefix}.license.update_now_confirm_button") }}
                        </button>
                    </div>
                </div>
            </div>
        </div>
    @endif

    <script>
        (function () {
            var activateUrl = @json($activateUrl);
            var deactivateUrl = @json($deactivateUrl);
            var reverifyUrl = @json($reverifyUrl);
            var updateNowUrl = @json($updateNowUrl);
            var activateBtn = document.getElementById('license-manager-activate');
            var deactivateBtn = document.getElementById('license-manager-deactivate');
            var reverifyBtn = document.getElementById('license-manager-reverify');
            var codeInput = document.getElementById('license-manager-code');

            if (activateBtn) {
                activateBtn.addEventListener('click', function () {
                    var code = (codeInput.value || '').trim();

                    if (!code) {
                        Botble.showError(@json(trans("{$transPrefix}.license.license_code_required")));
                        return;
                    }

                    $.ajax({
                        url: activateUrl,
                        method: 'POST',
                        data: { license_code: code },
                        success: function (response) {
                            if (response.error) {
                                Botble.showError(response.message);
                                return;
                            }
                            Botble.showSuccess(response.message || 'Activated.');
                            window.location.reload();
                        },
                        error: function (xhr) {
                            Botble.handleError(xhr);
                        },
                    });
                });
            }

            if (deactivateBtn) {
                deactivateBtn.addEventListener('click', function () {
                    if (!confirm(@json(trans("{$transPrefix}.license.deactivate_confirm")))) {
                        return;
                    }

                    $.ajax({
                        url: deactivateUrl,
                        method: 'POST',
                        success: function (response) {
                            if (response.error) {
                                Botble.showError(response.message);
                                return;
                            }
                            Botble.showSuccess(response.message || 'Deactivated.');
                            window.location.reload();
                        },
                        error: function (xhr) {
                            Botble.handleError(xhr);
                        },
                    });
                });
            }

            if (reverifyBtn) {
                reverifyBtn.addEventListener('click', function () {
                    $.ajax({
                        url: reverifyUrl,
                        method: 'POST',
                        success: function (response) {
                            if (response.error) {
                                Botble.showError(response.message);
                                return;
                            }
                            Botble.showSuccess(response.message || 'Verified.');
                            window.location.reload();
                        },
                        error: function (xhr) {
                            Botble.handleError(xhr);
                        },
                    });
                });
            }

            var updateNowConfirmBtn = document.getElementById('license-manager-update-now-confirm');
            var updateNowLog = document.getElementById('license-manager-update-now-log');

            if (updateNowConfirmBtn) {
                updateNowConfirmBtn.addEventListener('click', function () {
                    updateNowConfirmBtn.disabled = true;
                    updateNowConfirmBtn.querySelector('.icon') && updateNowConfirmBtn.querySelector('.icon').remove();
                    updateNowConfirmBtn.insertAdjacentHTML('afterbegin', '<span class="spinner-border spinner-border-sm me-2" role="status"></span>');
                    updateNowConfirmBtn.append(@json(' ' . trans("{$transPrefix}.license.update_now_in_progress")));

                    $.ajax({
                        url: updateNowUrl,
                        method: 'POST',
                        timeout: 300000,
                        success: function (response) {
                            renderSteps(response.data && response.data.steps);

                            if (response.error) {
                                Botble.showError(response.message);
                                updateNowConfirmBtn.disabled = false;
                                return;
                            }

                            Botble.showSuccess(response.message || 'Updated.');
                            setTimeout(function () { window.location.reload(); }, 1500);
                        },
                        error: function (xhr) {
                            renderSteps(xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.steps);
                            Botble.handleError(xhr);
                            updateNowConfirmBtn.disabled = false;
                        },
                    });
                });
            }

            function renderSteps(steps) {
                if (!updateNowLog || !steps || !steps.length) {
                    return;
                }

                updateNowLog.classList.remove('d-none');
                updateNowLog.textContent = steps.map(function (s) {
                    return s.at + '  ' + s.step;
                }).join('\n');
            }
        })();
    </script>
@endsection
