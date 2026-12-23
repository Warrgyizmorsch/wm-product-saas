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
    $scrapMats = $scrappableMats->map(function ($m) use ($scrapAllow, $opMatSvc, $op, $fmtQ) {
        $pid = (int) $m['id'];
        $a = $scrapAllow[$pid] ?? null;
        $logged = $op instanceof \App\Domains\Production\Models\ProductionOrderOperation ? $opMatSvc->scrapLogged($op, $pid) : 0.0;
        $issued = (float) ($m['issued_qty'] ?? 0);
        $rem = (float) ($m['remaining_qty'] ?? 0);
        $uom = $m['uom_code'] ?? '';
        $m['scrap_max'] = $issued > 0 ? $rem : '';
        $est = $a
            ? "BOM est. {$fmtQ($a['scrap_pct'])}% ({$fmtQ($a['allowed'])} {$uom})"
            : "BOM scrap: 0% (estimate)";
        $remTxt = $issued > 0 ? " · Remaining disposable: {$fmtQ($rem)} {$uom}" : '';
        $m['scrap_info'] = "{$est} · {$fmtQ($logged)} logged on this op{$remTxt}";
        return $m;
    })->values();

    // Unused: the order's lines for this operation's materials (falls back to all order reservations when op has no BOM materials)
    $opProductIds = $scrappableMats->pluck('id')->map(fn ($id) => (int) $id);
    $returnLines = $reservations->filter(fn ($r) => $opProductIds->isEmpty() || $opProductIds->contains((int) $r->product_id))->values();
    // Extra Used: ALL issued order materials (global pool, including materials issued from rework screens)
    $extraLines = $reservations->filter(fn ($r) => (float) $r->quantity_issued > 0)->values();

    $defaultTab = $scrapMats->isEmpty() ? 'offcut' : 'scrap';
    $firstMat = $scrappableMats->first();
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

    {{-- 2. SCRAP: all input materials on this operation (even when BOM scrap % is 0%), capped only by remaining disposable qty --}}
    <div id="disp_panel_scrap_{{ $modalId }}" class="disp-panel {{ $defaultTab === 'scrap' ? '' : 'd-none' }}">
        @if($scrapMats->isEmpty())
            <div class="alert alert-light border fs-12 mb-0" id="disp_noscrap_{{ $modalId }}">
                <i class="feather-info text-primary me-1"></i>This operation has no input materials.
            </div>
        @else
            <form method="POST" action="{{ route('production.mes.scrap', $op->id) }}" id="disp_form_scrap_{{ $modalId }}">
                @csrf
                <input type="hidden" name="measurement_type" value="direct">
                <div class="row g-2.5 text-start">
                    <div class="col-md-6">
                        <x-ui.odoo-form-ui type="select" label="Material" name="product_id" :required="true" :searchable="false" class="disp-mat-select" onchange="onDispScrapChange('{{ $modalId }}', this)">
                            @foreach($scrapMats as $idx => $mat)
                                <option value="{{ $mat['id'] }}" data-max="{{ $mat['scrap_max'] }}" data-uom="{{ $mat['uom_code'] ?? '' }}" data-info="{{ $mat['scrap_info'] }}" {{ $idx === 0 ? 'selected' : '' }}>
                                    {{ $mat['name'] }}
                                </option>
                            @endforeach
                        </x-ui.odoo-form-ui>
                    </div>
                    <div class="col-md-6">
                        <x-ui.odoo-form-ui type="input" inputType="number" label="Scrap quantity ({{ $scrapMats->first()['uom_code'] ?? '' }})" name="quantity" id="disp_scrap_qty_{{ $modalId }}" step="any" min="0.0001" :max="$scrapMats->first()['scrap_max'] !== '' ? $scrapMats->first()['scrap_max'] : null" :required="true" />
                    </div>
                    <div class="col-12">
                        <div class="p-2 rounded bg-light border fs-11 font-monospace" id="disp_scrap_info_{{ $modalId }}">{{ $scrapMats->first()['scrap_info'] }}</div>
                    </div>
                </div>
            </form>
        @endif
    </div>

    {{-- 3. OFFCUT: material + size; measurement type and warehouse are filled in --}}
    <div id="disp_panel_offcut_{{ $modalId }}" class="disp-panel {{ $defaultTab === 'offcut' ? '' : 'd-none' }}">
        @if($scrappableMats->isEmpty())
            <div class="alert alert-light border fs-12 mb-0"><i class="feather-info text-primary me-1"></i>This operation has no materials.</div>
        @else
            <form method="POST" action="{{ route('production.mes.remnant', $op->id) }}" id="disp_form_offcut_{{ $modalId }}">
                @csrf
                <input type="hidden" name="measurement_type" id="disp_offcut_type_{{ $modalId }}" value="{{ $firstMat['measurement_type'] ?? 'linear' }}">
                <input type="hidden" name="warehouse_id" id="disp_offcut_wh_{{ $modalId }}" value="{{ $firstMat['warehouse_id'] ?? '' }}">
                <div class="row g-2.5 text-start">
                    <div class="col-md-12">
                        <x-ui.odoo-form-ui type="select" label="Material" name="product_id" :required="true" :searchable="false" class="disp-mat-select" onchange="onDispOffcutChange('{{ $modalId }}', this)">
                            @foreach($scrappableMats as $idx => $mat)
                                <option value="{{ $mat['id'] }}"
                                    data-measurement-type="{{ $mat['measurement_type'] ?? 'linear' }}"
                                    data-balance-text="{{ $mat['balance_text'] ?? '' }}"
                                    data-warehouse-id="{{ $mat['warehouse_id'] ?? '' }}"
                                    {{ $idx === 0 ? 'selected' : '' }}>
                                    {{ $mat['name'] }}
                                </option>
                            @endforeach
                        </x-ui.odoo-form-ui>
                    </div>

                    <div class="col-12">
                        <div class="p-2 rounded bg-light border fs-11 font-monospace" id="disp_offcut_balance_{{ $modalId }}">{{ $firstMat['balance_text'] ?? 'No issue history' }}</div>
                    </div>

                    {{-- size fields: only the group of the material's measurement type is shown and sent --}}
                    <div class="col-md-6 disp-field-group disp-linear-field-{{ $modalId }}-offcut">
                        <x-ui.odoo-form-ui type="input" inputType="number" label="Off-cut length (mm)" name="length" step="0.1" min="0.01" />
                    </div>
                    <div class="col-md-6 disp-field-group disp-linear-field-{{ $modalId }}-offcut">
                        <x-ui.odoo-form-ui type="input" inputType="number" label="Pieces" name="pieces" value="1" min="1" />
                    </div>

                    <div class="col-md-4 disp-field-group disp-sheet-field-{{ $modalId }}-offcut d-none">
                        <x-ui.odoo-form-ui type="input" inputType="number" label="Length (mm)" name="length" step="0.1" min="0.01" />
                    </div>
                    <div class="col-md-4 disp-field-group disp-sheet-field-{{ $modalId }}-offcut d-none">
                        <x-ui.odoo-form-ui type="input" inputType="number" label="Width (mm)" name="width" step="0.1" min="0.01" />
                    </div>
                    <div class="col-md-4 disp-field-group disp-sheet-field-{{ $modalId }}-offcut d-none">
                        <x-ui.odoo-form-ui type="input" inputType="number" label="Pieces" name="pieces" value="1" min="1" />
                    </div>

                    <div class="col-md-6 disp-field-group disp-weight-field-{{ $modalId }}-offcut d-none">
                        <x-ui.odoo-form-ui type="input" inputType="number" label="Weight (kg)" name="weight" step="0.001" min="0.01" />
                        <input type="hidden" name="weight_unit" value="kg">
                    </div>

                    <div class="col-md-6 disp-field-group disp-count-field-{{ $modalId }}-offcut d-none">
                        <x-ui.odoo-form-ui type="input" inputType="number" label="Pieces" name="pieces" value="1" min="1" />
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
                        <x-ui.odoo-form-ui type="select" label="Material" name="reservation_id" id="disp_return_res_{{ $modalId }}" :required="true" :searchable="false" onchange="onDispReturnResChange('{{ $modalId }}', this)">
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
                        <x-ui.odoo-form-ui type="select" label="Material" name="product_id" id="disp_extra_mat_{{ $modalId }}" :required="true" :searchable="false" onchange="onDispExtraMatChange('{{ $modalId }}', this)">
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

        window.onDispScrapChange = function (modalId, selectEl) {
            const opt = selectEl.options[selectEl.selectedIndex];
            if (!opt) return;
            const qty = document.getElementById('disp_scrap_qty_' + modalId);
            if (qty) {
                const maxVal = opt.getAttribute('data-max');
                if (maxVal && maxVal !== '') {
                    qty.max = maxVal;
                } else {
                    qty.removeAttribute('max');
                }
                const label = qty.closest('.col-md-6')?.querySelector('label');
                if (label) label.textContent = 'Scrap quantity (' + (opt.getAttribute('data-uom') || '') + ')';
            }
            const info = document.getElementById('disp_scrap_info_' + modalId);
            if (info) info.textContent = opt.getAttribute('data-info') || '';
        };

        window.onDispOffcutChange = function (modalId, selectEl) {
            const opt = selectEl.options[selectEl.selectedIndex];
            if (!opt) return;
            const type = opt.getAttribute('data-measurement-type') || 'linear';
            const typeInput = document.getElementById('disp_offcut_type_' + modalId);
            if (typeInput) typeInput.value = type;
            const whInput = document.getElementById('disp_offcut_wh_' + modalId);
            if (whInput) whInput.value = opt.getAttribute('data-warehouse-id') || '';
            const balance = document.getElementById('disp_offcut_balance_' + modalId);
            if (balance) balance.textContent = opt.getAttribute('data-balance-text') || 'No issue history';
            toggleDispFields(modalId, 'offcut', type);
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
        modalEl.addEventListener('show.bs.modal', function () {
            const scrapSelect = modalEl.querySelector('#disp_form_scrap_{{ $modalId }} .disp-mat-select');
            if (scrapSelect) onDispScrapChange('{{ $modalId }}', scrapSelect);
            const offcutSelect = modalEl.querySelector('#disp_form_offcut_{{ $modalId }} .disp-mat-select');
            if (offcutSelect) onDispOffcutChange('{{ $modalId }}', offcutSelect);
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
