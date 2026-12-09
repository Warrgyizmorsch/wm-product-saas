@extends('layouts.duralux')

@section('title', 'GRN from Weighbridge Tickets | SaaS ERP')
@section('page-title', 'GRN from Weighbridge Tickets')
@section('breadcrumb')
    <a href="{{ route('weighbridge.tickets.index') }}">Weighbridge</a> &gt; GRN from tickets
@endsection

@section('content')
@php $n = fn ($v, $d = 4) => rtrim(rtrim(number_format((float) $v, $d, '.', ','), '0'), '.'); @endphp
<div class="card border-0 shadow-sm mb-3">
    <div class="card-body">
        <form method="GET" class="row g-2 align-items-end">
            <div class="col-md-6">
                <label class="form-label fs-11 fw-bold text-uppercase text-muted">Purchase order</label>
                <select name="purchase_order_id" class="form-select" onchange="this.form.submit()">
                    <option value="">Select</option>
                    @foreach($orders as $o)
                        <option value="{{ $o->id }}" @selected($po && $po->id === $o->id)>{{ $o->purchase_order_number }} · {{ $o->vendor?->name }}</option>
                    @endforeach
                </select>
            </div>
        </form>
        @if($orders->isEmpty())
            <div class="alert alert-info fs-12 mt-3 mb-0 py-2">
                <strong>Nothing is waiting for a GRN.</strong> Every weighbridge ticket already has its GRN (open a GRN to see its tickets), or no ticket has been made yet.
                A ticket appears here as soon as it is made; it can be received once its quality decision is in.
            </div>
        @endif
    </div>
</div>

@if($po)
<form method="POST" action="{{ route('weighbridge.receive.store') }}">
    @csrf
    <input type="hidden" name="purchase_order_id" value="{{ $po->id }}">
    <div class="card border-0 shadow-sm">
        <div class="card-body">
            <div class="fs-12 text-muted mb-3">
                Only tickets with a quality decision can be received. Received is every selected ticket, rejected is the rejected ones, and only the accepted quantity goes into stock.
            </div>
            <div class="table-responsive">
                <table class="table align-middle fs-12">
                    <thead class="bg-light text-uppercase fs-10 fw-bold text-muted">
                        <tr><th style="width:4%"></th><th>Ticket</th><th>Vehicle</th><th>Item</th><th class="text-end">Quantity</th><th>Quality</th></tr>
                    </thead>
                    <tbody>
                    @forelse($tickets as $t)
                        @php $ready = $t->disposition !== null && !$t->isAwaitingManualApproval(); @endphp
                        <tr>
                            <td><input type="checkbox" name="tickets[]" value="{{ $t->id }}" class="form-check-input wb-pick" data-qty="{{ $t->net_qty }}" data-rej="{{ $t->disposition === 'rejected' ? 1 : 0 }}" {{ $ready ? 'checked' : 'disabled' }}></td>
                            <td><a href="{{ route('weighbridge.tickets.show', $t->id) }}">{{ $t->ticket_number }}</a></td>
                            <td class="font-monospace">{{ $t->vehicle_number }}</td>
                            <td>{{ $t->product?->name }}</td>
                            <td class="text-end font-monospace">{{ $n($t->net_qty) }} {{ $t->uom_code }}</td>
                            <td>
                                @php $qc = $t->qcLabel(); @endphp
                                <span class="badge {{ $qc === 'Accepted' ? 'bg-soft-success text-success' : ($qc === 'Rejected' ? 'bg-soft-danger text-danger' : 'bg-soft-secondary text-secondary') }}">{{ $qc }}</span>
                                @if(!$ready)<span class="text-muted fs-10">not ready</span>@endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="text-center text-muted py-3">No tickets without a GRN for this purchase order.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>

            <div class="row g-2 mb-3">
                <div class="col-md-3"><div class="p-2 bg-light rounded border text-center"><div class="fs-10 text-muted text-uppercase fw-bold">Received</div><div class="fw-bold font-monospace" id="wbRecv">0</div></div></div>
                <div class="col-md-3"><div class="p-2 bg-soft-danger rounded border text-center"><div class="fs-10 text-muted text-uppercase fw-bold">Rejected</div><div class="fw-bold font-monospace text-danger" id="wbRej">0</div></div></div>
                <div class="col-md-3"><div class="p-2 bg-soft-success rounded border text-center"><div class="fs-10 text-muted text-uppercase fw-bold">Accepted into stock</div><div class="fw-bold font-monospace text-success" id="wbAcc">0</div></div></div>
                <div class="col-md-3">
                    <label class="form-label fs-10 fw-bold text-uppercase text-muted mb-1">Receive into</label>
                    <select name="warehouse_id" class="form-select form-select-sm">
                        <option value="">PO warehouse</option>
                        @foreach($warehouses as $w)<option value="{{ $w->id }}" @selected((int) $po->warehouse_id === $w->id)>{{ $w->name }}</option>@endforeach
                    </select>
                </div>
            </div>
            @if($tanks->isNotEmpty())
                <div class="row g-2 mb-3">
                    <div class="col-md-6">
                        <label class="form-label fs-10 fw-bold text-uppercase text-muted mb-1">Unload accepted quantity into tank (optional)</label>
                        <select name="tank_id" class="form-select form-select-sm">
                            <option value="">No tank (warehouse stock only)</option>
                            @foreach($tanks as $tk)
                                <option value="{{ $tk->id }}" @selected((int) old('tank_id') === $tk->id)>{{ $tk->code }}{{ $tk->name ? ' - ' . $tk->name : '' }} · {{ $tk->warehouse?->name }} · holds {{ $n($tk->on_hand) }} MT{{ $tk->capacity_mt ? ' of ' . $n($tk->capacity_mt, 2) : '' }}</option>
                            @endforeach
                        </select>
                        @error('tank_id')<div class="text-danger fs-11 fw-bold mt-1">{{ $message }}</div>@enderror
                        <div class="fs-11 text-muted mt-1">The tank must sit in the warehouse chosen above. Needed if this tar is to be charged to a joint production run, which draws from tanks.</div>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label fs-10 fw-bold text-uppercase text-muted mb-1">Lot / batch number (optional)</label>
                        <input type="text" name="batch_number" value="{{ old('batch_number') }}" maxlength="60" class="form-control form-control-sm" placeholder="e.g. LOT-C">
                        <div class="fs-11 text-muted mt-1">The vendor lot; the run shows it on every charge.</div>
                    </div>
                </div>
            @endif
            @can('create', \App\Domains\Purchase\Models\VendorBill::class)
                <div class="border rounded p-3 mb-3 bg-light">
                    <div class="form-check mb-0">
                        <input class="form-check-input" type="checkbox" name="create_bill" value="1" id="wbCreateBill">
                        <label class="form-check-label fw-bold fs-13" for="wbCreateBill">Also create the vendor bill now</label>
                        <div class="fs-12 text-muted">The bill is for the full received quantity (rejected tankers included), at the PO rate and GST. The rejected tankers are returned on a debit note from Return Challans. Leave this off to bill later from Purchase &gt; Bills.</div>
                    </div>
                    <div class="row g-2 mt-1" id="wbBillFields" style="display:none">
                        <div class="col-md-6"><label class="form-label fs-11 fw-bold text-uppercase text-muted">Vendor invoice number (optional)</label><input type="text" name="bill_vendor_invoice_number" class="form-control form-control-sm"></div>
                        <div class="col-md-6"><label class="form-label fs-11 fw-bold text-uppercase text-muted">Invoice date (blank = today)</label><input type="date" name="bill_invoice_date" class="form-control form-control-sm"></div>
                    </div>
                </div>
            @endcan
            <button type="submit" class="btn btn-success fw-bold" {{ $tickets->isEmpty() ? 'disabled' : '' }}><i class="feather-package me-1"></i>Create GRN</button>
        </div>
    </div>
</form>
@endif
@endsection

@push('scripts')
<script>
    (function () {
        var picks = document.querySelectorAll('.wb-pick');
        function sum() {
            var r = 0, j = 0;
            picks.forEach(function (p) { if (p.checked) { var q = parseFloat(p.dataset.qty) || 0; r += q; if (p.dataset.rej === '1') j += q; } });
            var f = function (v) { return parseFloat(v.toFixed(4)).toString(); };
            document.getElementById('wbRecv').textContent = f(r);
            document.getElementById('wbRej').textContent = f(j);
            document.getElementById('wbAcc').textContent = f(r - j);
        }
        picks.forEach(function (p) { p.addEventListener('change', sum); });
        sum();
        var billBox = document.getElementById('wbCreateBill');
        if (billBox) { billBox.addEventListener('change', function () { document.getElementById('wbBillFields').style.display = this.checked ? '' : 'none'; }); }
    })();
</script>
@endpush
