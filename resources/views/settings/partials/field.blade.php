{{--
    One settings field. $field is the [key, label, type, options, help] tuple from settings/index.blade.php; $settings and $showWhen
    come from that view. A row hidden by $showWhen only gets d-none: its input stays enabled and in the form, so saving keeps its
    stored value (TrackingSettings::save() stores a missing checkbox as OFF).
--}}
@php
    [$key, $label, $type, $options, $help] = $field;
    $value = old($key, $settings[$key] ?? null);
    [$controlKey, $showState] = isset($showWhen[$key]) ? explode('=', $showWhen[$key]) : [null, null];
    $showValue = $showState === 'on';
    $hidden = $controlKey !== null && (bool) ($settings[$controlKey] ?? false) !== $showValue;
@endphp
<div class="col-md-6 @if ($hidden) d-none @endif" @if ($controlKey !== null) data-sst-show-when="{{ $controlKey }}" data-sst-show-value="{{ $showValue ? '1' : '0' }}" @endif>
    @if ($type === 'checkbox')
        <label class="form-check form-switch mb-0">
            <input class="form-check-input" id="{{ $key }}" type="checkbox" name="{{ $key }}" value="1" @checked((bool) $value)>
            <span class="form-check-label fw-medium">{{ $label }}</span>
        </label>
    @else
        <label class="form-label mb-1" for="{{ $key }}">{{ $label }}</label>
        @if ($type === 'select')
            <select class="form-select" id="{{ $key }}" name="{{ $key }}">
                @foreach ($options as $optionValue => $optionLabel)
                    <option value="{{ $optionValue }}" @selected($value === $optionValue)>{{ $optionLabel }}</option>
                @endforeach
            </select>
        @elseif ($type === 'textarea')
            <textarea class="form-control" id="{{ $key }}" name="{{ $key }}" rows="4" placeholder="example.com">{{ $value }}</textarea>
        @else
            <input class="form-control" id="{{ $key }}" type="{{ $type }}" name="{{ $key }}" value="{{ $value }}">
        @endif
    @endif
    @if ($help)
        <div class="form-text mt-1">{{ $help }}</div>
    @endif
</div>
