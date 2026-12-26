@extends('layouts.duralux')

@section('title', 'Scrap Inventory & Disposal | Inventory | SaaS ERP')
@section('page-title', 'Scrap Inventory & Disposal')
@section('breadcrumb', 'Inventory / Scrap Inventory')

@section('content')
@php
    $fmtQty = fn($v) => rtrim(rtrim(number_format((float)$v, 4, '.', ''), '0'), '.') ?: '0';
@endphp
<div class="erp-single-panel bg-white text-dark">
    <div class="d-flex align-items-center justify-content-between flex-wrap gap-3 mb-4 pb-3 border-bottom">
        <div>
            <h4 class="fw-bold text-dark mb-1">
                <i class="feather-trash-2 text-danger me-2"></i>Scrap Inventory Pool
            </h4>
            <small class="text-muted fs-12">Pending scrap batches from Production NCR, MES Process, Remnants, and Inventory Stock Adjustments.</small>
        </div>

        <div class="d-flex gap-2 align-items-center flex-wrap">
            <a href="{{ route('inventory.adjustments.create') }}?reason=Scrap" class="btn btn-sm btn-outline-secondary">
                <i class="feather-plus-circle me-1"></i>Log Scrap from Inventory
            </a>
            <a href="{{ route('inventory.scrap.disposals.index') }}" class="btn btn-sm btn-outline-primary">
                <i class="feather-list me-1"></i>Disposals &amp; Sales History
            </a>
            <a href="{{ route('inventory.scrap.disposals.create') }}" class="btn btn-sm btn-primary fw-semibold">
                <i class="feather-shopping-bag me-1"></i>Dispose / Sell Scrap
            </a>
        </div>
    </div>

    <!-- KPI Strip -->
    <div class="row g-3 mb-4">
        <div class="col-6 col-md-3">
            <div class="border rounded p-3 bg-light">
                <div class="text-uppercase text-muted fs-11 fw-bold">Pending Full</div>
                <div class="fs-20 fw-bold text-dark mt-1">{{ $stats['pending_count'] }}</div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="border rounded p-3 bg-light">
                <div class="text-uppercase text-muted fs-11 fw-bold">Partially Disposed</div>
                <div class="fs-20 fw-bold text-warning mt-1">{{ $stats['partial_count'] }}</div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="border rounded p-3 bg-light">
                <div class="text-uppercase text-muted fs-11 fw-bold">Fully Disposed</div>
                <div class="fs-20 fw-bold text-success mt-1">{{ $stats['disposed_count'] }}</div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="border rounded p-3 bg-light">
                <div class="text-uppercase text-muted fs-11 fw-bold">Remaining Est. Value</div>
                <div class="fs-20 fw-bold text-primary mt-1">{{ format_currency($stats['remaining_value']) }}</div>
            </div>
        </div>
    </div>

    <!-- Filters -->
    <form method="GET" action="{{ route('inventory.scrap.index') }}" class="row g-2 align-items-end mb-3">
        <div class="col-md-3">
            <label class="form-label fs-11 fw-bold text-muted mb-1">Search</label>
            <input type="text" name="search" class="form-control form-control-sm" value="{{ request('search') }}" placeholder="Batch code, product, ref...">
        </div>
        <div class="col-md-3">
            <label class="form-label fs-11 fw-bold text-muted mb-1">Origin</label>
            <select name="origin_type" class="form-select form-select-sm" data-no-search data-no-ajax>
                <option value="">All Origins</option>
                <option value="production_ncr" @selected(request('origin_type') === 'production_ncr')>Production NCR</option>
                <option value="mes_process" @selected(request('origin_type') === 'mes_process')>MES Process</option>
                <option value="remnant_scrap" @selected(request('origin_type') === 'remnant_scrap')>Remnant Scrap</option>
                <option value="stock_adjustment" @selected(request('origin_type') === 'stock_adjustment')>Stock Adjustment</option>
            </select>
        </div>
        <div class="col-md-2">
            <label class="form-label fs-11 fw-bold text-muted mb-1">Status</label>
            <select name="status" class="form-select form-select-sm" data-no-search data-no-ajax>
                <option value="">All Statuses</option>
                <option value="pending_disposal" @selected(request('status') === 'pending_disposal')>Pending Disposal</option>
                <option value="partially_disposed" @selected(request('status') === 'partially_disposed')>Partially Disposed</option>
                <option value="disposed" @selected(request('status') === 'disposed')>Disposed</option>
            </select>
        </div>
        <div class="col-md-2">
            <label class="form-label fs-11 fw-bold text-muted mb-1">Product</label>
            <select name="product_id" class="form-select form-select-sm" data-no-search data-no-ajax>
                <option value="">All Products</option>
                @foreach($products as $p)
                    <option value="{{ $p->id }}" @selected(request('product_id') == $p->id)>{{ $p->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-2 d-flex gap-2">
            <button type="submit" class="btn btn-sm btn-primary w-100"><i class="feather-search me-1"></i>Filter</button>
            <a href="{{ route('inventory.scrap.index') }}" class="btn btn-sm btn-light border">Reset</a>
        </div>
    </form>

    <!-- Table -->
    <div class="table-responsive border rounded">
        <table class="table table-hover align-middle mb-0 fs-12">
            <thead class="table-light">
                <tr>
                    <th>Batch Code</th>
                    <th>Product</th>
                    <th>Origin</th>
                    <th class="text-end">Initial Qty</th>
                    <th class="text-end">Disposed</th>
                    <th class="text-end">Remaining</th>
                    <th class="text-end">Est. Cost / Unit</th>
                    <th class="text-end">Rem. Cost</th>
                    <th>Status</th>
                    <th class="text-end">Action</th>
                </tr>
            </thead>
            <tbody>
                @forelse($stocks as $stock)
                    @php
                        $uom = $stock->uom?->code ?? $stock->product?->uom?->code ?? '';
                        $badgeClass = match($stock->origin_type) {
                            'production_ncr' => 'bg-soft-danger text-danger',
                            'mes_process' => 'bg-soft-warning text-warning',
                            'remnant_scrap' => 'bg-soft-info text-info',
                            'stock_adjustment' => 'bg-soft-primary text-primary',
                            default => 'bg-light text-dark',
                        };
                        $statusClass = match($stock->status) {
                            'disposed' => 'bg-soft-success text-success',
                            'partially_disposed' => 'bg-soft-warning text-warning',
                            default => 'bg-light text-secondary border',
                        };
                    @endphp
                    <tr class="{{ $stock->status === 'disposed' ? 'opacity-50' : '' }}">
                        <td class="fw-bold font-monospace">{{ $stock->scrap_code }}</td>
                        <td>
                            <div class="fw-semibold text-dark">{{ $stock->product?->name ?? 'Product #' . $stock->product_id }}</div>
                            @if($stock->product?->sku)
                                <small class="text-muted">{{ $stock->product->sku }}</small>
                            @endif
                        </td>
                        <td>
                            <span class="badge {{ $badgeClass }}">{{ $stock->originLabel() }}</span>
                            @if(($stock->cost_classification ?? 'abnormal') === 'normal')
                                <span class="badge bg-light text-secondary border ms-1">Normal (₹0)</span>
                            @else
                                <span class="badge bg-soft-danger text-danger ms-1">Abnormal</span>
                            @endif
                            <div class="fs-11 text-muted mt-1">{{ $stock->origin_reference ?? '—' }}</div>
                        </td>
                        <td class="text-end font-monospace">{{ $fmtQty($stock->initial_qty) }} {{ $uom }}</td>
                        <td class="text-end font-monospace">{{ $fmtQty($stock->disposed_qty) }} {{ $uom }}</td>
                        <td class="text-end font-monospace fw-bold">{{ $fmtQty($stock->remaining_qty) }} {{ $uom }}</td>
                        <td class="text-end font-monospace text-muted">{{ format_currency($stock->unit_cost) }}</td>
                        <td class="text-end font-monospace">{{ format_currency($stock->remaining_qty * $stock->unit_cost) }}</td>
                        <td><span class="badge {{ $statusClass }}">{{ $stock->statusLabel() }}</span></td>
                        <td class="text-end">
                            @if($stock->remaining_qty > 0)
                                <a href="{{ route('inventory.scrap.disposals.create', ['batch_id' => $stock->id]) }}" class="btn btn-xs btn-soft-primary">
                                    Dispose / Sell
                                </a>
                            @else
                                <span class="text-muted fs-11">—</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="10" class="text-center text-muted py-5">
                            No scrap batches logged yet. Scrap from NCR, MES, Remnants, or Stock Adjustments will appear here automatically.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-3">
        {{ $stocks->links() }}
    </div>
</div>
@endsection
