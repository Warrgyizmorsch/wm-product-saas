@extends('layouts.duralux')

@section('title', 'QC Entry Logs | SaaS ERP')
@section('page-title', 'QC Entry Logs')
@section('breadcrumb', 'QC Entry Logs')

@section('page-actions')
    <div class="d-flex align-items-center gap-2">
        <x-ui.button :href="route('qc.reports.index')" variant="light" class="border" icon="feather-bar-chart-2">
            QC Report
        </x-ui.button>
        <x-ui.button :href="route('qc.logs.create')" variant="primary" icon="feather-plus">
            New QC Entry Sheet
        </x-ui.button>
    </div>
@endsection

@section('content')
    <div class="erp-single-panel">
        @if (session('success'))
            <x-ui.toast :auto="true" type="success" :title="session('success')" />
        @endif

        <div class="d-flex align-items-center justify-content-between mb-3 flex-wrap gap-2">
            <h5 class="fw-bold text-dark mb-0">QC Sheets</h5>
            <form method="GET" action="{{ route('qc.logs.index') }}" class="d-flex gap-2 flex-wrap align-items-center">
                <input type="text" name="batch_number" value="{{ request('batch_number') }}" class="form-control form-control-sm font-monospace" style="width: 170px;" placeholder="Batch #...">
                <select name="entry_mode" class="form-select form-select-sm" style="width: auto;">
                    <option value="">All Modes</option>
                    <option value="hourly" @selected(request('entry_mode') === 'hourly')>Hourly</option>
                    <option value="shift" @selected(request('entry_mode') === 'shift')>Per Shift</option>
                    <option value="daily" @selected(request('entry_mode') === 'daily')>End of Day</option>
                </select>
                <input type="date" name="from_date" value="{{ request('from_date') }}" class="form-control form-control-sm" style="width: auto;">
                <input type="date" name="to_date" value="{{ request('to_date') }}" class="form-control form-control-sm" style="width: auto;">
                <button type="submit" class="btn btn-sm btn-primary">Filter</button>
                @if(request()->hasAny(['batch_number', 'entry_mode', 'from_date', 'to_date']))
                    <a href="{{ route('qc.logs.index') }}" class="btn btn-sm btn-light border">Reset</a>
                @endif
            </form>
        </div>

        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead class="table-light">
                    <tr>
                        <th>Date</th>
                        <th>Source &amp; Batch</th>
                        <th>Product / Plant</th>
                        <th>Entry Mode</th>
                        <th>Parameters Checked</th>
                        <th class="text-center">Readings</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($logs as $log)
                        @php
                            $paramNames = collect($log->parameter_ids ?? [])->map(fn ($id) => $parametersMap->get($id)?->name)->filter();
                            $totalVals = $log->rows->flatMap->values;
                            $failCount = $totalVals->where('is_passed', false)->count();
                            $passCount = $totalVals->where('is_passed', true)->count();
                        @endphp
                        <tr>
                            <td class="fw-bold font-monospace">{{ $log->test_date?->format('d M Y') }}</td>
                            <td class="fs-12">
                                <span class="badge {{ $log->source_type === 'batch' ? 'bg-soft-primary text-primary' : 'bg-soft-warning text-warning' }}">
                                    {{ $log->source_type === 'batch' ? 'Batch' : 'In-Production' }}
                                </span>
                                @if($log->batch_number)
                                    <div class="font-monospace fw-semibold text-dark mt-1">{{ $log->batch_number }}</div>
                                @endif
                            </td>
                            <td class="fs-12">
                                <div class="fw-bold text-dark">{{ $log->product?->name ?? '—' }}</div>
                                <div class="text-muted">{{ $log->plant?->name ?? '—' }}</div>
                            </td>
                            <td>
                                <span class="badge bg-light text-dark border text-capitalize">
                                    {{ $log->entry_mode === 'daily' ? 'End of Day' : ($log->entry_mode === 'shift' ? 'Per Shift' : 'Hourly') }}
                                </span>
                            </td>
                            <td class="fs-12">{{ $paramNames->join(', ') ?: '—' }}</td>
                            <td class="text-center fs-12">
                                <span class="fw-bold">{{ $log->rows->count() }}</span> rows
                                <div class="fs-11">
                                    <span class="text-success fw-semibold">{{ $passCount }} pass</span> ·
                                    <span class="text-danger fw-semibold">{{ $failCount }} fail</span>
                                </div>
                            </td>
                            <td class="text-end">
                                <div class="d-inline-flex gap-1">
                                    <a href="{{ route('qc.logs.show', $log->id) }}" class="btn btn-xs btn-light border">View</a>
                                    <form method="POST" action="{{ route('qc.logs.destroy', $log->id) }}" class="d-inline" onsubmit="return confirm('Delete this QC sheet?');">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn btn-xs btn-light border text-danger">Delete</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="text-center text-muted py-5">
                                No QC sheets logged yet. <a href="{{ route('qc.logs.create') }}">Create first QC entry sheet</a>.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="mt-3">{{ $logs->links() }}</div>
    </div>
@endsection
