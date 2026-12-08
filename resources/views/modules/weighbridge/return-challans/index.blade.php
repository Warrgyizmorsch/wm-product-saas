@extends('layouts.duralux')

@section('title', 'Return Challans | SaaS ERP')
@section('page-title', 'Return Challans')
@section('breadcrumb', 'Weighbridge / Return challans')

@section('content')
<form method="POST" action="{{ route('weighbridge.return-challans.debit-note') }}">
    @csrf
    <div class="card border-0 shadow-sm">
        <div class="card-body">
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                <div class="fs-12 text-muted">Select the challans of one purchase order to raise one debit note (Purchase Return) for all of them. No stock is taken out, the goods never entered stock.</div>
                <button type="submit" class="btn btn-sm btn-primary fw-bold"><i class="feather-file-minus me-1"></i>Raise debit note</button>
            </div>
            <div class="table-responsive">
                <table class="table align-middle fs-12 mb-0">
                    <thead class="bg-light text-uppercase fs-10 fw-bold text-muted">
                        <tr><th style="width:4%"></th><th>Challan</th><th>Date</th><th>Vendor / PO</th><th>Item</th><th class="text-end">Quantity</th><th>Vehicle</th><th>GRN</th><th>Gate pass</th><th>Debit note</th></tr>
                    </thead>
                    <tbody>
                    @forelse($challans as $c)
                        <tr>
                            <td>@if(!$c->purchase_return_id)<input type="checkbox" name="challans[]" value="{{ $c->id }}" class="form-check-input">@endif</td>
                            <td><a href="{{ route('weighbridge.return-challans.show', $c->id) }}" class="fw-bold">{{ $c->challan_number }}</a></td>
                            <td>{{ $c->challan_date?->toDateString() }}</td>
                            <td>{{ $c->vendor?->name }}<div class="text-muted fs-10">{{ $c->purchaseOrder?->purchase_order_number }}</div></td>
                            <td>{{ $c->product?->name }}</td>
                            <td class="text-end font-monospace">{{ rtrim(rtrim(number_format((float) $c->quantity, 4, '.', ','), '0'), '.') }} {{ $c->uom_code }}</td>
                            <td class="font-monospace">{{ $c->vehicle_number }}</td>
                            <td>@if($c->ticket?->goodsReceiptNote)<a href="{{ route('purchase.grns.show', $c->ticket->goods_receipt_note_id) }}">{{ $c->ticket->goodsReceiptNote->grn_number }}</a>@else <span class="text-muted">no GRN yet</span>@endif</td>
                            <td>@if($c->gatePass)<a href="{{ route('weighbridge.gate-passes.show', $c->gatePass->id) }}">{{ $c->gatePass->gate_pass_number }}</a> <span class="text-muted fs-10">({{ $c->gatePass->status }})</span>@endif</td>
                            <td>@if($c->purchaseReturn)<a href="{{ route('purchase.returns.show', $c->purchase_return_id) }}">{{ $c->purchaseReturn->return_number }}</a> <span class="text-muted fs-10">({{ $c->purchaseReturn->status }})</span>@else <span class="text-muted">not raised</span>@endif</td>
                        </tr>
                    @empty
                        <tr><td colspan="10" class="text-center text-muted py-4">No return challans yet. One is issued when a rejected tanker is sent back.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
            <div class="mt-3"><x-ui.pagination :paginator="$challans" /></div>
        </div>
    </div>
</form>
@endsection
