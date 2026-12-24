@extends('layouts.duralux')

@section('title', 'Rework Execution Track | SaaS ERP')
@section('page-title', 'Rework Execution Shopfloor')
@section('breadcrumb', 'Rework Details')

@section('page-actions')
    <a href="{{ route('production.rework.index') }}" class="btn btn-secondary me-2">
        <i class="feather-arrow-left me-2"></i>{{ __('production.back_to_list') }}</a>
@endsection

@section('content')
    @include('modules.production.mes.partials.shift-timer-controls')
    <div class="erp-single-panel bg-white">

        {{-- Detail Header --}}
        <div class="d-flex justify-content-between align-items-center mb-4 pb-3 border-bottom">
            <div>
                <h4 class="fw-bold text-dark mb-1">Rework Order: {{ $rework->rework_number }}</h4>
                <div class="text-muted fs-12">
                    Linked Non-Conformance Defect: 
                    <strong class="text-dark">
                        @if($rework->ncr)
                            <a href="{{ route('production.ncrs.show', $rework->ncr->id) }}" class="text-primary">
                                {{ $rework->ncr->ncr_number }}
                            </a>
                        @else
                            —
                        @endif
                    </strong>
                </div>
                <div class="text-muted fs-12 mt-1">
                    Original Production Order: 
                    <strong class="text-dark">
                        @if($rework->originalOrder)
                            <a href="{{ route('production.orders.show', $rework->originalOrder->id) }}" class="text-primary fw-bold">
                                {{ $rework->originalOrder->order_number }}
                            </a>
                            @if($rework->originalOrder->product)
                                <span class="text-muted fw-normal ms-1">
                                    (Product: <strong>{{ $rework->originalOrder->product->name }}</strong> — {{ $rework->originalOrder->product->sku }})
                                </span>
                            @endif
                        @else
                            —
                        @endif
                    </strong>
                </div>
                <div class="text-muted fs-12 mt-1">
                    Operation:
                    <strong class="text-dark">
                        {{ $rework->operation ? trim($rework->operation->operation_number . ' ' . $rework->operation->name) : ($rework->ncr?->source === 'final_qc' ? 'Whole order (final QC)' : '—') }}
                    </strong>
                </div>
            </div>
            <div class="d-flex align-items-center gap-2">
                @if(in_array($rework->status, ['draft', 'scheduled', 'running']))
                    <button type="button" class="btn btn-outline-danger btn-sm" data-bs-toggle="modal" data-bs-target="#failReworkModal">
                        <i class="feather-x-circle me-1"></i>Fail Rework
                    </button>
                @endif
                @php
                    $badgeClass = match($rework->status) {
                        'completed' => 'bg-soft-success text-success',
                        'failed' => 'bg-soft-danger text-danger',
                        'running' => 'bg-soft-primary text-primary',
                        default => 'bg-soft-secondary text-secondary',
                    };
                @endphp
                <span class="badge {{ $badgeClass }} px-3 py-1.5 rounded-pill text-uppercase">{{ $rework->status }}</span>
            </div>
        </div>

        {{-- Rework Scope & Instructions (QU-05) --}}
        <div class="row g-3 mb-4">
            <div class="col-md-3">
                <div class="border p-3 rounded bg-light-soft h-100">
                    <span class="text-muted fs-10 text-uppercase d-block mb-1">Rework Quantity</span>
                    <h5 class="fw-bold text-dark font-monospace mb-0">
                        {{ $rework->quantity !== null ? qty_format($rework->quantity) . ' unit(s)' : '—' }}
                    </h5>
                </div>
            </div>
            <div class="col-md-3">
                <div class="border p-3 rounded bg-light-soft h-100">
                    <span class="text-muted fs-10 text-uppercase d-block mb-1">Rework Type</span>
                    <div class="fw-bold text-dark fs-13">{{ $rework->typeLabel() }}</div>
                </div>
            </div>
            <div class="col-md-2">
                <div class="border p-3 rounded bg-light-soft h-100">
                    <span class="text-muted fs-10 text-uppercase d-block mb-1">Location</span>
                    <div class="fw-bold text-dark fs-13">
                        @if($rework->rework_location === \App\Domains\Production\Models\ProductionReworkOrder::LOCATION_VENDOR)
                            Back to vendor
                        @elseif($rework->rework_location === \App\Domains\Production\Models\ProductionReworkOrder::LOCATION_IN_HOUSE)
                            In-house
                        @else
                            —
                        @endif
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="border p-3 rounded bg-light border-dashed h-100">
                    <span class="text-muted fs-10 text-uppercase d-block mb-1">Instructions</span>
                    <p class="mb-0 text-dark fs-12">{{ $rework->instructions ?: 'No instructions specified.' }}</p>
                </div>
            </div>
        </div>

        {{-- Costs & Time Summary --}}
        <div class="row g-3 mb-4">
            <div class="col-md-2">
                <div class="border p-3 rounded text-center bg-light-soft">
                    <span class="text-muted fs-10 text-uppercase d-block mb-1">Rework Cost Estimate</span>
                    <h5 class="fw-bold text-dark mb-0">{{ format_currency($rework->cost_estimate) }}</h5>
                </div>
            </div>
            <div class="col-md-2">
                <div class="border p-3 rounded text-center border-warning bg-soft-warning">
                    <span class="text-warning-emphasis fs-10 text-uppercase d-block mb-1">Actual Rework Cost</span>
                    <h5 class="fw-bold text-warning mb-0">{{ format_currency($rework->actual_cost) }}</h5>
                </div>
            </div>
            <div class="col-md-2">
                <div class="border p-3 rounded text-center bg-light-soft">
                    <span class="text-muted fs-10 text-uppercase d-block mb-1">Material Cost Consumed</span>
                    <h5 class="fw-bold text-primary mb-0">{{ format_currency($rework->material_cost) }}</h5>
                    @if(!$rework->material_consumption_logged && in_array($rework->status, ['draft', 'scheduled', 'running']))
                        <small class="text-muted fs-10">Pending log</small>
                    @endif
                </div>
            </div>
            <div class="col-md-3">
                <div class="border p-3 rounded text-center bg-light-soft">
                    <span class="text-muted fs-10 text-uppercase d-block mb-1">Labor Hours Logged</span>
                    <h5 class="fw-bold text-dark mb-0">{{ $rework->formatted_labor_hours }}</h5>
                </div>
            </div>
            <div class="col-md-3">
                <div class="border p-3 rounded text-center bg-light-soft">
                    <span class="text-muted fs-10 text-uppercase d-block mb-1">Machine Hours Logged</span>
                    <h5 class="fw-bold text-dark mb-0">{{ $rework->formatted_machine_hours }}</h5>
                </div>
            </div>
        </div>

        {{-- Order vs Rework Cost Audit Breakdown --}}
        @if(isset($reworkAuditCosts) && $rework->originalOrder)
            <div class="d-flex flex-wrap align-items-center gap-3 px-3 py-2 mb-4 rounded border bg-light fs-12">
                <span class="text-muted fw-semibold text-uppercase fs-10">
                    <i class="feather-shield me-1 text-primary"></i>Order Cost Audit ({{ $rework->originalOrder->order_number }})
                </span>
                <span>Original: <strong class="font-monospace text-dark">{{ format_currency($reworkAuditCosts['original_total']) }}</strong></span>
                <span class="text-muted">+</span>
                <span>All Rework: <strong class="font-monospace text-warning">{{ format_currency($reworkAuditCosts['rework_total']) }}</strong></span>
                <span class="text-muted">=</span>
                <span>Total: <strong class="font-monospace text-primary">{{ format_currency($reworkAuditCosts['combined_total']) }}</strong></span>
                <i class="feather-info text-muted ms-auto" data-bs-toggle="tooltip" data-bs-placement="top"
                   title="Rework rates are snapshotted from the selected resource's section calculation when the rework order is created (never from the routing operation). This rework order: {{ $rework->rework_number }}."></i>
            </div>
        @endif

        {{-- Material Consumption Section --}}
        <div class="border-top pt-4 mb-4">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <div>
                    <h5 class="fw-bold text-dark mb-0">Rework Material Consumption</h5>
                    <span class="text-muted fs-11">Shows only materials actually consumed in this rework order. Requests below feed the global order pool so leftover stock stays available for later steps.</span>
                </div>
                @if(in_array($rework->status, ['draft', 'scheduled', 'running']))
                    <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#requestMaterialModal">
                        <i class="feather-clipboard me-1"></i>Request Material from Store
                    </button>
                @endif
            </div>

            {{-- Pending Requisition Slips sent to Store --}}
            @if($rework->requisitionSlips->isNotEmpty())
                <div class="mb-3 bg-light rounded p-2 border">
                    <div class="d-flex align-items-center justify-content-between mb-2">
                        <span class="fs-11 fw-bold text-uppercase text-muted"><i class="feather-file-text me-1"></i>Store Requisition Slips (Material Requests)</span>
                        <a href="{{ route('inventory.material-requests.index') }}" class="fs-11 text-primary text-decoration-none" target="_blank">
                            View Store Queue <i class="feather-external-link ms-1"></i>
                        </a>
                    </div>
                    <div class="d-flex flex-wrap gap-2">
                        @foreach($rework->requisitionSlips as $slip)
                            @php
                                $badgeClass = match(strtolower($slip->status)) {
                                    'issued', 'completed' => 'bg-soft-success text-success',
                                    'partial', 'partially issued' => 'bg-soft-info text-info',
                                    default => 'bg-soft-warning text-warning',
                                };
                            @endphp
                            <a href="{{ route('inventory.material-requests.show', $slip->id) }}" class="badge bg-white text-dark border p-2 text-decoration-none d-flex align-items-center gap-2" title="Click to view Store Material Request details">
                                <span class="font-monospace fw-bold text-primary">{{ $slip->requisition_number }}</span>
                                <span class="badge {{ $badgeClass }} fs-10 text-uppercase">{{ $slip->status }}</span>
                                <span class="text-muted fs-11">({{ $slip->items->count() }} {{ Str::plural('item', $slip->items->count()) }})</span>
                            </a>
                        @endforeach
                    </div>
                </div>
            @endif

            <div class="table-responsive">
                <x-ui.odoo-form-ui type="table">
                    <thead>
                        <tr>
                            <th style="width: 26%">Material / Item</th>
                            <th style="width: 14%">Qty Consumed</th>
                            <th style="width: 14%">Unit Valuation</th>
                            <th style="width: 14%">Total Cost</th>
                            <th style="width: 18%">Reason</th>
                            <th style="width: 14%">Logged At / By</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($rework->materialConsumptions as $cons)
                            <tr>
                                <td class="align-middle">
                                    <div class="fw-bold text-dark fs-13">{{ $cons->product->name ?? 'Unknown Product' }}</div>
                                    <div class="text-muted fs-11 font-monospace">{{ $cons->product->sku ?? '' }}</div>
                                </td>
                                <td class="align-middle fw-bold font-monospace fs-12">
                                    {{ qty_format($cons->quantity) }} {{ $cons->product->uom?->code ?? $cons->product->uom?->name ?? 'Units' }}
                                </td>
                                <td class="align-middle font-monospace fs-12 text-muted">
                                    {{ format_currency($cons->unit_cost) }}
                                </td>
                                <td class="align-middle fw-bold font-monospace fs-12 text-primary">
                                    {{ format_currency($cons->total_cost) }}
                                </td>
                                <td class="align-middle text-muted fs-12">
                                    {{ $cons->reason ?: '—' }}
                                </td>
                                <td class="align-middle text-muted fs-11">
                                    <div>{{ $cons->recorded_at?->format('d M Y, H:i') ?? '—' }}</div>
                                    <span class="badge bg-soft-secondary text-secondary fs-10">{{ $cons->recorder->name ?? 'System' }}</span>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="text-center py-3 text-muted fs-12">
                                    <i class="feather-box me-1"></i>{{ $rework->material_consumption_logged ? '0 material consumed in this rework order.' : 'No material consumption logged for this rework order yet.' }}
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </x-ui.odoo-form-ui>
            </div>
        </div>

        {{-- Operations queue list (in-house) / Vendor rework dispatch & receipt flow --}}
        @if($rework->rework_location === \App\Domains\Production\Models\ProductionReworkOrder::LOCATION_VENDOR)
            <div class="border-top pt-4">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <div>
                        <h5 class="fw-bold text-dark mb-0">Vendor Rework — Subcontract Dispatch &amp; Receipt</h5>
                        <span class="text-muted fs-11">
                            Free rework at vendor
                            <strong>{{ $rework->operation?->vendor?->name ?? 'subcontract vendor' }}</strong>
                            — no PR / PO / GRN. Review and dispatch the draft slip, then receive back from the vendor (with optional QC).
                        </span>
                    </div>
                    @if($rework->operation)
                        <span class="badge bg-soft-warning text-dark border fs-11">
                            Vendor time: {{ \App\Domains\Production\Services\SubcontractDates::formatHours($rework->operation->vendorTotalHours()) }}
                        </span>
                    @endif
                </div>

                <div class="table-responsive">
                    <x-ui.odoo-form-ui type="table">
                        <thead>
                            <tr>
                                <th>Dispatch Slip</th>
                                <th>Vendor</th>
                                <th>Status</th>
                                <th class="text-end">Sent / Received</th>
                                <th>Expected Return</th>
                                <th class="text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($vendorReworkChallans ?? [] as $challan)
                                @php
                                    $chClass = match($challan->status) {
                                        'completed' => 'bg-soft-success text-success',
                                        'dispatched', 'partially_received' => 'bg-soft-primary text-primary',
                                        'cancelled' => 'bg-soft-danger text-danger',
                                        default => 'bg-soft-warning text-dark',
                                    };
                                @endphp
                                <tr>
                                    <td class="align-middle font-monospace fw-bold">
                                        <a href="{{ route('production.subcontract.delivery-challans.show', $challan->id) }}" class="text-primary">
                                            {{ $challan->challan_number }}
                                        </a>
                                    </td>
                                    <td class="align-middle fs-12 text-dark">
                                        {{ $challan->vendor?->name ?? $rework->operation?->vendor?->name ?? '—' }}
                                    </td>
                                    <td class="align-middle">
                                        <span class="badge {{ $chClass }} text-uppercase fs-10">{{ str_replace('_', ' ', $challan->status) }}</span>
                                    </td>
                                    <td class="align-middle text-end font-monospace fs-12">
                                        {{ qty_format($challan->dispatched_wip_qty) }} / {{ qty_format($challan->received_qty) }}
                                    </td>
                                    <td class="align-middle fs-12 text-muted">
                                        {{ $challan->expected_return_date?->format('d M Y') ?? '—' }}
                                    </td>
                                    <td class="align-middle text-end">
                                        <a href="{{ route('production.subcontract.delivery-challans.show', $challan->id) }}" class="btn btn-xs btn-outline-primary">
                                            <i class="feather-file-text me-1"></i>{{ $challan->status === 'draft' ? 'Review & Dispatch' : 'View Slip' }}
                                        </a>
                                        @if($challan->isAtVendor() && $rework->production_order_operation_id)
                                            <a href="{{ route('production.subcontract.receipts.create', ['operation_id' => $rework->production_order_operation_id, 'challan_id' => $challan->id, 'source' => 'shop_floor']) }}" class="btn btn-xs btn-outline-success ms-1">
                                                <i class="feather-download-cloud me-1"></i>Receive from vendor
                                            </a>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="6" class="text-center py-3 text-muted fs-12">
                                        No vendor rework dispatch slip found for this operation.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </x-ui.odoo-form-ui>
                </div>
            </div>
        @elseif($rework->mesOperation && $rework->mesScheduleOperation)
            @php
                $mesOp = $rework->mesOperation;
                $mesSched = $rework->mesScheduleOperation;
                $laborHr = ((float) ($mesOp->labor_rate_per_minute ?? 0.0)) * 60.0;
                $machineHr = ((float) ($mesOp->machine_rate_per_minute ?? 0.0)) * 60.0;
                $ohHr = (float) ($mesOp->overhead_rate_per_hour ?? 0.0);
                $mesStatusClass = match($mesSched->status) {
                    'ready' => 'bg-soft-info text-info',
                    'running' => 'bg-soft-primary text-primary',
                    'paused' => 'bg-soft-warning text-dark',
                    'completed' => 'bg-soft-success text-success',
                    'cancelled' => 'bg-soft-danger text-danger',
                    default => 'bg-soft-secondary text-secondary',
                };
                $remainingReworkQty = max(0.0, (float) ($mesOp->target_produced_qty ?: ($rework->quantity ?? 0)) - (float) $mesOp->quantity_produced);
                $assignedOperators = $mesOp->operatorAssignments->whereIn('status', ['assigned', 'accepted']);
            @endphp
            <div class="border-top pt-4">
                <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                    <div>
                        <h5 class="fw-bold text-dark mb-0">Rework Execution (Unscheduled MES Operation)</h5>
                        <span class="text-muted fs-11">
                            Runs on the standard MES engine (live timer, pause/resume, shift warnings, resource lock &amp; operator dashboard) without cluttering the main scheduled MES board.
                        </span>
                    </div>
                    <a href="{{ route('production.mes.operator.execution', ['op' => $mesOp->id]) }}" class="btn btn-sm btn-outline-primary">
                        <i class="feather-external-link me-1"></i>Open Execution Screen
                    </a>
                </div>

                <div class="table-responsive">
                    <x-ui.odoo-form-ui type="table">
                        <thead>
                            <tr>
                                <th>Operation</th>
                                <th>Workstation &amp; Resource Rates</th>
                                <th>Assigned Operator</th>
                                <th>Status / Progress</th>
                                <th class="text-end">MES Controls</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td class="align-middle">
                                    <div class="fw-bold text-dark fs-13">{{ $mesOp->name }}</div>
                                    <div class="text-muted fs-11 font-monospace">{{ $mesOp->operation_number }} · Unscheduled</div>
                                    @if($rework->operation)
                                        @php
                                            $parentMatBal = !$rework->operation->is_external
                                                ? app(\App\Domains\Production\Services\ProductionReadinessService::class)->operationMaterialBalance($rework->operation)
                                                : null;
                                        @endphp
                                        @if($parentMatBal)
                                            <div class="d-flex flex-wrap gap-1 mt-1">
                                                @if($parentMatBal['state'] !== 'none_needed')
                                                    @php $pmCls = ['full' => 'bg-soft-success text-success border border-success-subtle', 'partial' => 'bg-soft-warning text-dark border border-warning', 'short' => 'bg-soft-danger text-danger border border-danger-subtle'][$parentMatBal['state']] ?? 'bg-light text-dark border'; @endphp
                                                    <span class="badge {{ $pmCls }} fs-9" title="Parent op raw material left (includes open rework + extra consumed)">
                                                        <i class="feather-package me-0.5"></i>Mat for {{ qty_format($parentMatBal['left']) }} units
                                                    </span>
                                                @endif
                                                @if(!empty($parentMatBal['has_wip_input']))
                                                    <span class="badge bg-soft-info text-info border border-info-subtle fs-9" title="Parent op input WIP available">
                                                        <i class="feather-layers me-0.5"></i>WIP: {{ qty_format($parentMatBal['wip_available'] ?? 0) }} avail
                                                    </span>
                                                @endif
                                            </div>
                                        @endif
                                    @endif
                                </td>
                                <td class="align-middle fs-12">
                                    <div class="fw-semibold text-dark">{{ $mesOp->workCenter?->name ?? '—' }}</div>
                                    @if($mesOp->machine)
                                        <div class="text-primary fs-11 mt-0.5">
                                            <i class="feather-cpu me-1"></i>{{ $mesOp->machine->name }}
                                            @if($mesOp->machine->code)<span class="font-monospace">({{ $mesOp->machine->code }})</span>@endif
                                        </div>
                                    @elseif($mesOp->manualProduction)
                                        <div class="text-secondary fs-11 mt-0.5">
                                            <i class="feather-users me-1"></i>{{ $mesOp->manualProduction->batch_name }}
                                            <span class="badge bg-soft-secondary text-secondary fs-10">Manual batch</span>
                                        </div>
                                    @endif
                                    <div class="fs-10 text-muted mt-0.5">
                                        Labor: {{ format_currency($laborHr, 4) }}/hr
                                        @if($mesOp->machine_id)
                                            | Machine: {{ format_currency($machineHr, 4) }}/hr
                                        @endif
                                        | OH: {{ format_currency($ohHr, 4) }}/hr
                                        <i class="feather-info text-primary ms-1" data-bs-toggle="tooltip" data-bs-placement="top"
                                           title="Source: section snapshot for selected rework resource at creation of {{ $rework->rework_number }} (not routing operation). Used for all completions, fail-time logs, and time-log edits."></i>
                                    </div>
                                </td>
                                <td class="align-middle fs-12">
                                    <div class="d-flex flex-wrap gap-1 align-items-center">
                                        @forelse($assignedOperators as $asgn)
                                            <span class="badge bg-light text-dark border fs-11 d-inline-flex align-items-center gap-1">
                                                {{ $asgn->user?->name ?? ('User #' . $asgn->user_id) }}
                                                @if(!in_array($mesSched->status, ['completed', 'cancelled'], true))
                                                    <form method="POST" action="{{ route('production.mes.assignments.remove', $asgn->id) }}" class="d-inline m-0 p-0">
                                                        @csrf
                                                        @method('DELETE')
                                                        <button type="submit" class="btn-close" style="font-size: 8px;" title="Remove operator"></button>
                                                    </form>
                                                @endif
                                            </span>
                                        @empty
                                            <span class="text-muted fs-11">Unassigned (Super Admin only)</span>
                                        @endforelse
                                    </div>
                                    @if(!in_array($mesSched->status, ['completed', 'cancelled'], true))
                                        <button type="button" class="btn btn-xs btn-outline-primary mt-1.5" data-bs-toggle="modal" data-bs-target="#assignReworkOperatorModal">
                                            <i class="feather-user-plus me-1"></i>Assign Operator
                                        </button>
                                    @endif
                                </td>
                                <td class="align-middle">
                                    <span class="badge {{ $mesStatusClass }} text-uppercase fs-10">{{ $mesSched->status }}</span>
                                    <div class="font-monospace fs-11 text-muted mt-1">
                                        {{ qty_format($mesOp->quantity_produced) }} / {{ qty_format($mesOp->target_produced_qty ?: ($rework->quantity ?? 0)) }} units
                                    </div>
                                    @if(in_array($mesSched->status, ['running', 'paused'], true))
                                        @php $rwkShift = $reworkShiftContext ?? []; @endphp
                                        <div class="mt-1 d-flex flex-wrap align-items-center gap-1">
                                            <span class="badge {{ $mesSched->status === 'running' ? 'bg-soft-success text-success' : 'bg-soft-warning text-dark' }} border font-monospace mes-smart-timer shadow-none py-0.5 px-1.5 fs-10"
                                                data-sched-op-id="{{ $mesSched->id }}"
                                                data-op-label="{{ ($rework->originalOrder->order_number ?? '') . ' · ' . $mesOp->name }}"
                                                data-has-shift="{{ !empty($rwkShift['has_shift']) ? '1' : '0' }}"
                                                data-shift-name="{{ $rwkShift['shift_name'] ?? '' }}"
                                                data-shift-end-label="{{ $rwkShift['end_time'] ?? '' }}"
                                                data-shift-end-at="{{ $rwkShift['shift_end_at'] ?? '' }}"
                                                data-snoozed-until="{{ $rwkShift['shift_warning_snoozed_until'] ?? '' }}"
                                                data-auto-pause-at="{{ $rwkShift['auto_pause_at'] ?? '' }}"
                                                data-is-overtime="{{ !empty($rwkShift['is_overtime']) ? '1' : '0' }}"
                                                data-status="{{ $mesSched->status }}"
                                                data-start="{{ $mesSched->actual_start ? $mesSched->actual_start->toISOString() : '' }}"
                                                data-last-paused-at="{{ $mesSched->last_paused_at ? $mesSched->last_paused_at->toISOString() : '' }}"
                                                data-accumulated-paused-seconds="{{ $mesSched->accumulated_paused_seconds ?? 0 }}"
                                                data-server-time="{{ now()->toISOString() }}"
                                                title="Active Run Time (Excluding Paused Time)">
                                                <i class="feather-clock me-1"></i><span class="timer-elapsed">00:00:00</span>
                                            </span>
                                            @if(!empty($rwkShift['is_overtime']))
                                                <span class="badge bg-warning text-dark font-monospace fs-9 py-0.5 px-1.5 mes-overtime-badge" data-op-id="{{ $mesSched->id }}">OVERTIME</span>
                                            @endif
                                        </div>
                                    @endif
                                </td>
                                <td class="align-middle text-end">
                                    @if($mesSched->status === 'ready')
                                        <form method="POST" action="{{ route('production.mes.start', $mesSched->id) }}" class="d-inline">
                                            @csrf
                                            @if($mesOp->machine_id)
                                                <input type="hidden" name="machine_id" value="{{ $mesOp->machine_id }}">
                                            @endif
                                            <button type="submit" class="btn btn-xs btn-primary">
                                                <i class="feather-play me-1"></i>Start
                                            </button>
                                        </form>
                                    @elseif($mesSched->status === 'running')
                                        <form method="POST" action="{{ route('production.mes.pause', $mesSched->id) }}" class="d-inline me-1">
                                            @csrf
                                            <input type="hidden" name="reason" value="Paused from Rework Order">
                                            <button type="submit" class="btn btn-xs btn-outline-warning">
                                                <i class="feather-pause me-1"></i>Pause
                                            </button>
                                        </form>
                                        <button type="button" class="btn btn-xs btn-success" style="height: 26px;" data-bs-toggle="modal" data-bs-target="#completeReworkMesModal">
                                            <i class="feather-check me-1"></i>Complete
                                        </button>
                                    @elseif($mesSched->status === 'paused')
                                        <form method="POST" action="{{ route('production.mes.resume', $mesSched->id) }}" class="d-inline me-1">
                                            @csrf
                                            <button type="submit" class="btn btn-xs btn-primary">
                                                <i class="feather-play me-1"></i>Resume
                                            </button>
                                        </form>
                                        <button type="button" class="btn btn-xs btn-success" style="height: 26px;" data-bs-toggle="modal" data-bs-target="#completeReworkMesModal">
                                            <i class="feather-check me-1"></i>Complete
                                        </button>
                                    @elseif($mesSched->status === 'completed')
                                        <span class="text-success fw-bold fs-12"><i class="feather-check-circle me-1"></i>Completed</span>
                                    @else
                                        <span class="text-muted fs-12">{{ ucfirst($mesSched->status) }}</span>
                                    @endif
                                    @if(!in_array($mesSched->status, ['completed', 'cancelled'], true))
                                        <span class="d-inline-block ms-1" data-bs-toggle="tooltip" data-bs-placement="top" title="Material Disposition (Scrap / Offcut / Return / Extra Used)">
                                            <button type="button" class="btn btn-xs btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#materialDispositionModal{{ $mesOp->id }}">
                                                <i class="feather-package"></i>
                                            </button>
                                        </span>
                                    @endif
                                </td>
                            </tr>
                        </tbody>
                    </x-ui.odoo-form-ui>
                </div>

                {{-- Shared Shop-Floor Time & Event Logs partial (same manual gap / fix time / split log / revision history as execution screen) --}}
                @include('modules.production.mes.partials.time-logs-table', [
                    'timeLogs' => $reworkTimeLogs ?? collect(),
                    'revisionHistories' => $reworkRevisionHistories ?? [],
                    'operationsForAdjustment' => collect([$mesOp])->filter(fn ($o) => $o->actual_start_time || in_array($o->status, ['running', 'paused', 'completed'], true)),
                    'defaultOperationId' => $mesOp->id,
                    'canAdjustTime' => $canAdjustReworkTime ?? false,
                    'modalId' => 'reworkManualTimeGapModal',
                ])
            </div>

            @if(!in_array($mesSched->status, ['completed', 'cancelled'], true))
                <x-ui.modal
                    id="assignReworkOperatorModal"
                    title="Assign Operator — {{ $mesOp->operation_number }}"
                    :centered="true"
                    formAction="{{ route('production.mes.assignments.assign') }}"
                    submitText="Assign Operator">
                    <input type="hidden" name="production_order_operation_id" value="{{ $mesOp->id }}">
                    <div class="mb-3">
                        <label class="form-label fs-12 fw-semibold text-dark">Select Operator <span class="text-danger">*</span></label>
                        <select name="user_id" class="form-select form-select-sm" required>
                            <option value="">-- Choose Operator --</option>
                            @foreach($operatorOptions ?? [] as $opt)
                                @php
                                    $disabled = !$opt['eligible'] || $opt['already_assigned'];
                                    $suffix = $opt['already_assigned'] ? 'Already assigned' : $opt['reason'];
                                @endphp
                                <option value="{{ $opt['user']->id }}" @disabled($disabled)>
                                    {{ $opt['user']->name }} — {{ $suffix }}
                                </option>
                            @endforeach
                        </select>
                        <small class="text-muted fs-11 d-block mt-1">
                            Multiple eligible operators can be assigned so shift handovers work without re-assigning. Only assigned operators (and Super Admin) can run this operation.
                        </small>
                    </div>
                    <x-ui.textarea name="remarks" label="Remarks / Instructions" placeholder="Optional shift or rework notes..." rows="2" />
                </x-ui.modal>

                @include('modules.production.partials.material-disposition-modal', [
                    'op' => $mesOp,
                    'parentOp' => $rework->operation,
                    'order' => $rework->originalOrder,
                    'modalId' => 'materialDispositionModal' . $mesOp->id,
                    'warehouses' => $warehouses,
                ])

                @if(in_array($mesSched->status, ['running', 'paused'], true))
                    <x-ui.modal
                        id="completeReworkMesModal"
                        title="Complete / Log Rework — {{ $mesOp->operation_number }}"
                        :centered="true"
                        formAction="{{ route('production.mes.complete', $mesSched->id) }}"
                        submitText="Confirm & Log Rework">
                        <div class="mb-3">
                            <label class="form-label fs-12 fw-semibold text-dark">Good Rework Units <span class="text-danger">*</span></label>
                            <input type="number" name="quantity_produced" step="0.0001" min="0" max="{{ $remainingReworkQty }}" value="{{ $remainingReworkQty }}" class="form-control form-control-sm font-monospace" required>
                        </div>

                        <div class="mb-3">
                            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-1.5">
                                <label class="form-label fs-12 fw-semibold text-dark mb-0">Materials Consumed <span class="text-danger">*</span></label>
                                <div class="form-check form-check-inline m-0">
                                    <input class="form-check-input" type="checkbox" name="rework_no_material" value="1" id="rwk_no_mat">
                                    <label class="form-check-label fs-11 text-muted" for="rwk_no_mat">No material consumed (0)</label>
                                </div>
                            </div>

                            <div id="rwk_mat_rows_wrap">
                                <div id="rwk_mat_rows" class="d-flex flex-column gap-2">
                                    <div class="d-flex gap-2 align-items-center rwk-mat-row">
                                        <select name="rework_consumed_materials[0][product_id]" data-no-search data-no-ajax class="form-select form-select-sm flex-grow-1 rwk-mat-select">
                                            <option value="">-- Select Issued Material --</option>
                                            @foreach($orderIssuedMaterials ?? [] as $mat)
                                                <option value="{{ $mat['product_id'] }}" data-remaining="{{ $mat['remaining'] }}" data-uom="{{ $mat['uom'] }}">
                                                    {{ $mat['name'] }} — unused {{ qty_format($mat['remaining']) }} {{ $mat['uom'] }}
                                                </option>
                                            @endforeach
                                        </select>
                                        <input type="number" name="rework_consumed_materials[0][quantity]" step="0.0001" min="0.0001" class="form-control form-control-sm font-monospace rwk-mat-qty" style="width: 110px;" placeholder="Qty">
                                        <button type="button" class="btn btn-sm btn-outline-danger px-2 rwk-mat-remove d-none" title="Remove row">&times;</button>
                                    </div>
                                </div>
                                <div id="rwk_mat_error" class="text-danger fs-11 mt-1 d-none"></div>
                                <button type="button" id="rwk_mat_add" class="btn btn-xs btn-outline-primary mt-2">
                                    <i class="feather-plus me-1"></i>Add Material
                                </button>
                                <small class="text-muted fs-11 d-block mt-1">Shows only issued order materials. Only consumed cost is charged to rework.</small>
                            </div>
                        </div>

                        <x-ui.textarea name="remarks" label="Remarks" placeholder="Optional rework completion notes..." rows="2" />
                    </x-ui.modal>
                @endif
            @endif
        @else
        <div class="border-top pt-4">
            <h5 class="fw-bold text-dark mb-3">Rework Operations Execution Queue</h5>
            <div class="table-responsive">
                <x-ui.odoo-form-ui type="table">
                    <thead>
                        <tr>
                            <th style="width: 8%">{{ __('production.js_sequence_label') }}</th>
                            <th style="width: 28%">Operation Stage Detail</th>
                            <th style="width: 28%">Work Center &amp; Machine Rates</th>
                            <th style="width: 12%">{{ __('production.status') }}</th>
                            <th style="width: 24%" class="text-end">Execution Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($rework->operations as $op)
                            <tr>
                                <td class="align-middle fw-bold font-monospace text-muted fs-12">{{ $op->sequence }}</td>
                                <td class="align-middle">
                                    <div class="fw-bold text-dark fs-13">{{ $op->name }}</div>
                                    @if($op->setup_time_actual > 0 || $op->processing_time_actual > 0)
                                        <div class="text-muted fs-10">
                                            Setup: {{ number_format($op->setup_time_actual, 1) }}m | Run: {{ number_format($op->processing_time_actual * 60, 1) }}m
                                        </div>
                                    @endif
                                </td>
                                <td class="align-middle text-muted fs-12">
                                    <div class="fw-semibold text-dark">{{ $op->workCenter->name ?? '—' }}</div>
                                    @if($op->machine)
                                        <div class="text-primary fs-11 mt-0.5">
                                            <i class="feather-cpu me-1"></i>{{ $op->machine->name }} <span class="font-monospace">({{ $op->machine->code }})</span>
                                        </div>
                                    @elseif($op->workCenter && $op->workCenter->machines->count() > 0)
                                        <div class="text-muted fs-11 mt-0.5 fst-italic">
                                            <i class="feather-cpu me-1"></i>No machine assigned
                                        </div>
                                    @endif
                                    @if($op->workCenter)
                                        <div class="fs-10 text-muted mt-0.5">
                                            Labor: {{ format_currency($op->workCenter->calculatedLaborCostPerHour(), 4) }}/hr
                                            @if($op->workCenter->calculatedOverheadCostPerHour() > 0)
                                                | OH: {{ format_currency($op->workCenter->calculatedOverheadCostPerHour(), 4) }}/hr
                                            @endif
                                        </div>
                                    @endif
                                </td>
                                <td class="align-middle">
                                    @php
                                        $opClass = match($op->status) {
                                            'waiting' => 'bg-soft-secondary text-secondary',
                                            'running' => 'bg-soft-primary text-primary',
                                            'completed' => 'bg-soft-success text-success',
                                            default => 'bg-soft-dark text-dark',
                                        };
                                    @endphp
                                    <span class="badge {{ $opClass }} text-uppercase fs-10">{{ $op->status }}</span>
                                </td>
                                <td class="align-middle text-end">
                                    @if($op->status === 'waiting')
                                        <form method="POST" action="{{ route('production.quality.rework.ops.start', $op->id) }}" class="d-inline-flex align-items-center gap-1 justify-content-end">
                                            @csrf
                                            @if($op->machine)
                                                <input type="hidden" name="machine_id" value="{{ $op->machine_id }}">
                                                <span class="badge bg-light text-dark border font-monospace fs-11 px-2" style="height: 26px; display: inline-flex; align-items: center;" title="Assigned Machine (read-only)">
                                                    {{ Str::limit($op->machine->name, 18) }}
                                                </span>
                                            @elseif($op->workCenter && $op->workCenter->machines->count() === 1)
                                                <input type="hidden" name="machine_id" value="{{ $op->workCenter->machines->first()->id }}">
                                            @endif
                                            <button type="submit" class="btn btn-xs btn-primary" style="height: 26px;">
                                                <i class="feather-play me-1"></i>Start Op
                                            </button>
                                        </form>
                                    @elseif($op->status === 'running')
                                        <form method="POST" action="{{ route('production.quality.rework.ops.complete', $op->id) }}" class="d-inline-block">
                                            @csrf
                                            <div class="d-flex align-items-center gap-1 justify-content-end">
                                                <input type="number" step="0.1" min="0" name="setup_time_actual" class="form-control form-control-sm font-monospace" placeholder="Setup m" style="width: 78px; height: 26px; padding: 2px 5px;" title="Setup time in minutes">
                                                <input type="number" step="0.1" min="0" name="processing_time_actual" class="form-control form-control-sm font-monospace" placeholder="Run m" style="width: 78px; height: 26px; padding: 2px 5px;" title="Actual processing run time in minutes">
                                                <button type="submit" class="btn btn-xs btn-success" style="height: 26px;">
                                                    <i class="feather-check me-1"></i>{{ __('production.complete') }}
                                                </button>
                                            </div>
                                        </form>
                                    @else
                                        <span class="text-success fw-bold fs-12"><i class="feather-check-circle me-1"></i>{{ __('production.completed_schedules') }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-ui.odoo-form-ui>
            </div>
        </div>
        @endif
    </div>

    {{-- Request Material Modal (Store MR Pattern) --}}
    @if(in_array($rework->status, ['draft', 'scheduled', 'running']))
        <x-ui.modal 
            id="requestMaterialModal" 
            title="<span class='text-primary fw-bold'><i class='feather-clipboard me-2'></i>Request Raw Material from Store</span>" 
            :centered="true" 
            formAction="{{ route('production.quality.rework.request-material', $rework->id) }}" 
            submitText="Send Requisition to Store">
            
            <div class="alert alert-soft-info border-info-subtle mb-3 fs-12 py-2">
                <i class="feather-info me-1"></i>
                This request generates an official <strong>Material Request (MR)</strong> slip. The Storekeeper will review inventory stock, allocate warehouse/bin, and issue materials from the store.
            </div>

            <div class="mb-3">
                <label class="form-label fs-12 fw-semibold text-dark">Material / Component <span class="text-danger">*</span></label>
                <select name="product_id" class="form-select form-select-sm" required>
                    <option value="">-- Select Material Item --</option>
                    @foreach($products ?? [] as $product)
                        <option value="{{ $product->id }}">{{ $product->name }} ({{ $product->sku ?? $product->code }})</option>
                    @endforeach
                </select>
            </div>

            <div class="mb-3">
                <label class="form-label fs-12 fw-semibold text-dark">Quantity to Request <span class="text-danger">*</span></label>
                <input type="number" step="0.0001" min="0.0001" name="quantity" class="form-control form-control-sm font-monospace" placeholder="e.g. 2.50" required>
            </div>

            <div class="mb-3">
                <label class="form-label fs-12 fw-semibold text-dark">Target Rework Stage (Optional)</label>
                <select name="rework_operation_id" class="form-select form-select-sm">
                    <option value="">-- General Rework Consumption --</option>
                    @foreach($rework->operations as $stage)
                        <option value="{{ $stage->id }}">Stage {{ $stage->sequence }}: {{ $stage->name }}</option>
                    @endforeach
                </select>
            </div>

            <x-ui.textarea 
                name="remarks" 
                label="Requisition Remarks / Reason" 
                placeholder="Reason additional material is required for rework..." 
                rows="2" />
        </x-ui.modal>
    @endif

    {{-- Fail Rework Confirmation Modal --}}
    @if(in_array($rework->status, ['draft', 'scheduled', 'running']))
        <x-ui.modal 
            id="failReworkModal" 
            title="<span class='text-danger fw-bold'><i class='feather-alert-triangle me-2'></i>Fail Rework &amp; Return Units to NCR</span>" 
            :centered="true" 
            formAction="{{ route('production.quality.rework.fail', $rework->id) }}" 
            submitText="Confirm Fail Rework">
            
            <div class="alert alert-soft-warning border-warning-subtle mb-3 fs-12">
                <i class="feather-alert-octagon me-1"></i>
                <strong>Note:</strong> Failing this rework order returns its units to the linked NCR so they can be decided again there (scrap, another rework, or use as is with a waiver).
            </div>

            <x-ui.textarea 
                name="reason" 
                label="Failure Reason / Remarks" 
                placeholder="Provide detailed explanation why rework attempt failed..." 
                :required="true" 
                rows="3" />
        </x-ui.modal>
    @endif
@endsection

@push('scripts')
<script>
    document.addEventListener('DOMContentLoaded', function () {
        function updateReworkTimers() {
            const nowMs = Date.now();
            document.querySelectorAll('.mes-smart-timer[data-start]').forEach(function (el) {
                const startStr = el.dataset.start;
                if (!startStr) return;
                const status = (el.dataset.status || '').toLowerCase();
                const startMs = new Date(startStr).getTime();
                const serverMs = el.dataset.serverTime ? new Date(el.dataset.serverTime).getTime() : nowMs;
                if (!el._clockOffsetMs) el._clockOffsetMs = serverMs - Date.now();
                const pausedSec = parseInt(el.dataset.accumulatedPausedSeconds || '0', 10) || 0;
                const endMs = (status === 'paused' && el.dataset.lastPausedAt)
                    ? new Date(el.dataset.lastPausedAt).getTime()
                    : (Date.now() + el._clockOffsetMs);
                const elapsedSecs = Math.max(0, Math.floor((endMs - startMs) / 1000) - pausedSec);
                const h = String(Math.floor(elapsedSecs / 3600)).padStart(2, '0');
                const m = String(Math.floor((elapsedSecs % 3600) / 60)).padStart(2, '0');
                const s = String(elapsedSecs % 60).padStart(2, '0');
                const target = el.querySelector('.timer-elapsed');
                if (target) target.textContent = `${h}:${m}:${s}`;
            });
        }
        updateReworkTimers();
        setInterval(updateReworkTimers, 1000);

        const noMat = document.getElementById('rwk_no_mat');
        const rowsWrap = document.getElementById('rwk_mat_rows_wrap');
        const rowsBox = document.getElementById('rwk_mat_rows');
        const addBtn = document.getElementById('rwk_mat_add');
        const errBox = document.getElementById('rwk_mat_error');
        if (noMat && rowsWrap && rowsBox && addBtn) {
            let nextIdx = 1;
            const validateQty = function () {
                if (noMat.checked) {
                    if (errBox) { errBox.textContent = ''; errBox.classList.add('d-none'); }
                    return true;
                }
                const totals = {};
                const meta = {};
                let ok = true;
                rowsBox.querySelectorAll('.rwk-mat-row').forEach(function (r) {
                    const sel = r.querySelector('.rwk-mat-select');
                    const qty = r.querySelector('.rwk-mat-qty');
                    if (!sel || !qty) return;
                    const opt = sel.options[sel.selectedIndex];
                    const rem = opt ? parseFloat(opt.getAttribute('data-remaining')) : NaN;
                    const uom = opt ? (opt.getAttribute('data-uom') || '') : '';
                    if (!isNaN(rem)) {
                        qty.max = rem;
                    } else {
                        qty.removeAttribute('max');
                    }
                    qty.setCustomValidity('');
                    const pid = sel.value;
                    const val = parseFloat(qty.value);
                    if (pid && !isNaN(val) && val > 0 && !isNaN(rem)) {
                        totals[pid] = (totals[pid] || 0) + val;
                        meta[pid] = { rem: rem, uom: uom, label: opt.text.split('—')[0].trim() };
                    }
                });
                const msgs = [];
                Object.keys(totals).forEach(function (pid) {
                    if (totals[pid] > meta[pid].rem + 0.0001) {
                        ok = false;
                        msgs.push(`Not enough ${meta[pid].label}: requested ${totals[pid]}, only ${meta[pid].rem} ${meta[pid].uom} unused.`);
                    }
                });
                if (!ok) {
                    rowsBox.querySelectorAll('.rwk-mat-row').forEach(function (r) {
                        const sel = r.querySelector('.rwk-mat-select');
                        const qty = r.querySelector('.rwk-mat-qty');
                        if (sel && qty && totals[sel.value] > (meta[sel.value]?.rem ?? Infinity) + 0.0001) {
                            qty.setCustomValidity('Exceeds unused issued quantity');
                        }
                    });
                }
                if (errBox) {
                    errBox.textContent = msgs.join(' ');
                    errBox.classList.toggle('d-none', msgs.length === 0);
                }
                return ok;
            };
            const refreshRows = function () {
                const rows = rowsBox.querySelectorAll('.rwk-mat-row');
                const off = noMat.checked;
                rowsWrap.classList.toggle('d-none', off);
                rows.forEach(function (r) {
                    const sel = r.querySelector('.rwk-mat-select');
                    const qty = r.querySelector('.rwk-mat-qty');
                    const rm = r.querySelector('.rwk-mat-remove');
                    if (sel) { sel.disabled = off; sel.required = !off; }
                    if (qty) { qty.disabled = off; qty.required = !off; }
                    if (rm) { rm.classList.toggle('d-none', rows.length <= 1); }
                });
                validateQty();
            };
            noMat.addEventListener('change', refreshRows);
            rowsBox.addEventListener('input', validateQty);
            rowsBox.addEventListener('change', validateQty);
            addBtn.addEventListener('click', function () {
                const tpl = rowsBox.querySelector('.rwk-mat-row');
                if (!tpl) return;
                const clone = tpl.cloneNode(true);
                const sel = clone.querySelector('.rwk-mat-select');
                const qty = clone.querySelector('.rwk-mat-qty');
                sel.name = `rework_consumed_materials[${nextIdx}][product_id]`;
                qty.name = `rework_consumed_materials[${nextIdx}][quantity]`;
                sel.value = '';
                qty.value = '';
                qty.removeAttribute('max');
                qty.setCustomValidity('');
                nextIdx++;
                rowsBox.appendChild(clone);
                refreshRows();
            });
            rowsBox.addEventListener('click', function (e) {
                const btn = e.target.closest('.rwk-mat-remove');
                if (btn && rowsBox.querySelectorAll('.rwk-mat-row').length > 1) {
                    btn.closest('.rwk-mat-row').remove();
                    refreshRows();
                }
            });
            refreshRows();
        }
    });
</script>
@endpush
