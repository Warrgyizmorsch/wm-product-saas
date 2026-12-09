@extends('layouts.duralux')

@section('title', 'Ticket ' . $ticket->ticket_number . ' | SaaS ERP')
@section('page-title', 'Ticket ' . $ticket->ticket_number)
@section('breadcrumb')
    <a href="{{ route('weighbridge.tickets.index') }}">Weighbridge</a> &gt; {{ $ticket->ticket_number }}
@endsection

@php
    $n = fn ($v, $d = 3) => rtrim(rtrim(number_format((float) $v, $d, '.', ','), '0'), '.');
    $qc = $ticket->qcLabel();
    $manualPending = $ticket->isAwaitingManualApproval();
@endphp

@section('page-actions')
    <div class="d-flex gap-2 flex-wrap">
        <a href="{{ route('weighbridge.tickets.index') }}" class="btn btn-sm btn-light border fw-semibold"><i class="feather-arrow-left me-1"></i>Back</a>
        <button onclick="window.print()" class="btn btn-sm btn-light border fw-semibold"><i class="feather-printer me-1"></i>Print</button>
    </div>
@endsection

@section('content')
<div class="row g-3">
    <div class="col-lg-7">
        <div class="card border-0 shadow-sm">
            <div class="card-body">
                <h6 class="fw-bold text-uppercase fs-11 text-muted mb-3">Weighment</h6>
                <table class="table table-sm fs-12 mb-0">
                    <tr><th style="width:35%">Ticket</th><td class="fw-bold">{{ $ticket->ticket_number }} <span class="badge bg-soft-secondary text-secondary">{{ ucfirst($ticket->direction) }}</span></td></tr>
                    <tr><th>Date</th><td>{{ $ticket->ticket_date?->toDateString() }}</td></tr>
                    <tr><th>Vehicle</th><td class="font-monospace">{{ $ticket->vehicle_number }} @if($ticket->driver_name) · {{ $ticket->driver_name }} @endif</td></tr>
                    <tr><th>Vendor</th><td>{{ $ticket->vendor?->name }}</td></tr>
                    <tr><th>Purchase order</th><td>{{ $ticket->purchaseOrder?->purchase_order_number }}</td></tr>
                    <tr><th>Item</th><td>{{ $ticket->product?->name }}</td></tr>
                    <tr><th>Gross / Tare / Net (kg)</th>
                        <td class="font-monospace">{{ $n($ticket->gross_kg) }} / {{ $n($ticket->tare_kg) }} / <strong>{{ $n($ticket->net_kg) }}</strong></td></tr>
                    <tr><th>Quantity</th><td class="font-monospace fw-bold">{{ $n($ticket->net_qty, 4) }} {{ $ticket->uom_code }}</td></tr>
                    <tr><th>In / Out</th><td>{{ $ticket->in_time?->format('d M Y H:i') ?? '-' }} / {{ $ticket->out_time?->format('d M Y H:i') ?? '-' }}</td></tr>
                    <tr><th>Weighbridge</th><td>{{ $ticket->machine?->code }} {{ $ticket->machine?->name }}</td></tr>
                    <tr><th>Mode</th>
                        <td>
                            {{ $ticket->mode === 'manual' ? 'Manual' : 'Auto' }}
                            @if($ticket->mode === 'manual')
                                · {{ $ticket->manual_reason }}
                                · <strong>{{ $ticket->manual_status === 'approved' ? 'approved by ' . ($ticket->manualApprover?->name ?? '') : 'waiting for approval' }}</strong>
                            @endif
                        </td></tr>
                    <tr><th>Camera reference</th><td>{{ $ticket->camera_reference ?: '-' }}</td></tr>
                    <tr><th>Tare check</th>
                        <td>
                            @if($ticket->tare_variance_percent === null) No earlier ticket of this vehicle in the last 30 days
                            @else {{ $ticket->tare_variance_percent }}% from the last tare
                                @if($ticket->tare_flag) <span class="badge bg-soft-warning text-warning">more than 1%, flagged</span> @else <span class="text-success">within 1%</span> @endif
                            @endif
                        </td></tr>
                    <tr><th>Papers</th>
                        <td>
                            @if($ticket->documents_received === null)
                                Not checked
                            @else
                                @foreach(\App\Domains\Weighbridge\Models\WeighbridgeTicket::DOCUMENTS as $key => $label)
                                    <span class="badge {{ !empty($ticket->documents_received[$key]) ? 'bg-soft-success text-success' : 'bg-soft-danger text-danger' }}">{{ $label }}: {{ !empty($ticket->documents_received[$key]) ? 'received' : 'missing' }}</span>
                                @endforeach
                            @endif
                        </td></tr>
                    <tr><th>Entered by</th><td>{{ $ticket->operator?->name }}</td></tr>
                    @if($ticket->remarks)<tr><th>Remarks</th><td>{{ $ticket->remarks }}</td></tr>@endif
                </table>
            </div>
        </div>
    </div>

    <div class="col-lg-5 d-print-none">
        <div class="card border-0 shadow-sm mb-3">
            <div class="card-body">
                <h6 class="fw-bold text-uppercase fs-11 text-muted mb-3">Quality and receipt</h6>

                <div class="mb-2">Quality:
                    <span class="badge {{ $qc === 'Accepted' ? 'bg-soft-success text-success' : ($qc === 'Rejected' ? 'bg-soft-danger text-danger' : 'bg-soft-secondary text-secondary') }}">{{ $qc }}</span>
                    @if($ticket->location)<span class="badge bg-soft-danger text-danger">{{ $ticket->location }}</span>@endif
                </div>
                <div class="mb-2">Yard: {{ $ticket->yard_status === 'in_yard' ? 'In the yard' : 'Left' }}</div>
                <div class="mb-3">GRN:
                    @if($ticket->goodsReceiptNote) <a href="{{ route('grns.show', $ticket->goods_receipt_note_id) }}">{{ $ticket->goodsReceiptNote->grn_number }}</a> @else <span class="text-muted">not received yet</span> @endif
                </div>

                @if($manualPending)
                    <div class="alert alert-warning fs-12 py-2">The manual weight must be approved by a second person before the inspection.</div>
                    <form method="POST" action="{{ route('weighbridge.tickets.approve-manual', $ticket->id) }}" class="mb-2">
                        @csrf
                        <button class="btn btn-warning btn-sm fw-bold w-100"><i class="feather-check me-1"></i>Approve manual weight</button>
                    </form>
                @endif

                @if(!$manualPending && !$ticket->goods_receipt_note_id)
                    @if($ticket->disposition === null)
                        <form method="POST" action="{{ route('weighbridge.tickets.inspect', $ticket->id) }}">
                            @csrf
                            <button class="btn btn-primary btn-sm fw-bold w-100">
                                <i class="feather-check-circle me-1"></i>{{ $ticket->quality_inspection_id ? 'Open the inspection' : 'Inspect (quality control)' }}
                            </button>
                        </form>
                        <div class="fs-11 text-muted mt-2">Enter the lab results and approve the inspection on the Quality Control screen. The decision shows here after that.</div>
                    @elseif($ticket->inspection)
                        <a href="{{ route('production.inspections.show', $ticket->quality_inspection_id) }}" class="btn btn-light border btn-sm w-100 mb-2">View the inspection</a>
                    @endif
                @endif

                @if($ticket->disposition === 'accepted' && !$ticket->goods_receipt_note_id)
                    <a href="{{ route('weighbridge.receive', ['purchase_order_id' => $ticket->purchase_order_id]) }}" class="btn btn-success btn-sm fw-bold w-100"><i class="feather-package me-1"></i>Make the GRN</a>
                @endif

                @if($ticket->disposition === 'rejected')
                    @if($ticket->returnChallan)
                        <div class="fs-12">
                            Return challan: <a href="{{ route('weighbridge.return-challans.show', $ticket->returnChallan->id) }}">{{ $ticket->returnChallan->challan_number }}</a><br>
                            Gate pass: @if($ticket->gatePass)<a href="{{ route('weighbridge.gate-passes.show', $ticket->gatePass->id) }}">{{ $ticket->gatePass->gate_pass_number }}</a> ({{ $ticket->gatePass->status }})@endif
                        </div>
                    @else
                        <form method="POST" action="{{ route('weighbridge.tickets.send-back', $ticket->id) }}">
                            @csrf
                            <label class="form-label fs-10 fw-bold text-uppercase text-muted mb-1">Reason (optional, the failed test is filled in)</label>
                            <input type="text" name="reason" class="form-control form-control-sm mb-2" maxlength="500">
                            <button class="btn btn-danger btn-sm fw-bold w-100"><i class="feather-corner-up-left me-1"></i>Send back: issue return challan and gate pass</button>
                        </form>
                    @endif
                @endif
            </div>
        </div>
    </div>
</div>
@endsection
