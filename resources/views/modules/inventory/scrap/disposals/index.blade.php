@extends('layouts.duralux')

@section('title', 'Scrap Disposals & Sales | Inventory | SaaS ERP')
@section('page-title', 'Scrap Disposals & Sales History')
@section('breadcrumb', 'Inventory / Scrap Inventory / Disposals')

@section('content')
@php
    $fmtQty = fn($v) => rtrim(rtrim(number_format((float)$v, 4, '.', ''), '0'), '.') ?: '0';
@endphp
<div class="erp-single-panel bg-white text-dark">
    <div class="d-flex align-items-center justify-content-between flex-wrap gap-3 mb-4 pb-3 border-bottom">
        <div>
            <h4 class="fw-bold text-dark mb-1">
                <i class="feather-archive text-primary me-2"></i>Scrap Disposals &amp; Sales
            </h4>
            <small class="text-muted fs-12">Track internal write-off memos and scrap sales linked directly to Draft Sales Invoices.</small>
        </div>
        <div class="d-flex gap-2">
            <a href="{{ route('inventory.scrap.index') }}" class="btn btn-sm btn-outline-secondary">
                <i class="feather-layers me-1"></i>Scrap Inventory Pool
            </a>
            <a href="{{ route('inventory.scrap.disposals.create') }}" class="btn btn-sm btn-primary fw-semibold">
                <i class="feather-plus me-1"></i>New Disposal / Sale
            </a>
        </div>
    </div>

    <form method="GET" action="{{ route('inventory.scrap.disposals.index') }}" class="row g-2 align-items-end mb-3">
        <div class="col-md-4">
            <input type="text" name="search" class="form-control form-control-sm" value="{{ request('search') }}" placeholder="Doc #, customer, reason, gate pass, vehicle...">
        </div>
        <div class="col-md-3">
            <select name="mode" class="form-select form-select-sm" data-no-search data-no-ajax>
                <option value="">All Modes</option>
                <option value="sold" @selected(request('mode') === 'sold')>Sale of Scrap</option>
                <option value="disposed" @selected(request('mode') === 'disposed')>Disposal / Write-Off</option>
            </select>
        </div>
        <div class="col-md-3 d-flex gap-2">
            <button type="submit" class="btn btn-sm btn-primary"><i class="feather-search me-1"></i>Filter</button>
            <a href="{{ route('inventory.scrap.disposals.index') }}" class="btn btn-sm btn-light border">Reset</a>
        </div>
    </form>

    <div class="table-responsive border rounded">
        <table class="table table-hover align-middle mb-0 fs-12">
            <thead class="table-light">
                <tr>
                    <th>Document #</th>
                    <th>Date</th>
                    <th>Mode</th>
                    <th>Customer / Reason</th>
                    <th>Linked Invoice</th>
                    <th class="text-end">Total Qty</th>
                    <th class="text-end">Est. Cost</th>
                    <th class="text-end">Recovery</th>
                    <th class="text-end">Net Loss / Gain</th>
                    <th class="text-end">Action</th>
                </tr>
            </thead>
            <tbody>
                @forelse($disposals as $d)
                    <tr>
                        <td class="fw-bold font-monospace">
                            <a href="{{ route('inventory.scrap.disposals.show', $d->id) }}">{{ $d->disposal_number }}</a>
                        </td>
                        <td>{{ $d->disposal_date?->format('d/m/Y') }}</td>
                        <td>
                            @if($d->mode === 'sold')
                                <span class="badge bg-soft-success text-success">Sale of Scrap</span>
                            @else
                                <span class="badge bg-soft-danger text-danger">Write-Off Memo</span>
                            @endif
                        </td>
                        <td>
                            @if($d->mode === 'sold')
                                {{ $d->customer?->name ?? '—' }}
                            @else
                                {{ $d->reason ?? '—' }}
                            @endif
                        </td>
                        <td>
                            @if($d->invoice)
                                <a href="{{ route('sales.invoices.show', $d->invoice->id) }}" class="badge bg-soft-primary text-primary text-decoration-none font-monospace">
                                    {{ $d->invoice->invoice_number }} ({{ $d->invoice->status }})
                                </a>
                            @else
                                <span class="text-muted">—</span>
                            @endif
                        </td>
                        <td class="text-end font-monospace">{{ $fmtQty($d->total_qty) }}</td>
                        <td class="text-end font-monospace">{{ format_currency($d->total_cost) }}</td>
                        <td class="text-end font-monospace">{{ format_currency($d->subtotal) }}</td>
                        <td class="text-end font-monospace fw-semibold {{ $d->net_loss >= 0 ? 'text-danger' : 'text-success' }}">
                            {{ $d->net_loss >= 0 ? format_currency($d->net_loss) : '+' . format_currency(abs($d->net_loss)) }}
                        </td>
                        <td class="text-end">
                            <a href="{{ route('inventory.scrap.disposals.show', $d->id) }}" class="btn btn-xs btn-light border">View</a>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="10" class="text-center text-muted py-5">No scrap disposals or sales recorded yet.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-3">
        {{ $disposals->links() }}
    </div>
</div>
@endsection
