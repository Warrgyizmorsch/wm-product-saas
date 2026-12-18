@extends('layouts.duralux')

@section('title', 'Production Cost Report | SaaS ERP')
@section('page-title', 'Production Cost Report')
@section('breadcrumb', 'Cost Report')

@section('page-actions')
    <div class="d-flex align-items-center gap-2">
        <a href="{{ route('production.reports.cost', array_merge(request()->query(), ['export' => 'csv'])) }}" class="btn btn-sm btn-light border">
            <i class="feather-download me-1"></i> Export CSV
        </a>
        <button type="button" onclick="window.print()" class="btn btn-sm btn-light border">
            <i class="feather-printer me-1"></i> Print
        </button>
        <x-ui.button :href="route('production.logs.index')" variant="light" class="border" icon="feather-list">
            Daily Plant Logs
        </x-ui.button>
    </div>
@endsection

@section('content')
    <div class="erp-single-panel">
        {{-- Filters Card --}}
        <div class="card border mb-4">
            <div class="card-header bg-light py-2 d-flex justify-content-between align-items-center">
                <h6 class="fw-bold mb-0 fs-13"><i class="feather-filter me-1"></i>Filter Production Cost Report</h6>
                <span class="badge bg-soft-warning text-warning fs-11">
                    Electricity Rate (Backend Static): {{ format_currency($electricityRate) }} / kWh &middot; Reporting Only
                </span>
            </div>
            <div class="card-body py-3">
                <form method="GET" action="{{ route('production.reports.cost') }}" class="row g-2 align-items-end">
                    @if(request()->filled('log_id'))
                        <input type="hidden" name="log_id" value="{{ request('log_id') }}">
                    @endif
                    <div class="col-md-2">
                        <label class="form-label fs-11 fw-semibold text-muted mb-1">Batch Number</label>
                        <input type="text" name="batch_number" list="batchOptionsList" value="{{ request('batch_number') }}" class="form-control form-control-sm font-monospace" placeholder="Search batch...">
                        <datalist id="batchOptionsList">
                            @foreach($batches as $b)
                                <option value="{{ $b }}">
                            @endforeach
                        </datalist>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label fs-11 fw-semibold text-muted mb-1">Product</label>
                        <select name="product_id" class="form-select form-select-sm">
                            <option value="">All Products</option>
                            @foreach($finishedProducts as $fp)
                                <option value="{{ $fp->id }}" @selected(request('product_id') == $fp->id)>{{ $fp->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label fs-11 fw-semibold text-muted mb-1">Plant</label>
                        <select name="plant_id" class="form-select form-select-sm">
                            <option value="">All Plants</option>
                            @foreach($plants as $p)
                                <option value="{{ $p->id }}" @selected(request('plant_id') == $p->id)>{{ $p->name }} ({{ $p->code }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label fs-11 fw-semibold text-muted mb-1">Mode / Shift</label>
                        <select name="shift_id" class="form-select form-select-sm">
                            <option value="">All Shifts</option>
                            @foreach($shifts as $s)
                                <option value="{{ $s->id }}" @selected(request('shift_id') == $s->id)>{{ $s->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label fs-11 fw-semibold text-muted mb-1">Branch</label>
                        <select name="branch_id" class="form-select form-select-sm">
                            <option value="">All Branches</option>
                            @foreach($branches as $b)
                                <option value="{{ $b->id }}" @selected(request('branch_id') == $b->id)>{{ $b->company?->company_name ?? 'Co' }} — {{ $b->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label fs-11 fw-semibold text-muted mb-1">Log Mode</label>
                        <select name="log_mode" class="form-select form-select-sm">
                            <option value="">All Modes</option>
                            <option value="daily" @selected(request('log_mode') === 'daily')>Whole Day</option>
                            <option value="shift" @selected(request('log_mode') === 'shift')>Per Shift</option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label fs-11 fw-semibold text-muted mb-1">From Date</label>
                        <input type="date" name="from_date" value="{{ request('from_date') }}" class="form-control form-control-sm">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label fs-11 fw-semibold text-muted mb-1">To Date</label>
                        <input type="date" name="to_date" value="{{ request('to_date') }}" class="form-control form-control-sm">
                    </div>
                    <div class="col-md-8 d-flex gap-2 justify-content-end">
                        <button type="submit" class="btn btn-sm btn-primary px-3">
                            <i class="feather-bar-chart-2 me-1"></i> Generate Report
                        </button>
                        @if(request()->hasAny(['log_id', 'batch_number', 'product_id', 'plant_id', 'shift_id', 'branch_id', 'log_mode', 'from_date', 'to_date']))
                            <a href="{{ route('production.reports.cost') }}" class="btn btn-sm btn-light border">Reset</a>
                        @endif
                    </div>
                </form>
            </div>
        </div>

        {{-- Summary KPIs --}}
        <div class="row g-3 mb-4">
            <div class="col-md-2">
                <div class="card border h-100"><div class="card-body py-3">
                    <small class="text-muted text-uppercase fw-bold fs-10">Total Output ({{ $summary['entries_count'] }} batches)</small>
                    <div class="fs-5 fw-bold text-success font-monospace mt-1">{{ rtrim(rtrim(number_format($summary['total_output_mt'], 3), '0'), '.') ?: '0' }} MT</div>
                    <small class="text-muted">{{ number_format($summary['total_output_mt'] * 1000, 0) }} kg</small>
                </div></div>
            </div>
            <div class="col-md-2">
                <div class="card border h-100"><div class="card-body py-3">
                    <small class="text-muted text-uppercase fw-bold fs-10">Materials &amp; Bags</small>
                    <div class="fs-5 fw-bold text-dark font-monospace mt-1">{{ format_currency($summary['total_materials_cost'] + $summary['total_bag_cost']) }}</div>
                    <small class="text-muted">RM: {{ format_currency($summary['total_materials_cost']) }} · Bags: {{ format_currency($summary['total_bag_cost']) }}</small>
                </div></div>
            </div>
            <div class="col-md-3">
                <div class="card border h-100"><div class="card-body py-3">
                    <small class="text-muted text-uppercase fw-bold fs-10">Electricity Cost</small>
                    <div class="fs-5 fw-bold text-warning font-monospace mt-1">{{ format_currency($summary['total_electricity_cost']) }}</div>
                    <small class="text-muted">{{ rtrim(rtrim(number_format($summary['total_units_consumed'], 2), '0'), '.') ?: '0' }} kWh × {{ format_currency($summary['electricity_rate']) }}</small>
                </div></div>
            </div>
            <div class="col-md-2">
                <div class="card border h-100"><div class="card-body py-3">
                    <small class="text-muted text-uppercase fw-bold fs-10">Labor Cost</small>
                    <div class="fs-5 fw-bold text-info font-monospace mt-1">{{ format_currency($summary['total_labor_cost']) }}</div>
                    <small class="text-muted">Logged direct labor cost</small>
                </div></div>
            </div>
            <div class="col-md-3">
                <div class="card border border-primary h-100 bg-soft-primary"><div class="card-body py-3">
                    <small class="text-primary text-uppercase fw-bold fs-10">Total Production Cost</small>
                    <div class="fs-4 fw-bold text-primary font-monospace mt-1">{{ format_currency($summary['grand_total_cost']) }}</div>
                    <small class="text-dark fw-semibold">Avg Cost / MT: {{ format_currency($summary['avg_cost_per_mt']) }}</small>
                </div></div>
            </div>
        </div>

        {{-- Batch Cost Breakdown Table --}}
        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead class="table-light">
                    <tr>
                        <th>Date / Batch</th>
                        <th>Plant &amp; Shift</th>
                        <th>Finished Product</th>
                        <th>Items Used Breakdown</th>
                        <th class="text-end">RM + Bags</th>
                        <th class="text-end">Electricity ({{ format_currency($electricityRate) }}/kWh)</th>
                        <th class="text-end">Labor</th>
                        <th class="text-end">Total Cost</th>
                        <th class="text-end">Cost / MT &amp; kg</th>
                        <th class="text-end">Log</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($rows as $row)
                        @php
                            $entry = $row['entry'];
                            $log = $row['log'];
                        @endphp
                        <tr>
                            <td class="fs-12">
                                <div class="fw-bold font-monospace">{{ $log?->log_date?->format('d M Y') ?? '—' }}</div>
                                <span class="badge bg-soft-primary text-primary font-monospace mt-1">{{ $row['batch_number'] }}</span>
                            </td>
                            <td class="fs-12">
                                <div class="fw-semibold">{{ $log?->plant?->name ?? '—' }}</div>
                                <span class="text-muted">
                                    {{ $log?->log_mode === 'shift' ? ('Shift: ' . ($log->shift?->name ?? $log->shift_name ?? 'Shift')) : 'Whole Day' }}
                                </span>
                            </td>
                            <td class="fs-12">
                                <div class="fw-bold text-dark">{{ $entry->product?->name ?? '—' }}</div>
                                <div class="font-monospace text-success fw-semibold">
                                    {{ rtrim(rtrim(number_format($row['produced_mt'], 3), '0'), '.') ?: '0' }} MT
                                    <span class="text-muted fw-normal">({{ number_format($row['produced_mt'] * 1000, 0) }} kg)</span>
                                </div>
                                @if($entry->bags_count)
                                    <div class="fs-11 text-muted">{{ rtrim(rtrim(number_format($entry->bags_count, 1), '0'), '.') }} bags</div>
                                @endif
                            </td>
                            <td class="fs-11">
                                @foreach($row['rm_items'] as $rm)
                                    <div>
                                        <span class="fw-semibold">{{ $rm['product_name'] }}</span>:
                                        <span class="font-monospace">{{ rtrim(rtrim(number_format($rm['quantity_mt'], 3), '0'), '.') }} MT</span>
                                        <span class="text-muted">= {{ format_currency($rm['total_cost']) }}</span>
                                    </div>
                                @endforeach
                                @if($entry->bagProduct && ($entry->bag_qty_consumed ?? 0) > 0)
                                    <div class="text-primary">
                                        Bags ({{ $entry->bagProduct->name }}): {{ rtrim(rtrim(number_format($entry->bag_qty_consumed, 1), '0'), '.') }} × {{ format_currency($row['bag_unit_cost']) }} = {{ format_currency($row['bag_cost']) }}
                                    </div>
                                @endif
                            </td>
                            <td class="text-end font-monospace fs-12">
                                <div>{{ format_currency($row['materials_cost'] + $row['bag_cost']) }}</div>
                                <div class="fs-10 text-muted">RM {{ format_currency($row['materials_cost']) }}</div>
                                @if($row['bag_cost'] > 0)
                                    <div class="fs-10 text-muted">Bags {{ format_currency($row['bag_cost']) }}</div>
                                @endif
                            </td>
                            <td class="text-end font-monospace fs-12">
                                <div>{{ format_currency($row['electricity_cost']) }}</div>
                                <div class="fs-10 text-muted">{{ rtrim(rtrim(number_format($row['units_consumed'], 2), '0'), '.') ?: '0' }} kWh × {{ format_currency($row['electricity_rate']) }}</div>
                            </td>
                            <td class="text-end font-monospace fs-12">
                                @if($entry->labor_type === 'cost')
                                    <div>{{ format_currency($row['labor_cost']) }}</div>
                                    <div class="fs-10 text-muted">Cost</div>
                                @else
                                    <div>{{ format_currency(0) }}</div>
                                    <div class="fs-10 text-muted">{{ rtrim(rtrim(number_format($entry->labor_value, 1), '0'), '.') ?: '0' }} workers (count)</div>
                                @endif
                            </td>
                            <td class="text-end font-monospace fw-bold text-primary">
                                {{ format_currency($row['total_cost']) }}
                            </td>
                            <td class="text-end font-monospace fs-12">
                                <div class="fw-bold text-dark">{{ format_currency($row['cost_per_mt']) }} / MT</div>
                                <div class="fs-10 text-muted">{{ format_currency($row['cost_per_kg']) }} / kg</div>
                                @if($row['cost_per_bag'] !== null)
                                    <div class="fs-10 text-muted">{{ format_currency($row['cost_per_bag']) }} / bag</div>
                                @endif
                            </td>
                            <td class="text-end">
                                @if($log)
                                    <a href="{{ route('production.logs.show', $log->id) }}" class="btn btn-xs btn-light border">Log #{{ $log->id }}</a>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="10" class="text-center text-muted py-5">
                                No production batches found for the selected filters.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endsection
