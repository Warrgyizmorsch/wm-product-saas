@extends('layouts.duralux')

@section('title', __('inventory.low_stock_report') . ' | SaaS ERP')
@section('page-title', __('inventory.low_stock_reorder_alert_report'))
@section('breadcrumb', __('inventory.inventory_reports_low_stock'))

@section('content')
<div class="erp-single-panel text-dark">
    <x-ui.odoo-form-ui type="sheet">

        <!-- Toolbar: Header, Search, Filter & Action Buttons -->
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-4 pb-3 border-bottom">
            <div class="d-flex align-items-center flex-wrap gap-2">
                <h5 class="fw-bold text-dark mb-0 me-2">
                    <i class="feather-alert-triangle text-danger me-2"></i>{{ __('inventory.low_stock_alert_items') }}
                </h5>
                <span class="badge bg-soft-danger text-danger border border-danger-subtle font-monospace fw-bold fs-11">
                    {{ $products instanceof \Illuminate\Pagination\LengthAwarePaginator ? $products->total() : $products->count() }} {{ __('inventory.alert_items') }}
                </span>
            </div>

            <div class="d-flex align-items-center flex-wrap gap-2">

                <!-- Quick Search -->
                <div class="d-flex align-items-center bg-light border rounded px-3 py-1">
                    <i class="feather-search text-muted me-2" style="font-size: 14px;"></i>
                    <input 
                        type="text" 
                        id="quickSearchInput"
                        class="form-control border-0 bg-transparent p-0 fs-13" 
                        placeholder="{{ __('inventory.search_product_or_sku') }}" 
                        value="{{ request('search') }}"
                        style="box-shadow: none; height: 32px; width: 200px;"
                    >
                </div>

                <!-- Filter Component -->
                <x-ui.filter :label="__('inventory.filter')" offset="0, 5">
                    <h6 class="fw-bold text-dark fs-12 mb-3"><i class="feather-sliders me-1 text-primary"></i> {{ __('inventory.filter_low_stock_report') }}</h6>
                    <div class="mb-3">
                        <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">{{ __('inventory.search_product_name_or_sku') }}</label>
                        <x-ui.odoo-form-ui type="input" name="search" :placeholder="__('inventory.type_product_name_or_sku')" value="{{ request('search') }}" />
                    </div>
                    <div class="d-flex gap-2 justify-content-end mt-4">
                        <a href="{{ route('inventory.reports.low-stock') }}" class="btn btn-sm btn-light border">{{ __('inventory.reset') }}</a>
                        <button type="submit" form="filterForm" class="btn btn-sm btn-primary">{{ __('inventory.apply_filter') }}</button>
                    </div>
                </x-ui.filter>

                <x-ui.button href="javascript:window.print()" variant="light" class="border btn-sm" icon="feather-printer">
                    {{ __('inventory.print_report') }}
                </x-ui.button>
            </div>
        </div>

        <!-- Table Component -->
        <div class="table-responsive">
            <x-ui.odoo-form-ui type="table" id="lowStockReportTable">
                <thead class="table-light bg-light">
                    <tr>
                        <th>{{ __('inventory.product_name') }}</th>
                        <th>{{ __('inventory.sku_code') }}</th>
                        <th class="text-end">{{ __('inventory.current_total_stock') }}</th>
                        <th class="text-end">{{ __('inventory.reorder_point') }}</th>
                        <th class="text-end">{{ __('inventory.shortage_qty') }}</th>
                        <th class="text-center">{{ __('inventory.status') }}</th>
                        <th class="text-end pe-4">{{ __('inventory.action') }}</th>
                    </tr>
                </thead>
                <tbody class="text-dark">
                    @forelse($products as $product)
                        @php
                            $effectiveReorderPoint = (float)($product->reorder_point > 0 ? $product->reorder_point : 10);
                            $shortage = max(0, $effectiveReorderPoint - $product->total_stock);
                        @endphp
                        <tr>
                            <td>
                                <a href="{{ route('inventory.products.show', $product->id) }}" class="fw-bold text-primary text-decoration-none fs-13">
                                    {{ $product->name }}
                                </a>
                                <small class="text-muted d-block fs-11">{{ __('inventory.type') }}: {{ ucfirst($product->type ?: 'Goods') }}</small>
                            </td>
                            <td>
                                <span class="font-monospace text-dark fw-semibold fs-12">{{ $product->sku ?: '—' }}</span>
                            </td>
                            <td class="text-end font-monospace">
                                <span class="badge bg-soft-danger text-danger border border-danger-subtle px-2 py-1 fw-bold fs-11">
                                    {{ number_format($product->total_stock, 2) }}
                                </span>
                            </td>
                            <td class="text-end font-monospace fw-bold text-dark fs-12">
                                {{ number_format($effectiveReorderPoint, 2) }}
                            </td>
                            <td class="text-end font-monospace fw-bold text-danger fs-12">
                                +{{ number_format($shortage, 2) }}
                            </td>
                            <td class="text-center">
                                @if($product->total_stock <= 0)
                                    <x-ui.status-badge status="out_of_stock" size="sm" />
                                @else
                                    <x-ui.status-badge status="low_stock" size="sm" />
                                @endif
                            </td>
                            <td class="text-end pe-4">
                                <x-ui.action-dropdown>
                                    <li>
                                        <a href="{{ route('inventory.products.edit', $product->id) }}" class="dropdown-item">
                                            <i class="feather-edit me-2 text-muted fs-12"></i>{{ __('inventory.edit_product_and_reorder') }}
                                        </a>
                                    </li>
                                    <li>
                                        <a href="{{ route('inventory.adjustments.create') }}?product_id={{ $product->id }}" class="dropdown-item text-secondary fs-12">
                                            <i class="feather-plus-circle me-2 text-secondary fs-12"></i>{{ __('inventory.create_stock_adjustment') }}
                                        </a>
                                    </li>
                                </x-ui.action-dropdown>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="text-center py-5 text-success fw-bold">
                                <i class="feather-check-circle fs-1 d-block mb-3 text-success opacity-75"></i>
                                {{ __('inventory.all_items_above_reorder') }}
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </x-ui.odoo-form-ui>
        </div>

        <!-- Pagination Section -->
        @if($products instanceof \Illuminate\Pagination\LengthAwarePaginator)
            <div class="pt-3">
                <x-ui.pagination 
                    :currentPage="$products->currentPage()" 
                    :totalPages="$products->lastPage()" 
                    :totalResults="$products->total()" 
                    :perPage="$products->perPage()" />
            </div>
        @endif

        <form id="filterForm" method="GET" action="{{ route('inventory.reports.low-stock') }}" class="d-none">
            <input type="hidden" name="search" id="filterFormSearch" value="{{ request('search') }}">
        </form>

    </x-ui.odoo-form-ui>
</div>
@endsection

@push('scripts')
<script>
    $(document).ready(function() {
        // Quick search press Enter
        $('#quickSearchInput').on('keypress', function(e) {
            if (e.which === 13) {
                e.preventDefault();
                $('#filterFormSearch').val($(this).val());
                $('#filterForm').submit();
            }
        });
    });
</script>
@endpush
