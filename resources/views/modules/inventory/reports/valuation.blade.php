@extends('layouts.duralux')

@section('title', __('inventory.stock_valuation_report') . ' | SaaS ERP')
@section('page-title', __('inventory.inventory_asset_valuation_report'))
@section('breadcrumb', __('inventory.inventory_reports_valuation'))

@push('styles')
<style>
    .ledger-tab-link {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        padding: 9px 22px;
        font-size: 13px;
        font-weight: 600;
        border-radius: 8px;
        transition: all 0.2s ease-in-out;
        text-decoration: none !important;
        box-shadow: 0 1px 2px rgba(0,0,0,0.03);
    }
    /* Light Mode Tabs */
    html:not(.app-skin-dark) .ledger-tab-link {
        color: #475569;
        background-color: #ffffff;
        border: 1.5px solid #cbd5e1;
    }
    html:not(.app-skin-dark) .ledger-tab-link:hover {
        background-color: #f8fafc;
        border-color: var(--bs-primary);
        color: var(--bs-primary);
        transform: translateY(-1px);
    }
    /* Dark Mode Tabs */
    html.app-skin-dark .ledger-tab-link {
        color: #94a3b8;
        background-color: #162038;
        border: 1.5px solid #28334e;
    }
    html.app-skin-dark .ledger-tab-link:hover {
        background-color: #1e293b;
        border-color: var(--bs-primary);
        color: #ffffff;
        transform: translateY(-1px);
    }
    .ledger-tab-link.active {
        background-color: var(--bs-primary) !important;
        border-color: var(--bs-primary) !important;
        color: #ffffff !important;
        box-shadow: 0 4px 12px color-mix(in srgb, var(--bs-primary) 25%, transparent);
    }
    .ledger-tab-link.active i,
    .ledger-tab-link.active span {
        color: #ffffff !important;
    }

    /* KPI Cards Dark / Light */
    .erp-kpi-card {
        border-radius: 12px;
        transition: transform 0.15s ease, box-shadow 0.15s ease;
    }
    html:not(.app-skin-dark) .erp-kpi-card {
        background-color: #ffffff;
        border: 1px solid #e2e8f0;
    }
    html.app-skin-dark .erp-kpi-card {
        background-color: #162038;
        border: 1px solid #28334e;
    }
    html.app-skin-dark .erp-kpi-card .text-dark,
    html.app-skin-dark .erp-single-panel .text-dark {
        color: #e2e8f0 !important;
    }
    html.app-skin-dark .border-bottom {
        border-color: #28334e !important;
    }

    /* Search Box Dark / Light */
    html:not(.app-skin-dark) .erp-search-box {
        background-color: #f8fafc;
        border-color: #e2e8f0;
    }
    html.app-skin-dark .erp-search-box {
        background-color: #162038;
        border-color: #28334e !important;
    }
    html.app-skin-dark .erp-search-box input {
        color: #e2e8f0 !important;
    }

    /* Table Dark / Light */
    html.app-skin-dark #stockValuationTable thead th {
        background-color: #162038 !important;
        color: #94a3b8 !important;
        border-color: #28334e !important;
    }
    html.app-skin-dark #stockValuationTable td {
        border-color: #28334e !important;
        color: #e2e8f0 !important;
    }
    html.app-skin-dark #stockValuationTable tbody tr:hover td {
        background-color: #1c2844 !important;
    }
</style>
@endpush

@section('content')
<div class="erp-single-panel">
    <!-- Top Tabs for Category Valuation Breakdown -->
    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-4 pb-3 border-bottom">
        <div class="d-flex align-items-center flex-wrap gap-2">
            <a href="{{ request()->fullUrlWithQuery(['item_category' => 'all', 'page' => 1]) }}" 
               class="ledger-tab-link {{ request('item_category', 'all') === 'all' ? 'active' : '' }}">
                <i class="feather-pie-chart fs-15 text-primary"></i>
                <span>{{ __('inventory.all_items_valuation') }} ({!! format_currency($totalValuation) !!})</span>
            </a>
            <a href="{{ request()->fullUrlWithQuery(['item_category' => 'fg', 'page' => 1]) }}" 
               class="ledger-tab-link {{ request('item_category') === 'fg' ? 'active' : '' }}">
                <i class="feather-package fs-15 text-success"></i>
                <span>{{ __('inventory.finished_goods_valuation') }} ({!! format_currency($fgValuation) !!})</span>
            </a>
            <a href="{{ request()->fullUrlWithQuery(['item_category' => 'rm', 'page' => 1]) }}" 
               class="ledger-tab-link {{ request('item_category') === 'rm' ? 'active' : '' }}">
                <i class="feather-layers fs-15 text-info"></i>
                <span>{{ __('inventory.raw_materials_valuation') }} ({!! format_currency($rmValuation) !!})</span>
            </a>
        </div>
    </div>

    <!-- Top Real ERP Valuation KPI Stat Widgets -->
    <div class="row g-3 mb-4">
        <div class="col-lg-3 col-md-6 col-12 d-flex">
            <div class="card erp-kpi-card h-100 w-100 shadow-sm p-3 d-flex align-items-center flex-row">
                <div class="avatar-text bg-soft-primary text-primary rounded-3 flex-shrink-0 me-3 d-flex align-items-center justify-content-center" style="width: 44px; height: 44px;">
                    <i class="feather-dollar-sign fs-5"></i>
                </div>
                <div class="overflow-hidden flex-grow-1">
                    <span class="fs-11 fw-bold text-uppercase text-muted d-block text-truncate mb-1" title="{{ __('inventory.total_stock_valuation') }}">{{ __('inventory.total_stock_valuation') }}</span>
                    <div class="fs-16 fw-bold text-dark text-nowrap text-truncate">{!! format_currency($totalValuation) !!}</div>
                    <span class="fs-11 text-muted d-block text-truncate mt-0.5">
                        {{ __('inventory.total_physical_asset_value') }}
                        @if(($remnantValuation ?? 0) > 0)
                            · Incl. {!! format_currency($remnantValuation) !!} remnants
                        @endif
                    </span>
                </div>
            </div>
        </div>

        <div class="col-lg-3 col-md-6 col-12 d-flex">
            <div class="card erp-kpi-card h-100 w-100 shadow-sm p-3 d-flex align-items-center flex-row">
                <div class="avatar-text bg-soft-success text-success rounded-3 flex-shrink-0 me-3 d-flex align-items-center justify-content-center" style="width: 44px; height: 44px;">
                    <i class="feather-package fs-5"></i>
                </div>
                <div class="overflow-hidden flex-grow-1">
                    <span class="fs-11 fw-bold text-uppercase text-muted d-block text-truncate mb-1" title="{{ __('inventory.finished_goods_fg_valuation') }}">{{ __('inventory.finished_goods_fg_valuation') }}</span>
                    <div class="fs-16 fw-bold text-dark text-nowrap text-truncate">{!! format_currency($fgValuation) !!}</div>
                    <span class="fs-11 text-muted d-block text-truncate mt-0.5">{{ __('inventory.finished_stock') }} ({{ number_format($fgQty, 2) }} {{ __('inventory.units') }})</span>
                </div>
            </div>
        </div>

        <div class="col-lg-3 col-md-6 col-12 d-flex">
            <div class="card erp-kpi-card h-100 w-100 shadow-sm p-3 d-flex align-items-center flex-row">
                <div class="avatar-text bg-soft-info text-info rounded-3 flex-shrink-0 me-3 d-flex align-items-center justify-content-center" style="width: 44px; height: 44px;">
                    <i class="feather-layers fs-5"></i>
                </div>
                <div class="overflow-hidden flex-grow-1">
                    <span class="fs-11 fw-bold text-uppercase text-muted d-block text-truncate mb-1" title="{{ __('inventory.raw_materials_wip_valuation') }}">{{ __('inventory.raw_materials_wip_valuation') }}</span>
                    <div class="fs-16 fw-bold text-dark text-nowrap text-truncate">{!! format_currency($rmValuation) !!}</div>
                    <span class="fs-11 text-muted d-block text-truncate mt-0.5">{{ __('inventory.raw_materials_and_wip') }} ({{ number_format($rmQty, 2) }} {{ __('inventory.units') }})</span>
                </div>
            </div>
        </div>

        <div class="col-lg-3 col-md-6 col-12 d-flex">
            <div class="card erp-kpi-card h-100 w-100 shadow-sm p-3 d-flex align-items-center flex-row">
                <div class="avatar-text bg-soft-warning text-warning rounded-3 flex-shrink-0 me-3 d-flex align-items-center justify-content-center" style="width: 44px; height: 44px;">
                    <i class="feather-box fs-5"></i>
                </div>
                <div class="overflow-hidden flex-grow-1">
                    <span class="fs-11 fw-bold text-uppercase text-muted d-block text-truncate mb-1" title="{{ __('inventory.total_on_hand_quantity') }}">{{ __('inventory.total_on_hand_quantity') }}</span>
                    <div class="fs-16 fw-bold text-dark text-nowrap text-truncate">{{ number_format($totalQty, 2) }} {{ __('inventory.units') }}</div>
                    <span class="fs-11 text-muted d-block text-truncate mt-0.5">{{ __('inventory.physical_stock_across_warehouses') }}</span>
                </div>
            </div>
        </div>
    </div>

    <x-ui.odoo-form-ui type="sheet">
        <!-- Toolbar: Header, Search, Filter & Action Buttons -->
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-4 pb-3 border-bottom">
            <div class="d-flex align-items-center flex-wrap gap-2">
                <h5 class="fw-bold text-dark mb-0 me-2">
                    <i class="feather-pie-chart text-primary me-2"></i>{{ __('inventory.stock_asset_valuation_matrix') }}
                </h5>
            </div>

            <div class="d-flex align-items-center flex-wrap gap-2">
                <!-- Quick Search -->
                <form method="GET" action="{{ route('inventory.reports.valuation') }}" class="d-flex align-items-center erp-search-box border rounded px-3 py-1">
                    @if(request('item_category')) <input type="hidden" name="item_category" value="{{ request('item_category') }}"> @endif
                    @if(request('warehouse_id')) <input type="hidden" name="warehouse_id" value="{{ request('warehouse_id') }}"> @endif
                    
                    <i class="feather-search text-muted me-2" style="font-size: 14px;"></i>
                    <input 
                        type="text" 
                        name="search" 
                        class="form-control border-0 bg-transparent p-0 fs-13" 
                        placeholder="{{ __('inventory.search_product_or_sku') }}" 
                        value="{{ request('search') }}"
                        style="box-shadow: none; height: 32px; width: 220px;"
                    >
                </form>

                <!-- Filter Component -->
                <form method="GET" action="{{ route('inventory.reports.valuation') }}" class="d-inline">
                    @if(request('item_category')) <input type="hidden" name="item_category" value="{{ request('item_category') }}"> @endif
                    @if(request('search')) <input type="hidden" name="search" value="{{ request('search') }}"> @endif

                    <x-ui.filter :label="__('inventory.filter')" offset="0, 5">
                        <h6 class="fw-bold text-dark fs-12 mb-3"><i class="feather-sliders me-1 text-primary"></i> {{ __('inventory.filter_valuation') }}</h6>
                        
                        <div class="mb-3">
                            <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">{{ __('inventory.warehouse_location') }}</label>
                            <x-ui.odoo-form-ui type="select" name="warehouse_id">
                                <option value="">— {{ __('inventory.all_warehouses') }} —</option>
                                @foreach($warehouses as $wh)
                                    <option value="{{ $wh->id }}" @selected(request('warehouse_id') == $wh->id)>{{ $wh->name }}</option>
                                @endforeach
                            </x-ui.odoo-form-ui>
                        </div>

                        <div class="d-flex gap-2 justify-content-end mt-4">
                            <a href="{{ route('inventory.reports.valuation') }}" class="btn btn-sm btn-light border">{{ __('inventory.reset') }}</a>
                            <button type="submit" class="btn btn-sm btn-primary">{{ __('inventory.apply_filter') }}</button>
                        </div>
                    </x-ui.filter>
                </form>

                <a href="{{ route('inventory.reports.valuation.export', request()->all()) }}" class="btn btn-sm btn-success text-white shadow-xs d-inline-flex align-items-center gap-1.5" title="Export unpaginated valuation data with active filters to Excel/CSV">
                    <i class="feather-download"></i>
                    <span>{{ __('inventory.download_report_excel_csv') }}</span>
                </a>
            </div>
        </div>

        <!-- Valuation Matrix Table -->
        <div class="table-responsive">
            <x-ui.odoo-form-ui type="table" id="stockValuationTable">
                <thead class="table-light bg-light">
                    <tr>
                        <th>{{ __('inventory.product_name') }}</th>
                        <th>{{ __('inventory.sku_code') }}</th>
                        <th>{{ __('inventory.warehouse_location') }}</th>
                        <th>{{ __('inventory.valuation_method') }}</th>
                        <th class="text-end">{{ __('inventory.on_hand_qty') }}</th>
                        <th class="text-end">{{ __('inventory.unit_cost_rate') }}</th>
                        <th class="text-end pe-3">{{ __('inventory.total_asset_value') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($stocks as $stock)
                        @php
                            $method = $stock->product?->inventory_valuation_method ?? 'FIFO';
                            $key = "{$stock->product_id}_{$stock->warehouse_id}";
                            $lots = isset($activeLotsGrouped) ? $activeLotsGrouped->get($key) : null;

                            $fifoBalance = $lots ? (float)$lots->sum('balance_qty') : 0.0;
                            $fifoValuation = $lots ? (float)$lots->sum(fn($tx) => (float)$tx->balance_qty * (float)$tx->unit_cost) : 0.0;
                            $distinctRates = $lots ? $lots->pluck('unit_cost')->map(fn($r) => round((float)$r, 2))->unique() : collect();

                            if ($method === 'FIFO' && $fifoBalance > 0) {
                                $unitCost = $fifoValuation / $fifoBalance;
                                $value = (float)$stock->quantity * $unitCost;
                                $isMultipleLots = $distinctRates->count() > 1;
                            } else {
                                $unitCost = (float)($stock->unit_cost > 0 ? $stock->unit_cost : ($stock->product->unit_cost ?? 0));
                                $value = (float)$stock->quantity * $unitCost;
                                $isMultipleLots = false;
                            }
                        @endphp
                        <tr>
                            <td>
                                @if($stock->product)
                                    <a href="{{ route('inventory.products.show', $stock->product_id) }}" 
                                       class="fw-semibold text-primary text-decoration-underline-hover d-inline-flex align-items-center gap-1.5"
                                       title="Click to view product details for {{ $stock->product->name }}">
                                        <span>{{ $stock->product->name }}</span>
                                        <i class="feather-external-link fs-11 opacity-75"></i>
                                    </a>
                                @else
                                    <strong class="text-dark">N/A</strong>
                                @endif
                            </td>
                            <td>
                                <span class="font-monospace text-dark fw-semibold fs-12">{{ $stock->product->sku ?? '—' }}</span>
                            </td>
                            <td>
                                <span class="fw-semibold text-dark fs-12">
                                    <i class="feather-map-pin text-muted me-1 fs-11"></i>{{ $stock->warehouse->name ?? 'N/A' }}
                                </span>
                            </td>
                            <td>
                                @if($method === 'FIFO')
                                    <span class="badge bg-soft-primary text-primary fs-11" title="First-In, First-Out Costing Method">FIFO</span>
                                @else
                                    <span class="badge bg-soft-info text-info fs-11" title="Weighted Moving Average Costing Method">Weighted Avg</span>
                                @endif
                            </td>
                            <td class="text-end font-monospace fw-bold fs-13 text-dark">
                                @php
                                    $rowRemnants = isset($remnantByKey) ? $remnantByKey->get($key) : null;
                                    $rowRemQty = $rowRemnants ? (float) $rowRemnants->sum('current_quantity') : 0.0;
                                    $rowRemVal = $rowRemnants ? (float) $rowRemnants->sum(fn($r) => (float) $r->current_quantity * (float) $r->unit_cost) : 0.0;
                                    $fmtRemQty = fn($v) => floor(round((float)$v, 4)) == round((float)$v, 4) ? number_format((float)$v, 0) : rtrim(rtrim(number_format((float)$v, 4), '0'), '.');
                                @endphp
                                {{ $fmtRemQty($stock->quantity) }}
                                @if($rowRemQty > 0)
                                    <span class="d-block fs-10 fw-normal text-info">+ {{ $fmtRemQty($rowRemQty) }} remnant</span>
                                @endif
                            </td>
                            <td class="text-end font-monospace text-muted fs-12">
                                {!! format_currency($unitCost) !!}
                                @if($method === 'FIFO')
                                    @if($isMultipleLots)
                                        <span class="badge bg-soft-secondary text-dark ms-1 fs-10" data-bs-toggle="tooltip" title="Effective FIFO rate across multiple active purchase lots ({{ $distinctRates->map(fn($r) => '₹'.$r)->implode(', ') }})">Avg FIFO</span>
                                    @else
                                        <span class="badge bg-soft-primary text-primary ms-1 fs-10" title="Active FIFO Lot Rate">FIFO</span>
                                    @endif
                                @endif
                            </td>
                            <td class="text-end pe-3 font-monospace fw-bold fs-13 text-primary">
                                {!! format_currency($value + $rowRemVal) !!}
                                @if($rowRemVal > 0)
                                    <span class="d-block fs-10 fw-normal text-muted">Incl. {!! format_currency($rowRemVal) !!} rem.</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="text-center py-5 text-muted">
                                <i class="feather-archive fs-1 d-block mb-3 text-light"></i>
                                {{ __('inventory.no_physical_stock_valuation_data') }}
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </x-ui.odoo-form-ui>
        </div>

        <!-- Pagination Section -->
        @if($stocks instanceof \Illuminate\Pagination\LengthAwarePaginator)
            <div class="pt-3">
                <x-ui.pagination 
                    :currentPage="$stocks->currentPage()" 
                    :totalPages="$stocks->lastPage()" 
                    :totalResults="$stocks->total()" 
                    :perPage="$stocks->perPage()" />
            </div>
        @endif

    </x-ui.odoo-form-ui>
</div>
@endsection
