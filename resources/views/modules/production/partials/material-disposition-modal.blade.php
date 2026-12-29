@php
    /*
     * QU-01 (user 2026-12-01, docs/quality_management_audit_2026-12-01.md): the MES material box is simple.
     *  - Off-cut and Unused: everything known is filled by the system (measurement type from the product, warehouse
     *    = where the material was issued from, the operation's own lines); the operator picks the material and types the amount.
     *  - Scrap: all input materials on this operation (even if BOM scrap % is 0%). BOM scrap % is shown as an estimate/reference;
     *    actual scrap is capped only by remaining disposable balance (remaining_qty).
     *  - For rework operations without their own routing_operation_id, pass $parentOp so Scrap/Offcut pull the parent op's BOM materials.
     */
    $modalId = $modalId ?? ('materialDispositionModal' . ($op->id ?? ''));
    $order = $order ?? $op->order ?? $op->productionOrder;
    $materialSourceOp = $parentOp ?? (($op instanceof \App\Domains\Production\Models\ProductionOrderOperation && $op->isRework() && !$op->routing_operation_id && $op->reworkOrder?->operation) ? $op->reworkOrder->operation : $op);
    // materials USED by the operation (the user: "being used in that operation, not produced") — the operation's own output is left out
    $scrappableMats = ($materialSourceOp->scrappable_materials ?? collect())
        ->reject(fn ($m) => in_array($m['type_label'] ?? '', ['Operation Output Component', 'Finished Product Assembly'], true))
        ->values();
    $reservations = $order
        ? ($order->relationLoaded('reservations') ? $order->reservations : $order->reservations()->with(['product.uom', 'uom', 'warehouse'])->get())
        : collect();
    $reworkIssuedMap = $order
        ? \App\Domains\Production\Models\ProductionOrderIssue::where('tenant_id', $order->tenant_id)
            ->where('production_order_id', $order->id)
            ->whereNotNull('rework_order_id')
            ->groupBy('product_id')
            ->selectRaw('product_id, SUM(quantity_issued) as total_qty')
            ->pluck('total_qty', 'product_id')
        : collect();
    $modalTitle = '<i class="feather-package text-primary me-2"></i>Material Disposition — <span class="fs-12 text-muted fw-normal">Order: <strong>' . e($order->order_number ?? 'N/A') . '</strong> | Operation: <strong>' . e($op->name ?? ('Op #' . ($op->sequence ?? 1))) . '</strong></span>';

    $fmtQ = static fn ($v) => rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.');

    // Scrap: all input materials on this operation (even when BOM scrap % is 0%)
    $opMatSvc = app(\App\Domains\Production\Services\OperationMaterialService::class);
    $scrapAllow = $materialSourceOp instanceof \App\Domains\Production\Models\ProductionOrderOperation ? $opMatSvc->scrapAllowance($materialSourceOp) : [];
    $scrapMats = $scrappableMats->map(function ($m) use ($scrapAllow, $opMatSvc, $op, $order, $fmtQ) {
        $pid = (int) $m['id'];
        $a = $scrapAllow[$pid] ?? null;
        $logged = $op instanceof \App\Domains\Production\Models\ProductionOrderOperation ? $opMatSvc->scrapLogged($op, $pid) : 0.0;
        $issued = (float) ($m['issued_qty'] ?? 0);
        $consumed = (float) ($m['consumed_qty'] ?? 0);
        $rem = (float) ($m['remaining_qty'] ?? 0);
        $alreadyFcScrap = $order ? (float) \App\Domains\Production\Models\ProductionOrderScrap::where('tenant_id', $order->tenant_id)->where('production_order_id', $order->id)->where('product_id', $pid)->where('source_mode', 'from_consumed')->sum('quantity') : 0.0;
        $alreadyFcRem = $order ? (float) \App\Domains\Inventory\Models\InventoryRemnant::where('tenant_id', $order->tenant_id)->where('source_production_order_id', $order->id)->where('product_id', $pid)->where('source_mode', 'from_consumed')->sum('initial_quantity') : 0.0;
        $consumedAvail = max(0.0, round(min($issued, $consumed) - $alreadyFcScrap - $alreadyFcRem, 4));
        $uom = $m['uom_code'] ?? '';
        $m['scrap_max'] = $issued > 0 ? $rem : '';
        $m['consumed_avail'] = $issued > 0 ? $consumedAvail : '';
        $est = $a
            ? "BOM est. {$fmtQ($a['scrap_pct'])}% ({$fmtQ($a['allowed'])} {$uom})"
            : "BOM scrap: 0% (estimate)";
        $remTxt = $issued > 0 ? " · Unused pool (max): {$fmtQ($rem)} {$uom}" : '';
        $m['scrap_info_pool'] = "{$est} · {$fmtQ($logged)} logged on this op{$remTxt}";
        $m['scrap_info_consumed'] = "{$est} · {$fmtQ($logged)} logged on this op" . ($issued > 0 ? " · From consumed avail (max): {$fmtQ($consumedAvail)} {$uom}" : '');
        $m['scrap_info'] = $m['scrap_info_consumed'];
        return $m;
    })->values();

    // Unused: the order's lines for this operation's materials (falls back to all order reservations when op has no BOM materials)
    $opProductIds = $scrappableMats->pluck('id')->map(fn ($id) => (int) $id);
    $returnLines = $reservations->filter(fn ($r) => $opProductIds->isEmpty() || $opProductIds->contains((int) $r->product_id))->values();
    // Extra Used: ALL issued order materials (global pool, including materials issued from rework screens)
    $extraLines = $reservations->filter(fn ($r) => (float) $r->quantity_issued > 0)->values();

    $defaultTab = $scrapMats->isEmpty() ? 'offcut' : 'scrap';
    $firstMat = $scrappableMats->first();
    $matSvcDisp = app(\App\Domains\Production\Services\ProductionMaterialService::class);
    $issuedLotsByProd = [];
    if ($order) {
        foreach ($reservations as $rv) {
            $issuedLotsByProd[(int) $rv->product_id] = $matSvcDisp->getIssuedLotBalances((int) $order->tenant_id, (int) $order->id, (int) $rv->product_id);
        }
    }
    $opWipSerialsDisp = \App\Domains\Production\Models\ProductionSerialNumber::where('tenant_id', $order?->tenant_id ?? 0)
        ->where('production_order_id', $order?->id ?? 0)
        ->where('current_operation_id', $op->id)
        ->orderBy('id')->get(['id', 'serial_number']);
@endphp

<x-ui.modal id="{{ $modalId }}" :title="$modalTitle" size="lg" :centered="true" class="text-start">
    {{-- 1. What happened to this material? --}}
    <div class="mb-3">
        <label class="form-label fs-11 fw-bold text-uppercase text-dark mb-1.5">
            <i class="feather-help-circle text-primary me-1"></i>What happened to this material?
        </label>
        <div class="row g-2">
            <div class="col-3">
                <input type="radio" class="btn-check" name="disposition_choice_{{ $modalId }}" id="disp_choice_scrap_{{ $modalId }}" value="scrap" {{ $defaultTab === 'scrap' ? 'checked' : '' }} autocomplete="off" onchange="toggleDispositionTab('{{ $modalId }}', 'scrap')">
                <label class="btn btn-outline-danger w-100 p-2 text-start h-100 d-flex flex-column justify-content-between rounded-3 shadow-2xs" for="disp_choice_scrap_{{ $modalId }}">
                    <div>
                        <div class="d-flex align-items-center mb-1">
                            <i class="feather-trash-2 text-danger me-1 fs-14"></i>
                            <strong class="fs-12 text-danger">SCRAP</strong>
                        </div>
                        <span class="d-block fs-10 text-muted" style="line-height: 1.2;">Actual process scrap.</span>
                    </div>
                </label>
            </div>
            <div class="col-3">
                <input type="radio" class="btn-check" name="disposition_choice_{{ $modalId }}" id="disp_choice_offcut_{{ $modalId }}" value="offcut" {{ $defaultTab === 'offcut' ? 'checked' : '' }} autocomplete="off" onchange="toggleDispositionTab('{{ $modalId }}', 'offcut')">
                <label class="btn btn-outline-info w-100 p-2 text-start h-100 d-flex flex-column justify-content-between rounded-3 shadow-2xs" for="disp_choice_offcut_{{ $modalId }}">
                    <div>
                        <div class="d-flex align-items-center mb-1">
                            <i class="feather-scissors text-info me-1 fs-14"></i>
                            <strong class="fs-12 text-info">OFFCUT</strong>
                        </div>
                        <span class="d-block fs-10 text-muted" style="line-height: 1.2;">Usable leftover.</span>
                    </div>
                </label>
            </div>
            <div class="col-3">
                <input type="radio" class="btn-check" name="disposition_choice_{{ $modalId }}" id="disp_choice_return_{{ $modalId }}" value="return" autocomplete="off" onchange="toggleDispositionTab('{{ $modalId }}', 'return')">
                <label class="btn btn-outline-secondary w-100 p-2 text-start h-100 d-flex flex-column justify-content-between rounded-3 shadow-2xs" for="disp_choice_return_{{ $modalId }}">
                    <div>
                        <div class="d-flex align-items-center mb-1">
                            <i class="feather-corner-up-left text-secondary me-1 fs-14"></i>
                            <strong class="fs-12 text-dark">RETURN</strong>
                        </div>
                        <span class="d-block fs-10 text-muted" style="line-height: 1.2;">Unused to store.</span>
                    </div>
                </label>
            </div>
            <div class="col-3">
                <input type="radio" class="btn-check" name="disposition_choice_{{ $modalId }}" id="disp_choice_extra_{{ $modalId }}" value="extra" autocomplete="off" onchange="toggleDispositionTab('{{ $modalId }}', 'extra')">
                <label class="btn btn-outline-warning w-100 p-2 text-start h-100 d-flex flex-column justify-content-between rounded-3 shadow-2xs" for="disp_choice_extra_{{ $modalId }}">
                    <div>
                        <div class="d-flex align-items-center mb-1">
                            <i class="feather-plus-circle text-warning me-1 fs-14"></i>
                            <strong class="fs-12 text-dark">EXTRA USED</strong>
                        </div>
                        <span class="d-block fs-10 text-muted" style="line-height: 1.2;">Above BOM qty.</span>
                    </div>
                </label>
            </div>
        </div>
    </div>

    {{-- 2. SCRAP: multi-row repeater for all input materials (even when BOM scrap % is 0%) --}}
    <div id="disp_panel_scrap_{{ $modalId }}" class="disp-panel {{ $defaultTab === 'scrap' ? '' : 'd-none' }}">
        @if($scrapMats->isEmpty())
            <div class="alert alert-light border fs-12 mb-0" id="disp_noscrap_{{ $modalId }}">
                <i class="feather-info text-primary me-1"></i>This operation has no input materials.
            </div>
        @else
            <form method="POST" action="{{ route('production.mes.scrap', $op->id) }}" id="disp_form_scrap_{{ $modalId }}">
                @csrf
                <div class="row g-2.5 text-start">
                    <div class="col-12">
                        <div class="d-flex flex-wrap gap-3 p-2 rounded border bg-light-soft fs-11">
                            <span class="fw-bold text-uppercase text-muted fs-10 align-self-center">Source:</span>
                            <div class="form-check form-check-inline m-0">
                                <input class="form-check-input" type="radio" name="source_mode" id="disp_scrap_src_consumed_{{ $modalId }}" value="from_consumed" checked onchange="onDispScrapSourceChange('{{ $modalId }}')">
                                <label class="form-check-label" for="disp_scrap_src_consumed_{{ $modalId }}">From consumed material <span class="text-muted">(drop/swarf — doesn't reduce next op)</span></label>
                            </div>
                            <div class="form-check form-check-inline m-0">
                                <input class="form-check-input" type="radio" name="source_mode" id="disp_scrap_src_pool_{{ $modalId }}" value="from_pool" onchange="onDispScrapSourceChange('{{ $modalId }}')">
                                <label class="form-check-label" for="disp_scrap_src_pool_{{ $modalId }}">From unused / needs replacement <span class="text-muted">(reduces pool &amp; warns next op)</span></label>
                            </div>
                        </div>
                    </div>

                    <div class="col-12">
                        <label class="form-label fs-11 fw-bold text-uppercase text-muted mb-1">Scrap Rows</label>
                        <div id="disp_scrap_rows_{{ $modalId }}" class="d-flex flex-column gap-2">
                            <div class="d-flex gap-2 align-items-center disp-scrap-row">
                                <select name="scrap_rows[0][product_id]" data-no-search data-no-ajax class="form-select form-select-sm flex-grow-1 disp-scrap-sel" required onchange="onDispScrapChange('{{ $modalId }}', this)">
                                    @foreach($scrapMats as $idx => $mat)
                                        <option value="{{ $mat['id'] }}" data-max="{{ $mat['scrap_max'] }}" data-issued="{{ $mat['issued_qty'] ?? 0 }}" data-consumed-avail="{{ $mat['consumed_avail'] }}" data-measurement-type="{{ $mat['measurement_type'] ?? 'linear' }}" data-uom="{{ $mat['uom_code'] ?? '' }}" data-info-pool="{{ $mat['scrap_info_pool'] }}" data-info-consumed="{{ $mat['scrap_info_consumed'] }}" {{ $idx === 0 ? 'selected' : '' }}>
                                            {{ $mat['name'] }} ({{ $mat['uom_code'] ?? '' }})
                                        </option>
                                    @endforeach
                                </select>
                                <input type="number" name="scrap_rows[0][quantity]" step="any" min="0.0001" class="form-control form-control-sm font-monospace disp-scrap-qty" style="width: 120px;" placeholder="Qty" required>
                                <span class="fs-11 text-muted font-monospace disp-scrap-uom" style="width: 38px;">{{ $scrapMats->first()['uom_code'] ?? '' }}</span>
                                <button type="button" class="btn btn-sm btn-outline-danger px-2 disp-scrap-rm d-none" title="Remove">&times;</button>
                            </div>
                        </div>
                        <button type="button" class="btn btn-xs btn-outline-danger mt-2" onclick="addDispScrapRow('{{ $modalId }}')">
                            <i class="feather-plus me-1"></i>Add Scrap Row
                        </button>
                    </div>

                    <div class="col-12 d-none" id="disp_scrap_split_wrap_{{ $modalId }}">
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="checkbox" name="save_as_offcut" value="1" id="disp_scrap_split_chk_{{ $modalId }}" onchange="onDispScrapSplitToggle('{{ $modalId }}')">
                            <label class="form-check-label fs-12 fw-semibold text-dark" for="disp_scrap_split_chk_{{ $modalId }}">
                                Part of this miscut piece is reusable (save as offcut)
                            </label>
                        </div>
                        <div id="disp_scrap_split_fields_{{ $modalId }}" class="row g-2 p-2 rounded border bg-light d-none">
                            <input type="hidden" name="offcut_measurement_type" id="disp_scrap_offcut_type_{{ $modalId }}" value="{{ $scrapMats->first()['measurement_type'] ?? 'linear' }}">
                            <div class="col-md-4 disp-split-grp-{{ $modalId }}-linear disp-split-grp-{{ $modalId }}-sheet">
                                <label class="form-label fs-11 mb-0.5">Offcut length / pc (mm)</label>
                                <input type="number" name="offcut_length" step="0.1" min="0.01" class="form-control form-control-sm">
                            </div>
                            <div class="col-md-4 disp-split-grp-{{ $modalId }}-sheet d-none">
                                <label class="form-label fs-11 mb-0.5">Offcut width / pc (mm)</label>
                                <input type="number" name="offcut_width" step="0.1" min="0.01" class="form-control form-control-sm">
                            </div>
                            <div class="col-md-4 disp-split-grp-{{ $modalId }}-weight d-none">
                                <label class="form-label fs-11 mb-0.5">Offcut weight (kg)</label>
                                <input type="number" name="offcut_weight" step="0.001" min="0.01" class="form-control form-control-sm">
                                <input type="hidden" name="offcut_weight_unit" value="kg">
                            </div>
                            <div class="col-md-4 disp-split-grp-{{ $modalId }}-linear disp-split-grp-{{ $modalId }}-sheet disp-split-grp-{{ $modalId }}-count">
                                <label class="form-label fs-11 mb-0.5">Offcut pieces</label>
                                <input type="number" name="offcut_pieces" value="1" min="1" class="form-control form-control-sm">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fs-11 mb-0.5">Rack / bin (optional)</label>
                                <input type="text" name="offcut_warehouse_location" placeholder="e.g. Rack B-03" class="form-control form-control-sm">
                            </div>
                        </div>
                    </div>

                    <div class="col-12">
                        <div class="row g-2 mb-2">
                            <div class="col-md-6">
                                <label class="form-label fs-11 fw-bold text-uppercase text-muted mb-1">Issued Source Lot <span class="text-muted fw-normal">(FIFO if blank)</span></label>
                                <select name="inventory_batch_id" class="form-select form-select-sm" data-no-search data-no-ajax>
                                    <option value="">— Auto FIFO —</option>
                                    @foreach($issuedLotsByProd as $lots)
                                        @foreach($lots as $lt)
                                            @if($lt['source_type'] === 'inventory_batch')
                                                <option value="{{ $lt['source_id'] }}">{{ $lt['label'] }} (rem: {{ $fmtQ($lt['remaining']) }})</option>
                                            @endif
                                        @endforeach
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fs-11 fw-bold text-uppercase text-muted mb-1">Issued Remnant <span class="text-muted fw-normal">(optional)</span></label>
                                <select name="remnant_id" class="form-select form-select-sm" data-no-search data-no-ajax>
                                    <option value="">— None —</option>
                                    @foreach($issuedLotsByProd as $lots)
                                        @foreach($lots as $lt)
                                            @if($lt['source_type'] === 'remnant')
                                                <option value="{{ $lt['source_id'] }}">{{ $lt['label'] }} (rem: {{ $fmtQ($lt['remaining']) }})</option>
                                            @endif
                                        @endforeach
                                    @endforeach
                                </select>
                            </div>
                        </div>
                        <div class="p-2 rounded bg-light border fs-11 font-monospace" id="disp_scrap_info_{{ $modalId }}">{{ $scrapMats->first()['scrap_info'] }}</div>
                        <div class="text-danger fs-11 fw-semibold mt-1 d-none" id="disp_scrap_err_{{ $modalId }}"></div>
                    </div>
                </div>
            </form>
        @endif
    </div>

    {{-- 3. OFFCUT: multi-row repeater (each row = 1 piece size, so different sizes are just separate rows) --}}
    <div id="disp_panel_offcut_{{ $modalId }}" class="disp-panel {{ $defaultTab === 'offcut' ? '' : 'd-none' }}">
        @if($scrappableMats->isEmpty())
            <div class="alert alert-light border fs-12 mb-0"><i class="feather-info text-primary me-1"></i>This operation has no materials.</div>
        @else
            <form method="POST" action="{{ route('production.mes.remnant', $op->id) }}" id="disp_form_offcut_{{ $modalId }}">
                @csrf
                <div class="row g-2.5 text-start">
                    <div class="col-12">
                        <div class="d-flex flex-wrap gap-3 p-2 rounded border bg-light-soft fs-11">
                            <span class="fw-bold text-uppercase text-muted fs-10 align-self-center">Source:</span>
                            <div class="form-check form-check-inline m-0">
                                <input class="form-check-input" type="radio" name="source_mode" id="disp_offcut_src_consumed_{{ $modalId }}" value="from_consumed" checked onchange="onDispOffcutSourceChange('{{ $modalId }}')">
                                <label class="form-check-label" for="disp_offcut_src_consumed_{{ $modalId }}">From consumed material <span class="text-muted">(end-cut — doesn't reduce next op)</span></label>
                            </div>
                            <div class="form-check form-check-inline m-0">
                                <input class="form-check-input" type="radio" name="source_mode" id="disp_offcut_src_pool_{{ $modalId }}" value="from_pool" onchange="onDispOffcutSourceChange('{{ $modalId }}')">
                                <label class="form-check-label" for="disp_offcut_src_pool_{{ $modalId }}">From unused / needs replacement <span class="text-muted">(reduces pool &amp; warns next op)</span></label>
                            </div>
                        </div>
                    </div>

                    <div class="col-12">
                        <label class="form-label fs-11 fw-bold text-uppercase text-muted mb-1">Offcut Rows <span class="text-lowercase fw-normal">(add separate rows for different piece sizes)</span></label>
                        <div id="disp_offcut_rows_{{ $modalId }}" class="d-flex flex-column gap-2">
                            <div class="d-flex flex-wrap gap-2 align-items-center p-2 rounded border bg-white disp-offcut-row">
                                <select name="offcut_rows[0][product_id]" data-no-search data-no-ajax class="form-select form-select-sm disp-offcut-sel" style="min-width: 170px; flex: 1 1 170px;" required onchange="syncDispOffcutRow('{{ $modalId }}', this.closest('.disp-offcut-row'))">
                                    @foreach($scrappableMats as $idx => $mat)
                                        @php
                                            $oSm = $scrapMats->firstWhere('id', $mat['id']);
                                            $oUom = $mat['uom_code'] ?? '';
                                            $oIssued = (float) ($mat['issued_qty'] ?? 0);
                                            $oRem = (float) ($mat['remaining_qty'] ?? 0);
                                            $oConsAvail = $oSm ? $oSm['consumed_avail'] : '';
                                        @endphp
                                        <option value="{{ $mat['id'] }}"
                                            data-measurement-type="{{ $mat['measurement_type'] ?? 'linear' }}"
                                            data-uom="{{ $oUom }}"
                                            data-issued="{{ $oIssued }}"
                                            data-remaining="{{ $oRem }}"
                                            data-consumed-avail="{{ $oConsAvail }}"
                                            data-balance-text="{{ $mat['balance_text'] ?? '' }}"
                                            {{ $idx === 0 ? 'selected' : '' }}>
                                            {{ $mat['name'] }} ({{ $oUom }})
                                        </option>
                                    @endforeach
                                </select>
                                <input type="hidden" name="offcut_rows[0][measurement_type]" class="disp-offcut-type" value="{{ $firstMat['measurement_type'] ?? 'linear' }}">
                                <div class="d-flex gap-1.5 align-items-center disp-offcut-linear disp-offcut-sheet">
                                    <input type="number" name="offcut_rows[0][length]" step="0.1" min="0.01" class="form-control form-control-sm font-monospace disp-offcut-len" style="width: 142px;" placeholder="Len / pc (mm)">
                                </div>
                                <div class="d-flex gap-1.5 align-items-center disp-offcut-sheet d-none">
                                    <input type="number" name="offcut_rows[0][width]" step="0.1" min="0.01" class="form-control form-control-sm font-monospace disp-offcut-wid" style="width: 142px;" placeholder="Wid / pc (mm)">
                                </div>
                                <div class="d-flex gap-1.5 align-items-center disp-offcut-weight d-none">
                                    <input type="number" name="offcut_rows[0][weight]" step="0.001" min="0.01" class="form-control form-control-sm font-monospace disp-offcut-wt" style="width: 128px;" placeholder="Weight (kg)">
                                    <input type="hidden" name="offcut_rows[0][weight_unit]" value="kg">
                                </div>
                                <div class="d-flex gap-1 align-items-center disp-offcut-linear disp-offcut-sheet disp-offcut-count">
                                    <span class="fs-11 text-muted">×</span>
                                    <input type="number" name="offcut_rows[0][pieces]" value="1" min="1" class="form-control form-control-sm font-monospace disp-offcut-pcs" style="width: 68px;" title="Number of pieces">
                                    <span class="fs-11 text-muted">pcs</span>
                                </div>
                                <span class="badge bg-soft-info text-info font-monospace fs-10 disp-offcut-row-total">= 0</span>
                                <button type="button" class="btn btn-sm btn-outline-danger px-2 disp-offcut-rm d-none" title="Remove">&times;</button>
                            </div>
                        </div>
                        <button type="button" class="btn btn-xs btn-outline-info mt-2" onclick="addDispOffcutRow('{{ $modalId }}')">
                            <i class="feather-plus me-1"></i>Add Offcut Row
                        </button>
                    </div>

                    <div class="col-12">
                        <div class="p-2 rounded bg-light border fs-11 font-monospace" id="disp_offcut_balance_{{ $modalId }}">{{ $firstMat['balance_text'] ?? 'No issue history' }}</div>
                        <div class="fs-11 mt-1 d-none" id="disp_offcut_preview_{{ $modalId }}"></div>
                    </div>

                    <div class="col-md-6">
                        <label class="form-label fs-11 fw-bold text-uppercase text-muted mb-1">Source Issued Lot <span class="text-muted fw-normal">(optional)</span></label>
                        <select name="inventory_batch_id" class="form-select form-select-sm" data-no-search data-no-ajax>
                            <option value="">— Auto / Not specified —</option>
                            @foreach($issuedLotsByProd as $lots)
                                @foreach($lots as $lt)
                                    @if($lt['source_type'] === 'inventory_batch')
                                        <option value="{{ $lt['source_id'] }}">{{ $lt['label'] }} (rem: {{ $fmtQ($lt['remaining']) }})</option>
                                    @endif
                                @endforeach
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fs-11 fw-bold text-uppercase text-muted mb-1">Source Issued Serial / Remnant <span class="text-muted fw-normal">(optional)</span></label>
                        <select name="remnant_id" class="form-select form-select-sm" data-no-search data-no-ajax>
                            <option value="">— None —</option>
                            @foreach($issuedLotsByProd as $lots)
                                @foreach($lots as $lt)
                                    @if($lt['source_type'] === 'remnant')
                                        <option value="{{ $lt['source_id'] }}">{{ $lt['label'] }} (rem: {{ $fmtQ($lt['remaining']) }})</option>
                                    @endif
                                @endforeach
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-6">
                        <x-ui.odoo-form-ui type="input" label="Rack / bin (optional)" name="warehouse_location" placeholder="e.g. Rack B-03" />
                    </div>
                    <div class="col-md-6">
                        <x-ui.odoo-form-ui type="input" label="Note (optional)" name="notes" placeholder="e.g. Clean square off-cut" />
                    </div>
                </div>
            </form>
        @endif
    </div>

    {{-- 4. RETURN UNUSED: material + quantity; back to the warehouse it was issued from --}}
    <div id="disp_panel_return_{{ $modalId }}" class="disp-panel d-none">
        @if($returnLines->isEmpty())
            <div class="alert alert-light border fs-12 mb-0"><i class="feather-info text-primary me-1"></i>Nothing has been issued to this operation yet.</div>
        @else
            <form method="POST" action="{{ route('production.mes.return-material', $op->id) }}" id="disp_form_return_{{ $modalId }}">
                @csrf
                <div class="row g-2.5 text-start">
                    <div class="col-md-8">
                        <x-ui.odoo-form-ui type="select" label="Material" name="reservation_id" id="disp_return_res_{{ $modalId }}" :required="true" :searchable="false" data-no-search data-no-ajax onchange="onDispReturnResChange('{{ $modalId }}', this)">
                            @foreach($returnLines as $idx => $r)
                                @php $resBal = $op->getMaterialBalance($r->product_id); @endphp
                                <option value="{{ $r->id }}"
                                    data-remaining="{{ $resBal['remaining_qty'] }}"
                                    data-balance-text="Issued: {{ $fmtQ($r->quantity_issued) }} {{ $r->uom?->code }} • Used: {{ $fmtQ($resBal['consumed_qty']) }} {{ $r->uom?->code }} • Unused: {{ $fmtQ($resBal['remaining_qty']) }} {{ $r->uom?->code }}"
                                    {{ $idx === 0 ? 'selected' : '' }}>
                                    {{ $r->product->name }} — unused {{ $fmtQ($resBal['remaining_qty']) }} {{ $r->uom?->code }}
                                </option>
                            @endforeach
                        </x-ui.odoo-form-ui>
                    </div>
                    <div class="col-md-4">
                        @php $firstRemaining = $op->getMaterialBalance($returnLines->first()->product_id)['remaining_qty']; @endphp
                        <x-ui.odoo-form-ui type="input" inputType="number" label="Quantity to return" name="quantity" id="disp_return_qty_{{ $modalId }}"
                            value="{{ $firstRemaining > 0 ? $fmtQ($firstRemaining) : '' }}" max="{{ $firstRemaining }}" step="any" min="0.0001" :required="true" />
                    </div>
                    <div class="col-12">
                        <div class="p-2 rounded bg-light border fs-11 font-monospace" id="disp_return_balance_{{ $modalId }}">—</div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fs-11 fw-bold text-uppercase text-muted mb-1">Issued Batch / Remnant Source <span class="text-muted fw-normal">(required for tracked items)</span></label>
                        <select name="inventory_batch_id" class="form-select form-select-sm" data-no-search data-no-ajax>
                            <option value="">— Auto / select issued batch —</option>
                            @foreach($issuedLotsByProd as $lots)
                                @foreach($lots as $lt)
                                    @if($lt['source_type'] === 'inventory_batch')
                                        <option value="{{ $lt['source_id'] }}">{{ $lt['label'] }} (rem: {{ $fmtQ($lt['remaining']) }})</option>
                                    @endif
                                @endforeach
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fs-11 fw-bold text-uppercase text-muted mb-1">Issued Serial(s) / Remnant (if returning)</label>
                        <input type="text" name="serial_numbers" class="form-control form-control-sm font-monospace" placeholder="Exact SN(s), comma-separated (uncut rolls)">
                        <select name="remnant_id" class="form-select form-select-sm mt-1" data-no-search data-no-ajax>
                            <option value="">— Not returning a remnant —</option>
                            @foreach($issuedLotsByProd as $lots)
                                @foreach($lots as $lt)
                                    @if($lt['source_type'] === 'remnant')
                                        <option value="{{ $lt['source_id'] }}">{{ $lt['label'] }} (issued: {{ $fmtQ($lt['issued']) }})</option>
                                    @endif
                                @endforeach
                            @endforeach
                        </select>
                    </div>
                </div>
            </form>
        @endif
    </div>

    {{-- 5. EXTRA USED: any issued order material consumed above BOM standard (even if not in this op's BOM) --}}
    <div id="disp_panel_extra_{{ $modalId }}" class="disp-panel d-none">
        @if($extraLines->isEmpty())
            <div class="alert alert-light border fs-12 mb-0"><i class="feather-info text-primary me-1"></i>No materials have been issued to this order yet.</div>
        @else
            <form method="POST" action="{{ route('production.mes.extra-material', $op->id) }}" id="disp_form_extra_{{ $modalId }}">
                @csrf
                <div class="row g-2.5 text-start">
                    <div class="col-md-8">
                        <x-ui.odoo-form-ui type="select" label="Material" name="product_id" id="disp_extra_mat_{{ $modalId }}" :required="true" :searchable="false" data-no-search data-no-ajax onchange="onDispExtraMatChange('{{ $modalId }}', this)">
                            @foreach($extraLines as $idx => $r)
                                @php
                                    $exBal = $op->getMaterialBalance($r->product_id);
                                    $rwkIss = (float) ($reworkIssuedMap[$r->product_id] ?? 0);
                                    $rwkNote = $rwkIss > 0 ? " (incl. {$fmtQ($rwkIss)} {$r->uom?->code} via rework)" : '';
                                @endphp
                                <option value="{{ $r->product_id }}"
                                    data-remaining="{{ $exBal['remaining_qty'] }}"
                                    data-balance-text="Issued: {{ $fmtQ($r->quantity_issued) }} {{ $r->uom?->code }}{{ $rwkNote }} • Used: {{ $fmtQ($exBal['consumed_qty']) }} {{ $r->uom?->code }} • Unused: {{ $fmtQ($exBal['remaining_qty']) }} {{ $r->uom?->code }}"
                                    {{ $idx === 0 ? 'selected' : '' }}>
                                    {{ $r->product?->name ?? ('Product #' . $r->product_id) }} — unused {{ $fmtQ($exBal['remaining_qty']) }} {{ $r->uom?->code }}
                                </option>
                            @endforeach
                        </x-ui.odoo-form-ui>
                    </div>
                    <div class="col-md-4">
                        @php $firstExtraRem = $op->getMaterialBalance($extraLines->first()->product_id)['remaining_qty']; @endphp
                        <x-ui.odoo-form-ui type="input" inputType="number" label="Extra qty used" name="quantity" id="disp_extra_qty_{{ $modalId }}"
                            step="any" min="0.0001" max="{{ $firstExtraRem > 0 ? $firstExtraRem : '' }}" :required="true" placeholder="e.g. 1" />
                    </div>
                    <div class="col-12">
                        <div class="p-2 rounded bg-light border fs-11 font-monospace mb-2" id="disp_extra_balance_{{ $modalId }}">—</div>
                        <div class="row g-2 mb-2">
                            <div class="col-md-6">
                                <label class="form-label fs-11 fw-bold text-uppercase text-muted mb-1">Issued Source Lot <span class="text-muted fw-normal">(FIFO if blank)</span></label>
                                <select name="inventory_batch_id" class="form-select form-select-sm" data-no-search data-no-ajax>
                                    <option value="">— Auto FIFO —</option>
                                    @foreach(($issuedLotsByProd ?? []) as $lots)
                                        @foreach($lots as $lt)
                                            @if($lt['source_type'] === 'inventory_batch')
                                                <option value="{{ $lt['source_id'] }}">{{ $lt['label'] }} (rem: {{ $fmtQ($lt['remaining']) }})</option>
                                            @endif
                                        @endforeach
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fs-11 fw-bold text-uppercase text-muted mb-1">Issued Remnant <span class="text-muted fw-normal">(optional)</span></label>
                                <select name="remnant_id" class="form-select form-select-sm" data-no-search data-no-ajax>
                                    <option value="">— None —</option>
                                    @foreach(($issuedLotsByProd ?? []) as $lots)
                                        @foreach($lots as $lt)
                                            @if($lt['source_type'] === 'remnant')
                                                <option value="{{ $lt['source_id'] }}">{{ $lt['label'] }} (rem: {{ $fmtQ($lt['remaining']) }})</option>
                                            @endif
                                        @endforeach
                                    @endforeach
                                </select>
                            </div>
                        </div>
                        @if(in_array($order?->production_mode ?? 'standard', ['serial', 'batch_and_serial'], true) && isset($opWipSerialsDisp) && $opWipSerialsDisp->isNotEmpty())
                            <div class="p-2 rounded border bg-white mb-2">
                                <div class="d-flex flex-wrap gap-3 fs-11 mb-1">
                                    <span class="fw-bold text-uppercase text-muted fs-10">Apply extra to:</span>
                                    <label class="form-check form-check-inline m-0"><input type="radio" class="form-check-input" name="extra_serial_scope" value="all" checked onchange="document.getElementById('disp_extra_sns_{{ $modalId }}').classList.add('d-none')"> <span class="form-check-label">All serials equally</span></label>
                                    <label class="form-check form-check-inline m-0"><input type="radio" class="form-check-input" name="extra_serial_scope" value="specific" onchange="document.getElementById('disp_extra_sns_{{ $modalId }}').classList.remove('d-none')"> <span class="form-check-label">Specific serial(s)</span></label>
                                </div>
                                <div id="disp_extra_sns_{{ $modalId }}" class="d-flex flex-wrap gap-2 d-none" style="max-height: 90px; overflow-y: auto;">
                                    @foreach($opWipSerialsDisp as $wsn)
                                        <label class="form-check form-check-inline m-0 fs-11 font-monospace"><input type="checkbox" class="form-check-input" name="production_serial_number_ids[]" value="{{ $wsn->id }}"> <span class="form-check-label">{{ $wsn->serial_number }}</span></label>
                                    @endforeach
                                </div>
                            </div>
                        @endif
                        <x-ui.odoo-form-ui type="input" label="Reason" name="reason" :required="true" placeholder="Why this issued material was consumed here…" maxlength="500" />
                        <small class="text-muted fs-11 d-block mt-1">Reduces the remaining unused issued balance without re-deducting store stock.</small>
                    </div>
                </div>
            </form>
        @endif
    </div>

    <x-slot name="footer">
        <div class="d-flex justify-content-between align-items-center w-100">
            <x-ui.button type="button" variant="light" data-bs-dismiss="modal" class="border">Cancel</x-ui.button>
            <x-ui.button type="button" variant="danger" id="disp_submit_btn_{{ $modalId }}" class="fw-bold px-4"
                onclick="submitActiveDisposition('{{ $modalId }}')">
                <i class="feather-trash-2 me-1"></i>Record Scrap
            </x-ui.button>
        </div>
    </x-slot>
</x-ui.modal>

<script>
    if (typeof window.qu01DispositionReady === 'undefined') {
        window.qu01DispositionReady = true;

        window.toggleDispositionTab = function (modalId, mode) {
            ['scrap', 'offcut', 'return', 'extra'].forEach(function (m) {
                const panel = document.getElementById('disp_panel_' + m + '_' + modalId);
                if (panel) panel.classList.toggle('d-none', m !== mode);
            });
            const submitBtn = document.getElementById('disp_submit_btn_' + modalId);
            if (!submitBtn) return;
            const labels = {
                scrap: ['btn btn-animated btn-danger fw-bold px-4', '<i class="feather-trash-2 me-1"></i>Record Scrap'],
                offcut: ['btn btn-animated btn-info text-white fw-bold px-4', '<i class="feather-scissors me-1"></i>Save Offcut'],
                return: ['btn btn-animated btn-secondary fw-bold px-4', '<i class="feather-corner-up-left me-1"></i>Return Material'],
                extra: ['btn btn-animated btn-warning text-dark fw-bold px-4', '<i class="feather-plus-circle me-1"></i>Log Extra Used'],
            };
            submitBtn.className = labels[mode][0];
            submitBtn.innerHTML = labels[mode][1];
            // nothing to submit on this tab (no scrap %, no materials, nothing issued)
            submitBtn.disabled = !document.getElementById('disp_form_' + mode + '_' + modalId);
        };

        // only the size group of the material's measurement type is shown; hidden groups are disabled so they are not sent
        window.toggleDispFields = function (modalId, mode, type) {
            const modalEl = document.getElementById(modalId);
            if (!modalEl) return;
            modalEl.querySelectorAll('.disp-field-group').forEach(function (el) {
                if (!el.className.includes('-' + modalId + '-' + mode)) return;
                const show = el.className.includes('disp-' + type + '-field-');
                el.classList.toggle('d-none', !show);
                el.querySelectorAll('input, select').forEach(function (inp) { inp.disabled = !show; });
            });
        };

        window.onDispScrapSourceChange = function (modalId) {
            const isPool = !!document.getElementById('disp_scrap_src_pool_' + modalId)?.checked;
            const splitWrap = document.getElementById('disp_scrap_split_wrap_' + modalId);
            if (splitWrap) splitWrap.classList.toggle('d-none', !isPool);
            const chk = document.getElementById('disp_scrap_split_chk_' + modalId);
            if (!isPool && chk) { chk.checked = false; onDispScrapSplitToggle(modalId); }
            const sel = document.querySelector('#disp_form_scrap_' + modalId + ' .disp-scrap-sel');
            if (sel) onDispScrapChange(modalId, sel);
        };

        window.onDispScrapSplitToggle = function (modalId) {
            const chk = document.getElementById('disp_scrap_split_chk_' + modalId);
            const box = document.getElementById('disp_scrap_split_fields_' + modalId);
            if (!box) return;
            const on = !!(chk && chk.checked);
            box.classList.toggle('d-none', !on);
            const type = document.getElementById('disp_scrap_offcut_type_' + modalId)?.value || 'linear';
            box.querySelectorAll('[class*="disp-split-grp-' + modalId + '-"]').forEach(function (el) {
                const match = el.className.includes('disp-split-grp-' + modalId + '-' + type);
                el.classList.toggle('d-none', !on || !match);
                el.querySelectorAll('input').forEach(function (inp) { inp.disabled = !on || !match; });
            });
            box.querySelectorAll('input[name="offcut_warehouse_location"], input[name="offcut_measurement_type"]').forEach(function (inp) {
                inp.disabled = !on;
            });
        };

        window.refreshDispScrapInfo = function (modalId) {
            const box = document.getElementById('disp_scrap_rows_' + modalId);
            const info = document.getElementById('disp_scrap_info_' + modalId);
            if (!box || !info) return;
            const isPool = !!document.getElementById('disp_scrap_src_pool_' + modalId)?.checked;
            const seen = {};
            const lines = [];
            box.querySelectorAll('.disp-scrap-sel').forEach(function (sel) {
                const opt = sel.options[sel.selectedIndex];
                if (!opt || !sel.value || seen[sel.value]) return;
                seen[sel.value] = true;
                const label = opt.text.split('(')[0].trim();
                const txt = (isPool ? opt.getAttribute('data-info-pool') : opt.getAttribute('data-info-consumed')) || '';
                const div = document.createElement('div');
                const strong = document.createElement('strong');
                strong.textContent = label + ': ';
                div.appendChild(strong);
                div.appendChild(document.createTextNode(txt));
                lines.push(div);
            });
            info.innerHTML = '';
            lines.forEach(function (d) { info.appendChild(d); });
        };

        window.refreshDispOffcutInfo = function (modalId) {
            const box = document.getElementById('disp_offcut_rows_' + modalId);
            const bal = document.getElementById('disp_offcut_balance_' + modalId);
            if (!box || !bal) return;
            const isPool = !!document.getElementById('disp_offcut_src_pool_' + modalId)?.checked;
            const seen = {};
            const lines = [];
            box.querySelectorAll('.disp-offcut-sel').forEach(function (sel) {
                const opt = sel.options[sel.selectedIndex];
                if (!opt || !sel.value || seen[sel.value]) return;
                seen[sel.value] = true;
                const label = opt.text.split('(')[0].trim();
                const uom = opt.getAttribute('data-uom') || '';
                const cap = isPool ? opt.getAttribute('data-remaining') : opt.getAttribute('data-consumed-avail');
                const issued = parseFloat(opt.getAttribute('data-issued') || '0');
                const capTxt = issued > 0 && cap !== null && cap !== ''
                    ? ` • ${isPool ? 'Unused pool' : 'From consumed avail'} (max): ${cap} ${uom}`
                    : '';
                const div = document.createElement('div');
                const strong = document.createElement('strong');
                strong.textContent = label + ': ';
                div.appendChild(strong);
                div.appendChild(document.createTextNode((opt.getAttribute('data-balance-text') || 'No issue history') + capTxt));
                lines.push(div);
            });
            bal.innerHTML = '';
            lines.forEach(function (d) { bal.appendChild(d); });
        };

        window.onDispScrapChange = function (modalId, selectEl) {
            const row = selectEl ? selectEl.closest('.disp-scrap-row') : null;
            if (row) {
                const opt = selectEl.options[selectEl.selectedIndex];
                const uomSpan = row.querySelector('.disp-scrap-uom');
                if (uomSpan && opt) uomSpan.textContent = opt.getAttribute('data-uom') || '';
                const tInp = document.getElementById('disp_scrap_offcut_type_' + modalId);
                if (tInp && opt && row === document.querySelector('#disp_scrap_rows_' + modalId + ' .disp-scrap-row')) {
                    tInp.value = opt.getAttribute('data-measurement-type') || 'linear';
                    onDispScrapSplitToggle(modalId);
                }
            }
            refreshDispScrapInfo(modalId);
            validateDispScrapRows(modalId);
        };

        window.addDispScrapRow = function (modalId) {
            const box = document.getElementById('disp_scrap_rows_' + modalId);
            if (!box) return;
            const tpl = box.querySelector('.disp-scrap-row');
            if (!tpl) return;
            const idx = parseInt(box.dataset.nextIdx || '1', 10);
            box.dataset.nextIdx = String(idx + 1);
            const clone = tpl.cloneNode(true);
            const sel = clone.querySelector('.disp-scrap-sel');
            const qty = clone.querySelector('.disp-scrap-qty');
            sel.name = `scrap_rows[${idx}][product_id]`;
            qty.name = `scrap_rows[${idx}][quantity]`;
            qty.value = '';
            qty.setCustomValidity('');
            box.appendChild(clone);
            syncDispScrapRemoveBtns(modalId);
            validateDispScrapRows(modalId);
        };

        window.syncDispScrapRemoveBtns = function (modalId) {
            const box = document.getElementById('disp_scrap_rows_' + modalId);
            if (!box) return;
            const rows = box.querySelectorAll('.disp-scrap-row');
            rows.forEach(function (r) {
                const rm = r.querySelector('.disp-scrap-rm');
                if (rm) rm.classList.toggle('d-none', rows.length <= 1);
            });
        };

        window.validateDispScrapRows = function (modalId) {
            const box = document.getElementById('disp_scrap_rows_' + modalId);
            const err = document.getElementById('disp_scrap_err_' + modalId);
            if (!box) return true;
            const isPool = !!document.getElementById('disp_scrap_src_pool_' + modalId)?.checked;
            const totals = {};
            const meta = {};
            box.querySelectorAll('.disp-scrap-row').forEach(function (r) {
                const sel = r.querySelector('.disp-scrap-sel');
                const qty = r.querySelector('.disp-scrap-qty');
                if (!sel || !qty) return;
                qty.setCustomValidity('');
                const opt = sel.options[sel.selectedIndex];
                if (!opt) return;
                const issued = parseFloat(opt.getAttribute('data-issued') || '0');
                const cap = parseFloat((isPool ? opt.getAttribute('data-max') : opt.getAttribute('data-consumed-avail')) || 'NaN');
                const uom = opt.getAttribute('data-uom') || '';
                const val = parseFloat(qty.value);
                if (sel.value && !isNaN(val) && val > 0 && issued > 0 && !isNaN(cap)) {
                    totals[sel.value] = (totals[sel.value] || 0) + val;
                    meta[sel.value] = { cap: cap, uom: uom, label: opt.text.split('(')[0].trim() };
                }
            });
            const msgs = [];
            Object.keys(totals).forEach(function (pid) {
                if (totals[pid] > meta[pid].cap + 0.0001) {
                    msgs.push(`Not enough ${meta[pid].label}: total ${totals[pid].toFixed(4)} exceeds ${isPool ? 'unused pool' : 'consumed available'} (${meta[pid].cap.toFixed(4)} ${meta[pid].uom}).`);
                }
            });
            if (msgs.length) {
                box.querySelectorAll('.disp-scrap-row').forEach(function (r) {
                    const sel = r.querySelector('.disp-scrap-sel');
                    const qty = r.querySelector('.disp-scrap-qty');
                    if (sel && qty && meta[sel.value] && totals[sel.value] > meta[sel.value].cap + 0.0001) {
                        qty.setCustomValidity('Exceeds available quantity');
                    }
                });
            }
            if (err) {
                err.textContent = msgs.join(' ');
                err.classList.toggle('d-none', msgs.length === 0);
            }
            return msgs.length === 0;
        };

        window.onDispOffcutSourceChange = function (modalId) {
            const firstRow = document.querySelector('#disp_offcut_rows_' + modalId + ' .disp-offcut-row');
            if (firstRow) syncDispOffcutRow(modalId, firstRow);
            updateDispOffcutPreview(modalId);
        };

        window.syncDispOffcutRow = function (modalId, row) {
            if (!row) return;
            const sel = row.querySelector('.disp-offcut-sel');
            const opt = sel ? sel.options[sel.selectedIndex] : null;
            if (!opt) return;
            const type = opt.getAttribute('data-measurement-type') || 'linear';
            const tInp = row.querySelector('.disp-offcut-type');
            if (tInp) tInp.value = type;
            ['linear', 'sheet', 'weight', 'count'].forEach(function (t) {
                row.querySelectorAll('.disp-offcut-' + t).forEach(function (el) {
                    const show = el.classList.contains('disp-offcut-' + type);
                    el.classList.toggle('d-none', !show);
                    el.querySelectorAll('input').forEach(function (inp) { inp.disabled = !show; });
                });
            });
            const box = document.getElementById('disp_offcut_rows_' + modalId);
            if (box) {
                const rows = box.querySelectorAll('.disp-offcut-row');
                rows.forEach(function (r) {
                    const rm = r.querySelector('.disp-offcut-rm');
                    if (rm) rm.classList.toggle('d-none', rows.length <= 1);
                });
            }
            refreshDispOffcutInfo(modalId);
            updateDispOffcutPreview(modalId);
        };

        window.addDispOffcutRow = function (modalId) {
            const box = document.getElementById('disp_offcut_rows_' + modalId);
            if (!box) return;
            const tpl = box.querySelector('.disp-offcut-row');
            if (!tpl) return;
            const idx = parseInt(box.dataset.nextIdx || '1', 10);
            box.dataset.nextIdx = String(idx + 1);
            const clone = tpl.cloneNode(true);
            clone.querySelector('.disp-offcut-sel').name = `offcut_rows[${idx}][product_id]`;
            clone.querySelector('.disp-offcut-type').name = `offcut_rows[${idx}][measurement_type]`;
            clone.querySelector('.disp-offcut-len').name = `offcut_rows[${idx}][length]`;
            clone.querySelector('.disp-offcut-len').value = '';
            clone.querySelector('.disp-offcut-wid').name = `offcut_rows[${idx}][width]`;
            clone.querySelector('.disp-offcut-wid').value = '';
            clone.querySelector('.disp-offcut-wt').name = `offcut_rows[${idx}][weight]`;
            clone.querySelector('.disp-offcut-wt').value = '';
            clone.querySelector('input[name$="[weight_unit]"]').name = `offcut_rows[${idx}][weight_unit]`;
            clone.querySelector('.disp-offcut-pcs').name = `offcut_rows[${idx}][pieces]`;
            clone.querySelector('.disp-offcut-pcs').value = '1';
            box.appendChild(clone);
            syncDispOffcutRow(modalId, clone);
        };

        window.updateDispOffcutPreview = function (modalId) {
            const box = document.getElementById('disp_offcut_rows_' + modalId);
            const prev = document.getElementById('disp_offcut_preview_' + modalId);
            if (!box || !prev) return;
            const isPool = !!document.getElementById('disp_offcut_src_pool_' + modalId)?.checked;
            const totals = {};
            const meta = {};
            box.querySelectorAll('.disp-offcut-row').forEach(function (r) {
                const sel = r.querySelector('.disp-offcut-sel');
                const opt = sel ? sel.options[sel.selectedIndex] : null;
                if (!opt) return;
                const type = opt.getAttribute('data-measurement-type') || 'linear';
                const uom = opt.getAttribute('data-uom') || '';
                const uomL = uom.toLowerCase();
                const issued = parseFloat(opt.getAttribute('data-issued') || '0');
                const cap = parseFloat((isPool ? opt.getAttribute('data-remaining') : opt.getAttribute('data-consumed-avail')) || 'NaN');
                let calc = 0;
                if (type === 'linear') {
                    const len = parseFloat(r.querySelector('.disp-offcut-len')?.value || '0');
                    const pcs = Math.max(1, parseInt(r.querySelector('.disp-offcut-pcs')?.value || '1', 10));
                    if (len > 0) calc = (uomL === 'mm') ? (len * pcs) : ((len * pcs) / 1000.0);
                } else if (type === 'sheet') {
                    const len = parseFloat(r.querySelector('.disp-offcut-len')?.value || '0');
                    const wid = parseFloat(r.querySelector('.disp-offcut-wid')?.value || '0');
                    const pcs = Math.max(1, parseInt(r.querySelector('.disp-offcut-pcs')?.value || '1', 10));
                    if (len > 0 && wid > 0) calc = ((len / 1000.0) * (wid / 1000.0) * pcs);
                } else if (type === 'weight') {
                    calc = parseFloat(r.querySelector('.disp-offcut-wt')?.value || '0');
                } else if (type === 'count') {
                    calc = parseFloat(r.querySelector('.disp-offcut-pcs')?.value || '0');
                }
                const badge = r.querySelector('.disp-offcut-row-total');
                if (badge) badge.textContent = `= ${calc.toFixed(2)} ${uom}`;
                if (calc > 0) {
                    totals[sel.value] = (totals[sel.value] || 0) + calc;
                    meta[sel.value] = { cap: cap, uom: uom, issued: issued, label: opt.text.split('(')[0].trim() };
                }
                r.querySelectorAll('input').forEach(function (inp) { inp.setCustomValidity(''); });
            });
            const parts = [];
            let hasErr = false;
            Object.keys(totals).forEach(function (pid) {
                const m = meta[pid];
                const over = m.issued > 0 && !isNaN(m.cap) && totals[pid] > m.cap + 0.0001;
                if (over) {
                    hasErr = true;
                    parts.push(`${m.label}: ${totals[pid].toFixed(4)} ${m.uom} exceeds ${isPool ? 'unused pool' : 'consumed available'} (${m.cap.toFixed(4)} ${m.uom})`);
                } else {
                    parts.push(`${m.label}: ${totals[pid].toFixed(4)} ${m.uom}` + (m.issued > 0 && !isNaN(m.cap) ? ` / ${m.cap.toFixed(4)} max` : ''));
                }
            });
            if (hasErr) {
                box.querySelectorAll('.disp-offcut-row').forEach(function (r) {
                    const sel = r.querySelector('.disp-offcut-sel');
                    if (sel && meta[sel.value] && meta[sel.value].issued > 0 && totals[sel.value] > meta[sel.value].cap + 0.0001) {
                        const firstInp = r.querySelector('input:not([disabled]):not([type="hidden"])');
                        if (firstInp) firstInp.setCustomValidity('Exceeds available quantity');
                    }
                });
            }
            if (parts.length) {
                prev.classList.remove('d-none');
                prev.className = 'fs-11 mt-1 ' + (hasErr ? 'text-danger fw-semibold' : 'text-muted');
                prev.textContent = (hasErr ? 'Error — ' : 'Total: ') + parts.join(' · ');
            } else {
                prev.classList.add('d-none');
            }
        };

        window.onDispOffcutChange = function (modalId, selectEl) {
            if (selectEl) syncDispOffcutRow(modalId, selectEl.closest('.disp-offcut-row'));
        };

        window.onDispReturnResChange = function (modalId, selectEl) {
            const opt = selectEl.options[selectEl.selectedIndex];
            if (!opt) return;
            const remaining = opt.getAttribute('data-remaining');
            const balance = document.getElementById('disp_return_balance_' + modalId);
            if (balance) balance.textContent = opt.getAttribute('data-balance-text') || '';
            const qty = document.getElementById('disp_return_qty_' + modalId);
            if (qty) {
                qty.max = remaining || '';
                qty.value = remaining && parseFloat(remaining) > 0 ? parseFloat(remaining) : '';
            }
        };

        window.onDispExtraMatChange = function (modalId, selectEl) {
            const opt = selectEl.options[selectEl.selectedIndex];
            if (!opt) return;
            const remaining = opt.getAttribute('data-remaining');
            const balance = document.getElementById('disp_extra_balance_' + modalId);
            if (balance) balance.textContent = opt.getAttribute('data-balance-text') || '—';
            const qty = document.getElementById('disp_extra_qty_' + modalId);
            if (qty) {
                qty.max = (remaining && parseFloat(remaining) > 0) ? remaining : '';
            }
        };

        window.submitActiveDisposition = function (modalId) {
            const mode = ['scrap', 'offcut', 'return', 'extra'].find(function (m) {
                const r = document.getElementById('disp_choice_' + m + '_' + modalId);
                return r && r.checked;
            });
            const form = mode ? document.getElementById('disp_form_' + mode + '_' + modalId) : null;
            if (!form) return;
            if (form.reportValidity && !form.reportValidity()) return;
            form.submit();
        };
    }

    document.addEventListener('DOMContentLoaded', function () {
        const modalEl = document.getElementById('{{ $modalId }}');
        if (!modalEl) return;
        const scrapRowsBox = document.getElementById('disp_scrap_rows_{{ $modalId }}');
        if (scrapRowsBox) {
            scrapRowsBox.addEventListener('input', function () { validateDispScrapRows('{{ $modalId }}'); });
            scrapRowsBox.addEventListener('click', function (e) {
                const rm = e.target.closest('.disp-scrap-rm');
                if (rm && scrapRowsBox.querySelectorAll('.disp-scrap-row').length > 1) {
                    rm.closest('.disp-scrap-row').remove();
                    syncDispScrapRemoveBtns('{{ $modalId }}');
                    refreshDispScrapInfo('{{ $modalId }}');
                    validateDispScrapRows('{{ $modalId }}');
                }
            });
        }
        const offcutRowsBox = document.getElementById('disp_offcut_rows_{{ $modalId }}');
        if (offcutRowsBox) {
            offcutRowsBox.addEventListener('input', function () { updateDispOffcutPreview('{{ $modalId }}'); });
            offcutRowsBox.addEventListener('click', function (e) {
                const rm = e.target.closest('.disp-offcut-rm');
                if (rm && offcutRowsBox.querySelectorAll('.disp-offcut-row').length > 1) {
                    rm.closest('.disp-offcut-row').remove();
                    const first = offcutRowsBox.querySelector('.disp-offcut-row');
                    if (first) syncDispOffcutRow('{{ $modalId }}', first);
                }
            });
        }
        modalEl.addEventListener('show.bs.modal', function () {
            const firstScrapSel = document.querySelector('#disp_scrap_rows_{{ $modalId }} .disp-scrap-sel');
            if (firstScrapSel) onDispScrapChange('{{ $modalId }}', firstScrapSel);
            const firstOffcutRow = document.querySelector('#disp_offcut_rows_{{ $modalId }} .disp-offcut-row');
            if (firstOffcutRow) syncDispOffcutRow('{{ $modalId }}', firstOffcutRow);
            const returnSelect = document.getElementById('disp_return_res_{{ $modalId }}');
            if (returnSelect) onDispReturnResChange('{{ $modalId }}', returnSelect);
            const extraSelect = document.getElementById('disp_extra_mat_{{ $modalId }}');
            if (extraSelect) onDispExtraMatChange('{{ $modalId }}', extraSelect);
            const checked = ['scrap', 'offcut', 'return', 'extra'].find(function (m) {
                const r = document.getElementById('disp_choice_' + m + '_{{ $modalId }}');
                return r && r.checked;
            });
            toggleDispositionTab('{{ $modalId }}', checked || 'offcut');
        });
    });
</script>
