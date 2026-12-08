@extends('layouts.duralux')

@section('title', 'Bill from Purchase Order ' . $order->purchase_order_number . ' | SaaS ERP')
@section('page-title', 'Vendor Bill from Purchase Order')
@section('breadcrumb')
    <a href="{{ route('purchase.orders.show', $order->id) }}">{{ $order->purchase_order_number }}</a> &gt; Bill before receipt
@endsection

@section('content')
@php $n = fn ($v, $d = 4) => rtrim(rtrim(number_format((float) $v, $d, '.', ','), '0'), '.'); @endphp
<div class="card border-0 shadow-sm">
    <div class="card-body">
        <div class="alert alert-info fs-12 py-2">
            This bills the whole purchase order <strong>before any goods are received</strong>. When the first GRN of this order is made it is linked to this bill,
            and no later GRN of this order is billed again. After a receipt, make the bill from the GRN instead.
        </div>

        <div class="fs-13 mb-3">
            <strong>{{ $order->purchase_order_number }}</strong> · {{ $order->vendor?->name }} · status {{ $order->status }}
        </div>

        <div class="table-responsive mb-3">
            <table class="table table-sm align-middle fs-12">
                <thead class="bg-light text-uppercase fs-10 fw-bold text-muted">
                    <tr><th>Item</th><th class="text-end">Quantity</th><th class="text-end">Rate</th><th class="text-end">GST %</th><th class="text-end">Amount</th></tr>
                </thead>
                <tbody>
                    @foreach($order->items as $line)
                        <tr>
                            <td>{{ $line->product?->name ?? 'Item #' . $line->id }}</td>
                            <td class="text-end font-monospace">{{ $n($line->quantity) }}</td>
                            <td class="text-end font-monospace">{{ format_currency($line->rate) }}</td>
                            <td class="text-end font-monospace">{{ $n($line->tax_percent ?? (($line->cgst_percent ?? 0) + ($line->sgst_percent ?? 0) + ($line->igst_percent ?? 0)), 2) }}</td>
                            <td class="text-end font-monospace">{{ format_currency($line->amount) }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr class="fw-bold"><td colspan="4" class="text-end">Order total with GST</td><td class="text-end font-monospace">{{ format_currency($order->grand_total) }}</td></tr>
                </tfoot>
            </table>
        </div>

        <form method="POST" action="{{ route('purchase.bills.store-from-po', $order->id) }}">
            @csrf
            <div class="row g-3">
                <div class="col-md-4">
                    <label class="form-label fs-11 fw-bold text-uppercase text-muted">Vendor invoice number (optional)</label>
                    <input type="text" name="vendor_invoice_number" value="{{ old('vendor_invoice_number') }}" class="form-control @error('vendor_invoice_number') is-invalid @enderror">
                    @error('vendor_invoice_number')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-4">
                    <label class="form-label fs-11 fw-bold text-uppercase text-muted">Bill date</label>
                    <input type="date" name="bill_date" value="{{ old('bill_date', now()->toDateString()) }}" class="form-control @error('bill_date') is-invalid @enderror" required>
                    @error('bill_date')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-4">
                    <label class="form-label fs-11 fw-bold text-uppercase text-muted">Due date (blank = from the vendor's terms)</label>
                    <input type="date" name="due_date" value="{{ old('due_date') }}" class="form-control @error('due_date') is-invalid @enderror">
                    @error('due_date')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-12">
                    <label class="form-label fs-11 fw-bold text-uppercase text-muted">Notes (optional)</label>
                    <textarea name="notes" rows="2" class="form-control">{{ old('notes') }}</textarea>
                </div>
            </div>
            <div class="mt-3 d-flex gap-2">
                <button type="submit" class="btn btn-primary fw-bold"><i class="feather-file-text me-1"></i>Create bill</button>
                <a href="{{ route('purchase.orders.show', $order->id) }}" class="btn btn-light border">Cancel</a>
            </div>
        </form>
    </div>
</div>
@endsection
