@php
    /**
     * Shared Option 4 Unified Source Picker (3-tab layout).
     *
     * Uniform UOM input: user always enters quantity in the product's canonical UOM
     * (e.g. Mtr, Kg, Pcs). For linear/sheet/count remnants, pieces are auto-calculated
     * and validated to be a whole-piece multiple.
     *
     * Expected vars:
     *   $pickerId       (string)  Unique DOM id suffix, e.g. "mr-issue-12"
     *   $remnants       (Collection<InventoryRemnant>) Available remnants for this product
     *   $uomCode        (string)  Product canonical UOM code
     *   $totalQtyTarget (string)  DOM id of hidden/main parent qty input (name="quantity" or "quantity_reserve")
     *   $maxTotal       (float)   Max total allowed (remaining to reserve/issue)
     *   $actionLabel    (string)  Optional label ("Issue" or "Reserve")
     *   $showFullInput  (bool)    Whether to render the Full Stock qty input inside this component (default: true)
     */
    $actionLabel = $actionLabel ?? 'Issue';
    $showFullInput = $showFullInput ?? true;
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
            'label'         => "{$r->remnant_code} — {$dimLabel} (" . rtrim(rtrim(number_format($availQty, 4, '.', ''), '0'), '.') . " {$uomCode})",
        ];
    })->values();
@endphp

@if($remnantItems->isNotEmpty())
<div class="remnant-source-picker mb-3"
     id="rsp-{{ $pickerId }}"
     data-remnants='@json($remnantItems)'
     data-uom="{{ $uomCode }}"
     data-max-total="{{ (float) ($maxTotal ?? 0) }}"
     data-target-input="{{ $totalQtyTarget ?? '' }}"
     data-show-full="{{ $showFullInput ? '1' : '0' }}">

    {{-- 3-Tab Header --}}
    <ul class="nav nav-pills nav-fill gap-2 mb-2" role="tablist">
        <li class="nav-item" role="presentation">
            <input type="radio" class="btn-check" name="source_mode" id="sm-full-{{ $pickerId }}" value="full" checked onchange="rspSetMode('{{ $pickerId }}', 'full')">
            <label class="nav-link border py-2 px-3 fs-12 fw-semibold cursor-pointer active rsp-tab-full" for="sm-full-{{ $pickerId }}" style="cursor:pointer;">
                <i class="feather-package me-1"></i>Full Stock Only
            </label>
        </li>
        <li class="nav-item" role="presentation">
            <input type="radio" class="btn-check" name="source_mode" id="sm-rem-{{ $pickerId }}" value="remnants" onchange="rspSetMode('{{ $pickerId }}', 'remnants')">
            <label class="nav-link border py-2 px-3 fs-12 fw-semibold cursor-pointer rsp-tab-remnants" for="sm-rem-{{ $pickerId }}" style="cursor:pointer;">
                <i class="feather-scissors me-1"></i>Remnants Only
                <span class="badge bg-soft-info text-info ms-1 fs-10">{{ $remnantItems->count() }}</span>
            </label>
        </li>
        <li class="nav-item" role="presentation">
            <input type="radio" class="btn-check" name="source_mode" id="sm-both-{{ $pickerId }}" value="both" onchange="rspSetMode('{{ $pickerId }}', 'both')">
            <label class="nav-link border py-2 px-3 fs-12 fw-semibold cursor-pointer rsp-tab-both" for="sm-both-{{ $pickerId }}" style="cursor:pointer;">
                <i class="feather-layers me-1"></i>Full Stock + Remnants
            </label>
        </li>
    </ul>

    {{-- Active Tab Panel --}}
    <div class="border rounded-3 bg-light p-3 d-flex flex-column gap-3">
        {{-- Full Stock Section (shown on Full Stock Only & Both) --}}
        @if($showFullInput)
            <div class="rsp-full-box">
                <div class="d-flex align-items-center justify-content-between mb-1">
                    <label class="form-label fs-11 fw-bold text-uppercase text-muted mb-0">From Main / Full Stock</label>
                    <small class="text-muted fs-11">Max: <strong class="text-dark rsp-full-max">{{ rtrim(rtrim(number_format((float)($maxTotal ?? 0), 4, '.', ''), '0'), '.') ?: '0' }}</strong> {{ $uomCode }}</small>
                </div>
                <div class="input-group input-group-sm">
                    <input type="number" step="0.0001" min="0" class="form-control font-monospace rsp-full-qty" value="0" oninput="rspRecalc('{{ $pickerId }}')" placeholder="Enter {{ $uomCode }}">
                    <span class="input-group-text fs-11 text-nowrap">{{ $uomCode }}</span>
                </div>
            </div>
        @endif

        {{-- Remnants Section (shown on Remnants Only & Both) --}}
        <div class="rsp-remnants-box d-none">
            <div class="d-flex align-items-center justify-content-between gap-2 mb-2">
                <div>
                    <span class="fs-11 fw-bold text-uppercase text-muted d-block">From Remnants</span>
                    <small class="text-muted fs-11">Enter quantity in <strong>{{ $uomCode }}</strong> — pieces are auto-calculated &amp; validated.</small>
                </div>
                <button type="button" class="btn btn-sm btn-outline-primary py-1 px-2 fs-11 fw-semibold text-nowrap" onclick="rspAddRow('{{ $pickerId }}')">
                    <i class="feather-plus me-1"></i>Add Row
                </button>
            </div>
            <div class="rsp-rows d-flex flex-column gap-2"></div>
        </div>

        {{-- Read-only Total Summary Bar --}}
        <div class="bg-white border rounded-2 px-3 py-2 d-flex align-items-center justify-content-between flex-wrap gap-2 fs-12">
            <div class="d-flex align-items-center gap-3 text-muted">
                <span>Main Stock: <strong class="font-monospace text-dark rsp-sum-full">0</strong> {{ $uomCode }}</span>
                <span>Remnants: <strong class="font-monospace text-info rsp-sum-rem">0</strong> {{ $uomCode }}</span>
            </div>
            <div class="fw-bold text-dark">
                Total to {{ $actionLabel }}:
                <span class="font-monospace text-primary fs-13 rsp-sum-total">0</span>
                <span class="text-muted fw-normal">{{ $uomCode }}</span>
            </div>
        </div>
        <div class="rsp-error text-danger fs-11 fw-semibold d-none"></div>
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
        const list = JSON.parse(wrap.dataset.remnants || '[]');
        window.rspState[id] = window.rspState[id] || { mode: 'full', rows: [] };
        window.rspState[id].mode = mode;

        // Highlight active tab
        const map = { full: '.rsp-tab-full', remnants: '.rsp-tab-remnants', both: '.rsp-tab-both' };
        Object.keys(map).forEach(k => {
            const lbl = wrap.querySelector(map[k]);
            if (!lbl) return;
            lbl.classList.toggle('active', k === mode);
            lbl.classList.toggle('bg-primary', k === mode);
            lbl.classList.toggle('text-white', k === mode);
        });

        const fullBox = wrap.querySelector('.rsp-full-box');
        const remBox = wrap.querySelector('.rsp-remnants-box');
        if (fullBox) fullBox.classList.toggle('d-none', mode === 'remnants');
        if (remBox) remBox.classList.toggle('d-none', mode === 'full');

        if (mode === 'full') {
            window.rspState[id].rows = [];
            wrap.querySelector('.rsp-rows').innerHTML = '';
        } else if (window.rspState[id].rows.length === 0 && list.length > 0) {
            const first = list[0];
            window.rspState[id].rows.push({
                remnant_id: first.id,
                quantity: first.is_piece ? first.qty_per_piece : first.avail_qty,
                pieces: first.is_piece ? 1 : 0,
            });
            rspRender(id);
        } else if (mode !== 'full') {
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
            quantity: pick.is_piece ? pick.qty_per_piece : 0,
            pieces: pick.is_piece ? 1 : 0,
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
            quantity: item.is_piece ? item.qty_per_piece : item.avail_qty,
            pieces: item.is_piece ? 1 : 0,
        };
        rspRender(id);
        rspRecalc(id);
    }

    function rspChangeQty(id, idx, val) {
        const wrap = rspGetWrap(id);
        const list = JSON.parse(wrap.dataset.remnants || '[]');
        const row = window.rspState[id].rows[idx];
        const item = list.find(x => Number(x.id) === Number(row.remnant_id));
        if (!item) return;
        const qty = Math.max(0, Number(val) || 0);
        row.quantity = qty;

        const badge = wrap.querySelector('.rsp-pc-' + idx);
        const hidPc = wrap.querySelector('.rsp-hidpc-' + idx);
        if (item.is_piece && item.qty_per_piece > 0) {
            const calcPcs = qty / item.qty_per_piece;
            const rounded = Math.round(calcPcs);
            const validWhole = qty > 0 && rounded >= 1 && Math.abs(calcPcs - rounded) <= 0.01;
            row.pieces = validWhole ? rounded : 0;
            if (hidPc) hidPc.value = row.pieces;
            if (badge) {
                if (qty <= 0) {
                    badge.className = 'badge bg-light text-muted font-monospace fs-11 text-nowrap rsp-pc-' + idx;
                    badge.textContent = '0 pcs';
                } else if (validWhole) {
                    badge.className = 'badge bg-soft-success text-success font-monospace fs-11 text-nowrap rsp-pc-' + idx;
                    badge.textContent = '= ' + rounded + ' pc' + (rounded === 1 ? '' : 's');
                } else {
                    badge.className = 'badge bg-soft-danger text-danger font-monospace fs-11 text-nowrap rsp-pc-' + idx;
                    badge.textContent = 'step ' + rspFmt(item.qty_per_piece);
                }
            }
        }
        rspRecalc(id);
    }

    function rspRender(id) {
        const wrap = rspGetWrap(id);
        const list = JSON.parse(wrap.dataset.remnants || '[]');
        const uom = wrap.dataset.uom || '';
        const container = wrap.querySelector('.rsp-rows');
        const rows = window.rspState[id].rows || [];

        if (!rows.length) {
            container.innerHTML = '<div class="text-muted fs-11 fst-italic py-1">No remnant rows added. Click "+ Add Row" above.</div>';
            return;
        }

        container.innerHTML = rows.map((row, idx) => {
            const item = list.find(x => Number(x.id) === Number(row.remnant_id)) || list[0];
            const opts = list.map(r => `<option value="${r.id}" ${Number(r.id) === Number(row.remnant_id) ? 'selected' : ''}>${r.label}</option>`).join('');
            const stepAttr = item.is_piece && item.qty_per_piece > 0 ? rspFmt(item.qty_per_piece) : '0.0001';
            const pcBadge = item.is_piece
                ? `<span class="badge bg-soft-success text-success font-monospace fs-11 text-nowrap rsp-pc-${idx}" style="min-width: 72px; text-align: center;">= ${row.pieces} pc${row.pieces === 1 ? '' : 's'}</span>
                   <input type="hidden" class="rsp-hidpc-${idx}" name="remnant_rows[${idx}][pieces]" value="${row.pieces}">`
                : '';

            return `<div class="d-flex align-items-center gap-2">
                <select name="remnant_rows[${idx}][remnant_id]" class="form-select form-select-sm fs-12 flex-grow-1" style="min-width: 0;" onchange="rspChangeRemnant('${id}', ${idx}, this.value)">${opts}</select>
                <div class="input-group input-group-sm flex-nowrap" style="width: 145px; flex-shrink: 0;">
                    <input type="number" step="${stepAttr}" min="0.0001" max="${item.avail_qty}" name="remnant_rows[${idx}][quantity]" value="${row.quantity}" class="form-control text-end font-monospace" oninput="rspChangeQty('${id}', ${idx}, this.value)" required>
                    <span class="input-group-text fs-11 text-nowrap">${uom}</span>
                </div>
                ${pcBadge}
                <button type="button" class="btn btn-sm btn-outline-danger flex-shrink-0 d-flex align-items-center justify-content-center p-0" style="width: 30px; height: 30px;" onclick="rspRemoveRow('${id}', ${idx})" title="Remove row">
                    <i class="feather-x"></i>
                </button>
            </div>`;
        }).join('');
    }

    function rspRecalc(id) {
        const wrap = rspGetWrap(id);
        const list = JSON.parse(wrap.dataset.remnants || '[]');
        const state = window.rspState[id] || { mode: 'full', rows: [] };
        const uom = wrap.dataset.uom || '';
        const errEl = wrap.querySelector('.rsp-error');

        let fullQty = 0;
        const fullInput = wrap.querySelector('.rsp-full-qty');
        if (fullInput && state.mode !== 'remnants') {
            fullQty = Math.max(0, Number(fullInput.value) || 0);
        }

        let remQty = 0;
        let errMsg = '';
        const perRem = {};
        if (state.mode !== 'full') {
            state.rows.forEach(r => {
                const q = Number(r.quantity) || 0;
                remQty += q;
                const k = Number(r.remnant_id);
                perRem[k] = (perRem[k] || 0) + q;
                const item = list.find(x => Number(x.id) === k);
                if (item && item.is_piece && item.qty_per_piece > 0 && q > 0) {
                    const calcPcs = q / item.qty_per_piece;
                    if (Math.abs(calcPcs - Math.round(calcPcs)) > 0.01) {
                        errMsg = item.code + ' must be a multiple of ' + rspFmt(item.qty_per_piece) + ' ' + uom + ' (1 pc).';
                    }
                }
            });
            Object.keys(perRem).forEach(k => {
                const item = list.find(x => Number(x.id) === Number(k));
                if (item && perRem[k] > item.avail_qty + 0.0001) {
                    errMsg = item.code + ' exceeds available (' + rspFmt(item.avail_qty) + ' ' + uom + ').';
                }
            });
        }

        const total = Math.round((fullQty + remQty) * 10000) / 10000;
        const maxTotal = Number(wrap.dataset.maxTotal || 0);
        if (!errMsg && maxTotal > 0 && total > maxTotal + 0.0001) {
            errMsg = 'Total (' + rspFmt(total) + ') exceeds max allowed (' + rspFmt(maxTotal) + ' ' + uom + ').';
        }

        wrap.querySelector('.rsp-sum-full').textContent = rspFmt(fullQty);
        wrap.querySelector('.rsp-sum-rem').textContent = rspFmt(remQty);
        wrap.querySelector('.rsp-sum-total').textContent = rspFmt(total);

        if (errMsg) {
            errEl.textContent = errMsg;
            errEl.classList.remove('d-none');
        } else {
            errEl.classList.add('d-none');
        }

        const targetId = wrap.dataset.targetInput;
        if (targetId) {
            const target = document.getElementById(targetId);
            if (target) target.value = rspFmt(total);
        }
    }
</script>
@endpush
@endonce
@endif
