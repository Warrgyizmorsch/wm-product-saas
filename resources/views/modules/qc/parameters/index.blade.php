@extends('layouts.duralux')

@section('title', 'QC Parameters | SaaS ERP')
@section('page-title', 'QC Parameters')
@section('breadcrumb', 'QC Parameters')

@section('page-actions')
    <div class="d-flex align-items-center gap-2">
        <x-ui.button :href="route('qc.logs.create')" variant="primary" icon="feather-plus">
            New QC Entry
        </x-ui.button>
    </div>
@endsection

@section('content')
    <div class="erp-single-panel">
        @if (session('success'))
            <x-ui.toast :auto="true" type="success" :title="session('success')" />
        @endif
        @if ($errors->any())
            <x-ui.toast :auto="true" type="error" :title="$errors->first()" />
        @endif

        {{-- Add Parameter Card --}}
        <div class="card border mb-4">
            <div class="card-header bg-light py-2">
                <h6 class="fw-bold mb-0 fs-13"><i class="feather-plus-circle me-1 text-primary"></i>Add QC Parameter</h6>
            </div>
            <div class="card-body">
                <form method="POST" action="{{ route('qc.parameters.store') }}" class="row g-3 align-items-end">
                    @csrf
                    <div class="col-md-3">
                        <label class="form-label fs-12 fw-semibold">Parameter Name <span class="text-danger">*</span></label>
                        <input type="text" name="name" class="form-control form-control-sm" value="{{ old('name') }}" placeholder="e.g., Whiteness, Mesh, Moisture" required>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label fs-12 fw-semibold">Check Type <span class="text-danger">*</span></label>
                        <select name="type" id="newParamType" class="form-select form-select-sm" required>
                            <option value="range" @selected(old('type', 'range') === 'range')>Range (Min – Max)</option>
                            <option value="pass_fail" @selected(old('type') === 'pass_fail')>Pass / Fail</option>
                        </select>
                    </div>
                    <div class="col-md-2 new-range-field">
                        <label class="form-label fs-12 fw-semibold">Unit</label>
                        <input type="text" name="unit" class="form-control form-control-sm" value="{{ old('unit') }}" placeholder="e.g., %, Mesh, g/cc">
                    </div>
                    <div class="col-md-1 new-range-field">
                        <label class="form-label fs-12 fw-semibold">Min</label>
                        <input type="number" step="0.0001" name="min_value" class="form-control form-control-sm" value="{{ old('min_value') }}" placeholder="93">
                    </div>
                    <div class="col-md-1 new-range-field">
                        <label class="form-label fs-12 fw-semibold">Max</label>
                        <input type="number" step="0.0001" name="max_value" class="form-control form-control-sm" value="{{ old('max_value') }}" placeholder="97">
                    </div>
                    <div class="col-md-1">
                        <label class="form-label fs-12 fw-semibold">Order</label>
                        <input type="number" min="0" name="sort_order" class="form-control form-control-sm" value="{{ old('sort_order', ($parameters->max('sort_order') ?? 0) + 10) }}">
                    </div>
                    <div class="col-md-2 d-flex align-items-center justify-content-end gap-2">
                        <input type="hidden" name="is_active" value="1">
                        <button type="submit" class="btn btn-sm btn-primary w-100">Add Parameter</button>
                    </div>
                </form>
            </div>
        </div>

        {{-- Parameters List --}}
        <div class="card border">
            <div class="card-header bg-light py-2 d-flex justify-content-between align-items-center">
                <h6 class="fw-bold mb-0 fs-13">Configured QC Parameters ({{ $parameters->count() }})</h6>
            </div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th style="width: 70px;">Order</th>
                            <th>Parameter Name</th>
                            <th>Type</th>
                            <th>Unit</th>
                            <th>Target Range</th>
                            <th>Status</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($parameters as $param)
                            <tr>
                                <td class="font-monospace text-muted">{{ $param->sort_order }}</td>
                                <td class="fw-bold text-dark">{{ $param->name }}</td>
                                <td>
                                    <span class="badge {{ $param->isPassFail() ? 'bg-soft-info text-info' : 'bg-soft-primary text-primary' }}">
                                        {{ $param->isPassFail() ? 'Pass / Fail' : 'Range (Min–Max)' }}
                                    </span>
                                </td>
                                <td class="text-muted">{{ $param->unit ?: '—' }}</td>
                                <td class="font-monospace fw-semibold">{{ $param->rangeLabel() }}</td>
                                <td>
                                    <span class="badge {{ $param->is_active ? 'bg-soft-success text-success' : 'bg-soft-secondary text-secondary' }}">
                                        {{ $param->is_active ? 'Active' : 'Inactive' }}
                                    </span>
                                </td>
                                <td class="text-end">
                                    <div class="d-inline-flex gap-1">
                                        <button type="button" class="btn btn-xs btn-light border" data-bs-toggle="modal" data-bs-target="#editParamModal{{ $param->id }}">Edit</button>
                                        <form method="POST" action="{{ route('qc.parameters.destroy', $param->id) }}" class="d-inline" onsubmit="return confirm('Delete parameter {{ $param->name }}?');">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-xs btn-light border text-danger">Delete</button>
                                        </form>
                                    </div>

                                    {{-- Edit Modal --}}
                                    <div class="modal fade text-start" id="editParamModal{{ $param->id }}" tabindex="-1" aria-hidden="true">
                                        <div class="modal-dialog modal-dialog-centered">
                                            <form method="POST" action="{{ route('qc.parameters.update', $param->id) }}" class="modal-content">
                                                @csrf
                                                @method('PUT')
                                                <div class="modal-header">
                                                    <h6 class="modal-title fw-bold">Edit QC Parameter</h6>
                                                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                                </div>
                                                <div class="modal-body row g-3">
                                                    <div class="col-md-8">
                                                        <label class="form-label fs-12 fw-semibold">Parameter Name <span class="text-danger">*</span></label>
                                                        <input type="text" name="name" class="form-control form-control-sm" value="{{ $param->name }}" required>
                                                    </div>
                                                    <div class="col-md-4">
                                                        <label class="form-label fs-12 fw-semibold">Order</label>
                                                        <input type="number" min="0" name="sort_order" class="form-control form-control-sm" value="{{ $param->sort_order }}">
                                                    </div>
                                                    <div class="col-md-6">
                                                        <label class="form-label fs-12 fw-semibold">Check Type</label>
                                                        <select name="type" class="form-select form-select-sm edit-param-type" data-target="editRangeWrap{{ $param->id }}">
                                                            <option value="range" @selected($param->type === 'range')>Range (Min – Max)</option>
                                                            <option value="pass_fail" @selected($param->type === 'pass_fail')>Pass / Fail</option>
                                                        </select>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <label class="form-label fs-12 fw-semibold">Active</label>
                                                        <select name="is_active" class="form-select form-select-sm">
                                                            <option value="1" @selected($param->is_active)>Active</option>
                                                            <option value="0" @selected(! $param->is_active)>Inactive</option>
                                                        </select>
                                                    </div>
                                                    <div id="editRangeWrap{{ $param->id }}" class="row g-2 {{ $param->isPassFail() ? 'd-none' : '' }}">
                                                        <div class="col-md-4">
                                                            <label class="form-label fs-12 fw-semibold">Unit</label>
                                                            <input type="text" name="unit" class="form-control form-control-sm" value="{{ $param->unit }}">
                                                        </div>
                                                        <div class="col-md-4">
                                                            <label class="form-label fs-12 fw-semibold">Min</label>
                                                            <input type="number" step="0.0001" name="min_value" class="form-control form-control-sm" value="{{ $param->min_value }}">
                                                        </div>
                                                        <div class="col-md-4">
                                                            <label class="form-label fs-12 fw-semibold">Max</label>
                                                            <input type="number" step="0.0001" name="max_value" class="form-control form-control-sm" value="{{ $param->max_value }}">
                                                        </div>
                                                    </div>
                                                </div>
                                                <div class="modal-footer">
                                                    <button type="button" class="btn btn-sm btn-light border" data-bs-dismiss="modal">Cancel</button>
                                                    <button type="submit" class="btn btn-sm btn-primary">Save Changes</button>
                                                </div>
                                            </form>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="text-center text-muted py-5">
                                    No QC parameters created yet. Add your parameters (e.g., Whiteness, Mesh, Moisture) above.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const newType = document.getElementById('newParamType');
    const toggleNewRange = () => {
        const isRange = newType.value === 'range';
        document.querySelectorAll('.new-range-field').forEach(el => el.classList.toggle('d-none', !isRange));
    };
    if (newType) {
        newType.addEventListener('change', toggleNewRange);
        toggleNewRange();
    }

    document.querySelectorAll('.edit-param-type').forEach(sel => {
        sel.addEventListener('change', function () {
            const wrap = document.getElementById(this.dataset.target);
            if (wrap) wrap.classList.toggle('d-none', this.value !== 'range');
        });
    });
});
</script>
@endpush
