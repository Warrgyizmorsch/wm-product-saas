@extends('layouts.duralux')

@section('title', __('production.wip_details') . ' | SaaS ERP')
@section('page-title', __('production.wip_details') . ' - WIP-#' . str_pad($wip->id, 5, '0', STR_PAD_LEFT))
@section('breadcrumb', __('production.wip_details'))

@push('styles')
    <style>
        .erp-single-panel {
            display: flex !important;
            flex-direction: column !important;
            min-height: calc(100vh - 180px) !important;
        }

        select.odoo-form-control {
            height: 30px !important;
            border-bottom: 1px solid #ced4da !important;
            background: url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16'%3e%3cpath fill='none' stroke='%23343a40' stroke-linecap='round' stroke-linejoin='round' stroke-width='2' d='m2 5 6 6 6-6'/%3e%3c/svg%3e") no-repeat right .25rem center/8px 10px !important;
            padding-right: 1.25rem !important;
            -webkit-appearance: none;
            -moz-appearance: none;
            appearance: none;
            cursor: pointer;
        }
    </style>
@endpush

@section('page-actions')
    <div class="d-flex align-items-center gap-2">
        <x-ui.button href="{{ route('production.wip.index') }}" variant="light" class="border px-3"
            icon="feather-arrow-left">
            {{ __('production.back_to_list') }}
        </x-ui.button>
        @if($wip->status !== 'completed' && $wip->available_quantity > 0)
            <x-ui.button variant="warning" data-bs-toggle="modal" data-bs-target="#transferWipModal" icon="feather-git-commit">
                {{ __('production.transfer') }}
            </x-ui.button>
        @endif
        <x-ui.button variant="light" class="border" data-bs-toggle="modal" data-bs-target="#adjustWipModal"
            icon="feather-sliders">
            Adjust Qty
        </x-ui.button>
        @php
            $wipAdjOps = ($wip->order?->operations ?? collect())
                ->where('is_external', false)
                ->filter(fn ($o) => $o->actual_start_time || $o->scheduleOperation?->actual_start || in_array($o->status, ['running', 'paused', 'completed'], true));
        @endphp
        <a href="#shopfloor-time-logs-card" class="btn btn-soft-info border px-3">
            <i class="feather-clock me-1"></i>Time Logs ({{ ($timeLogs ?? collect())->count() }})
        </a>
        @if(($canAdjustTime ?? false) && $wipAdjOps->isNotEmpty())
            <button type="button" class="btn btn-primary px-3" data-bs-toggle="modal" data-bs-target="#wipManualTimeGapModal">
                <i class="feather-edit-2 me-1"></i>Adjust Time
            </button>
        @endif
        @php
            $order = $wip->order;
            $isFgCard = ($wip->product_id === null || (int) $wip->product_id === (int) ($order?->product_id ?? 0));

            $allOpsCompleted = $order && $order->operations->isNotEmpty() && $order->operations->every(function ($op) {
                return in_array($op->status, [
                    \App\Domains\Production\Models\ProductionOrderOperation::STATUS_COMPLETED,
                    \App\Domains\Production\Models\ProductionOrderOperation::STATUS_SKIPPED,
                    \App\Domains\Production\Models\ProductionOrderOperation::STATUS_CANCELLED,
                ], true);
            });

            $hasPendingRework = $order && \App\Domains\Production\Models\ProductionOrderRework::where('tenant_id', $wip->tenant_id)
                ->where('production_order_id', $wip->production_order_id)
                ->where('status', 'pending')
                ->exists();

            $hasQualityHold = $order && \App\Domains\Production\Models\ProductionQualityInspection::where('tenant_id', $wip->tenant_id)
                ->where('production_order_id', $wip->production_order_id)
                ->whereIn('status', ['hold', 'failed'])
                ->exists();

            $canReceiveFg = $isFgCard
                && ($allOpsCompleted || $order?->status === 'completed')
                && !in_array($wip->status, ['rework', 'quality_hold'], true)
                && !$hasPendingRework
                && !$hasQualityHold;

            $unreceivedDetailQty = $canReceiveFg
                ? max(0, (float) ($wip->completed_quantity > 0 ? $wip->completed_quantity : ($wip->status === 'completed' ? $wip->available_quantity : 0)))
                : 0.0;
        @endphp
        @if($unreceivedDetailQty > 0)
            <x-ui.button variant="success" data-bs-toggle="modal" data-bs-target="#convertToFgModal"
                icon="feather-arrow-down-right">
                Receive Completed FG ({{ number_format($unreceivedDetailQty, 0) }})
            </x-ui.button>
        @endif
    </div>
@endsection

@section('content')
    <div class="erp-single-panel">
        <!-- Error & Success alerts -->

        <div class="row g-4 text-dark fs-13 mb-4">
            {{-- WIP Info Card --}}
            <div class="col-md-7">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-header bg-transparent border-bottom pt-4 pb-3">
                        <h5 class="fw-bold mb-0"><i class="feather-info text-primary me-2"></i> {{ __('production.wip_specification') }}</h5>
                    </div>
                    <div class="card-body">
                        <div class="row g-3">
                            <div class="col-6">
                                <span class="text-muted d-block fs-11 uppercase font-semibold">{{ __('production.production_order') }}</span>
                                <a href="{{ route('production.orders.show', $wip->production_order_id) }}"
                                    class="fw-bold text-primary">
                                    {{ $wip->order->order_number ?? 'Order #' . $wip->production_order_id }}
                                </a>
                            </div>
                            <div class="col-6">
                                <span class="text-muted d-block fs-11 uppercase font-semibold">{{ __('production.batch_lot_reference') }}</span>
                                <span
                                    class="fw-semibold text-dark">{{ $wip->batch ? $wip->batch->batch_number : 'Direct Order Lot' }}</span>
                            </div>
                            <div class="col-12 pt-2 border-top">
                                <span class="text-muted d-block fs-11 uppercase font-semibold">{{ __('production.product_definition') }}</span>
                                <span class="fw-bold text-dark">{{ $wip->product->name }}</span>
                                <small class="text-muted font-monospace d-block fs-10">{{ $wip->product->sku }}</small>
                            </div>
                            <div class="col-6 pt-2 border-top">
                                <span class="text-muted d-block fs-11 uppercase font-semibold">{{ __('production.current_process_stage') }}</span>
                                <span class="badge bg-soft-primary text-primary px-3 py-1 font-monospace mt-1">
                                    @if($wip->status === 'completed')
                                        Finished Goods (Ready)
                                    @else
                                        {{ $wip->currentRoutingOperation ? $wip->currentRoutingOperation->name : 'Finished Goods conversion' }}
                                    @endif
                                </span>
                            </div>
                            <div class="col-6 pt-2 border-top">
                                <span class="text-muted d-block fs-11 uppercase font-semibold">{{ __('production.current_work_center') }}</span>
                                <span class="fw-semibold text-dark">
                                    @if($wip->status === 'completed')
                                        Warehouse Inflow / Stock
                                    @else
                                        {{ $wip->currentWorkCenter ? $wip->currentWorkCenter->name : 'N/A' }}
                                    @endif
                                </span>
                            </div>
                            <div class="col-6 pt-2 border-top">
                                <span class="text-muted d-block fs-11 uppercase font-semibold">{{ __('production.available_qty') }}</span>
                                <span
                                    class="fw-bold text-dark fs-16">{{ number_format($wip->available_quantity, 2) }}</span>
                            </div>
                            <div class="col-6 pt-2 border-top">
                                <span class="text-muted d-block fs-11 uppercase font-semibold">Completed Qty</span>
                                <span
                                    class="fw-bold text-success fs-16">{{ number_format($wip->completed_quantity, 2) }}</span>
                            </div>
                            <div class="col-6 pt-2 border-top">
                                <span class="text-muted d-block fs-11 uppercase font-semibold">{{ __('production.rejects_and_scrap') }}</span>
                                <span class="fw-bold text-danger">{{ number_format($wip->rejected_quantity, 2) }}
                                    Rejects</span> |
                                <span class="fw-bold text-muted">{{ number_format($wip->scrap_quantity, 2) }} Scrap</span>
                            </div>
                            <div class="col-6 pt-2 border-top">
                                <span class="text-muted d-block fs-11 uppercase font-semibold">{{ __('production.wip_status') }}</span>
                                @if($wip->status === 'active')
                                    <span class="badge bg-soft-success text-success text-uppercase">Active</span>
                                @elseif($wip->status === 'quality_hold')
                                    <span class="badge bg-soft-warning text-warning text-uppercase">Quality Hold</span>
                                @elseif($wip->status === 'rework')
                                    <span class="badge bg-soft-danger text-danger text-uppercase">Rework</span>
                                @else
                                    <span class="badge bg-soft-secondary text-secondary text-uppercase">Completed</span>
                                @endif
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            {{-- WIP Cost Value Breakdown --}}
            <div class="col-md-5">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-header bg-transparent border-bottom pt-4 pb-3">
                        <h5 class="fw-bold mb-0"><i class="feather-pie-chart text-success me-2"></i>
                            {{ __('production.wip_valuation_breakdown') }}</h5>
                    </div>
                    <div class="card-body">
                        <ul class="list-group list-group-flush">
                            <li class="list-group-item d-flex justify-content-between align-items-center px-0 pt-0">
                                <div>
                                    <h6 class="mb-0 fw-semibold text-dark">{{ __('production.material_cost') }}</h6>
                                    <small class="text-muted">{{ __('production.issued_materials_cost') }}</small>
                                </div>
                                <span class="fw-bold text-dark">{{ format_currency($wip->material_cost) }}</span>
                            </li>
                            <li class="list-group-item d-flex justify-content-between align-items-center px-0">
                                <div>
                                    <h6 class="mb-0 fw-semibold text-dark">{{ __('production.labor_cost') }}</h6>
                                    <small class="text-muted">{{ __('production.routing_labor_cost') }}</small>
                                </div>
                                <span class="fw-bold text-dark">{{ format_currency($wip->labor_cost) }}</span>
                            </li>
                            <li class="list-group-item d-flex justify-content-between align-items-center px-0">
                                <div>
                                    <h6 class="mb-0 fw-semibold text-dark">{{ __('production.machine_cost') }}</h6>
                                    <small class="text-muted">{{ __('production.routing_machine_cost') }}</small>
                                </div>
                                <span class="fw-bold text-dark">{{ format_currency($wip->machine_cost) }}</span>
                            </li>
                            <li class="list-group-item d-flex justify-content-between align-items-center px-0">
                                <div>
                                    <h6 class="mb-0 fw-semibold text-dark">{{ __('production.overhead_cost') }}</h6>
                                    <small class="text-muted">{{ __('production.wc_overhead_rate') }}</small>
                                </div>
                                <span class="fw-bold text-dark">{{ format_currency($wip->overhead_cost) }}</span>
                            </li>
                            <li
                                class="list-group-item d-flex justify-content-between align-items-center px-0 border-0 bg-soft-primary rounded p-3 mt-3">
                                <div>
                                    <h5 class="mb-0 fw-bold text-primary">Total Cost Incurred</h5>
                                    <small class="text-primary-emphasis">{{ __('production.total_accrued_mfg_value') }}</small>
                                </div>
                                <span class="fs-18 fw-bold text-primary">{{ format_currency($wipCostSummary['total_incurred'] ?? $wip->total_value) }}</span>
                            </li>
                            @if(isset($wipCostSummary))
                                <li class="list-group-item d-flex justify-content-between align-items-center px-0 pt-3 pb-1 border-0 fs-12">
                                    <span class="text-muted"><i class="feather-arrow-right-circle text-success me-1"></i>Transferred to Finished Goods (GL)</span>
                                    <strong class="text-success font-monospace">{{ format_currency($wipCostSummary['transferred_to_fg']) }}</strong>
                                </li>
                                <li class="list-group-item d-flex justify-content-between align-items-center px-0 pt-1 pb-0 border-0 fs-12">
                                    <span class="text-muted"><i class="feather-layers text-info me-1"></i>Remaining Active WIP</span>
                                    <strong class="text-dark font-monospace">{{ format_currency($wipCostSummary['remaining_wip']) }}</strong>
                                </li>
                            @endif

                        </ul>

                        @if(isset($wipAuditCosts) && $wip->order)
                            <div class="d-flex flex-wrap align-items-center gap-2 px-3 py-2 mt-3 rounded border bg-light fs-11">
                                <span class="text-muted fw-semibold text-uppercase fs-10">
                                    <i class="feather-shield me-1 text-primary"></i>Order Cost Audit
                                </span>
                                <span>Original: <strong class="font-monospace text-dark">{{ format_currency($wipAuditCosts['original_total']) }}</strong></span>
                                <span class="text-muted">+</span>
                                <span>Rework: <strong class="font-monospace text-warning">{{ format_currency($wipAuditCosts['rework_total']) }}</strong></span>
                                <span class="text-muted">=</span>
                                <span>Total: <strong class="font-monospace text-primary">{{ format_currency($wipAuditCosts['combined_total']) }}</strong></span>
                                @if(!empty($wipAuditCosts['rework_numbers']))
                                    <i class="feather-info text-muted ms-auto" data-bs-toggle="tooltip" data-bs-placement="top"
                                       title="Includes rework order(s): {{ implode(', ', $wipAuditCosts['rework_numbers']) }}. Rework rates are snapshotted from each selected resource's section calculation at rework creation."></i>
                                @endif
                            </div>
                        @endif
                    </div>
                </div>
            </div>

            @if($wip->order)
                <div class="col-12">
                    @include('modules.production.partials.unused-material-warning', ['order' => $wip->order])
                </div>
            @endif

            {{-- WIP Batch Cost Summary (OP-level WIP batches; split children & full details open in Close-only modals) --}}
            @if(isset($batchBreakdown) && $batchBreakdown->isNotEmpty())
                <div class="col-12">
                    <div class="card border-0 shadow-sm">
                        <div class="card-header bg-transparent border-bottom pt-4 pb-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                            <h5 class="fw-bold mb-0"><i class="feather-box text-primary me-2"></i>WIP Batch Cost Summary</h5>
                            <div class="d-flex flex-wrap gap-2">
                                @if(isset($operationBreakdown) && $operationBreakdown->isNotEmpty())
                                    <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#opBreakdownModal">
                                        <i class="feather-layers me-1"></i>Operation Breakdown ({{ $operationBreakdown->count() }})
                                    </button>
                                @endif
                                @if(isset($issuedMaterials) && $issuedMaterials->isNotEmpty())
                                    <button type="button" class="btn btn-sm btn-outline-info" data-bs-toggle="modal" data-bs-target="#issuedMaterialsModal">
                                        <i class="feather-package me-1"></i>Issued Materials (Net: {{ format_currency($materialSummary['net_material'] ?? $issuedMaterials->sum('value')) }})
                                    </button>
                                @endif
                            </div>
                        </div>
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <x-ui.odoo-form-ui type="table">
                                    <thead>
                                        <tr>
                                            <th>Stage / Op</th>
                                            <th>WIP Batch #</th>
                                            <th class="text-end">Qty</th>
                                            <th class="text-end">Cost Added</th>
                                            <th class="text-end">Carried Forward</th>
                                            <th class="text-end">Cumulative Total</th>
                                            <th class="text-end">Details</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach($batchBreakdown as $bRow)
                                            <tr>
                                                <td class="fs-12 fw-semibold text-dark">{{ $bRow['stage_label'] }}</td>
                                                <td class="font-monospace">
                                                    <span class="fw-semibold text-primary">{{ $bRow['batch_number'] }}</span>
                                                    @if(!empty($bRow['lineage']))
                                                        <span class="badge bg-soft-warning text-warning ms-1 fs-10">merged</span>
                                                    @endif
                                                    @if(!empty($bRow['children']))
                                                        <span class="badge bg-soft-info text-info ms-1 fs-10">{{ count($bRow['children']) }} splits</span>
                                                    @endif
                                                    @if(!empty($bRow['fg_batches']))
                                                        <div class="fs-10 text-success mt-0.5"><i class="feather-arrow-right me-0.5"></i>FG: {{ implode(', ', $bRow['fg_batches']) }}</div>
                                                    @endif
                                                </td>
                                                <td class="text-end font-monospace">{{ rtrim(rtrim(number_format($bRow['qty'], 4, '.', ''), '0'), '.') }}</td>
                                                <td class="text-end font-monospace text-dark">{{ format_currency($bRow['own_total']) }}</td>
                                                <td class="text-end font-monospace text-muted">
                                                    @if($bRow['carried_forward'] > 0)
                                                        {{ format_currency($bRow['carried_forward']) }}
                                                        <i class="feather-eye text-info ms-1" data-bs-toggle="tooltip" data-bs-placement="top" title="{{ $bRow['carried_tooltip'] }}" style="cursor:help;"></i>
                                                    @else
                                                        —
                                                    @endif
                                                </td>
                                                <td class="text-end fw-bold font-monospace text-primary">{{ format_currency($bRow['total_cost']) }}</td>
                                                <td class="text-end">
                                                    <button type="button" class="btn btn-xs btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#batchCostModal-{{ $bRow['id'] }}">
                                                        <i class="feather-eye me-1"></i>View Breakdown
                                                    </button>
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </x-ui.odoo-form-ui>
                            </div>
                        </div>
                    </div>
                </div>
            @elseif((isset($operationBreakdown) && $operationBreakdown->isNotEmpty()) || (isset($issuedMaterials) && $issuedMaterials->isNotEmpty()))
                <div class="col-12 d-flex flex-wrap gap-2">
                    @if(isset($operationBreakdown) && $operationBreakdown->isNotEmpty())
                        <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#opBreakdownModal">
                            <i class="feather-layers me-1"></i>Operation Breakdown ({{ $operationBreakdown->count() }})
                        </button>
                    @endif
                    @if(isset($issuedMaterials) && $issuedMaterials->isNotEmpty())
                        <button type="button" class="btn btn-sm btn-outline-info" data-bs-toggle="modal" data-bs-target="#issuedMaterialsModal">
                            <i class="feather-package me-1"></i>Issued Materials (Net: {{ format_currency($materialSummary['net_material'] ?? $issuedMaterials->sum('value')) }})
                        </button>
                    @endif
                </div>
            @endif

            {{-- View-only Modals (Close button only — no Save button!) --}}
            @if(isset($batchBreakdown))
                @foreach($batchBreakdown as $bRow)
                    <x-ui.modal id="batchCostModal-{{ $bRow['id'] }}" title="WIP Batch Breakdown — {{ $bRow['batch_number'] }} ({{ $bRow['stage_label'] }})" size="lg" class="text-start">
                        @if($bRow['carried_forward'] > 0)
                            <div class="alert alert-info py-2 px-3 fs-12 mb-3">
                                <i class="feather-corner-down-right me-1"></i>{{ $bRow['carried_tooltip'] }}
                            </div>
                        @endif
                        <div class="row g-2 mb-3 text-center">
                            <div class="col-6 col-md"><div class="p-2 rounded bg-light border"><div class="fs-10 text-muted text-uppercase">Carried Fwd</div><div class="fw-bold font-monospace">{{ format_currency($bRow['carried_forward']) }}</div></div></div>
                            <div class="col-6 col-md"><div class="p-2 rounded bg-light border"><div class="fs-10 text-muted text-uppercase">Raw Material</div><div class="fw-bold font-monospace">{{ format_currency($bRow['material_cost']) }}</div></div></div>
                            <div class="col-6 col-md"><div class="p-2 rounded bg-light border"><div class="fs-10 text-muted text-uppercase">Labor</div><div class="fw-bold font-monospace">{{ format_currency($bRow['labor_cost']) }}</div></div></div>
                            <div class="col-6 col-md"><div class="p-2 rounded bg-light border"><div class="fs-10 text-muted text-uppercase">Machine</div><div class="fw-bold font-monospace">{{ format_currency($bRow['machine_cost']) }}</div></div></div>
                            <div class="col-6 col-md"><div class="p-2 rounded bg-light border"><div class="fs-10 text-muted text-uppercase">Overhead</div><div class="fw-bold font-monospace">{{ format_currency($bRow['overhead_cost']) }}</div></div></div>
                        </div>

                        @if(!empty($bRow['lineage']))
                            <h6 class="fs-12 fw-bold text-uppercase text-muted mb-2">Merged Batch Lineage (History)</h6>
                            <div class="table-responsive mb-3">
                                <table class="table table-sm table-bordered fs-12 mb-0">
                                    <thead class="bg-light fs-11">
                                        <tr>
                                            <th>Source Batch</th>
                                            <th>Origin</th>
                                            <th class="text-end">Qty</th>
                                            <th class="text-end">Allocated Cost</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach($bRow['lineage'] as $lg)
                                            <tr>
                                                <td class="font-monospace fw-semibold text-primary">{{ $lg['batch_number'] }}</td>
                                                <td class="text-muted fs-11">{{ $lg['origin'] }}</td>
                                                <td class="text-end font-monospace">{{ rtrim(rtrim(number_format($lg['qty'], 4, '.', ''), '0'), '.') }}</td>
                                                <td class="text-end font-monospace fw-semibold">{{ format_currency($lg['amount']) }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif

                        @if(!empty($bRow['children']))
                            <h6 class="fs-12 fw-bold text-uppercase text-muted mb-2">Split Sub-Batches Inside This WIP Batch</h6>
                            <div class="table-responsive mb-3">
                                <table class="table table-sm table-bordered fs-12 mb-0">
                                    <thead class="bg-light fs-11"><tr><th>Split WIP Batch</th><th>Status</th><th class="text-end">Qty</th><th class="text-end">Allocated Share</th><th class="text-end">Added</th><th class="text-end">Sub-Batch Total</th></tr></thead>
                                    <tbody>
                                        @foreach($bRow['children'] as $ch)
                                            <tr>
                                                <td class="font-monospace text-primary">{{ $ch['batch_number'] }}</td>
                                                <td><span class="badge bg-light text-dark border text-uppercase fs-10">{{ str_replace('_', ' ', $ch['status']) }}</span></td>
                                                <td class="text-end font-monospace">{{ rtrim(rtrim(number_format($ch['qty'], 4, '.', ''), '0'), '.') }}</td>
                                                <td class="text-end font-monospace">{{ format_currency($ch['allocated_cost']) }}</td>
                                                <td class="text-end font-monospace">{{ format_currency($ch['own_total']) }}</td>
                                                <td class="text-end fw-semibold font-monospace">{{ format_currency($ch['total_cost']) }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif

                        <h6 class="fs-12 fw-bold text-uppercase text-muted mb-2">Raw Materials Consumed at This Stage</h6>
                        <div class="table-responsive mb-3">
                            <table class="table table-sm table-bordered fs-12 mb-0">
                                <thead class="bg-light fs-11"><tr><th>Material</th><th>Op</th><th class="text-end">Qty</th><th class="text-end">Unit Cost</th><th class="text-end">Total</th></tr></thead>
                                <tbody>
                                    @forelse($bRow['materials'] as $m)
                                        <tr>
                                            <td>{{ $m['product_name'] }} <span class="text-muted font-monospace fs-10">{{ $m['sku'] }}</span></td>
                                            <td class="font-monospace">{{ $m['operation'] }}</td>
                                            <td class="text-end font-monospace">{{ rtrim(rtrim(number_format($m['quantity'], 4, '.', ''), '0'), '.') }}</td>
                                            <td class="text-end font-monospace">{{ format_currency($m['unit_cost']) }}</td>
                                            <td class="text-end fw-semibold font-monospace">{{ format_currency($m['total_cost']) }}</td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="5" class="text-center text-muted py-2">No new raw material consumed at this stage.</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>

                        <h6 class="fs-12 fw-bold text-uppercase text-muted mb-2">Operations Logged on Batch</h6>
                        <div class="table-responsive">
                            <table class="table table-sm table-bordered fs-12 mb-0">
                                <thead class="bg-light fs-11"><tr><th>Time</th><th>Operation</th><th class="text-end">Qty</th><th class="text-end">Conversion Cost</th><th>Remarks</th></tr></thead>
                                <tbody>
                                    @forelse($bRow['operations'] as $o)
                                        <tr>
                                            <td class="font-monospace text-muted fs-11">{{ $o['at'] }}</td>
                                            <td>{{ $o['operation'] }}</td>
                                            <td class="text-end font-monospace">{{ rtrim(rtrim(number_format($o['qty'], 4, '.', ''), '0'), '.') }}</td>
                                            <td class="text-end fw-semibold font-monospace">{{ format_currency($o['cost']) }}</td>
                                            <td class="text-muted fs-11">{{ $o['remarks'] ?: '—' }}</td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="5" class="text-center text-muted py-2">No conversion logs recorded directly on this batch.</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                        <div class="d-flex justify-content-between align-items-center mt-3 pt-2 border-top">
                            <span class="fw-bold text-muted">Cumulative Cost Through This WIP Stage</span>
                            <span class="fs-16 fw-bold text-primary font-monospace">{{ format_currency($bRow['total_cost']) }}</span>
                        </div>
                        <x-slot name="footer">
                            <button type="button" class="btn btn-light-brand" data-bs-dismiss="modal">Close</button>
                        </x-slot>
                    </x-ui.modal>
                @endforeach
            @endif

            @if(isset($operationBreakdown) && $operationBreakdown->isNotEmpty())
                <x-ui.modal id="opBreakdownModal" title="Operation & Rework Cost Breakdown" size="xl" class="text-start">
                    <div class="table-responsive">
                        <table class="table table-sm table-bordered align-middle fs-12 mb-0">
                            <thead class="bg-light fs-11">
                                <tr>
                                    <th>Operation</th>
                                    <th>Work Center</th>
                                    <th>Batches</th>
                                    <th>Status</th>
                                    <th class="text-end">Qty Prod.</th>
                                    <th class="text-end">Mat. Consumed</th>
                                    <th class="text-end">Time (min)</th>
                                    <th class="text-end">Logged Cost</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($operationBreakdown as $opRow)
                                    <tr>
                                        <td>
                                            <span class="fw-semibold text-dark font-monospace">{{ $opRow['operation_number'] }}</span>
                                            <span class="text-muted ms-1">{{ $opRow['name'] }}</span>
                                            @if($opRow['is_rework'])
                                                <span class="badge bg-soft-danger text-danger ms-1 fs-10">REWORK {{ $opRow['rework_number'] }}</span>
                                            @endif
                                        </td>
                                        <td class="text-muted">{{ $opRow['work_center'] }}</td>
                                        <td>
                                            @forelse($opRow['batches'] as $bn)
                                                <span class="badge bg-soft-primary text-primary font-monospace fs-10 me-1">{{ $bn }}</span>
                                            @empty
                                                <span class="text-muted">—</span>
                                            @endforelse
                                        </td>
                                        <td><span class="badge bg-light text-dark border text-uppercase fs-10">{{ str_replace('_', ' ', $opRow['status']) }}</span></td>
                                        <td class="text-end font-monospace">{{ rtrim(rtrim(number_format($opRow['quantity_produced'], 4, '.', ''), '0'), '.') }}</td>
                                        <td class="text-end font-monospace">{{ $opRow['material_consumed_qty'] > 0 ? rtrim(rtrim(number_format($opRow['material_consumed_qty'], 4, '.', ''), '0'), '.') : '—' }}</td>
                                        <td class="text-end font-monospace">{{ $opRow['time_minutes'] > 0 ? number_format($opRow['time_minutes'], 2) : '—' }}</td>
                                        <td class="text-end fw-semibold font-monospace">{{ format_currency($opRow['cost']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <x-slot name="footer">
                        <button type="button" class="btn btn-light-brand" data-bs-dismiss="modal">Close</button>
                    </x-slot>
                </x-ui.modal>
            @endif

            @if(isset($issuedMaterials) && $issuedMaterials->isNotEmpty())
                <x-ui.modal id="issuedMaterialsModal" title="Issued Materials to Order WIP — Net: {{ format_currency($materialSummary['net_material'] ?? $issuedMaterials->sum('value')) }}" size="xl" class="text-start">
                    @if(isset($materialSummary))
                        <div class="d-flex flex-wrap gap-3 align-items-center bg-light border rounded px-3 py-2 mb-3 fs-12">
                            <span>Gross Issued: <strong class="font-monospace text-dark">{{ format_currency($materialSummary['gross_issued']) }}</strong></span>
                            <span class="text-muted">−</span>
                            <span>Returned: <strong class="font-monospace text-danger">{{ format_currency($materialSummary['returned']) }}</strong></span>
                            <span class="text-muted">−</span>
                            <span>Offcuts / Remnants: <strong class="font-monospace text-info">{{ format_currency($materialSummary['remnant_credit']) }}</strong></span>
                            <span class="text-muted">−</span>
                            <span>Abnormal Scrap: <strong class="font-monospace text-danger">{{ format_currency($materialSummary['abnormal_scrap_credit']) }}</strong></span>
                            <span class="text-muted">=</span>
                            <span>Net Material: <strong class="font-monospace text-primary">{{ format_currency($materialSummary['net_material']) }}</strong></span>
                        </div>
                    @endif
                    <div class="table-responsive">
                        <table class="table table-sm table-bordered align-middle fs-12 mb-0">
                            <thead class="bg-light fs-11">
                                <tr>
                                    <th>Date / Time</th>
                                    <th>Material</th>
                                    <th>Source (Batch / Serial / Remnant)</th>
                                    <th>Type</th>
                                    <th class="text-end">Qty</th>
                                    <th class="text-end">Value</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($issuedMaterials as $iss)
                                    <tr>
                                        <td class="text-muted font-monospace fs-11">{{ $iss['issued_at'] ? \Carbon\Carbon::parse($iss['issued_at'])->format('d/m/Y H:i') : '—' }}</td>
                                        <td>
                                            <span class="fw-semibold text-dark">{{ $iss['product_name'] }}</span>
                                            <div class="fs-10 text-muted font-monospace">{{ $iss['sku'] }}</div>
                                        </td>
                                        <td class="fs-11 font-monospace text-muted">
                                            @if($iss['remnant_code'])
                                                <span class="badge bg-soft-warning text-warning me-1">{{ $iss['remnant_code'] }}</span>
                                            @endif
                                            @if($iss['batch_number'])
                                                <span class="badge bg-soft-primary text-primary me-1">{{ $iss['batch_number'] }}</span>
                                            @endif
                                            @if(!empty($iss['serials']))
                                                {{ implode(', ', $iss['serials']) }}
                                            @endif
                                            @if(!$iss['remnant_code'] && !$iss['batch_number'] && empty($iss['serials']))
                                                Full Stock
                                            @endif
                                        </td>
                                        <td><span class="badge bg-light text-dark border text-uppercase fs-10">{{ $iss['issue_type'] }}</span></td>
                                        <td class="text-end font-monospace {{ $iss['quantity'] < 0 ? 'text-danger' : '' }}">{{ rtrim(rtrim(number_format($iss['quantity'], 4, '.', ''), '0'), '.') }}</td>
                                        <td class="text-end fw-semibold font-monospace {{ $iss['value'] < 0 ? 'text-danger' : '' }}">{{ $iss['value'] < 0 ? '-' . format_currency(abs($iss['value'])) : format_currency($iss['value']) }}</td>
                                    </tr>
                                @endforeach
                                @foreach(($materialDeductions['remnants'] ?? collect()) as $rem)
                                    <tr class="table-info bg-opacity-10">
                                        <td class="text-muted font-monospace fs-11">{{ $rem['at'] ? \Carbon\Carbon::parse($rem['at'])->format('d/m/Y H:i') : '—' }}</td>
                                        <td>
                                            <span class="fw-semibold text-dark">{{ $rem['product_name'] }}</span>
                                            <div class="fs-10 text-muted font-monospace">{{ $rem['sku'] }}</div>
                                        </td>
                                        <td class="fs-11 font-monospace">
                                            <a href="{{ route('inventory.remnants.show', $rem['id']) }}" target="_blank" class="badge bg-soft-info text-info text-decoration-none">{{ $rem['code'] }}</a>
                                            <span class="text-muted ms-1">({{ $rem['source_mode'] }})</span>
                                        </td>
                                        <td><span class="badge bg-soft-info text-info border border-info-subtle text-uppercase fs-10">Offcut Saved</span></td>
                                        <td class="text-end font-monospace text-danger">-{{ rtrim(rtrim(number_format($rem['qty'], 4, '.', ''), '0'), '.') }}</td>
                                        <td class="text-end fw-semibold font-monospace text-danger">-{{ format_currency($rem['value']) }}</td>
                                    </tr>
                                @endforeach
                                @foreach(($materialDeductions['abnormal_scraps'] ?? collect()) as $scr)
                                    <tr>
                                        <td class="text-muted font-monospace fs-11">{{ $scr['at'] ? \Carbon\Carbon::parse($scr['at'])->format('d/m/Y H:i') : '—' }}</td>
                                        <td>
                                            <span class="fw-semibold text-dark">{{ $scr['product_name'] }}</span>
                                            <div class="fs-10 text-muted font-monospace">{{ $scr['sku'] }}</div>
                                        </td>
                                        <td class="fs-11 font-monospace text-muted">
                                            <span class="badge bg-soft-danger text-danger me-1">{{ $scr['code'] }}</span>
                                            <span class="fs-10">{{ $scr['reason'] ?: 'See Order → Scrap & Rework' }}</span>
                                        </td>
                                        <td><span class="badge bg-soft-danger text-danger border border-danger-subtle text-uppercase fs-10">Abnormal Scrap</span></td>
                                        <td class="text-end font-monospace text-danger">-{{ rtrim(rtrim(number_format($scr['qty'], 4, '.', ''), '0'), '.') }}</td>
                                        <td class="text-end fw-semibold font-monospace text-danger">-{{ format_currency($scr['value']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <x-slot name="footer">
                        <button type="button" class="btn btn-light-brand" data-bs-dismiss="modal">Close</button>
                    </x-slot>
                </x-ui.modal>
            @endif

            {{-- WIP Transactions History Logs --}}
            <div class="col-12">
                <div class="card border-0 shadow-sm">
                    <div class="card-header bg-transparent border-bottom pt-4 pb-3">
                        <h5 class="fw-bold mb-0"><i class="feather-activity text-info me-2"></i>
                            {{ __('production.transaction_history') }}</h5>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <x-ui.odoo-form-ui type="table">
                                <thead>
                                    <tr>
                                        <th>{{ __('production.transaction_at') }}</th>
                                        <th>{{ __('production.transaction_type') }}</th>
                                        <th>Batch</th>
                                        <th>{{ __('production.from_stage') }}</th>
                                        <th>{{ __('production.to_stage') }}</th>
                                        <th class="text-end">{{ __('production.quantity') }}</th>
                                        <th class="text-end">{{ __('production.cost_added') }}</th>
                                        <th>{{ __('production.remarks') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse($wip->transactions as $tx)
                                                    <tr>
                                                        <td class="text-muted font-monospace">
                                                            {{ $tx->transaction_at->format('d/m/Y H:i:s') }}</td>
                                                        <td>
                                                            @php
                                                                $badgeClass = match ($tx->transaction_type) {
                                                                    'created' => 'bg-soft-primary text-primary',
                                                                    'operation_started' => 'bg-soft-info text-info',
                                                                    'operation_completed' => 'bg-soft-success text-success',
                                                                    'transferred' => 'bg-soft-warning text-warning',
                                                                    'converted_to_finished_goods' => 'bg-success text-white',
                                                                    'material_issued' => 'bg-soft-primary text-primary',
                                                                    'material_returned' => 'bg-soft-secondary text-dark',
                                                                    'material_offcut_saved' => 'bg-soft-info text-info',
                                                                    'material_scrapped' => 'bg-soft-danger text-danger',
                                                                    'material_extra_consumed' => 'bg-soft-warning text-dark',
                                                                    default => 'bg-soft-secondary text-secondary'
                                                                };
                                                            @endphp
                                        <span
                                                                class="badge {{ $badgeClass }}">{{ strtoupper(str_replace('_', ' ', $tx->transaction_type)) }}</span>
                                                        </td>
                                                        <td class="font-monospace fs-11">
                                                            @if($tx->batch)
                                                                <span class="badge bg-soft-primary text-primary">{{ $tx->batch->batch_number }}</span>
                                                            @else
                                                                <span class="text-muted">—</span>
                                                            @endif
                                                        </td>
                                                        <td>
                                                            <span
                                                                class="font-monospace text-muted">{{ $tx->fromOperation ? $tx->fromOperation->name : '—' }}</span>
                                                        </td>
                                                        <td>
                                                            <span
                                                                class="font-monospace text-dark">{{ $tx->toOperation ? $tx->toOperation->name : '—' }}</span>
                                                        </td>
                                                        <td class="text-end fw-semibold">
                                                            {{ number_format($tx->quantity, 2) }}
                                                            @if($tx->rejected_quantity > 0 || $tx->scrap_quantity > 0)
                                                                <div class="fs-10 text-danger mt-1">
                                                                    @if($tx->rejected_quantity > 0)
                                                                        <div><i class="feather-alert-triangle"></i>
                                                                            {{ number_format($tx->rejected_quantity, 2) }} Rej</div>
                                                                    @endif
                                                                    @if($tx->scrap_quantity > 0)
                                                                        <div><i class="feather-trash-2"></i>
                                                                            {{ number_format($tx->scrap_quantity, 2) }} Scr</div>
                                                                    @endif
                                                                </div>
                                                            @endif
                                                        </td>
                                                        <td class="text-end fw-semibold {{ $tx->cost_added < 0 ? 'text-danger' : 'text-success' }}">
                                                             @if($tx->cost_added > 0)
                                                                 +{{ format_currency($tx->cost_added) }}
                                                             @elseif($tx->cost_added < 0)
                                                                 -{{ format_currency(abs($tx->cost_added)) }}
                                                             @else
                                                                —
                                                            @endif
                                                        </td>
                                                        <td>
                                                            <span class="text-muted">{{ $tx->remarks ?: 'No remarks' }}</span>
                                                            @if($tx->operator)
                                                                <div class="fs-10 text-muted-2">Logged by: {{ $tx->operator->name }}</div>
                                                            @endif
                                                        </td>
                                                    </tr>
                                    @empty
                                        <tr>
                                            <td colspan="8" class="text-center py-5 text-muted">
                                                {{ __('production.no_transactions_for_wip') }}
                                            </td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </x-ui.odoo-form-ui>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Shop-Floor Time & Event Logs (Play, Pause, Auto-Pause, Progress & Manual Gaps) --}}
            <div class="col-12">
                @include('modules.production.mes.partials.time-logs-table', [
                    'timeLogs' => $timeLogs ?? collect(),
                    'revisionHistories' => $revisionHistories ?? [],
                    'operationsForAdjustment' => $wipAdjOps ?? collect(),
                    'canAdjustTime' => $canAdjustTime ?? false,
                    'modalId' => 'wipManualTimeGapModal',
                ])
            </div>
        </div>
    </div>

    {{-- Transfer WIP Modal --}}
    @if($wip->status !== 'completed' && $wip->available_quantity > 0)
        <x-ui.modal id="transferWipModal" title="{{ __('production.transfer_wip') }}"
            formAction="{{ route('production.wip.transfer', $wip->id) }}" submitText="Transfer WIP" closeText="Cancel">
            @php
                $currentOrderOp = $wip->order?->operations->first(function ($o) use ($wip) {
                    return (int) $o->id === (int) $wip->current_routing_operation_id
                        || (int) $o->routing_operation_id === (int) $wip->current_routing_operation_id;
                });
                $fromOpIdVal = $currentOrderOp ? $currentOrderOp->id : $wip->current_routing_operation_id;
            @endphp
            <input type="hidden" name="from_operation_id" value="{{ $fromOpIdVal }}">
            <x-ui.odoo-form-ui type="input" label="From Stage" name="from_stage_dummy" :value="$currentOrderOp ? $currentOrderOp->name : ($wip->currentRoutingOperation ? $wip->currentRoutingOperation->name : 'Start')" readonly />

            <x-ui.odoo-form-ui type="select" label="To Stage" name="to_operation_id" :searchable="false" required>
                @if($wip->order)
                    @foreach($wip->order->operations as $op)
                        @if((int) $op->id !== (int) $fromOpIdVal)
                            <option value="{{ $op->id }}">{{ $op->name }} (Seq: {{ $op->sequence }})</option>
                        @endif
                    @endforeach
                @endif
            </x-ui.odoo-form-ui>

            <x-ui.odoo-form-ui type="input" inputType="number" label="Qty to Move" name="quantity" step="0.0001"
                :value="$wip->available_quantity" :max="$wip->available_quantity" :helperText="'Maximum transfer quantity is ' . number_format($wip->available_quantity, 2) . ' units.'" required />

            <x-ui.odoo-form-ui type="input" label="Remarks" name="remarks" placeholder="Optional comments..." />
        </x-ui.modal>
    @endif

    {{-- Adjust WIP Modal --}}
    <x-ui.modal id="adjustWipModal" title="{{ __('production.adjust_wip') }}"
        formAction="{{ route('production.wip.adjust', $wip->id) }}" submitText="Apply Adjustment" closeText="Cancel">
        <x-ui.odoo-form-ui type="input" label="Current Total Qty" name="current_quantity_dummy"
            :value="number_format($wip->quantity, 2)" readonly />

        <x-ui.odoo-form-ui type="input" inputType="number" label="New Total Qty (Good + Scrap + Rejects)" name="quantity"
            step="0.0001" :value="$wip->quantity" required />

        <div class="row g-2 mb-3">
            <div class="col-6">
                <label class="form-label text-muted fw-semibold fs-12">{{ __('production.scrap_quantity') }}</label>
                <input type="number" name="scrap_quantity" class="form-control form-control-sm"
                    value="{{ $wip->scrap_quantity }}" min="0" step="any" required>
            </div>
            <div class="col-6">
                <label class="form-label text-muted fw-semibold fs-12">{{ __('production.rejects_quantity') }}</label>
                <input type="number" name="rejected_quantity" class="form-control form-control-sm"
                    value="{{ $wip->rejected_quantity }}" min="0" step="any" required>
            </div>
        </div>

        <x-ui.odoo-form-ui type="input" label="Reason" name="reason" placeholder="Why are you adjusting this?" required />
    </x-ui.modal>

    {{-- Convert WIP Modal --}}
    @if($unreceivedDetailQty > 0)
        <x-ui.modal id="convertToFgModal" title="Receive Finished Goods into Warehouse"
            formAction="{{ route('production.wip.convert', $wip->id) }}" submitText="Receive {{ number_format($unreceivedDetailQty, 2) }} Units into Warehouse" closeText="Cancel">
            <x-ui.odoo-form-ui type="input" label="Receive Quantity" name="convert_qty_dummy"
                :value="number_format($unreceivedDetailQty, 2) . ' units'" readonly />

            <x-ui.odoo-form-ui type="select" label="Target Warehouse" name="warehouse_id" :searchable="false" required>
                @foreach($warehouses as $w)
                    <option value="{{ $w->id }}">{{ $w->name }} {{ $w->is_default ? '(Default)' : '' }}</option>
                @endforeach
            </x-ui.odoo-form-ui>

            <x-ui.odoo-form-ui type="input" label="Remarks" name="remarks" placeholder="Optional receipt comments..." />
        </x-ui.modal>
    @endif
@endsection