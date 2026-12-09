@extends('layouts.duralux')

@section('title', 'New Weighbridge Ticket | SaaS ERP')
@section('page-title', 'New Weighbridge Ticket')
@section('breadcrumb')
    <a href="{{ route('weighbridge.tickets.index') }}">Weighbridge</a> &gt; New ticket
@endsection

@section('content')
@php
    $poData = $purchaseOrders->map(fn ($po) => [
        'id' => $po->id,
        'label' => $po->purchase_order_number . ' · ' . ($po->vendor?->name ?? ''),
        'items' => $po->items->map(fn ($i) => ['id' => $i->product_id, 'name' => $i->product?->name, 'ordered' => (float) $i->quantity, 'received' => (float) $i->received_qty])->values(),
    ])->values();
@endphp
<div class="row justify-content-center">
    <div class="col-lg-9">
        <div class="card border-0 shadow-sm">
            <div class="card-body">
                @if($machine && $machine->next_maintenance_due_date)
                    <div class="alert {{ $machine->next_maintenance_due_date->lt(now()->startOfDay()) ? 'alert-danger' : 'alert-light border' }} py-2 fs-12">
                        <i class="feather-tool me-1"></i>{{ $machine->code }} calibration due {{ $machine->next_maintenance_due_date->toDateString() }}.
                        @if($machine->next_maintenance_due_date->lt(now()->startOfDay())) Tickets are blocked until it is calibrated. @endif
                    </div>
                @endif
                <form method="POST" action="{{ route('weighbridge.tickets.store') }}">
                    @csrf
                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label fs-11 fw-bold text-uppercase text-muted">Ticket number</label>
                            <input type="text" name="ticket_number" value="{{ old('ticket_number') }}" class="form-control" placeholder="Next: {{ $nextNumber }}">
                            <div class="form-text">Leave blank to use the next number. A number that exists already is refused.</div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fs-11 fw-bold text-uppercase text-muted">Date</label>
                            <input type="date" name="ticket_date" value="{{ old('ticket_date', now()->toDateString()) }}" class="form-control" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fs-11 fw-bold text-uppercase text-muted">Vehicle number</label>
                            <input type="text" name="vehicle_number" value="{{ old('vehicle_number') }}" class="form-control text-uppercase" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fs-11 fw-bold text-uppercase text-muted">Purchase order</label>
                            <select name="purchase_order_id" id="wbPo" class="form-select" required>
                                <option value="">Select</option>
                                @foreach($poData as $po)
                                    <option value="{{ $po['id'] }}" @selected(old('purchase_order_id') == $po['id'])>{{ $po['label'] }}</option>
                                @endforeach
                            </select>
                            @if(count($poData) === 0)
                                <div class="alert alert-warning fs-12 mt-2 mb-0 py-2">
                                    <strong>No purchase order is open for receipt.</strong> Only orders with status Approved, Issued or Partially Received are listed here.
                                    @if($closedOrders->isNotEmpty())
                                        Your other orders:
                                        @foreach($closedOrders as $co)<span class="badge bg-soft-secondary text-secondary">{{ $co->purchase_order_number }} · {{ $co->status }}</span> @endforeach
                                        (a fully received order is Completed, a Draft one is not approved yet).
                                    @else
                                        There is no purchase order yet.
                                    @endif
                                </div>
                            @endif
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fs-11 fw-bold text-uppercase text-muted">Item</label>
                            <select name="product_id" id="wbItem" class="form-select" required><option value="">Select a purchase order first</option></select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fs-11 fw-bold text-uppercase text-muted">Gross weight (kg)</label>
                            <input type="number" step="0.001" min="0" name="gross_kg" id="wbGross" value="{{ old('gross_kg') }}" class="form-control" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fs-11 fw-bold text-uppercase text-muted">Tare weight (kg)</label>
                            <input type="number" step="0.001" min="0" name="tare_kg" id="wbTare" value="{{ old('tare_kg') }}" class="form-control" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fs-11 fw-bold text-uppercase text-muted">Net weight (kg)</label>
                            <input type="text" id="wbNet" class="form-control fw-bold" readonly>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fs-11 fw-bold text-uppercase text-muted">In time</label>
                            <input type="datetime-local" name="in_time" value="{{ old('in_time') }}" class="form-control">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fs-11 fw-bold text-uppercase text-muted">Out time</label>
                            <input type="datetime-local" name="out_time" value="{{ old('out_time') }}" class="form-control">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fs-11 fw-bold text-uppercase text-muted">Driver</label>
                            <input type="text" name="driver_name" value="{{ old('driver_name') }}" class="form-control">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fs-11 fw-bold text-uppercase text-muted">Weight mode</label>
                            <select name="mode" id="wbMode" class="form-select">
                                <option value="auto" @selected(old('mode', 'auto') === 'auto')>Auto (from the weighbridge)</option>
                                <option value="manual" @selected(old('mode') === 'manual')>Manual entry</option>
                            </select>
                        </div>
                        <div class="col-md-8" id="wbManualBox" style="display:none;">
                            <label class="form-label fs-11 fw-bold text-uppercase text-muted">Reason for manual weight</label>
                            <input type="text" name="manual_reason" value="{{ old('manual_reason') }}" class="form-control" placeholder="Needs a second person's approval before inspection">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fs-11 fw-bold text-uppercase text-muted">Camera reference</label>
                            <input type="text" name="camera_reference" value="{{ old('camera_reference') }}" class="form-control">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fs-11 fw-bold text-uppercase text-muted">Remarks</label>
                            <input type="text" name="remarks" value="{{ old('remarks') }}" class="form-control">
                        </div>
                        <div class="col-12">
                            <label class="form-label fs-11 fw-bold text-uppercase text-muted">Papers that came with the tanker</label>
                            <input type="hidden" name="documents_checked" value="1">
                            <div class="d-flex flex-wrap gap-3">
                                @foreach(\App\Domains\Weighbridge\Models\WeighbridgeTicket::DOCUMENTS as $key => $label)
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" name="documents[{{ $key }}]" value="1" id="wbDoc{{ $key }}"
                                               @checked(old('documents_checked') ? !empty(old('documents')[$key] ?? null) : true)>
                                        <label class="form-check-label fs-12" for="wbDoc{{ $key }}">{{ $label }}</label>
                                    </div>
                                @endforeach
                            </div>
                            <div class="form-text">Untick what is missing. It counts in the vendor rating (documents, 10 points).</div>
                        </div>
                    </div>
                    <div class="alert alert-light border fs-11 mt-3 mb-3"><i class="feather-lock me-1"></i>A saved ticket cannot be edited.</div>
                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary fw-bold"><i class="feather-check me-1"></i>Save ticket</button>
                        <a href="{{ route('weighbridge.tickets.index') }}" class="btn btn-light border">Cancel</a>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
    (function () {
        var orders = @json($poData);
        var po = document.getElementById('wbPo'), item = document.getElementById('wbItem');
        var wanted = @json(old('product_id'));
        function fillItems() {
            var o = orders.find(function (x) { return String(x.id) === po.value; });
            item.innerHTML = '';
            if (!o) { item.innerHTML = '<option value="">Select a purchase order first</option>'; return; }
            o.items.forEach(function (i) {
                var opt = document.createElement('option');
                opt.value = i.id;
                opt.textContent = i.name + ' (ordered ' + i.ordered + ', received ' + i.received + ')';
                if (String(wanted) === String(i.id)) opt.selected = true;
                item.appendChild(opt);
            });
        }
        po.addEventListener('change', fillItems); fillItems();

        var g = document.getElementById('wbGross'), t = document.getElementById('wbTare'), n = document.getElementById('wbNet');
        function net() { var v = (parseFloat(g.value) || 0) - (parseFloat(t.value) || 0); n.value = v > 0 ? parseFloat(v.toFixed(3)).toString() : ''; }
        g.addEventListener('input', net); t.addEventListener('input', net); net();

        var mode = document.getElementById('wbMode'), box = document.getElementById('wbManualBox');
        function toggle() { box.style.display = mode.value === 'manual' ? '' : 'none'; }
        mode.addEventListener('change', toggle); toggle();
    })();
</script>
@endpush
