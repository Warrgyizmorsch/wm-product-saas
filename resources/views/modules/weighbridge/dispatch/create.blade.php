@extends('layouts.duralux')

@section('title', 'New Dispatch Ticket | SaaS ERP')
@section('page-title', 'New Dispatch Ticket')
@section('breadcrumb')
    <a href="{{ route('weighbridge.dispatch.index') }}">Dispatch tickets</a> &gt; New ticket
@endsection

@section('content')
@php
    $lineData = $lines->values()->map(fn ($l, $i) => $l + ['key' => $i])->all();
@endphp
<div class="row justify-content-center">
    <div class="col-lg-9">
        <div class="card border-0 shadow-sm">
            <div class="card-body">
                @if($machine && $machine->next_maintenance_due_date)
                    <div class="alert {{ $machine->next_maintenance_due_date->lt(now()->startOfDay()) ? 'alert-danger' : 'alert-light border' }} py-2 fs-12">
                        <i class="feather-tool me-1"></i>{{ $machine->code }} calibration due {{ $machine->next_maintenance_due_date->toDateString() }}.
                    </div>
                @endif
                <div class="alert alert-light border py-2 fs-12">
                    <strong>The ticket is refused when:</strong> the net weight is above the vehicle's licensed capacity, the tare is older than 30 days,
                    the quantity is more than the open balance of the sales order, or the stock it would take is in a batch that is not QC-released.
                </div>

                <form method="POST" action="{{ route('weighbridge.dispatch.store') }}">
                    @csrf
                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label fs-11 fw-bold text-uppercase text-muted">Ticket number</label>
                            <input type="text" name="ticket_number" value="{{ old('ticket_number') }}" class="form-control" placeholder="Next: {{ $nextNumber }}">
                            <div class="form-text">Leave blank for the next number.</div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fs-11 fw-bold text-uppercase text-muted">Date</label>
                            <input type="date" name="ticket_date" id="dtDate" value="{{ old('ticket_date', now()->toDateString()) }}" class="form-control" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fs-11 fw-bold text-uppercase text-muted">Vehicle number</label>
                            <input type="text" name="vehicle_number" value="{{ old('vehicle_number') }}" class="form-control text-uppercase" required>
                        </div>

                        <div class="col-md-8">
                            <label class="form-label fs-11 fw-bold text-uppercase text-muted">Sales order line</label>
                            <select id="dtLine" class="form-select" required>
                                <option value="">Select</option>
                                @foreach($lineData as $l)
                                    <option value="{{ $l['key'] }}">{{ $l['order_number'] }} · {{ $l['customer'] }} · {{ $l['product'] }} · open {{ rtrim(rtrim(number_format($l['open'], 4, '.', ''), '0'), '.') }}</option>
                                @endforeach
                            </select>
                            <input type="hidden" name="sales_order_id" id="dtOrder" value="{{ old('sales_order_id') }}">
                            <input type="hidden" name="product_id" id="dtProduct" value="{{ old('product_id') }}">
                            @if($lines->isEmpty())
                                <div class="alert alert-warning fs-12 mt-2 mb-0 py-2">No confirmed sales order has an open balance.</div>
                            @endif
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fs-11 fw-bold text-uppercase text-muted">Tank</label>
                            <select name="tank_id" id="dtTank" class="form-select" required><option value="">Select a line first</option></select>
                            <div class="form-text" id="dtTankNote"></div>
                        </div>

                        <div class="col-md-4">
                            <label class="form-label fs-11 fw-bold text-uppercase text-muted">Gross weight (kg)</label>
                            <input type="number" step="0.001" min="0" name="gross_kg" id="dtGross" value="{{ old('gross_kg') }}" class="form-control" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fs-11 fw-bold text-uppercase text-muted">Tare weight (kg)</label>
                            <input type="number" step="0.001" min="0" name="tare_kg" id="dtTare" value="{{ old('tare_kg') }}" class="form-control" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fs-11 fw-bold text-uppercase text-muted">Net weight</label>
                            <input type="text" id="dtNet" class="form-control fw-bold" readonly>
                            <div class="form-text" id="dtNetNote"></div>
                        </div>

                        <div class="col-md-4">
                            <label class="form-label fs-11 fw-bold text-uppercase text-muted">Tare weighed on</label>
                            <input type="date" name="tare_date" value="{{ old('tare_date') }}" class="form-control">
                            <div class="form-text">Blank = today's ticket date. Valid for 30 days.</div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fs-11 fw-bold text-uppercase text-muted">Licensed capacity (kg)</label>
                            <input type="number" step="1" min="1" name="vehicle_capacity_kg" id="dtCap" value="{{ old('vehicle_capacity_kg', (int) $capacityKg) }}" class="form-control">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fs-11 fw-bold text-uppercase text-muted">Driver</label>
                            <input type="text" name="driver_name" value="{{ old('driver_name') }}" class="form-control">
                        </div>

                        <div class="col-md-4">
                            <label class="form-label fs-11 fw-bold text-uppercase text-muted">Weight mode</label>
                            <select name="mode" id="dtMode" class="form-select">
                                <option value="auto" @selected(old('mode') !== 'manual')>Auto (from the weighbridge)</option>
                                <option value="manual" @selected(old('mode') === 'manual')>Manual entry</option>
                            </select>
                        </div>
                        <div class="col-md-8" id="dtReasonBox" style="display:none">
                            <label class="form-label fs-11 fw-bold text-uppercase text-muted">Reason for manual weight</label>
                            <input type="text" name="manual_reason" value="{{ old('manual_reason') }}" class="form-control">
                            <div class="form-text">Someone other than the operator must approve it before the vehicle can ship.</div>
                        </div>
                        <div class="col-12">
                            <label class="form-label fs-11 fw-bold text-uppercase text-muted">Remarks</label>
                            <input type="text" name="remarks" value="{{ old('remarks') }}" class="form-control">
                        </div>
                    </div>
                    <div class="mt-4 d-flex gap-2">
                        <button class="btn btn-primary fw-bold">Save ticket</button>
                        <a href="{{ route('weighbridge.dispatch.index') }}" class="btn btn-light border">Cancel</a>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    const lines = @json($lineData);
    const $ = (id) => document.getElementById(id);
    const fmt = (v, d = 4) => (Math.round(v * 10 ** d) / 10 ** d).toString();

    function onLine() {
        const line = lines.find((l) => String(l.key) === $('dtLine').value);
        $('dtOrder').value = line ? line.order_id : '';
        $('dtProduct').value = line ? line.product_id : '';
        const tank = $('dtTank');
        tank.innerHTML = '';
        if (!line) { tank.innerHTML = '<option value="">Select a line first</option>'; $('dtTankNote').textContent = ''; return; }
        line.tanks.forEach((t) => {
            const o = document.createElement('option');
            o.value = t.id; o.textContent = t.code + ' · released ' + fmt(t.released);
            tank.appendChild(o);
        });
        $('dtTankNote').textContent = 'Open on the order: ' + fmt(line.open);
    }

    function onWeights() {
        const net = (parseFloat($('dtGross').value) || 0) - (parseFloat($('dtTare').value) || 0);
        $('dtNet').value = net > 0 ? fmt(net, 3) + ' kg  (' + fmt(net / 1000, 4) + ' MT)' : '';
        const cap = parseFloat($('dtCap').value) || 0;
        $('dtNetNote').textContent = (net > 0 && cap > 0 && net > cap) ? 'More than the licensed capacity: the ticket will be refused.' : '';
        $('dtNetNote').className = 'form-text ' + ((net > cap && cap > 0) ? 'text-danger' : '');
    }

    $('dtLine').addEventListener('change', onLine);
    ['dtGross', 'dtTare', 'dtCap'].forEach((id) => $(id).addEventListener('input', onWeights));
    $('dtMode').addEventListener('change', () => { $('dtReasonBox').style.display = $('dtMode').value === 'manual' ? '' : 'none'; });
    $('dtReasonBox').style.display = $('dtMode').value === 'manual' ? '' : 'none';
    onWeights();

    // keep the picked line after a refused save
    const oldOrder = $('dtOrder').value, oldProduct = $('dtProduct').value;
    if (oldOrder && oldProduct) {
        const l = lines.find((x) => String(x.order_id) === oldOrder && String(x.product_id) === oldProduct);
        if (l) { $('dtLine').value = l.key; onLine(); @if(old('tank_id')) $('dtTank').value = '{{ old('tank_id') }}'; @endif }
    }
})();
</script>
@endsection
