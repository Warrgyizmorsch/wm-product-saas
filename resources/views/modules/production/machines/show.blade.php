@extends('layouts.duralux')

@section('title', $machine->name . ' | SaaS ERP')
@section('page-title', 'Plant Overview')
@section('breadcrumb', $machine->code)

@section('page-actions')
    <div class="d-flex align-items-center gap-2">
        <x-ui.button :href="route('production.logs.create', ['plant_id' => $machine->id])" variant="primary" icon="feather-edit-3">
            Log Day Production
        </x-ui.button>
        @can('update', $machine)
            <x-ui.button :href="route('production.plants.edit', $machine->id)" variant="light" class="border" icon="feather-edit-2">
                Edit Plant
            </x-ui.button>
        @endcan
        <x-ui.button :href="route('production.plants.index')" variant="light" class="border">
            All Plants
        </x-ui.button>
    </div>
@endsection

@section('content')
    <div class="erp-single-panel">
        <div class="row g-3 mb-4">
            <div class="col-md-3">
                <div class="card border h-100"><div class="card-body">
                    <small class="text-muted text-uppercase fw-bold">Plant Code</small>
                    <div class="fs-5 fw-bold font-monospace text-dark mt-1">{{ $machine->code }}</div>
                </div></div>
            </div>
            <div class="col-md-3">
                <div class="card border h-100"><div class="card-body">
                    <small class="text-muted text-uppercase fw-bold">Plant Name</small>
                    <div class="fs-5 fw-bold text-dark mt-1">{{ $machine->name }}</div>
                    <small class="text-muted">{{ $machine->company?->company_name ?? 'Shared' }} &bull; {{ $machine->branch?->name ?? 'All Branches' }}</small>
                </div></div>
            </div>
            <div class="col-md-3">
                <div class="card border h-100"><div class="card-body">
                    <small class="text-muted text-uppercase fw-bold">Default Warehouse</small>
                    <div class="fw-semibold text-dark mt-1">{{ $machine->defaultWarehouse?->name ?? 'Default Tenant Warehouse' }}</div>
                </div></div>
            </div>
            <div class="col-md-3">
                <div class="card border h-100"><div class="card-body">
                    <small class="text-muted text-uppercase fw-bold">Status</small>
                    <div class="mt-2"><x-ui.status-badge :status="$machine->status" /></div>
                </div></div>
            </div>
        </div>

        <h6 class="fw-bold text-dark mb-3">Daily Production Logs ({{ $recentLogs->count() }})</h6>
        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead class="table-light">
                    <tr>
                        <th>Date</th>
                        <th>Mode</th>
                        <th>Shift</th>
                        <th>Products Logged</th>
                        <th class="text-end">Total Output (MT)</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($recentLogs as $log)
                        <tr>
                            <td class="fw-semibold font-monospace">{{ $log->log_date?->format('d M Y') }}</td>
                            <td>
                                <span class="badge {{ $log->log_mode === 'shift' ? 'bg-soft-info text-info' : 'bg-soft-primary text-primary' }}">
                                    {{ $log->log_mode === 'shift' ? 'Per Shift' : 'Whole Day' }}
                                </span>
                            </td>
                            <td>{{ $log->shift?->name ?? $log->shift_name ?? 'Full Day' }}</td>
                            <td>{{ $log->entries->map(fn ($e) => $e->product?->name)->filter()->unique()->join(', ') ?: '—' }}</td>
                            <td class="text-end fw-bold font-monospace">{{ number_format((float) $log->entries->sum('produced_qty_mt'), 4) }} MT</td>
                            <td class="text-end">
                                <a href="{{ route('production.logs.show', $log->id) }}" class="btn btn-xs btn-light border">View Log</a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="text-center text-muted py-4">No daily logs recorded for this plant yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endsection
