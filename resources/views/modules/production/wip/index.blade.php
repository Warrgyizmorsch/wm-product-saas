@extends('layouts.duralux')

@section('title', __('production.wip_management') . ' | SaaS ERP')
@section('page-title', __('production.wip_management'))
@section('breadcrumb', __('production.wip_management'))

@push('styles')
    <style>
        .erp-single-panel {
            display: flex !important;
            flex-direction: column !important;
            min-height: calc(100vh - 180px) !important;
        }
        .table-responsive {
            position: relative;
        }

        /* Work Center Filter Strip */
        .wip-filter-strip {
            background-color: #f8fafc;
            border: 1px solid #e2e8f0 !important;
        }

        html.app-skin-dark .wip-filter-strip,
        body.app-skin-dark .wip-filter-strip,
        [data-bs-theme="dark"] .wip-filter-strip,
        [data-theme="dark"] .wip-filter-strip {
            background-color: #162038 !important;
            border-color: #283c50 !important;
            color: #cbd5e1 !important;
        }

        html.app-skin-dark .wip-filter-strip label,
        body.app-skin-dark .wip-filter-strip label,
        [data-bs-theme="dark"] .wip-filter-strip label,
        [data-theme="dark"] .wip-filter-strip label {
            color: #94a3b8 !important;
        }

        html.app-skin-dark .wip-filter-strip .form-select,
        body.app-skin-dark .wip-filter-strip .form-select,
        [data-bs-theme="dark"] .wip-filter-strip .form-select,
        [data-theme="dark"] .wip-filter-strip .form-select {
            background-color: #0f172a !important;
            border-color: #283c50 !important;
            color: #f1f5f9 !important;
        }

        html.app-skin-dark .wip-filter-strip .btn.btn-light,
        body.app-skin-dark .wip-filter-strip .btn.btn-light,
        [data-bs-theme="dark"] .wip-filter-strip .btn.btn-light,
        [data-theme="dark"] .wip-filter-strip .btn.btn-light {
            background-color: #1e293b !important;
            border-color: #334155 !important;
            color: #f1f5f9 !important;
        }

        html.app-skin-dark .wip-filter-strip .btn.btn-light:hover,
        body.app-skin-dark .wip-filter-strip .btn.btn-light:hover,
        [data-bs-theme="dark"] .wip-filter-strip .btn.btn-light:hover,
        [data-theme="dark"] .wip-filter-strip .btn.btn-light:hover {
            background-color: #283c50 !important;
            border-color: #3b82f6 !important;
            color: #ffffff !important;
        }

        /* WIP Accordions & Sub-Cards in Dark Mode */
        html.app-skin-dark .wip-order-collapse,
        body.app-skin-dark .wip-order-collapse,
        [data-bs-theme="dark"] .wip-order-collapse,
        [data-theme="dark"] .wip-order-collapse {
            background-color: #111a2e !important;
            border-color: #1e293b !important;
        }

        html.app-skin-dark .wip-order-collapse .bg-light,
        body.app-skin-dark .wip-order-collapse .bg-light,
        [data-bs-theme="dark"] .wip-order-collapse .bg-light,
        [data-theme="dark"] .wip-order-collapse .bg-light {
            background-color: #162038 !important;
            border-color: #283c50 !important;
            color: #cbd5e1 !important;
        }

        html.app-skin-dark .wip-order-collapse .bg-white,
        body.app-skin-dark .wip-order-collapse .bg-white,
        [data-bs-theme="dark"] .wip-order-collapse .bg-white,
        [data-theme="dark"] .wip-order-collapse .bg-white {
            background-color: #0f172a !important;
            border-color: #1e293b !important;
            color: #cbd5e1 !important;
        }

        html.app-skin-dark .wip-order-collapse thead.bg-light,
        body.app-skin-dark .wip-order-collapse thead.bg-light,
        [data-bs-theme="dark"] .wip-order-collapse thead.bg-light,
        [data-theme="dark"] .wip-order-collapse thead.bg-light {
            background-color: #162038 !important;
            color: #94a3b8 !important;
        }

        html.app-skin-dark .wip-order-collapse .card,
        body.app-skin-dark .wip-order-collapse .card,
        [data-bs-theme="dark"] .wip-order-collapse .card,
        [data-theme="dark"] .wip-order-collapse .card {
            background-color: #0f172a !important;
            border-color: #1e293b !important;
        }
    </style>
@endpush

@section('content')

    {{-- ── WIP Tracking Workflow Guidance Component ── --}}
    @php
        $firstOrder = isset($ordersPaginator) ? $ordersPaginator->first() : null;
        $orderTargetId = $firstOrder ? $firstOrder->id : null;
    @endphp

    <x-ui.workflow-guide :title="__('production.whats_next')">
        @php
            $receiptsLink = $orderTargetId
                ? '<a href="' . route('production.orders.show', ['order' => $orderTargetId, 'tab' => 'vtab-progress']) . '" class="fw-bold text-primary text-decoration-underline">' . __('production.order_progress_receipts_tab') . '</a>'
                : '<span class="fw-bold text-primary text-decoration-underline">' . __('production.order_progress_receipts_tab') . '</span>';
            $receiveBadge = '<span class="badge bg-soft-success text-success border border-success-subtle fw-semibold me-1"><i class="feather-box me-1"></i>' . __('production.receive_completed_fg') . '</span>';
        @endphp
        {!! __('production.wip_workflow_guide', [
            'receive_fg_badge' => $receiveBadge,
            'receipts_link' => $receiptsLink
        ]) !!}
    </x-ui.workflow-guide>

    <div class="erp-single-panel">
        <!-- Success & Error Messages -->

        {{-- WIP Summary Cards --}}
        @if(isset($wipSummary))
            <div class="row g-3 mb-4">
                <div class="col-md col-6">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-body py-3">
                            <div class="d-flex align-items-center">
                                <div class="avatar-text avatar-md bg-soft-primary text-primary rounded me-3">
                                    <i class="feather-layers"></i>
                                </div>
                                <div>
                                    <div class="fs-18 fw-bold text-dark">{{ number_format($wipSummary['total_count']) }}</div>
                                    <div class="fs-11 text-muted text-uppercase">{{ __('production.total_wip_cards') }}</div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-md col-6">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-body py-3">
                            <div class="d-flex align-items-center">
                                <div class="avatar-text avatar-md bg-soft-primary text-primary rounded me-3">
                                    <i class="feather-activity"></i>
                                </div>
                                <div>
                                    <div class="fs-18 fw-bold text-dark d-flex align-items-baseline gap-1">
                                        {{ number_format($wipSummary['active_count']) }}
                                        <span class="fs-10 text-muted fw-normal">({{ number_format($wipSummary['total_available'], 1) }} u)</span>
                                    </div>
                                    <div class="fs-11 text-muted text-uppercase">{{ __('production.active_in_process') }}</div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-md col-6">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-body py-3">
                            <div class="d-flex align-items-center">
                                <div class="avatar-text avatar-md bg-soft-warning text-warning rounded me-3">
                                    <i class="feather-alert-triangle"></i>
                                </div>
                                <div>
                                    <div class="fs-18 fw-bold text-dark">{{ number_format($wipSummary['hold_count']) }}</div>
                                    <div class="fs-11 text-muted text-uppercase">{{ __('production.quality_hold') }}</div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-md col-6">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-body py-3">
                            <div class="d-flex align-items-center">
                                <div class="avatar-text avatar-md bg-soft-danger text-danger rounded me-3">
                                    <i class="feather-refresh-cw"></i>
                                </div>
                                <div>
                                    <div class="fs-18 fw-bold text-dark">{{ number_format($wipSummary['rework_count']) }}</div>
                                    <div class="fs-11 text-muted text-uppercase">Rework</div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-md col-6">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-body py-3">
                            <div class="d-flex align-items-center">
                                <div class="avatar-text avatar-md bg-soft-warning text-warning rounded me-3">
                                    <i class="feather-truck"></i>
                                </div>
                                <div>
                                    <div class="fs-18 fw-bold text-dark">{{ number_format($wipSummary['subcontract_count'] ?? 0) }}</div>
                                    <div class="fs-11 text-muted text-uppercase">At Vendor</div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-md col-6">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-body py-3">
                            <div class="d-flex align-items-center">
                                <div class="avatar-text avatar-md bg-soft-success text-success rounded me-3">
                                    <i class="feather-check-circle"></i>
                                </div>
                                <div>
                                    <div class="fs-18 fw-bold text-dark">{{ number_format($wipSummary['completed_count']) }}</div>
                                    <div class="fs-11 text-muted text-uppercase">Completed</div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        @endif

        <div class="bg-white p-4 rounded shadow-sm">

        <!-- Toolbar: Sort, Filters, View Switcher -->
        <div class="d-flex align-items-center mb-3">
            <h5 class="fw-bold text-dark mb-0">{{ __('production.wip_list') }}</h5>
            
            <!-- View Switcher Toggle -->
            <div class="btn-group btn-group-sm ms-3 gap-2" role="group">
                <a href="{{ route('production.wip.index', array_merge(request()->query(), ['view' => 'order'])) }}" 
                   class="btn {{ $viewMode === 'order' ? 'btn-primary' : 'btn-outline-secondary' }}" title="Consolidate WIP cards by Production Order">
                    <i class="feather-layers me-1"></i> {{ __('production.by_production_order') }}
                </a>
                <a href="{{ route('production.wip.index', array_merge(request()->query(), ['view' => 'detailed'])) }}" 
                   class="btn {{ $viewMode === 'detailed' ? 'btn-primary' : 'btn-outline-secondary' }}" title="View individual stage/batch WIP cards">
                    <i class="feather-list me-1"></i> {{ __('production.all_wip_sub_cards') }}
                </a>
            </div>

            <div class="d-flex gap-2 ms-auto">
                <form method="GET" action="{{ route('production.wip.index') }}" class="d-inline">
                    <input type="hidden" name="view" value="{{ $viewMode }}" />
                    <x-ui.filter :label="__('ui.filter')" offset="0, 5">
                        <h6 class="fw-bold text-dark fs-12 mb-3"><i class="feather-sliders me-1 text-primary"></i> {{ __('production.filter_options') }}</h6>

                        <div class="mb-3">
                            <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">{{ __('production.search_keywords') }}</label>
                            <x-ui.odoo-form-ui type="input" name="search" placeholder="Search product or order..." value="{{ request('search') }}" />
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">{{ __('production.status') }}</label>
                            <x-ui.odoo-form-ui type="select" name="status">
                                <option value="">All Statuses</option>
                                <option value="active" {{ request('status') === 'active' ? 'selected' : '' }}>Active</option>
                                <option value="quality_hold" {{ request('status') === 'quality_hold' ? 'selected' : '' }}>{{ __('production.quality_hold') }}</option>
                                <option value="rework" {{ request('status') === 'rework' ? 'selected' : '' }}>Rework</option>
                                <option value="completed" {{ request('status') === 'completed' ? 'selected' : '' }}>Completed</option>
                            </x-ui.odoo-form-ui>
                        </div>

                        <div class="d-flex gap-2 justify-content-end mt-4">
                            <x-ui.button href="{{ route('production.wip.index', ['view' => $viewMode]) }}" variant="light" class="border">
                                {{ __('production.reset') }}
                            </x-ui.button>
                            <x-ui.button type="submit" variant="primary">
                                {{ __('production.apply_filters') }}
                            </x-ui.button>
                        </div>
                    </x-ui.filter>
                </form>

                {{-- Export Options --}}
                <x-ui.import-export-dropdown type="wip" :can-import="false" :can-download-template="false" />
            </div>
        </div>

        {{-- Work Center Filter & Bulk Accordion Controls --}}
        <div class="d-flex align-items-center justify-content-between gap-3 mb-3 wip-filter-strip p-2 rounded border">
            <form method="GET" action="{{ route('production.wip.index') }}" class="d-flex align-items-center gap-2 flex-grow-1">
                <input type="hidden" name="view" value="{{ $viewMode }}" />
                @foreach(request()->except(['work_center_id', 'page']) as $k => $v)
                    <input type="hidden" name="{{ $k }}" value="{{ $v }}" />
                @endforeach
                <label class="fs-11 text-uppercase text-muted fw-bold mb-0 text-nowrap">
                    <i class="feather-cpu text-primary me-1"></i> Work Center:
                </label>
                <div style="max-width:280px; min-width:180px;">
                    <x-ui.odoo-form-ui type="select" name="work_center_id" onchange="this.form.submit()">
                        <option value="">All Work Centers</option>
                        @foreach($workCenters as $wc)
                            <option value="{{ $wc->id }}" {{ $workCenterIdFilter == $wc->id ? 'selected' : '' }}>
                                {{ $wc->name }}
                            </option>
                        @endforeach
                    </x-ui.odoo-form-ui>
                </div>
                @if($workCenterIdFilter)
                    <x-ui.button href="{{ route('production.wip.index', array_merge(request()->except(['work_center_id', 'page']), ['view' => $viewMode])) }}" variant="light" class="border text-nowrap">
                        <i class="feather-x me-1"></i> Clear
                    </x-ui.button>
                @endif
            </form>
            <div class="d-flex gap-2 flex-shrink-0">
                <x-ui.button type="button" variant="light" class="border" onclick="expandAllWorkCenters()">
                    <i class="feather-maximize-2 me-1"></i> Expand All
                </x-ui.button>
                <x-ui.button type="button" variant="light" class="border" onclick="collapseAllWorkCenters()">
                    <i class="feather-minimize-2 me-1"></i> Collapse All
                </x-ui.button>
            </div>
        </div>

        @if($viewMode === 'order')
            {{-- ORDER CONSOLIDATED VIEW --}}
            <div class="table-responsive">
                <x-ui.odoo-form-ui type="table">
                    <thead>
                        <tr>
                            <th style="width: 5%"></th>
                            <th style="width: 15%">{{ __('production.production_order') }}</th>
                            <th style="width: 20%">{{ __('production.product') }}</th>
                            <th style="width: 20%">{{ __('production.active_work_centers') }}</th>
                            <th class="text-end" style="width: 10%" title="Total physical units currently on the factory floor across all operation stages">
                                {{ __('production.shop_floor_qty') }}
                            </th>
                            <th class="text-end" style="width: 10%" title="Finished units that completed final production step ready for warehouse receipt">
                                {{ __('production.completed_fg') }}
                            </th>
                            <th class="text-end" style="width: 10%">{{ __('production.wip_value') }}</th>
                            <th style="width: 5%">Status</th>
                            <th class="text-end" style="width: 5%">{{ __('production.actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($ordersPaginator as $order)
                            @php
                                $orderId = $order->id;
                                $product = $order->product;
                                $summaries = $orderSummariesMap[$orderId] ?? collect();
                                $totalAvailable = $summaries->sum('total_available');
                                $totalCompleted = $summaries->sum('total_completed');
                                $totalValue = $summaries->sum('accrued_value');
                                $totalBatches = $summaries->sum('batch_count');
                                $hasHold = $summaries->sum('total_hold') > 0;
                                $hasRework = $summaries->sum('total_rework') > 0;
                                $orderStatus = $hasHold ? 'quality_hold' : ($hasRework ? 'rework' : ($order->status === 'completed' ? 'completed' : 'active'));
                            @endphp
                            <tr class="align-middle">
                                <td>
                                    <button class="btn btn-sm btn-light border p-1 rounded-circle" type="button" 
                                            data-bs-toggle="collapse" data-bs-target="#wip-group-{{ $orderId }}" 
                                            aria-expanded="false" aria-controls="wip-group-{{ $orderId }}"
                                            title="Expand Work Centers">
                                        <i class="feather-chevron-down fs-12"></i>
                                    </button>
                                </td>
                                <td>
                                    <a href="{{ route('production.orders.show', $orderId) }}" class="fw-bold text-primary hover-primary">
                                        {{ $order->order_number ?? 'Order #' . $orderId }}
                                    </a>
                                    <div class="fs-10 text-muted">
                                        @php $stageCount = (int) (($orderBatchPipelinesMap[$orderId] ?? collect())->first()['stage_count'] ?? 0); @endphp
                                        <span class="badge bg-soft-primary text-primary fs-10">1 Order WIP{{ $stageCount > 0 ? " · {$stageCount} WIP " . Str::plural('Stage', $stageCount) : '' }}</span>
                                    </div>
                                </td>
                                <td>
                                    <div class="d-flex flex-column">
                                        <span class="fw-semibold text-dark">{{ $product->name ?? '—' }}</span>
                                        <small class="text-muted font-monospace fs-10">{{ $product->sku ?? '' }}</small>
                                    </div>
                                </td>
                                <td>
                                    <div class="d-flex flex-wrap gap-1">
                                        @foreach($summaries as $s)
                                            <span class="badge bg-light text-dark border fs-10">
                                                {{ $s['work_center_name'] }}: {{ number_format($s['total_available'], 2) }}
                                            </span>
                                        @endforeach
                                    </div>
                                </td>
                                <td class="text-end fw-bold text-dark fs-13">
                                    {{ number_format($totalAvailable, 2) }}
                                </td>
                                <td class="text-end text-success fw-semibold fs-13">
                                    {{ number_format($totalCompleted, 2) }}
                                </td>
                                <td class="text-end text-primary fw-bold fs-13">
                                    {{ format_currency($totalValue) }}
                                    @php $txFg = (float) ($wipTransferredMap[$orderId] ?? 0); @endphp
                                    @if($txFg > 0)
                                        <div class="fs-10 text-success fw-normal">FG: {{ format_currency($txFg) }} · WIP: {{ format_currency(max(0, $totalValue - $txFg)) }}</div>
                                    @endif
                                </td>
                                <td>
                                    @if($orderStatus === 'active')
                                        <span class="badge bg-soft-success text-success text-uppercase">Active</span>
                                    @elseif($orderStatus === 'quality_hold')
                                        <span class="badge bg-soft-warning text-warning text-uppercase">{{ __('production.quality_hold') }}</span>
                                    @elseif($orderStatus === 'rework')
                                        <span class="badge bg-soft-danger text-danger text-uppercase">Rework</span>
                                    @else
                                        <span class="badge bg-soft-secondary text-secondary text-uppercase">Completed</span>
                                    @endif
                                </td>
                                @php
                                    // QR-18: with final QC, only the accepted (not yet received) quantity can be received
                                    $finalQc = $finalQcMap[$orderId] ?? null;
                                    $fqFmt = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.');
                                    $readyQtyToReceive = $finalQc ? min($totalCompleted, (float) $finalQc['summary']['allowed']) : $totalCompleted;
                                @endphp
                                <td class="text-end">
                                    @if($finalQc && $finalQc['summary']['pending'] > 0.0001)
                                        <button type="button" class="btn btn-xs btn-warning me-1 text-nowrap" data-bs-toggle="modal" data-bs-target="#finalQcModal{{ $orderId }}" title="Final quality check before warehouse receipt">
                                            <i class="feather-shield me-1"></i> Final QC ({{ $fqFmt($finalQc['summary']['pending']) }} pending)
                                        </button>
                                    @endif
                                    @if($readyQtyToReceive > 0)
                                        <button type="button" class="btn btn-xs btn-success me-1 text-nowrap" data-bs-toggle="modal" data-bs-target="#bulkFgModal{{ $orderId }}" title="Receive all completed units into warehouse">
                                            <i class="feather-arrow-down-right me-1"></i> {{ __('production.receive_completed_fg') }} ({{ $fqFmt($readyQtyToReceive) }})
                                        </button>
                                    @endif
                                    @if($finalQc && $totalCompleted > 0 && $readyQtyToReceive <= 0)
                                        <div class="fs-10 text-warning mt-1">Final QC pending — units can't be received yet</div>
                                    @endif
                                    <x-ui.action-dropdown :viewUrl="route('production.orders.show', $orderId)" />

                                    @if($finalQc)
                                        <!-- QR-18: Final QC Modal for the order's finished product -->
                                        <x-ui.modal id="finalQcModal{{ $orderId }}" title="Final Quality Check - Order #{{ $order->order_number ?? $orderId }}" size="lg"
                                            formAction="{{ route('production.wip.final-qc', $orderId) }}" submitText="Record Final QC" closeText="Cancel" class="text-start">
                                            <div class="alert alert-warning py-2 fs-12 mb-3 text-start">
                                                <i class="feather-shield me-1"></i>
                                                {{ $product->name ?? 'This product' }} has an approved quality plan. Units can be received into a warehouse only after they pass this check.
                                                <div class="mt-1">
                                                    Waiting for final QC: <strong>{{ $fqFmt($finalQc['summary']['pending']) }}</strong> ·
                                                    Accepted so far: <strong>{{ $fqFmt($finalQc['summary']['accepted']) }}</strong> ·
                                                    Rejected: <strong>{{ $fqFmt($finalQc['summary']['rejected']) }}</strong> ·
                                                    Received: <strong>{{ $fqFmt($finalQc['summary']['received']) }}</strong>
                                                </div>
                                            </div>

                                            @include('modules.production.quality.partials.checklist-inputs', ['checklistPlans' => $finalQc['checklist'], 'idPrefix' => 'fq' . $orderId])

                                            <div class="row g-3 mt-1">
                                                <div class="col-md-4">
                                                    <x-ui.odoo-form-ui type="input" label="Accepted Qty" name="accepted_qty" inputType="number" step="any" min="0" max="{{ (float) $finalQc['summary']['pending'] }}" value="{{ (float) $finalQc['summary']['pending'] }}" :required="true" />
                                                </div>
                                                <div class="col-md-4">
                                                    <x-ui.odoo-form-ui type="input" label="Rejected Qty" name="rejected_qty" inputType="number" step="any" min="0" max="{{ (float) $finalQc['summary']['pending'] }}" value="0" :required="true" />
                                                </div>
                                                <div class="col-md-4">
                                                    <x-ui.odoo-form-ui type="input" label="Defect Reason" name="defect_reason" placeholder="If rejected" />
                                                </div>
                                                <div class="col-md-12">
                                                    <x-ui.odoo-form-ui type="input" label="Remarks" name="remarks" placeholder="Final QC notes" />
                                                </div>
                                            </div>
                                        </x-ui.modal>
                                    @endif

                                    <!-- Bulk FG Modal for Order -->
                                    <x-ui.modal id="bulkFgModal{{ $orderId }}" title="Receive Finished Goods - Order #{{ $order->order_number ?? $orderId }}"
                                        formAction="{{ route('production.wip.convert-order', $orderId) }}" submitText="Receive {{ $fqFmt($readyQtyToReceive) }} Units into Warehouse" closeText="Cancel" class="text-start">
                                        <div class="alert alert-info py-2 fs-12 mb-3 text-start">
                                            <i class="feather-info me-1"></i> {{ __('production.transfer_all') }} <strong>{{ $fqFmt($readyQtyToReceive) }} completed finished units</strong> across all sub-cards for this order directly into Finished Goods warehouse inventory in one click.
                                            @if($finalQc)
                                                <div class="mt-1">Only units that passed final QC are received.</div>
                                            @endif
                                        </div>

                                        {{-- QR-04: quarantine route removed — finished goods are received as passed --}}
                                        <input type="hidden" name="quality_status" value="passed">

                                        <x-ui.odoo-form-ui type="select" label="Destination Warehouse" name="warehouse_id" :required="true">
                                            @foreach($warehouses as $wh)
                                                <option value="{{ $wh->id }}">{{ $wh->name }} {{ $wh->is_default ? '(Default)' : '' }}</option>
                                            @endforeach
                                        </x-ui.odoo-form-ui>

                                        <x-ui.odoo-form-ui type="input" label="Receipt Remarks" name="remarks" placeholder="Bulk received from Order WIP cards" />
                                    </x-ui.modal>
                                </td>
                            </tr>
                            {{-- Expandable Sub-Cards Accordion Row --}}
                            <tr class="p-0 border-0">
                                <td colspan="9" class="p-0 border-0">
                                    <div class="collapse wip-order-collapse bg-light p-3 border-bottom shadow-inner" id="wip-group-{{ $orderId }}">
                                        @php
                                            $pipelines = $orderBatchPipelinesMap[$orderId] ?? collect();
                                        @endphp

                                        {{-- Visual Batch Pipeline Tracker --}}
                                        @if($pipelines->isNotEmpty())
                                            <div class="card border mb-3 bg-white shadow-2xs">
                                                <div class="card-header bg-soft-primary py-2 px-3 d-flex justify-content-between align-items-center">
                                                    <span class="fs-12 fw-bold text-primary text-uppercase">
                                                        <i class="feather-git-commit me-1"></i> Live WIP Stage Pipeline ({{ $pipelines->first()['stage_count'] ?? 0 }} {{ Str::plural('Stage', $pipelines->first()['stage_count'] ?? 0) }})
                                                    </span>
                                                    <span class="fs-11 text-muted">{{ __('production.realtime_unit_movement') }}</span>
                                                </div>
                                                <div class="card-body p-3">
                                                    @foreach($pipelines as $pipeline)
                                                        <div class="mb-2.5 last:mb-0 p-2.5 bg-light rounded border">
                                                            <div class="d-flex justify-content-between align-items-center mb-2">
                                                                <div class="d-flex align-items-center gap-2">
                                                                    <span class="fw-bold text-dark fs-12">
                                                                        <i class="feather-box text-primary me-1"></i> {{ $pipeline['batch_number'] }}
                                                                    </span>
                                                                    <span class="badge bg-soft-primary text-primary border fs-10">
                                                                        <i class="feather-check-circle me-1"></i> FG: {{ $pipeline['product_name'] ?? 'Finished Good' }}
                                                                    </span>
                                                                </div>
                                                                <span class="badge bg-soft-info text-info border fs-10">
                                                                    Planned: {{ number_format($pipeline['planned_quantity'], 2) }} units
                                                                </span>
                                                            </div>
                                                            <div class="d-flex align-items-center flex-wrap gap-2">
                                                                @foreach($pipeline['stages'] as $index => $stage)
                                                                    <div class="d-flex align-items-center">
                                                                        <div class="p-2 rounded border {{ ($stage['stage_status'] ?? '') === 'passed' || !empty($stage['is_passed']) ? 'bg-soft-success border-success-subtle' : (($stage['stage_status'] ?? '') === 'active' || !empty($stage['is_current']) ? 'bg-soft-primary border-primary' : 'bg-white') }}" style="min-width: 195px;">
                                                                            <div class="d-flex justify-content-between align-items-center mb-1">
                                                                                <strong class="fs-11 {{ ($stage['stage_status'] ?? '') === 'passed' || !empty($stage['is_passed']) ? 'text-success' : (($stage['stage_status'] ?? '') === 'active' || !empty($stage['is_current']) ? 'text-primary' : 'text-dark') }}">{{ $stage['operation_number'] }}</strong>
                                                                                <div class="d-flex gap-1 align-items-center">
                                                                                    @if(($stage['qc_status'] ?? 'none') === 'passed')
                                                                                        <span class="badge bg-soft-success text-success border border-success-subtle fs-9" title="Quality Inspection Passed"><i class="feather-shield me-0.5"></i>{{ __('production.qc_passed') }}</span>
                                                                                    @elseif(($stage['qc_status'] ?? 'none') === 'hold')
                                                                                        <span class="badge bg-soft-danger text-danger border border-danger-subtle fs-9" title="{{ __('production.quality_hold') }}"><i class="feather-alert-octagon me-0.5"></i>{{ __('production.qc_hold') }}</span>
                                                                                    @elseif(($stage['qc_status'] ?? 'none') === 'required')
                                                                                        <span class="badge bg-soft-warning text-warning border border-warning-subtle fs-9" title="Quality Check Required"><i class="feather-shield me-0.5"></i>{{ __('production.qc_req') }}</span>
                                                                                    @endif
                                                                                    
                                                                                    @if(($stage['stage_status'] ?? '') === 'passed' || !empty($stage['is_passed']))
                                                                                        <span class="badge bg-success text-white fs-9"><i class="feather-check me-0.5"></i>PASSED</span>
                                                                                    @elseif(($stage['stage_status'] ?? '') === 'active' || !empty($stage['is_current']))
                                                                                        <span class="badge bg-primary text-white fs-9">{{ __('production.active_stage') }}</span>
                                                                                    @else
                                                                                        <span class="badge bg-secondary text-white fs-9">UPCOMING</span>
                                                                                    @endif
                                                                                </div>
                                                                            </div>
                                                                            <div class="fs-10 text-muted text-truncate" title="{{ $stage['name'] }} ({{ $stage['work_center_name'] }})">
                                                                                {{ $stage['name'] }}
                                                                            </div>
                                                                            @if(!empty($stage['wip_batches']))
                                                                                <div class="fs-10 font-monospace text-primary mt-1">
                                                                                    {{ implode(', ', $stage['wip_batches']) }}
                                                                                    @if(($stage['split_count'] ?? 0) > 0)
                                                                                        <span class="badge bg-soft-info text-info ms-1 fs-9">{{ $stage['split_count'] }} splits</span>
                                                                                    @endif
                                                                                </div>
                                                                            @endif
                                                                            @if(!empty($stage['fg_batches']))
                                                                                <div class="fs-10 font-monospace text-success mt-0.5">
                                                                                    <i class="feather-arrow-right me-0.5"></i>FG: {{ implode(', ', $stage['fg_batches']) }}
                                                                                </div>
                                                                            @endif
                                                                            <div class="fs-10 mt-1 d-flex flex-wrap align-items-center gap-1.5">
                                                                                <span class="text-success fw-bold" title="Good Output (Passed Operation)">
                                                                                    ✓ {{ number_format($stage['good_output'], 0) }}
                                                                                    @if(($stage['rework_completed'] ?? 0) > 0)
                                                                                        <span class="text-success font-normal" style="font-size: 0.72rem;" title="Includes {{ number_format($stage['rework_completed'], 0) }} Recovered via Rework">(+{{ number_format($stage['rework_completed'], 0) }} Rec)</span>
                                                                                    @endif
                                                                                </span>
                                                                                @if(($stage['pending_rework'] ?? $stage['rejected'] ?? 0) > 0)
                                                                                    <span class="text-warning fw-bold ms-1" title="Pending Rework (Awaiting Repair)">
                                                                                        ⚙ {{ number_format($stage['pending_rework'] ?? $stage['rejected'], 0) }} Rwk
                                                                                    </span>
                                                                                @endif
                                                                                @if(($stage['scrapped'] ?? 0) > 0)
                                                                                    <span class="text-danger fw-bold ms-1" title="Scrapped Quantity">
                                                                                        ✗ {{ number_format($stage['scrapped'], 0) }} Scrap
                                                                                    </span>
                                                                                @endif
                                                                            </div>
                                                                        </div>
                                                                        @if(!$loop->last)
                                                                            <i class="feather-arrow-right text-muted mx-2 fs-14"></i>
                                                                        @endif
                                                                    </div>
                                                                @endforeach
                                                            </div>
                                                        </div>
                                                    @endforeach
                                                </div>
                                            </div>
                                        @endif

                                        <div class="d-flex justify-content-between align-items-center mb-2">
                                            <h6 class="fs-12 text-uppercase fw-bold text-dark mb-0">
                                                <i class="feather-grid me-1 text-primary"></i> Work Center Breakdown for {{ $order->order_number ?? 'Order #' . $orderId }}
                                            </h6>
                                            <span class="fs-11 text-muted">{{ $totalBatches }} Order WIP {{ Str::plural('Record', $totalBatches) }}</span>
                                        </div>

                                        @foreach($summaries as $s)
                                            @php
                                                $wcId = $s['work_center_id'];
                                                $tenantId = require_tenant_id();
                                                $initialBatchesPaginator = app(\App\Domains\Production\Services\ProductionWipService::class)
                                                    ->getPaginatedWorkCenterWips($tenantId, $orderId, $wcId, null, null, 5);
                                            @endphp
                                            <div class="bg-white rounded border mb-3">
                                                <div class="bg-light px-3 py-1.5 border-bottom d-flex justify-content-between align-items-center">
                                                    <span class="fw-bold text-dark fs-12"><i class="feather-cpu text-primary me-1"></i> {{ $s['work_center_name'] }}</span>
                                                    <span class="fs-11 text-muted">
                                                        Floor Qty: <strong class="text-dark me-2">{{ number_format($s['total_available'], 2) }}</strong> | 
                                                        Completed: <strong class="text-success me-2">{{ number_format($s['total_completed'], 2) }}</strong> | 
                                                        Total Cost: <strong class="text-primary">{{ format_currency($s['accrued_value']) }}</strong>
                                                    </span>
                                                </div>
                                                <div class="table-responsive">
                                                    <table class="table table-sm align-middle mb-0 fs-12">
                                                        <thead class="bg-light fs-11 text-muted text-uppercase">
                                                            <tr>
                                                                <th>WIP Card #</th>
                                                                <th>Batch #</th>
                                                                <th>Current Stage</th>
                                                                <th class="text-end">Available Qty</th>
                                                                <th class="text-end">Completed Qty</th>
                                                                <th class="text-end">WIP Value</th>
                                                                <th>Status</th>
                                                                <th class="text-end">Action</th>
                                                            </tr>
                                                        </thead>
                                                        <tbody id="wc-batches-tbody-{{ $orderId }}-{{ $wcId }}">
                                                            @include('modules.production.wip.partials.work-center-batch-rows', ['wips' => $initialBatchesPaginator->items()])
                                                        </tbody>
                                                    </table>
                                                </div>
                                                <div id="wc-batches-pagination-{{ $orderId }}-{{ $wcId }}">
                                                    @if($initialBatchesPaginator->lastPage() > 1)
                                                        @include('modules.production.wip.partials.wc-pagination', [
                                                            'paginator'    => $initialBatchesPaginator,
                                                            'orderId'      => $orderId,
                                                            'workCenterId' => $wcId,
                                                        ])
                                                    @endif
                                                </div>
                                            </div>
                                        @endforeach
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9" class="text-center py-5 text-muted">
                                    <i class="feather-info fs-24 d-block mb-2"></i>
                                    {{ __('production.no_wips_found') }}
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </x-ui.odoo-form-ui>

                <x-ui.pagination
                    :currentPage="$ordersPaginator->currentPage()"
                    :totalPages="$ordersPaginator->lastPage()"
                    :totalResults="$ordersPaginator->total()"
                    :perPage="$ordersPaginator->perPage()"
                />
            </div>
        @else
            {{-- DETAILED CARDS VIEW --}}
            <div class="table-responsive">
                <x-ui.odoo-form-ui type="table">
                    <thead>
                        <tr>
                            <th style="width: 10%">{{ __('production.wip_number') }}</th>
                            <th style="width: 15%">{{ __('production.production_order') }}</th>
                            <th style="width: 20%">{{ __('production.product') }}</th>
                            <th style="width: 15%">{{ __('production.current_operation') }}</th>
                            <th class="text-end" style="width: 10%">{{ __('production.available_qty') }}</th>
                            <th class="text-end" style="width: 10%">{{ __('production.completed_qty') }}</th>
                            <th class="text-end" style="width: 10%">{{ __('production.wip_value') }}</th>
                            <th style="width: 5%">{{ __('production.status') }}</th>
                            <th class="text-end" style="width: 5%">{{ __('production.actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($wips as $wip)
                            <tr>
                                <td>
                                    <a href="{{ route('production.wip.show', $wip->id) }}" class="fw-bold text-primary hover-primary">
                                        WIP-#{{ str_pad($wip->id, 5, '0', STR_PAD_LEFT) }}
                                    </a>
                                </td>
                                <td>
                                    <a href="{{ route('production.orders.show', $wip->production_order_id) }}" class="fw-semibold text-dark">
                                        {{ $wip->order->order_number ?? 'Order #' . $wip->production_order_id }}
                                    </a>
                                    @if($wip->batch)
                                        <div class="fs-10 text-muted"><i class="feather-box"></i> {{ $wip->batch->batch_number }}</div>
                                    @endif
                                </td>
                                <td>
                                    <div class="d-flex flex-column">
                                        <span class="fw-semibold text-dark">{{ $wip->product->name }}</span>
                                        <small class="text-muted font-monospace fs-10">{{ $wip->product->sku }}</small>
                                    </div>
                                </td>
                                <td>
                                    @if($wip->status === 'completed')
                                        <div class="fw-semibold text-success">Finished Goods (Ready)</div>
                                        <small class="text-muted">Warehouse Stock</small>
                                    @elseif($wip->currentRoutingOperation)
                                        <div class="fw-semibold text-dark">{{ $wip->currentRoutingOperation->name }}</div>
                                        <small class="text-muted">{{ $wip->currentWorkCenter->name ?? '' }}</small>
                                    @else
                                        <span class="text-muted">—</span>
                                    @endif
                                </td>
                                <td class="text-end fw-semibold text-dark">
                                    {{ number_format($wip->available_quantity, 2) }}
                                </td>
                                <td class="text-end text-success fw-semibold">
                                    {{ number_format($wip->completed_quantity, 2) }}
                                </td>
                                <td class="text-end text-primary fw-bold">
                                    {{ format_currency($wip->total_value) }}
                                </td>

                                <td>
                                    @if($wip->status === 'active')
                                        <span class="badge bg-soft-success text-success text-uppercase">Active</span>
                                    @elseif($wip->status === 'quality_hold')
                                        <span class="badge bg-soft-warning text-warning text-uppercase">{{ __('production.quality_hold') }}</span>
                                    @elseif($wip->status === 'rework')
                                        <span class="badge bg-soft-danger text-danger text-uppercase">Rework</span>
                                    @else
                                        <span class="badge bg-soft-secondary text-secondary text-uppercase">Completed</span>
                                    @endif
                                </td>
                                <td class="text-end text-nowrap">
                                    <a href="{{ route('production.wip.show', $wip->id) }}#shopfloor-time-logs-card" class="btn btn-xs btn-soft-info py-1 px-2 fs-11 me-1" title="View Shop-Floor Time Logs">
                                        <i class="feather-clock me-1"></i>Time Logs
                                    </a>
                                    <x-ui.action-dropdown :viewUrl="route('production.wip.show', $wip->id)" />
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9" class="text-center py-5 text-muted">
                                    <i class="feather-info fs-24 d-block mb-2"></i>
                                    {{ __('production.no_wips_found') }}
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </x-ui.odoo-form-ui>
            </div>
            <x-ui.pagination
                :currentPage="$wips->currentPage()"
                :totalPages="$wips->lastPage()"
                :totalResults="$wips->total()"
                :perPage="$wips->perPage()"
            />
        @endif
        </div>
    </div>
@endsection

@push('scripts')
    <script>
        function expandAllWorkCenters() {
            document.querySelectorAll('.wip-order-collapse').forEach(function(el) {
                var c = new bootstrap.Collapse(el, { toggle: false });
                c.show();
            });
        }

        function collapseAllWorkCenters() {
            document.querySelectorAll('.wip-order-collapse').forEach(function(el) {
                var c = new bootstrap.Collapse(el, { toggle: false });
                c.hide();
            });
        }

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
            .then(function(response) { return response.json(); })
            .then(function(data) {
                tbody.style.opacity = '1';
                if (data.success) {
                    tbody.innerHTML = data.html;
                    if (paginationContainer) {
                        renderBatchPaginationControls(paginationContainer, orderId, workCenterId, data.current_page, data.last_page, data.total, data.per_page);
                    }
                }
            })
            .catch(function(err) {
                tbody.style.opacity = '1';
            });
        }

        function renderBatchPaginationControls(container, orderId, workCenterId, currentPage, lastPage, total, perPage) {
            if (lastPage <= 1) { container.innerHTML = ''; return; }
            total   = total   || (lastPage * (perPage || 5));
            perPage = perPage || 5;
            var from = Math.min((currentPage - 1) * perPage + 1, total);
            var to   = Math.min(currentPage * perPage, total);

            var html = '<div class="erp-pagination-container border-top"><ul class="erp-pagination">';

            // Prev
            html += '<li class="page-item' + (currentPage <= 1 ? ' disabled' : '') + '">';
            html += '<button type="button" class="page-link"' + (currentPage <= 1 ? ' disabled' : '') + ' onclick="loadWorkCenterBatchPage(' + orderId + ',' + workCenterId + ',' + (currentPage - 1) + ')" aria-label="Previous"><i class="feather-chevron-left"></i></button></li>';

            // Page window
            var start = Math.max(1, currentPage - 2);
            var end   = Math.min(lastPage, currentPage + 2);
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
@endpush
