@extends('layouts.duralux')

@section('title', 'QC Report | SaaS ERP')
@section('page-title', 'QC Quality Report')
@section('breadcrumb', 'QC Report')

@section('page-actions')
    <div class="d-flex align-items-center gap-2">
        <a href="{{ route('qc.reports.index', array_merge(request()->query(), ['export' => 'csv'])) }}" class="btn btn-sm btn-light border">
            <i class="feather-download me-1"></i> Export CSV
        </a>
        <button type="button" onclick="window.print()" class="btn btn-sm btn-light border">
            <i class="feather-printer me-1"></i> Print
        </button>
        <x-ui.button :href="route('qc.logs.create')" variant="primary" icon="feather-plus">
            New QC Entry
        </x-ui.button>
    </div>
@endsection

@section('content')
    <div class="erp-single-panel">
        {{-- Filters Card --}}
        <div class="card border mb-4">
            <div class="card-header bg-light py-2 d-flex justify-content-between align-items-center">
                <h6 class="fw-bold mb-0 fs-13"><i class="feather-filter me-1"></i>Filter QC Report (Day / Shift / Batch)</h6>
                <div class="d-flex gap-2 fs-11">
                    <span class="badge bg-soft-success text-success">Green = Pass / In Range</span>
                    <span class="badge bg-soft-danger text-danger">Red = Fail / Out of Range</span>
                </div>
            </div>
            <div class="card-body py-3">
                <form method="GET" action="{{ route('qc.reports.index') }}" class="row g-2 align-items-end">
                    <div class="col-md-2">
                        <label class="form-label fs-11 fw-semibold text-muted mb-1">Specific Date</label>
                        <input type="date" name="test_date" value="{{ request('test_date') }}" class="form-control form-control-sm">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label fs-11 fw-semibold text-muted mb-1">From Date</label>
                        <input type="date" name="from_date" value="{{ request('from_date') }}" class="form-control form-control-sm">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label fs-11 fw-semibold text-muted mb-1">To Date</label>
                        <input type="date" name="to_date" value="{{ request('to_date') }}" class="form-control form-control-sm">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label fs-11 fw-semibold text-muted mb-1">Entry Mode</label>
                        <select name="entry_mode" class="form-select form-select-sm">
                            <option value="">All Modes</option>
                            <option value="hourly" @selected(request('entry_mode') === 'hourly')>Hourly</option>
                            <option value="shift" @selected(request('entry_mode') === 'shift')>Per Shift</option>
                            <option value="daily" @selected(request('entry_mode') === 'daily')>End of Day</option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label fs-11 fw-semibold text-muted mb-1">Shift</label>
                        <select name="shift_id" class="form-select form-select-sm">
                            <option value="">All Shifts</option>
                            @foreach($shifts as $s)
                                <option value="{{ $s->id }}" @selected(request('shift_id') == $s->id)>{{ $s->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label fs-11 fw-semibold text-muted mb-1">Batch Number</label>
                        <input type="text" name="batch_number" value="{{ request('batch_number') }}" class="form-control form-control-sm font-monospace" placeholder="Search batch...">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label fs-11 fw-semibold text-muted mb-1">Product</label>
                        <select name="product_id" class="form-select form-select-sm">
                            <option value="">All Products</option>
                            @foreach($products as $p)
                                <option value="{{ $p->id }}" @selected(request('product_id') == $p->id)>{{ $p->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label fs-11 fw-semibold text-muted mb-1">Plant</label>
                        <select name="plant_id" class="form-select form-select-sm">
                            <option value="">All Plants</option>
                            @foreach($plants as $pl)
                                <option value="{{ $pl->id }}" @selected(request('plant_id') == $pl->id)>{{ $pl->name }} ({{ $pl->code }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-6 d-flex gap-2 justify-content-end">
                        <button type="submit" class="btn btn-sm btn-primary px-3">
                            <i class="feather-bar-chart-2 me-1"></i> Show QC Report
                        </button>
                        @if(request()->hasAny(['test_date', 'from_date', 'to_date', 'entry_mode', 'shift_id', 'batch_number', 'product_id', 'plant_id']))
                            <a href="{{ route('qc.reports.index') }}" class="btn btn-sm btn-light border">Reset</a>
                        @endif
                    </div>
                </form>
            </div>
        </div>

        {{-- Summary KPIs --}}
        <div class="row g-3 mb-4">
            <div class="col-md-3">
                <div class="card border h-100"><div class="card-body py-3">
                    <small class="text-muted text-uppercase fw-bold fs-10">QC Rows</small>
                    <div class="fs-4 fw-bold text-dark font-monospace mt-1">{{ $rows->count() }}</div>
                </div></div>
            </div>
            <div class="col-md-3">
                <div class="card border h-100"><div class="card-body py-3">
                    <small class="text-muted text-uppercase fw-bold fs-10">Total Parameter Readings</small>
                    <div class="fs-4 fw-bold text-primary font-monospace mt-1">{{ $totalChecks }}</div>
                </div></div>
            </div>
            <div class="col-md-3">
                <div class="card border border-success h-100 bg-soft-success"><div class="card-body py-3">
                    <small class="text-success text-uppercase fw-bold fs-10">Passed</small>
                    <div class="fs-4 fw-bold text-success font-monospace mt-1">{{ $passedChecks }}</div>
                </div></div>
            </div>
            <div class="col-md-3">
                <div class="card border border-danger h-100 bg-soft-danger"><div class="card-body py-3">
                    <small class="text-danger text-uppercase fw-bold fs-10">Failed</small>
                    <div class="fs-4 fw-bold text-danger font-monospace mt-1">{{ $failedChecks }}</div>
                </div></div>
            </div>
        </div>

        {{-- Excel Format Grid --}}
        <div class="card border">
            <div class="table-responsive">
                <table class="table table-bordered table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Date</th>
                            <th>Batch / Product</th>
                            <th>Plant</th>
                            <th>Time / Shift</th>
                            @foreach($columns as $col)
                                <th class="text-center">
                                    <div>{{ $col->name }}</div>
                                    <div class="fs-10 fw-normal text-muted font-monospace">{{ $col->rangeLabel() }}</div>
                                </th>
                            @endforeach
                            <th>Remarks</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($rows as $row)
                            @php
                                $log = $row->log;
                                $valsByParam = $row->values->keyBy('qc_parameter_id');
                            @endphp
                            <tr>
                                <td class="font-monospace fw-semibold fs-12">
                                    <a href="{{ route('qc.logs.show', $log->id) }}" class="text-decoration-none">
                                        {{ $log?->test_date?->format('d M Y') ?? '—' }}
                                    </a>
                                </td>
                                <td class="fs-12">
                                    <div class="fw-bold text-dark">{{ $log?->product?->name ?? '—' }}</div>
                                    @if($log?->batch_number)
                                        <span class="badge bg-soft-primary text-primary font-monospace">{{ $log->batch_number }}</span>
                                    @else
                                        <span class="badge bg-soft-warning text-warning">In-Production</span>
                                    @endif
                                </td>
                                <td class="fs-12 text-muted">{{ $log?->plant?->name ?? '—' }}</td>
                                <td class="fs-12 font-monospace fw-semibold">{{ $row->shift?->name ?? $row->slot_label }}</td>
                                @foreach($columns as $col)
                                    @php
                                        $cell = $valsByParam->get($col->id);
                                        $passed = $cell ? ($cell->is_passed ?? $col->evaluateValue($cell->value)) : null;
                                        $cellClass = $passed === true
                                            ? 'bg-soft-success text-success fw-bold'
                                            : ($passed === false ? 'bg-soft-danger text-danger fw-bold' : 'text-muted');
                                    @endphp
                                    <td class="text-center font-monospace {{ $cellClass }}">
                                        {{ $cell?->value ?? '—' }}
                                    </td>
                                @endforeach
                                <td class="fs-12 text-muted">{{ $row->remarks ?: '—' }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="{{ 5 + $columns->count() }}" class="text-center text-muted py-5">
                                    No QC records found for the selected filters.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
@endsection
