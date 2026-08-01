<div class="row mb-3 g-2">
    <div class="col-12">
        <div class="card">
            <div class="card-header">
                <h3 class="card-title">
                    <x-core::icon name="ti ti-chart-line" class="text-secondary" />
                    Views by Date (custom range)
                </h3>
                <div class="card-actions text-secondary small">
                    Added by Server Side Tracking &mdash; the panel above is Botble's own, fixed to the last 30 days.
                </div>
            </div>
            <div class="card-body">
                <form method="GET" action="{{ url()->current() }}" class="d-flex flex-wrap align-items-end gap-2 mb-3">
                    <div>
                        <label class="form-label mb-1">From</label>
                        <input type="date" name="sst_views_from" class="form-control form-control-sm" value="{{ $from->toDateString() }}">
                    </div>
                    <div>
                        <label class="form-label mb-1">To</label>
                        <input type="date" name="sst_views_to" class="form-control form-control-sm" value="{{ $to->toDateString() }}">
                    </div>
                    <button type="submit" class="btn btn-sm btn-primary">
                        <x-core::icon name="ti ti-filter" class="me-1" /> Apply
                    </button>
                    @if ($hasCustomRange)
                        <a href="{{ url()->current() }}" class="btn btn-sm btn-outline-secondary">Reset to last 30 days</a>
                    @endif
                </form>

                @if ($rows->isEmpty())
                    <div class="empty py-3">
                        <div class="empty-icon">
                            <x-core::icon name="ti ti-eye-off" style="--bb-icon-size: 2.5rem;" />
                        </div>
                        <p class="empty-title">No views recorded in this range.</p>
                    </div>
                @else
                    <div class="table-responsive">
                        <table class="table table-vcenter card-table table-striped">
                            <thead>
                                <tr>
                                    <th>Date</th>
                                    <th class="text-end">Views</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($rows as $row)
                                    <tr>
                                        <td>
                                            <div class="d-flex align-items-center">
                                                <x-core::icon name="ti ti-calendar" class="me-2" />
                                                {{ \Illuminate\Support\Carbon::parse($row->date)->format('D, M j, Y') }}
                                            </div>
                                        </td>
                                        <td class="text-end">
                                            <span class="badge bg-blue text-blue-fg">{{ number_format($row->views) }}</span>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                            <tfoot>
                                <tr>
                                    <th>Total ({{ $from->toDateString() }} &ndash; {{ $to->toDateString() }})</th>
                                    <th class="text-end">
                                        <span class="badge bg-green text-green-fg">{{ number_format($rows->sum('views')) }}</span>
                                    </th>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                @endif
            </div>
        </div>
    </div>
</div>
