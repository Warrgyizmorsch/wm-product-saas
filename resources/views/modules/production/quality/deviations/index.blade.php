@extends('layouts.duralux')

@section('title', 'Deviation Waivers | SaaS ERP')
@section('page-title', 'Deviation Waivers')
@section('breadcrumb', 'Deviations')

@section('content')
    {{-- QU-06: deviation waivers per QC plan (approved plan version, start/expiry dates, details).
         Draft (editable, deletable) -> finalized with login password (QU-02); delete = soft delete only while unused. --}}

    @if ($errors->any())
        <div class="alert alert-danger fs-13 mb-3">{{ $errors->first() }}</div>
    @endif

    <div class="row g-4">
        {{-- Create Draft Waiver Form --}}
        <div class="col-lg-4">
            <div class="card border border-light shadow-sm bg-white p-4 rounded">
                <h5 class="fw-bold text-dark mb-1"><i class="feather-alert-triangle me-2 text-warning"></i>New Deviation Waiver</h5>
                <p class="text-muted fs-12 mb-3">Waivers are tied to an approved QC plan version and must be finalized before an NCR can choose "Use as is".</p>

                <form method="POST" action="{{ route('production.deviations.store') }}">
                    @csrf

                    <div class="mb-3">
                        <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">QC Plan (Approved) <span class="text-danger">*</span></label>
                        <select name="quality_plan_id" class="form-select form-select-sm" required @disabled($plans->isEmpty())>
                            <option value="">-- Select Approved QC Plan --</option>
                            @foreach($plans as $plan)
                                <option value="{{ $plan->id }}" @selected((int) old('quality_plan_id') === (int) $plan->id)>
                                    {{ $plan->name }} (v{{ $plan->version }})
                                </option>
                            @endforeach
                        </select>
                        @if($plans->isEmpty())
                            <div class="text-danger fs-11 mt-1">No approved QC plans found. Approve a QC plan first.</div>
                        @endif
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Start Date <span class="text-danger">*</span></label>
                            <input type="date" name="start_date" class="form-control form-control-sm" value="{{ old('start_date', now()->toDateString()) }}" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Expiry Date <span class="text-danger">*</span></label>
                            <input type="date" name="expiration_date" class="form-control form-control-sm" value="{{ old('expiration_date') }}" required>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Waiver Details <span class="text-danger">*</span></label>
                        <textarea name="description" class="form-control form-control-sm" rows="4" placeholder="Describe the allowed deviation and justification…" required>{{ old('description') }}</textarea>
                    </div>

                    <button type="submit" class="btn btn-warning w-100 mt-1" @disabled($plans->isEmpty())>Create Draft Waiver</button>
                </form>
            </div>
        </div>

        {{-- Deviation Waivers Register --}}
        <div class="col-lg-8">
            <div class="card border border-light shadow-sm bg-white p-4 rounded">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h5 class="fw-bold text-dark mb-0"><i class="feather-list me-2 text-primary"></i>Deviation Waivers Register</h5>
                </div>

                <x-ui.odoo-form-ui type="table">
                    <thead>
                        <tr>
                            <th>Waiver #</th>
                            <th>QC Plan</th>
                            <th>Dates</th>
                            <th>Details</th>
                            <th>State</th>
                            <th class="text-end">{{ __('production.actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($deviations as $dev)
                            @php
                                $state = $dev->stateLabel();
                                $usedCount = (int) ($dev->decisions_count ?? 0);
                            @endphp
                            <tr>
                                <td class="font-monospace fw-bold text-warning text-nowrap">
                                    {{ $dev->deviation_number }}
                                    @if($usedCount > 0)
                                        <div class="text-muted fw-normal fs-10 font-sans">Used on {{ $usedCount }} NCR {{ Str::plural('decision', $usedCount) }}</div>
                                    @endif
                                </td>
                                <td>
                                    @if($dev->plan)
                                        <div class="fw-semibold text-dark fs-13">{{ $dev->plan->name }}</div>
                                        <span class="text-muted fs-11">v{{ $dev->plan->version }}</span>
                                    @else
                                        <span class="text-muted">—</span>
                                    @endif
                                </td>
                                <td class="text-nowrap fs-12 text-muted">
                                    <div>From: <strong class="text-dark">{{ optional($dev->start_date)->format('d M Y') ?? '—' }}</strong></div>
                                    <div>To: <strong class="text-dark">{{ optional($dev->expiration_date)->format('d M Y') ?? '—' }}</strong></div>
                                </td>
                                <td class="fs-12 text-dark" style="max-width: 220px;">
                                    <span title="{{ $dev->description }}">{{ Str::limit($dev->description, 90) }}</span>
                                </td>
                                <td>
                                    @if($state === 'Valid')
                                        <span class="erp-badge-active">Valid</span>
                                    @elseif($state === 'Expired')
                                        <span class="badge bg-soft-danger text-danger text-uppercase px-2 py-1 fs-10">Expired</span>
                                    @elseif($state === 'Not started')
                                        <span class="erp-badge-pending">Not started</span>
                                    @else
                                        <span class="erp-badge-draft text-uppercase">Draft</span>
                                    @endif
                                    @if($dev->isFinalized() && $dev->approver)
                                        <div class="text-muted fs-10 mt-1">By {{ $dev->approver->name }}</div>
                                    @endif
                                </td>
                                <td class="text-end">
                                    <div class="d-flex flex-column align-items-end gap-1">
                                        @if(!$dev->isFinalized())
                                            <form method="POST" action="{{ route('production.quality.deviations.approve', $dev->id) }}" class="d-flex align-items-center justify-content-end gap-1">
                                                @csrf
                                                <input type="password" name="esignature" class="form-control form-control-sm" placeholder="Login password" title="Your e-signature is your login password." data-bs-toggle="tooltip" autocomplete="current-password" style="width: 125px;" required>
                                                <button type="submit" class="btn btn-xs btn-success py-1">Finalize</button>
                                            </form>
                                        @endif

                                        <div class="d-flex align-items-center gap-1">
                                            @if(!$dev->isFinalized())
                                                <button type="button" class="btn btn-xs btn-light border py-1" data-bs-toggle="modal" data-bs-target="#editWaiverModal-{{ $dev->id }}">
                                                    <i class="feather-edit-2 me-1"></i>Edit
                                                </button>
                                            @endif

                                            @if($usedCount === 0)
                                                <form method="POST" action="{{ route('production.quality.deviations.destroy', $dev->id) }}" onsubmit="return confirm('Delete waiver {{ $dev->deviation_number }}? It will remain in the database as a deleted record.');">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button type="submit" class="btn btn-xs btn-outline-danger py-1" title="Soft delete unused waiver">
                                                        <i class="feather-trash-2"></i>
                                                    </button>
                                                </form>
                                            @else
                                                <span class="badge bg-light text-muted border fs-10" title="Cannot delete: already used on an NCR Use as is decision." data-bs-toggle="tooltip">
                                                    <i class="feather-lock me-1"></i>In use
                                                </span>
                                            @endif
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="text-center py-4 text-muted">
                                    <i class="feather-info me-2 fs-16"></i>No deviation waivers recorded.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </x-ui.odoo-form-ui>

                <div class="mt-4">
                    {{ $deviations->links() }}
                </div>
            </div>
        </div>
    </div>

    {{-- Edit Draft Waiver Modals --}}
    @foreach($deviations as $dev)
        @if(!$dev->isFinalized())
            <x-ui.modal
                id="editWaiverModal-{{ $dev->id }}"
                title="<span class='fw-bold text-dark'><i class='feather-edit-2 me-2 text-warning'></i>Edit Draft Waiver {{ $dev->deviation_number }}</span>"
                formAction="{{ route('production.quality.deviations.update', $dev->id) }}"
                formMethod="PUT"
                submitText="Save Draft">
                <div class="mb-3">
                    <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">QC Plan (Approved) <span class="text-danger">*</span></label>
                    <select name="quality_plan_id" class="form-select form-select-sm" required>
                        @foreach($plans as $plan)
                            <option value="{{ $plan->id }}" @selected((int) $dev->quality_plan_id === (int) $plan->id)>
                                {{ $plan->name }} (v{{ $plan->version }})
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Start Date <span class="text-danger">*</span></label>
                        <input type="date" name="start_date" class="form-control form-control-sm" value="{{ optional($dev->start_date)->toDateString() }}" required>
                    </div>
                    <div class="col-6">
                        <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Expiry Date <span class="text-danger">*</span></label>
                        <input type="date" name="expiration_date" class="form-control form-control-sm" value="{{ optional($dev->expiration_date)->toDateString() }}" required>
                    </div>
                </div>

                <div class="mb-2">
                    <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Waiver Details <span class="text-danger">*</span></label>
                    <textarea name="description" class="form-control form-control-sm" rows="4" required>{{ $dev->description }}</textarea>
                </div>
            </x-ui.modal>
        @endif
    @endforeach
@endsection
