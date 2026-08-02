@extends('core/base::layouts.master')

@php
    $rangeChips = [
        'today' => 'Today',
        'last_7_days' => 'Last 7 days',
        'last_30_days' => 'Last 30 days',
        'all_time' => 'All time',
    ];
    $sortOptions = [
        'most_viewed' => 'Most viewed',
        'best_conversion' => 'Best conversion',
        'most_fb_clicks' => 'Most FB clicks',
        'most_recent_order' => 'Most recent order',
    ];
@endphp

@section('content')
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <h2 class="mb-0">Views Analytics</h2>
        <div class="d-flex gap-2">
            <a class="btn btn-light" href="{{ route('botble-server-side-tracking.dashboard') }}"><x-core::icon name="ti ti-arrow-left" /> Dashboard</a>
        </div>
    </div>

    <div class="row g-3 mb-3">
        <div class="col-sm-6 col-lg-4">
            <div class="card h-100">
                <div class="card-body d-flex align-items-center gap-3">
                    <span class="avatar bg-blue-lt"><x-core::icon name="ti ti-eye" no-margin /></span>
                    <div>
                        <div class="subheader">Views ({{ $rangeLabel }})</div>
                        <div class="h2 mb-0">{{ number_format($cards['views_in_range']) }}</div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-sm-6 col-lg-4">
            <div class="card h-100">
                <div class="card-body d-flex align-items-center gap-3">
                    <span class="avatar bg-green-lt"><x-core::icon name="ti ti-chart-bar" no-margin /></span>
                    <div>
                        <div class="subheader">Total views (all-time)</div>
                        <div class="h2 mb-0">{{ number_format($cards['total_views']) }}</div>
                    </div>
                    <span class="ms-auto text-secondary" title="Sum of ec_product_views.views since Botble started tracking this product on this install -- not necessarily since the product was created. Always the full lifetime total, regardless of the filter above -- a fixed reference point, not tied to the selected range.">
                        <x-core::icon name="ti ti-info-circle" no-margin />
                    </span>
                </div>
            </div>
        </div>
        <div class="col-sm-6 col-lg-4">
            <div class="card h-100">
                <div class="card-body d-flex align-items-center gap-3">
                    <span class="avatar bg-purple-lt"><x-core::icon name="ti ti-brand-facebook" no-margin /></span>
                    <div>
                        <div class="subheader">FB catalog clicks ({{ $rangeLabel }})</div>
                        <div class="h2 mb-0">{{ number_format($cards['fb_clicks_in_range']) }}</div>
                    </div>
                    <span class="ms-auto text-secondary" title="Derived, best-effort: ViewContent events in this range whose captured page URL contains fbclid, or whose browser carried Meta's _fbc click-id cookie. Requires 'Enable event logs' and the server ViewContent toggle to be on in Settings.">
                        <x-core::icon name="ti ti-info-circle" no-margin />
                    </span>
                </div>
            </div>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-body py-2">
            <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                <div class="btn-group" role="group">
                    @foreach ($rangeChips as $value => $label)
                        <a class="btn btn-sm {{ $range === $value ? 'btn-primary' : 'btn-outline-secondary' }}"
                           href="{{ route('botble-server-side-tracking.views-analytics', ['range' => $value, 'sort' => $sort]) }}">
                            {{ $label }}
                        </a>
                    @endforeach
                </div>
                <select name="sort" class="form-select form-select-sm ms-auto" style="width:auto;" onchange="location.href='{{ route('botble-server-side-tracking.views-analytics') }}?range={{ $range }}{{ $range === 'custom' ? '&date_from=' . $from->toDateString() . '&date_to=' . $to->toDateString() : '' }}&sort=' + this.value">
                    @foreach ($sortOptions as $value => $label)
                        <option value="{{ $value }}" @selected($sort === $value)>Sort: {{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <form method="GET" action="{{ route('botble-server-side-tracking.views-analytics') }}" class="d-flex flex-wrap align-items-end gap-2">
                <input type="hidden" name="range" value="custom">
                <input type="hidden" name="sort" value="{{ $sort }}">
                <div>
                    <label class="form-label mb-1 small text-secondary">Custom range: from</label>
                    <input type="date" name="date_from" class="form-control form-control-sm" value="{{ $range === 'custom' ? $from->toDateString() : '' }}">
                </div>
                <div>
                    <label class="form-label mb-1 small text-secondary">to</label>
                    <input type="date" name="date_to" class="form-control form-control-sm" value="{{ $range === 'custom' ? $to->toDateString() : '' }}">
                </div>
                <button type="submit" class="btn btn-sm {{ $range === 'custom' ? 'btn-primary' : 'btn-outline-secondary' }}">
                    <x-core::icon name="ti ti-filter" class="me-1" /> Apply custom range
                </button>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <h3 class="card-title"><x-core::icon name="ti ti-package" class="text-secondary" /> Product performance</h3>
            <div class="card-actions text-secondary small">{{ $rangeLabel }}</div>
        </div>
        <div class="table-responsive">
            <table class="table table-vcenter card-table mb-0">
                <thead>
                    <tr>
                        <th>Product</th>
                        <th class="text-end">Views</th>
                        <th class="text-end">FB catalog clicks</th>
                        <th class="text-end">Orders</th>
                        <th class="text-end">Conversion rate</th>
                        <th class="text-end">Last order date</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rows as $row)
                        <tr>
                            <td>
                                <a href="{{ route('products.view', $row['product_id']) }}">{{ $row['name'] }}</a>
                            </td>
                            <td class="text-end">{{ number_format($row['views']) }}</td>
                            <td class="text-end">{{ number_format($row['fb_clicks']) }}</td>
                            <td class="text-end">{{ number_format($row['orders']) }}</td>
                            <td class="text-end">
                                @if ($row['conversion_rate'] === null)
                                    <span class="text-secondary">&mdash;</span>
                                @else
                                    <span class="badge {{ $row['conversion_rate'] > 0 ? 'bg-success-lt text-success' : 'bg-secondary-lt text-secondary' }}">{{ number_format($row['conversion_rate'], 2) }}%</span>
                                @endif
                            </td>
                            <td class="text-end">
                                @if ($row['last_order_date'] === null)
                                    <span class="text-secondary">&mdash;</span>
                                @else
                                    {{ \Illuminate\Support\Carbon::parse($row['last_order_date'])->format('M j, Y') }}
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="text-center text-secondary py-5">
                                <x-core::icon name="ti ti-database-off" size="lg" class="d-block mx-auto mb-2" />
                                No product views or orders in this range.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="card-footer text-secondary small">
            Views come from Botble core's own <code>ec_product_views</code> table. FB catalog clicks are a derived,
            best-effort signal (ViewContent events whose page URL carried <code>fbclid</code>, or whose browser had
            Meta's <code>_fbc</code> click-id cookie) from this plugin's own event log -- it will read 0 wherever no
            such traffic has occurred. Last order date and Orders only count completed orders placed within the
            selected range.
        </div>
    </div>
@endsection
