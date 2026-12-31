@php
    $mode = (string) ($order->production_mode ?? 'standard');
    $opProduct = \App\Domains\Inventory\Models\Product::withoutGlobalScopes()->find($op->source_product_id ?? $order->product_id);
    $isFlexibleContinuous = $opProduct && $opProduct->serial_sizing_mode === 'flexible';
    $opTargetQty = (float) ($op->target_produced_qty > 0 ? $op->target_produced_qty : $order->quantity_ordered);
    $canSwap = $mode === 'batch_and_serial' && count($batches) >= 2 && $serials->isNotEmpty();

    $swapSerialsByBatch = $serials
        ->whereNotNull('batch_id')
        ->groupBy('batch_id')
        ->map(fn ($grp) => $grp->map(fn ($s) => [
            'id'     => $s->id,
            'number' => $s->serial_number,
            'qty'    => (float) ($s->quantity ?: 1),
            'status' => strtolower((string) $s->status),
        ])->values()->all());
@endphp

<div class="row g-4 mt-2">
    {{-- Serials List (Read-Only, Auto-Generated on Op Start) --}}
    <div class="col-lg-7">
        <x-ui.card :title="__('production.registered_serials') . ' (' . $serials->count() . ')'" style="max-height: 540px; overflow-y: auto;">
            <x-ui.odoo-form-ui type="table">
                <thead>
                    <tr>
                        <th style="width: 34%">{{ __('production.serial_number') }}</th>
                        <th style="width: 10%" class="text-end">Qty</th>
                        <th style="width: 22%">Batch</th>
                        <th style="width: 15%">{{ __('production.status') }}</th>
                        <th style="width: 19%" class="text-center">{{ __('production.actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($serials as $serial)
                        @php
                            $badgeClass = match($serial->status) {
                                'produced' => 'bg-soft-success text-success',
                                'qc_pending' => 'bg-soft-info text-info',
                                'in_progress' => 'bg-soft-primary text-primary',
                                'scrapped' => 'bg-soft-danger text-danger',
                                'rework', 'reworked' => 'bg-soft-warning text-warning',
                                'consumed' => 'bg-soft-secondary text-secondary',
                                default => 'bg-light text-muted border',
                            };
                        @endphp
                        <tr>
                            <td class="fw-bold text-dark font-monospace fs-12 text-break">{{ $serial->serial_number }}</td>
                            <td class="text-end font-monospace fs-12">{{ rtrim(rtrim(number_format((float) ($serial->quantity ?: 1), 4, '.', ''), '0'), '.') ?: '1' }}</td>
                            <td class="font-monospace fs-11">
                                @if($serial->batch)
                                    <span class="badge bg-soft-primary text-primary">{{ $serial->batch->batch_number }}</span>
                                @else
                                    <span class="text-muted">—</span>
                                @endif
                            </td>
                            <td>
                                <span class="badge {{ $badgeClass }} fs-10">{{ strtoupper(str_replace('_', ' ', $serial->status)) }}</span>
                            </td>
                            <td class="text-center">
                                <div class="d-inline-flex gap-1">
                                    <x-ui.button variant="light" class="border py-1 px-2 fs-11" href="{{ route('production.labels.serials.print', $serial->id) }}" target="_blank" title="{{ __('production.print_label') }}">
                                        <i class="feather-printer"></i>
                                    </x-ui.button>
                                    @if($serial->batchHistories && $serial->batchHistories->isNotEmpty())
                                        @php
                                            $serialHistPayload = $serial->batchHistories->map(fn ($h) => [
                                                'reason'  => strtoupper((string) $h->reason),
                                                'from'    => $h->fromBatch?->batch_number ?? '—',
                                                'to'      => $h->toBatch?->batch_number ?? '—',
                                                'qty'     => (float) $h->quantity,
                                                'by'      => $h->mover?->name ?? 'System',
                                                'at'      => $h->moved_at?->format('d/m/Y H:i:s') ?? '—',
                                                'remarks' => (string) ($h->remarks ?? ''),
                                            ])->values()->all();
                                        @endphp
                                        <button type="button" class="btn btn-sm btn-light border py-1 px-2 fs-11" title="Batch Movement History"
                                            data-serial="{{ $serial->serial_number }}"
                                            data-history='@json($serialHistPayload)'
                                            onclick="showSerialHistoryModal(this.dataset.serial, JSON.parse(this.dataset.history))">
                                            <i class="feather-clock"></i>
                                        </button>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="text-center py-4 text-muted">
                                @if($isFlexibleContinuous)
                                    Define the flexible serial sizes on the right to generate WIP serial numbers.
                                @else
                                    WIP serial numbers are auto-generated when this operation starts.
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </x-ui.odoo-form-ui>
        </x-ui.card>
    </div>

    {{-- Right Column: Flexible Sizing (if applicable) + Swap Between Batches --}}
    <div class="col-lg-5">
        <x-ui.card class="mb-4 bg-light border">
            <div class="fs-12 text-muted">
                <i class="feather-info text-primary me-1"></i>
                Manual serial creation is disabled. WIP serials follow <code>WIP-{ORDER}-{OP}-XXXXXX</code>, are auto-created on operation start, and update automatically as output, QC, rework, or scrap are logged.
            </div>
        </x-ui.card>

        {{-- Flexible Continuous Serial Sizing (shown only when product sizing is flexible and serials not yet defined) --}}
        @if($isFlexibleContinuous && $serials->isEmpty())
            <x-ui.card title="Define Flexible Serial Sizes" class="mb-4 border-warning">
                <form method="POST" action="{{ route('production.mes.serials.flexible-sizes') }}" id="flexibleSizesForm">
                    @csrf
                    <input type="hidden" name="production_order_id" value="{{ $order->id }}">
                    <input type="hidden" name="operation_id" value="{{ $op->id }}">

                    <div class="fs-12 text-muted mb-3">
                        Target operation qty: <strong class="text-dark font-monospace">{{ number_format($opTargetQty, 4) }}</strong>.
                        Split it into individual WIP serial sizes below before logging output.
                    </div>

                    <div id="flexSizeRows">
                        <div class="input-group input-group-sm mb-2">
                            <span class="input-group-text">Serial #1</span>
                            <input type="number" step="0.0001" min="0.0001" name="sizes[]" class="form-control flex-size-input" value="{{ $opTargetQty }}" oninput="updateFlexSizeSum()" required>
                            <button type="button" class="btn btn-outline-danger" onclick="this.closest('.input-group').remove(); updateFlexSizeSum();"><i class="feather-x"></i></button>
                        </div>
                    </div>

                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <button type="button" class="btn btn-sm btn-outline-primary" onclick="addFlexSizeRow()">
                            <i class="feather-plus me-1"></i>Add Serial
                        </button>
                        <div class="fs-12 font-monospace" id="flexSizeSumLabel"></div>
                    </div>

                    <button type="submit" class="btn btn-primary w-100 py-2 fw-semibold">
                        <i class="feather-check-circle me-1"></i>Create WIP Serials
                    </button>
                </form>
            </x-ui.card>
        @endif

        {{-- Unified Serial Swap Between Batches (Batch + Serial, Same Order & Op) --}}
        @if($canSwap)
            <x-ui.card title="Swap Serials Between Batches" class="border">
                <form method="POST" action="{{ route('production.mes.serials.swap-batches') }}" id="serialSwapForm">
                    @csrf
                    <input type="hidden" name="production_order_id" value="{{ $order->id }}">
                    <input type="hidden" name="operation_id" value="{{ $op->id }}">

                    <div class="fs-11 text-muted mb-3">
                        Total quantity must match (e.g. <code>2 pcs ↔ 2 pcs</code> or <code>250 m ↔ 100 m + 150 m</code>). Batch capacities stay unchanged; Good/Scrap/Rework counts auto-adjust if statuses differ.
                    </div>

                    {{-- Side A --}}
                    <div class="border rounded p-2.5 bg-light mb-3">
                        <label class="form-label fs-11 fw-bold text-uppercase mb-1 text-primary">Batch A</label>
                        <select name="batch_a_id" id="swapBatchA" class="form-select form-select-sm mb-2" onchange="onSwapBatchChange('A')" required>
                            <option value="">-- Choose Batch A --</option>
                            @foreach($batches as $b)
                                <option value="{{ $b->id }}">{{ $b->batch_number }}</option>
                            @endforeach
                        </select>
                        <div class="d-flex flex-wrap gap-1 mb-2" id="swapChipsA"></div>
                        <div id="swapHiddenA"></div>
                        <div class="row g-2 align-items-center">
                            <div class="col">
                                <select id="swapPickerA" class="form-select form-select-sm" style="width: 100%;" data-select2-selector="default">
                                    <option value="">-- Pick Serial from A --</option>
                                </select>
                            </div>
                            <div class="col-auto">
                                <button type="button" class="btn btn-sm btn-primary px-3" style="height: 36px;" onclick="addSwapSerial('A')"><i class="feather-plus"></i> Add</button>
                            </div>
                        </div>
                    </div>

                    {{-- Side B --}}
                    <div class="border rounded p-2.5 bg-light mb-3">
                        <label class="form-label fs-11 fw-bold text-uppercase mb-1 text-success">Batch B</label>
                        <select name="batch_b_id" id="swapBatchB" class="form-select form-select-sm mb-2" onchange="onSwapBatchChange('B')" required>
                            <option value="">-- Choose Batch B --</option>
                            @foreach($batches as $b)
                                <option value="{{ $b->id }}">{{ $b->batch_number }}</option>
                            @endforeach
                        </select>
                        <div class="d-flex flex-wrap gap-1 mb-2" id="swapChipsB"></div>
                        <div id="swapHiddenB"></div>
                        <div class="row g-2 align-items-center">
                            <div class="col">
                                <select id="swapPickerB" class="form-select form-select-sm" style="width: 100%;" data-select2-selector="default">
                                    <option value="">-- Pick Serial from B --</option>
                                </select>
                            </div>
                            <div class="col-auto">
                                <button type="button" class="btn btn-sm btn-success px-3" style="height: 36px;" onclick="addSwapSerial('B')"><i class="feather-plus"></i> Add</button>
                            </div>
                        </div>
                    </div>

                    <div class="fs-11 font-monospace mb-2 p-2 rounded bg-white border" id="swapMatchStatus">
                        Select serials from both batches to compare totals.
                    </div>

                    <input type="text" name="remarks" class="form-control form-control-sm mb-3" placeholder="Optional swap reason...">

                    <button type="submit" class="btn btn-warning w-100 py-2 fw-semibold" id="swapSubmitBtn" disabled>
                        <i class="feather-repeat me-1"></i>Swap Selected Serials
                    </button>
                </form>
            </x-ui.card>
        @endif
    </div>
</div>

{{-- Serial Batch History Modal --}}
<x-ui.modal id="serialHistoryModal" title="Serial Batch Movement History" centered="true" size="xl" :showFooter="true">
    <div class="mb-2 fw-bold font-monospace text-primary" id="serialHistoryTitle"></div>
    <div class="table-responsive">
        <table class="table table-sm table-bordered fs-12 mb-0 align-middle">
            <thead class="table-light">
                <tr>
                    <th class="text-nowrap">When</th>
                    <th class="text-nowrap">Reason</th>
                    <th class="text-nowrap">From Batch</th>
                    <th class="text-nowrap">To Batch</th>
                    <th class="text-end text-nowrap">Qty</th>
                    <th class="text-nowrap">By</th>
                    <th>Remarks</th>
                </tr>
            </thead>
            <tbody id="serialHistoryTbody"></tbody>
        </table>
    </div>
    <x-slot:footer>
        <button type="button" class="btn btn-light-brand" data-bs-dismiss="modal">Close</button>
    </x-slot:footer>
</x-ui.modal>

<script>
    window.__swapSerialsByBatch = @json($swapSerialsByBatch);
    window.__swapPicked = { A: [], B: [] };
    window.__flexTarget = {{ $opTargetQty }};

    function addFlexSizeRow() {
        const wrap = document.getElementById('flexSizeRows');
        const idx = wrap.children.length + 1;
        const div = document.createElement('div');
        div.className = 'input-group input-group-sm mb-2';
        div.innerHTML = `<span class="input-group-text">Serial #${idx}</span>
            <input type="number" step="0.0001" min="0.0001" name="sizes[]" class="form-control flex-size-input" oninput="updateFlexSizeSum()" required>
            <button type="button" class="btn btn-outline-danger" onclick="this.closest('.input-group').remove(); updateFlexSizeSum();"><i class="feather-x"></i></button>`;
        wrap.appendChild(div);
        updateFlexSizeSum();
    }

    function updateFlexSizeSum() {
        const sum = Array.from(document.querySelectorAll('.flex-size-input')).reduce((a, el) => a + (parseFloat(el.value) || 0), 0);
        const ok = Math.abs(sum - window.__flexTarget) <= 0.0001;
        const lbl = document.getElementById('flexSizeSumLabel');
        if (lbl) lbl.innerHTML = `Total: <strong class="${ok ? 'text-success' : 'text-danger'}">${sum.toFixed(4)} / ${Number(window.__flexTarget).toFixed(4)}</strong>`;
    }

    function onSwapBatchChange(side) {
        window.__swapPicked[side] = [];
        const batchId = $(`#swapBatch${side}`).val();
        const $picker = $(`#swapPicker${side}`);
        if ($picker.hasClass('select2-hidden-accessible')) $picker.select2('destroy');
        $picker.empty().append(new Option(`-- Pick Serial from ${side} --`, '', true, false));
        (window.__swapSerialsByBatch[batchId] || []).forEach(s => {
            $picker.append(new Option(`${s.number} (${s.qty} · ${s.status})`, s.id, false, false));
        });
        if (typeof $.fn.select2 === 'function') {
            $picker.select2({ theme: 'bootstrap-5', width: '100%', placeholder: `-- Pick Serial from ${side} --`, allowClear: false });
        }
        renderSwapSide(side);
    }

    function addSwapSerial(side) {
        const id = parseInt($(`#swapPicker${side}`).val(), 10);
        if (!id || window.__swapPicked[side].includes(id)) return;
        window.__swapPicked[side].push(id);
        renderSwapSide(side);
    }

    function removeSwapSerial(side, id) {
        window.__swapPicked[side] = window.__swapPicked[side].filter(x => x !== id);
        renderSwapSide(side);
    }

    function renderSwapSide(side) {
        const batchId = $(`#swapBatch${side}`).val();
        const all = window.__swapSerialsByBatch[batchId] || [];
        const picked = window.__swapPicked[side];
        const $chips = $(`#swapChips${side}`).empty();
        const $hidden = $(`#swapHidden${side}`).empty();
        const fieldName = side === 'A' ? 'serial_ids_a[]' : 'serial_ids_b[]';

        picked.forEach(id => {
            const s = all.find(x => x.id === id);
            if (!s) return;
            $chips.append(
                $('<span>', { class: 'badge bg-white text-dark border d-inline-flex align-items-center gap-1 px-2 py-1 fs-11 font-monospace' })
                    .append($('<span>').text(`${s.number} (${s.qty} · ${s.status})`))
                    .append($('<button>', { type: 'button', class: 'btn-close btn-close-sm ms-1', style: 'width:0.45rem;height:0.45rem;' }).on('click', () => removeSwapSerial(side, id)))
            );
            $hidden.append($('<input>', { type: 'hidden', name: fieldName, value: id }));
        });
        updateSwapMatchStatus();
    }

    function updateSwapMatchStatus() {
        const sumSide = (side) => {
            const all = window.__swapSerialsByBatch[$(`#swapBatch${side}`).val()] || [];
            const ids = window.__swapPicked[side];
            const picked = all.filter(x => ids.includes(x.id));
            const total = picked.reduce((a, x) => a + x.qty, 0);
            const statuses = {};
            picked.forEach(x => { statuses[x.status] = (statuses[x.status] || 0) + x.qty; });
            return { total, statuses, count: picked.length };
        };
        const a = sumSide('A');
        const b = sumSide('B');
        const sameBatch = $('#swapBatchA').val() && $('#swapBatchA').val() === $('#swapBatchB').val();
        const qtyOk = a.count > 0 && b.count > 0 && Math.abs(a.total - b.total) <= 0.0001;
        const allSt = Array.from(new Set([...Object.keys(a.statuses), ...Object.keys(b.statuses)]));
        const statusesDiffer = !allSt.every(st => Math.abs((a.statuses[st] || 0) - (b.statuses[st] || 0)) <= 0.0001);
        const ok = !sameBatch && qtyOk;

        $('#swapSubmitBtn').prop('disabled', !ok);
        const $lbl = $('#swapMatchStatus');
        if (sameBatch) {
            $lbl.html('<span class="text-danger">Batch A and Batch B must be different.</span>');
        } else if (a.count === 0 || b.count === 0) {
            $lbl.html('<span class="text-muted">Select at least 1 serial from each batch.</span>');
        } else if (ok) {
            const note = statusesDiffer ? ' <span class="text-muted fw-normal">· counts will auto-adjust</span>' : '';
            $lbl.html(`<span class="text-success fw-bold">Match: A=${a.total.toFixed(2)} ↔ B=${b.total.toFixed(2)} ✓</span>${note}`);
        } else {
            $lbl.html(`<span class="text-danger fw-bold">Mismatch: A=${a.total.toFixed(2)} vs B=${b.total.toFixed(2)} (total qty must match)</span>`);
        }
    }

    function showSerialHistoryModal(serialNumber, rows) {
        document.getElementById('serialHistoryTitle').innerText = serialNumber;
        const tbody = document.getElementById('serialHistoryTbody');
        tbody.innerHTML = (rows || []).map(r => `
            <tr>
                <td class="font-monospace">${r.at}</td>
                <td><span class="badge bg-soft-info text-info">${r.reason}</span></td>
                <td class="font-monospace">${r.from}</td>
                <td class="font-monospace">${r.to}</td>
                <td class="text-end font-monospace">${r.qty}</td>
                <td>${r.by}</td>
                <td>${r.remarks}</td>
            </tr>`).join('');
        new bootstrap.Modal(document.getElementById('serialHistoryModal')).show();
    }

    document.addEventListener('DOMContentLoaded', () => {
        if (typeof updateFlexSizeSum === 'function') updateFlexSizeSum();
    });
</script>
