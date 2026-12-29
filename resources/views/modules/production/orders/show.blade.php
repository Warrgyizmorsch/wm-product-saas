@extends('layouts.duralux')

@section('title', 'Production Order ' . $order->order_number . ' | SaaS ERP')

@push('styles')
    <style>
        .production-sidebar-sticky {
            position: sticky;
            top: 85px;
            align-self: flex-start;
            max-height: calc(100vh - 260px);
            min-height: 480px;
            overflow-y: auto;
        }

        .production-main-content-scroll {
            max-height: calc(100vh - 260px);
            min-height: 480px;
            overflow-y: auto;
            overflow-x: hidden;
            min-width: 0;
            max-width: 100%;
            padding-right: 8px;
            padding-top: 10px;
            background-color: #F8FAFC;
            border-radius: 8px;
        }

        .production-main-content-scroll::-webkit-scrollbar {
            width: 6px;
        }

        .production-main-content-scroll::-webkit-scrollbar-thumb {
            background-color: rgba(0, 0, 0, 0.15);
            border-radius: 4px;
        }

        .production-main-content-scroll::-webkit-scrollbar-thumb:hover {
            background-color: rgba(0, 0, 0, 0.3);
        }

        .erp-vertical-tabs .nav-link {
            font-size: 11.5px !important;
            padding: 7.5px 10px !important;
            letter-spacing: 0.15px;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .erp-vertical-tabs .nav-link i {
            font-size: 13px !important;
            margin-right: 7px !important;
            flex-shrink: 0;
        }

        .production-main-content-scroll .table-responsive {
            overflow-x: auto !important;
            overflow-y: hidden !important;
            -webkit-overflow-scrolling: touch;
            position: relative;
            width: 100%;
        }

        .production-main-content-scroll .table-responsive::-webkit-scrollbar {
            height: 6px;
        }

        .production-main-content-scroll .table-responsive::-webkit-scrollbar-thumb {
            background-color: rgba(0, 0, 0, 0.2);
            border-radius: 4px;
        }

        .production-main-content-scroll .table-responsive::-webkit-scrollbar-thumb:hover {
            background-color: rgba(0, 0, 0, 0.35);
        }

        html.app-skin-dark .production-main-content-scroll .table-responsive::-webkit-scrollbar-thumb {
            background-color: rgba(255, 255, 255, 0.2);
        }

        @media (max-width: 767.98px) {
            .production-sidebar-sticky {
                display: none !important;
            }

            .production-main-content-scroll {
                max-height: none !important;
                min-height: auto !important;
                overflow-y: visible !important;
                padding-right: 0 !important;
            }
        }

        /* ── Dark Mode Overrides for Production Order Detail ── */
        html.app-skin-dark .production-main-content-scroll {
            background-color: #111a2e !important;
            border: 1px solid #1e293b !important;
        }

        html.app-skin-dark .production-main-content-scroll::-webkit-scrollbar-thumb {
            background-color: rgba(255, 255, 255, 0.15);
        }

        html.app-skin-dark .production-order-tab-content {
            background-color: transparent !important;
        }

        html.app-skin-dark .production-main-content-scroll .bg-light,
        html.app-skin-dark .production-main-content-scroll .bg-light-subtle {
            background-color: #162038 !important;
            border-color: #283c50 !important;
            color: #cbd5e1 !important;
        }

        html.app-skin-dark .production-main-content-scroll .bg-white {
            background-color: #131b2e !important;
            border-color: #283c50 !important;
            color: #cbd5e1 !important;
        }

        html.app-skin-dark .production-main-content-scroll .card {
            background-color: #131b2e !important;
            border-color: #1e293b !important;
            color: #cbd5e1 !important;
        }

        html.app-skin-dark .production-main-content-scroll .text-dark,
        html.app-skin-dark .erp-single-panel .text-dark {
            color: #f1f5f9 !important;
        }

        html.app-skin-dark .production-main-content-scroll .text-muted,
        html.app-skin-dark .erp-single-panel .text-muted {
            color: #94a3b8 !important;
        }

        html.app-skin-dark .production-main-content-scroll .border,
        html.app-skin-dark .production-main-content-scroll .border-end,
        html.app-skin-dark .production-main-content-scroll .border-bottom,
        html.app-skin-dark .production-main-content-scroll .border-top,
        html.app-skin-dark .erp-single-panel .border-end,
        html.app-skin-dark .erp-single-panel .border-bottom {
            border-color: #1e293b !important;
        }

        html.app-skin-dark .mobile-tabs-wrapper {
            background-color: #131b2e !important;
            border-color: #1e293b !important;
        }

        html.app-skin-dark .production-main-content-scroll .alert.alert-warning {
            background-color: rgba(245, 158, 11, 0.12) !important;
            border-color: rgba(245, 158, 11, 0.3) !important;
            color: #fbbf24 !important;
        }

        html.app-skin-dark .production-main-content-scroll table thead.bg-light th,
        html.app-skin-dark .production-main-content-scroll table th {
            background-color: #162038 !important;
            color: #94a3b8 !important;
            border-color: #283c50 !important;
        }

        html.app-skin-dark .production-main-content-scroll table tr.bg-white,
        html.app-skin-dark .production-main-content-scroll table td.bg-white,
        html.app-skin-dark .production-main-content-scroll table td {
            background-color: #0f172a !important;
            color: #cbd5e1 !important;
            border-color: #1b2436 !important;
        }
    </style>
@endpush

@section('page-back-button')
    <x-ui.icon-btn href="{{ route('production.orders.index') }}" icon="feather-arrow-left" variant="transparent-dark"
        title="{{ __('production.back_to_list') }}" />
@endsection

@section('page-actions')
    <div class="d-flex align-items-center gap-2">
        @if($order->project)
            <x-ui.button href="{{ route('projects.show', $order->project->project_code) }}"
                icon="feather-folder me-1" variant="outline-primary" target="_blank"
                title="{{ __('production.view_project') ?: 'View Project' }}">
                <span class="d-none d-sm-inline">{{ __('projects.project') ?: 'Project' }}:</span> {{ $order->project->project_code }}
            </x-ui.button>
        @endif

        {{-- Print Order Label Button --}}
        <x-ui.button href="{{ route('production.labels.orders.print', $order->id) }}" target="_blank"
            icon="feather-printer me-1" variant="outline-secondary">
            {{ __('production.print_label') }}
        </x-ui.button>

        @if($order->isPreRelease())
            {{-- UR-12 (M-24): Release & Plan is always possible. Material not issued yet is a SOFT warning that is confirmed in the dialog
                 ("The materials are not released. Do you still want to schedule it?"), not a block. --}}
            <x-ui.button type="button" variant="{{ !empty($materialsNotReleased) ? 'warning' : 'success' }}" icon="feather-play-circle" data-bs-toggle="modal"
                data-bs-target="#scheduleModal" title="{{ !empty($materialsNotReleased) ? __('production.materials_not_released_confirm') : '' }}">
                {{ __('production.release_and_plan') }}
            </x-ui.button>

            {{-- Grouped Header Actions Dropdown --}}
            <x-ui.action-dropdown id="headerActionsDropdownDraft">
                {{-- M-35 / M-36: edit and delete follow the same rule — both are closed once material is requested from the store AND reserved --}}
                @if($order->isDraft() && !$order->materialsRequestedAndReserved())
                    <li>
                        <a href="{{ route('production.orders.edit', $order->id) }}" class="dropdown-item py-1.5 fs-12">
                            <i class="feather-edit me-2 text-primary fs-12"></i>{{ __('production.edit_order') }}
                        </a>
                    </li>
                    <li>
                        <form method="POST" action="{{ route('production.orders.destroy', $order->id) }}"
                            onsubmit="return confirm('{{ __('production.confirm_delete_draft') }}');">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="dropdown-item text-danger py-1.5 fs-12">
                                <i class="feather-trash-2 me-2 text-danger fs-12"></i>{{ __('production.delete_order') }}
                            </button>
                        </form>
                    </li>
                @else
                    {{-- Locked (a material request was sent) or requested + reserved — no edit, no delete; only cancel (or release) is left --}}
                    <li>
                        <span class="dropdown-item-text py-1.5 fs-11 text-muted"><i class="feather-lock me-2"></i>{{ $order->isLocked() ? __('production.locked_order_note') : __('production.edit_blocked_material_reserved') }}</span>
                    </li>
                    <li><hr class="dropdown-divider my-1"></li>
                    <li>
                        <form method="POST" action="{{ route('production.orders.cancel', $order->id) }}"
                            onsubmit="return confirm('{{ __('production.confirm_cancel_order') }}');">
                            @csrf
                            <button type="submit" class="dropdown-item text-danger py-1.5 fs-12">
                                <i class="feather-slash me-2 text-danger fs-12"></i>{{ __('production.cancel_order') }}
                            </button>
                        </form>
                    </li>
                @endif
            </x-ui.action-dropdown>
        @endif

        @if($order->isReleased() || $order->isInProgress())
            @if($order->schedules->isEmpty())
                {{-- Generate Schedule Button --}}
                <x-ui.button type="button" variant="primary" icon="feather-calendar" data-bs-toggle="modal"
                    data-bs-target="#scheduleModal">
                    {{ __('production.generate_schedule') }}
                </x-ui.button>
            @endif

            {{-- Grouped Actions Dropdown --}}
            <x-ui.action-dropdown id="headerActionsDropdown">
                <li>
                    <form method="POST" action="{{ route('production.orders.complete', $order->id) }}"
                        onsubmit="return confirm('{{ __('production.confirm_complete_order') }}');">
                        @csrf
                        <button type="submit" class="dropdown-item py-1.5 fs-12 text-success">
                            <i class="feather-check-circle me-2 text-success fs-12"></i>{{ __('production.complete_order') }}
                        </button>
                    </form>
                </li>
                <li>
                    <hr class="dropdown-divider my-1">
                </li>
                <li>
                    <a href="{{ route('production.mes.dashboard', ['order_id' => $order->id]) }}" class="dropdown-item py-1.5 fs-12">
                        <i class="feather-monitor me-2 text-primary fs-12"></i>Log on Shop Floor (MES)
                    </a>
                </li>
                <li>
                    <a href="javascript:void(0)" class="dropdown-item py-1.5 fs-12" data-bs-toggle="modal"
                        data-bs-target="#issueModal">
                        <i class="feather-log-in me-2 text-info fs-12"></i>{{ __('production.issue_materials') }}
                    </a>
                </li>
                <li>
                    <a href="javascript:void(0)" class="dropdown-item py-1.5 fs-12" data-bs-toggle="modal"
                        data-bs-target="#returnModal">
                        <i class="feather-log-out me-2 text-secondary fs-12"></i>{{ __('production.return_materials') }}
                    </a>
                </li>
                <li>
                    <a href="javascript:void(0)" class="dropdown-item py-1.5 fs-12" data-bs-toggle="modal"
                        data-bs-target="#receiptModal">
                        <i class="feather-download me-2 text-warning fs-12"></i>{{ __('production.receive_fg') }}
                    </a>
                </li>
                {{-- QU-05: no "Log Scrap / Rework" here — faulty units are decided on their NCR (order page "NCRs: N") --}}
                <li>
                    <hr class="dropdown-divider my-1">
                </li>
                <li>
                    <form method="POST" action="{{ route('production.orders.cancel', $order->id) }}"
                        onsubmit="return confirm('{{ __('production.confirm_cancel_order') }}');">
                        @csrf
                        <button type="submit" class="dropdown-item text-danger py-1.5 fs-12">
                            <i class="feather-slash me-2 text-danger fs-12"></i>{{ __('production.cancel_order') }}
                        </button>
                    </form>
                </li>
            </x-ui.action-dropdown>
        @endif

        @if($order->isCompleted())
            @php $pendingFg = $order->pendingFgQuantity(); @endphp
            @if($pendingFg > 0)
                {{-- PX-19: the order auto-completes with its last operation; finished goods are received afterwards --}}
                <button type="button" class="btn btn-sm btn-warning d-inline-flex align-items-center gap-1.5"
                    data-bs-toggle="modal" data-bs-target="#receiptModal">
                    <i class="feather-download"></i> {{ __('production.receive_fg') }} ({{ qty_format($pendingFg) }})
                </button>
            @endif
            {{-- Close & Archive Order Button --}}
            <form method="POST" action="{{ route('production.orders.close', $order->id) }}"
                onsubmit="return confirm('{{ __('production.confirm_close_order') }}');" class="d-inline-flex align-items-center gap-2">
                @csrf
                @if($pendingFg > 0 || $order->receivedFgQuantity() <= 0)
                    <input type="text" name="no_fg_reason" class="form-control form-control-sm" style="width:220px"
                        placeholder="Reason, only if closing without finished goods">
                @endif
                <button type="submit" class="btn btn-sm btn-secondary d-inline-flex align-items-center gap-1.5">
                    <i class="feather-archive"></i> {{ __('production.close_archive_order') }}
                </button>
            </form>
        @endif
    </div>
@endsection

@section('content')

    @include('modules.production.partials.unused-material-warning', ['order' => $order])

    {{-- ── Workflow Next Step Guidance Component (Placed outside panel, matching mockup) ── --}}
    <x-ui.workflow-guide :title="__('production.whats_next')">
        @if($order->isDraft())
            {{-- UR-11 / UR-12: the order stays a draft until the first material request is sent --}}
            {{ __('production.draft_next_step') }} <a href="?tab=vtab-procurement"
                class="fw-bold text-primary text-decoration-underline">{{ __('production.material_requisitions') }}</a> tab ("{{ __('production.request_materials_btn') }}").
        @elseif($order->isLocked())
            {{ __('production.requisition_sent_store_notice') }} <a href="?tab=vtab-reservations"
                class="fw-bold text-primary text-decoration-underline">{{ __('production.material_status') }}</a>. {{ __('production.once_items_issued_click_release') }} <span class="badge bg-soft-success text-success border border-success-subtle fw-semibold">{{ __('production.release_and_plan') }}</span>.
        @elseif($order->isReleased())
            @php
                $existingSchedule = $order->schedules->whereNotIn('status', ['cancelled'])->first();
                $hasOperator = $order->operations->contains(function ($op) {
                    return !is_null($op->operator_id) || ($op->operatorAssignments && $op->operatorAssignments->isNotEmpty());
                });
            @endphp
            @if($hasOperator)
                {{ __('production.operators_assigned_operations_notice') }} <a
                    href="{{ route('production.mes.operator.dashboard') }}"
                    class="fw-bold text-primary text-decoration-underline">{{ __('production.mes_operator_console') }}</a>.
            @elseif($existingSchedule)
                {{ __('production.the_schedule') }} <a href="{{ route('production.schedules.show', $existingSchedule->id) }}"
                    class="fw-bold text-primary text-decoration-underline">[{{ $existingSchedule->schedule_number }}]</a> {{ __('production.schedule_generated_notice') }} <a href="?tab=vtab-operations"
                    class="fw-bold text-primary text-decoration-underline">{{ __('production.operations_routing_tab') }}</a> {{ __('production.to_begin_execution') }}
            @else
                {{ __('production.order_released_notice') }} <a href="javascript:void(0)" class="fw-bold text-primary text-decoration-underline"
                    data-bs-toggle="modal" data-bs-target="#scheduleModal">{{ __('production.generate_schedule') }}</a> {{ __('production.to_plan_work_centers') }}
            @endif
        @elseif($order->isInProgress())
            {{ __('production.production_active_shopfloor_notice') }} <a href="?tab=vtab-wip"
                class="fw-bold text-primary text-decoration-underline">{{ __('production.wip_tracking') }}</a> {{ __('production.or') }} <a
                href="{{ route('production.mes.dashboard') }}" class="fw-bold text-primary text-decoration-underline">{{ __('production.shop_floor_mes') }}</a>. {{ __('production.once_fg_ready_log_output') }}
        @elseif($order->isCompleted())
            {{ __('production.order_completed_review_costs') }} <a href="?tab=vtab-cost"
                class="fw-bold text-primary text-decoration-underline">{{ __('production.cost_analysis') }}</a> {{ __('production.close_order_when_ready') }}
        @else
            {{ __('production.order_status') }}: {{ ucfirst($order->status) }}
        @endif
    </x-ui.workflow-guide>

    @if($order->status === \App\Domains\Production\Models\ProductionOrder::STATUS_STOPPED || $order->needs_recreation)
        <div class="alert alert-soft-danger border border-danger fs-12 mb-3" role="alert">
            <i class="feather-octagon me-1"></i>
            <strong>Order Stopped — Needs Recreation:</strong>
            {{ $order->stopped_reason ?: 'Production order stopped due to scrapped/trashed units and must be recreated from scratch.' }}
        </div>
    @endif

    @php
        $qcPlanUpgrades = array_values(array_filter(
            app(\App\Domains\Production\Services\OrderOperationQualityService::class)->planUpgradesForOrder($order->id, $order->tenant_id),
            fn ($u) => $u['status'] !== 'draft'
        ));
    @endphp
    @if(!empty($qcPlanUpgrades))
        <div class="alert alert-soft-info border border-info fs-12 mb-3" role="alert">
            <div class="fw-bold mb-1"><i class="feather-git-branch me-1"></i>QC Plan Version Override Notice</div>
            @foreach($qcPlanUpgrades as $up)
                <div>
                    Op #{{ $up['operation_number'] }} ({{ $up['operation_name'] }}) · Inspection
                    <a href="{{ route('production.inspections.show', $up['inspection_id']) }}" class="fw-semibold font-monospace text-primary">{{ $up['inspection_number'] }}</a>
                    @if($up['batch_id'])(Batch #{{ $up['batch_id'] }})@endif
                    used <strong>{{ $up['used_plan']->name }} v{{ $up['used_plan']->version }}</strong>
                    instead of routing/order snapshot <strong>v{{ $up['original_plan']->version }}</strong>.
                </div>
            @endforeach
        </div>
    @endif

    @php
        $latestSlip = $order->requisitionSlips->last();
        $slipStatusLower = strtolower($latestSlip?->status ?? '');
        $isPartiallyIssued = in_array($slipStatusLower, ['partially issued', 'partial']);
    @endphp

    @if($isPartiallyIssued)
        <div class="alert alert-warning border border-warning shadow-sm mb-3 d-flex align-items-center justify-content-between gap-3 rounded-3 p-3"
            role="alert">
            <div class="d-flex align-items-center gap-2">
                <i class="feather-alert-circle fs-18 text-warning-emphasis"></i>
                <div>
                    <strong class="text-warning-emphasis">{{ __('production.store_material_partially_issued') }}:</strong>
                    <span class="fs-13 text-dark">{{ __('production.raw_materials_partially_issued_notice') }} <a href="?tab=vtab-procurement"
                            class="fw-bold text-dark text-decoration-underline">{{ __('production.procurement_requisitions') }}</a>.</span>
                </div>
            </div>
            <a href="?tab=vtab-procurement" class="btn btn-sm btn-warning text-dark fw-bold px-3 shadow-sm">
                {{ __('production.view_material_status') }}
            </a>
        </div>
    @endif

    <div class="erp-single-panel bg-white">

        {{-- ── Header Identity Row ──────────────────────────────────────────── --}}
        <div class="d-flex justify-content-between align-items-center mb-4 pb-3 border-bottom">
            <div class="d-flex align-items-center gap-2">
                <h4 class="fw-bold text-dark mb-0">{{ __('production.production_order') }} ({{ $order->order_number }})</h4>
                @php
                    $model = $order->effective_production_model ?? $order->production_model ?? 'pure_manufacturing';
                @endphp
                @if($model === 'subcontract_complete')
                    <span class="badge bg-soft-warning text-warning border border-warning-subtle ms-2"><i
                            class="feather-truck me-1"></i>{{ __('production.complete_subcontracting') }}</span>
                @elseif($model === 'subcontract_company_material')
                    <span class="badge bg-soft-primary text-primary border border-primary-subtle ms-2"><i
                            class="feather-package me-1"></i>{{ __('production.company_material_subcontracting') }}</span>
                @elseif($model === 'hybrid')
                    <span class="badge bg-soft-success text-success border border-success-subtle ms-2"><i
                            class="feather-cpu me-1"></i>{{ __('production.hybrid_manufacturing_subcontracting') }}</span>
                @else
                    <span class="badge bg-soft-info text-info border border-info-subtle ms-2"><i
                            class="feather-settings me-1"></i>{{ __('production.pure_manufacturing') }}</span>
                @endif
            </div>
            <div>
                @if($order->isDraft())
                    <span class="erp-badge-draft">{{ __('production.draft') }}</span>
                @elseif($order->isLocked())
                    <span class="badge bg-soft-warning text-dark" title="{{ __('production.locked_order_note') }}"><i class="feather-lock me-1"></i>{{ __('production.locked') }}</span>
                @elseif($order->isReleased())
                    <span class="erp-badge-pending">{{ __('production.released') }}</span>
                @elseif($order->isInProgress())
                    <span class="badge bg-soft-info text-info">{{ __('production.in_progress') }}</span>
                @elseif($order->isCompleted())
                    <span class="erp-badge-active">{{ __('production.completed') }}</span>
                @elseif($order->isClosed())
                    <span class="badge bg-soft-dark text-dark">{{ __('production.closed') }}</span>
                @elseif($order->isCancelled())
                    <span class="badge bg-soft-danger text-danger">{{ __('production.cancelled') }}</span>
                @endif
            </div>
        </div>

        {{-- ── Identity / KPI Grid ──────────────────────────────────────────── --}}
        <div class="row g-4 mb-4">
            <div class="col-md-6 border-end">
                <div class="row erp-form-row mb-2">
                    <div class="col-md-4"><span
                            class="fw-semibold text-muted fs-13">{{ __('production.finished_product') }}:</span></div>
                    <div class="col-md-8"><span class="text-dark fw-bold fs-13">{{ $order->product->name }}
                            ({{ $order->product->sku }})</span></div>
                </div>
                <div class="row erp-form-row mb-2">
                    <div class="col-md-4"><span
                            class="fw-semibold text-muted fs-13">{{ __('production.bom_reference') }}:</span></div>
                    <div class="col-md-8">
                        <a href="{{ route('production.boms.show', $order->bom_id ?? 0) }}"
                            class="fw-bold text-primary fs-13">
                            {{ $order->bom->bom_number ?? 'N/A' }} (v{{ $order->bom->version ?? '—' }})
                        </a>
                    </div>
                </div>
                <div class="row erp-form-row mb-2">
                    <div class="col-md-4"><span
                            class="fw-semibold text-muted fs-13">{{ __('production.routing_reference') }}:</span></div>
                    <div class="col-md-8">
                        <a href="{{ route('production.routing.show', $order->routing_id ?? 0) }}"
                            class="fw-bold text-primary fs-13">
                            {{ $order->routing->routing_number ?? 'N/A' }} — {{ $order->routing->name ?? '' }}
                            (v{{ $order->routing->version ?? '—' }})
                        </a>
                    </div>
                </div>
                <div class="row erp-form-row mb-2">
                    <div class="col-md-4"><span
                            class="fw-semibold text-muted fs-13">{{ __('production.source_plan') }}:</span></div>
                    <div class="col-md-8">
                        @if($order->plan)
                            <a href="{{ route('production.plans.show', $order->production_plan_id) }}"
                                class="fw-bold text-primary fs-13">
                                {{ $order->plan->plan_number }}
                            </a>
                        @else
                            <span class="text-dark fw-bold fs-13">{{ __('production.direct_order_no_plan') }}</span>
                        @endif
                    </div>
                </div>
                @if($order->orderRequests->isNotEmpty())
                    <div class="row erp-form-row mb-2">
                        <div class="col-md-4"><span class="fw-semibold text-muted fs-13">MO Request:</span></div>
                        <div class="col-md-8 d-flex flex-wrap gap-1">
                            @foreach($order->orderRequests as $moReq)
                                <button type="button"
                                    class="badge bg-soft-primary text-primary border border-primary-subtle font-monospace fs-12"
                                    onclick="openMoRequestModal({{ $moReq->id }})">
                                    <i class="feather-eye me-1"></i>REQ-{{ str_pad($moReq->id, 5, '0', STR_PAD_LEFT) }}
                                </button>
                            @endforeach
                        </div>
                    </div>
                @endif
                @if($order->project)
                    <div class="row erp-form-row mb-2">
                        <div class="col-md-4">
                            <span class="fw-semibold text-muted fs-13">{{ __('projects.project_context') ?: 'Project Context' }}:</span>
                        </div>
                        <div class="col-md-8">
                            <div class="d-flex flex-wrap align-items-center gap-1.5">
                                <a href="{{ route('projects.show', $order->project->project_code) }}"
                                    class="badge bg-soft-primary text-primary border border-primary-subtle text-decoration-none" target="_blank">
                                    <i class="feather-folder me-1"></i>{{ $order->project->project_code }} — {{ $order->project->name }}
                                </a>
                                @if($order->projectMilestone)
                                    <span class="badge bg-soft-secondary text-secondary border border-secondary-subtle">
                                        <i class="feather-flag me-1"></i>{{ $order->projectMilestone->name }}
                                    </span>
                                @endif
                                @if($order->projectTask)
                                    <a href="{{ route('projects.tasks.show', [$order->project, $order->projectTask]) }}"
                                        class="badge bg-soft-info text-info border border-info-subtle text-decoration-none" target="_blank">
                                        <i class="feather-check-square me-1"></i>{{ $order->projectTask->task_code }} — {{ $order->projectTask->title }}
                                    </a>
                                @endif
                            </div>
                        </div>
                    </div>
                @endif
            </div>
            <div class="col-md-6">
                <div class="row erp-form-row mb-2">
                    <div class="col-md-4"><span
                            class="fw-semibold text-muted fs-13">{{ __('production.quantity_ordered') }}:</span></div>
                    <div class="col-md-8"><span
                            class="text-dark fw-bold fs-13">{{ number_format($order->quantity_ordered, 2) }} units</span>
                    </div>
                </div>
                <div class="row erp-form-row mb-2">
                    <div class="col-md-4"><span
                            class="fw-semibold text-muted fs-13">{{ __('production.quantity_produced') }}:</span></div>
                    <div class="col-md-8">
                        @php $progressPct = $order->quantity_ordered > 0 ? min(100.0, ($order->quantity_produced / $order->quantity_ordered) * 100) : 0.0; @endphp
                        <span class="text-success fw-bold fs-13">{{ number_format($order->quantity_produced, 2) }}
                            units</span>
                        <div class="progress mt-1" style="height:5px;">
                            <div class="progress-bar bg-success" style="width:{{ $progressPct }}%;"></div>
                        </div>
                        <div class="text-muted fs-11 mt-1">{{ round($progressPct, 1) }}% {{ __('production.completed') }}
                        </div>
                    </div>
                </div>
                <div class="row erp-form-row mb-2">
                    <div class="col-md-4"><span
                            class="fw-semibold text-muted fs-13">{{ __('production.scheduled_dates') }}:</span></div>
                    <div class="col-md-8"><span class="text-dark fw-bold fs-13">{{ $order->start_date->format('Y-m-d') }} →
                            {{ $order->end_date->format('Y-m-d') }}</span></div>
                </div>
                <div class="row erp-form-row mb-2">
                    <div class="col-md-4"><span
                            class="fw-semibold text-muted fs-13">{{ __('production.created_by') }}:</span></div>
                    <div class="col-md-8"><span class="text-dark fw-bold fs-13">{{ $order->creator->name ?? 'System' }} at
                            {{ $order->created_at->format('Y-m-d H:i') }}</span></div>
                </div>
            </div>
        </div>

        {{-- ── 2-Column Vertical Tabs Layout ────────────────────────────────── --}}
        @php
            $activeTab = request('tab', request('active_tab', 'vtab-overview'));
            if (request()->has('adjustments_page') && !request()->has('tab')) {
                $activeTab = 'vtab-cost-adjustments';
            }

            $verticalTabs = [
                // ── Mandatory Execution Tabs (Top Priority) ──────────────────────────
                ['is_header' => true, 'header' => __('production.mandatory_execution')],
                ['id' => 'vtab-overview', 'label' => __('production.overview'), 'active' => $activeTab === 'vtab-overview', 'icon' => 'feather-activity'],
                ['id' => 'vtab-readiness', 'label' => __('production.production_readiness'), 'active' => $activeTab === 'vtab-readiness', 'icon' => 'feather-check-circle'],
                ['id' => 'vtab-operations', 'label' => __('production.operations_routing'), 'active' => $activeTab === 'vtab-operations', 'icon' => 'feather-cpu'],
                ['id' => 'vtab-progress', 'label' => __('production.progress_logs'), 'active' => $activeTab === 'vtab-progress', 'icon' => 'feather-clock'],
                ['id' => 'vtab-wip', 'label' => __('production.wip_tracking'), 'active' => $activeTab === 'vtab-wip', 'icon' => 'feather-layers'],

                // ── Materials & Warehouse ──────────────────────────────────────────
                ['is_header' => true, 'header' => __('production.materials_and_warehouse')],
                ['id' => 'vtab-component-plan', 'label' => __('production.component_plan'), 'active' => $activeTab === 'vtab-component-plan', 'icon' => 'feather-grid'],
                ['id' => 'vtab-reservations', 'label' => __('production.material_status'), 'active' => $activeTab === 'vtab-reservations', 'icon' => 'feather-archive'],
                ['id' => 'vtab-issues', 'label' => __('production.issued_materials'), 'active' => $activeTab === 'vtab-issues', 'icon' => 'feather-arrow-up-right'],
                ['id' => 'vtab-procurement', 'label' => __('production.material_requisitions'), 'active' => $activeTab === 'vtab-procurement', 'icon' => 'feather-shopping-cart'],
            ];

            if ($order->production_mode === 'batch') {
                $verticalTabs[] = ['id' => 'vtab-batches', 'label' => __('production.production_batches'), 'active' => $activeTab === 'vtab-batches', 'icon' => 'feather-box'];
            } elseif ($order->production_mode === 'serial') {
                $verticalTabs[] = ['id' => 'vtab-serials', 'label' => __('production.serial_numbers'), 'active' => $activeTab === 'vtab-serials', 'icon' => 'feather-hash'];
            } elseif ($order->production_mode === 'batch_and_serial') {
                $verticalTabs[] = ['id' => 'vtab-batches', 'label' => __('production.batches_and_serials'), 'active' => $activeTab === 'vtab-batches', 'icon' => 'feather-box'];
            }

            // ── Quality & Subcontracting ───────────────────────────────────────
            $verticalTabs[] = ['is_header' => true, 'header' => __('production.quality_and_subcontracting')];
            $verticalTabs[] = ['id' => 'vtab-scrap', 'label' => __('production.scrap_rework'), 'active' => $activeTab === 'vtab-scrap', 'icon' => 'feather-alert-triangle'];

            if ($order->operations->contains('is_external', true)) {
                $verticalTabs[] = ['id' => 'vtab-subcontract', 'label' => __('production.subcontracting_vendor_wip'), 'active' => $activeTab === 'vtab-subcontract', 'icon' => 'feather-truck'];
            }

            // ── Advanced Information & Analytics ──────────────────────────────
            $verticalTabs = array_merge($verticalTabs, [
                ['is_header' => true, 'header' => __('production.advanced_analytics_audit')],
                ['id' => 'vtab-variance', 'label' => __('production.routing_variance'), 'active' => $activeTab === 'vtab-variance', 'icon' => 'feather-bar-chart-2'],
                ['id' => 'vtab-risk', 'label' => __('production.planning_risk_analysis'), 'active' => $activeTab === 'vtab-risk', 'icon' => 'feather-alert-circle'],
                ['id' => 'vtab-cost', 'label' => __('production.cost_analysis'), 'active' => $activeTab === 'vtab-cost', 'icon' => 'feather-pie-chart'],
                ['id' => 'vtab-cost-adjustments', 'label' => __('production.cost_adjustments'), 'active' => $activeTab === 'vtab-cost-adjustments', 'icon' => 'feather-dollar-sign'],
                ['id' => 'vtab-audit', 'label' => __('production.audit_trail_events'), 'active' => $activeTab === 'vtab-audit', 'icon' => 'feather-file-text'],
            ]);
        @endphp

        <div class="row mt-4">
            {{-- Left Vertical Navigation Sidebar Column (Desktop & Tablet) --}}
            <div class="col-md-3 col-lg-2 border-end pe-md-3 mb-4 mb-md-0 production-sidebar-sticky d-none d-md-block">
                <x-ui.vertical-tabs id="productionOrderVerticalTabs" :tabs="$verticalTabs" />
            </div>

            {{-- Right Content Area Column --}}
            <div class="col-md-9 col-lg-10 ps-md-2 production-main-content-scroll">

                {{-- Top Horizontal Navigation Bar (Mobile Screens Only) --}}
                <div class="d-block d-md-none mb-3 mobile-tabs-wrapper p-2 rounded border">
                    <x-ui.horizontal-tabs id="mobileProductionOrderTabs" :tabs="$verticalTabs" />
                </div>
                <div class="tab-content production-order-tab-content p-2" id="productionOrderVerticalTabsContent">

                    {{-- Tab 1: Overview --}}
                    <div class="tab-pane fade {{ $activeTab === 'vtab-overview' ? 'show active' : '' }}" id="vtab-overview"
                        role="tabpanel" aria-labelledby="vtab-overview-tab">
                        <div class="row g-4">
                            <div class="col-md-8">
                                <h5 class="fw-bold text-dark mb-3">{{ __('production.remarks_notes') }}</h5>
                                <p class="text-dark fs-13">{{ $order->description ?? __('production.no_remarks_logged') }}
                                </p>

                                <h6 class="fw-bold text-muted text-uppercase fs-11 mb-3 mt-4">
                                    {{ __('production.actual_execution_timeline') }}
                                </h6>
                                <div class="row g-3">
                                    <div class="col-6">
                                        <div class="bg-light p-3 rounded">
                                            <div class="text-muted fs-11 text-uppercase mb-1">
                                                {{ __('production.scheduled_window') }}
                                            </div>
                                            <div class="text-dark fw-bold fs-14">
                                                {{ $order->start_date->format('Y-m-d') }} →
                                                {{ $order->end_date->format('Y-m-d') }}
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-6">
                                        <div class="bg-light p-3 rounded">
                                            <div class="text-muted fs-11 text-uppercase mb-1">
                                                {{ __('production.actual_execution_dates') }}
                                            </div>
                                            <div class="text-dark fw-bold fs-14">
                                                {{ $order->actual_start_date ? $order->actual_start_date->format('Y-m-d H:i') : '—' }}
                                                →
                                                {{ $order->actual_end_date ? $order->actual_end_date->format('Y-m-d H:i') : '—' }}
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <h6 class="fw-bold text-muted text-uppercase fs-11 mb-3 mt-4">
                                    {{ __('production.production_schedules') ?? 'Production Schedules' }}
                                </h6>
                                @if($order->schedules && $order->schedules->isNotEmpty())
                                    <x-ui.table :bordered="true" :hoverable="true" class="fs-12 text-dark">
                                        <thead>
                                            <tr>
                                                <th>Schedule #</th>
                                                <th>Type</th>
                                                <th>Status</th>
                                                <th>Scheduled At</th>
                                                <th>Actions</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach($order->schedules as $schedule)
                                                <tr>
                                                    <td class="fw-bold font-monospace">{{ $schedule->schedule_number }}</td>
                                                    <td>{{ ucfirst($schedule->scheduling_type) }}</td>
                                                    <td>
                                                        <span
                                                            class="badge bg-soft-{{ $schedule->status === 'released' ? 'success' : ($schedule->status === 'cancelled' ? 'danger' : 'secondary') }} text-{{ $schedule->status === 'released' ? 'success' : ($schedule->status === 'cancelled' ? 'danger' : 'secondary') }}">
                                                            {{ ucfirst($schedule->status) }}
                                                        </span>
                                                    </td>
                                                    <td>{{ $schedule->scheduled_at ? $schedule->scheduled_at->format('Y-m-d H:i') : '—' }}
                                                    </td>
                                                    <td>
                                                        <x-ui.action-dropdown :viewUrl="route('production.schedules.show', $schedule->id)" />
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </x-ui.table>
                                @else
                                    <div class="alert alert-warning py-2 px-3 fs-12 mb-0">
                                        <i class="feather-alert-triangle me-1"></i> {{ __('production.no_schedule_generated_for_order_yet') }}
                                    </div>
                                @endif
                                </div>

                                <div class="col-md-4">
                                    <h5 class="fw-bold text-dark mb-3">{{ __('production.frozen_engineering_references') }}</h5>
                                    <div class="mb-3 pb-2 border-bottom">
                                        <div class="text-muted fs-11 text-uppercase mb-1">
                                            {{ __('production.bom_version_frozen') }}
                                        </div>
                                        <a href="{{ route('production.boms.show', $order->bom_id ?? 0) }}"
                                            class="fw-bold text-primary">
                                            {{ $order->bom->bom_number ?? __('production.bom_reference') }}
                                            (v{{ $order->bom->version ?? '1.0' }})
                                        </a>
                                        <div class="fs-12 text-muted mt-1">{{ $order->bom->bom_name ?? 'Default BOM' }}</div>
                                    </div>
                                    <div class="mb-3 pb-2 border-bottom">
                                        <div class="text-muted fs-11 text-uppercase mb-1">
                                            {{ __('production.routing_version_frozen') }}
                                        </div>
                                        <a href="{{ route('production.routing.show', $order->routing_id ?? 0) }}"
                                            class="fw-bold text-primary">
                                            {{ $order->routing->routing_number ?? __('production.routing_reference') }}
                                        </a>
                                        <div class="fs-12 text-muted mt-1">{{ $order->routing->name ?? 'Default Routing' }}
                                            (v{{ $order->routing->version ?? '1.0' }})</div>
                                    </div>
                                    <div>
                                        <div class="text-muted fs-11 text-uppercase mb-1">{{ __('production.source_plan') }}
                                        </div>
                                        @if($order->plan)
                                            <a href="{{ route('production.plans.show', $order->production_plan_id) }}"
                                                class="fw-bold text-primary">
                                                {{ $order->plan->plan_number }}
                                            </a>
                                        @else
                                            <span class="text-dark fw-bold">{{ __('production.direct_order_no_plan') }}</span>
                                        @endif
                                    </div>
                                </div>
                            </div>
                        </div>

                        {{-- Tab: Production Readiness --}}
                        <div class="tab-pane fade {{ $activeTab === 'vtab-readiness' ? 'show active' : '' }}"
                            id="vtab-readiness" role="tabpanel" aria-labelledby="vtab-readiness-tab">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h5 class="fw-bold text-dark mb-0"><i
                                        class="feather-shield-check me-2 text-primary"></i>{{ __('production.production_readiness_analysis') }}</h5>
                                <div>
                                    @if(($readiness['overall_status'] ?? '') === 'READY')
                                        <span class="badge bg-success fs-13 px-3 py-2"><i
                                                class="feather-check-circle me-1"></i>{{ __('production.ready_for_production') }}</span>
                                    @elseif(($readiness['overall_status'] ?? '') === 'PARTIALLY_READY')
                                        <span class="badge bg-warning text-dark fs-13 px-3 py-2"><i
                                                class="feather-alert-circle me-1"></i>{{ __('production.partially_ready') }}</span>
                                    @elseif(($readiness['overall_status'] ?? '') === 'WAITING_PREDECESSOR')
                                        <span class="badge bg-info fs-13 px-3 py-2"><i
                                                class="feather-clock me-1"></i>{{ __('production.waiting_predecessor') }}</span>
                                    @else
                                        <span class="badge bg-danger fs-13 px-3 py-2"><i
                                                class="feather-x-circle me-1"></i>{{ __('production.blocked') }}</span>
                                    @endif
                                </div>
                            </div>

                            <div class="row g-3 mb-4">
                                <div class="col-md-3">
                                    <div class="card border border-success-subtle bg-soft-success p-3 text-center">
                                        <span class="text-success text-uppercase fs-11 fw-bold">{{ __('production.ready_operations') }}</span>
                                        <h3 class="fw-bold text-success mb-0 mt-1">
                                            {{ $readiness['ready_operations_count'] ?? 0 }}
                                        </h3>
                                    </div>
                                </div>
                                <div class="col-md-3">
                                    <div class="card border border-info-subtle bg-soft-info p-3 text-center">
                                        <span class="text-info text-uppercase fs-11 fw-bold">{{ __('production.sequential_waiting') }}</span>
                                        <h3 class="fw-bold text-info mb-0 mt-1">
                                            {{ $readiness['waiting_operations_count'] ?? 0 }}
                                        </h3>
                                    </div>
                                </div>
                                <div class="col-md-3">
                                    <div class="card border border-warning-subtle bg-soft-warning p-3 text-center">
                                        <span class="text-warning-emphasis text-uppercase fs-11 fw-bold">{{ __('production.partially_ready') }}</span>
                                        <h3 class="fw-bold text-warning-emphasis mb-0 mt-1">
                                            {{ $readiness['partial_operations_count'] ?? 0 }}
                                        </h3>
                                    </div>
                                </div>
                                <div class="col-md-3">
                                    <div class="card border border-danger-subtle bg-soft-danger p-3 text-center">
                                        <span class="text-danger text-uppercase fs-11 fw-bold">{{ __('production.blocked') }}</span>
                                        <h3 class="fw-bold text-danger mb-0 mt-1">
                                            {{ $readiness['blocked_operations_count'] ?? 0 }}
                                        </h3>
                                        <small class="text-muted fs-10">{{ __('production.actionable_blockers') }}: {{ $readiness['actionable_blockers_count'] ?? 0 }}</small>
                                    </div>
                                </div>
                            </div>

                            @if($order->isPreRelease())
                                <div class="alert alert-secondary border-secondary-subtle mb-4 fs-13"><i class="feather-info me-2"></i>{{ __('production.draft_readiness_note') }}</div>
                            @else
                            @if(!empty($readiness['actionable_blockers']))
                                <div class="alert alert-danger border-danger mb-4">
                                    <h6 class="fw-bold text-danger mb-2"><i class="feather-slash me-2"></i>{{ __('production.active_production_blockers') }} ({{ count($readiness['actionable_blockers']) }})</h6>
                                    <ul class="mb-0 ps-3 fs-13 text-dark">
                                        @foreach($readiness['actionable_blockers'] as $b)
                                            <li class="mb-1">
                                                <strong>Op #{{ $b['sequence'] ?? '—' }}:</strong>
                                                {{ $b['message'] ?? 'Blocker encountered' }}
                                                <span
                                                    class="badge bg-dark ms-1 fs-10">{{ ucfirst($b['dimension'] ?? 'general') }}</span>
                                            </li>
                                        @endforeach
                                    </ul>
                                </div>
                            @elseif(!empty($readiness['workflow_dependencies']))
                                <div class="alert alert-info border-info-subtle bg-soft-info mb-4">
                                    <h6 class="fw-bold text-info mb-1"><i class="feather-check-circle me-2"></i>{{ __('production.initial_operations_ready') }}</h6>
                                    <p class="fs-13 text-dark mb-0">
                                        {{ __('production.initial_operations_ready_desc') }}
                                    </p>
                                </div>
                            @endif
                            @endif

                            @if(!empty($readiness['warnings']))
                                <div class="alert alert-warning border-warning mb-4">
                                    <h6 class="fw-bold text-warning-emphasis mb-2"><i
                                            class="feather-alert-triangle me-2"></i>{{ __('production.readiness_warnings') }}
                                        ({{ count($readiness['warnings']) }})</h6>
                                    <ul class="mb-0 ps-3 fs-13 text-dark">
                                        @foreach($readiness['warnings'] as $w)
                                            <li class="mb-1">
                                                <strong>Op #{{ $w['sequence'] ?? '—' }}:</strong> {{ $w['message'] ?? 'Warning' }}
                                            </li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endif

                            <h6 class="fw-bold text-dark mb-3">{{ __('production.six_readiness_dimensions') }}</h6>
                            <div class="table-responsive">
                                <table class="table table-bordered align-middle fs-12">
                                    <thead class="table-light">
                                        <tr>
                                            <th style="width:5%">{{ __('production.seq') }}</th>
                                            <th style="width:20%">{{ __('production.operation') }}</th>
                                            <th style="width:12%">{{ __('production.material') }}</th>
                                            <th style="width:14%">{{ __('production.operation_flow') }}</th>
                                            <th style="width:16%">{{ __('production.resources') }}</th>
                                            <th style="width:12%">{{ __('production.subcontract') }}</th>
                                            <th style="width:12%">{{ __('production.quality') }}</th>
                                            <th style="width:13%">{{ __('production.batch_lot') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @php
                                            $formatDimStatus = function(?string $st) {
                                                return match($st) {
                                                    'READY' => __('production.ready'),
                                                    'BLOCKED' => __('production.blocked'),
                                                    'WAITING_PREDECESSOR' => __('production.waiting_predecessor'),
                                                    'PARTIALLY_READY' => __('production.partially_ready'),
                                                    'NOT_APPLICABLE', 'N/A' => __('production.not_applicable'),
                                                    default => $st ?? __('production.not_applicable'),
                                                };
                                            };
                                            // UR-01..UR-04: the four columns carry their own label + tone from the readiness service
                                            $toneClass = fn (?string $tone) => match($tone) {
                                                'success' => 'bg-soft-success text-success',
                                                'warning' => 'bg-soft-warning text-dark',
                                                'danger' => 'bg-soft-danger text-danger',
                                                'info' => 'bg-soft-info text-info',
                                                'primary' => 'bg-soft-primary text-primary',
                                                default => 'bg-soft-secondary text-muted',
                                            };
                                            $toneOfStatus = fn (?string $st) => match($st) {
                                                'READY' => 'success',
                                                'PARTIALLY_READY' => 'warning',
                                                'WAITING_PREDECESSOR' => 'info',
                                                default => 'danger',
                                            };
                                        @endphp
                                        @php
                                            $opEvalById = collect($readiness['operations'] ?? [])->keyBy('operation_id');
                                            $readinessTop = $opTree['top']->map(fn ($o) => $opEvalById->get($o->id))->filter()->values();
                                        @endphp
                                        @forelse($readinessTop as $opEval)
                                            @include('modules.production.orders.partials.readiness-row', ['opEval' => $opEval, 'depth' => 0])
                                        @empty
                                            <tr>
                                                <td colspan="8" class="text-center text-muted py-3">{{ __('production.no_operation_readiness_details') }}</td>
                                            </tr>
                                        @endforelse
                                    </tbody>
                                </table>
                            </div>
                        </div>



                        {{-- Tab 2.5: Subcontracting & Vendor WIP --}}
                        @if($order->operations->contains('is_external', true))
                            <div class="tab-pane fade {{ $activeTab === 'vtab-subcontract' ? 'show active' : '' }}"
                                id="vtab-subcontract" role="tabpanel" aria-labelledby="vtab-subcontract-tab">
                                @php
                                    $subcost = app(\App\Domains\Production\Services\ProductionCostService::class)->calculateSubcontractCost($order);
                                    $user = auth()->user();
                                    $accessService = app(\App\Services\Access\AccessService::class);
                                    $canPurchase = $user && ($accessService->allows($user, 'purchase.orders.view') || $accessService->allows($user, 'purchase.requisitions.view'));
                                    $canQuality = $user && $accessService->allows($user, 'production.quality.view');
                                    $canInventory = $user && $accessService->allows($user, 'inventory.transfers.view');
                                    $matBalanceService = app(\App\Domains\Production\Services\SubcontractMaterialBalanceService::class);
                                @endphp

                                <div class="d-flex justify-content-between align-items-center mb-3">
                                    <div>
                                        <h5 class="fw-bold text-dark mb-1"><i
                                                class="feather-truck text-primary me-2"></i>{{ __('production.subcontracting_vendor_wip_execution') }}
                                        </h5>
                                        <span class="fs-12 text-muted">{{ __('production.subcontracting_execution_desc') }}</span>
                                    </div>
                                    <div class="d-flex gap-2">
                                        <x-ui.button href="{{ route('production.subcontract.delivery-challans.index') }}"
                                            variant="outline-info" icon="feather-truck me-1">
                                            {{ __('production.delivery_challans') }}
                                        </x-ui.button>
                                        @if($canPurchase && \Illuminate\Support\Facades\Route::has('purchase.orders.index'))
                                            <x-ui.button href="{{ route('purchase.orders.index') }}" variant="outline-primary"
                                                icon="feather-shopping-cart me-1">
                                                {{ __('production.purchase_orders') }}
                                            </x-ui.button>
                                        @endif
                                        @if($canQuality && \Illuminate\Support\Facades\Route::has('production.quality.rework.index'))
                                            <x-ui.button href="{{ route('production.quality.rework.index') }}" variant="outline-warning"
                                                icon="feather-shield me-1">
                                                {{ __('production.quality_rework') }}
                                            </x-ui.button>
                                        @endif
                                    </div>
                                </div>

                                {{-- Top Summary Cards --}}
                                <div class="row g-3 mb-4">
                                    <div class="col-12 col-sm-6 col-xl-3">
                                        <div class="card shadow-sm border p-3 bg-light h-100">
                                            <span class="fs-11 text-uppercase text-muted fw-bold">{{ __('production.subcontract_model') }}</span>
                                            <div class="fs-14 fw-bold text-dark mt-1">
                                                {{ str_replace('_', ' ', ucfirst($order->effective_production_model ?? $order->production_model ?? 'subcontract')) }}
                                            </div>
                                            <small
                                                class="text-muted fs-11 mt-1">{{ __('production.outsourced_steps_count', ['count' => $order->operations->where('is_external', true)->count()]) }}</small>
                                        </div>
                                    </div>
                                    <div class="col-12 col-sm-6 col-xl-3">
                                        <div class="card shadow-sm border p-3 bg-soft-primary h-100">
                                            <span class="fs-11 text-uppercase text-primary fw-bold">{{ __('production.authoritative_cost') }}</span>
                                            <div class="fs-18 fw-bold text-primary mt-1">
                                                {{ format_currency($subcost['authoritative'] ?? 0) }}
                                            </div>
                                            <small class="text-muted fs-11 mt-1">{{ __('production.lifecycle') }}:
                                                {{ ($subcost['actual'] ?? 0) > 0 ? __('production.actual_vendor_bill') : (($subcost['committed'] ?? 0) > 0 ? __('production.po_committed') : __('production.routing_estimate')) }}</small>
                                        </div>
                                    </div>
                                    <div class="col-12 col-sm-6 col-xl-3">
                                        <div class="card shadow-sm border p-3 bg-light h-100">
                                            <span class="fs-11 text-uppercase text-muted fw-bold">{{ __('production.cost_breakdown') }}</span>
                                            <div class="fs-12 text-dark mt-1">
                                                <div>{{ __('production.estimate') }}: <strong>{{ format_currency($subcost['estimated'] ?? 0) }}</strong>
                                                </div>
                                                <div>{{ __('production.committed') }}: <strong>{{ format_currency($subcost['committed'] ?? 0) }}</strong>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-12 col-sm-6 col-xl-3">
                                        <div class="card shadow-sm border p-3 bg-soft-warning h-100">
                                            <span class="fs-11 text-uppercase text-warning fw-bold">{{ __('production.vendor_wip_status') }}</span>
                                            @php
                                                // H-06: units still with vendors = sent on dispatch slips − received back (all outsourced operations)
                                                $vendorWipUnits = (float) \App\Domains\Production\Models\DeliveryChallan::where('production_order_id', $order->id)
                                                    ->whereIn('status', \App\Domains\Production\Models\DeliveryChallan::AT_VENDOR_STATUSES)
                                                    ->get()->sum(fn ($c) => $c->unitsAtVendor());
                                            @endphp
                                            <div class="fs-18 fw-bold text-dark mt-1">{{ number_format($vendorWipUnits, 2) }} <small
                                                    class="fs-12 text-muted">{{ __('production.units_at_vendor') }}</small></div>
                                        </div>
                                    </div>
                                </div>

                                {{-- Outsourced Operations Table --}}
                                <div class="card border shadow-sm mb-4">
                                    <div class="card-header bg-light py-2 d-flex justify-content-between align-items-center">
                                        <h6 class="fw-bold text-dark mb-0"><i class="feather-list me-1 text-primary"></i>{{ __('production.outsourced_operations_vendor_status') }}</h6>
                                        <span
                                            class="badge bg-soft-secondary text-secondary fs-11">{{ $order->operations->where('is_external', true)->count() }}
                                            {{ __('production.operations_count_suffix') }}</span>
                                    </div>
                                    <div class="table-responsive">
                                        <x-ui.odoo-form-ui type="table" class="table table-sm align-middle mb-0 fs-12 table-hover text-nowrap" style="min-width: 1050px;">
                                            <thead class="bg-light text-uppercase fs-11 text-muted text-nowrap">
                                                <tr>
                                                    <th>{{ __('production.op_hash') }}</th>
                                                    <th>{{ __('production.operation') }}</th>
                                                    <th>{{ __('production.vendor_supply_type') }}</th>
                                                    <th>Dispatch · processing · receipt</th>
                                                    <th>PR / PO</th>
                                                    <th>Dispatch slip / receipt</th>
                                                    <th>{{ __('production.timing_planned_actual') }}</th>
                                                    <th>{{ __('production.quantity_qc_status') }}</th>
                                                    <th>{{ __('production.subcontract_cost') }}</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @php
                                                    $extOpsList = $order->operations->where('is_external', true);
                                                    $extOpIds = $extOpsList->pluck('id')->all();
                                                    $extReceiptsByOp = empty($extOpIds)
                                                        ? collect()
                                                        : \App\Domains\Production\Models\ProductionSubcontractReceipt::whereIn('production_order_operation_id', $extOpIds)
                                                            ->get()
                                                            ->groupBy('production_order_operation_id');
                                                    $allExtReceiptIds = $extReceiptsByOp->flatten(1)->pluck('id')->all();
                                                    $billedCostByReceipt = empty($allExtReceiptIds)
                                                        ? collect()
                                                        : \Illuminate\Support\Facades\DB::table('vendor_bills')
                                                            ->join('goods_receipt_notes', 'goods_receipt_notes.id', '=', 'vendor_bills.goods_receipt_note_id')
                                                            ->where('goods_receipt_notes.source_type', 'subcontract_receipt')
                                                            ->whereIn('goods_receipt_notes.source_id', $allExtReceiptIds)
                                                            ->whereRaw("LOWER(COALESCE(vendor_bills.status, '')) != 'cancelled'")
                                                            ->groupBy('goods_receipt_notes.source_id')
                                                            ->selectRaw('goods_receipt_notes.source_id, SUM(vendor_bills.subtotal) as billed_total')
                                                            ->pluck('billed_total', 'goods_receipt_notes.source_id');
                                                    $scDates = app(\App\Domains\Production\Services\SubcontractDates::class);
                                                @endphp
                                                @forelse($extOpsList as $extOp)
                                                    @php
                                                        // SF-5 / SF-6: job-work cost = vendor bills made from this operation's receipt GRNs (written against its PO)
                                                        $opReceipts = $extReceiptsByOp->get($extOp->id, collect());
                                                        $billedCost = (float) $opReceipts->sum(fn ($r) => (float) ($billedCostByReceipt->get($r->id) ?? 0.0));

                                                        // H-06: quantities from the dispatch slips and receipts of this operation
                                                        $scBalance = $matBalanceService->getMaterialBalance($order->tenant_id, $order->id, $extOp->id);
                                                        $sentQty = $scBalance['units_sent'];
                                                        $atVendorQty = $scBalance['units_at_vendor'];
                                                        $receivedQty = $extOp->quantity_produced ?? 0;
                                                        $rejectedQty = $extOp->quantity_rejected ?? 0;
                                                        $scrappedQty = $extOp->quantity_scrapped ?? 0;
                                                        $qcPending = (float) $opReceipts
                                                            ->where('status', 'qc_pending')
                                                            ->sum(fn ($r) => max(0, $r->received_qty - $r->scrapped_qty - $r->rejected_qty - $r->accepted_qty));

                                                        // H-02 / N-18: dates from the operation's scheduled start (one rule, SubcontractDates)
                                                        $plannedDispatch = $scDates->leavesPlant($extOp)->format('d/m/Y');
                                                        $actualDispatch = $extOp->actual_start_time ? $extOp->actual_start_time->format('d/m/Y H:i') : '—';
                                                        $expectedReturn = $scDates->expectedReturnDate($extOp)->format('d/m/Y');
                                                        $actualReturn = $extOp->actual_end_time ? $extOp->actual_end_time->format('d/m/Y H:i') : '—';
                                                    @endphp
                                                    <tr>
                                                        <td class="fw-bold font-monospace align-top">{{ $extOp->operation_number }}</td>
                                                        <td class="align-top">
                                                            <div class="fw-bold text-dark">{{ $extOp->name }}</div>
                                                            <span
                                                                class="badge bg-soft-secondary text-secondary fs-10 mt-1">{{ ucfirst($extOp->status ?? 'ready') }}</span>
                                                        </td>
                                                        <td class="align-top">
                                                            <div class="fw-bold text-dark"><i
                                                                    class="feather-truck me-1 text-primary"></i>{{ $extOp->vendor->name ?? __('production.subcontractor') }}
                                                            </div>
                                                            {{-- SF-2: what goes to the vendor, from the BOM --}}
                                                            @if($extOp->isWipJobWork())
                                                                <span class="badge bg-soft-primary text-primary border border-primary-subtle fs-10 mt-1"><i class="feather-layers me-1"></i>{{ __('production.previous_op_wip') }}</span>
                                                            @endif
                                                            @if($extOp->bomMaterialRows()->isNotEmpty())
                                                                <span class="badge bg-soft-warning text-dark border border-warning-subtle fs-10 mt-1"><i class="feather-truck me-1"></i>Our materials</span>
                                                            @endif
                                                            @if($extOp->vendor_supplies_materials)
                                                                <span class="badge bg-soft-info text-info border border-info-subtle fs-10 mt-1"><i class="feather-package me-1"></i>Vendor uses own materials</span>
                                                            @endif
                                                        </td>
                                                        <td class="align-top font-monospace fs-11">
                                                            @php $fmtH = [\App\Domains\Production\Services\SubcontractDates::class, 'formatHours']; @endphp
                                                            <div>{{ $fmtH($extOp->vendor_dispatch_hours) }} · <strong>{{ $fmtH($extOp->vendor_processing_hours) }}</strong> · {{ $fmtH($extOp->vendor_receipt_hours) }}</div>
                                                            <div class="text-muted fs-10">total {{ $fmtH($extOp->vendorTotalHours()) }} (calendar)</div>
                                                        </td>
                                                        <td class="align-top">
                                                            {{-- SF-6: the operation's subcontract PR / PO; a dispatch slip is made only against the approved PO --}}
                                                            @php $scDoc = app(\App\Domains\Production\Services\SubcontractProcurementOrchestrator::class)->existingDocument($extOp, (int) $order->tenant_id); @endphp
                                                            @if($scDoc instanceof \App\Domains\Purchase\Models\PurchaseOrder)
                                                                @if($canPurchase && \Illuminate\Support\Facades\Route::has('purchase.orders.show'))
                                                                    <a href="{{ route('purchase.orders.show', $scDoc->id) }}" class="fw-bold text-primary font-monospace">{{ $scDoc->purchase_order_number }}</a>
                                                                @else
                                                                    <span class="fw-bold text-dark font-monospace">{{ $scDoc->purchase_order_number }}</span>
                                                                @endif
                                                                <div class="fs-10"><span class="badge {{ in_array(strtolower((string) $scDoc->status), ['draft', 'pending approval', 'pending_approval'], true) ? 'bg-soft-warning text-dark' : 'bg-soft-success text-success' }}">{{ $scDoc->status }}</span></div>
                                                                @if(in_array(strtolower((string) $scDoc->status), ['draft', 'pending approval', 'pending_approval'], true))
                                                                    <div class="fs-10 text-muted mt-1">type the price and approve it in Purchase</div>
                                                                @endif
                                                            @elseif($scDoc instanceof \App\Domains\Purchase\Models\PurchaseRequisition)
                                                                @if($canPurchase && \Illuminate\Support\Facades\Route::has('purchase.requisitions.show'))
                                                                    <a href="{{ route('purchase.requisitions.show', $scDoc->id) }}" class="fw-bold text-primary font-monospace">{{ $scDoc->requisition_number }}</a>
                                                                @else
                                                                    <span class="fw-bold text-dark font-monospace">{{ $scDoc->requisition_number }}</span>
                                                                @endif
                                                                <div class="fs-10"><span class="badge bg-soft-info text-info">PR · {{ $scDoc->status }}</span></div>
                                                                <div class="fs-10 text-muted mt-1">convert to a PO in Purchase</div>
                                                            @elseif(!in_array($extOp->status, ['completed', 'cancelled', 'skipped'], true) && !in_array($order->status, ['cancelled', 'completed', 'closed'], true))
                                                                <form action="{{ route('production.orders.generate-subcontract-pr', ['order' => $order->id, 'operation' => $extOp->id]) }}" method="POST" class="d-inline">
                                                                    @csrf
                                                                    <button type="submit" class="btn btn-xs btn-outline-primary py-0.5 px-1.5 shadow-sm"
                                                                        title="Raise the subcontract PR / PO for this operation (follows Production → Subcontract Settings)">
                                                                        <i class="feather-plus-circle me-1"></i>Raise PR / PO
                                                                    </button>
                                                                </form>
                                                            @else
                                                                <span class="text-muted fs-11">—</span>
                                                            @endif
                                                        </td>
                                                        <td class="align-top">
                                                            {{-- dispatch slip (only when something of ours goes, against the approved PO — SF-6) and the receipt page --}}
                                                            @if(!in_array($extOp->status, ['completed', 'cancelled', 'skipped'], true) && in_array($order->status, ['released', 'in_progress'], true))
                                                                <div class="d-flex flex-column gap-1">
                                                                    {{-- TT-01 / TT-03: only while something can be sent now --}}
                                                                    @if(app(\App\Domains\Production\Services\SubcontractMaterialBalanceService::class)->unitsSendableNow($extOp) > 0.0001)
                                                                        <a href="{{ route('production.subcontract.delivery-challans.create', ['production_order_id' => $order->id, 'operation_id' => $extOp->id]) }}" class="btn btn-xs btn-outline-primary py-0.5 px-1.5"><i class="feather-send me-1"></i>Dispatch slip</a>
                                                                    @endif
                                                                    <a href="{{ route('production.subcontract.receipts.create', ['operation_id' => $extOp->id]) }}" class="btn btn-xs btn-outline-success py-0.5 px-1.5"><i class="feather-download-cloud me-1"></i>Receive</a>
                                                                </div>
                                                            @else
                                                                <a href="{{ route('production.subcontract.receipts.create', ['operation_id' => $extOp->id]) }}" class="fs-11">Receipts</a>
                                                            @endif
                                                        </td>
                                                        <td class="align-top fs-11 font-monospace">
                                                            @php
                                                                $expectedReturnDate = $scDates->expectedReturnDate($extOp);
                                                                $isOverdue = $expectedReturnDate && $expectedReturnDate->isPast() && !in_array($extOp->status, ['completed', 'cancelled']);
                                                                $isDueToday = $expectedReturnDate && $expectedReturnDate->isToday() && !in_array($extOp->status, ['completed', 'cancelled']);
                                                            @endphp
                                                            <div>{{ __('production.disp_label') }}: {{ $plannedDispatch }} <small
                                                                    class="text-muted">({{ $actualDispatch }})</small></div>
                                                            <div>{{ __('production.ret_label') }}: {{ $expectedReturn }} <small
                                                                    class="text-muted">({{ $actualReturn }})</small></div>
                                                            @if($isOverdue)
                                                                <span class="badge bg-danger text-white fs-10 mt-1"
                                                                    title="Vendor return date exceeded expected lead time"><i
                                                                        class="feather-alert-circle me-1"></i>{{ __('production.overdue') }}</span>
                                                            @elseif($isDueToday)
                                                                <span class="badge bg-warning text-dark fs-10 mt-1"
                                                                    title="Vendor return expected today"><i
                                                                        class="feather-clock me-1"></i>{{ __('production.due_today') }}</span>
                                                            @elseif($extOp->status === 'completed')
                                                                <span class="badge bg-soft-success text-success fs-10 mt-1"><i
                                                                        class="feather-check-circle me-1"></i>{{ __('production.on_time') }}</span>
                                                            @endif
                                                        </td>
                                                        <td class="align-top fs-11">
                                                            <div>{{ __('production.req') }}: <strong>{{ number_format($order->quantity_ordered, 2) }}</strong>
                                                                | {{ __('production.rec') }}: <strong class="text-success">{{ number_format($receivedQty, 2) }}
                                                                    / {{ number_format($order->quantity_ordered, 2) }}</strong></div>
                                                            <div>{{ __('production.at_vendor_label') }}: <strong
                                                                    class="text-warning">{{ number_format($atVendorQty, 2) }}</strong> |
                                                                {{ __('production.qc_pend') }}: <strong
                                                                    class="text-info">{{ number_format($qcPending, 2) }}</strong></div>
                                                            @if($receivedQty > 0 && $receivedQty < $order->quantity_ordered)
                                                                <div
                                                                    class="badge bg-soft-warning text-warning-emphasis border border-warning fs-10 mt-1">
                                                                    {{ __('production.partial_receipt') }}:
                                                                    {{ number_format($receivedQty, 0) }}/{{ number_format($order->quantity_ordered, 0) }}
                                                                    {{ __('production.units') }}
                                                                </div>
                                                            @endif
                                                            @if($rejectedQty > 0 || $scrappedQty > 0)
                                                                <div class="text-danger fs-10 fw-bold mt-1">{{ __('production.accepted') }}:
                                                                    {{ number_format($receivedQty - $rejectedQty, 2) }} | {{ __('production.rej') }}:
                                                                    {{ number_format($rejectedQty, 2) }} | {{ __('production.scrap') }}:
                                                                    {{ number_format($scrappedQty, 2) }}
                                                                </div>
                                                            @endif
                                                        </td>
                                                        <td class="align-top font-monospace fw-bold text-end">
                                                            {{ format_currency($billedCost) }}
                                                            <div class="fs-10 text-muted fw-normal">billed by the vendor</div>
                                                        </td>
                                                    </tr>
                                                @empty
                                                    <tr>
                                                        <td colspan="9" class="text-center text-muted py-3">{{ __('production.no_outsourced_ops_defined') }}</td>
                                                    </tr>
                                                @endforelse
                                            </tbody>
                                        </x-ui.odoo-form-ui>
                                    </div>
                                </div>

                                {{-- Company Material Balance Section (For Company Supplied Materials) --}}
                                @php
                                    $hasCompanyMaterialOps = $order->operations->contains(function ($op) {
                                        return $op->is_external && $op->bomMaterialRows()->isNotEmpty(); // SF-2: our materials go to the vendor
                                    });
                                @endphp

                                @if($hasCompanyMaterialOps)
                                    <div class="card border shadow-sm mb-4">
                                        <div class="card-header bg-light py-2">
                                            <h6 class="fw-bold text-dark mb-0"><i class="feather-box me-1 text-warning"></i>{{ __('production.company_material_balance_subcontractor') }}</h6>
                                        </div>
                                        <div class="table-responsive">
                                            <x-ui.odoo-form-ui type="table" class="table table-sm align-middle mb-0 fs-12 text-nowrap" style="min-width: 850px;">
                                                <thead class="bg-light text-uppercase fs-11 text-muted text-nowrap">
                                                    <tr>
                                                        <th>{{ __('production.operation') }}</th>
                                                        <th>{{ __('production.material_item') }}</th>
                                                        <th class="text-end">{{ __('production.sent_to_vendor') }}</th>
                                                        <th class="text-end">{{ __('production.consumed') }}</th>
                                                        <th class="text-end">{{ __('production.returned_unused') }}</th>
                                                        <th class="text-end">{{ __('production.scrapped') }}</th>
                                                        <th class="text-end">{{ __('production.remaining_at_vendor') }}</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    @php
                                                        // TF-04: one row per material actually sent, per outsourced operation (from the dispatch slips)
                                                        $materialBalanceRows = $order->operations->where('is_external', true)->flatMap(function ($extOp) use ($matBalanceService, $order) {
                                                            return collect($matBalanceService->getMaterialBalance($order->tenant_id, $order->id, $extOp->id)['lines'])
                                                                ->where('item_type', 'material')
                                                                ->map(fn ($line) => $line + ['op' => $extOp]);
                                                        });
                                                    @endphp
                                                    @forelse($materialBalanceRows as $line)
                                                        <tr>
                                                            <td class="fw-bold text-dark">{{ $line['op']->operation_number }} — {{ $line['op']->name }}
                                                                <div class="fs-10 text-muted">{{ $line['op']->vendor?->name }}</div>
                                                            </td>
                                                            <td>{{ $line['name'] }} <span class="text-muted text-uppercase fs-10">{{ $line['uom'] }}</span></td>
                                                            <td class="text-end font-monospace">{{ number_format($line['sent'], 4) }}</td>
                                                            <td class="text-end font-monospace text-success">{{ number_format($line['consumed'], 4) }}</td>
                                                            <td class="text-end font-monospace text-info">{{ number_format($line['returned'], 4) }}</td>
                                                            <td class="text-end font-monospace text-danger">{{ number_format($line['scrapped'], 4) }}</td>
                                                            <td class="text-end font-monospace fw-bold text-warning">{{ number_format($line['at_vendor'] ?? 0, 4) }}</td>
                                                        </tr>
                                                    @empty
                                                        <tr>
                                                            <td colspan="7" class="text-center text-muted py-3">{{ __('production.no_company_material_records') }}</td>
                                                        </tr>
                                                    @endforelse
                                                </tbody>
                                            </x-ui.odoo-form-ui>
                                        </div>
                                    </div>
                                @endif
                            </div>
                        @endif

                        {{-- Tab 3: WIP Tracking --}}
                        <div class="tab-pane fade {{ $activeTab === 'vtab-wip' ? 'show active' : '' }}" id="vtab-wip"
                            role="tabpanel" aria-labelledby="vtab-wip-tab">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <div>
                                    <h5 class="fw-bold text-dark mb-1"><i class="feather-layers text-primary me-2"></i>
                                        {{ __('production.wip_tracking_status') }}
                                    </h5>
                                    <span class="fs-12 text-muted">{{ __('production.wip_tracking_subtitle') }}</span>
                                </div>
                            </div>

                            @if(isset($wipWorkCenterSummaries) && $wipWorkCenterSummaries->isNotEmpty())
                                {{-- Summary Metrics Cards --}}
                                <div class="row g-3 mb-4">
                                    <div class="col-md-3">
                                        <div class="card shadow-sm border-0 bg-light p-3">
                                            <span class="fs-11 text-uppercase text-muted fw-bold">{{ __('production.active_shop_floor_wip') }}</span>
                                            <div class="fs-20 fw-bold text-dark mt-1">
                                                {{ number_format($wipWorkCenterSummaries->sum('total_available'), 2) }} <small
                                                    class="fs-12 text-muted fw-normal">pcs</small>
                                            </div>
                                            <small class="text-muted fs-11 mt-1">In-process across
                                                {{ $wipWorkCenterSummaries->count() }} active
                                                {{ Str::plural('work center', $wipWorkCenterSummaries->count()) }}</small>
                                        </div>
                                    </div>
                                    <div class="col-md-3">
                                        <div class="card shadow-sm border-0 bg-soft-success p-3">
                                            <span class="fs-11 text-uppercase text-success fw-bold">{{ __('production.completed_output_ready') }}</span>
                                            <div class="fs-20 fw-bold text-success mt-1">
                                                {{ number_format($wipWorkCenterSummaries->sum('total_completed'), 2) }} <small
                                                    class="fs-12 text-success fw-normal">pcs</small>
                                            </div>
                                            <small class="text-success fs-11 mt-1">{{ __('production.final_stage_output_fg_ready') }}</small>
                                        </div>
                                    </div>
                                    <div class="col-md-3">
                                        <div class="card shadow-sm border-0 bg-light p-3">
                                            <span class="fs-11 text-uppercase text-muted fw-bold">{{ __('production.quality_scrapped_rejected') }}</span>
                                            <div class="fs-20 fw-bold text-danger mt-1">
                                                {{ number_format($wipWorkCenterSummaries->sum('total_rejected'), 2) }} <small
                                                    class="fs-11 text-muted">rej</small> /
                                                {{ number_format($wipWorkCenterSummaries->sum('total_scrap'), 2) }} <small
                                                    class="fs-11 text-muted">scrap</small>
                                            </div>
                                            <small class="text-muted fs-11 mt-1">{{ __('production.defects_logged_tracking_cards') }}</small>
                                        </div>
                                    </div>
                                    <div class="col-md-3">
                                        <div class="card shadow-sm border-0 bg-soft-primary p-3">
                                            <span class="fs-11 text-uppercase text-primary fw-bold">{{ __('production.total_accrued_wip_value') }}</span>
                                            <div class="fs-20 fw-bold text-primary mt-1">
                                                {{ format_currency($wipWorkCenterSummaries->sum('accrued_value')) }}
                                            </div>
                                            <small class="text-primary fs-11 mt-1">{{ __('production.accrued_cost_elements') }}</small>
                                        </div>
                                    </div>
                                </div>

                                {{-- Work Center Wise & Batch Wise Progress Tables --}}
                                <div class="mb-4">
                                    <h6 class="fw-bold text-dark mb-3"><i class="feather-grid me-2 text-primary"></i> {{ __('production.work_center_batch_progress') }}</h6>

                                    @foreach($wipWorkCenterSummaries as $s)
                                        @php
                                            $wcId = $s['work_center_id'];
                                            $tenantId = require_tenant_id();
                                            // Only call paginator for real work centers; null means unassigned WIPs
                                            $initialBatchesPaginator = $wcId !== null
                                                ? app(\App\Domains\Production\Services\ProductionWipService::class)
                                                    ->getPaginatedWorkCenterWips($tenantId, $order->id, $wcId, null, null, 5)
                                                : null;
                                        @endphp
                                        @if($wcId === null && $initialBatchesPaginator === null)
                                            @continue
                                        @endif
                                        <div class="card shadow-sm border mb-4">
                                            <div
                                                class="card-header bg-light d-flex justify-content-between align-items-center py-2 px-3">
                                                <div class="d-flex align-items-center">
                                                    <i class="feather-cpu text-primary fs-16 me-2"></i>
                                                    <div>
                                                        <h6 class="fw-bold text-dark mb-0">{{ $s['work_center_name'] }}</h6>
                                                        <span class="fs-11 text-muted">{{ $s['batch_count'] }}
                                                            {{ Str::plural('Batch Card', $s['batch_count']) }} at this Work
                                                            Center</span>
                                                    </div>
                                                </div>
                                                <div class="d-flex gap-3 text-end fs-12">
                                                    <div>
                                                        <span class="text-muted">{{ __('production.floor_qty') }}:</span>
                                                        <strong
                                                            class="text-dark me-2">{{ number_format($s['total_available'], 2) }}</strong>
                                                    </div>
                                                    <div>
                                                        <span class="text-muted">{{ __('production.ready_output') }}:</span>
                                                        <strong
                                                            class="text-success me-2">{{ number_format($s['total_completed'], 2) }}</strong>
                                                    </div>
                                                    <div>
                                                        <span class="text-muted">{{ __('production.total_cost') }}:</span>
                                                        <strong class="text-primary">{{ format_currency($s['accrued_value']) }}</strong>
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="table-responsive">
                                                <table class="table table-sm align-middle mb-0 fs-12">
                                                    <thead class="bg-light fs-11 text-muted text-uppercase">
                                                        <tr>
                                                            <th>{{ __('production.wip_card_hash') }}</th>
                                                            <th>{{ __('production.batch_hash') }}</th>
                                                            <th>{{ __('production.current_stage') }}</th>
                                                            <th class="text-end">{{ __('production.available_qty') }}</th>
                                                            <th class="text-end">{{ __('production.completed_qty') }}</th>
                                                            <th class="text-end">{{ __('production.wip_value') }}</th>
                                                            <th>{{ __('production.status') }}</th>
                                                            <th class="text-end">{{ __('production.action') }}</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody id="wc-batches-tbody-{{ $order->id }}-{{ $wcId }}">
                                                        @include('modules.production.wip.partials.work-center-batch-rows', ['wips' => $initialBatchesPaginator->items()])
                                                    </tbody>
                                                </table>
                                            </div>
                                            <div id="wc-batches-pagination-{{ $order->id }}-{{ $wcId }}">
                                                @if($initialBatchesPaginator->lastPage() > 1)
                                                    @include('modules.production.wip.partials.wc-pagination', [
                                                        'paginator' => $initialBatchesPaginator,
                                                        'orderId' => $order->id,
                                                        'workCenterId' => $wcId,
                                                    ])
                                                @endif
                                            </div>
                                        </div>
                                    @endforeach
                                </div>

                                {{-- Consolidated Order Stage Movement Transaction Ledger --}}
                                @php
                                    $allTransactions = $order->wips->flatMap->transactions->sortByDesc('transaction_at');
                                @endphp
                                <div class="card shadow-sm border">
                                    <div class="card-header bg-light py-2 px-3">
                                        <h6 class="fw-bold text-dark mb-0"><i class="feather-clock me-2 text-primary"></i> {{ __('production.order_stage_movement_cost_ledger') }}</h6>
                                    </div>
                                    <div class="table-responsive">
                                        <table class="erp-thin-table mb-0">
                                            <thead>
                                                <tr>
                                                    <th>{{ __('production.date') }}</th>
                                                    <th>WIP / Batch</th>
                                                    <th>{{ __('production.type') }}</th>
                                                    <th>{{ __('production.from_stage') }}</th>
                                                    <th>{{ __('production.to_stage') }}</th>
                                                    <th class="text-end">{{ __('production.quantity') }}</th>
                                                    <th class="text-end">{{ __('production.cost_added') }}</th>
                                                    <th>{{ __('production.remarks') }}</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @forelse($allTransactions as $tx)
                                                    <tr>
                                                        <td class="font-monospace text-muted fs-11">
                                                            {{ $tx->transaction_at ? $tx->transaction_at->format('Y-m-d H:i') : '—' }}
                                                        </td>
                                                        <td class="font-monospace fs-11">
                                                            WIP-#{{ str_pad($tx->wip_id, 5, '0', STR_PAD_LEFT) }}
                                                        </td>
                                                        <td>
                                                            @php
                                                                $badgeClass = match ($tx->transaction_type) {
                                                                    'created' => 'bg-soft-primary text-primary',
                                                                    'operation_started' => 'bg-soft-info text-info',
                                                                    'progress_logged' => 'bg-soft-primary text-primary',
                                                                    'operation_completed' => 'bg-soft-success text-success',
                                                                    'transferred' => 'bg-soft-warning text-warning',
                                                                    'rework_completed' => 'bg-soft-success text-success',
                                                                    'converted_to_finished_goods' => 'bg-success text-white',
                                                                    default => 'bg-soft-secondary text-secondary'
                                                                };
                                                            @endphp
                                                            <span
                                                                class="badge {{ $badgeClass }} text-uppercase fs-10">{{ str_replace('_', ' ', $tx->transaction_type) }}</span>
                                                        </td>
                                                        <td>{{ $tx->fromOperation ? $tx->fromOperation->name : '—' }}</td>
                                                        <td>{{ $tx->toOperation ? $tx->toOperation->name : '—' }}</td>
                                                        <td class="text-end fw-semibold">{{ number_format($tx->quantity, 2) }}</td>
                                                        <td class="text-end text-success fw-semibold">
                                                            {{ $tx->cost_added > 0 ? '+' . format_currency($tx->cost_added) : '—' }}
                                                        </td>
                                                        <td class="text-muted fs-11">{{ $tx->remarks }}</td>
                                                    </tr>
                                                @empty
                                                    <tr>
                                                        <td colspan="8" class="text-center text-muted py-3">
                                                            {{ __('production.no_daily_cost_history') }}
                                                        </td>
                                                    </tr>
                                                @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            @else
                                <div class="text-center py-5 text-muted bg-light rounded">
                                    <i class="feather-alert-circle fs-24 mb-2 d-block text-warning"></i>
                                    {{ __('production.no_wip_active') }}
                                </div>
                            @endif
                        </div>

                        {{-- Tab: Batches & Serials --}}
                        @if($order->production_mode === 'batch' || $order->production_mode === 'batch_and_serial')
                            <div class="tab-pane fade {{ $activeTab === 'vtab-batches' ? 'show active' : '' }}" id="vtab-batches"
                                role="tabpanel" aria-labelledby="vtab-batches-tab">
                                <div class="row g-4">
                                    {{-- Active Batches --}}
                                    <div class="{{ $order->production_mode === 'batch_and_serial' ? 'col-lg-6' : 'col-12' }}">
                                        <x-ui.card title="Active Production Batches">
                                            <x-ui.odoo-form-ui type="table">
                                                <thead>
                                                    <tr>
                                                        <th style="width: 30%">Batch Number</th>
                                                        <th style="width: 20%" class="text-end">Planned Qty</th>
                                                        <th style="width: 20%" class="text-end">Actual Qty</th>
                                                        <th style="width: 15%" class="text-center">Status</th>
                                                        <th style="width: 15%" class="text-center">Actions</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    @forelse($order->batches as $batch)
                                                        <tr>
                                                            <td>
                                                                <div class="fw-bold text-dark font-monospace">{{ $batch->batch_number }}
                                                                </div>
                                                                @if($batch->barcode)
                                                                    <div class="fs-10 text-muted"><i
                                                                            class="feather-tag me-1"></i>{{ $batch->barcode }}</div>
                                                                @endif
                                                            </td>
                                                            <td class="text-end fw-semibold text-dark">
                                                                {{ number_format($batch->planned_quantity, 2) }}
                                                            </td>
                                                            <td class="text-end text-success fw-semibold">
                                                                {{ number_format($batch->actual_quantity, 2) }}
                                                            </td>
                                                            <td class="text-center">
                                                                <span
                                                                    class="badge bg-soft-primary text-primary fs-11">{{ strtoupper($batch->status) }}</span>
                                                            </td>
                                                            <td class="text-center">
                                                                <x-ui.button variant="light" class="border py-1 px-2"
                                                                    href="{{ route('production.labels.batches.print', $batch->id) }}"
                                                                    target="_blank" title="Print Barcode Label">
                                                                    <i class="feather-printer me-1"></i> Print Label
                                                                </x-ui.button>
                                                            </td>
                                                        </tr>
                                                    @empty
                                                        <tr>
                                                            <td colspan="5" class="text-center py-4 text-muted">No batches generated for
                                                                this order yet.</td>
                                                        </tr>
                                                    @endforelse
                                                </tbody>
                                            </x-ui.odoo-form-ui>
                                        </x-ui.card>
                                    </div>

                                    @if($order->production_mode === 'batch_and_serial')
                                        {{-- Registered Serials inside combined view --}}
                                        <div class="col-lg-6">
                                            <x-ui.card title="Registered Serial Numbers">
                                                <x-ui.odoo-form-ui type="table">
                                                    <thead>
                                                        <tr>
                                                            <th style="width: 45%">Serial Number</th>
                                                            <th style="width: 25%">Status</th>
                                                            <th style="width: 30%" class="text-center">Actions</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody>
                                                        @forelse($order->serialNumbers as $serial)
                                                            <tr>
                                                                <td class="fw-bold text-dark font-monospace">{{ $serial->serial_number }}
                                                                </td>
                                                                <td>
                                                                    <span
                                                                        class="badge bg-soft-info text-info fs-11">{{ strtoupper($serial->status) }}</span>
                                                                </td>
                                                                <td class="text-center">
                                                                    <x-ui.button variant="light" class="border py-1 px-2"
                                                                        href="{{ route('production.labels.serials.print', $serial->id) }}"
                                                                        target="_blank" title="Print Barcode Label">
                                                                        <i class="feather-printer me-1"></i> Print Label
                                                                    </x-ui.button>
                                                                </td>
                                                            </tr>
                                                        @empty
                                                            <tr>
                                                                <td colspan="3" class="text-center py-4 text-muted">No serial numbers
                                                                    registered yet.</td>
                                                            </tr>
                                                        @endforelse
                                                    </tbody>
                                                </x-ui.odoo-form-ui>
                                            </x-ui.card>
                                        </div>
                                    @endif
                                </div>
                            </div>
                        @endif

                        @if($order->production_mode === 'serial')
                            <div class="tab-pane fade {{ $activeTab === 'vtab-serials' ? 'show active' : '' }}" id="vtab-serials"
                                role="tabpanel" aria-labelledby="vtab-serials-tab">
                                <x-ui.card title="Registered Serial Numbers">
                                    <x-ui.odoo-form-ui type="table">
                                        <thead>
                                            <tr>
                                                <th style="width: 45%">Serial Number</th>
                                                <th style="width: 25%">Status</th>
                                                <th style="width: 30%" class="text-center">Actions</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @forelse($order->serialNumbers as $serial)
                                                <tr>
                                                    <td class="fw-bold text-dark font-monospace">{{ $serial->serial_number }}</td>
                                                    <td>
                                                        <span
                                                            class="badge bg-soft-info text-info fs-11">{{ strtoupper($serial->status) }}</span>
                                                    </td>
                                                    <td class="text-center">
                                                        <x-ui.button variant="light" class="border py-1 px-2"
                                                            href="{{ route('production.labels.serials.print', $serial->id) }}"
                                                            target="_blank" title="Print Barcode Label">
                                                            <i class="feather-printer me-1"></i> Print Label
                                                        </x-ui.button>
                                                    </td>
                                                </tr>
                                            @empty
                                                <tr>
                                                    <td colspan="3" class="text-center py-4 text-muted">No serial numbers registered
                                                        yet.</td>
                                                </tr>
                                            @endforelse
                                        </tbody>
                                    </x-ui.odoo-form-ui>
                                </x-ui.card>
                            </div>
                        @endif

                        {{-- Tab 2: Operations --}}
                        <div class="tab-pane fade {{ $activeTab === 'vtab-operations' ? 'show active' : '' }}"
                            id="vtab-operations" role="tabpanel" aria-labelledby="vtab-operations-tab">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h5 class="fw-bold text-dark mb-0"><i
                                        class="feather-cpu text-primary me-2"></i>{{ __('production.routing_ops_title') }}</h5>
                                <span class="fs-12 text-muted">{{ __('production.ops_sequential_note') }}</span>
                            </div>
                            <div class="table-responsive">
                                <table class="erp-thin-table">
                                    <thead>
                                        <tr>
                                            <th style="width:5%" class="text-center">{{ __('production.seq') }}</th>
                                            <th style="width:18%">{{ __('production.operation') }}</th>
                                            <th style="width:12%">{{ __('production.work_center') }}</th>
                                            <th style="width:12%">{{ __('production.resources') }}</th>
                                            <th style="width:15%">{{ __('production.operator') }}</th>
                                            <th style="width:10%" class="text-center">{{ __('production.planned_setup_run') }}
                                            </th>
                                            <th style="width:10%" class="text-center">{{ __('production.actual_setup_run') }}
                                            </th>
                                            <th style="width:10%" class="text-center">{{ __('production.produced_scrap') }}</th>
                                            <th style="width:7%">{{ __('production.status') }}</th>
                                            <th style="width:3%" class="text-end">{{ __('production.log') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @php
                                            $activeSchedule = $existingSchedule ?? $order->schedules->whereNotIn('status', ['cancelled'])->first();
                                            $schedOpsMap = ($activeSchedule && $activeSchedule->relationLoaded('operations'))
                                                ? $activeSchedule->operations->keyBy('production_order_operation_id')
                                                : ($activeSchedule ? $activeSchedule->operations()->get()->keyBy('production_order_operation_id') : collect());

                                            $opEvalById = collect($readiness['operations'] ?? [])->keyBy('operation_id');
                                        @endphp
                                        @foreach($opTree['top'] as $op)
                                            @continue($op->rework_order_id !== null)
                                            @include('modules.production.orders.partials.operations-row', ['op' => $op, 'depth' => 0])
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        {{-- Tab 2.1: Component Production Plan --}}
                        <div class="tab-pane fade {{ $activeTab === 'vtab-component-plan' ? 'show active' : '' }}"
                            id="vtab-component-plan" role="tabpanel" aria-labelledby="vtab-component-plan-tab">

                            {{-- Section Summary Header Context Banner --}}
                            <div class="card mb-3 border shadow-sm rounded-3 bg-light">
                                <div class="card-body p-3">
                                    <div class="row align-items-center g-3">
                                        <div class="col-md-5">
                                            <div class="d-flex align-items-center gap-2">
                                                <div class="avatar-text bg-soft-primary text-primary rounded-circle p-2 d-inline-flex align-items-center justify-content-center"
                                                    style="width: 38px; height: 38px;">
                                                    <i class="feather-layers fs-16"></i>
                                                </div>
                                                <div>
                                                    <div class="fw-bold text-dark fs-14 d-flex align-items-center gap-2">
                                                        <span>{{ $order->order_number }}</span>
                                                        <span class="text-muted">&middot;</span>
                                                        <span
                                                            class="text-primary">{{ $order->product->name ?? 'Finished Good' }}</span>
                                                    </div>
                                                    <div class="fs-12 text-muted">
                                                        {{ __('production.finished_good_target') }}: <strong
                                                            class="text-dark">{{ number_format($order->quantity_ordered, 2) }}
                                                            {{ $order->product?->uom?->code ?? 'units' }}</strong>
                                                        <span class="mx-1">&bull;</span> {{ __('production.due') }}:
                                                        <strong>{{ $order->due_date ? \Carbon\Carbon::parse($order->due_date)->format('d M Y') : 'N/A' }}</strong>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="col-md-7">
                                            @php
                                                $normalOrderOps = $order->operations->whereNull('rework_order_id');
                                                $cTotalOps = $normalOrderOps->count();
                                                $cCompletedOps = $normalOrderOps->where('status', 'completed')->count();
                                                $cRunningOps = $normalOrderOps->where('status', 'running')->count();
                                                $cWaitingOps = $normalOrderOps->whereIn('status', ['ready', 'waiting', 'scheduled'])->count();
                                                $cRoutingProgress = $cTotalOps > 0 ? round(($cCompletedOps / $cTotalOps) * 100, 1) : 0;
                                            @endphp
                                            <div class="row text-center g-2 fs-11">
                                                <div class="col-3">
                                                    <div class="p-2 border rounded bg-white">
                                                        <span class="text-muted d-block fs-10 text-uppercase fw-semibold">{{ __('production.total_operations') }}</span>
                                                        <span class="fw-bold fs-13 text-dark">{{ $cTotalOps }}</span>
                                                        @if($cTotalOps > $opTree['top']->count())
                                                            <small class="text-muted d-block fs-10">{{ __('production.incl_sub_assembly_ops', ['n' => $cTotalOps - $opTree['top']->count()]) }}</small>
                                                        @endif
                                                    </div>
                                                </div>
                                                <div class="col-3">
                                                    <div class="p-2 border rounded bg-white">
                                                        <span
                                                            class="text-muted d-block fs-10 text-uppercase fw-semibold">{{ __('production.completed') }}</span>
                                                        <span class="fw-bold fs-13 text-success">{{ $cCompletedOps }}</span>
                                                    </div>
                                                </div>
                                                <div class="col-3">
                                                    <div class="p-2 border rounded bg-white">
                                                        <span class="text-muted d-block fs-10 text-uppercase fw-semibold">{{ __('production.active_running') }}</span>
                                                        <span class="fw-bold fs-13 text-primary">{{ $cRunningOps }}</span>
                                                    </div>
                                                </div>
                                                <div class="col-3">
                                                    <div class="p-2 border rounded bg-white">
                                                        <span
                                                            class="text-muted d-block fs-10 text-uppercase fw-semibold">{{ __('production.routing_progress') }}</span>
                                                        <span class="fw-bold fs-13 text-info">{{ $cRoutingProgress }}%</span>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <style>
                                #componentPlanSubTabs .nav-link {
                                    transition: all 0.2s ease-in-out;
                                }

                                #componentPlanSubTabs .nav-link.active {
                                    background-color: var(--bs-primary, #6337fa) !important;
                                    color: #ffffff !important;
                                    box-shadow: 0 2px 6px rgba(0, 0, 255, 0.25) !important;
                                }

                                .accordion-rotate-icon {
                                    transition: transform 0.25s ease-in-out;
                                    display: inline-block;
                                }

                                .collapsed .accordion-rotate-icon {
                                    transform: rotate(0deg);
                                }

                                button:not(.collapsed) .accordion-rotate-icon {
                                    transform: rotate(90deg);
                                }

                                /* UR-07: the drawer of the sub-assembly operations opens ABOVE the operation (they are executed first):
                                   arrow up = "open above", arrow down = "close". Used on the Operations, Component Plan and Readiness tables. */
                                .sub-rotate-icon {
                                    transition: transform 0.25s ease-in-out;
                                    display: inline-block;
                                }

                                .sub-toggle.collapsed .sub-rotate-icon {
                                    transform: rotate(0deg);
                                }

                                .sub-toggle:not(.collapsed) .sub-rotate-icon {
                                    transform: rotate(180deg);
                                }
                            </style>

                            {{-- Sub-view Navigation Toggle: Matrix View vs Hierarchical Tree View --}}
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <ul class="nav nav-pills nav-pills-sm border p-1 rounded-3 bg-white shadow-sm"
                                    id="componentPlanSubTabs" role="tablist">
                                    <li class="nav-item" role="presentation">
                                        <button class="nav-link active py-1.5 px-3 fs-12 fw-bold rounded-2" id="cp-matrix-tab"
                                            data-bs-toggle="pill" data-bs-target="#cp-matrix-view" type="button" role="tab">
                                            <i class="feather-grid me-1.5"></i> {{ __('production.component_plan_matrix') }}
                                        </button>
                                    </li>
                                    <li class="nav-item" role="presentation">
                                        <button class="nav-link py-1.5 px-3 fs-12 fw-bold rounded-2" id="cp-tree-tab"
                                            data-bs-toggle="pill" data-bs-target="#cp-tree-view" type="button" role="tab">
                                            <i class="feather-list me-1.5"></i> {{ __('production.hierarchical_bom_tree') }}
                                        </button>
                                    </li>
                                </ul>
                                <div class="fs-12 text-muted">
                                    <i class="feather-info me-1 text-primary"></i> {{ __('production.bom_routing_auto_mapped_desc') }}
                                </div>
                            </div>

                            <div class="tab-content" id="componentPlanSubTabsContent">
                                {{-- View 1: Standard Component Matrix View --}}
                                <div class="tab-pane fade show active" id="cp-matrix-view" role="tabpanel">
                                    <div class="table-responsive border rounded-3 shadow-sm">
                                        <x-ui.odoo-form-ui type="table">
                                            <thead class="bg-light text-uppercase fs-11 text-muted border-bottom">
                                                <tr>
                                                    <th style="width: 25%">{{ __('production.item_component') }}</th>
                                                    <th style="width: 17%">{{ __('production.operation') }}</th>
                                                    <th style="width: 17%">{{ __('production.resource') }}</th>
                                                    <th style="width: 13%" class="text-end">{{ __('production.requirement') }}</th>
                                                    <th style="width: 12%">{{ __('production.schedule') }}</th>
                                                    <th style="width: 11%">{{ __('production.execution') }}</th>
                                                    <th style="width: 5%" class="text-center">{{ __('production.status') }}</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @foreach($opTree['top'] as $cOp)
                                                @include('modules.production.orders.partials.operation-tracking-row', ['cOp' => $cOp, 'depth' => 0, 'rowNo' => $loop->iteration])
                                                @endforeach
                                            </tbody>
                                        </x-ui.odoo-form-ui>
                                    </div>
                                </div>

                                {{-- View 2: Hierarchical Process & BOM Tree (Image Format) --}}
                                <div class="tab-pane fade" id="cp-tree-view" role="tabpanel">
                                    <div class="table-responsive border rounded-3 shadow-sm">
                                        <x-ui.odoo-form-ui type="table">
                                            <thead class="bg-light text-uppercase fs-11 text-muted border-bottom">
                                                <tr>
                                                    <th style="width: 8%" class="ps-3">Sr. No</th>
                                                    <th style="width: 32%">Process Name</th>
                                                    <th style="width: 35%">Component Name</th>
                                                    <th style="width: 13%" class="text-end">Requirement</th>
                                                    <th style="width: 12%" class="text-center">Status / Scrap</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @foreach($opTree['flat'] as $opIndex => $treeItem)
                                                    @php
                                                        $treeOp = $treeItem['op'];
                                                        $treeDepth = $treeItem['depth'];   // sub-assembly operations come first (execution order) and are indented
                                                        $opSrNo = $opTree['exec'][$treeOp->id] ?? ($opIndex + 1);
                                                        $opProduct = $treeOp->sourceProduct ?? $order->product;
                                                        $treeMat = $opDescribe[$treeOp->id] ?? app(\App\Domains\Production\Services\OperationMaterialService::class)->describe($treeOp);
                                                        $bomMaterials = collect($treeMat['materials'])->concat(collect($treeMat['sub_assemblies'])->map(fn ($s) => $s + ['is_sub_assembly' => true]));
                                                        $targetQty = (float) ($treeOp->target_produced_qty > 0 ? $treeOp->target_produced_qty : $order->quantity_ordered);
                                                    @endphp

                                                    {{-- Operation Step Row --}}
                                                    <tr class="fw-semibold bg-light-subtle">
                                                        <td class="ps-3 text-dark fw-bold font-monospace fs-12">{{ $opSrNo }}</td>
                                                        <td>
                                                            <div class="d-flex align-items-center gap-1.5" style="padding-left: {{ $treeDepth * 20 }}px">
                                                                <i class="feather-cpu text-primary fs-13"></i>
                                                                <span class="fw-bold text-dark fs-12">{{ $treeOp->name }}</span>
                                                                <span
                                                                    class="badge bg-soft-primary text-primary border border-primary-subtle fs-9 font-monospace">OP{{ $treeOp->sequence }}</span>
                                                            </div>
                                                        </td>
                                                        <td>
                                                            <span class="text-dark fw-medium">{{ $opProduct->name }}</span>
                                                            @if($opProduct?->sku)
                                                                <small
                                                                    class="text-muted font-monospace fs-10">({{ $opProduct->sku }})</small>
                                                            @endif
                                                        </td>
                                                        <td class="text-end font-monospace fw-bold">
                                                            {{ qty_format($targetQty) }}
                                                            {{ $opProduct?->uom?->code ?? "" }}
                                                        </td>
                                                        <td class="text-center">
                                                            @if($treeOp->status === 'completed')
                                                                <span
                                                                    class="badge bg-soft-success text-success border border-success-subtle fs-10 px-2 py-0.5"><i
                                                                        class="feather-check-circle me-1"></i>Completed</span>
                                                            @elseif($treeOp->status === 'running')
                                                                <span
                                                                    class="badge bg-soft-primary text-primary border border-primary-subtle fs-10 px-2 py-0.5"><i
                                                                        class="feather-play me-1"></i>Running</span>
                                                            @elseif($treeOp->status === 'ready')
                                                                <span
                                                                    class="badge bg-soft-info text-info border border-info-subtle fs-10 px-2 py-0.5"><i
                                                                        class="feather-clock me-1"></i>Ready</span>
                                                            @else
                                                                <span
                                                                    class="badge bg-soft-secondary text-secondary border border-secondary-subtle fs-10 px-2 py-0.5">{{ ucfirst($treeOp->status) }}</span>
                                                            @endif
                                                        </td>
                                                    </tr>

                                                    {{-- Child Material Consumption Rows under this Process Step --}}
                                                    @forelse($bomMaterials as $matIdx => $bMat)
                                                        @php
                                                            $subSrNo = $opSrNo . "." . ($matIdx + 1); // 1.1, 1.2, 2.1, 2.2...
                                                            $reqQty = (float) $bMat['required'];
                                                        @endphp
                                                        <tr>
                                                            <td class="ps-4 text-muted font-monospace fs-11">{{ $subSrNo }}</td>
                                                            <td class="ps-4 text-muted fs-11">
                                                                <i class="feather-corner-down-right text-secondary me-1"></i>
                                                                {{ $treeOp->name }} ({{ !empty($bMat['is_sub_assembly']) ? 'Sub-assembly' : 'Input Material' }})
                                                            </td>
                                                            <td class="ps-4 fw-medium text-dark fs-11">
                                                                <i class="feather-box text-primary me-1 fs-11"></i>
                                                                <span>{{ $bMat['name'] }}</span>
                                                                @if(!empty($bMat['sku']))
                                                                    <small
                                                                        class="text-muted font-monospace fs-10">({{ $bMat['sku'] }})</small>
                                                                @endif
                                                                @if(!empty($bMat['is_sub_assembly']))
                                                                    <small class="text-muted fs-10">made by {{ implode(', ', $bMat['produced_by']) }}</small>
                                                                @endif
                                                            </td>
                                                            <td class="text-end font-monospace fs-11">{{ qty_format($reqQty) }}
                                                                {{ $bMat['uom'] }}
                                                            </td>
                                                            <td class="text-center fs-11">
                                                                @if(($treeOp->quantity_scrapped + $treeOp->quantity_rejected) > 0)
                                                                    <span
                                                                        class="badge bg-soft-danger text-danger border border-danger-subtle fs-10">Scrap:
                                                                        {{ qty_format($treeOp->quantity_scrapped + $treeOp->quantity_rejected) }}</span>
                                                                @else
                                                                    <span class="text-muted fs-10">OK</span>
                                                                @endif
                                                            </td>
                                                        </tr>
                                                    @empty
                                                        <tr>
                                                            <td class="ps-4 text-muted font-monospace fs-11">{{ $opSrNo }}.1</td>
                                                            <td class="ps-4 text-muted fs-11"><i
                                                                    class="feather-corner-down-right text-secondary me-1"></i> Direct
                                                                Processing</td>
                                                            <td class="ps-4 text-muted fs-11 fst-italic">Standard BOM process routing
                                                                component</td>
                                                            <td class="text-end font-monospace fs-11">—</td>
                                                            <td class="text-center text-muted fs-11">—</td>
                                                        </tr>
                                                    @endforelse
                                                @endforeach

                                                {{-- LAST ROW: Final Assembly & FG Finished Good Receipt --}}
                                                <tr class="table-primary border-top border-primary-subtle fw-bold fs-12">
                                                    <td class="text-center text-primary fs-11"><i
                                                            class="feather-check-square"></i></td>
                                                    <td class="text-primary fw-bold">
                                                        <i class="feather-package me-1"></i> Final Product Receipt (FG Assembly)
                                                    </td>
                                                    <td>
                                                        <span class="fw-bold text-dark">{{ $order->product->name }}</span>
                                                        <span class="badge bg-primary text-white ms-1 fs-9">Finished Good
                                                            Output</span>
                                                    </td>
                                                    <td class="text-end font-monospace text-dark fw-bold">
                                                        {{ qty_format($order->quantity_ordered) }}
                                                        {{ $order->product?->uom?->code ?? "" }}
                                                    </td>
                                                    <td class="text-center">
                                                        <span
                                                            class="badge bg-soft-success text-success border border-success-subtle px-2 py-1 fs-11">
                                                            <i
                                                                class="feather-check-circle me-1"></i>{{ qty_format($order->quantity_produced) }}
                                                            Received
                                                        </span>
                                                    </td>
                                                </tr>
                                            </tbody>
                                            </x-ui.table>
                                    </div>
                                </div>
                            </div>
                        </div>

                        {{-- Tab 4: Reservations & Store Requisitions --}}
                        <div class="tab-pane fade {{ $activeTab === 'vtab-reservations' ? 'show active' : '' }}"
                            id="vtab-reservations" role="tabpanel" aria-labelledby="vtab-reservations-tab">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h5 class="fw-bold text-dark mb-0">{{ __('production.material_reservations_store_requisitions') }}</h5>
                                @if(($order->isReleased() || $order->isInProgress()) && !$order->isCompleted() && !$order->isClosed() && !$order->isCancelled())
                                    <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal"
                                        data-bs-target="#requestAdditionalMaterialModal">
                                        <i class="feather-plus-circle me-1"></i> {{ __('production.request_additional_material') }}
                                    </button>
                                @endif
                            </div>

                            {{-- Store Requisition Slip Banner --}}
                            @if($order->requisitionSlips && $order->requisitionSlips->isNotEmpty())
                                @php
                                    $latestSlip = $order->requisitionSlips->last();
                                    $latestStatusLower = strtolower($latestSlip->status ?? 'pending');
                                    $slipBadge = match (true) {
                                        in_array($latestStatusLower, ['fully issued', 'completed', 'issued']) => 'bg-soft-success text-success border-success',
                                        in_array($latestStatusLower, ['partially issued', 'partial', 'reserved']) => 'bg-soft-warning text-warning border-warning',
                                        $latestStatusLower === 'approved' => 'bg-soft-primary text-primary border-primary',
                                        default => 'bg-soft-warning text-warning border-warning'
                                    };
                                    $slipStatusText = match (true) {
                                        in_array($latestStatusLower, ['fully issued', 'completed', 'issued']) => __('production.fully_issued'),
                                        in_array($latestStatusLower, ['partially issued', 'partial']) => __('production.partially_issued'),
                                        $latestStatusLower === 'reserved' => __('production.reserved_in_store'),
                                        $latestStatusLower === 'approved' => __('production.approved_store_preparing'),
                                        default => __('production.pending_store_release')
                                    };
                                @endphp
                                <div
                                    class="p-3 mb-3 bg-light-subtle rounded border d-flex flex-wrap align-items-center justify-content-between gap-3">
                                    <div class="d-flex align-items-center gap-3">
                                        <div
                                            class="avatar-sm bg-soft-primary text-primary rounded d-flex align-items-center justify-content-center fw-bold fs-16">
                                            <i class="feather-file-text"></i>
                                        </div>
                                        <div>
                                            <div class="d-flex align-items-center gap-2">
                                                <span class="fw-bold text-dark fs-13">{{ __('production.material_requisition_slip') }}:</span>
                                                <span
                                                    class="font-monospace fw-bold text-primary fs-13">{{ $latestSlip->requisition_number }}</span>
                                                <span
                                                    class="badge border {{ $slipBadge }} fs-10 px-2 py-0.5 text-uppercase ms-1">{{ $slipStatusText }}</span>
                                            </div>
                                            <small class="text-muted">{{ __('production.requested_on') }}
                                                {{ $latestSlip->requisition_date ? \Carbon\Carbon::parse($latestSlip->requisition_date)->format('d/m/Y') : $latestSlip->created_at->format('d/m/Y') }}
                                                &bull; {{ __('production.store_requisition_request_sent') }}</small>
                                        </div>
                                    </div>
                                    <div class="d-flex align-items-center gap-3">
                                        <div class="text-end">
                                            <span class="fs-11 text-muted d-block">{{ __('production.requested_components') }}</span>
                                            <span
                                                class="fw-bold text-dark fs-13">{{ __('production.items_count', ['count' => $order->reservations->pluck('product_id')->unique()->count()]) }}</span>
                                        </div>
                                    </div>
                                </div>
                            @endif

                            <div class="table-responsive">
                                <table class="erp-thin-table">
                                    <thead>
                                        <tr>
                                            <th style="width:24%">{{ __('production.material_component') }}</th>
                                            <th style="width:12%">{{ __('production.classification') }}</th>
                                            <th style="width:12%">{{ __('production.warehouse') }}</th>
                                            <th style="width:10%" class="text-center">{{ __('production.planned_qty') }}</th>
                                            <th style="width:11%" class="text-center">{{ __('production.additional_req') }}</th>
                                            <th style="width:10%" class="text-center">{{ __('production.reserved_qty') }}</th>
                                            <th style="width:10%" class="text-center">{{ __('production.issued_qty') }}</th>
                                            <th style="width:11%">{{ __('production.store_status') }}</th>
                                            <th style="width:5%">{{ __('production.uom') }}</th>
                                            <th style="width:5%" class="text-end">{{ __('production.actions') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @php
                                            $displayReservations = $order->reservations->groupBy('product_id')->map(function ($group) {
                                                $first = clone $group->first();
                                                $first->quantity_planned = $group->sum('quantity_planned');
                                                $first->quantity_additional_requested = $group->sum('quantity_additional_requested');
                                                $first->quantity_reserved = $group->sum('quantity_reserved');
                                                $first->quantity_issued = $group->sum('quantity_issued');
                                                return $first;
                                            });
                                        @endphp
                                        @foreach($displayReservations as $res)
                                            @php
                                                $isSemiFinished = ($res->product->type === 'semi_finished' || $res->product->supplier_method === 'manufacture');
                                                $totalDemand = (float) $res->quantity_planned + (float) ($res->quantity_additional_requested ?? 0);

                                                // Line level store status
                                                if ($res->quantity_issued >= $totalDemand && $totalDemand > 0) {
                                                    $lineStatusBadge = 'bg-soft-success text-success';
                                                    $lineStatusText = __('production.issued');
                                                } elseif ($res->quantity_issued > 0) {
                                                    $lineStatusBadge = 'bg-soft-warning text-warning';
                                                    $lineStatusText = __('production.partially_issued');
                                                } elseif ($res->quantity_reserved >= $totalDemand && $totalDemand > 0) {
                                                    $lineStatusBadge = 'bg-soft-info text-info';
                                                    $lineStatusText = __('production.reserved_in_store');
                                                } elseif ($res->quantity_reserved > 0) {
                                                    $lineStatusBadge = 'bg-soft-warning text-warning';
                                                    $lineStatusText = __('production.partial_reserved');
                                                } else {
                                                    // M-31: requests are sent by hand now — say what was really requested for THIS material
                                                    $lineRequested = (float) (isset($materialRequestLines) ? ($materialRequestLines->firstWhere('product_id', (int) $res->product_id)['requested'] ?? 0) : 0)
                                                        + (float) ($res->quantity_additional_requested ?? 0);
                                                    if ($lineRequested <= 0) {
                                                        $lineStatusBadge = 'bg-soft-secondary text-muted';
                                                        $lineStatusText = __('production.not_requested');
                                                    } elseif ($lineRequested + 0.00005 < $totalDemand) {
                                                        $lineStatusBadge = 'bg-soft-warning text-warning';
                                                        $lineStatusText = __('production.partly_requested');
                                                    } else {
                                                        $lineStatusBadge = 'bg-soft-danger text-danger';
                                                        $lineStatusText = __('production.store_request_sent');
                                                    }
                                                }
                                            @endphp
                                            <tr>
                                                <td>
                                                    <div class="d-flex align-items-center">
                                                        <div>
                                                            <div class="fw-bold text-dark fs-13">{{ $res->product->name }}</div>
                                                            <small
                                                                class="text-muted font-monospace fs-10">{{ $res->product->sku }}</small>
                                                        </div>
                                                    </div>
                                                </td>
                                                <td>
                                                    @if($isSemiFinished)
                                                        <span
                                                            class="badge bg-soft-primary text-primary border border-primary fs-10 fw-bold">
                                                            <i class="feather-layers me-1"></i>{{ __('production.semi_finished') }}
                                                        </span>
                                                    @else
                                                        <span class="badge bg-soft-secondary text-secondary fs-10">
                                                            <i class="feather-box me-1"></i>{{ __('production.raw_material') }}
                                                        </span>
                                                    @endif
                                                </td>
                                                <td class="text-muted fs-12">
                                                    {{ $res->warehouse?->name ?? __('production.not_reserved') }}
                                                </td>
                                                <td class="text-center font-monospace fw-bold text-dark">
                                                    {{ number_format($res->quantity_planned, 2) }}
                                                </td>
                                                <td
                                                    class="text-center font-monospace fw-bold {{ ($res->quantity_additional_requested ?? 0) > 0 ? 'text-warning' : 'text-muted' }}">
                                                    {{ ($res->quantity_additional_requested ?? 0) > 0 ? '+' . number_format($res->quantity_additional_requested, 2) : '—' }}
                                                </td>
                                                <td class="text-center font-monospace fw-bold" style="color: var(--bs-info);">
                                                    {{ number_format($res->quantity_reserved, 2) }}
                                                </td>
                                                <td class="text-center font-monospace fw-bold text-success">
                                                    {{ number_format($res->quantity_issued, 2) }}
                                                </td>
                                                <td>
                                                    <span
                                                        class="badge {{ $lineStatusBadge }} fs-10 text-uppercase">{{ $lineStatusText }}</span>
                                                </td>
                                                <td class="fs-12">
                                                    {{ $res->uom?->name ?? $res->uom?->code ?? $res->product?->uom?->name ?? $res->product?->uom?->code ?? 'PCS' }}
                                                </td>
                                                <td class="text-end">
                                                    @if($order->isReleased() || $order->isInProgress())
                                                        <x-ui.action-dropdown id="resActionDropdown{{ $res->id }}">
                                                            <li>
                                                                <a class="dropdown-item py-1.5 fs-12" href="javascript:void(0)"
                                                                    data-bs-toggle="modal" data-bs-target="#issueModal"
                                                                    onclick="document.getElementById('issue_reservation_id').value = '{{ $res->id }}';">
                                                                    <i
                                                                        class="feather-log-in me-2 text-info fs-12"></i>{{ __('production.issue_materials') }}
                                                                </a>
                                                            </li>
                                                            <li>
                                                                <a class="dropdown-item py-1.5 fs-12" href="javascript:void(0)"
                                                                    data-bs-toggle="modal" data-bs-target="#returnModal"
                                                                    onclick="document.getElementById('return_reservation_id').value = '{{ $res->id }}';">
                                                                    <i
                                                                        class="feather-log-out me-2 text-secondary fs-12"></i>{{ __('production.return_materials') }}
                                                                </a>
                                                            </li>
                                                        </x-ui.action-dropdown>
                                                    @else
                                                        —
                                                    @endif
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        {{-- Tab 5: Material Issues --}}
                        <div class="tab-pane fade {{ $activeTab === 'vtab-issues' ? 'show active' : '' }}" id="vtab-issues"
                            role="tabpanel" aria-labelledby="vtab-issues-tab">
                            @php
                                $matBreakdown = $costs['material_breakdown'] ?? null;
                                $savedRemnants = $matBreakdown['remnants'] ?? collect();
                                $abnScraps = $matBreakdown['abnormal_scraps'] ?? collect();
                            @endphp
                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                                <h5 class="fw-bold text-dark mb-0">{{ __('production.material_issues_log') }}</h5>
                                @if($matBreakdown && ($matBreakdown['gross_issued'] > 0 || $matBreakdown['returned'] > 0 || $matBreakdown['remnant_credit'] > 0 || $matBreakdown['abnormal_scrap_credit'] > 0))
                                    <div class="d-flex flex-wrap gap-2 align-items-center bg-light border rounded px-3 py-1.5 fs-12">
                                        <span>Gross: <strong class="font-monospace text-dark">{{ format_currency($matBreakdown['gross_issued']) }}</strong></span>
                                        <span class="text-muted">−</span>
                                        <span>Returned: <strong class="font-monospace text-danger">{{ format_currency($matBreakdown['returned']) }}</strong></span>
                                        <span class="text-muted">−</span>
                                        <span>Offcuts: <strong class="font-monospace text-info">{{ format_currency($matBreakdown['remnant_credit']) }}</strong></span>
                                        <span class="text-muted">−</span>
                                        <span>Scrap: <a href="#vtab-scrap" onclick="document.getElementById('vtab-scrap-tab')?.click();return false;" class="font-monospace fw-bold text-danger text-decoration-underline">{{ format_currency($matBreakdown['abnormal_scrap_credit']) }}</a></span>
                                        <span class="text-muted">=</span>
                                        <span>Net: <strong class="font-monospace text-primary">{{ format_currency($matBreakdown['net_material']) }}</strong></span>
                                    </div>
                                @endif
                            </div>
                            <div class="table-responsive">
                                <table class="erp-thin-table">
                                    <thead>
                                        <tr>
                                            <th style="width:13%">{{ __('production.date') }}</th>
                                            <th style="width:12%">{{ __('production.sku') }}</th>
                                            <th style="width:22%">{{ __('production.product_name') }}</th>
                                            <th style="width:14%">{{ __('production.warehouse') }}</th>
                                            <th style="width:10%" class="text-center">{{ __('production.ordered_qty') }}</th>
                                            <th style="width:14%">Source (Batch / Serial / Remnant)</th>
                                            <th style="width:10%">{{ __('production.type') }}</th>
                                            <th style="width:12%">{{ __('production.operator') }}</th>
                                            <th>{{ __('production.remarks') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @forelse($order->issues as $iss)
                                            <tr>
                                                <td class="text-muted">{{ $iss->issued_at?->format('Y-m-d H:i') ?? '—' }}</td>
                                                <td class="fw-bold text-dark font-monospace fs-12">{{ $iss->product?->sku ?? '—' }}</td>
                                                <td>{{ $iss->product?->name ?? 'Unknown Item' }}</td>
                                                <td class="text-muted">{{ $iss->warehouse?->name ?? '—' }}</td>
                                                <td
                                                    class="text-center fw-bold {{ $iss->quantity_issued < 0 ? 'text-danger' : 'text-success' }}">
                                                    {{ qty_format($iss->quantity_issued) }}
                                                </td>
                                                <td class="fs-11">
                                                    @if($iss->remnant_id)
                                                        <span class="badge bg-soft-info text-info border">Remnant: {{ $iss->remnant?->remnant_code ?? ('#' . $iss->remnant_id) }}</span>
                                                    @else
                                                        <span class="badge bg-light text-dark border">Full Stock</span>
                                                        @if($iss->inventoryBatch)
                                                            <div class="text-muted font-monospace fs-10 mt-0.5">{{ $iss->inventoryBatch->batch_number }}</div>
                                                        @endif
                                                        @if(!empty($iss->serial_numbers))
                                                            <div class="text-muted font-monospace fs-10">{{ implode(', ', array_slice($iss->serial_numbers, 0, 3)) }}{{ count($iss->serial_numbers) > 3 ? ' +' . (count($iss->serial_numbers) - 3) : '' }}</div>
                                                        @endif
                                                    @endif
                                                </td>
                                                <td>
                                                    @if($iss->issue_type === 'standard')
                                                        <span class="badge bg-light text-success border border-success">{{ __('production.standard') }}</span>
                                                    @elseif($iss->issue_type === 'additional')
                                                        <span
                                                            class="badge bg-light text-warning border border-warning">{{ __('production.additional') }}</span>
                                                    @elseif($iss->issue_type === 'return')
                                                        <span class="badge bg-light text-danger border border-danger">{{ __('production.return') }}</span>
                                                    @elseif($iss->issue_type === 'rework' || $iss->rework_order_id)
                                                        <span class="badge bg-light text-info border border-info">Rework</span>
                                                    @else
                                                        <span class="badge bg-light text-dark">{{ $iss->issue_type }}</span>
                                                    @endif
                                                </td>
                                                <td>{{ $iss->user->name ?? 'System' }}</td>
                                                <td class="text-muted">{{ $iss->remarks ?? '—' }}</td>
                                            </tr>
                                        @empty
                                            @if($savedRemnants->isEmpty())
                                                <tr>
                                                    <td colspan="9" class="text-center py-5 text-muted">
                                                        <i
                                                            class="feather-info fs-20 d-block mb-2"></i>{{ __('production.no_issues_logged') }}
                                                    </td>
                                                </tr>
                                            @endif
                                        @endforelse
                                        @foreach($savedRemnants as $rem)
                                            <tr class="bg-soft-info">
                                                <td class="text-muted">{{ $rem['at']?->format('Y-m-d H:i') ?? '—' }}</td>
                                                <td class="fw-bold text-dark font-monospace fs-12">{{ $rem['sku'] ?: '—' }}</td>
                                                <td>{{ $rem['product_name'] }}</td>
                                                <td class="text-muted">{{ $rem['warehouse_name'] }}</td>
                                                <td class="text-center fw-bold text-danger">-{{ qty_format($rem['qty']) }}</td>
                                                <td class="fs-11">
                                                    <a href="{{ route('inventory.remnants.show', $rem['id']) }}" target="_blank" class="badge bg-soft-info text-info border border-info-subtle text-decoration-none font-monospace">{{ $rem['code'] }}</a>
                                                    <div class="text-muted fs-10 mt-0.5">{{ $rem['source_mode'] }} · -{{ format_currency($rem['value']) }}</div>
                                                </td>
                                                <td><span class="badge bg-light text-info border border-info">Offcut Saved</span></td>
                                                <td class="text-muted">—</td>
                                                <td class="text-muted">{{ $rem['notes'] ?: 'Reusable offcut credited back to inventory' }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                            @if($abnScraps->isNotEmpty())
                                <div class="fs-12 text-muted mt-2">
                                    <i class="feather-info me-1"></i>Abnormal scrap deduction of <strong class="text-danger font-monospace">-{{ format_currency($matBreakdown['abnormal_scrap_credit'] ?? 0) }}</strong> ({{ $abnScraps->count() }} record(s)) is also deducted from Net Material. View details under <a href="#vtab-scrap" onclick="document.getElementById('vtab-scrap-tab')?.click();return false;" class="fw-semibold">Scrap &amp; Rework</a>.
                                </div>
                            @endif
                        </div>

                        {{-- Tab 6: Progress Logs --}}
                        <div class="tab-pane fade {{ $activeTab === 'vtab-progress' ? 'show active' : '' }}" id="vtab-progress"
                            role="tabpanel" aria-labelledby="vtab-progress-tab">
                            {{-- KPI Summary Row --}}
                            <div class="row g-3 mb-4">
                                <div class="col-md-3">
                                    <div class="bg-light rounded p-3 text-center border">
                                        <div class="text-muted fs-11 text-uppercase fw-bold mb-1">
                                            {{ __('production.planned_target') }}
                                        </div>
                                        <h3 class="text-dark fw-bold mb-0">{{ number_format($order->quantity_ordered, 2) }}</h3>
                                    </div>
                                </div>
                                <div class="col-md-3">
                                    <div class="bg-soft-success rounded p-3 text-center border border-success">
                                        <div class="text-success fs-11 text-uppercase fw-bold mb-1">
                                            {{ __('production.actual_produced') }}
                                        </div>
                                        <h3 class="text-success fw-bold mb-0">{{ number_format($order->quantity_produced, 2) }}
                                        </h3>
                                    </div>
                                </div>
                                <div class="col-md-3">
                                    <div class="bg-soft-danger rounded p-3 text-center border border-danger">
                                        <div class="text-danger fs-11 text-uppercase fw-bold mb-1">
                                            {{ __('production.scrapped_qty') }}
                                        </div>
                                        <h3 class="text-danger fw-bold mb-0">{{ number_format($order->quantity_scrapped, 2) }}
                                        </h3>
                                    </div>
                                </div>
                                <div class="col-md-3">
                                    <div class="bg-soft-warning rounded p-3 text-center border border-warning">
                                        <div class="text-warning fs-11 text-uppercase fw-bold mb-1">
                                            {{ __('production.rejected_rework') }}
                                        </div>
                                        <h3 class="text-warning fw-bold mb-0">{{ number_format($order->quantity_rejected, 2) }}
                                        </h3>
                                    </div>
                                </div>
                            </div>

                            {{-- QU-03: this order's NCRs (operation QC, final QC, manual) --}}
                            @php $orderNcrCount = \App\Domains\Production\Models\ProductionNcr::where('tenant_id', $order->tenant_id)->where('production_order_id', $order->id)->count(); @endphp
                            <div class="mb-4 fs-13">
                                <span class="text-muted fw-semibold">NCRs:</span>
                                <a href="{{ route('production.ncrs.index', ['production_order_id' => $order->id]) }}" class="fw-bold {{ $orderNcrCount > 0 ? 'text-danger' : 'text-primary' }}">{{ $orderNcrCount }}</a>
                            </div>

                            <h5 class="fw-bold text-dark mb-3">{{ __('production.fg_receipts_log') }}</h5>
                            <div class="table-responsive">
                                <table class="erp-thin-table">
                                    <thead>
                                        <tr>
                                            <th style="width:18%">{{ __('production.receipt_date') }}</th>
                                            <th style="width:15%" class="text-center">{{ __('production.qty_received') }}</th>
                                            <th style="width:15%">{{ __('production.quality_status') }}</th>
                                            <th style="width:15%">{{ __('production.receiver') }}</th>
                                            <th>{{ __('production.remarks') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @forelse($order->receipts as $rec)
                                            <tr>
                                                <td class="text-muted">{{ $rec->received_at->format('Y-m-d H:i') }}</td>
                                                <td class="text-center fw-bold text-success">
                                                    {{ number_format($rec->quantity_received, 2) }}
                                                </td>
                                                <td>
                                                    @if($rec->quality_status === 'passed')
                                                        <span class="badge bg-success text-white">{{ __('production.passed') }}</span>
                                                    @elseif($rec->quality_status === 'quarantine')
                                                        <span class="badge bg-warning text-dark">{{ __('production.quarantine') }}</span>
                                                    @elseif($rec->quality_status === 'failed')
                                                        <span class="badge bg-danger text-white">{{ __('production.failed') }}</span>
                                                    @endif
                                                </td>
                                                <td>{{ $rec->user->name ?? 'System' }}</td>
                                                <td class="text-muted">{{ $rec->remarks ?? '—' }}</td>
                                            </tr>
                                        @empty
                                            <tr>
                                                <td colspan="5" class="text-center py-5 text-muted">
                                                    <i
                                                        class="feather-info fs-20 d-block mb-2"></i>{{ __('production.no_receipts_logged') }}
                                                </td>
                                            </tr>
                                        @endforelse
                                    </tbody>
                                </table>
                            </div>

                            <h5 class="fw-bold text-dark mt-4 mb-3">{{ __('production.daily_execution_logs') }}</h5>
                            <div class="table-responsive">
                                <table class="erp-thin-table">
                                    <thead>
                                        <tr>
                                            <th style="width:18%">{{ __('production.log_date') }}</th>
                                            <th style="width:25%">{{ __('production.operation_step') }}</th>
                                            <th style="width:12%" class="text-center">{{ __('production.qty_produced') }}</th>
                                            <th style="width:12%" class="text-center">{{ __('production.qty_rejected') }}</th>
                                            <th style="width:12%" class="text-center">{{ __('production.qty_scrapped') }}</th>
                                            <th style="width:10%" class="text-center">{{ __('production.time_spent') }}</th>
                                            <th style="width:10%">{{ __('production.logged_by') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @forelse($order->progressLogs as $log)
                                            <tr>
                                                <td class="text-muted">{{ $log->recorded_at->format('Y-m-d H:i') }}</td>
                                                <td>
                                                    <span class="fw-semibold text-dark">{{ $log->operation->name ?? '—' }}</span>
                                                    <small class="text-muted d-block font-monospace fs-10">Op:
                                                        {{ $log->operation->operation_number ?? '—' }}@if(($log->operation->bom_level ?? 1) > 1) · {{ $log->operation->sourceProduct?->name }} (L{{ $log->operation->bom_level }})@endif</small>
                                                </td>
                                                <td class="text-center text-success fw-bold">
                                                    {{ qty_format($log->quantity_produced) }}
                                                </td>
                                                <td class="text-center text-warning fw-bold">
                                                    {{ qty_format($log->quantity_rejected) }}
                                                </td>
                                                <td class="text-center text-danger fw-bold">
                                                    {{ qty_format($log->quantity_scrapped) }}
                                                </td>
                                                <td class="text-center">
                                                    {{ format_duration($log->setup_minutes_logged + $log->run_minutes_logged) }}
                                                </td>
                                                <td>{{ $log->user->name ?? 'Operator' }}</td>
                                            </tr>
                                        @empty
                                            <tr>
                                                <td colspan="7" class="text-center py-5 text-muted">
                                                    <i
                                                        class="feather-info fs-20 d-block mb-2"></i>{{ __('production.no_progress_logs_found') }}
                                                </td>
                                            </tr>
                                        @endforelse
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        {{-- Tab 7: Scrap & Rework --}}
                        <div class="tab-pane fade {{ $activeTab === 'vtab-scrap' ? 'show active' : '' }}" id="vtab-scrap"
                            role="tabpanel" aria-labelledby="vtab-scrap-tab">
                            {{-- Horizontal Sub-tabs Navigation --}}
                            <x-ui.horizontal-tabs id="scrapReworkSubTabs" class="mb-4" :tabs="[
            ['id' => 'inspections-subtab', 'label' => __('production.quality_inspections'), 'active' => true, 'icon' => 'feather-shield-check text-primary'],
            ['id' => 'scrap-subtab', 'label' => __('production.scrap_log_entries'), 'active' => false, 'icon' => 'feather-trash-2 text-danger'],
            ['id' => 'offcuts-subtab', 'label' => 'Reusable Offcuts / Remnants', 'active' => false, 'icon' => 'feather-scissors text-success'],
            ['id' => 'rework-subtab', 'label' => __('production.rework_events_track'), 'active' => false, 'icon' => 'feather-refresh-cw text-warning']
        ]" />

                            <div class="tab-content border-0 p-0" id="scrapReworkSubTabsContent">
                                {{-- Quality Inspections Sub-tab --}}
                                <div class="tab-pane fade show active" id="inspections-subtab" role="tabpanel"
                                    aria-labelledby="inspections-subtab-tab">
                                    @php
                                        $orderInspections = \App\Domains\Production\Models\ProductionQualityInspection::where('production_order_id', $order->id)->latest()->get();
                                    @endphp
                                    <div class="table-responsive">
                                        <table class="erp-thin-table">
                                            <thead>
                                                <tr>
                                                    <th style="width:15%">{{ __('production.date_time') }}</th>
                                                    <th style="width:20%">{{ __('production.inspection_hash') }}</th>
                                                    <th style="width:25%">{{ __('production.operation') }}</th>
                                                    <th style="width:10%" class="text-center">{{ __('production.inspected') }}</th>
                                                    <th style="width:10%" class="text-center">{{ __('production.passed') }}</th>
                                                    <th style="width:10%" class="text-center">{{ __('production.failed') }}</th>
                                                    <th style="width:10%">{{ __('production.result') }}</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @forelse($orderInspections as $insp)
                                                    <tr>
                                                        <td class="text-muted">
                                                             {{ \Carbon\Carbon::parse($insp->inspected_at ?? $insp->created_at)->format('Y-m-d H:i') }}
                                                        </td>
                                                        <td class="fw-bold font-monospace text-primary">
                                                            {{ $insp->inspection_number }}
                                                        </td>
                                                        <td>{{ $insp->operation ? $insp->operation->name : __('production.order_header') }}</td>
                                                        <td class="text-center fw-bold">
                                                            {{ number_format($insp->inspected_quantity, 0) }}
                                                        </td>
                                                        <td class="text-center text-success fw-bold">
                                                            {{ number_format($insp->passed_qty, 0) }}
                                                        </td>
                                                        <td class="text-center text-danger fw-bold">
                                                            {{ number_format($insp->failed_qty, 0) }}
                                                        </td>
                                                        <td>
                                                            @if($insp->result === 'passed')
                                                                <span class="badge bg-success text-white">{{ __('production.passed') }}</span>
                                                            @elseif($insp->result === 'partially_passed')
                                                                <span class="badge bg-warning text-dark">{{ __('production.partially_passed') }}</span>
                                                            @else
                                                                <span class="badge bg-danger text-white">{{ __('production.failed') }}</span>
                                                            @endif
                                                        </td>
                                                    </tr>
                                                @empty
                                                    <tr>
                                                        <td colspan="7" class="text-center py-4 text-muted">{{ __('production.no_inspections_recorded') }}</td>
                                                    </tr>
                                                @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                </div>

                                {{-- Scrap Logs Sub-tab --}}
                                <div class="tab-pane fade" id="scrap-subtab" role="tabpanel" aria-labelledby="scrap-subtab-tab">
                                    <div class="table-responsive">
                                        <table class="erp-thin-table">
                                            <thead>
                                                <tr>
                                                    <th style="width:15%">{{ __('production.date') }}</th>
                                                    <th style="width:25%">{{ __('production.item_component') }}</th>
                                                    <th style="width:16%" class="text-center">{{ __('production.scrap_quantity') }} / Dimensions</th>
                                                    <th style="width:24%">{{ __('production.reason') }}</th>
                                                    <th style="width:20%">{{ __('production.status') }}</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @php
                                                    $scrapIdsForOrder = $order->scraps->pluck('id')->all();
                                                    $scrapStocksByOrigin = !empty($scrapIdsForOrder)
                                                        ? \App\Domains\Inventory\Models\ScrapStock::where('tenant_id', $order->tenant_id)
                                                            ->whereIn('origin_type', [
                                                                \App\Domains\Inventory\Models\ScrapStock::ORIGIN_MES_PROCESS,
                                                                \App\Domains\Inventory\Models\ScrapStock::ORIGIN_PRODUCTION_NCR,
                                                            ])
                                                            ->whereIn('origin_id', $scrapIdsForOrder)
                                                            ->get()
                                                            ->keyBy('origin_id')
                                                        : collect();
                                                @endphp
                                                @forelse($order->scraps as $scr)
                                                    @php
                                                        $sStock = $scrapStocksByOrigin->get($scr->id);
                                                        $sNcr = $scr->ncr_id ? $scr->ncr : null;
                                                    @endphp
                                                    <tr>
                                                        <td class="text-muted">{{ $scr->recorded_at->format('m-d H:i') }}</td>
                                                        <td>
                                                            <span
                                                                class="fw-bold text-dark">{{ $scr->product ? $scr->product->sku : 'Finished Good' }}</span>
                                                            @if($scr->operation)
                                                                <div class="text-muted fs-11">Op:
                                                                    {{ $scr->operation->operation_number }}
                                                                </div>
                                                            @endif
                                                            <div class="d-flex flex-wrap gap-1 mt-1">
                                                                @if($sNcr)
                                                                    <a href="{{ route('production.ncrs.show', $sNcr->id) }}" target="_blank" class="badge bg-soft-danger text-danger border border-danger-subtle text-decoration-none font-monospace fs-10">{{ $sNcr->ncr_number }}</a>
                                                                @elseif($scr->scrap_type)
                                                                    <span class="badge bg-light text-secondary border fs-10">{{ str_replace('_', ' ', ucfirst($scr->scrap_type)) }}</span>
                                                                @endif
                                                                @if($scr->source_mode && !$sNcr)
                                                                    <span class="badge bg-soft-secondary text-secondary fs-10 font-monospace">{{ $scr->source_mode }}</span>
                                                                @endif
                                                            </div>
                                                        </td>
                                                        <td class="text-center">
                                                            @if($scr->measurement_type === 'linear' && $scr->length)
                                                                <div class="fw-bold text-danger">{{ number_format($scr->length, 1) }} mm</div>
                                                                @if($scr->pieces > 1)
                                                                    <div class="text-muted fs-11">({{ $scr->pieces }} pcs)</div>
                                                                @endif
                                                                <div class="text-muted fs-10 font-monospace">{{ number_format($scr->quantity, 3) }} {{ $scr->product?->uom?->code ?? 'MTR' }}</div>
                                                            @elseif($scr->measurement_type === 'sheet' && $scr->length)
                                                                <div class="fw-bold text-danger">{{ number_format($scr->length, 0) }} &times; {{ number_format($scr->width, 0) }} mm</div>
                                                                @if($scr->thickness)
                                                                    <div class="text-muted fs-11">Thk: {{ $scr->thickness }}mm</div>
                                                                @endif
                                                                <div class="text-muted fs-10 font-monospace">{{ number_format($scr->quantity, 3) }} {{ $scr->product?->uom?->code ?? 'SQM' }}</div>
                                                            @elseif($scr->measurement_type === 'weight' && $scr->weight)
                                                                <div class="fw-bold text-danger">{{ number_format($scr->weight, 3) }} {{ $scr->weight_unit ?? 'kg' }}</div>
                                                                <div class="text-muted fs-10 font-monospace">{{ number_format($scr->quantity, 3) }} {{ $scr->product?->uom?->code ?? 'KG' }}</div>
                                                            @else
                                                                <div class="fw-bold text-danger">{{ number_format($scr->quantity, 2) }} {{ $scr->product?->uom?->code ?? '' }}</div>
                                                                @if(($scr->pieces ?? 0) > 1)
                                                                    <div class="text-muted fs-11">({{ $scr->pieces }} pcs)</div>
                                                                @endif
                                                            @endif
                                                        </td>
                                                        <td class="text-muted fs-12">{{ $scr->reason ?? '—' }}</td>
                                                        <td>
                                                            @if($sStock)
                                                                @php
                                                                    $sBadge = match($sStock->status) {
                                                                        \App\Domains\Inventory\Models\ScrapStock::STATUS_DISPOSED => 'bg-soft-success text-success border border-success-subtle',
                                                                        \App\Domains\Inventory\Models\ScrapStock::STATUS_PARTIAL => 'bg-soft-info text-info border border-info-subtle',
                                                                        default => 'bg-soft-warning text-warning border border-warning-subtle',
                                                                    };
                                                                    $sVal = round((float) $sStock->initial_qty * (float) $sStock->unit_cost, 2);
                                                                @endphp
                                                                <span class="badge {{ $sBadge }} fw-semibold fs-11">{{ $sStock->statusLabel() }}</span>
                                                                <div class="fs-10 font-monospace mt-1">
                                                                    <a href="{{ route('inventory.scrap.index') }}" target="_blank" class="text-primary text-decoration-none">{{ $sStock->scrap_code }}</a>
                                                                </div>
                                                                <div class="fs-10 text-muted mt-0.5">
                                                                    {{ ucfirst($sStock->cost_classification ?? 'abnormal') }} · {{ format_currency($sVal) }}
                                                                </div>
                                                            @else
                                                                <span class="badge bg-light text-secondary border fw-semibold fs-11">Logged</span>
                                                            @endif
                                                        </td>
                                                    </tr>
                                                @empty
                                                    <tr>
                                                        <td colspan="5" class="text-center py-4 text-muted">
                                                            {{ __('production.no_scrap_logged') }}
                                                        </td>
                                                    </tr>
                                                @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                </div>

                                {{-- Reusable Offcuts / Remnants Sub-tab --}}
                                <div class="tab-pane fade" id="offcuts-subtab" role="tabpanel" aria-labelledby="offcuts-subtab-tab">
                                    @php
                                        $orderRemnants = \App\Domains\Inventory\Models\InventoryRemnant::where('source_production_order_id', $order->id)
                                            ->with(['product.uom', 'warehouse'])
                                            ->latest()
                                            ->get();
                                    @endphp
                                    <div class="table-responsive">
                                        <table class="erp-thin-table">
                                            <thead>
                                                <tr>
                                                    <th style="width:15%">Remnant Code</th>
                                                    <th style="width:22%">Product / Material</th>
                                                    <th style="width:10%">Type</th>
                                                    <th style="width:18%">Physical Measurements</th>
                                                    <th style="width:12%">Available</th>
                                                    <th style="width:13%">Storage Location</th>
                                                    <th style="width:10%" class="text-end">Status</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @forelse($orderRemnants as $rem)
                                                    <tr>
                                                        <td>
                                                            <a href="{{ route('inventory.remnants.show', $rem->id) }}" class="fw-bold text-primary font-monospace" target="_blank">
                                                                 {{ $rem->remnant_code }}
                                                            </a>
                                                            <div class="text-muted fs-11">{{ $rem->created_at->format('m-d H:i') }}</div>
                                                        </td>
                                                        <td>
                                                            <span class="fw-bold text-dark">{{ $rem->product?->name ?? '—' }}</span>
                                                            <div class="text-muted fs-11 font-monospace">{{ $rem->product?->sku ?? '' }}</div>
                                                        </td>
                                                        <td>
                                                            <span class="badge bg-secondary-subtle text-secondary text-uppercase fs-10">
                                                                {{ $rem->measurement_type }}
                                                            </span>
                                                        </td>
                                                        <td>
                                                            @if($rem->measurement_type === 'linear')
                                                                <span class="fw-bold text-dark">{{ number_format($rem->current_length, 1) }} mm</span>
                                                                @if($rem->pieces > 1) <span class="text-muted">({{ $rem->pieces }} pcs)</span> @endif
                                                            @elseif($rem->measurement_type === 'sheet')
                                                                <span class="fw-bold text-dark">{{ number_format($rem->current_length, 0) }} &times; {{ number_format($rem->current_width, 0) }} mm</span>
                                                                @if($rem->thickness) <span class="text-muted">({{ $rem->thickness }}mm)</span> @endif
                                                            @elseif($rem->measurement_type === 'weight')
                                                                <span class="fw-bold text-dark">{{ number_format($rem->weight, 3) }} {{ $rem->weight_unit }}</span>
                                                            @else
                                                                <span class="fw-bold text-dark">{{ $rem->pieces }} pcs</span>
                                                            @endif
                                                            <div class="fs-11 text-muted">{{ number_format($rem->current_quantity, 3) }} {{ $rem->product?->uom?->code ?? 'canonical' }}</div>
                                                        </td>
                                                        <td>
                                                            @if($rem->measurement_type === 'linear')
                                                                <span class="fw-bold text-success">{{ number_format($rem->available_length, 1) }} mm</span>
                                                            @else
                                                                <span class="fw-bold text-success">{{ number_format($rem->available_quantity, 3) }} {{ $rem->product?->uom?->code ?? '' }}</span>
                                                            @endif
                                                            @if($rem->reserved_quantity > 0)
                                                                <div class="fs-10 text-warning">Res: {{ number_format($rem->reserved_quantity, 2) }}</div>
                                                            @endif
                                                        </td>
                                                        <td>
                                                            <div class="text-dark">{{ $rem->warehouse?->name ?? 'Default Store' }}</div>
                                                            @if($rem->warehouse_location)
                                                                <span class="badge bg-light text-dark border fs-10"><i class="feather-map-pin me-1"></i>{{ $rem->warehouse_location }}</span>
                                                            @endif
                                                        </td>
                                                        <td class="text-end">
                                                            @php
                                                                $rBadge = match($rem->status) {
                                                                    'available'            => 'bg-success text-white',
                                                                    'partially_reserved'   => 'bg-warning text-dark',
                                                                    'fully_reserved'       => 'bg-info text-white',
                                                                    'consumed'             => 'bg-secondary text-white',
                                                                    'scrapped'             => 'bg-danger text-white',
                                                                    default                => 'bg-dark text-white',
                                                                };
                                                            @endphp
                                                            <span class="badge {{ $rBadge }} fs-10 text-uppercase">{{ str_replace('_', ' ', $rem->status) }}</span>
                                                        </td>
                                                    </tr>
                                                @empty
                                                    <tr>
                                                        <td colspan="7" class="text-center py-4 text-muted">
                                                            <i class="feather-scissors fs-18 d-block mb-1 opacity-50"></i>
                                                            No reusable offcuts or remnants recorded for this order yet.
                                                        </td>
                                                    </tr>
                                                @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                </div>

                                {{-- Rework Events Sub-tab --}}
                                <div class="tab-pane fade" id="rework-subtab" role="tabpanel"
                                    aria-labelledby="rework-subtab-tab">
                                    <div class="table-responsive">
                                        <table class="erp-thin-table">
                                            <thead>
                                                <tr>
                                                    <th style="width:20%">{{ __('production.date') }}</th>
                                                    <th style="width:25%">{{ __('production.operation') }}</th>
                                                    <th style="width:12%" class="text-center">{{ __('production.ordered_qty') }}
                                                    </th>
                                                    <th style="width:15%">{{ __('production.status') }}</th>
                                                    <th>{{ __('production.reason') }}</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @forelse($order->reworks as $rew)
                                                    <tr>
                                                        <td class="text-muted">{{ $rew->recorded_at->format('m-d H:i') }}</td>
                                                        <td class="fw-bold text-dark">
                                                            {{ $rew->operation ? $rew->operation->operation_number : 'Header Order' }}
                                                        </td>
                                                        <td class="text-center text-warning fw-bold">
                                                            {{ number_format($rew->quantity, 2) }}
                                                        </td>
                                                        <td>
                                                            @if($rew->status === 'completed')
                                                                <span class="badge bg-success text-white">Resolved (Recovered)</span>
                                                            @elseif($rew->status === 'failed')
                                                                <span class="badge bg-danger text-white">Failed (Scrapped)</span>
                                                            @elseif($rew->status === 'cancelled')
                                                                <span class="badge bg-secondary text-white">Cancelled</span>
                                                            @else
                                                                <span class="badge bg-warning text-dark">Rework Pending</span>
                                                            @endif
                                                        </td>
                                                        <td class="text-muted fs-12">{{ $rew->reason ?? '—' }}</td>
                                                    </tr>
                                                @empty
                                                    <tr>
                                                        <td colspan="5" class="text-center py-4 text-muted">
                                                            {{ __('production.no_reworks_tracked') }}
                                                        </td>
                                                    </tr>
                                                @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>

                        {{-- Tab: Routing Variance --}}
                        <div class="tab-pane fade {{ $activeTab === 'vtab-variance' ? 'show active' : '' }}" id="vtab-variance"
                            role="tabpanel" aria-labelledby="vtab-variance-tab">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h5 class="fw-bold text-dark mb-0"><i class="feather-bar-chart-2 me-2 text-primary"></i>{{ __('production.routing_execution_variance') }}</h5>
                                @if(!empty($varianceAnalysis['recommendations']))
                                    <span class="badge bg-soft-warning text-dark border border-warning-subtle px-2 py-1"><i
                                            class="feather-info me-1"></i>{{ count($varianceAnalysis['recommendations']) }}
                                        {{ __('production.recommendations_found') }}</span>
                                @endif
                            </div>

                            <div class="row g-3 mb-4">
                                <div class="col-md-3">
                                    <div class="bg-light rounded p-3 text-center border">
                                        <span class="text-muted fs-11 text-uppercase d-block mb-1">{{ __('production.planned_quantity') }}</span>
                                        <span
                                            class="fw-bold text-dark fs-16">{{ format_decimal($varianceAnalysis['planned_quantity'] ?? $order->quantity_ordered, 4) }}</span>
                                    </div>
                                </div>
                                <div class="col-md-3">
                                    <div class="bg-light rounded p-3 text-center border">
                                        <span class="text-muted fs-11 text-uppercase d-block mb-1">{{ __('production.actual_produced') }}</span>
                                        <span
                                            class="fw-bold text-success fs-16">{{ format_decimal($varianceAnalysis['actual_quantity'] ?? $order->quantity_produced, 4) }}</span>
                                    </div>
                                </div>
                                <div class="col-md-3">
                                    <div class="bg-light rounded p-3 text-center border">
                                        <span class="text-muted fs-11 text-uppercase d-block mb-1">{{ __('production.total_planned_runtime') }}</span>
                                        <span
                                            class="fw-bold text-dark fs-16">{{ format_duration((float) ($varianceAnalysis['total_planned_runtime_minutes'] ?? 0)) }}</span>
                                    </div>
                                </div>
                                <div class="col-md-3">
                                    <div class="bg-light rounded p-3 text-center border">
                                        <span class="text-muted fs-11 text-uppercase d-block mb-1">{{ __('production.total_actual_runtime') }}</span>
                                        <span
                                            class="fw-bold text-primary fs-16">{{ format_duration((float) ($varianceAnalysis['total_actual_runtime_minutes'] ?? 0)) }}</span>
                                    </div>
                                </div>
                            </div>

                            @if(!empty($varianceAnalysis['recommendations']))
                                <div class="card border border-warning bg-soft-warning mb-4">
                                    <div class="card-body p-3">
                                        <h6 class="fw-bold text-warning-emphasis mb-2"><i class="feather-lightbulb me-2"></i>{{ __('production.routing_master_recommendations') }}</h6>
                                        <p class="fs-12 text-dark mb-2">{{ __('production.routing_recommendations_desc') }}</p>
                                        <ul class="mb-0 ps-3 fs-13 text-dark">
                                            @foreach($varianceAnalysis['recommendations'] as $rec)
                                                <li class="mb-1">
                                                    <strong>{{ $rec['type'] ?? 'Recommendation' }}:</strong>
                                                    {{ $rec['message'] ?? $rec['reason'] ?? '' }}
                                                    @if(!empty($rec['action']) && $rec['action'] === 'CREATE_DRAFT_ECO')
                                                        <a href="{{ route('production.ecos.create', ['routing_id' => $varianceAnalysis['routing_id'] ?? $order->routing_id, 'bom_id' => $order->bom_id, 'change_type' => \App\Domains\Production\Models\ProductionEco::CHANGE_TYPE_ROUTING]) }}"
                                                            class="btn btn-xs btn-outline-primary ms-2 py-0 fs-11">{{ __('production.create_draft_eco') }}</a>
                                                    @endif
                                                </li>
                                            @endforeach
                                        </ul>
                                    </div>
                                </div>
                            @endif

                            <h6 class="fw-bold text-dark mb-3">{{ __('production.operation_variance_details') }}</h6>
                            <div class="table-responsive">
                                <table class="table table-striped align-middle fs-12">
                                    <thead class="table-light">
                                        <tr>
                                            <th>{{ __('production.op_hash') }}</th>
                                            <th>{{ __('production.operation_name') }}</th>
                                            <th class="text-end">{{ __('production.planned_time') }}</th>
                                            <th class="text-end">{{ __('production.actual_time') }}</th>
                                            <th class="text-end">{{ __('production.time_variance') }}</th>
                                            <th class="text-end">{{ __('production.scrap_qty') }}</th>
                                            <th class="text-end">{{ __('production.rework_qty') }}</th>
                                            <th class="text-center">{{ __('production.execution_classification') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @forelse(($varianceAnalysis['operation_variances'] ?? $varianceAnalysis['operations'] ?? []) as $opVar)
                                            @php
                                                $opTVar = (float) ($opVar['time_variance_minutes'] ?? $opVar['total_time_variance'] ?? 0);
                                                $opTSign = $opTVar > 0 ? '+' : ($opTVar < 0 ? '-' : '');
                                            @endphp
                                            <tr>
                                                <td class="fw-bold">{{ $opVar['sequence'] ?? '—' }}</td>
                                                <td class="fw-semibold text-dark">
                                                    {{ $opVar['operation_name'] ?? $opVar['name'] ?? 'Operation' }}
                                                </td>
                                                <td class="text-end">
                                                    {{ format_duration((float) ($opVar['planned_time_minutes'] ?? $opVar['planned_total_time'] ?? 0)) }}
                                                </td>
                                                <td class="text-end">
                                                    {{ format_duration((float) ($opVar['actual_time_minutes'] ?? $opVar['actual_total_time'] ?? 0)) }}
                                                </td>
                                                <td
                                                    class="text-end fw-bold {{ $opTVar > 0 ? 'text-danger' : 'text-success' }}">
                                                    {{ $opTSign }}{{ format_duration(abs($opTVar)) }}
                                                </td>
                                                <td class="text-end text-danger">
                                                    {{ format_decimal($opVar['scrap_qty'] ?? $opVar['scrap_quantity'] ?? 0, 4) }}
                                                </td>
                                                <td class="text-end text-warning">
                                                    {{ format_decimal($opVar['rework_qty'] ?? $opVar['rework_quantity'] ?? 0, 4) }}
                                                </td>
                                                <td class="text-center">
                                                    <span
                                                        class="badge bg-soft-info text-info">{{ $opVar['execution_classification'] ?? 'NORMAL' }}</span>
                                                </td>
                                            </tr>
                                        @empty
                                            <tr>
                                                <td colspan="8" class="text-center text-muted py-3">{{ __('production.no_operation_variance') }}</td>
                                            </tr>
                                        @endforelse
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        {{-- Tab: Planning Risk Analysis --}}
                        <div class="tab-pane fade {{ $activeTab === 'vtab-risk' ? 'show active' : '' }}" id="vtab-risk"
                            role="tabpanel" aria-labelledby="vtab-risk-tab">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h5 class="fw-bold text-dark mb-0"><i class="feather-alert-circle me-2 text-danger"></i>{{ __('production.planning_risk_analysis_vectors') }}</h5>
                                <div>
                                    @php
                                        $riskLevel = $riskAnalysis['overall_risk'] ?? 'ON_TRACK';
                                        $riskBadgeClass = match ($riskLevel) {
                                            'CRITICAL' => 'bg-danger',
                                            'HIGH' => 'bg-warning text-dark',
                                            'MEDIUM' => 'bg-info text-dark',
                                            'LOW' => 'bg-secondary',
                                            default => 'bg-success',
                                        };
                                        $riskLabel = match ($riskLevel) {
                                            'CRITICAL' => __('production.risk_critical'),
                                            'HIGH' => __('production.risk_high'),
                                            'MEDIUM' => __('production.risk_medium'),
                                            'LOW' => __('production.risk_low'),
                                            default => __('production.risk_on_track'),
                                        };
                                    @endphp
                                    <span class="badge {{ $riskBadgeClass }} fs-13 px-3 py-2">{{ __('production.overall_risk') }}:
                                        {{ $riskLabel }}</span>
                                </div>
                            </div>

                            @if(!empty($riskAnalysis['exceptions']))
                                <div class="row g-3 mb-4">
                                    @foreach($riskAnalysis['exceptions'] as $exc)
                                        <div class="col-md-6">
                                            <div class="card border shadow-sm h-100 p-3">
                                                <div class="d-flex justify-content-between align-items-center mb-2">
                                                    <span class="fw-bold text-dark fs-13"><i
                                                            class="feather-alert-triangle me-1 text-warning"></i>{{ str_replace('_', ' ', $exc['type'] ?? 'Risk') }}</span>
                                                    @php
                                                        $sev = $exc['severity'] ?? 'HIGH';
                                                        $sevLabel = match($sev) {
                                                            'CRITICAL' => __('production.risk_critical'),
                                                            'HIGH' => __('production.risk_high'),
                                                            'MEDIUM' => __('production.risk_medium'),
                                                            'LOW' => __('production.risk_low'),
                                                            default => $sev,
                                                        };
                                                    @endphp
                                                    <span
                                                        class="badge bg-soft-danger text-danger fs-11">{{ $sevLabel }}</span>
                                                </div>
                                                <p class="fs-12 text-dark mb-2">{{ $exc['message'] ?? $exc['reason'] ?? '' }}</p>
                                                @php
                                                    $actionText = $exc['recommendation'] ?? $exc['recommended_action'] ?? null;
                                                @endphp
                                                @if(!empty($actionText))
                                                    <div class="bg-light p-2 rounded fs-11 text-muted">
                                                        <strong>{{ __('production.recommended_action') }}:</strong>
                                                        {{ str_replace('_', ' ', $actionText) }}
                                                    </div>
                                                @endif
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            @else
                                <div class="alert alert-success border-success bg-soft-success p-4 text-center my-3">
                                    <i class="feather-check-circle fs-32 text-success d-block mb-2"></i>
                                    <h6 class="fw-bold text-success mb-1">{{ __('production.no_active_planning_risks') }}</h6>
                                    <p class="fs-12 text-dark mb-0">{{ __('production.clean_planning_risk_vectors_desc') }}</p>
                                </div>
                            @endif
                        </div>

                        {{-- Tab: Cost Analysis --}}
                        <div class="tab-pane fade {{ $activeTab === 'vtab-cost' ? 'show active' : '' }}" id="vtab-cost"
                            role="tabpanel" aria-labelledby="vtab-cost-tab">
                            {{-- Cost KPI Row --}}
                            <div class="row g-3 mb-4">
                                <div class="col-md-4">
                                    <div class="bg-light rounded p-4 text-center border">
                                        <span
                                            class="text-muted fs-11 text-uppercase fw-bold">{{ __('production.total_planned_cost') }}</span>
                                        <h2 class="text-dark fw-bold mt-2 mb-0">
                                            {{ format_currency($costs['totals']['planned'], 4) }}
                                        </h2>
                                    </div>
                                </div>
                                <div class="col-md-4">
                                    <div class="bg-light rounded p-4 text-center border">
                                        <span
                                            class="text-muted fs-11 text-uppercase fw-bold">{{ __('production.total_actual_cost') }}</span>
                                        <h2 class="text-dark fw-bold mt-2 mb-0">
                                            {{ format_currency($costs['totals']['actual'], 4) }}
                                        </h2>
                                        @if(abs((float) ($finalCostingSummary['totals']['manual'] ?? 0)) > 0)
                                            <div class="fs-11 text-primary fw-semibold mt-1">
                                                {{ __('production.final_cost') }}: {{ format_currency($finalCostingSummary['totals']['final'], 4) }}
                                            </div>
                                        @endif
                                    </div>
                                </div>
                                <div class="col-md-4">
                                    @php $vVal = $costs['totals']['variance']; @endphp
                                    <div
                                        class="bg-light rounded p-4 text-center border {{ $vVal > 0 ? 'border-danger' : ($vVal < 0 ? 'border-success' : '') }}">
                                        <span
                                            class="text-muted fs-11 text-uppercase fw-bold">{{ __('production.variance') }}</span>
                                        <h2
                                            class="fw-bold mt-2 mb-0 {{ $vVal > 0 ? 'text-danger' : ($vVal < 0 ? 'text-success' : 'text-muted') }}">
                                            {{ format_currency($vVal, 4) }}
                                            <span
                                                class="fs-12 fw-normal">({{ $costs['totals']['variance_percentage'] }}%)</span>
                                        </h2>
                                    </div>
                                </div>
                            </div>

                            <h5 class="fw-bold text-dark mb-3">{{ __('production.variance_analysis_matrix') }}</h5>
                            <div class="table-responsive">
                                <table class="erp-thin-table">
                                    <thead>
                                        <tr>
                                            <th style="width:35%">{{ __('production.cost_element') }}</th>
                                            <th style="width:20%" class="text-end">{{ __('production.planned_cost') }}</th>
                                            <th style="width:20%" class="text-end">{{ __('production.actual_cost') }}</th>
                                            <th style="width:25%" class="text-end">{{ __('production.variance') }}
                                                ({{ active_currency_symbol() }} / %)</th>
                                        </tr>
                                    </thead>

                                    <tbody>
                                        @foreach([
                                                ['label' => __('production.material_costs'), 'key' => 'material'],
                                                ['label' => __('production.labor_cost'), 'key' => 'labor'],
                                                ['label' => __('production.machine_utilization_cost'), 'key' => 'machine'],
                                                ['label' => __('production.subcontract_cost'), 'key' => 'subcontract'],
                                                ['label' => __('production.work_center_overhead'), 'key' => 'overhead'],
                                            ] as $row)
                                                @php $rowCost = $costs[$row['key']] ?? ['planned' => 0.0, 'actual' => 0.0, 'variance' => 0.0]; @endphp
                                                <tr>
                                                    <td class="fw-bold text-dark">
                                                        {{ $row['label'] }}
                                                        @if($row['key'] === 'material' && !empty($costs['material_breakdown']) && ($costs['material_breakdown']['returned'] > 0 || $costs['material_breakdown']['remnant_credit'] > 0 || $costs['material_breakdown']['abnormal_scrap_credit'] > 0))
                                                            @php $mb = $costs['material_breakdown']; @endphp
                                                            <div class="fw-normal text-muted fs-10 font-monospace mt-0.5">
                                                                Gross {{ format_currency($mb['gross_issued']) }}
                                                                @if($mb['returned'] > 0) − Ret {{ format_currency($mb['returned']) }} @endif
                                                                @if($mb['remnant_credit'] > 0) − Offcut {{ format_currency($mb['remnant_credit']) }} @endif
                                                                @if($mb['abnormal_scrap_credit'] > 0) − Scrap {{ format_currency($mb['abnormal_scrap_credit']) }} @endif
                                                            </div>
                                                        @endif
                                                    </td>
                                                    <td class="text-end">{{ format_currency($rowCost['planned'], 4) }}</td>
                                                    <td class="text-end">{{ format_currency($rowCost['actual'], 4) }}</td>
                                                    <td
                                                        class="text-end fw-bold {{ $rowCost['variance'] > 0 ? 'text-danger' : 'text-success' }}">
                                                        {{ format_currency($rowCost['variance'], 4) }}
                                                    </td>
                                                </tr>
                                        @endforeach
                                        <tr class="table-light">
                                            <td class="fw-bold text-dark text-uppercase fs-12">{{ __('production.total_cost') }}
                                            </td>
                                            <td class="text-end fw-bold text-dark">
                                                {{ format_currency($costs['totals']['planned'], 4) }}
                                            </td>
                                            <td class="text-end fw-bold text-dark">
                                                {{ format_currency($costs['totals']['actual'], 4) }}
                                            </td>
                                            <td
                                                class="text-end fw-bold {{ $costs['totals']['variance'] > 0 ? 'text-danger' : 'text-success' }}">
                                                {{ format_currency($costs['totals']['variance'], 4) }}
                                                ({{ $costs['totals']['variance_percentage'] }}%)
                                            </td>

                                        </tr>
                                    </tbody>
                                </table>
                            </div>

                            {{-- Final Manufacturing Cost Summary (Automatic + Manual Adjustments) --}}
                            <h5 class="fw-bold text-dark mt-5 mb-3"><i class="feather-pie-chart text-primary me-2"></i>
                                {{ __('production.final_cost_breakdown') }}
                            </h5>
                            <div class="table-responsive">
                                <table class="erp-thin-table">
                                    <thead>
                                        <tr>
                                            <th style="width:25%">{{ __('production.cost_component') }}</th>
                                            <th style="width:25%" class="text-end">{{ __('production.automatic_cost') }}</th>
                                            <th style="width:25%" class="text-end">{{ __('production.manual_adjustments') }}
                                            </th>
                                            <th style="width:25%" class="text-end">{{ __('production.final_cost') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr>
                                            <td class="fw-bold text-dark">{{ __('production.material_costs') }}</td>
                                            <td class="text-end">{{ format_currency($finalCostingSummary['material']['auto'], 4) }}
                                            </td>
                                            <td class="text-end text-warning fw-semibold">
                                                {{ format_currency($finalCostingSummary['material']['manual'], 4) }}
                                            </td>
                                            <td class="text-end fw-bold text-dark">
                                                {{ format_currency($finalCostingSummary['material']['final'], 4) }}
                                            </td>
                                        </tr>
                                        <tr>
                                            <td class="fw-bold text-dark">{{ __('production.labor_cost') }}</td>
                                            <td class="text-end">{{ format_currency($finalCostingSummary['labor']['auto'], 4) }}
                                            </td>
                                            <td class="text-end text-warning fw-semibold">
                                                {{ format_currency($finalCostingSummary['labor']['manual'], 4) }}
                                            </td>
                                            <td class="text-end fw-bold text-dark">
                                                {{ format_currency($finalCostingSummary['labor']['final'], 4) }}
                                            </td>
                                        </tr>
                                        <tr>
                                            <td class="fw-bold text-dark">{{ __('production.machine_utilization_cost') }}</td>
                                            <td class="text-end">{{ format_currency($finalCostingSummary['machine']['auto'], 4) }}
                                            </td>
                                            <td class="text-end text-warning fw-semibold">
                                                {{ format_currency($finalCostingSummary['machine']['manual'], 4) }}
                                            </td>
                                            <td class="text-end fw-bold text-dark">
                                                {{ format_currency($finalCostingSummary['machine']['final'], 4) }}
                                            </td>
                                        </tr>
                                        <tr>
                                            <td class="fw-bold text-dark">{{ __('production.subcontract_cost') }}</td>
                                            <td class="text-end">{{ format_currency($finalCostingSummary['subcontract']['auto'] ?? 0, 4) }}
                                            </td>
                                            <td class="text-end text-warning fw-semibold">
                                                {{ format_currency($finalCostingSummary['subcontract']['manual'] ?? 0, 4) }}
                                            </td>
                                            <td class="text-end fw-bold text-dark">
                                                {{ format_currency($finalCostingSummary['subcontract']['final'] ?? 0, 4) }}
                                            </td>
                                        </tr>
                                        <tr>
                                            <td class="fw-bold text-dark">{{ __('production.work_center_overhead') }}</td>
                                            <td class="text-end">{{ format_currency($finalCostingSummary['overhead']['auto'], 4) }}
                                            </td>
                                            <td class="text-end text-warning fw-semibold">
                                                {{ format_currency($finalCostingSummary['overhead']['manual'], 4) }}
                                            </td>
                                            <td class="text-end fw-bold text-dark">
                                                {{ format_currency($finalCostingSummary['overhead']['final'], 4) }}
                                            </td>
                                        </tr>
                                        <tr>
                                            <td class="fw-bold text-dark">{{ __('production.other_uncategorized_expenses') }}
                                            </td>
                                            <td class="text-end text-muted">{{ format_currency(0, 4) }}</td>
                                            <td class="text-end text-warning fw-semibold">
                                                {{ format_currency($finalCostingSummary['other']['manual'], 4) }}
                                            </td>
                                            <td class="text-end fw-bold text-dark">
                                                {{ format_currency($finalCostingSummary['other']['final'], 4) }}
                                            </td>
                                        </tr>
                                        <tr class="table-light">
                                            <td class="fw-bold text-dark text-uppercase fs-12">
                                                {{ __('production.total_manufacturing_cost') }}
                                            </td>
                                            <td class="text-end fw-bold text-dark">
                                                {{ format_currency($finalCostingSummary['totals']['auto'], 4) }}
                                            </td>
                                            <td class="text-end fw-bold text-warning">
                                                {{ format_currency($finalCostingSummary['totals']['manual'], 4) }}
                                            </td>
                                            <td class="text-end fw-bold text-primary fs-14">
                                                {{ format_currency($finalCostingSummary['totals']['final'], 4) }}
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>

                            {{-- Day-Wise Production & Costing History Table --}}
                            <h5 class="fw-bold text-dark mt-5 mb-3"><i class="feather-calendar text-primary me-2"></i>
                                {{ __('production.day_wise_costing_history') }}
                            </h5>
                            <div class="table-responsive">
                                <table class="erp-thin-table">
                                    <thead>
                                        <tr>
                                            <th style="width:9%">{{ __('production.date') }}</th>
                                            <th style="width:13%">{{ __('production.ops_worked') }}</th>
                                            <th style="width:10%" class="text-center">{{ __('production.produced_scrap') }}</th>
                                            <th style="width:8%" class="text-center">{{ __('production.hours') }}</th>
                                            <th style="width:12%">{{ __('production.operators_machines') }}</th>
                                            <th style="width:9%" class="text-end">{{ __('production.auto_cost') }}</th>
                                            <th style="width:9%" class="text-end">{{ __('production.manual_adj') }}</th>
                                            <th style="width:10%" class="text-end">{{ __('production.final_daily_cost') }}</th>
                                            <th style="width:10%" class="text-end">{{ __('production.cumul_auto') }}</th>
                                            <th style="width:10%" class="text-end">{{ __('production.cumul_adj') }}</th>
                                            <th style="width:10%" class="text-end">{{ __('production.cumul_final') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @forelse($dailyHistory as $day)
                                            <tr>
                                                <td class="fw-bold text-dark font-monospace">{{ $day['date'] }}</td>
                                                <td>{{ $day['operations_worked'] ?: '—' }}</td>
                                                <td class="text-center">
                                                    <span
                                                        class="text-success fw-bold">{{ format_decimal($day['quantity_produced'], 4) }}</span>
                                                    /
                                                    <span
                                                        class="text-danger">{{ format_decimal($day['quantity_scrapped'] + $day['quantity_rejected'], 4) }}</span>
                                                </td>
                                                <td class="text-center fw-semibold">
                                                    {{ format_duration((float) $day['total_minutes']) }}
                                                </td>
                                                <td>
                                                    <small class="d-block text-dark">{{ $day['operators'] ?: '—' }}</small>
                                                    <small
                                                        class="text-muted font-monospace fs-10">{{ $day['machines'] ?: '—' }}</small>
                                                </td>
                                                <td class="text-end fw-semibold text-dark">
                                                    {{ format_currency($day['automatic_daily_cost'], 4) }}
                                                </td>
                                                <td class="text-end text-warning fw-semibold">
                                                    {{ format_currency($day['manual_daily_adjustment'], 4) }}
                                                </td>
                                                <td class="text-end fw-bold text-primary">
                                                    {{ format_currency($day['final_daily_cost'], 4) }}
                                                </td>
                                                <td class="text-end text-muted">
                                                    {{ format_currency($day['cumulative_automatic_cost'], 4) }}
                                                </td>
                                                <td class="text-end text-warning">
                                                    {{ format_currency($day['cumulative_manual_adjustment'], 4) }}
                                                </td>
                                                <td class="text-end fw-bold text-dark">
                                                    {{ format_currency($day['cumulative_final_cost'], 4) }}
                                                </td>
                                            </tr>
                                        @empty
                                            <tr>
                                                <td colspan="11" class="text-center py-4 text-muted">
                                                    <i class="feather-info me-1"></i>{{ __('production.no_daily_cost_history') }}
                                                </td>
                                            </tr>
                                        @endforelse
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        {{-- Tab: Cost Adjustments --}}
                        <div class="tab-pane fade {{ $activeTab === 'vtab-cost-adjustments' ? 'show active' : '' }}"
                            id="vtab-cost-adjustments" role="tabpanel" aria-labelledby="vtab-cost-adjustments-tab">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <div>
                                    <h5 class="fw-bold text-dark mb-0"><i class="feather-dollar-sign text-primary me-2"></i>
                                        {{ __('production.manual_cost_adjustments') }}
                                    </h5>
                                    <span class="fs-12 text-muted">{{ __('production.manual_cost_adjustments_desc') }}</span>
                                </div>
                                @if(!$order->isCompleted() && !$order->isClosed() && !$order->isCancelled())
                                    <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal"
                                        data-bs-target="#addCostAdjustmentModal">
                                        <i class="feather-plus-circle me-1"></i> {{ __('production.add_cost_adjustment') }}
                                    </button>
                                @endif
                            </div>

                            {{-- Summary Cards --}}
                            <div class="row g-3 mb-4">
                                <div class="col-md-6">
                                    <div class="card border bg-light py-2 px-3 text-center">
                                        <span
                                            class="fs-11 text-muted text-uppercase fw-semibold">{{ __('production.total_manual_adjustments') }}</span>
                                        <h4 class="fw-bold text-primary mb-0 mt-1">
                                            {{ format_currency($finalCostingSummary['totals']['manual']) }}
                                        </h4>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="card border bg-light py-2 px-3 text-center">
                                        <span
                                            class="fs-11 text-muted text-uppercase fw-semibold">{{ __('production.adjustment_records') }}</span>
                                        <h4 class="fw-bold text-dark mb-0 mt-1">{{ $costAdjustments->total() }}</h4>
                                    </div>
                                </div>
                            </div>

                            <div class="table-responsive">
                                <table class="erp-thin-table">
                                    <thead>
                                        <tr>
                                            <th style="width:12%">{{ __('production.date') }}</th>
                                            <th style="width:12%">{{ __('production.component') }}</th>
                                            <th style="width:18%">{{ __('production.category') }}</th>
                                            <th style="width:25%">{{ __('production.description') }}</th>
                                            <th style="width:12%" class="text-end">{{ __('production.amount') }}</th>
                                            <th style="width:10%">{{ __('production.attachment') }}</th>
                                            <th style="width:11%">{{ __('production.created_by') }}</th>
                                            <th style="width:10%" class="text-end">{{ __('production.actions') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @forelse($costAdjustments as $adj)
                                            <tr>
                                                <td class="fw-bold text-dark font-monospace">
                                                    {{ $adj->adjustment_date ? $adj->adjustment_date->format('Y-m-d') : '—' }}
                                                </td>
                                                <td>
                                                    <span class="badge bg-soft-info text-info text-uppercase fs-10">
                                                        {{ $costComponents[$adj->cost_component] ?? ucfirst($adj->cost_component) }}
                                                    </span>
                                                </td>
                                                <td class="fw-semibold text-dark">{{ $adj->category }}</td>
                                                <td>
                                                    {{ $adj->description }}
                                                    @if($adj->notes)
                                                        <small class="d-block text-muted">{{ $adj->notes }}</small>
                                                    @endif
                                                </td>
                                                <td class="text-end fw-bold text-danger">{{ format_currency($adj->amount) }}</td>

                                                <td>
                                                    @if($adj->attachment_path)
                                                        <a href="{{ route('production.cost-adjustments.download', $adj->id) }}"
                                                            class="btn btn-xs btn-outline-secondary"
                                                            title="{{ __('production.download_attachment') }}">
                                                            <i class="feather-paperclip me-1"></i> File
                                                        </a>
                                                    @else
                                                        <span class="text-muted fs-11">—</span>
                                                    @endif
                                                </td>
                                                <td>
                                                    <small
                                                        class="text-dark">{{ $adj->creator ? $adj->creator->name : 'System' }}</small>
                                                </td>
                                                <td class="text-end">
                                                    @if(!$order->isCompleted() && !$order->isClosed() && !$order->isCancelled())
                                                        <x-ui.action-dropdown id="adjActionDropdown{{ $adj->id }}">
                                                            <li>
                                                                <a class="dropdown-item py-1.5 fs-12" href="javascript:void(0)"
                                                                    data-bs-toggle="modal"
                                                                    data-bs-target="#editCostAdjustmentModal{{ $adj->id }}">
                                                                    <i
                                                                        class="feather-edit me-2 text-muted fs-12"></i>{{ __('production.edit_adjustment') }}
                                                                </a>
                                                            </li>
                                                            @if($adj->attachment_path)
                                                                <li>
                                                                    <a class="dropdown-item py-1.5 fs-12"
                                                                        href="{{ route('production.cost-adjustments.download', $adj->id) }}">
                                                                        <i
                                                                            class="feather-paperclip me-2 text-muted fs-12"></i>{{ __('production.download_attachment') }}
                                                                    </a>
                                                                </li>
                                                            @endif
                                                            <li>
                                                                <form method="POST"
                                                                    action="{{ route('production.cost-adjustments.destroy', $adj->id) }}"
                                                                    onsubmit="return confirm('Are you sure you want to soft-delete this cost adjustment?');">
                                                                    @csrf
                                                                    @method('DELETE')
                                                                    <button type="submit"
                                                                        class="dropdown-item text-danger py-1.5 fs-12">
                                                                        <i
                                                                            class="feather-trash-2 me-2 text-danger fs-12"></i>{{ __('production.delete_adjustment') }}
                                                                    </button>
                                                                </form>
                                                            </li>
                                                        </x-ui.action-dropdown>
                                                    @else
                                                        <span class="text-muted fs-11">Locked</span>
                                                    @endif
                                                </td>
                                            </tr>
                                        @empty
                                            <tr>
                                                <td colspan="8" class="text-center py-4 text-muted">
                                                    <i
                                                        class="feather-info me-1"></i>{{ __('production.no_cost_adjustments_recorded') }}
                                                </td>
                                            </tr>
                                        @endforelse
                                    </tbody>
                                </table>
                            </div>

                            <x-ui.pagination :paginator="$costAdjustments" tab="vtab-cost-adjustments" />
                        </div>

                        {{-- Tab: Material Requests & Procurement --}}
                        <div class="tab-pane fade {{ $activeTab === 'vtab-procurement' ? 'show active' : '' }}"
                            id="vtab-procurement" role="tabpanel" aria-labelledby="vtab-procurement-tab">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h5 class="fw-bold text-dark mb-0"><i class="feather-truck text-primary me-2"></i>
                                    {{ __('production.procurement_status') }}
                                </h5>
                                <div class="d-flex align-items-center gap-3">
                                    <span class="fs-12 text-muted">{{ __('production.procurement_status_desc') }}</span>
                                    {{-- UR-11 (M-23 / M-24, M-30): material requests are sent BY HAND from here — the button opens the request form in a modal --}}
                                    @php
                                        $smrAllowed = !$order->isCompleted() && !$order->isClosed() && !$order->isCancelled() && isset($materialRequestLines);
                                        $smrOpen = $smrAllowed ? $materialRequestLines->filter(fn ($l) => $l['remaining'] > 0) : collect();
                                    @endphp
                                    @if($smrAllowed)
                                        <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#sendMaterialRequestModal"
                                            @disabled($smrOpen->isEmpty()) title="{{ $smrOpen->isEmpty() ? __('production.fully_requested') : __('production.send_material_request_hint') }}">
                                            <i class="feather-send me-1"></i>{{ __('production.request_materials_btn') }}
                                        </button>
                                    @endif
                                </div>
                            </div>

                            @if($smrAllowed)
                                <x-ui.modal id="sendMaterialRequestModal" title="{{ __('production.send_material_request') }}" size="xl" class="text-start"
                                    :formAction="route('production.orders.send-material-request', $order->id)">
                                    <div class="text-muted fs-12 mb-3">{{ __('production.send_material_request_hint') }}</div>
                                    @if($materialRequestLines->isEmpty())
                                        <div class="text-muted fs-12 fst-italic">{{ __('production.no_planned_materials') }}</div>
                                    @else
                                        <div class="d-flex flex-wrap align-items-center gap-3 mb-3">
                                            <label class="d-flex align-items-center gap-1 fs-12 mb-0">
                                                <input type="checkbox" class="form-check-input mt-0" id="smrSelectAll"> {{ __('production.select_all') }}
                                            </label>
                                            <input type="text" name="notes" class="form-control form-control-sm" style="max-width:320px" maxlength="500"
                                                placeholder="{{ __('production.note_for_store') }}">
                                        </div>
                                        <div class="table-responsive">
                                            <table class="erp-thin-table mb-0">
                                                <thead>
                                                    <tr>
                                                        <th style="width:4%"></th>
                                                        <th style="width:34%">{{ __('production.material_component') }}</th>
                                                        <th style="width:14%" class="text-center">{{ __('production.planned_qty') }}</th>
                                                        <th style="width:16%" class="text-center">{{ __('production.already_requested') }}</th>
                                                        <th style="width:20%" class="text-center">{{ __('production.quantity_to_request') }}</th>
                                                        <th style="width:12%">{{ __('production.uom') }}</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    @foreach($materialRequestLines as $smr)
                                                        @php
                                                            $smrRes = $smr['reservation'];
                                                            $smrDone = $smr['remaining'] <= 0;
                                                        @endphp
                                                        <tr class="{{ $smrDone ? 'text-muted' : '' }}">
                                                            <td>
                                                                @if(!$smrDone)
                                                                    <input type="hidden" name="items[{{ $smr['product_id'] }}][product_id]" value="{{ $smr['product_id'] }}">
                                                                    <input type="checkbox" class="form-check-input smr-check" name="items[{{ $smr['product_id'] }}][selected]" value="1">
                                                                @else
                                                                    <i class="feather-check-circle text-success" title="{{ __('production.fully_requested') }}"></i>
                                                                @endif
                                                            </td>
                                                            <td>
                                                                <div class="fw-bold fs-13">{{ $smrRes->product?->name }}</div>
                                                                <small class="text-muted font-monospace fs-10">{{ $smrRes->product?->sku }}</small>
                                                            </td>
                                                            <td class="text-center font-monospace">{{ qty_format($smr['planned']) }}</td>
                                                            <td class="text-center font-monospace {{ $smr['requested'] > 0 ? 'text-primary fw-bold' : 'text-muted' }}">{{ $smr['requested'] > 0 ? qty_format($smr['requested']) : '—' }}</td>
                                                            <td class="text-center">
                                                                @if(!$smrDone)
                                                                    <input type="number" step="any" min="0" max="{{ $smr['remaining'] }}" name="items[{{ $smr['product_id'] }}][quantity]"
                                                                        value="{{ $smr['remaining'] }}" class="form-control form-control-sm text-center font-monospace d-inline-block smr-qty" style="width:120px">
                                                                @else
                                                                    <span class="badge bg-soft-success text-success fs-10 text-uppercase">{{ __('production.fully_requested') }}</span>
                                                                @endif
                                                            </td>
                                                            <td class="fs-12">{{ $smrRes->uom?->name ?? $smrRes->uom?->code ?? $smrRes->product?->uom?->name ?? $smrRes->product?->uom?->code ?? 'PCS' }}</td>
                                                        </tr>
                                                    @endforeach
                                                </tbody>
                                            </table>
                                        </div>
                                    @endif
                                    <x-slot name="footer">
                                        <button type="button" class="btn btn-light-brand" data-bs-dismiss="modal">{{ __('production.cancel') }}</button>
                                        <button type="submit" class="btn btn-primary fw-bold" id="smrSubmit" disabled>
                                            <i class="feather-send me-1"></i>{{ __('production.send_request_to_store') }}
                                        </button>
                                    </x-slot>
                                </x-ui.modal>
                                <script>
                                    document.addEventListener('DOMContentLoaded', function () {
                                        const modal = document.getElementById('sendMaterialRequestModal');
                                        if (!modal) { return; }
                                        const checks = Array.from(modal.querySelectorAll('.smr-check'));
                                        const submit = modal.querySelector('#smrSubmit');
                                        const all = modal.querySelector('#smrSelectAll');
                                        const refresh = () => { if (submit) { submit.disabled = !checks.some(c => c.checked); } };
                                        checks.forEach(c => c.addEventListener('change', refresh));
                                        if (all) { all.addEventListener('change', () => { checks.forEach(c => { c.checked = all.checked; }); refresh(); }); }
                                        refresh();
                                    });
                                </script>
                            @endif

                            @php
                                $slips = $order->requisitionSlips;
                                $totalSlips = $slips->count();
                                $pendingSlips = $slips->filter(function ($s) {
                                    return strtolower($s->status ?? '') === 'pending';
                                })->count();
                                $allPrs = collect();
                                foreach ($slips as $s) {
                                    foreach ($s->purchaseRequisitions as $pr) {
                                        $allPrs->push($pr);
                                    }
                                }
                                $pendingPrs = $allPrs->where('status', 'Draft')->count();
                            @endphp

                            {{-- Summary Badges --}}
                            <div class="row g-3 mb-4">
                                <div class="col-md-3">
                                    <div class="card border bg-light py-2 px-3 text-center">
                                        <span
                                            class="fs-11 text-muted text-uppercase fw-semibold">{{ __('production.total_requisition_slips') }}</span>
                                        <h4 class="fw-bold text-dark mb-0 mt-1">{{ $totalSlips }}</h4>
                                    </div>
                                </div>
                                <div class="col-md-3">
                                    <div class="card border bg-light py-2 px-3 text-center">
                                        <span
                                            class="fs-11 text-muted text-uppercase fw-semibold">{{ __('production.pending_material_requests') }}</span>
                                        <h4 class="fw-bold text-warning mb-0 mt-1">{{ $pendingSlips }}</h4>
                                    </div>
                                </div>
                                <div class="col-md-3">
                                    <div class="card border bg-light py-2 px-3 text-center">
                                        <span
                                            class="fs-11 text-muted text-uppercase fw-semibold">{{ __('production.linked_purchase_reqs') }}</span>
                                        <h4 class="fw-bold text-primary mb-0 mt-1">{{ $allPrs->count() }}</h4>
                                    </div>
                                </div>
                                <div class="col-md-3">
                                    <div class="card border bg-light py-2 px-3 text-center">
                                        <span
                                            class="fs-11 text-muted text-uppercase fw-semibold">{{ __('production.pending_pr_approval') }}</span>
                                        <h4 class="fw-bold text-info mb-0 mt-1">{{ $pendingPrs }}</h4>
                                    </div>
                                </div>
                            </div>

                            <div class="table-responsive">
                                <table class="erp-thin-table">
                                    <thead>
                                        <tr>
                                            <th style="width:15%">{{ __('production.slip_hash') }}</th>
                                            <th style="width:12%">{{ __('production.request_date') }}</th>
                                            <th style="width:10%">{{ __('production.status') }}</th>
                                            <th style="width:10%" class="text-center">{{ __('production.items') }}</th>
                                            <th style="width:25%">{{ __('production.linked_pr') }}</th>
                                            <th style="width:18%">{{ __('production.pr_status') }}</th>
                                            <th style="width:10%" class="text-end">{{ __('production.actions') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @forelse($slips as $slip)
                                            <tr>
                                                <td>
                                                    <a href="{{ route('sales.material-requests.show', $slip->id) }}"
                                                        class="fw-bold text-primary font-monospace">
                                                        {{ $slip->requisition_number }}
                                                    </a>
                                                </td>
                                                <td class="text-muted">{{ $slip->requisition_date }}</td>
                                                <td>
                                                    @php
                                                        $stLower = strtolower($slip->status ?? 'pending');
                                                    @endphp
                                                    @if(in_array($stLower, ['fully issued', 'completed', 'issued']))
                                                        <span class="badge bg-soft-success text-success text-uppercase">{{ __('production.fully_issued') }}</span>
                                                    @elseif(in_array($stLower, ['partially issued', 'partial', 'reserved']))
                                                        <span
                                                            class="badge bg-soft-warning text-warning text-uppercase">{{ $stLower === 'reserved' ? __('production.reserved') : __('production.partially_issued') }}</span>
                                                    @elseif($stLower === 'approved')
                                                        <span class="badge bg-soft-primary text-primary text-uppercase">{{ __('production.approved') }}</span>
                                                    @else
                                                        <span class="badge bg-soft-danger text-danger text-uppercase">{{ __('production.pending') }}</span>
                                                    @endif
                                                </td>
                                                <td class="text-center fw-semibold">
                                                    {{ $slip->items->pluck('product_id')->unique()->count() }}
                                                </td>
                                                <td>
                                                    @if($slip->purchaseRequisitions->isNotEmpty())
                                                        @foreach($slip->purchaseRequisitions as $pr)
                                                            <div>
                                                                @if(Route::has('purchase.requisitions.show'))
                                                                    <a href="{{ route('purchase.requisitions.show', $pr->id) }}"
                                                                        class="fw-bold text-primary font-monospace">
                                                                        {{ $pr->requisition_number }}
                                                                    </a>
                                                                @else
                                                                    <span
                                                                        class="fw-bold text-dark font-monospace">{{ $pr->requisition_number }}</span>
                                                                @endif
                                                            </div>
                                                        @endforeach
                                                    @else
                                                        <span class="text-muted fs-12">{{ __('production.not_required_in_stock') }}</span>
                                                    @endif
                                                </td>
                                                <td>
                                                    @if($slip->purchaseRequisitions->isNotEmpty())
                                                        @foreach($slip->purchaseRequisitions as $pr)
                                                            <div>
                                                                @if($pr->status === 'Approved')
                                                                    <span class="badge bg-soft-success text-success">{{ __('production.pr_approved') }}</span>
                                                                @elseif($pr->status === 'Cancelled')
                                                                    <span class="badge bg-soft-danger text-danger">{{ __('production.pr_cancelled') }}</span>
                                                                @else
                                                                    <span class="badge bg-soft-warning text-warning">{{ __('production.pr_pending_review') }}</span>
                                                                @endif
                                                            </div>
                                                        @endforeach
                                                    @else
                                                        <span class="text-muted fs-12">—</span>
                                                    @endif
                                                </td>
                                                <td class="text-end">
                                                    <x-ui.action-dropdown :viewUrl="route('sales.material-requests.show', $slip->id)">
                                                    </x-ui.action-dropdown>
                                                </td>
                                            </tr>
                                        @empty
                                            <tr>
                                                <td colspan="7" class="text-center py-5 text-muted">
                                                    <i
                                                        class="feather-info fs-20 d-block mb-2"></i>{{ __('production.no_slips_recorded') }}
                                                </td>
                                            </tr>
                                        @endforelse
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        {{-- Tab 8: Audit Trail --}}
                        <div class="tab-pane fade {{ $activeTab === 'vtab-audit' ? 'show active' : '' }}" id="vtab-audit"
                            role="tabpanel" aria-labelledby="vtab-audit-tab">
                            <h5 class="fw-bold text-dark mb-3">{{ __('production.audit_logs_trail') }}</h5>
                            <ul class="list-unstyled mb-0 fs-13">
                                <li class="mb-3 d-flex align-items-start">
                                    <div class="avatar-text avatar-sm bg-soft-primary text-primary me-3 mt-1 rounded-circle">
                                        <i class="feather-user fs-14"></i>
                                    </div>
                                    <div>
                                        <div class="fw-bold text-dark">{{ __('production.order_created') }}</div>
                                        <div class="text-muted fs-11">By: {{ $order->creator->name ?? 'System' }} at
                                            {{ $order->created_at->format('Y-m-d H:i:s') }}
                                        </div>
                                    </div>
                                </li>
                                @if($order->released_at)
                                    <li class="mb-3 d-flex align-items-start">
                                        <div class="avatar-text avatar-sm bg-soft-success text-success me-3 mt-1 rounded-circle">
                                            <i class="feather-play-circle fs-14"></i>
                                        </div>
                                        <div>
                                            <div class="fw-bold text-dark">{{ __('production.order_released') }}</div>
                                            <div class="text-muted fs-11">By: {{ $order->releaser->name ?? 'System' }} at
                                                {{ $order->released_at->format('Y-m-d H:i:s') }}
                                            </div>
                                        </div>
                                    </li>
                                @endif
                                @if($order->completed_at)
                                    <li class="mb-3 d-flex align-items-start">
                                        <div class="avatar-text avatar-sm bg-soft-success text-success me-3 mt-1 rounded-circle">
                                            <i class="feather-check-circle fs-14"></i>
                                        </div>
                                        <div>
                                            <div class="fw-bold text-dark">{{ __('production.order_completed') }}</div>
                                            <div class="text-muted fs-11">By: {{ $order->completer->name ?? 'System' }} at
                                                {{ $order->completed_at->format('Y-m-d H:i:s') }}
                                            </div>
                                        </div>
                                    </li>
                                @endif
                                @if($order->closed_at)
                                    <li class="mb-3 d-flex align-items-start">
                                        <div class="avatar-text avatar-sm bg-soft-dark text-dark me-3 mt-1 rounded-circle">
                                            <i class="feather-archive fs-14"></i>
                                        </div>
                                        <div>
                                            <div class="fw-bold text-dark">Order Closed &amp; Archived</div>
                                            <div class="text-muted fs-11">By: {{ $order->closer->name ?? 'System' }} at
                                                {{ $order->closed_at->format('Y-m-d H:i:s') }}
                                            </div>
                                        </div>
                                    </li>
                                @endif
                            </ul>
                        </div>

                    </div>{{-- end .tab-content --}}
                </div>{{-- end right content col --}}
            </div>{{-- end 2-column row --}}

            {{-- ── MODALS (using x-ui.modal component — body.appendChild fixes z-index) ── --}}

            <script>
                document.addEventListener('DOMContentLoaded', function () {
                    // Live Timers for Running/Paused Operations in the UI
                    const liveTimers = document.querySelectorAll('.live-timer');
                    if (liveTimers.length > 0) {
                        function updateLiveTimers() {
                            const now = new Date();
                            liveTimers.forEach(el => {
                                const status = el.getAttribute('data-status');
                                const startVal = el.getAttribute('data-start');
                                if (!startVal) {
                                    el.textContent = '';
                                    return;
                                }

                                const start = new Date(startVal);
                                let end;

                                if (status === 'running') {
                                    end = now;
                                } else if (status === 'paused') {
                                    const pausedAtVal = el.getAttribute('data-paused-at');
                                    end = pausedAtVal ? new Date(pausedAtVal) : now;
                                } else {
                                    el.textContent = '';
                                    return;
                                }

                                const diffSeconds = (end.getTime() - start.getTime()) / 1000;
                                const pausedSec = parseInt(el.getAttribute('data-accumulated-paused') || 0);
                                const activeSeconds = Math.max(0, diffSeconds - pausedSec);

                                const minutes = Math.floor(activeSeconds / 60);
                                const seconds = Math.floor(activeSeconds % 60);

                                if (status === 'running') {
                                    el.innerHTML = `<span class="badge bg-soft-info text-info border border-info fs-10 py-0.5 px-1.5 d-inline-flex align-items-center gap-1 mt-1"><i class="feather-clock fs-10"></i> ${minutes}m ${seconds}s</span>`;
                                } else if (status === 'paused') {
                                    el.innerHTML = `<span class="badge bg-soft-warning text-warning border border-warning fs-10 py-0.5 px-1.5 d-inline-flex align-items-center gap-1 mt-1"><i class="feather-pause-circle fs-10"></i> ${minutes}m ${seconds}s</span>`;
                                }
                            });
                        }

                        updateLiveTimers();
                        setInterval(updateLiveTimers, 1000);
                    }
                });
            </script>

            {{-- Issue Materials Modal --}}
            <x-ui.modal id="issueModal" title="{{ __('production.issue_raw_material') }}" class="text-start">
                <form method="POST" action="{{ route('production.orders.issue', $order->id) }}" id="issueForm">
                    @csrf

                    <x-ui.odoo-form-ui type="select" label="{{ __('production.reservation') }}" name="reservation_id"
                        id="issue_reservation_id" :required="true">
                        @foreach($order->reservations as $res)
                            <option value="{{ $res->id }}">
                                {{ $res->product->name }} ({{ $res->product->sku }}) — Reserved:
                                {{ number_format($res->quantity_reserved, 2) }}
                            </option>
                        @endforeach
                    </x-ui.odoo-form-ui>

                    <x-ui.odoo-form-ui type="select" label="{{ __('production.warehouse') }}" name="warehouse_id">
                        <option value="">{{ __('production.use_reservation_warehouse') }}</option>
                        @foreach($warehouses as $warehouse)
                            <option value="{{ $warehouse->id }}">{{ $warehouse->name }} ({{ $warehouse->code }})</option>
                        @endforeach
                    </x-ui.odoo-form-ui>

                    <x-ui.odoo-form-ui type="input" label="{{ __('production.ordered_qty') }}" name="quantity"
                        inputType="number" step="0.0001" :required="true" />

                    <x-ui.odoo-form-ui type="input" label="{{ __('production.remarks') }}" name="remarks" />
                </form>
                <x-slot name="footer">
                    <button type="button" class="btn btn-light-brand"
                        data-bs-dismiss="modal">{{ __('production.cancel') }}</button>
                    <button type="submit" class="btn btn-info text-white"
                        onclick="document.getElementById('issueForm').submit();">{{ __('production.log_material_issue') }}</button>
                </x-slot>
            </x-ui.modal>

            {{-- Return Materials Modal --}}
            <x-ui.modal id="returnModal" title="{{ __('production.return_materials_stock') }}" class="text-start">
                <form method="POST" action="{{ route('production.orders.return', $order->id) }}" id="returnForm">
                    @csrf

                    <x-ui.odoo-form-ui type="select" label="{{ __('production.reservation') }}" name="reservation_id"
                        id="return_reservation_id" :required="true">
                        @foreach($order->reservations as $res)
                            <option value="{{ $res->id }}">
                                {{ $res->product->name }} ({{ $res->product->sku }}) — Issued:
                                {{ number_format($res->quantity_issued, 2) }}
                            </option>
                        @endforeach
                    </x-ui.odoo-form-ui>

                    <x-ui.odoo-form-ui type="select" label="{{ __('production.warehouse') }}" name="warehouse_id">
                        <option value="">{{ __('production.use_reservation_warehouse') }}</option>
                        @foreach($warehouses as $warehouse)
                            <option value="{{ $warehouse->id }}">{{ $warehouse->name }} ({{ $warehouse->code }})</option>
                        @endforeach
                    </x-ui.odoo-form-ui>

                    <x-ui.odoo-form-ui type="input" label="{{ __('production.return_qty') }}" name="quantity" inputType="number"
                        step="0.0001" :required="true" />

                    <x-ui.odoo-form-ui type="input" label="{{ __('production.remarks') }}" name="remarks" />
                </form>
                <x-slot name="footer">
                    <button type="button" class="btn btn-light-brand"
                        data-bs-dismiss="modal">{{ __('production.cancel') }}</button>
                    <button type="submit" class="btn btn-primary"
                        onclick="document.getElementById('returnForm').submit();">{{ __('production.process_return') }}</button>
                </x-slot>
            </x-ui.modal>

            {{-- Receive Finished Goods Modal --}}
            <x-ui.modal id="receiptModal" title="{{ __('production.receive_fg_title') }}" class="text-start">
                <form method="POST" action="{{ route('production.orders.receive-fg', $order->id) }}" id="receiptForm">
                    @csrf

                    <div class="mb-3 bg-light p-3 rounded fs-13 text-dark">
                        <label
                            class="form-label fw-bold text-muted fs-11 text-uppercase mb-1">{{ __('production.target_product') }}</label>
                        <div class="text-dark fw-bold">{{ $order->product->name }} ({{ $order->product->sku }})</div>
                    </div>

                    <x-ui.odoo-form-ui type="input" label="{{ __('production.qty_received') }}" name="quantity_received"
                        inputType="number" step="0.0001" :required="true" />

                    <x-ui.odoo-form-ui type="select" label="{{ __('production.warehouse') }}" name="warehouse_id">
                        <option value="">{{ __('production.use_default_warehouse') }}</option>
                        @foreach($warehouses as $warehouse)
                            <option value="{{ $warehouse->id }}">{{ $warehouse->name }} ({{ $warehouse->code }})</option>
                        @endforeach
                    </x-ui.odoo-form-ui>

                    <x-ui.odoo-form-ui type="select" label="{{ __('production.quality_status') }}" name="quality_status"
                        :required="true">
                        {{-- QR-04: quarantine route removed — a product with a QC plan is received only after its final QC in WIP --}}
                        <option value="passed">{{ __('production.passed_inventory') }}</option>
                        <option value="failed">{{ __('production.failed_defective') }}</option>
                    </x-ui.odoo-form-ui>

                    <x-ui.odoo-form-ui type="input" label="{{ __('production.remarks') }}" name="remarks" />

                    @if($order->product && ($order->product->track_batch || $order->product->track_serial_number))
                        <div class="border rounded p-2.5 bg-light mt-2">
                            <div class="fs-11 fw-bold text-uppercase text-primary mb-2">Finished Goods Tracking (leave blank to auto-promote / auto-generate with warning)</div>
                            @if($order->product->track_batch)
                                <x-ui.odoo-form-ui type="input" label="FG Batch Number" name="production_batch_number" placeholder="Auto: BAT-{{ strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $order->product->sku ?? 'LOT')) }}-01 if blank" />
                            @endif
                            @if($order->product->track_expiry)
                                <div class="row g-2 mb-2">
                                    <div class="col-6">
                                        <label class="form-label fs-11 mb-0.5">Mfg Date</label>
                                        <input type="date" name="manufacturing_date" class="form-control form-control-sm">
                                    </div>
                                    <div class="col-6">
                                        <label class="form-label fs-11 mb-0.5">Expiry Date</label>
                                        <input type="date" name="expiry_date" class="form-control form-control-sm">
                                    </div>
                                </div>
                            @endif
                            @if($order->product->track_serial_number)
                                @php
                                    $finalWipOpId = \App\Domains\Production\Models\ProductionOrderOperation::where('production_order_id', $order->id)
                                        ->whereIn('id', \App\Domains\Production\Models\ProductionSerialNumber::where('tenant_id', $order->tenant_id)
                                            ->where('production_order_id', $order->id)
                                            ->where('product_id', $order->product_id)
                                            ->whereNotIn('status', [\App\Domains\Production\Models\ProductionSerialNumber::STATUS_SCRAPPED, \App\Domains\Production\Models\ProductionSerialNumber::STATUS_PRODUCED])
                                            ->whereNotNull('current_operation_id')
                                            ->select('current_operation_id'))
                                        ->orderByDesc('sequence')
                                        ->value('id');
                                    $fgWipSerials = \App\Domains\Production\Models\ProductionSerialNumber::where('tenant_id', $order->tenant_id)
                                        ->where('production_order_id', $order->id)
                                        ->where('product_id', $order->product_id)
                                        ->whereNotIn('status', [\App\Domains\Production\Models\ProductionSerialNumber::STATUS_SCRAPPED, \App\Domains\Production\Models\ProductionSerialNumber::STATUS_PRODUCED])
                                        ->when($finalWipOpId, fn ($q) => $q->where('current_operation_id', $finalWipOpId))
                                        ->orderBy('id')->limit(50)->get(['id', 'serial_number']);
                                @endphp
                                @if($fgWipSerials->isNotEmpty())
                                    <label class="form-label fs-11 mb-1">Promote / Rename WIP Serials → Inventory FG Serials</label>
                                    <div class="d-flex flex-column gap-1 mb-2" style="max-height: 140px; overflow-y: auto;">
                                        @foreach($fgWipSerials as $ws)
                                            <div class="d-flex align-items-center gap-2 fs-11 font-monospace">
                                                <span class="text-muted text-nowrap" style="min-width: 140px;">{{ $ws->serial_number }} →</span>
                                                <input type="text" name="serial_renames[{{ $ws->serial_number }}]" value="{{ $ws->serial_number }}" class="form-control form-control-sm font-monospace">
                                            </div>
                                        @endforeach
                                    </div>
                                @else
                                    <label class="form-label fs-11 mb-0.5">FG Serial Numbers (comma/newline; leave blank to auto-generate)</label>
                                    <textarea name="serial_numbers" rows="2" class="form-control form-control-sm font-monospace" placeholder="Optional manual serial numbers..."></textarea>
                                @endif
                            @endif
                        </div>
                    @endif
                </form>
                <x-slot name="footer">
                    <button type="button" class="btn btn-light-brand"
                        data-bs-dismiss="modal">{{ __('production.cancel') }}</button>
                    <button type="submit" class="btn btn-warning text-dark"
                        onclick="document.getElementById('receiptForm').submit();">{{ __('production.confirm_fg_receipt') }}</button>
                </x-slot>
            </x-ui.modal>

            {{-- QU-05: the Log Scrap / Rework popup is gone — faulty units are decided on their NCR --}}

            {{-- Request Additional Material Modal --}}
            <x-ui.modal id="requestAdditionalMaterialModal" title="{{ __('production.request_additional_material') }}" size="xl"
                class="text-start">
                <form method="POST" action="{{ route('production.orders.request-additional-material', $order->id) }}"
                    id="additionalMaterialForm">
                    @csrf

                    <div class="bg-soft-primary p-3 rounded mb-3 border border-primary-subtle fs-13">
                        <div class="row g-3 align-items-center">
                            <div class="col-md-6">
                                <span
                                    class="text-muted d-block fs-11 text-uppercase fw-semibold">{{ __('production.production_order') }}</span>
                                <strong class="text-primary fs-15 font-monospace"><i
                                        class="feather-disc me-1"></i>{{ $order->order_number }}</strong>
                            </div>
                            <div class="col-md-6">
                                <span
                                    class="text-muted d-block fs-11 text-uppercase fw-semibold">{{ __('production.target_product') }}</span>
                                <strong class="text-dark fs-14">{{ $order->product->name }}</strong>
                                <span class="text-muted font-monospace fs-11">({{ $order->product->sku }})</span>
                            </div>
                        </div>
                    </div>

                    <p class="fs-12 text-muted mb-2"><i class="feather-info me-1 text-info"></i>Select components and enter the
                        additional quantity requested from store/warehouse:</p>

                    <div class="table-responsive mb-3 border rounded">
                        <table class="table table-sm table-hover align-middle fs-12 mb-0">
                            <thead class="bg-light text-uppercase fs-11 fw-semibold text-muted">
                                <tr>
                                    <th style="width:45px" class="text-center">Select</th>
                                    <th>{{ __('production.component') }}</th>
                                    <th style="width:110px" class="text-center">Planned Qty</th>
                                    <th style="width:110px" class="text-center">Issued Qty</th>
                                    <th style="width:110px" class="text-center">Shortage Qty</th>
                                    <th style="width:140px" class="text-center">Requested Qty</th>
                                    <th style="width:200px">Remarks / Notes</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($order->reservations as $idx => $res)
                                    @php
                                        $shortage = max(0.0, $res->quantity_planned - $res->quantity_issued);
                                    @endphp
                                    <tr>
                                        <td class="text-center">
                                            <input type="checkbox" name="items[{{ $idx }}][selected]" value="1"
                                                class="form-check-input item-checkbox" id="chk_{{ $idx }}" checked>
                                            <input type="hidden" name="items[{{ $idx }}][product_id]"
                                                value="{{ $res->product_id }}">
                                        </td>
                                        <td>
                                            <label for="chk_{{ $idx }}"
                                                class="fw-bold text-dark mb-0 cursor-pointer d-block">{{ $res->product->name }}</label>
                                            <span class="text-muted font-monospace fs-10">({{ $res->product->sku }})</span>
                                        </td>
                                        <td class="text-center fw-semibold text-dark">{{ number_format($res->quantity_planned, 2) }}
                                        </td>
                                        <td class="text-center text-success fw-bold">{{ number_format($res->quantity_issued, 2) }}
                                        </td>
                                        <td class="text-center text-danger fw-bold">{{ number_format($shortage, 2) }}</td>
                                        <td class="px-2">
                                            <input type="number" name="items[{{ $idx }}][quantity]"
                                                class="form-control form-control-sm text-end fw-bold" step="0.0001" min="0"
                                                value="0">
                                        </td>
                                        <td class="px-2">
                                            <input type="text" name="items[{{ $idx }}][notes]" class="form-control form-control-sm"
                                                placeholder="e.g. Extra scrap replacement">
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <x-ui.odoo-form-ui type="input" label="{{ __('production.requisition_notes_reason') }}" name="notes"
                        placeholder="Reason for additional material request..." />

                </form>
                <x-slot name="footer">
                    <button type="button" class="btn btn-light-brand"
                        data-bs-dismiss="modal">{{ __('production.cancel') }}</button>
                    <button type="button" class="btn btn-primary fw-bold" onclick="submitAdHocForm()"><i
                            class="feather-send me-1"></i>{{ __('production.submit_requisition') }}</button>
                </x-slot>
            </x-ui.modal>

            <script>
                function submitAdHocForm() {
                    let hasValidItem = false;
                    document.querySelectorAll('#additionalMaterialForm tbody tr').forEach(row => {
                        const chk = row.querySelector('.item-checkbox');
                        const qtyInput = row.querySelector('input[type="number"]');
                        const qtyVal = parseFloat(qtyInput ? qtyInput.value : 0);
                        if (!chk || !chk.checked || qtyVal <= 0) {
                            row.querySelectorAll('input').forEach(i => i.disabled = true);
                        } else {
                            hasValidItem = true;
                        }
                    });

                    if (!hasValidItem) {
                        alert('Please select at least one component and enter a quantity greater than 0.');
                        // Re-enable inputs if blocked
                        document.querySelectorAll('#additionalMaterialForm tbody tr input').forEach(i => i.disabled = false);
                        return;
                    }

                    document.getElementById('additionalMaterialForm').submit();
                }
            </script>

            {{-- Add Cost Adjustment Modal --}}
            <x-ui.modal id="addCostAdjustmentModal" title="{{ __('production.add_manual_cost_adjustment') }}" size="lg"
                class="text-start" :showFooter="true">
                <form method="POST" action="{{ route('production.orders.cost-adjustments.store', $order->id) }}"
                    enctype="multipart/form-data" id="addCostAdjustmentForm">
                    @csrf

                    <div class="row g-3">
                        <div class="col-md-6">
                            <x-ui.odoo-form-ui type="input" label="{{ __('production.date') }}" name="adjustment_date"
                                inputType="date" value="{{ now()->toDateString() }}" :required="true" />
                        </div>
                        <div class="col-md-6">
                            <x-ui.odoo-form-ui type="select" label="{{ __('production.cost_component') }}" name="cost_component"
                                :required="true">
                                @foreach($costComponents as $key => $label)
                                    <option value="{{ $key }}">{{ $label }}</option>
                                @endforeach
                            </x-ui.odoo-form-ui>
                        </div>
                    </div>

                    <div class="row g-3">
                        <div class="col-md-6">
                            <x-ui.odoo-form-ui type="select" label="{{ __('production.category') }}" name="category"
                                :required="true">
                                @foreach($categories as $catKey => $catLabel)
                                    <option value="{{ $catKey }}">{{ $catLabel }}</option>
                                @endforeach
                            </x-ui.odoo-form-ui>
                        </div>
                        <div class="col-md-6">
                            <x-ui.odoo-form-ui type="input"
                                label="{{ __('production.amount') }} ({{ active_currency_symbol() }})" name="amount"
                                inputType="number" step="0.01" min="0.01" placeholder="0.00" :required="true" />
                        </div>
                    </div>

                    <x-ui.odoo-form-ui type="input" label="{{ __('production.description') }}" name="description"
                        placeholder="Brief explanation of manual expense" :required="true" />

                    <div class="mb-3">
                        <label class="form-label fs-12 fw-semibold text-dark">{{ __('production.attachment_label') }}</label>
                        <input type="file" name="attachment" class="form-control form-control-sm"
                            accept=".pdf,.jpg,.jpeg,.png,.doc,.docx,.xls,.xlsx,.zip">
                        <small class="text-muted fs-11">{{ __('production.supported_formats') }}</small>
                    </div>

                    <x-ui.odoo-form-ui type="textarea" label="{{ __('production.remarks') }}" name="notes"
                        placeholder="Additional details or remarks..." rows="2" />
                </form>
                <x-slot name="footer">
                    <button type="button" class="btn btn-light-brand"
                        data-bs-dismiss="modal">{{ __('production.cancel') }}</button>
                    <button type="button" class="btn btn-primary"
                        onclick="document.getElementById('addCostAdjustmentForm').submit();">{{ __('production.save_cost_adjustment') }}</button>
                </x-slot>
            </x-ui.modal>

            {{-- Edit Cost Adjustment Modals --}}
            @foreach($costAdjustments as $adj)
                <x-ui.modal id="editCostAdjustmentModal{{ $adj->id }}"
                    title="{{ __('production.edit_cost_adjustment', ['id' => $adj->id]) }}" size="lg" class="text-start"
                    :showFooter="true">
                    <form method="POST" action="{{ route('production.cost-adjustments.update', $adj->id) }}"
                        enctype="multipart/form-data" id="editCostAdjustmentForm{{ $adj->id }}">
                        @csrf
                        @method('PUT')

                        <div class="row g-3">
                            <div class="col-md-6">
                                <x-ui.odoo-form-ui type="input" label="{{ __('production.date') }}" name="adjustment_date"
                                    inputType="date"
                                    value="{{ $adj->adjustment_date ? $adj->adjustment_date->format('Y-m-d') : '' }}"
                                    :required="true" />
                            </div>
                            <div class="col-md-6">
                                <x-ui.odoo-form-ui type="select" label="{{ __('production.cost_component') }}" name="cost_component"
                                    :required="true">
                                    @foreach($costComponents as $key => $label)
                                        <option value="{{ $key }}" {{ $adj->cost_component === $key ? 'selected' : '' }}>{{ $label }}
                                        </option>
                                    @endforeach
                                </x-ui.odoo-form-ui>
                            </div>
                        </div>

                        <div class="row g-3">
                            <div class="col-md-6">
                                <x-ui.odoo-form-ui type="select" label="{{ __('production.category') }}" name="category"
                                    :required="true">
                                    @foreach($categories as $catKey => $catLabel)
                                        <option value="{{ $catKey }}" {{ $adj->category === $catKey ? 'selected' : '' }}>{{ $catLabel }}
                                        </option>
                                    @endforeach
                                </x-ui.odoo-form-ui>
                            </div>
                            <div class="col-md-6">
                                <x-ui.odoo-form-ui type="input"
                                    label="{{ __('production.amount') }} ({{ active_currency_symbol() }})" name="amount"
                                    inputType="number" step="0.01" min="0.01"
                                    value="{{ number_format(convert_from_base($adj->amount), 2, '.', '') }}" :required="true" />
                            </div>
                        </div>

                        <x-ui.odoo-form-ui type="input" label="{{ __('production.description') }}" name="description"
                            value="{{ $adj->description }}" :required="true" />

                        <div class="mb-3">
                            <label class="form-label fs-12 fw-semibold text-dark">{{ __('production.attachment_label') }}</label>
                            <input type="file" name="attachment" class="form-control form-control-sm"
                                accept=".pdf,.jpg,.jpeg,.png,.doc,.docx,.xls,.xlsx,.zip">
                            @if($adj->attachment_path)
                                <small class="text-success d-block mt-1">Existing file uploaded. Selecting a new file will replace
                                    it.</small>
                            @endif
                        </div>

                        <x-ui.odoo-form-ui type="textarea" label="{{ __('production.remarks') }}" name="notes"
                            value="{{ $adj->notes }}" rows="2" />
                    </form>
                    <x-slot name="footer">
                        <button type="button" class="btn btn-light-brand"
                            data-bs-dismiss="modal">{{ __('production.cancel') }}</button>
                        <button type="button" class="btn btn-primary"
                            onclick="document.getElementById('editCostAdjustmentForm{{ $adj->id }}').submit();">{{ __('production.update_adjustment') }}</button>
                    </x-slot>
                </x-ui.modal>
            @endforeach

            {{-- Assign Operator Modal (for Production Order view — uses WC/Section/Batch eligibility rules) --}}
            @php
                $orderOpAssignSvc = app(\App\Domains\Production\Services\OperatorAssignmentService::class);
                $orderOpOperatorOptions = [];
                foreach ($order->operations->whereNull('rework_order_id') as $opItem) {
                    $orderOpOperatorOptions[$opItem->id] = $orderOpAssignSvc
                        ->getOperatorOptionsForOperation($opItem, (int) $order->tenant_id)
                        ->map(fn ($opt) => [
                            'id' => $opt['user']->id,
                            'name' => $opt['user']->name,
                            'disabled' => !$opt['eligible'] || $opt['already_assigned'],
                            'suffix' => $opt['already_assigned'] ? 'Already assigned' : $opt['reason'],
                        ])
                        ->values()
                        ->all();
                }
            @endphp
            <x-ui.modal id="orderAssignOperatorModal" title="Assign Operator to Operation" class="text-start"
                :showFooter="true">
                <form method="POST" action="{{ route('production.mes.assignments.assign') }}" id="orderAssignForm">
                    @csrf

                    <input type="hidden" name="production_order_operation_id" id="assign_op_id" value="">

                    <div class="mb-3">
                        <label class="form-label fs-12 fw-semibold text-dark">Select Operator <span class="text-danger">*</span></label>
                        <select name="user_id" id="order_assign_user_id" data-no-search class="form-select form-select-sm" required>
                            <option value="">-- Choose Operator --</option>
                            @foreach($operators as $operator)
                                <option value="{{ $operator->id }}">{{ $operator->name }}</option>
                            @endforeach
                        </select>
                        <small class="text-muted fs-11 d-block mt-1">Ineligible operators are disabled with reason based on work center, section, or manual batch rules.</small>
                    </div>

                    <x-ui.odoo-form-ui type="textarea" label="Remarks / Instructions" name="remarks"
                        placeholder="Provide shift remarks or operation requirements..." rows="3" />
                </form>
                <x-slot name="footer">
                    <button type="button" class="btn btn-light-brand" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-primary"
                        onclick="if (document.getElementById('orderAssignForm').reportValidity()) document.getElementById('orderAssignForm').submit();">Assign Operator</button>
                </x-slot>
            </x-ui.modal>
            <script>
                (function () {
                    const opOpts = @json($orderOpOperatorOptions);
                    const modal = document.getElementById('orderAssignOperatorModal');
                    if (!modal) return;
                    modal.addEventListener('show.bs.modal', function () {
                        const opId = document.getElementById('assign_op_id')?.value;
                        const sel = document.getElementById('order_assign_user_id');
                        if (!sel || !opId || !opOpts[opId]) return;
                        sel.innerHTML = '';
                        const def = document.createElement('option');
                        def.value = '';
                        def.textContent = '-- Choose Operator --';
                        sel.appendChild(def);
                        opOpts[opId].forEach(function (opt) {
                            const o = document.createElement('option');
                            o.value = opt.id;
                            o.disabled = !!opt.disabled;
                            o.textContent = opt.name + ' — ' + opt.suffix;
                            sel.appendChild(o);
                        });
                    });
                })();
            </script>

            @if($order->isPreRelease() || $order->schedules->isEmpty())
                {{-- Generate Schedule / Release & Plan Modal --}}
                <x-ui.modal id="scheduleModal"
                    title="{{ $order->isPreRelease() ? 'Release & Plan Production Schedule' : __('production.generate_schedule') }}"
                    class="text-start">
                    <form method="POST" action="{{ route('production.schedules.store') }}" id="scheduleForm">
                        @csrf

                        <input type="hidden" name="production_order_id" value="{{ $order->id }}">

                        <div class="mb-3">
                            <label class="form-label fw-semibold text-muted fs-12">{{ __('production.production_order') }}</label>
                            <div class="p-2.5 bg-light rounded text-dark fs-13 border">
                                <strong>Order Number:</strong> {{ $order->order_number }} <br>
                                <strong>Target Product:</strong> {{ $order->product->name }} ({{ $order->product->sku }}) <br>
                                <strong>Ordered Quantity:</strong> {{ number_format($order->quantity_ordered ?? $order->quantity_planned ?? 0, 2) }}
                                {{ $order->product->uom?->code ?? 'units' }}
                            </div>
                        </div>

                        <x-ui.odoo-form-ui type="input" :label="__('production.schedule_start_date')" name="start_date"
                            inputType="datetime-local" :value="old('start_date', now()->format('Y-m-d\TH:i'))" :required="true" />

                        <x-ui.odoo-form-ui type="select" :label="__('production.scheduling_type')" name="scheduling_type"
                            :required="true">
                            <option value="forward" {{ old('scheduling_type', 'forward') === 'forward' ? 'selected' : '' }}>
                                {{ __('production.forward_scheduling') }} (Earliest Start Date)
                            </option>
                            <option value="backward" {{ old('scheduling_type') === 'backward' ? 'selected' : '' }}>
                                {{ __('production.backward_scheduling') }} (Just-in-Time / Delivery Due Date)
                            </option>
                        </x-ui.odoo-form-ui>

                        <x-ui.odoo-form-ui type="textarea" :label="__('production.description') ?? 'Notes'" name="notes"
                            placeholder="Optional scheduling notes or remarks..." :value="old('notes')" />

                        @if($order->isPreRelease() && !empty($readiness['actionable_blockers']))
                            {{-- PX-09: releasing with blocked operations needs an explicit confirmation --}}
                            <div class="alert alert-warning fs-12 mb-0">
                                <strong>These operations are blocked right now:</strong>
                                <ul class="mb-2 ps-3">
                                    @foreach(collect($readiness['actionable_blockers'])->take(6) as $b)
                                        <li>Op #{{ $b['sequence'] ?? '—' }}: {{ $b['message'] ?? 'Blocker' }}</li>
                                    @endforeach
                                </ul>
                                <label class="d-flex align-items-center gap-2 mb-0">
                                    <input type="checkbox" name="confirm_blocked" value="1" class="form-check-input mt-0">
                                    Release anyway
                                </label>
                            </div>
                        @endif
                        @if($order->isPreRelease() && !empty($materialsNotReleased))
                            {{-- UR-12 (M-24): a SOFT warning — the order can still be scheduled, even with 0 material issued, after the user says OK --}}
                            <div class="alert alert-warning fs-12 mt-3 mb-0">
                                <strong><i class="feather-alert-triangle me-1"></i>{{ __('production.materials_not_released_confirm') }}</strong>
                                <div class="text-muted mt-1">{{ __('production.materials_not_released_hint') }}</div>
                                <input type="hidden" name="confirm_materials" value="0" id="confirmMaterialsInput">
                            </div>
                        @endif
                    </form>
                    <x-slot name="footer">
                        <button type="button" class="btn btn-light-brand"
                            data-bs-dismiss="modal">{{ __('production.cancel') }}</button>
                        <button type="submit" class="btn btn-success text-white"
                            onclick="var c = document.getElementById('confirmMaterialsInput'); if (c) { if (!confirm({{ json_encode(__('production.materials_not_released_confirm')) }})) { return false; } c.value = 1; } document.getElementById('scheduleForm').submit();">
                            <i class="feather-check-circle me-1"></i>
                            {{ $order->isPreRelease() ? 'Release & Generate Schedule' : __('production.generate_schedule') }}
                        </button>
                    </x-slot>
                </x-ui.modal>
            @endif

        </div>{{-- end .erp-single-panel --}}

        <script>
            document.addEventListener('DOMContentLoaded', function () {
                // 1. Synchronize URL query parameter & active classes when user switches tabs (desktop & mobile)
                document.querySelectorAll('#productionOrderVerticalTabs, #mobileProductionOrderTabs').forEach(tabContainer => {
                    tabContainer.addEventListener('click', function (e) {
                        const button = e.target.closest('button[data-bs-toggle="pill"], button[data-bs-toggle="tab"]');
                        if (button) {
                            const targetId = button.getAttribute('data-bs-target')?.replace('#', '');
                            if (targetId) {
                                const url = new URL(window.location.href);
                                url.searchParams.set('tab', targetId);
                                window.history.replaceState(null, '', url.toString());

                                // Sync active class across both vertical (desktop) and horizontal (mobile) tab buttons
                                document.querySelectorAll(`[data-bs-target="#${targetId}"]`).forEach(btn => {
                                    btn.classList.add('active');
                                    btn.setAttribute('aria-selected', 'true');
                                });
                                document.querySelectorAll(`[data-bs-target]:not([data-bs-target="#${targetId}"])`).forEach(btn => {
                                    if (btn.closest('#productionOrderVerticalTabs, #mobileProductionOrderTabs')) {
                                        btn.classList.remove('active');
                                        btn.setAttribute('aria-selected', 'false');
                                    }
                                });
                            }
                        }
                    });
                });

                // 2. Automatically attach current active tab to all form submissions on the page
                document.querySelectorAll('form').forEach(form => {
                    form.addEventListener('submit', function () {
                        const currentTab = new URLSearchParams(window.location.search).get('tab');
                        if (currentTab) {
                            let hiddenInput = form.querySelector('input[name="tab"]');
                            if (!hiddenInput) {
                                hiddenInput = document.createElement('input');
                                hiddenInput.type = 'hidden';
                                hiddenInput.name = 'tab';
                                form.appendChild(hiddenInput);
                            }
                            hiddenInput.value = currentTab;
                        }
                    });
                });

                // 3. Handle initial page load from URL parameter or adjustments_page
                const urlParams = new URLSearchParams(window.location.search);
                const activeTabFromUrl = urlParams.get('tab') || (urlParams.has('adjustments_page') ? 'vtab-cost-adjustments' : null);
                if (activeTabFromUrl) {
                    document.querySelectorAll(`[data-bs-target="#${activeTabFromUrl}"]`).forEach(activeBtn => {
                        if (typeof bootstrap !== 'undefined' && bootstrap.Tab) {
                            bootstrap.Tab.getOrCreateInstance(activeBtn).show();
                        } else {
                            activeBtn.click();
                        }
                    });
                }
            });
        </script>

        <script>
            function loadWorkCenterBatchPage(orderId, workCenterId, page) {
                var tbody = document.getElementById('wc-batches-tbody-' + orderId + '-' + workCenterId);
                var paginationContainer = document.getElementById('wc-batches-pagination-' + orderId + '-' + workCenterId);
                if (!tbody) return;

                tbody.style.opacity = '0.5';
                var url = "{{ url('production/wip/orders') }}/" + orderId + "/work-centers/" + workCenterId + "/batches?page=" + page;

                fetch(url, {
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest',
                        'Accept': 'application/json'
                    }
                })
                    .then(function (response) { return response.json(); })
                    .then(function (data) {
                        tbody.style.opacity = '1';
                        if (data.success) {
                            tbody.innerHTML = data.html;
                            if (paginationContainer) {
                                renderWcPaginationControls(paginationContainer, orderId, workCenterId, data.current_page, data.last_page, data.total, data.per_page);
                            }
                        }
                    })
                    .catch(function () { tbody.style.opacity = '1'; });
            }

            function renderWcPaginationControls(container, orderId, workCenterId, currentPage, lastPage, total, perPage) {
                if (lastPage <= 1) { container.innerHTML = ''; return; }
                total = total || (lastPage * (perPage || 5));
                perPage = perPage || 5;
                var from = Math.min((currentPage - 1) * perPage + 1, total);
                var to = Math.min(currentPage * perPage, total);

                var html = '<div class="erp-pagination-container border-top"><ul class="erp-pagination">';

                // Prev
                html += '<li class="page-item' + (currentPage <= 1 ? ' disabled' : '') + '">';
                html += '<button type="button" class="page-link"' + (currentPage <= 1 ? ' disabled' : '') + ' onclick="loadWorkCenterBatchPage(' + orderId + ',' + workCenterId + ',' + (currentPage - 1) + ')" aria-label="Previous"><i class="feather-chevron-left"></i></button></li>';

                // Page numbers (window of 5)
                var start = Math.max(1, currentPage - 2);
                var end = Math.min(lastPage, currentPage + 2);
                if (start > 1) {
                    html += '<li class="page-item"><button type="button" class="page-link" onclick="loadWorkCenterBatchPage(' + orderId + ',' + workCenterId + ',1)">1</button></li>';
                    if (start > 2) html += '<li class="page-item disabled"><span class="page-link">…</span></li>';
                }
                for (var i = start; i <= end; i++) {
                    html += '<li class="page-item' + (currentPage === i ? ' active' : '') + '">';
                    html += '<button type="button" class="page-link" onclick="loadWorkCenterBatchPage(' + orderId + ',' + workCenterId + ',' + i + ')">' + i + '</button></li>';
                }
                if (end < lastPage) {
                    if (end < lastPage - 1) html += '<li class="page-item disabled"><span class="page-link">…</span></li>';
                    html += '<li class="page-item"><button type="button" class="page-link" onclick="loadWorkCenterBatchPage(' + orderId + ',' + workCenterId + ',' + lastPage + ')">' + lastPage + '</button></li>';
                }

                // Next
                html += '<li class="page-item' + (currentPage >= lastPage ? ' disabled' : '') + '">';
                html += '<button type="button" class="page-link"' + (currentPage >= lastPage ? ' disabled' : '') + ' onclick="loadWorkCenterBatchPage(' + orderId + ',' + workCenterId + ',' + (currentPage + 1) + ')" aria-label="Next"><i class="feather-chevron-right"></i></button></li>';

                html += '</ul><div class="erp-pagination-info">Showing ' + from + ' to ' + to + ' of ' + total + ' batches</div></div>';
                container.innerHTML = html;
            }
        </script>
    @include('modules.production.orders.partials.mo-request-modal')
@endsection