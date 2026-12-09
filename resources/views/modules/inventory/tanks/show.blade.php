@extends('layouts.duralux')

@section('title', 'Tank ' . $tank->code)
@section('page-title', 'Tank ' . $tank->code)
@section('breadcrumb', 'Inventory / Tanks / ' . $tank->code)
@section('page-actions')
    <a href="{{ route('inventory.tanks.index') }}" class="btn btn-sm btn-outline-secondary"><i class="feather-arrow-left me-1"></i>All tanks</a>
@endsection

@section('content')
    @php
        $product = $tank->product;
        $d20 = $product?->density_d20 !== null ? (float) $product->density_d20 : null;
        $k = $product?->density_k !== null ? (float) $product->density_k : null;
        $opTemp = $product?->operating_temperature !== null ? (float) $product->operating_temperature : null;
    @endphp

    <div class="row">
        <!-- Details -->
        <div class="col-lg-5">
            <x-ui.card title="Tank details">
                <table class="table table-borderless align-middle mb-0 fs-13">
                    <tbody>
                        <tr><td class="text-muted" style="width: 150px;">Warehouse</td><td class="fw-semibold">{{ $tank->warehouse?->name ?? '—' }}</td></tr>
                        <tr><td class="text-muted">Name</td><td class="fw-semibold">{{ $tank->name }}</td></tr>
                        <tr><td class="text-muted">Product now</td><td class="fw-semibold">{{ $product?->name ?? '— empty —' }}</td></tr>
                        <tr><td class="text-muted">Stock</td><td class="fw-semibold">{{ qty_format($stockQty) }} MT</td></tr>
                        <tr><td class="text-muted">Capacity</td><td class="fw-semibold">{{ $tank->capacity_mt !== null ? qty_format($tank->capacity_mt) . ' MT' : '—' }}</td></tr>
                        <tr><td class="text-muted">Used</td><td class="fw-semibold">{{ $tank->capacity_mt > 0 ? qty_format($stockQty / $tank->capacity_mt * 100) . ' %' : '—' }}</td></tr>
                        <tr><td class="text-muted">Typical temp</td><td class="fw-semibold">{{ $tank->typical_temperature ?: '—' }}</td></tr>
                        <tr><td class="text-muted">Strapping</td><td class="fw-semibold">{{ $tank->strapping_factor !== null ? qty_format($tank->strapping_factor) . ' m³ per mm' : '—' }}</td></tr>
                        <tr><td class="text-muted">Min dip</td><td class="fw-semibold">{{ $tank->min_dip_mm !== null ? qty_format($tank->min_dip_mm) . ' mm' : '—' }}</td></tr>
                        <tr><td class="text-muted">Max dip (alarm)</td><td class="fw-semibold">{{ $tank->max_dip_mm !== null ? qty_format($tank->max_dip_mm) . ' mm' : '—' }}</td></tr>
                        <tr><td class="text-muted">Density (d20 / k)</td><td class="fw-semibold">{{ $d20 ?? '—' }} / {{ $k ?? '—' }}</td></tr>
                        <tr><td class="text-muted">Notes</td><td style="white-space: pre-line;">{{ $tank->notes ?: '—' }}</td></tr>
                    </tbody>
                </table>
            </x-ui.card>
        </div>

        <!-- Live dip calculator + chart -->
        <div class="col-lg-7">
            <x-ui.card title="Dip calculator and strapping chart (live)">
                @if ($tank->strapping_factor === null)
                    <div class="text-muted fs-13"><i class="feather-info me-2"></i>No strapping factor set for this tank, so no chart. Edit the tank and enter m³ per mm.</div>
                @else
                    <div class="row g-3 mb-3">
                        <div class="col-md-4">
                            <label class="form-label fs-11 fw-bold text-muted text-uppercase mb-1">Dip (mm)</label>
                            <input type="number" step="any" min="0" id="dipMm" class="form-control form-control-sm" placeholder="e.g. 4150">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fs-11 fw-bold text-muted text-uppercase mb-1">Temperature (°C)</label>
                            <input type="number" step="any" id="dipTemp" class="form-control form-control-sm" value="{{ $opTemp }}" placeholder="°C">
                        </div>
                        <div class="col-md-4 d-flex align-items-end">
                            <div class="fs-13">
                                <div>Volume: <strong id="outVol">—</strong> m³</div>
                                <div>Density: <strong id="outDen">—</strong></div>
                                <div>Mass: <strong id="outMt">—</strong> MT</div>
                            </div>
                        </div>
                    </div>

                    @if ($d20 === null || $k === null)
                        <div class="text-muted fs-12 mb-2"><i class="feather-info me-1"></i>{{ $product ? 'Item has no density (d20 / k) set, so only volume is shown.' : 'Tank is empty, so there is no product density; only volume is shown.' }}</div>
                    @endif

                    <div class="table-responsive">
                        <table class="table table-sm align-middle fs-13 mb-0">
                            <thead class="fs-11 text-uppercase text-muted">
                                <tr><th>Dip (mm)</th><th class="text-end">Volume (m³)</th><th class="text-end">Mass (MT)</th></tr>
                            </thead>
                            <tbody id="chartBody"></tbody>
                        </table>
                    </div>
                @endif

                <hr class="my-3">
                <form method="POST" action="{{ route('inventory.tanks.dip-check', $tank) }}" id="tankDipSnapshotForm">
                    @csrf
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span class="fs-12 fw-bold text-uppercase text-muted">Log Dip Check Snapshot (Book: {{ qty_format($stockQty) }} MT)</span>
                    </div>
                    <div class="row g-2 align-items-end">
                        <div class="col-md-3">
                            <label class="form-label fs-11 text-uppercase mb-1">Check Date</label>
                            <input type="date" name="checked_on" class="form-control form-control-sm" value="{{ now()->toDateString() }}" required>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label fs-11 text-uppercase mb-1">Dip (mm)</label>
                            <input type="number" step="any" min="0" name="dip_mm" id="saveDipMm" class="form-control form-control-sm" placeholder="mm">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label fs-11 text-uppercase mb-1">Temp (°C)</label>
                            <input type="number" step="any" name="temperature_c" id="saveDipTemp" class="form-control form-control-sm" value="{{ $opTemp }}">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label fs-11 text-uppercase mb-1">Dip (MT)</label>
                            <input type="number" step="any" min="0" name="dip_mt" id="saveDipMt" class="form-control form-control-sm" value="{{ round((float) $stockQty, 4) }}" required>
                        </div>
                        <div class="col-md-3">
                            <button type="submit" class="btn btn-sm btn-success w-100">
                                <i class="feather-activity me-1"></i>Log Dip Check
                            </button>
                        </div>
                    </div>
                </form>
            </x-ui.card>
        </div>
    </div>

    <div class="row mt-3">
        <div class="col-12">
            <x-ui.card title="Logged Dip Check Snapshots">
                <div class="table-responsive">
                    <table class="table table-sm align-middle fs-13 mb-0">
                        <thead class="fs-11 text-uppercase text-muted">
                            <tr>
                                <th>Date</th>
                                <th class="text-end">Dip (mm)</th>
                                <th class="text-end">Temp (°C)</th>
                                <th class="text-end">Book (MT)</th>
                                <th class="text-end">Dip (MT)</th>
                                <th class="text-end">Diff (MT)</th>
                                <th class="text-end">Tolerance (MT)</th>
                                <th>Status</th>
                                <th>Checked By</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($dipChecks as $dc)
                                <tr>
                                    <td>{{ $dc->checked_on?->format('d M Y') }}</td>
                                    <td class="text-end">{{ $dc->dip_mm !== null ? qty_format($dc->dip_mm) : '—' }}</td>
                                    <td class="text-end">{{ $dc->temperature_c !== null ? qty_format($dc->temperature_c) : '—' }}</td>
                                    <td class="text-end">{{ qty_format($dc->book_mt) }}</td>
                                    <td class="text-end fw-semibold">{{ qty_format($dc->dip_mt) }}</td>
                                    <td class="text-end fw-semibold">{{ $dc->difference_mt > 0 ? '+' : '' }}{{ qty_format($dc->difference_mt) }}</td>
                                    <td class="text-end">±{{ qty_format($dc->tolerance_mt) }}</td>
                                    <td>
                                        @if ($dc->status === 'breach')
                                            <span class="badge bg-soft-danger text-danger">Breach (Approval needed)</span>
                                        @else
                                            <span class="badge bg-soft-success text-success">Within tolerance</span>
                                        @endif
                                    </td>
                                    <td>{{ $dc->checker?->name ?? 'System' }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="9" class="text-center text-muted py-3">No dip check snapshots logged yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </x-ui.card>
        </div>
    </div>

    <div class="row mt-3">
        <div class="col-12">
            <x-ui.card title="Recent movements">
                <div class="table-responsive">
                    <table class="table table-sm align-middle fs-13 mb-0">
                        <thead class="fs-11 text-uppercase text-muted">
                            <tr><th>Date</th><th>Product</th><th>Type</th><th class="text-end">Quantity</th><th>Document</th></tr>
                        </thead>
                        <tbody>
                            @forelse ($movements as $m)
                                <tr>
                                    <td>{{ $m->created_at?->format('d M Y, h:i A') }}</td>
                                    <td>{{ $m->product?->name ?? '—' }}</td>
                                    <td>
                                        @if ($m->type === 'IN')
                                            <span class="badge bg-soft-success text-success border border-success-subtle">IN</span>
                                        @else
                                            <span class="badge bg-soft-danger text-danger border border-danger-subtle">OUT</span>
                                        @endif
                                    </td>
                                    <td class="text-end fw-semibold">{{ qty_format($m->quantity) }}</td>
                                    <td>
                                        @if ($m->document_url)
                                            <a href="{{ $m->document_url }}">{{ $m->document_number }}</a>
                                        @else
                                            {{ $m->document_number }}
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="text-center text-muted py-3">No movements in this tank yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </x-ui.card>
        </div>
    </div>
@endsection

@push('scripts')
    <script>
        (function () {
            if (!document.getElementById('dipMm')) return; // no strapping factor, nothing to draw
            const factor = @json((float) $tank->strapping_factor);
            const minDip = @json($tank->min_dip_mm);
            const maxDip = @json($tank->max_dip_mm);
            const d20 = @json($d20);
            const k = @json($k);

            // No rounding: up to 4 decimals, trailing zeros dropped.
            const fmt = (v) => (Number.isFinite(v) ? String(parseFloat(v.toFixed(4))) : '—');
            // density at T = d20 x (1 - k x (T - 20))
            const density = (t) => (d20 !== null && k !== null && Number.isFinite(t)) ? d20 * (1 - k * (t - 20)) : null;

            const dipEl = document.getElementById('dipMm');
            const tempEl = document.getElementById('dipTemp');

            function render() {
                const t = parseFloat(tempEl.value);
                const den = density(t);

                // calculator
                const dip = parseFloat(dipEl.value);
                const vol = Number.isFinite(dip) ? dip * factor : NaN;
                document.getElementById('outVol').textContent = fmt(vol);
                document.getElementById('outDen').textContent = den === null ? '—' : fmt(den);
                document.getElementById('outMt').textContent = den === null ? '—' : fmt(vol * den);

                const saveDipMm = document.getElementById('saveDipMm');
                const saveDipTemp = document.getElementById('saveDipTemp');
                const saveDipMt = document.getElementById('saveDipMt');
                if (saveDipMm && Number.isFinite(dip)) saveDipMm.value = dip;
                if (saveDipTemp && Number.isFinite(t)) saveDipTemp.value = t;
                if (saveDipMt && den !== null && Number.isFinite(vol)) saveDipMt.value = (vol * den).toFixed(4);

                // chart: min dip, ten even steps up to max dip (or nothing if no max)
                const rows = new Set();
                if (minDip !== null) rows.add(minDip);
                if (maxDip !== null) {
                    for (let i = 0; i <= 10; i++) rows.add(maxDip * i / 10);
                }
                const body = document.getElementById('chartBody');
                if (rows.size === 0) {
                    body.innerHTML = '<tr><td colspan="3" class="text-muted">Set a max dip on the tank to see the chart rows. The calculator above still works.</td></tr>';
                    return;
                }
                body.innerHTML = [...rows].sort((a, b) => a - b).map((mm) => {
                    const v = mm * factor;
                    const mass = den === null ? '—' : fmt(v * den);
                    const tag = (mm === minDip) ? ' <span class="badge bg-soft-warning text-dark">min</span>' : (mm === maxDip ? ' <span class="badge bg-soft-danger text-danger">max</span>' : '');
                    return `<tr><td>${fmt(mm)}${tag}</td><td class="text-end">${fmt(v)}</td><td class="text-end">${mass}</td></tr>`;
                }).join('');
            }

            dipEl.addEventListener('input', render);
            tempEl.addEventListener('input', render);
            render();
        })();
    </script>
@endpush
