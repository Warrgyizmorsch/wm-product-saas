@extends('layouts.duralux')

@section('title', 'Ticket ' . $ticket->ticket_number . ' | SaaS ERP')
@section('page-title', 'Dispatch Ticket ' . $ticket->ticket_number)
@section('breadcrumb')
    <a href="{{ route('weighbridge.dispatch.index') }}">Dispatch tickets</a> &gt; {{ $ticket->ticket_number }}
@endsection

@php
    $n = fn ($v, $d = 3) => rtrim(rtrim(number_format((float) $v, $d, '.', ','), '0'), '.');
    $shipped = (bool) $ticket->invoice_id;
    $manualPending = $ticket->isAwaitingManualApproval();
@endphp

@section('page-actions')
    <div class="d-flex gap-2 flex-wrap">
        <a href="{{ route('weighbridge.dispatch.index') }}" class="btn btn-sm btn-light border fw-semibold"><i class="feather-arrow-left me-1"></i>Back</a>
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
                    <tr><th style="width:35%">Ticket</th><td class="fw-bold">{{ $ticket->ticket_number }} <span class="badge bg-soft-secondary text-secondary">Outward</span></td></tr>
                    <tr><th>Date</th><td>{{ $ticket->ticket_date?->toDateString() }}</td></tr>
                    <tr><th>Vehicle</th><td class="font-monospace">{{ $ticket->vehicle_number }} @if($ticket->driver_name) · {{ $ticket->driver_name }} @endif</td></tr>
                    <tr><th>Customer</th><td>{{ $ticket->customer?->company_name ?: $ticket->customer?->name }}</td></tr>
                    <tr><th>Sales order</th><td>SO-{{ $ticket->salesOrder?->sales_order_number }}</td></tr>
                    <tr><th>Product / tank</th><td>{{ $ticket->product?->name }} · {{ $ticket->tank?->code }}</td></tr>
                    <tr><th>Batch lots</th><td class="font-monospace">{{ $ticket->batch_numbers }}</td></tr>
                    <tr><th>Gross / Tare / Net (kg)</th>
                        <td class="font-monospace">{{ $n($ticket->gross_kg) }} / {{ $n($ticket->tare_kg) }} / <strong>{{ $n($ticket->net_kg) }}</strong></td></tr>
                    <tr><th>Quantity</th><td class="font-monospace fw-bold">{{ $n($ticket->net_qty, 4) }} {{ $ticket->uom_code }}</td></tr>
                    <tr><th>Licensed capacity</th><td class="font-monospace">{{ $n($ticket->vehicle_capacity_kg) }} kg</td></tr>
                    <tr><th>Tare weighed on</th>
                        <td>{{ $ticket->tare_date?->toDateString() }}
                            @if($ticket->tare_flag)<span class="badge bg-soft-warning text-warning ms-1">Differs {{ $ticket->tare_variance_percent }}% from the vehicle's last tare</span>@endif</td></tr>
                    <tr><th>In / Out</th><td>{{ $ticket->in_time?->format('d M Y H:i') ?? '-' }} / {{ $ticket->out_time?->format('d M Y H:i') ?? '-' }}</td></tr>
                    <tr><th>Weighbridge</th><td>{{ $ticket->machine?->code }} {{ $ticket->machine?->name }}</td></tr>
                    <tr><th>Mode</th>
                        <td>
                            @if($ticket->mode === 'manual')
                                Manual · {{ $ticket->manual_status }}
                                <div class="text-muted fs-11">{{ $ticket->manual_reason }} @if($ticket->manualApprover) · approved by {{ $ticket->manualApprover->name }} @endif</div>
                            @else Auto @endif
                        </td></tr>
                    <tr><th>Operator</th><td>{{ $ticket->operator?->name }}</td></tr>
                    @if($ticket->remarks)<tr><th>Remarks</th><td>{{ $ticket->remarks }}</td></tr>@endif
                </table>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card border-0 shadow-sm mb-3">
            <div class="card-body">
                <h6 class="fw-bold text-uppercase fs-11 text-muted mb-3">Dispatch</h6>
                <table class="table table-sm fs-12 mb-3">
                    <tr><th style="width:40%">Dispatch order</th>
                        <td>@if($ticket->dispatchOrder)<a href="{{ route('inventory.dispatches.show', $ticket->dispatch_order_id) }}">{{ $ticket->dispatchOrder->dispatch_number }}</a> · {{ $ticket->dispatchOrder->status }}@else - @endif</td></tr>
                    <tr><th>Invoice</th>
                        <td>@if($ticket->invoice)<a href="{{ route('sales.invoices.show', $ticket->invoice_id) }}">{{ $ticket->invoice->invoice_number }}</a> · {{ number_format((float) $ticket->invoice->total_amount, 2) }}@else - @endif</td></tr>
                    @if($ticket->invoice)
                        <tr><th>IRN</th><td class="font-monospace fs-10 text-break">{{ $ticket->invoice->irn ?: ($ticket->invoice->einvoice_status ?? '-') }}</td></tr>
                        <tr><th>E-way bill</th><td class="font-monospace">{{ $ticket->invoice->eway_bill_no ?: ($ticket->invoice->eway_bill_status ?? '-') }}</td></tr>
                    @endif
                    <tr><th>Yard</th><td>{{ $ticket->yard_status === 'in_yard' ? 'In yard' : 'Left' }}</td></tr>
                </table>

                @if(!$shipped)
                    @if($manualPending)
                        <div class="alert alert-warning fs-12 py-2">The manual weight must be approved by someone other than the operator before the vehicle can ship.</div>
                        <form method="POST" action="{{ route('weighbridge.tickets.approve-manual', $ticket->id) }}" class="mb-2">@csrf
                            <button class="btn btn-sm btn-warning fw-bold">Approve manual weight</button>
                        </form>
                    @else
                        <form method="POST" action="{{ route('weighbridge.dispatch.ship', $ticket->id) }}" onsubmit="return confirm('Ship this vehicle? The stock leaves the tank and the invoice is posted.')">@csrf
                            <button class="btn btn-primary fw-bold w-100"><i class="feather-truck me-1"></i>Ship vehicle and invoice</button>
                        </form>
                        <div class="form-text">Takes {{ $n($ticket->net_qty, 4) }} {{ $ticket->uom_code }} out of {{ $ticket->tank?->code }}, posts the cost of goods sold, and creates and posts one invoice for this quantity. Any sales-order advance is applied.</div>
                    @endif
                @endif
            </div>
        </div>

        @if($shipped)
            <div class="card border-0 shadow-sm">
                <div class="card-body">
                    <h6 class="fw-bold text-uppercase fs-11 text-muted mb-3">Unloading at the customer</h6>
                    @if($ticket->unloaded_at)
                        <table class="table table-sm fs-12 mb-0">
                            <tr><th style="width:40%">Sent</th><td class="font-monospace">{{ $n($ticket->net_qty, 4) }} {{ $ticket->uom_code }}</td></tr>
                            <tr><th>Unloaded</th><td class="font-monospace">{{ $n($ticket->unloaded_qty, 4) }} {{ $ticket->uom_code }} on {{ $ticket->unloaded_at->toDateString() }}</td></tr>
                            <tr><th>Short</th><td class="font-monospace {{ $ticket->short_qty > 0 ? 'text-danger fw-bold' : '' }}">{{ $n($ticket->short_qty, 4) }} {{ $ticket->uom_code }}</td></tr>
                            @if($ticket->creditNote)
                                <tr><th>Credit note</th><td><a href="{{ route('sales.returns.show', $ticket->credit_note_id) }}">{{ $ticket->creditNote->return_number }}</a> · {{ number_format((float) $ticket->creditNote->total_refund_amount, 2) }} incl. GST</td></tr>
                            @endif
                        </table>
                    @else
                        <form method="POST" action="{{ route('weighbridge.dispatch.unloading', $ticket->id) }}">@csrf
                            <div class="row g-2">
                                <div class="col-7">
                                    <label class="form-label fs-11 fw-bold text-uppercase text-muted">Unloaded ({{ $ticket->uom_code }})</label>
                                    <input type="number" step="0.0001" min="0.0001" max="{{ $ticket->net_qty }}" name="unloaded_qty" value="{{ $ticket->net_qty }}" class="form-control" required>
                                </div>
                                <div class="col-5">
                                    <label class="form-label fs-11 fw-bold text-uppercase text-muted">Date</label>
                                    <input type="date" name="unloaded_date" value="{{ now()->toDateString() }}" class="form-control">
                                </div>
                            </div>
                            <div class="form-text mb-2">If the customer unloaded less than {{ $n($ticket->net_qty, 4) }}, a credit note is raised for the short quantity at the invoice price plus GST. No stock comes back.</div>
                            <button class="btn btn-sm btn-light border fw-bold">Record unloading</button>
                        </form>
                    @endif
                </div>
            </div>
        @endif
    </div>
</div>
@endsection
