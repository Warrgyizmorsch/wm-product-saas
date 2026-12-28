@extends('layouts.duralux')

@section('title', __('inventory.item_details') . ' | SaaS ERP')
@section('page-title', __('inventory.item_details'))
@section('breadcrumb', __('inventory.inventory_items_details'))

@push('styles')
    <style>
        .erp-media-box {
            background: #ffffff;
            border: 1px solid #e9ecef;
            border-radius: 8px;
            padding: 20px;
        }
        .gallery-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(115px, 1fr));
            gap: 12px;
        }
        .gallery-card-item {
            position: relative;
            border-radius: 8px;
            background: #ffffff;
            border: 1px solid #e2e8f0;
            box-shadow: 0 1px 3px rgba(0,0,0,0.05);
            overflow: hidden;
            transition: transform 0.15s ease, box-shadow 0.15s ease;
            aspect-ratio: 1 / 1;
        }
        .gallery-card-item:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(0,0,0,0.1);
            border-color: #cbd5e1;
        }
        .gallery-card-item img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }
        .gallery-view-overlay {
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: rgba(15, 23, 42, 0.55);
            display: flex;
            align-items: center;
            justify-content: center;
            opacity: 0;
            transition: opacity 0.2s ease;
            color: #ffffff;
            text-decoration: none;
        }
        .gallery-card-item:hover .gallery-view-overlay {
            opacity: 1;
            color: #ffffff;
        }
    </style>
@endpush

@section('page-actions')
    <div class="d-flex gap-2">
        <a href="{{ route('inventory.products.index') }}" class="btn btn-light">
            <i class="feather-arrow-left me-2"></i>{{ __('inventory.back') }}
        </a>
        @if($product->item_type === 'Goods')
            <a href="{{ route('inventory.products.opening-stock', $product) }}" class="btn btn-soft-warning">
                <i class="feather-package me-2"></i>{{ __('inventory.opening_stock') }}
            </a>
        @endif
        <a href="{{ route('inventory.products.edit', $product) }}" class="btn btn-primary">
            <i class="feather-edit me-2"></i>{{ __('inventory.edit_item') }}
        </a>
    </div>
@endsection

@section('content')
    <div class="row">
        <!-- Main details card -->
        <div class="col-12">
            <div class="card border-0 shadow-sm p-4 p-md-5 bg-white mb-4">
                <!-- Item Summary Header -->
                <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 border-bottom pb-3">
                    <div class="d-flex align-items-center gap-3">
                        <div class="avatar avatar-xl rounded-3 border bg-light d-flex align-items-center justify-content-center overflow-hidden flex-shrink-0 shadow-2xs" style="width: 68px; height: 68px;">
                            @if($product->main_image_url)
                                <img src="{{ $product->main_image_url }}" alt="{{ $product->name }}" class="w-100 h-100 object-fit-cover" onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';">
                                <div class="avatar-text avatar-lg bg-soft-primary text-primary fs-4 fw-bold d-none align-items-center justify-content-center w-100 h-100">
                                    {{ strtoupper(substr($product->name, 0, 2)) }}
                                </div>
                            @else
                                <div class="avatar-text avatar-lg bg-soft-primary text-primary fs-4 fw-bold d-flex align-items-center justify-content-center w-100 h-100">
                                    {{ strtoupper(substr($product->name, 0, 2)) }}
                                </div>
                            @endif
                        </div>
                        <div>
                            <h3 class="fw-bold text-dark mb-1">{{ $product->name }}</h3>
                            <div class="d-flex gap-2 align-items-center">
                                <span class="text-muted fs-13 font-monospace">{{ $product->sku }}</span>
                                <span class="text-muted">|</span>
                                @if($product->item_type === 'Goods')
                                    <span class="badge bg-soft-info text-info fs-11">{{ __('inventory.goods') }}</span>
                                @else
                                    <span class="badge bg-soft-warning text-warning fs-11">{{ __('inventory.service') }}</span>
                                @endif
                                <span class="text-muted">|</span>
                                @if($product->status === 'active')
                                    <span class="badge bg-soft-success text-success fs-11">{{ __('inventory.active') }}</span>
                                @else
                                    <span class="badge bg-soft-danger text-danger fs-11">{{ __('inventory.inactive') }}</span>
                                @endif
                            </div>
                        </div>
                    </div>
                    
                    <!-- Stock and Valuation Summary (Only for Goods) -->
                    @if($product->item_type === 'Goods')
                        @php
                            $isFifoMethod = ($product->inventory_valuation_method ?? 'FIFO') === 'FIFO';
                            $calculatedAssetValue = 0;
                            if ($product->variation_type === 'Variant') {
                                foreach ($warehouses as $wh) {
                                    $whQty = $product->variants->sum(fn($v) => $v->warehouseStocks->where('warehouse_id', $wh->id)->sum('quantity'));
                                    if ($isFifoMethod) {
                                        $whLots = $product->stockTransactions
                                            ->where('warehouse_id', $wh->id)
                                            ->where('type', 'IN')
                                            ->where('balance_qty', '>', 0);
                                        $whFifoBal = (float)$whLots->sum('balance_qty');
                                        $whFifoVal = (float)$whLots->sum(fn($tx) => (float)$tx->balance_qty * (float)$tx->unit_cost);
                                        if ($whFifoBal > 0) {
                                            $calculatedAssetValue += ($whQty * ($whFifoVal / $whFifoBal));
                                        } else {
                                            $calculatedAssetValue += $product->variants->sum(fn($v) => $v->warehouseStocks->where('warehouse_id', $wh->id)->sum(fn($ws) => $ws->quantity * $ws->unit_cost));
                                        }
                                    } else {
                                        $calculatedAssetValue += $product->variants->sum(fn($v) => $v->warehouseStocks->where('warehouse_id', $wh->id)->sum(fn($ws) => $ws->quantity * $ws->unit_cost));
                                    }
                                }
                            } else {
                                foreach ($product->warehouseStocks as $ws) {
                                    if ($isFifoMethod) {
                                        $whLots = $product->stockTransactions
                                            ->where('warehouse_id', $ws->warehouse_id)
                                            ->where('type', 'IN')
                                            ->where('balance_qty', '>', 0);
                                        $whFifoBal = (float)$whLots->sum('balance_qty');
                                        $whFifoVal = (float)$whLots->sum(fn($tx) => (float)$tx->balance_qty * (float)$tx->unit_cost);
                                        if ($whFifoBal > 0) {
                                            $calculatedAssetValue += ((float)$ws->quantity * ($whFifoVal / $whFifoBal));
                                        } else {
                                            $calculatedAssetValue += ((float)$ws->quantity * (float)$ws->unit_cost);
                                        }
                                    } else {
                                        $calculatedAssetValue += ((float)$ws->quantity * (float)$ws->unit_cost);
                                    }
                                }
                            }
                        @endphp
                        @php
                            $remnantList = $remnants ?? collect();
                            $remnantQtyTotal = (float) $remnantList->sum('current_quantity');
                            $remnantValueTotal = (float) $remnantList->sum(fn($r) => (float) $r->current_quantity * (float) $r->unit_cost);
                            $remnantPiecesTotal = (int) $remnantList->sum('pieces');
                            $fmtQty = function ($val) {
                                $n = round((float) $val, 4);
                                return floor($n) == $n ? number_format($n, 0) : rtrim(rtrim(number_format($n, 4), '0'), '.');
                            };
                        @endphp
                        <div class="d-flex gap-4 text-end mt-3 mt-md-0 flex-wrap">
                            <div>
                                <span class="text-muted fs-11 text-uppercase d-block">{{ __('inventory.stock_on_hand') }}</span>
                                <h4 class="fw-bold text-dark mb-0">
                                    {{ $fmtQty((float)$product->total_stock + $remnantQtyTotal) }}
                                    <span class="fs-12 fw-normal text-muted">{{ $product->uom?->code ?? 'pcs' }}</span>
                                </h4>
                                @if($remnantQtyTotal > 0)
                                    <span class="fs-11 text-info d-block">
                                        Incl. {{ $fmtQty($remnantQtyTotal) }} {{ $product->uom?->code ?? 'pcs' }} in {{ $remnantPiecesTotal }} remnant pc{{ $remnantPiecesTotal === 1 ? '' : 's' }}
                                    </span>
                                @endif
                            </div>
                            <div class="border-start ps-4">
                                <span class="text-muted fs-11 text-uppercase d-block">{{ __('inventory.asset_value') }}</span>
                                <h4 class="fw-bold text-dark mb-0">
                                    {{ format_currency($calculatedAssetValue + $remnantValueTotal) }}
                                </h4>
                                @if($remnantValueTotal > 0)
                                    <span class="fs-11 text-muted d-block">Incl. {{ format_currency($remnantValueTotal) }} remnants</span>
                                @endif
                            </div>
                        </div>
                    @endif
                </div>

                <!-- Tabs Navigation -->
                <ul class="nav nav-tabs border-bottom mb-4" id="itemDetailsTabs" role="tablist">
                    <li class="nav-item" role="presentation">
                        <button class="nav-link active fw-bold" id="overview-tab" data-bs-toggle="tab" data-bs-target="#overview-pane" type="button" role="tab" aria-controls="overview-pane" aria-selected="true">
                            <i class="feather-info me-1"></i>{{ __('inventory.overview') }}
                        </button>
                    </li>
                    @if($product->item_type === 'Goods')
                        <li class="nav-item" role="presentation">
                            <button class="nav-link fw-bold" id="stock-tab" data-bs-toggle="tab" data-bs-target="#stock-pane" type="button" role="tab" aria-controls="stock-pane" aria-selected="false">
                                <i class="feather-home me-1"></i>{{ __('inventory.warehouse_stock') }}
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link fw-bold" id="ledger-tab" data-bs-toggle="tab" data-bs-target="#ledger-pane" type="button" role="tab" aria-controls="ledger-pane" aria-selected="false">
                                <i class="feather-list me-1"></i>{{ __('inventory.stock_ledger') }}
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link fw-bold" id="reservations-tab" data-bs-toggle="tab" data-bs-target="#reservations-pane" type="button" role="tab" aria-controls="reservations-pane" aria-selected="false">
                                <i class="feather-bookmark me-1"></i>{{ __('inventory.reservations') }}
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link fw-bold" id="remnants-tab" data-bs-toggle="tab" data-bs-target="#remnants-pane" type="button" role="tab" aria-controls="remnants-pane" aria-selected="false">
                                <i class="feather-scissors me-1"></i>Remnants
                                @if(($remnants ?? collect())->count() > 0)
                                    <span class="badge bg-soft-info text-info ms-1">{{ $remnants->count() }}</span>
                                @endif
                            </button>
                        </li>
                        @if($product->track_serial_number)
                            <li class="nav-item" role="presentation">
                                <button class="nav-link fw-bold" id="serials-tab" data-bs-toggle="tab" data-bs-target="#serials-pane" type="button" role="tab" aria-controls="serials-pane" aria-selected="false">
                                    <i class="feather-hash me-1"></i>{{ __('inventory.tracked_serial_numbers') }}
                                </button>
                            </li>
                        @endif
                        @if($product->track_batch)
                            <li class="nav-item" role="presentation">
                                <button class="nav-link fw-bold" id="batches-tab" data-bs-toggle="tab" data-bs-target="#batches-pane" type="button" role="tab" aria-controls="batches-pane" aria-selected="false">
                                    <i class="feather-layers me-1"></i>{{ __('inventory.batch_log_tracking') }}
                                </button>
                            </li>
                        @endif
                    @endif
                    @if($product->variation_type === 'Variant')
                        <li class="nav-item" role="presentation">
                            <button class="nav-link fw-bold" id="variants-tab" data-bs-toggle="tab" data-bs-target="#variants-pane" type="button" role="tab" aria-controls="variants-pane" aria-selected="false">
                                <i class="feather-git-branch me-1"></i>{{ __('inventory.variants') }} ({{ $product->variants->count() }})
                            </button>
                        </li>
                    @endif
                </ul>

                <!-- Tabs Content -->
                <div class="tab-content" id="itemDetailsTabsContent">
                    <!-- Tab 1: Overview -->
                    <div class="tab-pane fade show active" id="overview-pane" role="tabpanel" aria-labelledby="overview-tab">
                        @php
                            $getAccountDisplay = function($accValue) use ($product) {
                                if (!$accValue) return '—';
                                $tenantId = $product->tenant_id ?? (tenant_id() ?? 1);
                                $coa = app(\App\Domains\Accounting\Services\AccountResolverService::class)->resolveAccount($accValue, $tenantId);
                                if ($coa) {
                                    return ($coa->code ? $coa->code . ' - ' : '') . $coa->name;
                                }
                                return $accValue;
                            };
                        @endphp
                        <div class="row g-4 fs-13 text-dark">
                            <!-- Left Column: Attributes & Details -->
                            <div class="col-lg-6 border-end">
                                <h6 class="fw-bold text-primary mb-3"><i class="feather-info me-2"></i>{{ __('inventory.item_specifications') }}</h6>
                                
                                <table class="table table-borderless align-middle mb-4">
                                    <tbody>
                                        <tr>
                                            <td class="text-muted" style="width: 160px;">{{ __('inventory.unit_of_measure') }}</td>
                                            <td class="fw-semibold">{{ $product->uom ? ($product->uom->name . ' (' . $product->uom->code . ')') : '—' }}</td>
                                        </tr>
                                        @php
                                            $typeMap = [
                                                'raw_material'  => ['label' => __('inventory.raw_material'),    'color' => 'warning'],
                                                'semi_finished' => ['label' => __('inventory.semi_finished'),   'color' => 'info'],
                                                'finished_good' => ['label' => __('inventory.finished_good'),   'color' => 'success'],
                                                'consumable'    => ['label' => __('inventory.consumable'),      'color' => 'secondary'],
                                                'service'       => ['label' => __('inventory.service'),         'color' => 'primary'],
                                                'component'     => ['label' => __('inventory.component'),       'color' => 'danger'],
                                            ];
                                            $typeInfo = $typeMap[$product->type] ?? ['label' => ucfirst(str_replace('_', ' ', $product->type ?? 'N/A')), 'color' => 'secondary'];
                                        @endphp
                                        <tr>
                                            <td class="text-muted">{{ __('inventory.material_type') }}</td>
                                            <td>
                                                <span class="badge bg-soft-{{ $typeInfo['color'] }} text-{{ $typeInfo['color'] }} border border-{{ $typeInfo['color'] }}-subtle px-2 py-1 fw-semibold fs-11">
                                                    {{ $typeInfo['label'] }}
                                                </span>
                                            </td>
                                        </tr>
                                        <tr>
                                            <td class="text-muted">{{ __('inventory.supplier_method') }}</td>
                                            <td class="fw-semibold text-capitalize">{{ strtolower($product->supplier_method ?? '') === 'buy' || strtolower($product->supplier_method ?? '') === 'trade' || empty($product->supplier_method) ? __('inventory.trade') : (strtolower($product->supplier_method ?? '') === 'manufacture' ? __('inventory.manufacture') : ucfirst($product->supplier_method)) }}</td>
                                        </tr>
                                        <tr>
                                            <td class="text-muted">{{ __('inventory.brand') }}</td>
                                            <td class="fw-semibold">{{ $product->brand ?: '—' }}</td>
                                        </tr>
                                        <tr>
                                            <td class="text-muted">{{ __('inventory.manufacturer') }}</td>
                                            <td class="fw-semibold">{{ $product->manufacturer ?: '—' }}</td>
                                        </tr>
                                        <tr>
                                            <td class="text-muted">{{ __('inventory.part_number_mpn') }}</td>
                                            <td class="fw-semibold font-monospace">{{ $product->mpn ?: '—' }}</td>
                                        </tr>
                                    </tbody>
                                </table>

                                <h6 class="fw-bold text-primary mb-3"><i class="feather-box me-2"></i>{{ __('inventory.inventory_tracking_settings') }}</h6>
                                <table class="table table-borderless align-middle mb-4">
                                    <tbody>
                                        <tr>
                                            <td class="text-muted" style="width: 160px;">{{ __('inventory.inventory_account') }}</td>
                                            <td class="fw-semibold text-dark">{{ $getAccountDisplay($product->inventory_account) }}</td>
                                        </tr>
                                        <tr>
                                            <td class="text-muted">{{ __('inventory.valuation_method') }}</td>
                                            <td class="fw-semibold">{{ $product->inventory_valuation_method ?: 'FIFO' }}</td>
                                        </tr>
                                        <tr>
                                            <td class="text-muted">{{ __('inventory.reorder_point') }}</td>
                                            <td class="fw-semibold">
                                                @if($product->reorder_point)
                                                    {{ number_format($product->reorder_point, 0) }} {{ $product->uom?->code ?? 'pcs' }}
                                                @else
                                                    —
                                                @endif
                                            </td>
                                        </tr>
                                        <tr>
                                            <td class="text-muted">{{ __('inventory.min_order_qty') }}</td>
                                            <td class="fw-semibold">
                                                {{ number_format($product->minimum_order_qty ?? 1, 2) }} {{ $product->uom?->code ?? 'pcs' }}
                                            </td>
                                        </tr>
                                        <tr>
                                            <td class="text-muted">{{ __('inventory.order_multiple') }}</td>
                                            <td class="fw-semibold">
                                                {{ number_format($product->order_multiple ?? 1, 2) }} {{ $product->uom?->code ?? 'pcs' }}
                                            </td>
                                        </tr>
                                        <tr>
                                            <td class="text-muted">{{ __('inventory.opening_stock') }}</td>
                                            <td class="fw-semibold">
                                                @if($product->opening_stock)
                                                    {{ number_format($product->opening_stock, 0) }} {{ $product->uom?->code ?? 'pcs' }} 
                                                    <span class="text-muted font-monospace fs-11">(@ {{ format_currency($product->opening_stock_rate) }}/{{ __('inventory.unit') }})</span>
                                                @else
                                                    —
                                                @endif
                                            </td>
                                        </tr>
                                        <tr>
                                            <td class="text-muted">{{ __('inventory.tracking_mode') }}</td>
                                            <td>
                                                <div class="d-flex gap-2">
                                                    <span class="badge {{ $product->track_batch ? 'bg-soft-success text-success' : 'bg-soft-secondary text-muted' }} fs-11">
                                                        {{ __('inventory.batch_tracking') }}: {{ $product->track_batch ? __('inventory.enabled') : __('inventory.disabled') }}
                                                    </span>
                                                    <span class="badge {{ $product->track_serial_number ? 'bg-soft-success text-success' : 'bg-soft-secondary text-muted' }} fs-11">
                                                        {{ __('inventory.serial_tracking') }}: {{ $product->track_serial_number ? __('inventory.enabled') : __('inventory.disabled') }}
                                                    </span>
                                                </div>
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>

                                <h6 class="fw-bold text-primary mb-3"><i class="feather-hash me-2"></i>{{ __('inventory.barcode_identifiers') }}</h6>
                                <table class="table table-borderless align-middle mb-4">
                                    <tbody>
                                        <tr>
                                            <td class="text-muted" style="width: 160px;">{{ __('inventory.barcode') }}</td>
                                            <td class="fw-semibold font-monospace">{{ $product->barcode ?: '—' }}</td>
                                        </tr>
                                        <tr>
                                            <td class="text-muted">{{ __('inventory.upc') }}</td>
                                            <td class="fw-semibold font-monospace">{{ $product->upc ?: '—' }}</td>
                                        </tr>
                                        <tr>
                                            <td class="text-muted">{{ __('inventory.ean') }}</td>
                                            <td class="fw-semibold font-monospace">{{ $product->ean ?: '—' }}</td>
                                        </tr>
                                        <tr>
                                            <td class="text-muted">{{ __('inventory.isbn') }}</td>
                                            <td class="fw-semibold font-monospace">{{ $product->isbn ?: '—' }}</td>
                                        </tr>
                                    </tbody>
                                </table>

                                @if($product->description)
                                    <h6 class="fw-bold text-primary mb-2"><i class="feather-file-text me-2"></i>{{ __('inventory.description_notes') }}</h6>
                                    <p class="text-muted bg-light p-3 rounded" style="white-space: pre-wrap;">{{ $product->description }}</p>
                                @endif
                            </div>

                            <!-- Right Column: Financial & Physical details -->
                            <div class="col-lg-6">
                                <h6 class="fw-bold text-primary mb-3"><i class="feather-dollar-sign me-2"></i>{{ __('inventory.sales_purchase_info') }}</h6>
                                <table class="table table-borderless align-middle mb-4">
                                    <tbody>
                                        <tr>
                                            <td class="text-muted" style="width: 160px;">{{ __('inventory.selling_price') }}</td>
                                            <td class="fw-bold text-success">{{ format_currency($product->selling_price) }}</td>
                                        </tr>
                                        <tr>
                                            <td class="text-muted">{{ __('inventory.sales_account') }}</td>
                                            <td class="fw-semibold text-dark">{{ $getAccountDisplay($product->sales_account) }}</td>
                                        </tr>
                                        <tr>
                                            <td class="text-muted">{{ __('inventory.purchase_cost') }}</td>
                                            <td class="fw-bold text-danger">{{ format_currency($product->cost_price) }}</td>
                                        </tr>
                                        <tr>
                                            <td class="text-muted">{{ __('inventory.purchase_account') }}</td>
                                            <td class="fw-semibold text-dark">{{ $getAccountDisplay($product->purchase_account) }}</td>
                                        </tr>
                                        <tr>
                                            <td class="text-muted">{{ __('inventory.hsn_sac_code') }}</td>
                                            <td class="fw-semibold font-monospace">{{ $product->hsn_sac ?: '—' }}</td>
                                        </tr>
                                        <tr>
                                            <td class="text-muted">{{ __('inventory.gst_rate') }}</td>
                                            <td class="fw-semibold">{{ $product->gst_rate }}%</td>
                                        </tr>
                                        <tr>
                                            <td class="text-muted">{{ __('inventory.preferred_vendor') }}</td>
                                            <td class="fw-semibold">{{ $product->vendor ? $product->vendor->name : '—' }}</td>
                                        </tr>
                                    </tbody>
                                </table>

                                <h6 class="fw-bold text-primary mb-3"><i class="feather-maximize me-2"></i>{{ __('inventory.dimensions_weight') }}</h6>
                                <table class="table table-borderless align-middle mb-4">
                                    <tbody>
                                        <tr>
                                            <td class="text-muted" style="width: 160px;">{{ __('inventory.dimensions_lwh') }}</td>
                                            <td class="fw-semibold">
                                                @if($product->length || $product->width || $product->height)
                                                    {{ $product->length ?: 0 }} x {{ $product->width ?: 0 }} x {{ $product->height ?: 0 }} {{ $product->dimension_unit }}
                                                @else
                                                    —
                                                @endif
                                            </td>
                                        </tr>
                                        <tr>
                                            <td class="text-muted">{{ __('inventory.weight') }}</td>
                                            <td class="fw-semibold">
                                                @if($product->weight)
                                                    {{ $product->weight }} {{ $product->weight_unit }}
                                                @else
                                                    —
                                                @endif
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <!-- Product Media Gallery Showcase -->
                        @if($product->images->isNotEmpty())
                            <div class="border-top pt-4 mt-4">
                                <div class="d-flex justify-content-between align-items-center mb-3">
                                    <h6 class="fw-bold text-primary mb-0 d-flex align-items-center gap-2">
                                        <i class="feather-image"></i>
                                        <span>{{ __('inventory.product_media_gallery') }}</span>
                                    </h6>
                                    <x-ui.badge variant="primary" :soft="true">
                                        {{ $product->images->count() }} {{ __('inventory.photos') }}
                                    </x-ui.badge>
                                </div>
                                
                                <div class="gallery-grid">
                                    @foreach($product->images as $img)
                                        <div class="gallery-card-item">
                                            <img src="{{ $img->url }}" alt="{{ $img->alt_text ?: $product->name }}">
                                            @if($img->is_primary)
                                                <span class="badge bg-primary position-absolute top-0 start-0 m-1.5 fs-10" style="z-index: 4;">
                                                    <i class="feather-star me-1"></i>{{ __('inventory.is_main') }}
                                                </span>
                                            @endif
                                            <a href="{{ $img->url }}" target="_blank" class="gallery-view-overlay" title="{{ __('inventory.view_detail') }}">
                                                <i class="feather-maximize-2 fs-18"></i>
                                            </a>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @endif
                    </div> <!-- Close Tab 1: Overview Pane -->

                    <!-- Tab 2: Warehouse Stock -->
                    @if($product->item_type === 'Goods')
                        <div class="tab-pane fade" id="stock-pane" role="tabpanel" aria-labelledby="stock-tab">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <div>
                                    <h6 class="fw-bold mb-0 text-dark">{{ __('inventory.stock_on_hand_by_warehouse') }}</h6>
                                    <p class="text-muted fs-12 mb-0">{{ __('inventory.opening_stock_levels_help') }}</p>
                                </div>
                                <a href="{{ route('inventory.products.opening-stock', $product) }}" class="btn btn-soft-warning btn-sm">
                                    <i class="feather-package me-1"></i>{{ __('inventory.update_opening_stock') }}
                                </a>
                            </div>
                            <div class="table-responsive">
                                <table class="table table-bordered align-middle">
                                    <thead class="table-light text-muted">
                                        <tr>
                                            <th>{{ __('inventory.warehouse_code') }}</th>
                                            <th>{{ __('inventory.warehouse_name') }}</th>
                                            <th class="text-end">{{ __('inventory.stock_on_hand') }}</th>
                                            <th class="text-end">{{ __('inventory.reserved_stock') }}</th>
                                            <th class="text-end">{{ __('inventory.available_stock') }}</th>
                                            <th class="text-end">{{ __('inventory.valuation_cost') }}</th>
                                            <th class="text-end">{{ __('inventory.total_asset_value') }}</th>
                                            <th>{{ __('inventory.alert_reorder_level') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody class="fs-13 text-dark">
                                        @if($product->variation_type === 'Variant')
                                            <!-- Sum warehouse stock for child variants -->
                                            @foreach($warehouses as $wh)
                                                @php
                                                    $qty = $product->variants->sum(fn($v) => $v->warehouseStocks->where('warehouse_id', $wh->id)->sum('quantity'));
                                                    $reserved = $product->variants->sum(fn($v) => $v->warehouseStocks->where('warehouse_id', $wh->id)->sum('reserved_qty'));
                                                    $available = $product->variants->sum(fn($v) => $v->warehouseStocks->where('warehouse_id', $wh->id)->sum('available_qty'));
                                                    
                                                    if ($isFifoMethod) {
                                                        $whLots = $product->stockTransactions
                                                            ->where('warehouse_id', $wh->id)
                                                            ->where('type', 'IN')
                                                            ->where('balance_qty', '>', 0);
                                                        $whFifoBal = (float)$whLots->sum('balance_qty');
                                                        $whFifoVal = (float)$whLots->sum(fn($tx) => (float)$tx->balance_qty * (float)$tx->unit_cost);
                                                        $distinctRates = $whLots->pluck('unit_cost')->map(fn($r) => round((float)$r, 2))->unique();

                                                        if ($whFifoBal > 0) {
                                                            $whAvgCost = $whFifoVal / $whFifoBal;
                                                            $totalValuation = (float)$qty * $whAvgCost;
                                                        } else {
                                                            $totalValuation = $product->variants->sum(fn($v) => $v->warehouseStocks->where('warehouse_id', $wh->id)->sum(fn($ws) => $ws->quantity * $ws->unit_cost));
                                                            $whAvgCost = $qty > 0 ? ($totalValuation / $qty) : $product->cost_price;
                                                        }
                                                    } else {
                                                        $totalValuation = $product->variants->sum(fn($v) => $v->warehouseStocks->where('warehouse_id', $wh->id)->sum(fn($ws) => $ws->quantity * $ws->unit_cost));
                                                        $whAvgCost = $qty > 0 ? ($totalValuation / $qty) : $product->cost_price;
                                                        $distinctRates = collect();
                                                    }
                                                @endphp
                                                <tr>
                                                    <td class="fw-semibold">{{ $wh->code }}</td>
                                                    <td>{{ $wh->name }}</td>
                                                    <td class="text-end fw-bold text-dark">{{ fmod($qty, 1) == 0.0 ? number_format($qty, 0) : number_format($qty, 2) }}</td>
                                                    <td class="text-end text-warning fw-semibold">{{ fmod($reserved, 1) == 0.0 ? number_format($reserved, 0) : number_format($reserved, 2) }}</td>
                                                    <td class="text-end text-success fw-bold">{{ fmod($available, 1) == 0.0 ? number_format($available, 0) : number_format($available, 2) }}</td>
                                                    <td class="text-end">
                                                        @if($isFifoMethod)
                                                            @if($qty <= 0)
                                                                <span class="text-muted">—</span>
                                                            @elseif($distinctRates->count() > 1)
                                                                <a href="javascript:void(0)" onclick="bootstrap.Tab.getOrCreateInstance(document.getElementById('ledger-tab')).show()" class="badge bg-soft-primary text-primary text-decoration-none py-1 px-2 fs-12" title="Multiple purchase lots with different rates (Avg: {{ format_currency($whAvgCost) }}). Click to view in Stock Ledger">
                                                                    <i class="feather-layers me-1"></i>Multiple Lots (FIFO)
                                                                </a>
                                                            @elseif($distinctRates->count() === 1)
                                                                <span class="fw-semibold">{{ format_currency($distinctRates->first()) }}</span>
                                                                <a href="javascript:void(0)" onclick="bootstrap.Tab.getOrCreateInstance(document.getElementById('ledger-tab')).show()" class="badge bg-soft-primary text-primary ms-1 fs-11 text-decoration-none" title="Active FIFO Lot Rate. Click to view Stock Ledger">FIFO</a>
                                                            @else
                                                                <span>{{ format_currency($whAvgCost) }}</span>
                                                            @endif
                                                        @else
                                                            <span>{{ format_currency($whAvgCost) }}</span>
                                                        @endif
                                                    </td>
                                                    <td class="text-end fw-bold">{{ format_currency($totalValuation) }}</td>
                                                    <td>{{ number_format($product->reorder_point, 0) }}</td>
                                                </tr>
                                            @endforeach
                                        @else
                                            @forelse($product->warehouseStocks as $ws)
                                                @php
                                                    if ($isFifoMethod) {
                                                        $whLots = $product->stockTransactions
                                                            ->where('warehouse_id', $ws->warehouse_id)
                                                            ->where('type', 'IN')
                                                            ->where('balance_qty', '>', 0);
                                                        $whFifoBal = (float)$whLots->sum('balance_qty');
                                                        $whFifoVal = (float)$whLots->sum(fn($tx) => (float)$tx->balance_qty * (float)$tx->unit_cost);
                                                        $distinctRates = $whLots->pluck('unit_cost')->map(fn($r) => round((float)$r, 2))->unique();

                                                        if ($whFifoBal > 0) {
                                                            $whAvgCost = $whFifoVal / $whFifoBal;
                                                            $rowAssetValue = (float)$ws->quantity * $whAvgCost;
                                                        } else {
                                                            $whAvgCost = (float)$ws->unit_cost;
                                                            $rowAssetValue = (float)$ws->quantity * (float)$ws->unit_cost;
                                                        }
                                                    } else {
                                                        $whAvgCost = (float)$ws->unit_cost;
                                                        $rowAssetValue = (float)$ws->quantity * (float)$ws->unit_cost;
                                                        $distinctRates = collect();
                                                    }
                                                @endphp
                                                <tr>
                                                    <td class="fw-semibold">{{ $ws->warehouse?->code ?? 'N/A' }}</td>
                                                    <td>{{ $ws->warehouse?->name ?? 'N/A' }}</td>
                                                    <td class="text-end fw-bold text-dark">{{ fmod($ws->quantity, 1) == 0.0 ? number_format($ws->quantity, 0) : number_format($ws->quantity, 2) }}</td>
                                                    <td class="text-end text-warning fw-semibold">{{ fmod($ws->reserved_qty, 1) == 0.0 ? number_format($ws->reserved_qty, 0) : number_format($ws->reserved_qty, 2) }}</td>
                                                    <td class="text-end text-success fw-bold">{{ fmod($ws->available_qty, 1) == 0.0 ? number_format($ws->available_qty, 0) : number_format($ws->available_qty, 2) }}</td>
                                                    <td class="text-end">
                                                        @if($isFifoMethod)
                                                            @if((float)$ws->quantity <= 0)
                                                                <span class="text-muted">—</span>
                                                            @elseif($distinctRates->count() > 1)
                                                                <a href="javascript:void(0)" onclick="bootstrap.Tab.getOrCreateInstance(document.getElementById('ledger-tab')).show()" class="badge bg-soft-primary text-primary text-decoration-none py-1 px-2 fs-12" title="Multiple purchase lots with different rates (Avg: {{ format_currency($whAvgCost) }}). Click to view in Stock Ledger">
                                                                    <i class="feather-layers me-1"></i>Multiple Lots (FIFO)
                                                                </a>
                                                            @elseif($distinctRates->count() === 1)
                                                                <span class="fw-semibold">{{ format_currency($distinctRates->first()) }}</span>
                                                                <a href="javascript:void(0)" onclick="bootstrap.Tab.getOrCreateInstance(document.getElementById('ledger-tab')).show()" class="badge bg-soft-primary text-primary ms-1 fs-11 text-decoration-none" title="Active FIFO Lot Rate. Click to view Stock Ledger">FIFO</a>
                                                            @else
                                                                <span>{{ format_currency($ws->unit_cost) }}</span>
                                                            @endif
                                                        @else
                                                            <span>{{ format_currency($ws->unit_cost) }}</span>
                                                        @endif
                                                    </td>
                                                    <td class="text-end fw-bold">{{ format_currency($rowAssetValue) }}</td>
                                                    <td>
                                                        {{ number_format($product->reorder_point, 0) }}
                                                        @if($ws->quantity <= $product->reorder_point)
                                                            <span class="badge bg-soft-danger text-danger ms-2">{{ __('inventory.reorder_alert') }}</span>
                                                        @endif
                                                    </td>
                                                </tr>
                                            @empty
                                                <tr>
                                                    <td colspan="8" class="text-center py-4 text-muted">{{ __('inventory.no_stock_data_available') }}</td>
                                                </tr>
                                            @endforelse
                                        @endif
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    @endif

                    <!-- Tab 3: Variants -->
                    @if($product->variation_type === 'Variant')
                        <div class="tab-pane fade" id="variants-pane" role="tabpanel" aria-labelledby="variants-tab">
                            <div class="table-responsive">
                                <table class="table table-hover align-middle">
                                    <thead class="table-light fs-11 text-uppercase fw-semibold text-muted">
                                        <tr>
                                            <th style="width: 60px;">{{ __('inventory.image') }}</th>
                                            <th>{{ __('inventory.variant_details') }}</th>
                                            <th>{{ __('inventory.sku_code') }}</th>
                                            <th>{{ __('inventory.photos') }}</th>
                                            <th>{{ __('inventory.selling_price') }}</th>
                                            <th>{{ __('inventory.cost_price') }}</th>
                                            <th>{{ __('inventory.valuation_cost') }}</th>
                                            <th>{{ __('inventory.stock_on_hand') }}</th>
                                            <th class="text-end pe-4">{{ __('inventory.actions') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody class="fs-13 text-dark">
                                        @foreach($product->variants as $variant)
                                            @php
                                                $variantValuation = $variant->warehouseStocks->sum(fn($ws) => $ws->quantity * $ws->unit_cost);
                                                $variantAvgCost = $variant->total_stock > 0 ? ($variantValuation / $variant->total_stock) : $variant->cost_price;
                                                $vMainUrl = $variant->main_image_url;
                                                $vImagesCount = $variant->images->count();
                                            @endphp
                                            <tr>
                                                <td>
                                                    <div class="avatar rounded-3 border bg-light d-flex align-items-center justify-content-center overflow-hidden flex-shrink-0" style="width: 44px; height: 44px;">
                                                        @if($vMainUrl)
                                                            <img src="{{ $vMainUrl }}" alt="{{ $variant->name }}" class="w-100 h-100 object-fit-cover" onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';">
                                                            <div class="avatar-text bg-soft-primary text-primary fw-bold fs-12 d-none align-items-center justify-content-center w-100 h-100">
                                                                {{ strtoupper(substr($variant->name, 0, 2)) }}
                                                            </div>
                                                        @else
                                                            <div class="avatar-text bg-soft-primary text-primary fw-bold fs-12 d-flex align-items-center justify-content-center w-100 h-100">
                                                                {{ strtoupper(substr($variant->name, 0, 2)) }}
                                                            </div>
                                                        @endif
                                                    </div>
                                                </td>
                                                <td class="fw-semibold">
                                                    <a href="{{ route('inventory.products.show', $variant) }}" class="text-dark text-decoration-none hover-primary">
                                                        {{ $variant->name }}
                                                    </a>
                                                </td>
                                                <td class="font-monospace">{{ $variant->sku }}</td>
                                                <td>
                                                    @if($vImagesCount > 0)
                                                        <span class="badge bg-soft-primary text-primary fs-11">
                                                            <i class="feather-camera me-1"></i>{{ $vImagesCount }} {{ __('inventory.photos') }}
                                                        </span>
                                                    @else
                                                        <span class="text-muted fs-12">—</span>
                                                    @endif
                                                </td>
                                                <td>{{ format_currency($variant->selling_price) }}</td>
                                                <td class="text-muted">{{ format_currency($variant->cost_price) }}</td>
                                                <td class="fw-semibold text-primary">{{ format_currency($variantAvgCost) }}</td>
                                                <td class="fw-bold">
                                                    {{ number_format($variant->total_stock, 0) }}
                                                    <span class="text-muted fs-11">/ {{ $product->uom?->code ?? 'pcs' }}</span>
                                                </td>
                                                <td class="text-end pe-4">
                                                    <div class="d-inline-flex gap-1 justify-content-end align-items-center">
                                                        <x-ui.icon-btn href="{{ route('inventory.products.show', $variant) }}" variant="soft-primary" icon="feather-eye" :title="__('inventory.view_detail')" />
                                                        <x-ui.icon-btn href="{{ route('inventory.products.edit', $variant) }}" variant="soft-info" icon="feather-edit" :title="__('inventory.edit')" />
                                                    </div>
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    @endif

                    <!-- Tab 4: Stock Ledger -->
                    @if($product->item_type === 'Goods')
                        <div class="tab-pane fade" id="ledger-pane" role="tabpanel" aria-labelledby="ledger-tab">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <div>
                                    <h6 class="fw-bold mb-0 text-dark">{{ __('inventory.stock_ledger_valuation_log') }}</h6>
                                    <p class="text-muted fs-12 mb-0">{{ __('inventory.stock_ledger_help') }}</p>
                                </div>
                            </div>
                            <div class="table-responsive">
                                <table class="table table-bordered align-middle">
                                    <thead class="table-light text-muted">
                                        <tr>
                                            <th>{{ __('inventory.date_time') }}</th>
                                            <th>{{ __('inventory.source_ref') }}</th>
                                            <th>{{ __('inventory.warehouse') }}</th>
                                            <th>{{ __('inventory.type') }}</th>
                                            <th class="text-end">{{ __('inventory.qty') }}</th>
                                            <th class="text-end">{{ __('inventory.rate') }}</th>
                                            <th class="text-end">{{ __('inventory.total') }}</th>
                                            @if(($product->inventory_valuation_method ?? 'FIFO') === 'FIFO')
                                                <th class="text-end">{{ __('inventory.unconsumed_qty') }}</th>
                                            @else
                                                <th class="text-end">{{ __('inventory.valuation_tracking') }}</th>
                                            @endif
                                        </tr>
                                    </thead>
                                    <tbody class="fs-13 text-dark">
                                        @forelse($product->stockTransactions as $tx)
                                            <tr>
                                                <td>{{ $tx->created_at->format('Y-m-d h:i A') }}</td>
                                                <td>
                                                    @if($tx->reference_type === 'SalesReturn' && $tx->reference_id)
                                                        <a href="{{ route('sales.returns.show', $tx->reference_id) }}" class="fw-bold text-primary">
                                                            <i class="feather-rotate-ccw me-1"></i>{{ $tx->document_number }}
                                                        </a>
                                                    @elseif(in_array($tx->reference_type, ['DispatchOrder', 'Dispatch']) && $tx->reference_id)
                                                        <a href="{{ route('sales.dispatches.show', $tx->reference_id) }}" class="fw-bold text-primary">
                                                            <i class="feather-truck me-1"></i>{{ $tx->document_number }}
                                                        </a>
                                                    @elseif($tx->reference_type === 'SalesOrder' && $tx->reference_id)
                                                        <a href="{{ route('sales.orders.show', $tx->reference_id) }}" class="fw-bold text-primary">
                                                            <i class="feather-file-text me-1"></i>{{ $tx->document_number }}
                                                        </a>
                                                    @elseif(in_array($tx->reference_type, ['MaterialRequirement', 'DeliveryOrder']) && $tx->reference_id)
                                                        <a href="{{ route('inventory.material-requirements.show', $tx->reference_id) }}" class="fw-bold text-primary">
                                                            <i class="feather-package me-1"></i>{{ $tx->document_number }}
                                                        </a>
                                                    @else
                                                        <span class="fw-bold text-primary">{{ $tx->document_number }}</span>
                                                    @endif

                                                    @if($product->variation_type === 'Variant' && $tx->product && $tx->product_id !== $product->id)
                                                        <small class="d-block text-muted font-monospace fs-11">{{ $tx->product->variant_values['label'] ?? $tx->product->name }}</small>
                                                    @endif
                                                </td>
                                                <td>{{ $tx->warehouse ? $tx->warehouse->name : 'N/A' }}</td>
                                                <td>
                                                    @if($tx->type === 'IN')
                                                        <span class="badge bg-soft-success text-success px-2 py-0.5">IN</span>
                                                    @else
                                                        <span class="badge bg-soft-danger text-danger px-2 py-0.5">OUT</span>
                                                    @endif
                                                </td>
                                                <td class="text-end fw-bold">{{ number_format($tx->quantity, 0) }}</td>
                                                <td class="text-end">{{ format_currency($tx->unit_cost) }}</td>
                                                <td class="text-end fw-bold">{{ format_currency($tx->total_value) }}</td>
                                                <td class="text-end">
                                                    @if(($product->inventory_valuation_method ?? 'FIFO') === 'FIFO')
                                                        @if($tx->type === 'IN')
                                                            @if($tx->balance_qty > 0)
                                                                <span class="badge bg-soft-primary text-primary">{{ number_format($tx->balance_qty, 0) }} {{ __('inventory.left') }}</span>
                                                            @else
                                                                <span class="badge bg-light text-muted">{{ __('inventory.depleted') }}</span>
                                                            @endif
                                                        @else
                                                            <span class="text-muted">—</span>
                                                        @endif
                                                    @else
                                                        @if($tx->type === 'IN')
                                                            <span class="badge bg-soft-info text-info"><i class="feather-layers me-1"></i>{{ __('inventory.pooled_avg') }}</span>
                                                        @else
                                                            <span class="badge bg-soft-secondary text-dark"><i class="feather-check-circle me-1"></i>{{ __('inventory.outward_avg') }}</span>
                                                        @endif
                                                    @endif
                                                </td>
                                            </tr>
                                        @empty
                                            <tr>
                                                <td colspan="8" class="text-center py-4 text-muted">{{ __('inventory.no_stock_data_available') }}</td>
                                            </tr>
                                        @endforelse
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    @endif

                        <!-- Tab 5: Serial Numbers -->
                        @if($product->track_serial_number)
                            <div class="tab-pane fade" id="serials-pane" role="tabpanel" aria-labelledby="serials-tab">
                                <div class="d-flex justify-content-between align-items-center mb-3">
                                    <div>
                                        <h6 class="fw-bold mb-0 text-dark">{{ __('inventory.tracked_serial_numbers') }}</h6>
                                        <p class="text-muted fs-12 mb-0">{{ __('inventory.serials_help') }}</p>
                                    </div>
                                </div>
                                <div class="table-responsive">
                                    <table class="table table-bordered align-middle">
                                        <thead class="table-light text-muted">
                                            <tr>
                                                <th>{{ __('inventory.serial_number') }}</th>
                                                <th>{{ __('inventory.status') }}</th>
                                                <th>{{ __('inventory.current_location') }}</th>
                                                <th>{{ __('inventory.batch_associated') }}</th>
                                                <th>{{ __('inventory.inbound_ref') }}</th>
                                                <th>{{ __('inventory.outbound_ref') }}</th>
                                                <th>{{ __('inventory.registered_at') }}</th>
                                            </tr>
                                        </thead>
                                        <tbody class="fs-13 text-dark">
                                            @forelse($product->serialNumbers as $sn)
                                                <tr>
                                                    <td class="fw-bold text-dark font-monospace">{{ $sn->serial_number }}</td>
                                                    <td>
                                                        @if($sn->status === 'Available')
                                                            <span class="badge bg-soft-success text-success px-2 py-0.5">{{ __('inventory.available') }}</span>
                                                        @elseif($sn->status === 'Sold')
                                                            <span class="badge bg-soft-danger text-danger px-2 py-0.5">{{ __('inventory.sold') }}</span>
                                                        @else
                                                            <span class="badge bg-soft-warning text-warning px-2 py-0.5">{{ $sn->status }}</span>
                                                        @endif
                                                    </td>
                                                    <td>{{ $sn->warehouse ? $sn->warehouse->name : 'N/A' }}</td>
                                                    <td>{{ $sn->batch ? $sn->batch->batch_number : '—' }}</td>
                                                    <td>
                                                        @if($sn->transactionIn)
                                                            @if($sn->transactionIn->reference_type === 'SalesReturn' && $sn->transactionIn->reference_id)
                                                                <a href="{{ route('sales.returns.show', $sn->transactionIn->reference_id) }}" class="fw-bold text-primary">
                                                                    <i class="feather-rotate-ccw me-1"></i>{{ $sn->transactionIn->document_number }}
                                                                </a>
                                                            @elseif(in_array($sn->transactionIn->reference_type, ['DispatchOrder', 'Dispatch']) && $sn->transactionIn->reference_id)
                                                                <a href="{{ route('sales.dispatches.show', $sn->transactionIn->reference_id) }}" class="fw-bold text-primary">
                                                                    {{ $sn->transactionIn->document_number }}
                                                                </a>
                                                            @else
                                                                <span class="fw-bold text-primary">{{ $sn->transactionIn->document_number }}</span>
                                                            @endif
                                                        @else
                                                            <span class="text-muted">—</span>
                                                        @endif
                                                    </td>
                                                    <td>
                                                        @if($sn->transactionOut)
                                                            @if(in_array($sn->transactionOut->reference_type, ['DispatchOrder', 'Dispatch']) && $sn->transactionOut->reference_id)
                                                                <a href="{{ route('sales.dispatches.show', $sn->transactionOut->reference_id) }}" class="fw-bold text-danger">
                                                                    {{ $sn->transactionOut->document_number }}
                                                                </a>
                                                            @elseif($sn->transactionOut->reference_type === 'SalesOrder' && $sn->transactionOut->reference_id)
                                                                <a href="{{ route('sales.orders.show', $sn->transactionOut->reference_id) }}" class="fw-bold text-danger">
                                                                    {{ $sn->transactionOut->document_number }}
                                                                </a>
                                                            @else
                                                                <span class="fw-bold text-danger">{{ $sn->transactionOut->document_number }}</span>
                                                            @endif
                                                        @else
                                                            <span class="text-muted">—</span>
                                                        @endif
                                                    </td>
                                                    <td>{{ $sn->created_at->format('Y-m-d h:i A') }}</td>
                                                </tr>
                                            @empty
                                                <tr>
                                                    <td colspan="7" class="text-center py-4 text-muted">{{ __('inventory.no_serial_numbers_registered') }}</td>
                                                </tr>
                                            @endforelse
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        @endif

                        <!-- Tab 6: Batches -->
                        @if($product->track_batch)
                            <div class="tab-pane fade" id="batches-pane" role="tabpanel" aria-labelledby="batches-tab">
                                <div class="d-flex justify-content-between align-items-center mb-3">
                                    <div>
                                        <h6 class="fw-bold mb-0 text-dark">{{ __('inventory.batch_log_tracking') }}</h6>
                                        <p class="text-muted fs-12 mb-0">{{ __('inventory.batch_log_help') }}</p>
                                    </div>
                                </div>
                                <div class="table-responsive">
                                    <table class="table table-bordered align-middle">
                                        <thead class="table-light text-muted">
                                            <tr>
                                                <th>{{ __('inventory.batch_number') }}</th>
                                                <th>{{ __('inventory.mfg_date') }}</th>
                                                <th>{{ __('inventory.expiry_date') }}</th>
                                                <th>{{ __('inventory.total_inbound_transactions') }}</th>
                                                <th>{{ __('inventory.expiry_status') }}</th>
                                                <th>{{ __('inventory.created_at') }}</th>
                                            </tr>
                                        </thead>
                                        <tbody class="fs-13 text-dark">
                                            @forelse($product->batches as $batch)
                                                <tr>
                                                    <td class="fw-bold text-dark font-monospace">{{ $batch->batch_number }}</td>
                                                    <td>{{ $batch->manufacturing_date ? $batch->manufacturing_date->format('Y-m-d') : '&mdash;' }}</td>
                                                    <td>{{ $batch->expiry_date ? $batch->expiry_date->format('Y-m-d') : '&mdash;' }}</td>
                                                    <td>{{ $batch->stockTransactions->count() }}</td>
                                                    <td>
                                                        @if($batch->expiry_date)
                                                            @if($batch->expiry_date->isPast())
                                                                 <span class="badge bg-soft-danger text-danger">{{ __('inventory.expired') }}</span>
                                                            @else
                                                                 <span class="badge bg-soft-success text-success">{{ __('inventory.good') }}</span>
                                                            @endif
                                                        @else
                                                            <span class="text-muted">&mdash;</span>
                                                        @endif
                                                    </td>
                                                    <td>{{ $batch->created_at->format('Y-m-d h:i A') }}</td>
                                                </tr>
                                            @empty
                                                <tr>
                                                    <td colspan="6" class="text-center py-4 text-muted">{{ __('inventory.no_batches_tracked') }}</td>
                                                </tr>
                                            @endforelse
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        @endif

                        <!-- Tab 7: Reservations -->
                        <div class="tab-pane fade" id="reservations-pane" role="tabpanel" aria-labelledby="reservations-tab">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <div>
                                    <h6 class="fw-bold mb-0 text-dark">{{ __('inventory.active_stock_reservations') }}</h6>
                                    <p class="text-muted fs-12 mb-0">{{ __('inventory.reservations_help') }}</p>
                                </div>
                            </div>
                            <div class="table-responsive">
                                <table class="table table-bordered align-middle">
                                    <thead class="table-light text-muted">
                                        <tr>
                                            <th>{{ __('inventory.date') }}</th>
                                            <th>{{ __('inventory.reserved_for') }}</th>
                                            <th>{{ __('inventory.warehouse') }}</th>
                                            <th class="text-end">{{ __('inventory.reserved_qty') }}</th>
                                            <th>{{ __('inventory.status') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody class="fs-13 text-dark">
                                        @forelse($product->stockReservations->where('status', 'Active') as $res)
                                            <tr>
                                                <td>{{ $res->created_at->format('Y-m-d h:i A') }}</td>
                                                <td>
                                                    <span class="fw-semibold text-primary">{{ $res->reference_type }}</span>
                                                    <span class="text-muted font-monospace">#{{ $res->reference_id }}</span>
                                                </td>
                                                <td>{{ $res->warehouse ? $res->warehouse->name : 'N/A' }}</td>
                                                <td class="text-end fw-bold text-warning">{{ number_format($res->reserved_qty, 0) }}</td>
                                                <td>
                                                    @if($res->status === 'Active')
                                                        <span class="badge bg-soft-warning text-warning">{{ __('inventory.active_hold') }}</span>
                                                    @else
                                                        <span class="badge bg-soft-success text-success">{{ $res->status }}</span>
                                                    @endif
                                                </td>
                                            </tr>
                                        @empty
                                            <tr>
                                                <td colspan="5" class="text-center py-4 text-muted">{{ __('inventory.no_active_reservations') }}</td>
                                            </tr>
                                        @endforelse
                                    </tbody>
                                </table>
                            </div>
                        </div>
                        <div class="tab-pane fade" id="remnants-pane" role="tabpanel" aria-labelledby="remnants-tab">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <div>
                                    <h6 class="fw-bold mb-0 text-dark">Remnants / Offcuts for this Product</h6>
                                    <p class="text-muted fs-12 mb-0">Partial pieces held separately from full stock (included in Inventory GL valuation).</p>
                                </div>
                                <a href="{{ route('inventory.remnants.index', ['product_id' => $product->id]) }}" class="btn btn-sm btn-outline-primary">Open Remnants List</a>
                            </div>
                            <div class="table-responsive border rounded">
                                <table class="table align-middle mb-0 fs-12">
                                    <thead class="table-light text-muted">
                                        <tr>
                                            <th>Remnant Code</th>
                                            <th>Size / Pieces</th>
                                            <th>Warehouse / Rack</th>
                                            <th>Source WO</th>
                                            <th class="text-end">Canonical Qty</th>
                                            <th class="text-end">Value</th>
                                            <th>Status</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @forelse(($remnants ?? collect()) as $rem)
                                            <tr>
                                                <td>
                                                    <a href="{{ route('inventory.remnants.show', $rem->id) }}" class="fw-bold font-monospace text-primary">{{ $rem->remnant_code }}</a>
                                                </td>
                                                <td>
                                                    @if($rem->measurement_type === 'linear')
                                                        {{ rtrim(rtrim(number_format((float)$rem->current_length, 2, '.', ''), '0'), '.') }} {{ $rem->dimension_unit ?? 'mm' }} × {{ $rem->pieces }} pc{{ $rem->pieces === 1 ? '' : 's' }}
                                                    @elseif($rem->measurement_type === 'sheet')
                                                        {{ rtrim(rtrim(number_format((float)$rem->current_length, 2, '.', ''), '0'), '.') }} × {{ rtrim(rtrim(number_format((float)$rem->current_width, 2, '.', ''), '0'), '.') }} {{ $rem->dimension_unit ?? 'mm' }} ({{ $rem->pieces }} pc{{ $rem->pieces === 1 ? '' : 's' }})
                                                    @elseif($rem->measurement_type === 'weight')
                                                        {{ rtrim(rtrim(number_format((float)$rem->weight, 4, '.', ''), '0'), '.') }} {{ $rem->weight_unit ?? 'kg' }}
                                                    @else
                                                        {{ $rem->pieces }} pc{{ $rem->pieces === 1 ? '' : 's' }}
                                                    @endif
                                                </td>
                                                <td>{{ $rem->warehouse?->name ?? '—' }} @if($rem->warehouse_location)<span class="text-muted">({{ $rem->warehouse_location }})</span>@endif</td>
                                                <td>{{ $rem->sourceOrder?->order_number ?? 'Manual' }}</td>
                                                <td class="text-end font-monospace fw-bold">{{ $fmtQty($rem->current_quantity) }} {{ $rem->uom?->code ?? $product->uom?->code ?? '' }}</td>
                                                <td class="text-end font-monospace">{{ format_currency((float)$rem->current_quantity * (float)$rem->unit_cost) }}</td>
                                                <td><span class="badge bg-soft-info text-info text-uppercase">{{ str_replace('_', ' ', $rem->status) }}</span></td>
                                            </tr>
                                        @empty
                                            <tr>
                                                <td colspan="7" class="text-center py-4 text-muted">No active remnants recorded for this product.</td>
                                            </tr>
                                        @endforelse
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
@endsection
