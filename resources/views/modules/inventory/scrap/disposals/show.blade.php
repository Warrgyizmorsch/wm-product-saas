@extends('layouts.duralux')

@section('title', $disposal->disposal_number . ' | Scrap Disposal | SaaS ERP')
@section('page-title', $disposal->disposal_number)
@section('breadcrumb', 'Inventory / Scrap Disposals / ' . $disposal->disposal_number)

@section('content')
@php
    $fmtQty = fn($v) => rtrim(rtrim(number_format((float)$v, 4, '.', ''), '0'), '.') ?: '0';
@endphp
<div class="erp-single-panel bg-white text-dark">
    <div class="d-flex align-items-start justify-content-between flex-wrap gap-3 mb-4 pb-3 border-bottom">
        <div>
            <div class="d-flex align-items-center gap-2 mb-1">
                <h4 class="fw-bold text-dark mb-0 font-monospace">{{ $disposal->disposal_number }}</h4>
                @if($disposal->mode === 'sold')
                    <span class="badge bg-soft-success text-success">Sale of Scrap</span>
                @else
                    <span class="badge bg-soft-danger text-danger">Disposal / Write-Off Memo</span>
                @endif
                @if($disposal->status === 'reversed')
                    <span class="badge bg-soft-secondary text-secondary">Reversed / Restored</span>
                @elseif($disposal->isDispatched())
                    <span class="badge bg-soft-info text-info">Dispatched</span>
                @else
                    <span class="badge bg-soft-warning text-warning">Pending Pickup</span>
                @endif
            </div>
            <small class="text-muted fs-12">
                Recorded on {{ $disposal->disposal_date?->format('d/m/Y') }} by {{ $disposal->creator?->name ?? 'System' }}
                @if($disposal->isDispatched() && $disposal->dispatched_at)
                    · Dispatched {{ $disposal->dispatched_at->format('d/m/Y H:i') }}
                @endif
            </small>
        </div>

        <div class="d-flex gap-2 flex-wrap">
            @if($disposal->invoice)
                <a href="{{ route('sales.invoices.show', $disposal->invoice->id) }}" class="btn btn-sm btn-success fw-semibold">
                    <i class="feather-file-text me-1"></i>View Invoice {{ $disposal->invoice->invoice_number }} ({{ $disposal->invoice->status }})
                </a>
            @endif
            <a href="{{ route('inventory.scrap.disposals.gate-pass', $disposal->id) }}" target="_blank" class="btn btn-sm btn-outline-dark">
                <i class="feather-printer me-1"></i>Gate Pass
            </a>
            @if($disposal->status !== 'reversed' && !$disposal->isDispatched())
                <form action="{{ route('inventory.scrap.disposals.dispatch', $disposal->id) }}" method="POST" class="d-inline" onsubmit="return confirm('Mark this scrap disposal as physically dispatched?');">
                    @csrf
                    <button type="submit" class="btn btn-sm btn-primary fw-semibold">
                        <i class="feather-truck me-1"></i>Mark Dispatched
                    </button>
                </form>
            @endif
            @if($disposal->status !== 'reversed' && $disposal->isDispatched() && $disposal->invoice && in_array(strtolower((string) $disposal->invoice->status), ['cancelled', 'void', 'credited', 'refunded'], true))
                <form action="{{ route('inventory.scrap.disposals.restore-stock', $disposal->id) }}" method="POST" class="d-inline" onsubmit="return confirm('Physically return the dispatched scrap batches back into Scrap Inventory?');">
                    @csrf
                    <button type="submit" class="btn btn-sm btn-warning fw-semibold">
                        <i class="feather-rotate-ccw me-1"></i>Restore Stock Manually
                    </button>
                </form>
            @endif
            <a href="{{ route('inventory.scrap.disposals.index') }}" class="btn btn-sm btn-outline-secondary">All Disposals</a>
            <a href="{{ route('inventory.scrap.index') }}" class="btn btn-sm btn-outline-primary">Scrap Inventory Pool</a>
        </div>
    </div>

    <div class="row g-3 mb-4 fs-12">
        <div class="col-md-3">
            <div class="border rounded p-3 bg-light h-100">
                <div class="text-muted fs-11 fw-bold text-uppercase">{{ $disposal->mode === 'sold' ? 'Customer' : 'Disposal Reason' }}</div>
                <div class="fw-bold text-dark mt-1">{{ $disposal->mode === 'sold' ? ($disposal->customer?->name ?? '—') : ($disposal->reason ?? '—') }}</div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="border rounded p-3 bg-light h-100">
                <div class="text-muted fs-11 fw-bold text-uppercase">Est. Scrap Cost</div>
                <div class="fw-bold font-monospace mt-1 fs-15">{{ format_currency($disposal->total_cost) }}</div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="border rounded p-3 bg-light h-100">
                <div class="text-muted fs-11 fw-bold text-uppercase">Taxable Recovery</div>
                <div class="fw-bold font-monospace mt-1 fs-15">{{ format_currency($disposal->subtotal) }}</div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="border rounded p-3 bg-light h-100">
                <div class="text-muted fs-11 fw-bold text-uppercase">{{ $disposal->net_loss >= 0 ? 'Net Scrap Loss' : 'Net Scrap Gain' }}</div>
                <div class="fw-bold font-monospace mt-1 fs-15 {{ $disposal->net_loss >= 0 ? 'text-danger' : 'text-success' }}">
                    {{ $disposal->net_loss >= 0 ? format_currency($disposal->net_loss) : '+' . format_currency(abs($disposal->net_loss)) }}
                </div>
            </div>
        </div>
    </div>

    @if($disposal->gate_pass_no || $disposal->vehicle_no || $disposal->witnessed_by || $disposal->notes)
        <div class="border rounded p-3 mb-4 fs-12 bg-light">
            <div class="row g-2">
                @if($disposal->gate_pass_no)
                    <div class="col-md-3"><span class="text-muted">Gate Pass #:</span> <strong>{{ $disposal->gate_pass_no }}</strong></div>
                @endif
                @if($disposal->vehicle_no)
                    <div class="col-md-3"><span class="text-muted">Vehicle #:</span> <strong>{{ $disposal->vehicle_no }}</strong></div>
                @endif
                @if($disposal->witnessed_by)
                    <div class="col-md-3"><span class="text-muted">Witnessed By:</span> <strong>{{ $disposal->witnessed_by }}</strong></div>
                @endif
                @if($disposal->notes)
                    <div class="col-12 mt-1"><span class="text-muted">Notes:</span> {{ $disposal->notes }}</div>
                @endif
            </div>
        </div>
    @endif

    <h6 class="fw-bold mb-2">Line Items &amp; Allocated Scrap Batches</h6>
    <div class="table-responsive border rounded">
        <table class="table align-middle mb-0 fs-12">
            <thead class="table-light">
                <tr>
                    <th>Product</th>
                    <th>Allocated Batches</th>
                    <th class="text-end">Total Qty</th>
                    @if($disposal->mode === 'sold')
                        <th class="text-end">Rate</th>
                        <th class="text-end">Tax</th>
                        <th class="text-end">Line Total</th>
                    @endif
                    <th class="text-end">Est. Cost</th>
                </tr>
            </thead>
            <tbody>
                @foreach($disposal->lines as $line)
                    @php $uom = $line->product?->uom?->code ?? ''; @endphp
                    <tr>
                        <td class="fw-semibold">{{ $line->product?->name ?? 'Product #' . $line->product_id }}</td>
                        <td>
                            @foreach($line->allocations as $alloc)
                                <span class="badge bg-soft-primary text-primary font-monospace me-1 mb-1">
                                    {{ $alloc->scrapStock?->scrap_code ?? ('#' . $alloc->scrap_stock_id) }}: {{ $fmtQty($alloc->quantity) }} {{ $uom }}
                                </span>
                            @endforeach
                        </td>
                        <td class="text-end font-monospace fw-bold">{{ $fmtQty($line->quantity) }} {{ $uom }}</td>
                        @if($disposal->mode === 'sold')
                            <td class="text-end font-monospace">{{ format_currency($line->unit_price) }}</td>
                            <td class="text-end font-monospace">{{ format_currency($line->tax_amount) }}</td>
                            <td class="text-end font-monospace fw-bold">{{ format_currency($line->total_amount) }}</td>
                        @endif
                        <td class="text-end font-monospace text-muted">{{ format_currency($line->estimated_cost) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
@endsection
