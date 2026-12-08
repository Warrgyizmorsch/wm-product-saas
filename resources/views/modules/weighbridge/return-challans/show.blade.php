@extends('layouts.duralux')

@section('title', 'Return Challan ' . $challan->challan_number . ' | SaaS ERP')
@section('page-title', 'Return Challan ' . $challan->challan_number)
@section('breadcrumb')
    <a href="{{ route('weighbridge.return-challans.index') }}">Return challans</a> &gt; {{ $challan->challan_number }}
@endsection

@section('page-actions')
    <div class="d-flex gap-2 flex-wrap d-print-none">
        <a href="{{ route('weighbridge.return-challans.index') }}" class="btn btn-sm btn-light border fw-semibold"><i class="feather-arrow-left me-1"></i>Back</a>
        @if($challan->gatePass)
            <a href="{{ route('weighbridge.gate-passes.show', $challan->gatePass->id) }}" class="btn btn-sm btn-light border fw-semibold"><i class="feather-log-out me-1"></i>Gate pass {{ $challan->gatePass->gate_pass_number }}</a>
        @endif
        @if($challan->purchaseReturn)
            <a href="{{ route('purchase.returns.show', $challan->purchase_return_id) }}" class="btn btn-sm btn-primary fw-bold"><i class="feather-file-minus me-1"></i>Debit note {{ $challan->purchaseReturn->return_number }}</a>
        @endif
        <button onclick="window.print()" class="btn btn-sm btn-light border fw-semibold"><i class="feather-printer me-1"></i>Print</button>
    </div>
@endsection

@section('content')
<div class="card border-0 shadow-sm mx-auto" style="max-width: 760px;">
    <div class="card-body p-4">
        <div class="fs-10 text-muted text-uppercase fw-bold">Return challan · goods returned to the vendor</div>
        <h4 class="fw-bold mb-3">{{ $challan->challan_number }}</h4>
        <table class="table table-sm fs-13 mb-3">
            <tr><th style="width:30%">Date</th><td>{{ $challan->challan_date?->toDateString() }}</td></tr>
            <tr><th>Vendor</th><td>{{ $challan->vendor?->name }}</td></tr>
            <tr><th>Purchase order</th><td>{{ $challan->purchaseOrder?->purchase_order_number }}</td></tr>
            <tr><th>Goods returned</th><td class="fw-bold">{{ $challan->product?->name }}, {{ rtrim(rtrim(number_format((float) $challan->quantity, 4, '.', ','), '0'), '.') }} {{ $challan->uom_code }}</td></tr>
            <tr><th>Vehicle</th><td class="font-monospace">{{ $challan->vehicle_number }}</td></tr>
            <tr><th>Weighbridge ticket</th><td>@if($challan->ticket)<a href="{{ route('weighbridge.tickets.show', $challan->ticket->id) }}">{{ $challan->ticket->ticket_number }}</a>@endif</td></tr>
            <tr><th>GRN</th><td>@if($challan->ticket?->goodsReceiptNote)<a href="{{ route('purchase.grns.show', $challan->ticket->goods_receipt_note_id) }}">{{ $challan->ticket->goodsReceiptNote->grn_number }}</a> <span class="text-muted fs-11">(this challan is the rejected part of that receipt)</span>@else <span class="text-muted">no GRN yet</span>@endif</td></tr>
            <tr><th>Reason</th><td>{{ $challan->reason }}</td></tr>
            <tr><th>Debit note</th><td>@if($challan->purchaseReturn){{ $challan->purchaseReturn->return_number }} ({{ $challan->purchaseReturn->status }})@else <span class="text-muted">not raised yet, raise it from the Return challans list</span>@endif</td></tr>
        </table>
        <div class="row text-center mt-4 pt-3 fs-11 text-muted">
            <div class="col-6"><div class="border-top pt-1">Issued by</div></div>
            <div class="col-6"><div class="border-top pt-1">Received by (vendor driver)</div></div>
        </div>
    </div>
</div>
@endsection
