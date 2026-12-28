@php
    /**
     * Shared Option 4 Unified Source Picker (Full Stock / Remnants Only / Both).
     * Whole-piece rule: linear, sheet, and count remnants must be picked in integer pieces.
     *
     * Expected vars:
     *   $pickerId       (string)  Unique DOM id suffix, e.g. "mr-reserve-12"
     *   $remnants       (Collection<InventoryRemnant>) Available remnants for this product
     *   $uomCode        (string)  Product canonical UOM code
     *   $fullQtyName    (string)  Optional input name for full stock qty (default: 'full_quantity')
     *   $totalQtyTarget (string)  Optional DOM id of parent qty input to auto-sync
     *   $maxTotal       (float)   Max total allowed (remaining to reserve/issue)
     */
    $remnantItems = ($remnants ?? collect())->map(function ($r) use ($uomCode) {
        $isPieceBased = in_array($r->measurement_type, ['linear', 'sheet', 'count'], true);
        $totalPieces = max(1, (int) ($r->pieces ?? 1));
        $availQty = max(0.0, (float) $r->available_quantity);
        $initQty = max(0.0001, (float) ($r->initial_quantity ?: $r->current_quantity ?: 1));
        $qtyPerPiece = $isPieceBased ? ($initQty / $totalPieces) : 0.0;
        $availPieces = $isPieceBased
            ? ($qtyPerPiece > 0 ? (int) floor(($availQty + 0.0001) / $qtyPerPiece) : 0)
            : 0;
        if ($isPieceBased && $availPieces < 1 && $availQty > 0) {
            $availPieces = 1;
            $qtyPerPiece = $availQty;
        }
        $dimLabel = match ($r->measurement_type) {
            'linear' => rtrim(rtrim(number_format((float)$r->current_length, 2, '.', ''), '0'), '.') . ' ' . ($r->dimension_unit ?? 'mm') . ' × ' . $availPieces . ' pc' . ($availPieces === 1 ? '' : 's'),
            'sheet'  => rtrim(rtrim(number_format((float)$r->current_length, 2, '.', ''), '0'), '.') . '×' . rtrim(rtrim(number_format((float)$r->current_width, 2, '.', ''), '0'), '.') . ' ' . ($r->dimension_unit ?? 'mm') . ' (' . $availPieces . ' pc' . ($availPieces === 1 ? '' : 's') . ')',
            'weight' => rtrim(rtrim(number_format($availQty, 4, '.', ''), '0'), '.') . ' ' . $uomCode,
            default  => $availPieces . ' pc' . ($availPieces === 1 ? '' : 's'),
        };
        return [
            'id'            => (int) $r->id,
            'code'          => $r->remnant_code,
            'type'          => $r->measurement_type,
            'is_piece'      => $isPieceBased,
            'avail_qty'     => round($availQty, 4),
            'avail_pieces'  => $availPieces,
            'qty_per_piece' => round($qtyPerPiece, 4),
            'label'         => "{$r->remnant_code} — {$dimLabel} (Avail: " . rtrim(rtrim(number_format($availQty, 4, '.', ''), '0'), '.') . " {$uomCode})",
        ];
    })->values();
@endphp

@if($remnantItems->isNotEmpty())
<div class="border rounded p-2.5 bg-light mb-3 remnant-source-picker"
     id="rsp-{{ $pickerId }}"
     data-remnants='@json($remnantItems)'
     data-uom="{{ $uomCode }}"
     data-max-total="{{ (float) ($maxTotal ?? 0) }}"
     data-target-input="{{ $totalQtyTarget ?? '' }}">
    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
        <span class="fs-11 fw-bold text-uppercase text-muted">Source (Remnants Available)</span>
        <div class="btn-group btn-group-sm" role="group">
            <input type="radio" class="btn-check" name="source_mode" id="sm-full-{{ $pickerId }}" value="full" checked onchange="rspSetMode('{{ $pickerId }}', 'full')">
            <label class="btn btn-outline-secondary fs-11 py-0.5 px-2" for="sm-full-{{ $pickerId }}">Full Stock</label>

            <input type="radio" class="btn-check" name="source_mode" id="sm-rem-{{ $pickerId }}" value="remnants" onchange="rspSetMode('{{ $pickerId }}', 'remnants')">
            <label class="btn btn-outline-info fs-11 py-0.5 px-2" for="sm-rem-{{ $pickerId }}">Remnants Only</label>

            <input type="radio" class="btn-check" name="source_mode" id="sm-both-{{ $pickerId }}" value="both" onchange="rspSetMode('{{ $pickerId }}', 'both')">
            <label class="btn btn-outline-primary fs-11 py-0.5 px-2" for="sm-both-{{ $pickerId }}">Both</label>
        </div>
    </div>

    <div class="rsp-remnants-box d-none">
        <div class="d-flex align-items-center justify-content-between mb-1.5">
            <small class="text-muted fs-11">Linear/sheet/count remnants must be taken in <strong>whole pieces</strong>.</small>
            <button type="button" class="btn btn-sm btn-soft-info py-0 px-2 fs-11" onclick="rspAddRow('{{ $pickerId }}')">+ Add Remnant</button>
        </div>
        <div class="rsp-rows d-flex flex-column gap-1.5"></div>
        <div class="rsp-summary fs-11 mt-2 pt-1.5 border-top d-flex justify-content-between text-dark">
            <span>Remnants Total: <strong class="font-monospace rsp-rem-total">0</strong> {{ $uomCode }}</span>
            <span class="rsp-error text-danger fw-semibold d-none"></span>
        </div>
    </div>
</div>

@once
@push('scripts')
<script>
    window.rspState = window.rspState || {};

    function rspFmt(n) {
        const r = Math.round((Number(n) || 0) * 10000) / 10000;
        return Number.isInteger(r) ? String(r) : String(r);
    }

    function rspGetWrap(id) {
        return document.getElementById('rsp-' + id);
    }

    function rspSetMode(id, mode) {
        const wrap = rspGetWrap(id);
        if (!wrap) return;
        const box = wrap.querySelector('.rsp-remnants-box');
        const list = JSON.parse(wrap.dataset.remnants || '[]');
        window.rspState[id] = window.rspState[id] || { mode: 'full', rows: [] };
        window.rspState[id].mode = mode;

        if (mode === 'full') {
            box.classList.add('d-none');
            window.rspState[id].rows = [];
            wrap.querySelector('.rsp-rows').innerHTML = '';
        } else {
            box.classList.remove('d-none');
            if (window.rspState[id].rows.length === 0 && list.length > 0) {
                const first = list[0];
                window.rspState[id].rows.push({
                    remnant_id: first.id,
                    pieces: first.is_piece ? 1 : 0,
                    quantity: first.is_piece ? first.qty_per_piece : first.avail_qty,
                });
            }
            rspRender(id);
        }
        rspRecalc(id);
    }

    function rspAddRow(id) {
        const wrap = rspGetWrap(id);
        const list = JSON.parse(wrap.dataset.remnants || '[]');
        if (!list.length) return;
        window.rspState[id] = window.rspState[id] || { mode: 'remnants', rows: [] };
        const used = window.rspState[id].rows.map(r => Number(r.remnant_id));
        const pick = list.find(x => !used.includes(x.id)) || list[0];
        window.rspState[id].rows.push({
            remnant_id: pick.id,
            pieces: pick.is_piece ? 1 : 0,
            quantity: pick.is_piece ? pick.qty_per_piece : 0,
        });
        rspRender(id);
        rspRecalc(id);
    }

    function rspRemoveRow(id, idx) {
        window.rspState[id].rows.splice(idx, 1);
        rspRender(id);
        rspRecalc(id);
    }

    function rspChangeRemnant(id, idx, remId) {
        const wrap = rspGetWrap(id);
        const list = JSON.parse(wrap.dataset.remnants || '[]');
        const item = list.find(x => Number(x.id) === Number(remId));
        if (!item) return;
        window.rspState[id].rows[idx] = {
            remnant_id: item.id,
            pieces: item.is_piece ? 1 : 0,
            quantity: item.is_piece ? item.qty_per_piece : item.avail_qty,
        };
        rspRender(id);
        rspRecalc(id);
    }

    function rspChangeAmt(id, idx, val) {
        const wrap = rspGetWrap(id);
        const list = JSON.parse(wrap.dataset.remnants || '[]');
        const row = window.rspState[id].rows[idx];
        const item = list.find(x => Number(x.id) === Number(row.remnant_id));
        if (!item) return;
        if (item.is_piece) {
            const pcs = Math.max(0, Math.floor(Number(val) || 0));
            row.pieces = pcs;
            row.quantity = Math.round(pcs * item.qty_per_piece * 10000) / 10000;
        } else {
            row.quantity = Math.max(0, Number(val) || 0);
        }
        rspRecalc(id);
    }

    function rspRender(id) {
        const wrap = rspGetWrap(id);
        const list = JSON.parse(wrap.dataset.remnants || '[]');
        const uom = wrap.dataset.uom || '';
        const container = wrap.querySelector('.rsp-rows');
        const rows = window.rspState[id].rows || [];

        container.innerHTML = rows.map((row, idx) => {
            const item = list.find(x => Number(x.id) === Number(row.remnant_id)) || list[0];
            const opts = list.map(r => `<option value="${r.id}" ${Number(r.id) === Number(row.remnant_id) ? 'selected' : ''}>${r.label}</option>`).join('');
            const qtyField = item.is_piece
                ? `<div class="input-group input-group-sm">
                       <input type="number" step="1" min="1" max="${item.avail_pieces}" name="remnant_rows[${idx}][pieces]" value="${row.pieces}" class="form-control text-end font-monospace" oninput="rspChangeAmt('${id}', ${idx}, this.value)" required>
                       <span class="input-group-text fs-11">pc(s)</span>
                   </div>
                   <input type="hidden" name="remnant_rows[${idx}][quantity]" value="${row.quantity}">`
                : `<div class="input-group input-group-sm">
                       <input type="number" step="0.0001" min="0.0001" max="${item.avail_qty}" name="remnant_rows[${idx}][quantity]" value="${row.quantity}" class="form-control text-end font-monospace" oninput="rspChangeAmt('${id}', ${idx}, this.value)" required>
                       <span class="input-group-text fs-11">${uom}</span>
                   </div>`;

            return `<div class="row g-1 align-items-center">
                <div class="col-7">
                    <select name="remnant_rows[${idx}][remnant_id]" class="form-select form-select-sm fs-11" onchange="rspChangeRemnant('${id}', ${idx}, this.value)">${opts}</select>
                </div>
                <div class="col-4">${qtyField}</div>
                <div class="col-1 text-end">
                    <button type="button" class="btn btn-sm btn-soft-danger py-0 px-1.5" onclick="rspRemoveRow('${id}', ${idx})">&times;</button>
                </div>
            </div>`;
        }).join('');
    }

    function rspRecalc(id) {
        const wrap = rspGetWrap(id);
        const list = JSON.parse(wrap.dataset.remnants || '[]');
        const state = window.rspState[id] || { mode: 'full', rows: [] };
        const errEl = wrap.querySelector('.rsp-error');
        const totEl = wrap.querySelector('.rsp-rem-total');

        let totalRem = 0;
        let errMsg = '';
        const perRem = {};
        state.rows.forEach(r => {
            totalRem += Number(r.quantity) || 0;
            const k = Number(r.remnant_id);
            perRem[k] = (perRem[k] || 0) + (Number(r.quantity) || 0);
        });
        Object.keys(perRem).forEach(k => {
            const item = list.find(x => Number(x.id) === Number(k));
            if (item && perRem[k] > item.avail_qty + 0.0001) {
                errMsg = item.code + ' exceeds available qty (' + rspFmt(item.avail_qty) + ')';
            }
        });

        totEl.textContent = rspFmt(totalRem);
        if (errMsg) {
            errEl.textContent = errMsg;
            errEl.classList.remove('d-none');
        } else {
            errEl.classList.add('d-none');
        }

        // Sync parent quantity input when in remnants-only mode
        const targetId = wrap.dataset.targetInput;
        if (targetId && state.mode === 'remnants') {
            const target = document.getElementById(targetId);
            if (target) target.value = rspFmt(totalRem);
        }
    }
</script>
@endpush
@endonce
@endif
