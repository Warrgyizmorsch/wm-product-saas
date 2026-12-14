@extends('layouts.duralux')

@section('title', 'Plants | SaaS ERP')
@section('page-title', 'Plant Master')
@section('breadcrumb', 'Plants')

@section('page-actions')
    <div class="d-flex align-items-center gap-2">
        @can('create', App\Domains\Production\Models\Machine::class)
            <x-ui.button :href="route('production.plants.create')" variant="primary" icon="feather-plus">
                New Plant
            </x-ui.button>
        @endcan
    </div>
@endsection

@section('content')
    <div class="erp-single-panel">
        @if(($unregisteredMachineryAssets ?? collect())->isNotEmpty())
            <div class="card border-warning mb-3">
                <div class="card-body py-3">
                    <div class="d-flex align-items-center gap-2 mb-2">
                        <i class="feather-alert-circle text-warning"></i>
                        <span class="fw-bold text-dark fs-13">Purchased machinery awaiting plant registration</span>
                        <span class="badge bg-soft-warning text-warning rounded-pill">{{ $unregisteredMachineryAssets->count() }}</span>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-sm mb-0">
                            <tbody>
                                @foreach($unregisteredMachineryAssets as $asset)
                                    <tr>
                                        <td class="font-monospace fw-bold text-dark" style="width: 14%;">{{ $asset->asset_code }}</td>
                                        <td>{{ $asset->name }}</td>
                                        <td class="text-muted" style="width: 20%;">{{ $asset->category->name ?? '—' }}</td>
                                        <td class="text-end" style="width: 16%;">
                                            <a href="{{ route('production.plants.create', ['asset_id' => $asset->id]) }}" class="btn btn-xs btn-primary">
                                                <i class="feather-tool me-1"></i>Register as Plant
                                            </a>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        @endif

        <div class="d-flex align-items-center justify-content-between mb-3 flex-wrap gap-2">
            <h5 class="fw-bold text-dark mb-0">Plants List</h5>
            <form method="GET" action="{{ route('production.plants.index') }}" class="d-flex gap-2 align-items-center">
                <input type="text" name="search" value="{{ request('search') }}" class="form-control form-control-sm" placeholder="Search plant name / code...">
                <select name="branch_id" class="form-select form-select-sm" style="width: auto;">
                    <option value="">All Branches</option>
                    @foreach($branches ?? [] as $b)
                        <option value="{{ $b->id }}" @selected(request('branch_id') == $b->id)>{{ $b->company?->company_name ?? 'Company' }} — {{ $b->name }}</option>
                    @endforeach
                </select>
                <select name="status" class="form-select form-select-sm" style="width: auto;">
                    <option value="">All Statuses</option>
                    @foreach($statuses as $value => $label)
                        <option value="{{ $value }}" @selected(request('status') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                <button type="submit" class="btn btn-sm btn-primary">Filter</button>
                @if(request()->hasAny(['search', 'status', 'branch_id']))
                    <a href="{{ route('production.plants.index') }}" class="btn btn-sm btn-light border">Reset</a>
                @endif
            </form>
        </div>

        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead class="table-light">
                    <tr>
                        <th>Code</th>
                        <th>Plant Name</th>
                        <th>Company / Branch</th>
                        <th>Type</th>
                        <th>Default Warehouse</th>
                        <th class="text-end">Capacity (MT/hr)</th>
                        <th>Status</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($machines as $plant)
                        <tr>
                            <td>
                                <a href="{{ route('production.plants.show', $plant->id) }}" class="fw-bold font-monospace text-primary">
                                    {{ $plant->code }}
                                </a>
                            </td>
                            <td>
                                <a href="{{ route('production.plants.show', $plant->id) }}" class="fw-semibold text-dark text-decoration-none">
                                    {{ $plant->name }}
                                </a>
                            </td>
                            <td class="fs-12">
                                <span class="fw-semibold text-dark">{{ $plant->company?->company_name ?? '—' }}</span>
                                <div class="fs-11 text-muted">{{ $plant->branch?->name ?? 'All Branches' }}</div>
                            </td>
                            <td class="text-muted">{{ $plant->machine_type ?? '—' }}</td>
                            <td class="text-muted">{{ $plant->defaultWarehouse?->name ?? 'Default Tenant Warehouse' }}</td>
                            <td class="text-end font-monospace">{{ $plant->capacity !== null ? number_format($plant->capacity, 2) : '—' }}</td>
                            <td>
                                <x-ui.status-badge :status="$plant->status" size="sm" />
                            </td>
                            <td class="text-end">
                                <div class="d-inline-flex gap-1">
                                    <a href="{{ route('production.logs.create', ['plant_id' => $plant->id]) }}" class="btn btn-xs btn-soft-primary" title="Log Today's Production">
                                        <i class="feather-edit-3 me-1"></i>Log Day
                                    </a>
                                    <a href="{{ route('production.plants.show', $plant->id) }}" class="btn btn-xs btn-light border">View</a>
                                    @can('update', $plant)
                                        <a href="{{ route('production.plants.edit', $plant->id) }}" class="btn btn-xs btn-light border">Edit</a>
                                    @endcan
                                    @can('delete', $plant)
                                        <form method="POST" action="{{ route('production.plants.destroy', $plant->id) }}" class="d-inline" onsubmit="return confirm('Delete this plant?');">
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
                            <td colspan="8" class="text-center text-muted py-5">
                                No plants found. <a href="{{ route('production.plants.create') }}">Add your first plant</a>.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="mt-3">
            {{ $machines->links() }}
        </div>
    </div>
@endsection
