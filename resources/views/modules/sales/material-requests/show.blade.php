@extends('layouts.duralux')

@section('title', __('crm.slip_details_title'))
@section('page-title', __('crm.material_requisition_slip_details'))
@section('breadcrumb')
    <a href="{{ route('sales.material-requests.index') }}">{{ __('crm.material_requests') }}</a> &gt; {{ __('crm.details') }}
@endsection

@push('styles')
    <link rel="stylesheet" href="{{ asset('assets/vendors/css/select2.min.css') }}">
    <link rel="stylesheet" href="{{ asset('assets/vendors/css/select2-theme.min.css') }}">
    <style>
        /* Fix Select2 accessible hidden select */
        select.select2-hidden-accessible {
            display: none !important;
            visibility: hidden !important;
            position: absolute !important;
            width: 1px !important;
            height: 1px !important;
            overflow: hidden !important;
            opacity: 0 !important;
            pointer-events: none !important;
        }
        .modal .select2-container--bootstrap-5 {
            width: 100% !important;
            display: block;
        }
        .action-dropdown-btn {
            display: inline-flex !important;
            align-items: center !important;
            justify-content: center !important;
            width: 32px !important;
            height: 32px !important;
            border-radius: 8px !important;
            border: 1.5px solid #cbd5e1 !important;
            background-color: #ffffff !important;
            color: #475569 !important;
            transition: all 0.28s ease !important;
            text-decoration: none !important;
            cursor: pointer !important;
        }
        .action-dropdown-btn:hover {
            background-color: color-mix(in srgb, var(--bs-primary) 10%, transparent) !important;
            border-color: var(--bs-primary) !important;
            color: var(--bs-primary) !important;
        }
        
        /* Force Duralux theme white container style with border on select2 selection box */
        #bulkWarehouseSelect + .select2-container .select2-selection,
        #bulkActionType + .select2-container .select2-selection {
            background-color: #ffffff !important;
            border: 1.5px solid #cbd5e1 !important;
            border-radius: 8px !important;
            height: 38px !important;
            display: inline-flex !important;
            align-items: center !important;
        }
        #bulkWarehouseSelect + .select2-container .select2-selection__rendered,
        #bulkActionType + .select2-container .select2-selection__rendered {
            color: var(--bs-primary) !important;
            font-weight: 600 !important;
            padding-left: 12px !important;
        }

        /* Prevent entire page/card horizontal scroll or viewport shifting */
        .erp-single-panel {
            min-width: 0 !important;
            max-width: 100% !important;
            overflow-x: hidden !important;
        }
        .odoo-sheet {
            min-width: 0 !important;
            max-width: 100% !important;
            overflow-x: hidden !important;
        }
        .table-responsive {
            min-width: 0 !important;
            max-width: 100% !important;
            overflow-x: auto !important;
            -webkit-overflow-scrolling: touch;
        }
    </style>
@endpush

@section('page-actions')
    <div class="d-flex align-items-center gap-0">
        <a href="{{ route('sales.material-requests.index') }}" class="action-dropdown-btn me-2" title="{{ __('crm.back_to_slips') }}" data-bs-toggle="tooltip">
            <i class="feather feather-arrow-left"></i>
        </a>
    </div>
@endsection

@section('content')
    <div class="erp-single-panel">
        <!-- Toast Notifications -->

        <x-ui.odoo-form-ui type="sheet">
            <!-- Header bar with title and status badge next to it -->
            <div class="d-flex align-items-center justify-content-between flex-wrap gap-3 pb-3 mb-4 border-bottom">
                <div>
                    <span class="fs-11 text-muted text-uppercase fw-bold d-block mb-1 letter-spacing-1">{{ __('crm.material_requisition_slip') }}</span>
                    <div class="d-flex align-items-center gap-2 mb-1">
                        <h4 class="fw-bold text-dark mb-0">{{ $slip->requisition_number }}</h4>
                        @php
                            $statusLower = strtolower($slip->status ?? 'pending');
                            $statusClass = 'danger';
                            $statusLabel = __('crm.pending_issue');

                            if (in_array($statusLower, ['fully issued', 'completed', 'issued'])) {
                                $statusClass = 'success';
                                $statusLabel = __('crm.fully_issued');
                            } elseif (in_array($statusLower, ['partially issued', 'partial', 'reserved'])) {
                                $statusClass = 'warning';
                                $statusLabel = $statusLower === 'reserved' ? __('crm.reserved') : __('crm.partially_issued');
                            }
                        @endphp
                        <x-ui.badge :soft="true" :variant="$statusClass" class="px-2.5 py-1 fs-11 fw-bold">
                            {{ $statusLabel }}
                        </x-ui.badge>
                    </div>
                    <span class="fs-13 text-muted">
                        {{ __('crm.generated_on') }}&nbsp;<strong class="text-dark">{{ date('d-M-Y', strtotime($slip->requisition_date)) }}</strong>
                    </span>
                </div>
            </div>

            <!-- Metadata Row -->
            <div class="row g-3 mb-4 fs-13 text-dark pb-3 border-bottom mx-0">
                @if($slip->isMaintenance())
                    <div class="col-md-3">
                        <span class="text-muted d-block fs-11 text-uppercase fw-bold mb-1">{{ __('crm.source_document') ?? 'Source Document' }}</span>
                        <div class="d-flex align-items-center gap-2">
                            <span class="badge bg-soft-warning text-warning fw-bold fs-10 text-uppercase">Maintenance</span>
                            <a href="{{ route('production.maintenance.work-orders.show', $slip->maintenance_work_order_id) }}" class="fs-14 font-monospace text-primary fw-bold text-decoration-none">
                                {{ $slip->maintenanceWorkOrder?->work_order_number ?? 'MWO #' . $slip->maintenance_work_order_id }}
                            </a>
                        </div>
                    </div>
                    <div class="col-md-5">
                        <span class="text-muted d-block fs-11 text-uppercase fw-bold mb-1">{{ __('production.machine') ?? 'Target Machine' }}</span>
                        <strong class="text-dark">{{ $slip->maintenanceWorkOrder?->machine?->name ?? '—' }} ({{ $slip->maintenanceWorkOrder?->machine?->code ?? '—' }})</strong>
                        <span class="text-muted fs-11 d-block">{{ $slip->maintenanceWorkOrder?->machine?->workCenter?->name ?? '' }}</span>
                    </div>
                    <div class="col-md-4">
                        <span class="text-muted d-block fs-11 text-uppercase fw-bold mb-1">Breakdown / Issue</span>
                        <span class="text-dark fs-12">{{ Str::limit($slip->maintenanceWorkOrder?->problem_description ?? '—', 60) }}</span>
                    </div>
                @elseif($slip->isRework())
                    <div class="col-md-3">
                        <span class="text-muted d-block fs-11 text-uppercase fw-bold mb-1">{{ __('crm.source_document') ?? 'Source Document' }}</span>
                        <div class="d-flex align-items-center gap-2">
                            <span class="badge bg-soft-info text-info fw-bold fs-10 text-uppercase">Rework Order</span>
                            <a href="{{ route('production.rework.show', $slip->rework_order_id) }}" class="fs-14 font-monospace text-primary fw-bold text-decoration-none">
                                {{ $slip->reworkOrder?->rework_number ?? 'RWK #' . $slip->rework_order_id }}
                            </a>
                        </div>
                        @if($slip->order)
                            <div class="text-muted fs-11 mt-1">
                                Parent: <a href="{{ route('production.orders.show', $slip->production_order_id) }}" class="text-primary text-decoration-none font-monospace">{{ $slip->order->order_number }}</a>
                            </div>
                        @endif
                    </div>
                    <div class="col-md-6">
                        <span class="text-muted d-block fs-11 text-uppercase fw-bold mb-1">{{ __('crm.target_product_mfg') }}</span>
                        <strong>{{ $slip->order?->product?->name ?? '—' }} ({{ $slip->order?->product?->sku ?? '—' }})</strong>
                    </div>
                    <div class="col-md-3">
                        <span class="text-muted d-block fs-11 text-uppercase fw-bold mb-1">{{ __('crm.qty_ordered') }}</span>
                        <strong class="fs-14 font-monospace">{{ (float) ($slip->order?->quantity_ordered ?? 0.0) }}</strong>
                    </div>
                @else
                    <div class="col-md-3">
                        <span class="text-muted d-block fs-11 text-uppercase fw-bold mb-1">{{ __('crm.production_order') }}</span>
                        <strong class="fs-14 font-monospace text-primary">{{ $slip->order?->order_number ?? 'MO #' . $slip->production_order_id }}</strong>
                    </div>
                    <div class="col-md-6">
                        <span class="text-muted d-block fs-11 text-uppercase fw-bold mb-1">{{ __('crm.target_product_mfg') }}</span>
                        <strong>{{ $slip->order?->product?->name ?? '—' }} ({{ $slip->order?->product?->sku ?? '—' }})</strong>
                    </div>
                    <div class="col-md-3">
                        <span class="text-muted d-block fs-11 text-uppercase fw-bold mb-1">{{ __('crm.qty_ordered') }}</span>
                        <strong class="fs-14 font-monospace">{{ (float) ($slip->order?->quantity_ordered ?? 0.0) }}</strong>
                    </div>
                @endif
            </div>

            <!-- Items Table -->
            <h5 class="fw-bold text-dark mb-3"><i class="feather-layers text-primary me-2"></i>{{ __('crm.requested_components_raw_materials') }}</h5>
            
            <!-- Bulk Actions Control Bar -->
            <div class="card border p-3 mb-4 bg-light">
                <div class="row align-items-center g-3">
                    <div class="col-md-3">
                        <label class="form-label fs-11 fw-bold text-muted mb-1 text-uppercase">{{ __('crm.choose_bulk_action_type') }}</label>
                        <select id="bulkActionType" name="action_type" class="form-select form-select-sm" data-select2-selector="default" required style="width: 100%;">
                            <option value="" selected>{{ __('crm.select_bulk_action') }}</option>
                            <option value="reserve">{{ __('crm.reserve_stock') }}</option>
                            <option value="issue">{{ __('crm.issue_stock') }}</option>
                            <option value="indent">{{ __('crm.create_indent_procurement') }}</option>
                        </select>
                    </div>
                    
                    <div class="col-md-3">
                        <label class="form-label fs-11 fw-bold text-muted mb-1 text-uppercase" id="warehouseLabel">{{ __('crm.select_warehouse_label') }}</label>
                        <select id="bulkWarehouseSelect" name="warehouse_id" class="form-select form-select-sm" data-select2-selector="default" data-master="warehouse" style="width: 100%;">
                            <option value="">{{ __('crm.select_warehouse_placeholder') }}</option>
                            <option value="__ADD_NEW__" class="fw-bold text-primary" data-master="warehouse">{{ __('crm.add_new_warehouse_opt') }}</option>
                            @foreach($warehouses as $wh)
                                <option value="{{ $wh->id }}" @selected($wh->is_default)>
                                    {{ $wh->name }} {{ $wh->is_default ? __('crm.default_wh_suffix') : '' }}
                                </option>
                            @endforeach
                        </select>
                    </div>

                    <div class="col-md-4 id-notes-field d-none">
                        <label class="form-label fs-11 fw-bold text-muted mb-1 text-uppercase" id="notesLabel">{{ __('crm.remarks_notes') }}</label>
                        <input type="text" id="bulkRemarksNotes" name="remarks" class="form-control form-control-sm" placeholder="{{ __('crm.bulk_action_remarks_placeholder') }}">
                    </div>

                    <div class="col-md-2 d-flex align-items-end justify-content-end ms-auto">
                        <button type="button" id="executeBulkActionBtn" class="btn btn-sm btn-primary w-100 py-1.5 fw-semibold d-none">
                            <i class="feather-check-square me-1"></i>{{ __('crm.execute_action') }}
                        </button>
                    </div>
                </div>
            </div>

            <div class="table-responsive border rounded">
                <table class="table table-bordered align-middle text-dark mb-0 fs-13" style="width: 100%;">
                    <thead class="bg-soft-light text-uppercase fs-11 fw-semibold text-muted">
                        <tr>
                            <th class="text-center" style="width: 44px; min-width: 44px;">
                                <input type="checkbox" id="selectAllCheckbox" class="form-check-input" disabled>
                            </th>
                            <th style="min-width: 220px;">{{ __('crm.component_product') }}</th>
                            <th class="text-center" style="white-space: nowrap; width: 12%;">{{ __('crm.planned_qty') }}</th>
                            <th class="text-center" style="white-space: nowrap; width: 12%;">{{ __('crm.reserved_qty') }}</th>
                            <th class="text-center" style="white-space: nowrap; width: 12%;">{{ __('crm.issued_qty') }}</th>
                            <th class="text-center" style="white-space: nowrap; width: 14%;">{{ __('crm.available_stock') }}</th>
                            <th class="text-center" style="width: 130px; min-width: 130px;">{{ __('crm.actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($items as $item)
                            @php
                                $remainingToIssue = max(0.0, $item->quantity_planned - $item->quantity_issued);
                                $remainingToReserve = max(0.0, $item->quantity_planned - ($item->quantity_issued + $item->quantity_reserved));
                                $totalAvailableStock = \App\Domains\Inventory\Models\ProductWarehouseStock::where('tenant_id', $slip->tenant_id)
                                    ->where('product_id', $item->product_id)
                                    ->sum('available_qty');
                                $shortageQty = max(0.0, $remainingToIssue - $item->quantity_reserved);
                                
                                // Warehouse stocks mapping
                                $stocksMap = [];
                                foreach($warehouses as $wh) {
                                    $stocksMap[$wh->id] = (float) \App\Domains\Inventory\Services\StockService::getAvailableStock($item->product_id, $wh->id);
                                }
                                $prWarehouseIds = $existingPrItems->where('product_id', $item->product_id)->pluck('warehouse_id')->toArray();
                            @endphp
                            <tr data-item-id="{{ $item->id }}" data-stocks="{{ json_encode($stocksMap) }}" data-planned="{{ $item->quantity_planned }}" data-reserved="{{ $item->quantity_reserved }}" data-issued="{{ $item->quantity_issued }}" data-pr-raised-warehouses="{{ json_encode($prWarehouseIds) }}" data-track-batch="{{ $item->product->track_batch ? 1 : 0 }}" data-track-serial="{{ $item->product->track_serial_number ? 1 : 0 }}">
                                <td class="text-center">
                                    <input type="checkbox" name="item_ids[]" value="{{ implode(',', $item->all_item_ids ?? [$item->id]) }}" class="form-check-input item-checkbox" disabled>
                                </td>
                                <td>
                                    <div class="fw-bold">{{ $item->product->name }}</div>
                                    <div class="text-muted fs-11">{{ __('crm.sku_label') }} {{ $item->product->sku }} | {{ __('crm.type_label') }} {{ ucfirst(str_replace('_', ' ', $item->product->type)) }}</div>
                                </td>
                                <td class="text-center fw-semibold">{{ (float) $item->quantity_planned }} {{ $item->uom?->code ?? $item->product?->uom?->code ?? 'PCS' }}</td>
                                <td class="text-center text-primary fw-semibold">{{ (float) $item->quantity_reserved }} {{ $item->uom?->code ?? $item->product?->uom?->code ?? 'PCS' }}</td>
                                <td class="text-center text-success fw-bold">
                                    {{ (float) $item->quantity_issued }} {{ $item->uom?->code ?? $item->product?->uom?->code ?? 'PCS' }}
                                    @if((float) $item->quantity_issued > 0 && $slip->production_order_id)
                                        @php
                                            $slipItemIds = $item->all_item_ids ?? [$item->id];
                                            $mrProdIssues = \App\Domains\Production\Models\ProductionOrderIssue::where('tenant_id', $slip->tenant_id)
                                                ->where('production_order_id', $slip->production_order_id)
                                                ->where('product_id', $item->product_id)
                                                ->whereIn('requisition_slip_item_id', $slipItemIds)
                                                ->where('quantity_issued', '>', 0)
                                                ->with(['remnant:id,remnant_code', 'inventoryBatch:id,batch_number'])
                                                ->get()
                                                ->groupBy(fn ($mpi) => $mpi->remnant_id ? 'r:' . $mpi->remnant_id : 'b:' . ($mpi->inventory_batch_id ?? 0));
                                        @endphp
                                        @if($mrProdIssues->isNotEmpty())
                                            <div class="d-flex flex-wrap gap-1 justify-content-center mt-1">
                                                @foreach($mrProdIssues as $group)
                                                    @php
                                                        $mpi = $group->first();
                                                        $grpQty = (float) $group->sum('quantity_issued');
                                                    @endphp
                                                    @if($mpi->remnant_id)
                                                        <span class="badge bg-soft-info text-info fs-10">Remnant: {{ $mpi->remnant?->remnant_code ?? ('#' . $mpi->remnant_id) }} ({{ $grpQty }})</span>
                                                    @else
                                                        <span class="badge bg-light text-dark border fs-10">Full Stock{{ $mpi->inventoryBatch ? ' · ' . $mpi->inventoryBatch->batch_number : '' }} ({{ $grpQty }})</span>
                                                    @endif
                                                @endforeach
                                            </div>
                                        @endif
                                    @endif
                                </td>
                                <td class="text-center text-muted fw-semibold">
                                    <span id="avail-stock-label-{{ $item->id }}">{{ (float) $totalAvailableStock }}</span> {{ $item->uom?->code ?? $item->product?->uom?->code ?? 'PCS' }}
                                </td>
                                <td>
                                    <div class="d-flex flex-column gap-1">
                                        @if($remainingToReserve > 0)
                                            <button type="button" class="btn btn-sm btn-soft-primary px-2 py-1 fs-11 fw-semibold w-100 text-start btn-row-reserve" data-bs-toggle="modal" data-bs-target="#reserveModal-{{ $item->id }}">
                                                <i class="feather-archive me-1"></i>{{ __('crm.reserve') }}
                                            </button>
                                        @endif

                                        @if($item->quantity_reserved > 0 || $remainingToIssue > 0)
                                            <button type="button" class="btn btn-sm btn-soft-success px-2 py-1 fs-11 fw-semibold w-100 text-start btn-row-issue" data-bs-toggle="modal" data-bs-target="#issueModal-{{ $item->id }}">
                                                <i class="feather-check-circle me-1"></i>{{ __('crm.issue') }}
                                            </button>
                                        @endif

                                        @if($remainingToIssue > 0)
                                            <span class="badge bg-warning-soft text-warning px-2 py-1 fs-12 w-100 text-center badge-row-pr-raised">
                                                <i class="feather-clock me-1"></i>{{ __('crm.pr_raised') }}
                                            </span>
                                            <button type="button" class="btn btn-sm btn-soft-danger px-2 py-1 fs-11 fw-semibold w-100 text-start btn-row-indent" data-bs-toggle="modal" data-bs-target="#shortageModal-{{ $item->id }}">
                                                <i class="feather-shopping-cart me-1"></i>{{ __('crm.create_indent') }}
                                            </button>
                                        @endif

                                        @if($remainingToIssue <= 0)
                                            <span class="text-success fs-12 fw-bold"><i class="feather-check-circle me-1"></i> {{ __('crm.fully_issued') }}</span>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-ui.odoo-form-ui>
    </div>

    <!-- Modals outside the card block using common x-ui.modal element -->
    @foreach($items as $item)
        @php
            $remainingToIssue = max(0.0, $item->quantity_planned - $item->quantity_issued);
            $remainingToReserve = max(0.0, $item->quantity_planned - ($item->quantity_issued + $item->quantity_reserved));
            $totalAvailableStock = \App\Domains\Inventory\Models\ProductWarehouseStock::where('tenant_id', $slip->tenant_id)
                ->where('product_id', $item->product_id)
                ->sum('available_qty');
            $itemRemnants = isset($availableRemnantsByProduct) ? ($availableRemnantsByProduct->get($item->product_id) ?? collect()) : collect();
            $hasAnyStock = $totalAvailableStock > 0 || $itemRemnants->isNotEmpty();
            $itemUomCode = $item->uom?->code ?? $item->product?->uom?->code ?? 'PCS';
            $shortageQty = max(0.0, $remainingToIssue - $item->quantity_reserved);
        @endphp

        <!-- Reserve Modal -->
        @if($remainingToReserve > 0 && $hasAnyStock)
            <x-ui.modal
                id="reserveModal-{{ $item->id }}"
                size="lg"
                title="{{ __('crm.reserve_stock_title', ['product' => $item->product->name]) }}"
                submitText="{{ __('crm.confirm_reservation') }}"
                formAction="{{ route('sales.material-requests.reserve', $item->id) }}"
                :centered="true"
            >
                <div class="fs-13 text-dark">
                    <div class="d-flex align-items-center justify-content-between gap-3 p-3 bg-light rounded border mb-3">
                        <div class="d-flex align-items-center gap-3">
                            <div class="avatar-text avatar-md bg-soft-primary text-primary">
                                <i class="feather-package"></i>
                            </div>
                            <div>
                                <h6 class="fw-bold text-dark mb-0">{{ $item->product->name }}</h6>
                                <small class="text-muted font-monospace">{{ __('crm.sku_label') }} {{ $item->product->sku }}</small>
                            </div>
                        </div>
                        <div class="d-flex gap-2 text-nowrap">
                            <span class="badge bg-white text-dark border fw-semibold px-2.5 py-1.5">{{ __('crm.planned_label') }} {{ (float) $item->quantity_planned }}</span>
                        </div>
                    </div>

                    @if($itemRemnants->isNotEmpty())
                        <div class="mb-3">
                            <label class="form-label fs-11 fw-bold text-uppercase mb-1 text-muted">{{ __('crm.select_warehouse') }}</label>
                            <select class="form-select form-select-sm reserve-warehouse-select" data-item-id="{{ $item->id }}" data-remaining="{{ $remainingToReserve }}" name="warehouse_id" onchange="updateReserveQtyLimit({{ $item->id }}, this, {{ $remainingToReserve }})">
                                @foreach($warehouses as $wh)
                                    @php
                                        $whAvail = \App\Domains\Inventory\Services\StockService::getAvailableStock($item->product_id, $wh->id);
                                    @endphp
                                    <option value="{{ $wh->id }}" data-avail="{{ $whAvail }}">
                                        {{ __('crm.wh_available_qty', ['name' => $wh->name, 'qty' => (float)$whAvail]) }}
                                    </option>
                                @endforeach
                            </select>
                        </div>

                        @include('modules.inventory.remnants._source_picker', [
                            'pickerId' => 'mr-reserve-' . $item->id,
                            'remnants' => $itemRemnants,
                            'uomCode' => $itemUomCode,
                            'totalQtyTarget' => 'reserve-qty-input-' . $item->id,
                            'maxTotal' => $remainingToReserve,
                            'actionLabel' => 'Reserve',
                            'showFullInput' => true,
                        ])
                        <input type="hidden" id="reserve-qty-input-{{ $item->id }}" name="quantity" value="0">
                    @else
                        <div class="row g-3 mb-3">
                            <div class="col-md-8">
                                <label class="form-label fs-11 fw-bold text-uppercase mb-1 text-muted">{{ __('crm.select_warehouse') }}</label>
                                <select class="form-select form-select-sm reserve-warehouse-select" data-item-id="{{ $item->id }}" data-remaining="{{ $remainingToReserve }}" name="warehouse_id" onchange="updateReserveQtyLimit({{ $item->id }}, this, {{ $remainingToReserve }})">
                                    @foreach($warehouses as $wh)
                                        @php
                                            $whAvail = \App\Domains\Inventory\Services\StockService::getAvailableStock($item->product_id, $wh->id);
                                        @endphp
                                        <option value="{{ $wh->id }}" data-avail="{{ $whAvail }}">
                                            {{ __('crm.wh_available_qty', ['name' => $wh->name, 'qty' => (float)$whAvail]) }}
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fs-11 fw-bold text-uppercase mb-1 text-muted">{{ __('crm.qty_to_reserve') ?? 'Qty to Reserve' }} <span class="text-lowercase fw-normal">(max: <span id="reserve-max-label-{{ $item->id }}" class="fw-bold text-dark">0</span>)</span></label>
                                <input type="number" id="reserve-qty-input-{{ $item->id }}" name="quantity" class="form-control form-control-sm fw-semibold" step="0.0001" min="0.0001" oninput="renderModalSerialSelected('reserve', {{ $item->id }})" required>
                            </div>
                        </div>
                    @endif

                    @if($item->product->track_batch)
                        @php
                            $resBatches = ($availableBatchesByProduct ?? collect())->get($item->product_id, collect());
                        @endphp
                        <div class="mb-3">
                            <label class="form-label fs-11 fw-bold text-uppercase mb-1 text-muted">Batch <span class="fw-normal text-lowercase">(optional — default Auto FIFO; scopes serial FIFO when selected)</span></label>
                            <select class="form-select form-select-sm reserve-batch-select" id="reserve-batch-select-{{ $item->id }}" data-item-id="{{ $item->id }}" name="batch_id" onchange="filterModalSerials('reserve', {{ $item->id }})">
                                <option value="">-- Auto (FIFO) --</option>
                                @foreach($resBatches as $batch)
                                    <option value="{{ $batch->id }}" data-warehouse-id="{{ $batch->warehouse_id }}">
                                        {{ $batch->batch_number }}
                                        @if($batch->expiry_date) · Exp: {{ $batch->expiry_date->format('Y-m-d') }} @endif
                                        · Avail: {{ (float) $batch->available_qty }}
                                    </option>
                                @endforeach
                            </select>
                        </div>
                    @endif

                    @if($item->product->track_serial_number)
                        @php
                            $resSerials = ($availableSerialsByProduct ?? collect())->get($item->product_id, collect());
                        @endphp
                        <div class="mb-0 border rounded p-3 bg-light">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <label class="form-label fs-11 fw-bold text-uppercase mb-0 text-muted">Serial Numbers <span class="fw-normal text-lowercase">(optional — remaining auto-filled via FIFO)</span></label>
                                <span class="badge bg-soft-info text-info fs-10 px-2 py-1" id="reserve-serial-count-{{ $item->id }}">Auto FIFO</span>
                            </div>

                            <div id="reserve-serial-selected-{{ $item->id }}" class="mb-2">
                                <div class="py-1.5 px-2.5 bg-white rounded border border-dashed text-muted fs-11 reserve-serial-empty">
                                    No serials pinned — all units will be auto-picked via FIFO.
                                </div>
                                <div class="d-flex flex-wrap gap-1.5 reserve-serial-chips"></div>
                                <div class="reserve-serial-hidden-inputs"></div>
                            </div>

                            <div class="row g-2 align-items-center">
                                <div class="col">
                                    <select
                                        id="reserve-serial-picker-{{ $item->id }}"
                                        class="form-select form-select-sm reserve-serial-picker"
                                        data-item-id="{{ $item->id }}"
                                        data-select2-selector="default"
                                        data-placeholder="-- Choose Serial Number --"
                                        style="width: 100%;"
                                    >
                                        <option value="">-- Choose Serial Number --</option>
                                        @foreach($resSerials as $sn)
                                            @php
                                                $snLabel = $sn->serial_number
                                                    . ($sn->expiry_date ? ' · Exp: ' . $sn->expiry_date->format('Y-m-d') : '')
                                                    . (($sn->current_quantity && (float) $sn->current_quantity != 1.0) ? ' · Qty: ' . (float) $sn->current_quantity : '');
                                            @endphp
                                            <option
                                                value="{{ $sn->serial_number }}"
                                                data-warehouse-id="{{ $sn->warehouse_id }}"
                                                data-batch-id="{{ $sn->batch_id ?? '' }}"
                                            >{{ $snLabel }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-auto">
                                    <button type="button" class="btn btn-sm btn-primary fw-semibold px-3" style="height: 36px;" onclick="addModalSerial('reserve', {{ $item->id }})">
                                        <i class="feather-plus me-1"></i>Add
                                    </button>
                                </div>
                            </div>
                        </div>
                    @endif
                </div>
            </x-ui.modal>
        @endif

        <!-- Issue Modal -->
        @if($item->quantity_reserved > 0 || ($remainingToIssue > 0 && $hasAnyStock))
            <x-ui.modal
                id="issueModal-{{ $item->id }}"
                size="lg"
                title="{{ __('crm.issue_stock_title', ['product' => $item->product->name]) }}"
                submitText="{{ __('crm.confirm_issue') }}"
                formAction="{{ route('sales.material-requests.issue', $item->id) }}"
                :centered="true"
            >
                <div class="fs-13 text-dark">
                    <div class="d-flex align-items-center justify-content-between gap-3 p-3 bg-light rounded border mb-3">
                        <div class="d-flex align-items-center gap-3">
                            <div class="avatar-text avatar-md bg-soft-success text-success">
                                <i class="feather-check-circle"></i>
                            </div>
                            <div>
                                <h6 class="fw-bold text-dark mb-0">{{ $item->product->name }}</h6>
                                <small class="text-muted font-monospace">{{ __('crm.sku_label') }} {{ $item->product->sku }}</small>
                            </div>
                        </div>
                        <div class="d-flex gap-2 text-nowrap">
                            <span class="badge bg-white text-dark border fw-semibold px-2.5 py-1.5">{{ __('crm.reserved_label') }} {{ (float) $item->quantity_reserved }}</span>
                            <span class="badge bg-white text-dark border fw-semibold px-2.5 py-1.5">{{ __('crm.planned_label') }} {{ (float) $item->quantity_planned }}</span>
                        </div>
                    </div>

                    @if($itemRemnants->isNotEmpty())
                        <div class="mb-3">
                            <label class="form-label fs-11 fw-bold text-uppercase mb-1 text-muted">{{ __('crm.select_warehouse') }}</label>
                            <select class="form-select form-select-sm issue-warehouse-select" data-item-id="{{ $item->id }}" data-remaining-issue="{{ $remainingToIssue }}" data-reserved="{{ $item->quantity_reserved }}" name="warehouse_id" onchange="updateIssueQtyLimit({{ $item->id }}, this, {{ $remainingToIssue }}, {{ $item->quantity_reserved }})">
                                @foreach($warehouses as $wh)
                                    @php
                                        $whAvail = \App\Domains\Inventory\Services\StockService::getAvailableStock($item->product_id, $wh->id);
                                    @endphp
                                    <option value="{{ $wh->id }}" data-avail="{{ $whAvail }}" {{ $item->warehouse_id == $wh->id ? 'selected' : '' }}>
                                        {{ __('crm.wh_available_qty', ['name' => $wh->name, 'qty' => (float)$whAvail]) }}
                                    </option>
                                @endforeach
                            </select>
                        </div>

                        @include('modules.inventory.remnants._source_picker', [
                            'pickerId' => 'mr-issue-' . $item->id,
                            'remnants' => $itemRemnants,
                            'uomCode' => $itemUomCode,
                            'totalQtyTarget' => 'issue-qty-input-' . $item->id,
                            'maxTotal' => $remainingToIssue,
                            'actionLabel' => 'Issue',
                            'showFullInput' => true,
                        ])
                        <input type="hidden" id="issue-qty-input-{{ $item->id }}" name="quantity" value="0">
                    @else
                        <div class="row g-3 mb-3">
                            <div class="col-md-8">
                                <label class="form-label fs-11 fw-bold text-uppercase mb-1 text-muted">{{ __('crm.select_warehouse') }}</label>
                                <select class="form-select form-select-sm issue-warehouse-select" data-item-id="{{ $item->id }}" data-remaining-issue="{{ $remainingToIssue }}" data-reserved="{{ $item->quantity_reserved }}" name="warehouse_id" onchange="updateIssueQtyLimit({{ $item->id }}, this, {{ $remainingToIssue }}, {{ $item->quantity_reserved }})">
                                    @foreach($warehouses as $wh)
                                        @php
                                            $whAvail = \App\Domains\Inventory\Services\StockService::getAvailableStock($item->product_id, $wh->id);
                                        @endphp
                                        <option value="{{ $wh->id }}" data-avail="{{ $whAvail }}" {{ $item->warehouse_id == $wh->id ? 'selected' : '' }}>
                                            {{ __('crm.wh_available_qty', ['name' => $wh->name, 'qty' => (float)$whAvail]) }}
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fs-11 fw-bold text-uppercase mb-1 text-muted">{{ __('crm.qty_to_issue') ?? 'Qty to Issue' }} <span class="text-lowercase fw-normal">(max: <span id="issue-max-label-{{ $item->id }}" class="fw-bold text-dark">0</span>)</span></label>
                                <input type="number" id="issue-qty-input-{{ $item->id }}" name="quantity" class="form-control form-control-sm fw-semibold" step="0.0001" min="0.0001" oninput="renderIssueSerialSelected({{ $item->id }})" required>
                            </div>
                        </div>
                    @endif

                    @if($item->product->track_batch)
                        @php
                            $itemBatches = ($availableBatchesByProduct ?? collect())->get($item->product_id, collect());
                        @endphp
                        <div class="mb-3">
                            <label class="form-label fs-11 fw-bold text-uppercase mb-1 text-muted">Batch <span class="fw-normal text-lowercase">(optional — default Auto FIFO; scopes serial FIFO when selected)</span></label>
                            <select class="form-select form-select-sm issue-batch-select" id="issue-batch-select-{{ $item->id }}" data-item-id="{{ $item->id }}" name="batch_id" onchange="filterIssueSerials({{ $item->id }})">
                                <option value="">-- Auto (FIFO) --</option>
                                @foreach($itemBatches as $batch)
                                    <option value="{{ $batch->id }}" data-warehouse-id="{{ $batch->warehouse_id }}">
                                        {{ $batch->batch_number }}
                                        @if($batch->expiry_date) · Exp: {{ $batch->expiry_date->format('Y-m-d') }} @endif
                                        · Avail: {{ (float) $batch->available_qty }}
                                    </option>
                                @endforeach
                            </select>
                        </div>
                    @endif

                    @if($item->product->track_serial_number)
                        @php
                            $itemSerials = ($availableSerialsByProduct ?? collect())->get($item->product_id, collect());
                        @endphp
                        <div class="mb-3 border rounded p-3 bg-light">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <label class="form-label fs-11 fw-bold text-uppercase mb-0 text-muted">Serial Numbers <span class="fw-normal text-lowercase">(optional — remaining auto-filled via FIFO)</span></label>
                                <span class="badge bg-soft-info text-info fs-10 px-2 py-1" id="issue-serial-count-{{ $item->id }}">Auto FIFO</span>
                            </div>

                            <div id="issue-serial-selected-{{ $item->id }}" class="mb-2">
                                <div class="py-1.5 px-2.5 bg-white rounded border border-dashed text-muted fs-11 issue-serial-empty">
                                    No serials pinned — all units will be auto-picked via FIFO.
                                </div>
                                <div class="d-flex flex-wrap gap-1.5 issue-serial-chips"></div>
                                <div class="issue-serial-hidden-inputs"></div>
                            </div>

                            <div class="row g-2 align-items-center">
                                <div class="col">
                                    <select
                                        id="issue-serial-picker-{{ $item->id }}"
                                        class="form-select form-select-sm issue-serial-picker"
                                        data-item-id="{{ $item->id }}"
                                        data-select2-selector="default"
                                        data-placeholder="-- Choose Serial Number --"
                                        style="width: 100%;"
                                    >
                                        <option value="">-- Choose Serial Number --</option>
                                        @foreach($itemSerials as $sn)
                                            @php
                                                $snLabel = $sn->serial_number
                                                    . ($sn->expiry_date ? ' · Exp: ' . $sn->expiry_date->format('Y-m-d') : '')
                                                    . (($sn->current_quantity && (float) $sn->current_quantity != 1.0) ? ' · Qty: ' . (float) $sn->current_quantity : '');
                                            @endphp
                                            <option
                                                value="{{ $sn->serial_number }}"
                                                data-warehouse-id="{{ $sn->warehouse_id }}"
                                                data-batch-id="{{ $sn->batch_id ?? '' }}"
                                            >{{ $snLabel }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-auto">
                                    <button type="button" class="btn btn-sm btn-primary fw-semibold px-3" style="height: 36px;" onclick="addIssueSerial({{ $item->id }})">
                                        <i class="feather-plus me-1"></i>Add
                                    </button>
                                </div>
                            </div>
                        </div>
                    @endif

                    <div class="mb-0">
                        <label class="form-label fs-11 fw-bold text-uppercase mb-1 text-muted">{{ __('crm.remarks') }}</label>
                        <input type="text" name="remarks" class="form-control form-control-sm" placeholder="{{ __('crm.issued_remarks_placeholder') }}">
                    </div>
                </div>
            </x-ui.modal>
        @endif

        <!-- Shortage Modal (Indent) -->
        @if($remainingToIssue > 0)
            <x-ui.modal
                id="shortageModal-{{ $item->id }}"
                title="{{ __('crm.create_indent_title', ['product' => $item->product->name]) }}"
                submitText="{{ __('crm.raise_purchase_requisition') }}"
                formAction="{{ route('sales.material-requests.create-pr', $item->id) }}"
                :centered="true"
            >
                <div class="fs-13 text-dark">
                    <div class="d-flex align-items-center gap-3 p-3 bg-light rounded border mb-4">
                        <div class="avatar-text avatar-md bg-soft-danger text-danger">
                            <i class="feather-shopping-cart"></i>
                        </div>
                        <div>
                            <h6 class="fw-bold text-dark mb-0">{{ $item->product->name }}</h6>
                            <small class="text-muted font-monospace">{{ __('crm.sku_label') }} {{ $item->product->sku }} | {{ __('crm.shortage_label') }} <span class="shortage-badge-val-{{ $item->id }}">{{ $shortageQty }}</span></small>
                        </div>
                    </div>

                    <p class="mb-3">{{ __('crm.draft_pr_shortage_desc') }} <strong><span class="shortage-text-val-{{ $item->id }}">{{ $shortageQty }}</span> {{ $item->uom?->code ?? $item->product?->uom?->code ?? 'PCS' }}</strong>.</p>

                    <div class="mb-3">
                        <label class="form-label fs-11 fw-bold mb-1 text-muted">{{ __('crm.destination_warehouse') }} <span class="text-danger">*</span></label>
                        <select class="form-select form-select-sm shortage-warehouse-select" name="warehouse_id" required>
                            @foreach($warehouses as $wh)
                                <option value="{{ $wh->id }}" @selected($wh->id == $item->warehouse_id)>
                                    {{ $wh->name }}
                                </option>
                            @endforeach
                        </select>
                        <div class="text-muted fs-11 mt-1">{{ __('crm.target_warehouse_procurement_help') }}</div>
                    </div>

                    <div class="mb-0">
                        <label class="form-label fs-11 fw-bold mb-1 text-muted">{{ __('crm.notes') }}</label>
                        <textarea class="form-control form-control-sm" name="notes" rows="2" placeholder="{{ __('crm.urgent_shortage_notes_placeholder') }}"></textarea>
                    </div>
                </div>
            </x-ui.modal>
        @endif
    @endforeach

    <!-- Confirm Bulk Action Modal -->
    <x-ui.modal
        id="confirmBulkActionModal"
        title="{{ __('crm.confirm_bulk_action') }}"
        :submitText="__('crm.confirm_execute')"
        formAction="{{ route('sales.material-requests.bulk-action', $slip->id) }}"
        :centered="true"
        size="lg"
    >
        <div class="fs-13 text-dark">
            <!-- Hidden inputs dynamically injected by Javascript -->
            <div id="bulk-hidden-fields"></div>

            <div class="alert alert-info border py-2 mb-3">
                <i class="feather-info me-1"></i> {{ __('crm.review_adjust_quantities_desc') }}
            </div>

            <div id="bulk-fifo-hint" class="alert alert-warning border py-2 mb-3 fs-12 d-none">
                <i class="feather-layers me-1"></i> Tracked items use <strong>Auto (FIFO)</strong>. Need a specific batch or serial? Use the single <strong>Issue</strong> button.
            </div>

            <div class="table-responsive shadow-sm border rounded" style="max-height: 350px; overflow-y: auto; overflow-x: hidden !important;">
                <table class="table table-bordered table-sm align-middle fs-13 mb-0">
                    <thead class="bg-light fw-bold text-muted">
                        <tr>
                            <th>{{ __('crm.product') }}</th>
                            <th class="text-center" style="width: 25%">{{ __('crm.stock') }}</th>
                            <th class="text-center" style="width: 30%">{{ __('crm.qty_to_action') }}</th>
                        </tr>
                    </thead>
                    <tbody id="confirm-items-tbody">
                        <!-- Dynamically populated by JS -->
                    </tbody>
                </table>
            </div>
        </div>
    </x-ui.modal>

    <x-ui.master-modals :masters="['warehouse']" />
@endsection

@push('scripts')
    <script>
        function updateReserveQtyLimit(itemId, select, remainingToReserve) {
            if (!select || select.selectedIndex === -1) return;
            const selectedOption = select.options[select.selectedIndex];
            if (!selectedOption) return;
            const avail = parseFloat(selectedOption.getAttribute('data-avail')) || 0.0;
            
            // Limit reserve quantity: min of remaining to reserve and warehouse available stock
            const maxVal = Math.min(remainingToReserve, avail);
            
            const $input = $(`#reserve-qty-input-${itemId}`);
            $input.attr('max', maxVal);
            $input.val(maxVal > 0 ? maxVal : '');
            $(`#reserve-max-label-${itemId}`).text(maxVal);

            filterModalBatches('reserve', itemId, select.value);
            filterModalSerials('reserve', itemId, select.value);
        }

        function updateIssueQtyLimit(itemId, select, remainingToIssue, reservedQty) {
            if (!select || select.selectedIndex === -1) return;
            const selectedOption = select.options[select.selectedIndex];
            if (!selectedOption) return;
            const avail = parseFloat(selectedOption.getAttribute('data-avail')) || 0.0;
            
            // Limit issue quantity: min of remaining to issue and (reserved stock + warehouse available stock)
            const maxVal = Math.min(remainingToIssue, reservedQty + avail);
            
            const $input = $(`#issue-qty-input-${itemId}`);
            $input.attr('max', maxVal);
            $input.val(maxVal > 0 ? maxVal : '');
            $(`#issue-max-label-${itemId}`).text(maxVal);

            filterModalBatches('issue', itemId, select.value);
            filterModalSerials('issue', itemId, select.value);
        }

        function filterModalBatches(mode, itemId, warehouseId) {
            const $batchSel = $(`#${mode}-batch-select-${itemId}`);
            if (!$batchSel.length) return;
            const wh = String(warehouseId || '');
            let resetSelection = false;
            $batchSel.find('option').each(function () {
                const optWh = $(this).data('warehouse-id');
                if (optWh === undefined || optWh === '') {
                    $(this).prop('hidden', false).prop('disabled', false);
                    return;
                }
                const match = !wh || String(optWh) === wh;
                $(this).prop('hidden', !match).prop('disabled', !match);
                if (!match && $(this).is(':selected')) {
                    resetSelection = true;
                }
            });
            if (resetSelection) {
                $batchSel.val('');
            }
        }

        function filterIssueBatches(itemId, warehouseId) { filterModalBatches('issue', itemId, warehouseId); }

        window.__mrSerialOptions = window.__mrSerialOptions || {};
        window.__mrSelectedSerials = window.__mrSelectedSerials || {};

        function mrSerialKey(mode, itemId) {
            return `${mode}:${itemId}`;
        }

        function cacheModalSerialOptions(mode, itemId) {
            const key = mrSerialKey(mode, itemId);
            const $sel = $(`#${mode}-serial-picker-${itemId}`);
            if (!$sel.length || window.__mrSerialOptions[key]) return;
            window.__mrSerialOptions[key] = $sel.find('option').filter(function () {
                return $(this).val() !== '';
            }).map(function () {
                return {
                    value: String($(this).val()),
                    text: $(this).text(),
                    warehouseId: String($(this).data('warehouse-id') || ''),
                    batchId: String($(this).data('batch-id') || ''),
                };
            }).get();
        }

        function initModalSerialPicker(mode, itemId) {
            const $sel = $(`#${mode}-serial-picker-${itemId}`);
            if (!$sel.length || typeof $.fn.select2 !== 'function') return;
            cacheModalSerialOptions(mode, itemId);
            const $modal = $(`#${mode}Modal-${itemId}`);
            const $dropdownParent = $modal.find('.modal-content').length ? $modal.find('.modal-content') : $modal;

            if ($sel.hasClass('select2-hidden-accessible')) {
                $sel.select2('destroy');
            }
            $sel.select2({
                theme: 'bootstrap-5',
                dropdownParent: $dropdownParent,
                width: '100%',
                placeholder: '-- Choose Serial Number --',
                allowClear: false,
                closeOnSelect: true,
            });
        }

        function filterModalSerials(mode, itemId, warehouseId) {
            const key = mrSerialKey(mode, itemId);
            const $sel = $(`#${mode}-serial-picker-${itemId}`);
            if (!$sel.length) return;
            cacheModalSerialOptions(mode, itemId);
            const wh = String(warehouseId !== undefined ? warehouseId : ($(`#${mode}Modal-${itemId} input[type="hidden"][name="warehouse_id"]`).val() || $(`#${mode}Modal-${itemId} select.${mode}-warehouse-select`).val() || ''));
            const batchId = String($(`#${mode}-batch-select-${itemId}`).val() || '');
            const selected = window.__mrSelectedSerials[key] || [];

            const validSelected = selected.filter(function (val) {
                const opt = (window.__mrSerialOptions[key] || []).find(o => o.value === val);
                if (!opt) return false;
                return (!wh || opt.warehouseId === wh) && (!batchId || opt.batchId === batchId);
            });
            window.__mrSelectedSerials[key] = validSelected;

            $sel.empty().append(new Option('-- Choose Serial Number --', '', true, false));
            (window.__mrSerialOptions[key] || []).forEach(function (opt) {
                const matchWh = !wh || opt.warehouseId === wh;
                const matchBatch = !batchId || opt.batchId === batchId;
                const alreadyAdded = validSelected.includes(opt.value);
                if (matchWh && matchBatch && !alreadyAdded) {
                    $sel.append(new Option(opt.text, opt.value, false, false));
                }
            });

            if (typeof $.fn.select2 === 'function') {
                initModalSerialPicker(mode, itemId);
            }
            $sel.val('').trigger('change.select2');
            renderModalSerialSelected(mode, itemId);
        }

        function addModalSerial(mode, itemId) {
            const key = mrSerialKey(mode, itemId);
            const $sel = $(`#${mode}-serial-picker-${itemId}`);
            if (!$sel.length) return;
            const val = String($sel.val() || '').trim();
            if (!val) return;
            window.__mrSelectedSerials[key] = window.__mrSelectedSerials[key] || [];
            if (!window.__mrSelectedSerials[key].includes(val)) {
                window.__mrSelectedSerials[key].push(val);
            }
            filterModalSerials(mode, itemId);
        }

        function removeModalSerial(mode, itemId, val) {
            const key = mrSerialKey(mode, itemId);
            const list = window.__mrSelectedSerials[key] || [];
            window.__mrSelectedSerials[key] = list.filter(v => v !== String(val));
            filterModalSerials(mode, itemId);
        }

        function renderModalSerialSelected(mode, itemId) {
            const key = mrSerialKey(mode, itemId);
            const $wrap = $(`#${mode}-serial-selected-${itemId}`);
            const $badge = $(`#${mode}-serial-count-${itemId}`);
            if (!$wrap.length) return;
            const selected = window.__mrSelectedSerials[key] || [];
            const $empty = $wrap.find(`.${mode}-serial-empty`);
            const $chips = $wrap.find(`.${mode}-serial-chips`).empty();
            const $hidden = $wrap.find(`.${mode}-serial-hidden-inputs`).empty();

            if (selected.length === 0) {
                $empty.removeClass('d-none');
                $badge.removeClass('bg-soft-primary text-primary bg-soft-danger text-danger').addClass('bg-soft-info text-info').text('Auto FIFO');
                return;
            }

            $empty.addClass('d-none');
            const targetQty = Math.ceil(parseFloat($(`#${mode}-qty-input-${itemId}`).val()) || 0);
            const remainingFifo = Math.max(0, targetQty - selected.length);
            if (targetQty > 0 && remainingFifo > 0) {
                $badge.removeClass('bg-soft-info text-info bg-soft-danger text-danger').addClass('bg-soft-primary text-primary').text(`${selected.length} picked · ${remainingFifo} FIFO`);
            } else if (targetQty > 0 && selected.length > targetQty) {
                $badge.removeClass('bg-soft-info text-info bg-soft-primary text-primary').addClass('bg-soft-danger text-danger').text(`${selected.length} picked (max ${targetQty})`);
            } else {
                $badge.removeClass('bg-soft-info text-info bg-soft-danger text-danger').addClass('bg-soft-primary text-primary').text(`${selected.length} selected`);
            }
            selected.forEach(function (val) {
                const opt = (window.__mrSerialOptions[key] || []).find(o => o.value === val);
                const label = opt ? opt.text : val;
                $chips.append(
                    $('<span>', { class: 'badge bg-white text-dark border d-inline-flex align-items-center gap-1 px-2 py-1 fs-11 font-monospace shadow-xs' })
                        .append($('<span>').text(label))
                        .append(
                            $('<button>', {
                                type: 'button',
                                class: 'btn-close btn-close-sm ms-1',
                                style: 'width: 0.45rem; height: 0.45rem;',
                                title: 'Remove',
                            }).on('click', function () { removeModalSerial(mode, itemId, val); })
                        )
                );
                $hidden.append($('<input>', { type: 'hidden', name: 'serial_numbers[]', value: val }));
            });
        }

        function filterIssueSerials(itemId, warehouseId) { filterModalSerials('issue', itemId, warehouseId); }
        function addIssueSerial(itemId) { addModalSerial('issue', itemId); }
        function removeIssueSerial(itemId, val) { removeModalSerial('issue', itemId, val); }
        function renderIssueSerialSelected(itemId) { renderModalSerialSelected('issue', itemId); }

        $(document).ready(function () {
            $('.reserve-warehouse-select').each(function () {
                const itemId = $(this).data('item-id');
                const remaining = parseFloat($(this).data('remaining')) || 0.0;
                updateReserveQtyLimit(itemId, this, remaining);
            });

            $('.issue-warehouse-select').each(function () {
                const itemId = $(this).data('item-id');
                const remaining = parseFloat($(this).data('remaining-issue')) || 0.0;
                const reserved = parseFloat($(this).data('reserved')) || 0.0;
                updateIssueQtyLimit(itemId, this, remaining, reserved);
            });

            $('.reserve-serial-picker').each(function () {
                initModalSerialPicker('reserve', $(this).data('item-id'));
            });
            $('.issue-serial-picker').each(function () {
                initModalSerialPicker('issue', $(this).data('item-id'));
            });

            $(document).on('shown.bs.modal', 'div[id^="reserveModal-"], div[id^="issueModal-"]', function () {
                const mode = this.id.startsWith('reserveModal-') ? 'reserve' : 'issue';
                $(this).find(`.${mode}-serial-picker`).each(function () {
                    initModalSerialPicker(mode, $(this).data('item-id'));
                });
            });

            // Advanced Grid-based Bulk Action Logic
            const $selectAll = $('#selectAllCheckbox');
            const $bulkActionType = $('#bulkActionType');
            const $bulkWarehouseSelect = $('#bulkWarehouseSelect');
            const $executeBtn = $('#executeBulkActionBtn');

            function updateModalShortageQty(itemId) {
                const $row = $(`tr[data-item-id="${itemId}"]`);
                const planned = parseFloat($row.data('planned')) || 0.0;
                const reserved = parseFloat($row.data('reserved')) || 0.0;
                const issued = parseFloat($row.data('issued')) || 0.0;
                const stocks = $row.data('stocks') || {};
                
                const modalWarehouseId = $(`#shortageModal-${itemId} select[name="warehouse_id"]`).val();
                const warehouseStock = parseFloat(stocks[modalWarehouseId]) || 0.0;
                
                const remainingToIssue = Math.max(0.0, planned - issued);
                const shortageQty = Math.max(0.0, remainingToIssue - (reserved + warehouseStock));
                
                $(`.shortage-badge-val-${itemId}`).text(shortageQty);
                $(`.shortage-text-val-${itemId}`).text(shortageQty);
            }

            $(document).on('change', 'div[id^="shortageModal-"] select[name="warehouse_id"]', function() {
                const itemId = $(this).closest('.modal').attr('id').split('-')[1];
                updateModalShortageQty(itemId);
            });

            function updateRowStockAndActions($row, warehouseId) {
                const itemId = $row.data('item-id');
                const planned = parseFloat($row.data('planned')) || 0.0;
                const reserved = parseFloat($row.data('reserved')) || 0.0;
                const issued = parseFloat($row.data('issued')) || 0.0;
                const stocks = $row.data('stocks') || {};
                
                const warehouseStock = parseFloat(stocks[warehouseId]) || 0.0;

                const remainingToIssue = Math.max(0.0, planned - issued);
                const remainingToReserve = Math.max(0.0, planned - (issued + reserved));
                const shortageQty = Math.max(0.0, remainingToIssue - (reserved + warehouseStock));

                // Dynamically update Available Stock label in the row
                if (warehouseId) {
                    $(`#avail-stock-label-${itemId}`).text(warehouseStock);
                } else {
                    $(`#avail-stock-label-${itemId}`).text(0.0);
                }

                // Toggle Reserve Button
                if (remainingToReserve > 0 && warehouseStock > 0) {
                    $row.find('.btn-row-reserve').show();
                } else {
                    $row.find('.btn-row-reserve').hide();
                }

                // Toggle Issue Button
                if (reserved > 0 || (remainingToIssue > 0 && warehouseStock > 0)) {
                    $row.find('.btn-row-issue').show();
                } else {
                    $row.find('.btn-row-issue').hide();
                }

                // Toggle Indent Button / PR Raised badge
                const prRaisedWarehouses = $row.data('pr-raised-warehouses') || [];
                const isPrRaisedForSelectedWarehouse = prRaisedWarehouses.includes(parseInt(warehouseId)) || prRaisedWarehouses.includes(String(warehouseId));

                if (remainingToIssue > 0) {
                    if (isPrRaisedForSelectedWarehouse) {
                        $row.find('.btn-row-indent').hide();
                        $row.find('.badge-row-pr-raised').show();
                    } else if (shortageQty > 0) {
                        $row.find('.btn-row-indent').show();
                        $row.find('.badge-row-pr-raised').hide();
                    } else {
                        $row.find('.btn-row-indent').hide();
                        $row.find('.badge-row-pr-raised').hide();
                    }
                } else {
                    $row.find('.btn-row-indent').hide();
                    $row.find('.badge-row-pr-raised').hide();
                }

                // Sync the individual modals' warehouse select to match the top selected warehouse
                if (warehouseId) {
                    const $resSel = $(`#reserveModal-${itemId} select.reserve-warehouse-select`);
                    if ($resSel.length) {
                        $resSel.val(warehouseId).prop('disabled', true);
                        let $hidden = $(`#reserveModal-${itemId} input[type="hidden"][name="warehouse_id"]`);
                        if (!$hidden.length) {
                            $resSel.after($('<input>', { type: 'hidden', name: 'warehouse_id', value: warehouseId }));
                        } else {
                            $hidden.val(warehouseId);
                        }
                        updateReserveQtyLimit(itemId, $resSel[0], remainingToReserve);
                    }
                    const $issSel = $(`#issueModal-${itemId} select.issue-warehouse-select`);
                    if ($issSel.length) {
                        $issSel.val(warehouseId).prop('disabled', true);
                        let $hidden = $(`#issueModal-${itemId} input[type="hidden"][name="warehouse_id"]`);
                        if (!$hidden.length) {
                            $issSel.after($('<input>', { type: 'hidden', name: 'warehouse_id', value: warehouseId }));
                        } else {
                            $hidden.val(warehouseId);
                        }
                        updateIssueQtyLimit(itemId, $issSel[0], remainingToIssue, reserved);
                    }
                    const $shSel = $(`#shortageModal-${itemId} select.shortage-warehouse-select`);
                    if ($shSel.length) {
                        $shSel.val(warehouseId).prop('disabled', true);
                        let $hidden = $(`#shortageModal-${itemId} input[type="hidden"][name="warehouse_id"]`);
                        if (!$hidden.length) {
                            $shSel.after($('<input>', { type: 'hidden', name: 'warehouse_id', value: warehouseId }));
                        } else {
                            $hidden.val(warehouseId);
                        }
                        updateModalShortageQty(itemId);
                    }
                }

                return {
                    planned,
                    reserved,
                    issued,
                    warehouseStock,
                    remainingToIssue,
                    remainingToReserve,
                    shortageQty
                };
            }

            function updateGridStates() {
                const action = $bulkActionType.val();
                const warehouseId = $bulkWarehouseSelect.val();

                if (warehouseId === '__ADD_NEW__') {
                    return;
                }

                if (!action) {
                    $('.id-notes-field').addClass('d-none');
                    $executeBtn.addClass('d-none');
                    disableAllGridRows();
                    return;
                }

                $executeBtn.removeClass('d-none');

                if (action === 'reserve') {
                    $('#warehouseLabel').text("{{ __('crm.select_warehouse_label') }}");
                    $('.id-notes-field').addClass('d-none');
                    $bulkWarehouseSelect.prop('required', true);
                } else if (action === 'issue') {
                    $('#warehouseLabel').text("{{ __('crm.select_warehouse_label') }}");
                    $('.id-notes-field').removeClass('d-none');
                    $('#notesLabel').text("{{ __('crm.remarks') }}");
                    $('#bulkRemarksNotes').attr('placeholder', "{{ __('crm.issued_remarks_placeholder') }}");
                    $bulkWarehouseSelect.prop('required', true);
                } else if (action === 'indent') {
                    $('#warehouseLabel').text("{{ __('crm.destination_warehouse_label') }}");
                    $('.id-notes-field').removeClass('d-none');
                    $('#notesLabel').text("{{ __('crm.notes') }}");
                    $('#bulkRemarksNotes').attr('placeholder', "{{ __('crm.urgent_shortage_notes_placeholder') }}");
                    $bulkWarehouseSelect.prop('required', true);
                }

                if (action !== 'indent' && !warehouseId) {
                    disableAllGridRows();
                    return;
                }

                let eligibleRowsCount = 0;

                $('table tbody tr[data-item-id]').each(function () {
                    const $row = $(this);
                    const metrics = updateRowStockAndActions($row, warehouseId);

                    let isEligible = false;
                    let maxVal = 0.0;

                    if (action === 'reserve') {
                        maxVal = Math.min(metrics.remainingToReserve, metrics.warehouseStock);
                        if (maxVal > 0.0001) {
                            isEligible = true;
                        }
                    } else if (action === 'issue') {
                        maxVal = Math.min(metrics.remainingToIssue, metrics.reserved + metrics.warehouseStock);
                        if (maxVal > 0.0001) {
                            isEligible = true;
                        }
                    } else if (action === 'indent') {
                        const prRaisedWarehouses = $row.data('pr-raised-warehouses') || [];
                        const isPrRaisedForSelectedWarehouse = prRaisedWarehouses.includes(parseInt(warehouseId)) || prRaisedWarehouses.includes(String(warehouseId));
                        if (isPrRaisedForSelectedWarehouse) {
                            isEligible = false;
                        } else {
                            maxVal = metrics.shortageQty;
                            if (maxVal > 0.0001) {
                                isEligible = true;
                            }
                        }
                    }

                    const $checkbox = $row.find('.item-checkbox');

                    if (isEligible) {
                        $checkbox.prop('disabled', false);
                        eligibleRowsCount++;
                    } else {
                        $checkbox.prop('disabled', true).prop('checked', false);
                    }
                });

                if (eligibleRowsCount > 0) {
                    $selectAll.prop('disabled', false);
                } else {
                    $selectAll.prop('disabled', true).prop('checked', false);
                }

                updateSelectAllState();
            }

            function disableAllGridRows() {
                $('.item-checkbox').prop('disabled', true).prop('checked', false);
                $selectAll.prop('disabled', true).prop('checked', false);
                
                const warehouseId = $bulkWarehouseSelect.val();
                
                $('table tbody tr[data-item-id]').each(function () {
                    updateRowStockAndActions($(this), warehouseId);
                });
            }

            function updateSelectAllState() {
                const $enabledCheckboxes = $('.item-checkbox:not(:disabled)');
                if ($enabledCheckboxes.length > 0) {
                    const allChecked = $enabledCheckboxes.length === $enabledCheckboxes.filter(':checked').length;
                    $selectAll.prop('checked', allChecked);
                } else {
                    $selectAll.prop('checked', false);
                }
            }

            $bulkActionType.on('change', function () {
                updateGridStates();
            });

            $bulkWarehouseSelect.on('change', updateGridStates);

            $selectAll.on('change', function () {
                $('.item-checkbox:not(:disabled)').prop('checked', this.checked);
            });

            $(document).on('change', '.item-checkbox', updateSelectAllState);

            // Execute button with Toast notifications and confirmation modal population
            $executeBtn.on('click', function () {
                const action = $bulkActionType.val();
                const warehouseId = $bulkWarehouseSelect.val();
                const remarks = $('#bulkRemarksNotes').val();

                if (typeof Swal === 'undefined') {
                    alert('Swal library is missing!');
                    return;
                }

                const toast = Swal.mixin({
                    toast: true,
                    position: 'top-end',
                    showConfirmButton: false,
                    timer: 3000,
                    timerProgressBar: true
                });

                if (!action) {
                    toast.fire({
                        icon: 'error',
                        title: 'Choose bulk action type first'
                    });
                    return;
                }

                if (action !== 'indent' && !warehouseId) {
                    toast.fire({
                        icon: 'error',
                        title: 'Choose warehouse first'
                    });
                    return;
                }

                const $checked = $('.item-checkbox:checked');
                if ($checked.length === 0) {
                    toast.fire({
                        icon: 'error',
                        title: 'Please select at least one item'
                    });
                    return;
                }

                // If valid, populate and launch the Confirm Modal
                const $hiddenFields = $('#bulk-hidden-fields');
                $hiddenFields.empty();

                // Append main parameters
                $hiddenFields.append($('<input>', { type: 'hidden', name: 'action_type', value: action }));
                if (warehouseId) {
                    $hiddenFields.append($('<input>', { type: 'hidden', name: 'warehouse_id', value: warehouseId }));
                }
                if (action === 'issue') {
                    $hiddenFields.append($('<input>', { type: 'hidden', name: 'remarks', value: remarks }));
                } else if (action === 'indent') {
                    $hiddenFields.append($('<input>', { type: 'hidden', name: 'notes', value: remarks }));
                }

                const $tbody = $('#confirm-items-tbody');
                $tbody.empty();

                let actionLabel = 'Process';
                if (action === 'reserve') actionLabel = 'Reserve';
                if (action === 'issue') actionLabel = 'Issue';
                if (action === 'indent') actionLabel = 'Indent';

                $('#confirmBulkActionModalLabel').text(`Confirm Bulk ${actionLabel}`);

                let hasTrackedIssueItem = false;

                $checked.each(function () {
                    const $row = $(this).closest('tr');
                    const itemId = $row.data('item-id');
                    const itemIdsStr = $row.find('.item-checkbox').val();
                    const productName = $row.find('td:nth-child(2) div.fw-bold').text();
                    const sku = $row.find('td:nth-child(2) div.text-muted').text();
                    const isTracked = String($row.data('track-batch')) === '1' || String($row.data('track-serial')) === '1';
                    const stocks = $row.data('stocks') || {};
                    const warehouseStock = parseFloat(stocks[warehouseId]) || 0.0;
                    
                    const planned = parseFloat($row.data('planned')) || 0.0;
                    const reserved = parseFloat($row.data('reserved')) || 0.0;
                    const issued = parseFloat($row.data('issued')) || 0.0;
                    
                    const remainingToIssue = Math.max(0.0, planned - issued);
                    const remainingToReserve = Math.max(0.0, planned - (issued + reserved));
                    const shortageQty = Math.max(0.0, remainingToIssue - reserved);

                    let maxVal = 0.0;
                    let defaultQty = 0.0;

                    if (action === 'reserve') {
                        maxVal = Math.min(remainingToReserve, warehouseStock);
                        defaultQty = maxVal;
                    } else if (action === 'issue') {
                        maxVal = Math.min(remainingToIssue, reserved + warehouseStock);
                        defaultQty = maxVal;
                        if (isTracked) {
                            hasTrackedIssueItem = true;
                        }
                    } else if (action === 'indent') {
                        maxVal = shortageQty;
                        defaultQty = maxVal;
                    }

                    // Add hidden item ID input
                    $hiddenFields.append($('<input>', { type: 'hidden', name: 'item_ids[]', value: itemIdsStr }));

                    const fifoBadge = (action === 'issue' && isTracked)
                        ? '<span class="badge bg-soft-info text-info ms-1 fs-10">Auto FIFO</span>'
                        : '';

                    // Build table row
                    const trHtml = `
                        <tr>
                            <td>
                                <div class="fw-bold">${productName}</div>
                                <small class="text-muted font-monospace">${sku}</small>${fifoBadge}
                            </td>
                            <td class="text-center font-monospace">${action === 'indent' ? '—' : warehouseStock}</td>
                            <td class="text-center">
                                <input type="number" name="action_qtys[${itemIdsStr}]" class="form-control form-control-sm text-center fw-semibold mx-auto" style="max-width: 100px;" step="0.0001" min="0.0001" max="${maxVal}" value="${defaultQty}" required>
                            </td>
                        </tr>
                    `;
                    $tbody.append(trHtml);
                });

                $('#bulk-fifo-hint').toggleClass('d-none', !hasTrackedIssueItem);

                // Show modal
                const modal = new bootstrap.Modal(document.getElementById('confirmBulkActionModal'));
                modal.show();
            });

            // Trigger grid update on ready
            updateGridStates();
        });
    </script>
@endpush
