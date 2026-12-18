@extends('layouts.duralux')

@section('title', 'Daily Plant Production Logs | SaaS ERP')
@section('page-title', 'Daily Plant Production Logs')
@section('breadcrumb', 'Daily Plant Logs')

@section('page-actions')
    <div class="d-flex align-items-center gap-2">
        <x-ui.button :href="route('production.reports.cost')" variant="light" class="border" icon="feather-bar-chart-2">
            Cost Report
        </x-ui.button>
        @can('create', App\Domains\Production\Models\PlantProductionLog::class)
            <x-ui.button :href="route('production.logs.create')" variant="primary" icon="feather-plus">
                New Daily Plant Log
            </x-ui.button>
        @endcan
    </div>
@endsection

@section('content')
    <div class="erp-single-panel">
        <div class="d-flex align-items-center justify-content-between mb-3 flex-wrap gap-2">
            <h5 class="fw-bold text-dark mb-0">Plant Logs</h5>
            <form method="GET" action="{{ route('production.logs.index') }}" class="d-flex gap-2 flex-wrap align-items-center">
                <select name="branch_id" class="form-select form-select-sm" style="width: auto;">
                    <option value="">All Branches</option>
                    @foreach($branches ?? [] as $b)
                        <option value="{{ $b->id }}" @selected(request('branch_id') == $b->id)>{{ $b->company?->company_name ?? 'Company' }} — {{ $b->name }}</option>
                    @endforeach
                </select>
                <select name="plant_id" class="form-select form-select-sm" style="width: auto;">
                    <option value="">All Plants</option>
                    @foreach($plants as $p)
                        <option value="{{ $p->id }}" @selected(request('plant_id') == $p->id)>{{ $p->name }} ({{ $p->code }})</option>
                    @endforeach
                </select>
                <select name="log_mode" class="form-select form-select-sm" style="width: auto;">
                    <option value="">All Modes</option>
                    <option value="daily" @selected(request('log_mode') === 'daily')>Whole Day</option>
                    <option value="shift" @selected(request('log_mode') === 'shift')>Per Shift</option>
                </select>
                <input type="date" name="from_date" value="{{ request('from_date') }}" class="form-control form-control-sm" style="width: auto;" title="From Date">
                <input type="date" name="to_date" value="{{ request('to_date') }}" class="form-control form-control-sm" style="width: auto;" title="To Date">
                <button type="submit" class="btn btn-sm btn-primary">Filter</button>
                @if(request()->hasAny(['branch_id', 'plant_id', 'log_mode', 'from_date', 'to_date']))
                    <a href="{{ route('production.logs.index') }}" class="btn btn-sm btn-light border">Reset</a>
                @endif
            </form>
        </div>

        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead class="table-light">
                    <tr>
                        <th>Date</th>
                        <th>Company / Branch</th>
                        <th>Plant</th>
                        <th>Mode / Shift</th>
                        <th>Products Logged</th>
                        <th>Linked SO(s)</th>
                        <th class="text-end">Total Output (MT)</th>
                        <th class="text-end">Hours / Units</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($logs as $log)
                        @php
                            $totalMt = (float) $log->entries->sum('produced_qty_mt');
                            $totalHrs = (float) $log->entries->sum('running_hours');
                            $totalUnits = (float) $log->entries->sum('units_consumed');
                            $totalBags = (float) $log->entries->sum('bags_count');
                        @endphp
                        <tr>
                            <td class="fw-bold font-monospace">{{ $log->log_date?->format('d M Y') }}</td>
                            <td class="fs-12">
                                <span class="fw-semibold text-dark">{{ $log->company?->company_name ?? $log->plant?->company?->company_name ?? '—' }}</span>
                                <div class="fs-11 text-muted">{{ $log->branch?->name ?? $log->plant?->branch?->name ?? 'All Branches' }}</div>
                            </td>
                            <td class="fw-semibold">
                                {{ $log->plant?->name ?? '—' }}
                                <div class="fs-11 text-muted font-monospace">{{ $log->plant?->code }}</div>
                            </td>
                            <td>
                                <span class="badge {{ $log->log_mode === 'shift' ? 'bg-soft-info text-info' : 'bg-soft-primary text-primary' }}">
                                    {{ $log->log_mode === 'shift' ? ('Shift: ' . ($log->shift?->name ?? $log->shift_name ?? 'Shift')) : 'Whole Day' }}
                                </span>
                            </td>
                            <td class="fs-12">
                                @foreach($log->entries as $entry)
                                    <div>
                                        <strong>{{ $entry->product?->name }}</strong>
                                        @if($entry->bags_count)
                                            <span class="text-muted">({{ rtrim(rtrim(number_format($entry->bags_count, 1), '0'), '.') }} bags)</span>
                                        @endif
                                        @if($entry->batch_number)
                                            <span class="badge bg-soft-warning text-warning font-monospace ms-1">{{ $entry->batch_number }}</span>
                                        @endif
                                    </div>
                                @endforeach
                            </td>
                            <td class="fs-12 font-monospace">
                                {{ $log->entries->map(fn ($e) => $e->salesOrder?->sales_order_number)->filter()->unique()->join(', ') ?: 'Direct Stock' }}
                            </td>
                            <td class="text-end font-monospace fw-bold text-success">
                                {{ rtrim(rtrim(number_format($totalMt, 3), '0'), '.') ?: '0' }} MT
                                <div class="fs-10 text-muted">{{ number_format($totalMt * 1000, 0) }} kg @if($totalBags > 0) · {{ rtrim(rtrim(number_format($totalBags, 1), '0'), '.') }} bags @endif</div>
                            </td>
                            <td class="text-end font-monospace fs-12 text-muted">
                                {{ rtrim(rtrim(number_format($totalHrs, 2), '0'), '.') ?: '0' }} hrs / {{ rtrim(rtrim(number_format($totalUnits, 1), '0'), '.') ?: '0' }} kWh
                            </td>
                            <td class="text-end">
                                <div class="d-inline-flex gap-1">
                                    <a href="{{ route('production.reports.cost', ['log_id' => $log->id]) }}" class="btn btn-xs btn-soft-primary">Report</a>
                                    <a href="{{ route('production.logs.show', $log->id) }}" class="btn btn-xs btn-light border">View</a>
                                    @can('delete', $log)
                                        <form method="POST" action="{{ route('production.logs.destroy', $log->id) }}" class="d-inline" onsubmit="return confirm('Delete this log and reverse stock entries?');">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-xs btn-light border text-danger">Delete</button>
                                        </form>
                                    @endcan
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="text-center text-muted py-5">
                                No daily plant production logs recorded yet. <a href="{{ route('production.logs.create') }}">Record today's first log</a>.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="mt-3">
            {{ $logs->links() }}
        </div>
    </div>
@endsection
