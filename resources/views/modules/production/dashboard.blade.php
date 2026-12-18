@extends('layouts.duralux')

@section('title', 'Production Dashboard | SaaS ERP')
@section('page-title', 'Production Overview')
@section('breadcrumb', 'Production Dashboard')

@section('page-actions')
    <div class="d-flex align-items-center gap-2">
        <x-ui.button :href="route('production.reports.cost')" variant="light" class="border" icon="feather-bar-chart-2">
            Cost Report
        </x-ui.button>
        <x-ui.button :href="route('production.orders.index')" variant="light" class="border" icon="feather-clipboard">
            Sales Orders Queue
        </x-ui.button>
        @can('create', App\Domains\Production\Models\PlantProductionLog::class)
            <x-ui.button :href="route('production.logs.create')" variant="primary" icon="feather-plus">
                Log Daily Production
            </x-ui.button>
        @endcan
    </div>
@endsection

@section('content')
    <div class="erp-single-panel">
        <div class="row g-3 mb-4">
            <div class="col-md-3">
                <div class="card border h-100"><div class="card-body">
                    <small class="text-muted text-uppercase fw-bold">Sales Orders to Produce</small>
                    <h3 class="fw-bold text-primary mt-2 mb-0 font-monospace">{{ number_format($pendingSoCount) }}</h3>
                    <small class="text-muted">Confirmed / Active orders</small>
                </div></div>
            </div>
            <div class="col-md-3">
                <div class="card border h-100"><div class="card-body">
                    <small class="text-muted text-uppercase fw-bold">Active Plants</small>
                    <h3 class="fw-bold text-dark mt-2 mb-0 font-monospace">{{ number_format($activePlantsCount) }}</h3>
                    <small class="text-muted">Operational plants</small>
                </div></div>
            </div>
            <div class="col-md-3">
                <div class="card border h-100"><div class="card-body">
                    <small class="text-muted text-uppercase fw-bold">Today's Output</small>
                    <h3 class="fw-bold text-success mt-2 mb-0 font-monospace">{{ rtrim(rtrim(number_format($todayMt, 3), '0'), '.') ?: '0' }} MT</h3>
                    <small class="text-muted">{{ number_format($todayMt * 1000, 0) }} kg logged today</small>
                </div></div>
            </div>
            <div class="col-md-3">
                <div class="card border h-100"><div class="card-body">
                    <small class="text-muted text-uppercase fw-bold">This Month Output</small>
                    <h3 class="fw-bold text-info mt-2 mb-0 font-monospace">{{ rtrim(rtrim(number_format($monthMt, 3), '0'), '.') ?: '0' }} MT</h3>
                    <small class="text-muted">{{ number_format($monthMt * 1000, 0) }} kg this month</small>
                </div></div>
            </div>
        </div>

        {{-- Quick Production Cost Report Launcher (Batch / Shift / Plant wise) --}}
        <div class="card border mb-4">
            <div class="card-header bg-light py-2 d-flex justify-content-between align-items-center">
                <h6 class="fw-bold mb-0 fs-13"><i class="feather-bar-chart-2 me-1 text-primary"></i>Generate Batch / Shift Cost Report</h6>
                <a href="{{ route('production.reports.cost') }}" class="fs-12 fw-semibold text-primary">Open Full Cost Report</a>
            </div>
            <div class="card-body py-3">
                <form method="GET" action="{{ route('production.reports.cost') }}" class="row g-2 align-items-end">
                    <div class="col-md-3">
                        <label class="form-label fs-11 fw-semibold text-muted mb-1">Batch Number</label>
                        <input type="text" name="batch_number" list="dashboardBatchList" class="form-control form-control-sm font-monospace" placeholder="All or select batch...">
                        <datalist id="dashboardBatchList">
                            @foreach($batches ?? [] as $b)
                                <option value="{{ $b }}">
                            @endforeach
                        </datalist>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label fs-11 fw-semibold text-muted mb-1">Shift</label>
                        <select name="shift_id" class="form-select form-select-sm">
                            <option value="">All Shifts</option>
                            @foreach($shifts ?? [] as $s)
                                <option value="{{ $s->id }}">{{ $s->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label fs-11 fw-semibold text-muted mb-1">Plant</label>
                        <select name="plant_id" class="form-select form-select-sm">
                            <option value="">All Plants</option>
                            @foreach($plants ?? [] as $p)
                                <option value="{{ $p->id }}">{{ $p->name }} ({{ $p->code }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label fs-11 fw-semibold text-muted mb-1">From Date</label>
                        <input type="date" name="from_date" class="form-control form-control-sm">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label fs-11 fw-semibold text-muted mb-1">To Date</label>
                        <input type="date" name="to_date" class="form-control form-control-sm">
                    </div>
                    <div class="col-md-1 d-grid">
                        <button type="submit" class="btn btn-sm btn-primary">Report</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="row g-4">
            <div class="col-lg-6">
                <div class="card border h-100">
                    <div class="card-header bg-light d-flex justify-content-between align-items-center">
                        <h6 class="fw-bold mb-0">Pending Sales Orders (Items &amp; Qty Only)</h6>
                        <a href="{{ route('production.orders.index') }}" class="fs-12 fw-semibold text-primary">View All</a>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>SO Number</th>
                                    <th>Date</th>
                                    <th>Items</th>
                                    <th class="text-end">Total Qty (MT)</th>
                                    <th class="text-end">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($pendingSalesOrders as $so)
                                    <tr>
                                        <td>
                                            <a href="{{ route('production.orders.show', $so->id) }}" class="fw-bold text-primary font-monospace">
                                                {{ $so->sales_order_number }}
                                            </a>
                                        </td>
                                        <td class="text-muted fs-12">{{ $so->order_date?->format('d M Y') ?? '—' }}</td>
                                        <td class="fs-12">{{ $so->items->map(fn ($i) => $i->product?->name ?? $i->item_name)->filter()->take(2)->join(', ') }}@if($so->items->count() > 2) +{{ $so->items->count() - 2 }} more @endif</td>
                                        <td class="text-end font-monospace fw-semibold">
                                            {{ rtrim(rtrim(number_format((float) $so->items->sum('quantity'), 3), '0'), '.') ?: '0' }} MT
                                        </td>
                                        <td class="text-end">
                                            <a href="{{ route('production.logs.create', ['sales_order_id' => $so->id]) }}" class="btn btn-xs btn-soft-primary">Log</a>
                                        </td>
                                    </tr>
                                @empty
                                    <tr><td colspan="5" class="text-center text-muted py-4">No confirmed sales orders waiting.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <div class="col-lg-6">
                <div class="card border h-100">
                    <div class="card-header bg-light d-flex justify-content-between align-items-center">
                        <h6 class="fw-bold mb-0">Recent Daily Plant Logs</h6>
                        <a href="{{ route('production.logs.index') }}" class="fs-12 fw-semibold text-primary">View All</a>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>Date</th>
                                    <th>Plant</th>
                                    <th>Mode / Shift</th>
                                    <th class="text-end">Output (MT)</th>
                                    <th class="text-end">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($recentLogs as $log)
                                    <tr>
                                        <td class="font-monospace fs-12">{{ $log->log_date?->format('d M Y') }}</td>
                                        <td class="fw-semibold">{{ $log->plant?->name ?? '—' }}</td>
                                        <td class="fs-12">{{ $log->log_mode === 'shift' ? ($log->shift?->name ?? $log->shift_name ?? 'Shift') : 'Whole Day' }}</td>
                                        <td class="text-end font-monospace fw-bold text-success">
                                            {{ rtrim(rtrim(number_format((float) $log->entries->sum('produced_qty_mt'), 3), '0'), '.') ?: '0' }} MT
                                        </td>
                                        <td class="text-end">
                                            <div class="d-inline-flex gap-1">
                                                <a href="{{ route('production.reports.cost', ['log_id' => $log->id]) }}" class="btn btn-xs btn-soft-primary">Report</a>
                                                <a href="{{ route('production.logs.show', $log->id) }}" class="btn btn-xs btn-light border">Open</a>
                                            </div>
                                        </td>
                                    </tr>
                                @empty
                                    <tr><td colspan="5" class="text-center text-muted py-4">No plant logs recorded yet.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
