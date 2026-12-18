@extends('layouts.duralux')

@section('title', 'New Daily Plant Log | SaaS ERP')
@section('page-title', 'Log Daily Plant Production')
@section('breadcrumb', 'New Daily Log')

@section('content')
    <div class="erp-single-panel">
        @if ($errors->any())
            <x-ui.toast :auto="true" type="error" title="Validation Failed: {{ $errors->first() }}" />
        @endif

        @php
            $productCatalogJson = $finishedProducts->mapWithKeys(fn ($p) => [
                $p->id => [
                    'id' => $p->id,
                    'name' => $p->name,
                    'bag_size_kg' => $p->effectiveBagSizeKg(),
                    'bag_product_id' => $p->bag_product_id ?? $p->resolveEmptyBagProduct()?->id,
                    'variants' => $p->variants?->map(function ($v) {
                        $stockQty = (float) ($v->warehouseStocks?->sum('quantity') ?? 0);
                        $stockMt = $v->isKgUom() ? round($stockQty / 1000.0, 4) : round($stockQty, 4);
                        $bagKg = $v->effectiveBagSizeKg();
                        $sizeText = $bagKg ? (fmod((float) $bagKg, 1.0) === 0.0 ? (int) $bagKg : $bagKg) . ' kg' : $v->name;

                        return [
                            'id' => $v->id,
                            'name' => $v->name,
                            'bag_size_kg' => $bagKg,
                            'label' => "{$sizeText} pack (Avail: " . rtrim(rtrim(number_format($stockMt, 3, '.', ''), '0'), '.') . " MT)",
                        ];
                    })->values()->all() ?? [],
                ],
            ]);
            $emptyBagsList = $emptyBags ?? collect();
            $soProductLookupJson = $salesOrders->mapWithKeys(function ($so) {
                return [
                    $so->id => $so->items->map(function ($it) {
                        $p = $it->product;
                        $headId = $p ? ($p->parent_id ?: ($p->isHeadProduct() ? $p->id : $p->id)) : $it->product_id;
                        $orderedMt = $p ? $p->toMetricTons((float) $it->quantity) : (float) $it->quantity;
                        $remainingMt = max(0.0, round($orderedMt - (float) ($it->produced_qty ?? 0), 4));

                        return [
                            'sales_order_item_id' => $it->id,
                            'product_id' => $it->product_id,
                            'head_product_id' => $headId,
                            'name' => $p?->name ?? $it->item_name,
                            'remaining_qty_mt' => $remainingMt,
                            'bag_size_kg' => $p?->effectiveBagSizeKg(),
                        ];
                    })->values()->all(),
                ];
            });
        @endphp

        <form method="POST" action="{{ route('production.logs.store') }}" id="plantLogForm">
            @csrf

            <x-ui.odoo-form-ui type="sheet">
                <div class="d-flex justify-content-between align-items-center mb-4 pb-2 border-bottom">
                    <div>
                        <h4 class="fw-bold text-dark mb-0">Daily Plant Production Log</h4>
                        <small class="text-muted">Record production per Plant, per Day (Whole Day or Per Shift). Empty bags are auto-deducted from bag size conversion.</small>
                    </div>
                    <x-ui.button :href="route('production.logs.index')" variant="light" class="border">Back to Logs</x-ui.button>
                </div>

                {{-- Plant -> Day -> Mode / Shift Header --}}
                <div class="row g-3 mb-4 pb-3 border-bottom fs-13">
                    <div class="col-md-3">
                        <x-ui.odoo-form-ui type="select" label="Plant" name="plant_id" :required="true" :errorText="$errors->first('plant_id')">
                            <option value="">Select Plant...</option>
                            @foreach($plants as $plant)
                                <option value="{{ $plant->id }}" data-warehouse-id="{{ $plant->default_warehouse_id }}" @selected(old('plant_id', $preselectedPlantId) == $plant->id)>
                                    {{ $plant->name }} ({{ $plant->code }})
                                </option>
                            @endforeach
                        </x-ui.odoo-form-ui>
                    </div>
                    <div class="col-md-2">
                        <x-ui.odoo-form-ui type="input" label="Log Date" name="log_date" inputType="date" :value="old('log_date', date('Y-m-d'))" :required="true" />
                    </div>
                    <div class="col-md-2">
                        <x-ui.odoo-form-ui type="select" label="Log Mode" name="log_mode" id="logModeSelect" :required="true">
                            <option value="daily" @selected(old('log_mode', 'daily') === 'daily')>Whole Day</option>
                            <option value="shift" @selected(old('log_mode') === 'shift')>Per Shift</option>
                        </x-ui.odoo-form-ui>
                    </div>
                    <div class="col-md-2" id="shiftWrapper" style="{{ old('log_mode') === 'shift' ? '' : 'display:none;' }}">
                        <x-ui.odoo-form-ui type="select" label="Shift" name="shift_id" id="shiftSelect">
                            <option value="">Select Shift...</option>
                            @foreach($shifts as $shift)
                                <option value="{{ $shift->id }}" @selected(old('shift_id') == $shift->id)>{{ $shift->name }} ({{ $shift->code }})</option>
                            @endforeach
                        </x-ui.odoo-form-ui>
                    </div>
                    <div class="col-md-3">
                        <x-ui.odoo-form-ui type="select" label="Warehouse" name="warehouse_id" id="headerWarehouseSelect">
                            <option value="">Use Plant / Default Warehouse</option>
                            @foreach($warehouses as $wh)
                                <option value="{{ $wh->id }}" @selected(old('warehouse_id') == $wh->id)>{{ $wh->name }}{{ $wh->is_default ? ' (Default)' : '' }}</option>
                            @endforeach
                        </x-ui.odoo-form-ui>
                    </div>
                </div>

                {{-- Product Entries --}}
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h6 class="fw-bold text-primary mb-0"><i class="feather-package me-2"></i>Produced Items (Per Product Entry)</h6>
                    <button type="button" class="btn btn-sm btn-soft-primary fw-semibold" id="addEntryBtn">
                        <i class="feather-plus me-1"></i>Add Product Entry
                    </button>
                </div>

                <div id="entriesContainer" class="d-flex flex-column gap-4">
                    {{-- Entry 0 --}}
                    <div class="card border entry-card" data-entry-index="0">
                        <div class="card-header bg-light py-2 d-flex justify-content-between align-items-center">
                            <span class="fw-bold text-dark fs-13 entry-title">Product Entry #1</span>
                            <button type="button" class="btn btn-xs btn-light border text-danger remove-entry-btn d-none">Remove</button>
                        </div>
                        <div class="card-body">
                            <div class="row g-3 mb-3">
                                <div class="col-md-3">
                                    <label class="form-label fw-semibold fs-12">Sales Order (Optional)</label>
                                    <select name="entries[0][sales_order_id]" class="form-select form-select-sm entry-so-select" data-searchable="true" data-no-ajax="true">
                                        <option value="">Direct Stock Production (No SO)</option>
                                        @foreach($salesOrders as $so)
                                            <option value="{{ $so->id }}" @selected(old('entries.0.sales_order_id', $preselectedSoId) == $so->id)>
                                                {{ $so->sales_order_number }} ({{ $so->order_date?->format('d M') }})
                                            </option>
                                        @endforeach
                                    </select>
                                    <input type="hidden" name="entries[0][sales_order_item_id]" class="entry-so-item-id" value="{{ old('entries.0.sales_order_item_id', $preselectedSoItemId) }}">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label fw-semibold fs-12">Produced / Packed Product <span class="text-danger">*</span></label>
                                    <select name="entries[0][product_id]" class="form-select form-select-sm entry-product-select" data-searchable="true" data-no-ajax="true" required>
                                        <option value="">Select Product...</option>
                                        @foreach($finishedProducts as $fp)
                                            <option value="{{ $fp->id }}" data-bag-kg="{{ $fp->effectiveBagSizeKg() }}" data-bag-rm="{{ $fp->bag_product_id ?? $fp->resolveEmptyBagProduct()?->id }}" @selected(old('entries.0.product_id') == $fp->id)>
                                                {{ $fp->name }}
                                            </option>
                                        @endforeach
                                    </select>
                                    <div class="fs-11 text-muted entry-so-item-hint mt-1"></div>
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label fw-semibold fs-12">Supervisor Name <span class="text-danger">*</span></label>
                                    <input type="text" name="entries[0][supervisor_name]" class="form-control form-control-sm" value="{{ old('entries.0.supervisor_name') }}" placeholder="Supervisor on duty" required>
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label fw-semibold fs-12">Produced Qty (MT) <span class="text-danger">*</span></label>
                                    <input type="number" step="0.0001" min="0.0001" name="entries[0][produced_qty_mt]" class="form-control form-control-sm entry-produced-mt" value="{{ old('entries.0.produced_qty_mt') }}" placeholder="e.g., 2.500" required>
                                    <div class="fs-11 fw-semibold text-success mt-1 entry-bag-conversion-preview"></div>
                                </div>
                            </div>

                            <div class="row g-3 mb-3">
                                <div class="col-md-2">
                                    <label class="form-label fw-semibold fs-12">Running Hours <span class="text-danger">*</span></label>
                                    <input type="number" step="0.01" min="0" max="24" name="entries[0][running_hours]" class="form-control form-control-sm" value="{{ old('entries.0.running_hours', '8') }}" required>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label fw-semibold fs-12">Units Consumed (kWh)</label>
                                    <input type="number" step="0.01" min="0" name="entries[0][units_consumed]" class="form-control form-control-sm" value="{{ old('entries.0.units_consumed', '0') }}" placeholder="Electricity units">
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label fw-semibold fs-12">Labor Mode</label>
                                    <select name="entries[0][labor_type]" class="form-select form-select-sm entry-labor-type" data-searchable="true" data-no-ajax="true">
                                        <option value="count" @selected(old('entries.0.labor_type', 'count') === 'count')>No. of Laborers</option>
                                        <option value="cost" @selected(old('entries.0.labor_type') === 'cost')>Labor Cost</option>
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label fw-semibold fs-12">Labor Count / Cost <span class="text-danger">*</span></label>
                                    <input type="number" step="0.01" min="0" name="entries[0][labor_value]" class="form-control form-control-sm entry-labor-value" value="{{ old('entries.0.labor_value', '0') }}" required>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label fw-semibold fs-12">How It Is Packed</label>
                                    <input type="text" name="entries[0][packing_type]" class="form-control form-control-sm entry-packing-type" value="{{ old('entries.0.packing_type', 'Manual') }}" placeholder="Manual / Machine / Loose">
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label fw-semibold fs-12">Bag Size (kg)</label>
                                    <input type="number" step="0.01" min="0" name="entries[0][bag_size_kg]" class="form-control form-control-sm entry-bag-size" value="{{ old('entries.0.bag_size_kg') }}" placeholder="e.g., 5, 25, 50">
                                </div>
                            </div>

                            <div class="row g-3 mb-3">
                                <div class="col-md-4">
                                    <label class="form-label fw-semibold fs-12">Empty Bag Raw Material (Auto-Consumed)</label>
                                    <select name="entries[0][bag_product_id]" class="form-select form-select-sm entry-bag-product-select" data-searchable="true" data-no-ajax="true">
                                        <option value="">Auto-resolve from bag size / none</option>
                                        @foreach($emptyBagsList as $bag)
                                            <option value="{{ $bag->id }}" data-bag-kg="{{ $bag->effectiveBagSizeKg() }}" @selected(old('entries.0.bag_product_id') == $bag->id)>
                                                {{ $bag->name }} ({{ $bag->sku }})
                                            </option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label fw-semibold fs-12">Batch Number</label>
                                    <input type="text" name="entries[0][batch_number]" class="form-control form-control-sm font-monospace" value="{{ old('entries.0.batch_number') }}" placeholder="Auto-generated if blank">
                                </div>
                                <div class="col-md-5">
                                    <label class="form-label fw-semibold fs-12">Remarks</label>
                                    <input type="text" name="entries[0][remarks]" class="form-control form-control-sm" value="{{ old('entries.0.remarks') }}" placeholder="Optional production remarks...">
                                </div>
                            </div>

                            {{-- Raw Materials / Input Finished Goods Used --}}
                            <div class="border-top pt-3">
                                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                                    <div class="d-flex flex-wrap align-items-center gap-2">
                                        <span class="fw-bold fs-12 text-dark">Items Used (Raw Materials / Master Finished Goods) <span class="text-danger">*</span></span>
                                        <div style="min-width: 175px;">
                                            <select name="entries[0][rm_input_mode]" class="form-select form-select-sm entry-rm-mode" data-searchable="true" data-no-ajax="true">
                                                <option value="percentage" @selected(old('entries.0.rm_input_mode', 'percentage') === 'percentage')>Percentage (%)</option>
                                                <option value="fixed_kg" @selected(old('entries.0.rm_input_mode') === 'fixed_kg')>Fixed Quantity (kg)</option>
                                            </select>
                                        </div>
                                        <span class="badge bg-light text-dark border fs-11 text-nowrap entry-rm-total-badge">Total: 0%</span>
                                    </div>
                                    <button type="button" class="btn btn-xs btn-light border text-nowrap add-rm-btn">+ Add Item Used</button>
                                </div>
                                <div class="alert alert-danger py-1.5 px-2.5 fs-12 mb-2 d-none entry-rm-error"></div>
                                <div class="rm-rows d-flex flex-column gap-2">
                                    <div class="row g-2 align-items-center rm-row">
                                        <div class="col-md-4">
                                            <select name="entries[0][raw_materials][0][product_id]" class="form-select form-select-sm entry-rm-product" data-searchable="true" data-no-ajax="true" required>
                                                <option value="">Select Raw Material / Finished Good...</option>
                                                @if($rawMaterials->isNotEmpty())
                                                    <optgroup label="Raw Materials">
                                                        @foreach($rawMaterials as $rm)
                                                            <option value="{{ $rm->id }}">{{ $rm->name }} ({{ $rm->sku }})</option>
                                                        @endforeach
                                                    </optgroup>
                                                @endif
                                                @if($finishedProducts->isNotEmpty())
                                                    <optgroup label="Finished Goods (Master / Header)">
                                                        @foreach($finishedProducts as $fp)
                                                            <option value="{{ $fp->id }}">{{ $fp->name }} ({{ $fp->sku }})</option>
                                                        @endforeach
                                                    </optgroup>
                                                @endif
                                            </select>
                                        </div>
                                        <div class="col-md-3 entry-rm-variant-wrap d-none">
                                            <select name="entries[0][raw_materials][0][consume_variant_id]" class="form-select form-select-sm entry-rm-variant" data-searchable="true" data-no-ajax="true">
                                                <option value="">Auto-select Pack (by qty/stock)</option>
                                            </select>
                                        </div>
                                        <div class="col-md-2">
                                            <input type="number" step="0.01" min="0.01" name="entries[0][raw_materials][0][input_value]" class="form-control form-control-sm entry-rm-value" placeholder="Percentage (%)" required>
                                        </div>
                                        <div class="col-md-2">
                                            <span class="fs-11 text-muted entry-rm-calc-preview"></span>
                                        </div>
                                        <div class="col-md-1 text-end">
                                            <button type="button" class="btn btn-xs btn-light border text-danger remove-rm-btn d-none">Remove</button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="mt-4">
                    <x-ui.odoo-form-ui type="textarea" label="Day / Shift Notes" name="notes" :value="old('notes')" placeholder="Optional day-level shift or plant notes..." />
                </div>

                <div class="mt-4 pt-3 border-top d-flex justify-content-end gap-2">
                    <x-ui.button :href="route('production.logs.index')" variant="light" class="border">Cancel</x-ui.button>
                    <x-ui.button type="submit" variant="primary" icon="feather-save">Save Daily Log &amp; Update Stock</x-ui.button>
                </div>
            </x-ui.odoo-form-ui>
        </form>
    </div>
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const productMeta = @json($productCatalogJson);
    const soProductLookup = @json($soProductLookupJson);
    const plantLogForm = document.getElementById('plantLogForm');
    const logModeSelect = document.getElementById('logModeSelect');
    const shiftWrapper = document.getElementById('shiftWrapper');
    const shiftSelect = document.getElementById('shiftSelect');
    const entriesContainer = document.getElementById('entriesContainer');
    let nextEntryIndex = 1;

    function syncShiftVisibility() {
        const isShift = logModeSelect.value === 'shift';
        shiftWrapper.style.display = isShift ? '' : 'none';
        if (shiftSelect) {
            shiftSelect.required = isShift && shiftSelect.options.length > 1;
        }
    }
    logModeSelect.addEventListener('change', syncShiftVisibility);
    if (window.jQuery) {
        window.jQuery(logModeSelect).on('change', syncShiftVisibility);
    }
    syncShiftVisibility();

    function autoSelectBagForSize(card) {
        const bagKg = parseFloat(card.querySelector('.entry-bag-size').value || '0');
        const bagRmSelect = card.querySelector('.entry-bag-product-select');
        if (!bagRmSelect || !(bagKg > 0)) return;

        let matchedValue = '';
        Array.from(bagRmSelect.options).forEach(opt => {
            const optKg = parseFloat(opt.dataset.bagKg || '0');
            if (optKg > 0 && Math.abs(optKg - bagKg) < 0.01) {
                matchedValue = opt.value;
            }
        });

        if (matchedValue) {
            bagRmSelect.value = matchedValue;
            if (window.jQuery && window.jQuery(bagRmSelect).hasClass('select2-hidden-accessible')) {
                window.jQuery(bagRmSelect).trigger('change.select2');
            }
        }
    }

    function updateBagPreview(card) {
        const mt = parseFloat(card.querySelector('.entry-produced-mt').value || '0');
        const packing = (card.querySelector('.entry-packing-type').value || '').trim().toLowerCase();
        const bagKg = parseFloat(card.querySelector('.entry-bag-size').value || '0');
        const preview = card.querySelector('.entry-bag-conversion-preview');
        if (mt > 0) {
            const kg = (mt * 1000).toLocaleString(undefined, { maximumFractionDigits: 1 });
            if (bagKg > 0 && packing !== 'loose') {
                const bags = ((mt * 1000) / bagKg).toFixed(1).replace(/\.0$/, '');
                preview.textContent = `${kg} kg = ${bags} bags (empty bags auto-deducted)`;
            } else {
                preview.textContent = `${kg} kg`;
            }
        } else {
            preview.textContent = '';
        }
        updateRawMaterialSummary(card);
    }

    function updateRawMaterialSummary(card) {
        const modeSelect = card.querySelector('.entry-rm-mode');
        const mode = modeSelect ? modeSelect.value : 'percentage';
        const producedMt = parseFloat(card.querySelector('.entry-produced-mt').value || '0');
        const badge = card.querySelector('.entry-rm-total-badge');
        const errBox = card.querySelector('.entry-rm-error');
        let total = 0;
        let hasAnyRow = false;

        card.querySelectorAll('.rm-row').forEach(row => {
            const prodSel = row.querySelector('.entry-rm-product');
            const valInput = row.querySelector('.entry-rm-value');
            const calcEl = row.querySelector('.entry-rm-calc-preview');
            if (!valInput) return;

            valInput.placeholder = mode === 'percentage' ? 'Percentage (%)' : 'Fixed Qty (kg)';
            const val = parseFloat(valInput.value || '0');
            if ((prodSel && prodSel.value) || val > 0) {
                hasAnyRow = true;
            }
            if (val > 0) {
                total += val;
                if (calcEl) {
                    if (mode === 'percentage') {
                        const calcMt = producedMt > 0 ? (producedMt * (val / 100)) : 0;
                        const calcKg = calcMt * 1000;
                        calcEl.textContent = producedMt > 0 ? `= ${calcKg.toFixed(1).replace(/\.0$/, '')} kg (${calcMt.toFixed(3)} MT)` : '';
                    } else {
                        const calcMt = val / 1000;
                        calcEl.textContent = `= ${calcMt.toFixed(4).replace(/0+$/, '').replace(/\.$/, '')} MT`;
                    }
                }
            } else if (calcEl) {
                calcEl.textContent = '';
            }
        });

        if (badge) {
            if (mode === 'percentage') {
                const formatted = total.toFixed(2).replace(/\.?0+$/, '');
                const isValid = !hasAnyRow || Math.abs(total - 100) <= 0.01;
                badge.textContent = `Total: ${formatted || 0}%${hasAnyRow ? ' (must equal 100%)' : ''}`;
                badge.className = `badge border fs-11 entry-rm-total-badge ${!hasAnyRow ? 'bg-light text-dark' : (isValid ? 'bg-soft-success text-success border-success' : 'bg-soft-danger text-danger border-danger')}`;
            } else {
                const totalMt = (total / 1000).toFixed(4).replace(/0+$/, '').replace(/\.$/, '');
                badge.textContent = `Total: ${total.toFixed(2).replace(/\.?0+$/, '') || 0} kg (${totalMt || 0} MT)`;
                badge.className = 'badge bg-light text-dark border fs-11 entry-rm-total-badge';
            }
        }
        if (errBox && (!hasAnyRow || mode !== 'percentage' || Math.abs(total - 100) <= 0.01)) {
            errBox.classList.add('d-none');
            errBox.textContent = '';
        }
    }

    function syncRmRowVariantOptions(row) {
        const prodSel = row.querySelector('.entry-rm-product');
        const varWrap = row.querySelector('.entry-rm-variant-wrap');
        const varSel = row.querySelector('.entry-rm-variant');
        if (!prodSel || !varWrap || !varSel) return;

        const meta = productMeta[String(prodSel.value || '')];
        if (meta && Array.isArray(meta.variants) && meta.variants.length > 0) {
            const currentVal = varSel.value;
            let opts = '<option value="">Auto-select Pack (by qty/stock)</option>';
            meta.variants.forEach(v => {
                const sel = String(currentVal) === String(v.id) ? 'selected' : '';
                opts += `<option value="${v.id}" ${sel}>${v.label}</option>`;
            });
            varSel.innerHTML = opts;
            varWrap.classList.remove('d-none');
            if (window.erpSearchableSelect) window.erpSearchableSelect.enhance(varSel);
            if (window.jQuery && window.jQuery(varSel).hasClass('select2-hidden-accessible')) {
                window.jQuery(varSel).trigger('change.select2');
            }
        } else {
            varSel.innerHTML = '<option value="">Auto-select Pack (by qty/stock)</option>';
            varSel.value = '';
            varWrap.classList.add('d-none');
        }
    }

    function bindRmRowEvents(card, row) {
        syncRmRowVariantOptions(row);
    }

    function stripSelect2Clones(root) {
        root.querySelectorAll('.select2-container').forEach(el => el.remove());
        root.querySelectorAll('select').forEach(sel => {
            sel.classList.remove('select2-hidden-accessible');
            sel.removeAttribute('data-select2-id');
            sel.removeAttribute('tabindex');
            sel.removeAttribute('aria-hidden');
            sel.querySelectorAll('option, optgroup').forEach(o => o.removeAttribute('data-select2-id'));
            delete sel.dataset.erpSearch;
            sel.style.display = '';
        });
    }

    function bindCardEvents(card) {
        const prodSelect = card.querySelector('.entry-product-select');
        const bagInput = card.querySelector('.entry-bag-size');
        const bagRmSelect = card.querySelector('.entry-bag-product-select');
        const mtInput = card.querySelector('.entry-produced-mt');
        const packInput = card.querySelector('.entry-packing-type');
        const soSelect = card.querySelector('.entry-so-select');
        const soItemInput = card.querySelector('.entry-so-item-id');
        const soHint = card.querySelector('.entry-so-item-hint');
        const rmModeSelect = card.querySelector('.entry-rm-mode');

        function handleProductChange() {
            const selectedProdId = String(prodSelect.value || '');
            const activeSoId = String(soSelect.value || '');

            if (activeSoId && selectedProdId) {
                const soItems = soProductLookup[activeSoId] || card._activeSoItems || [];
                const matchedItem = soItems.find(it =>
                    String(it.head_product_id || '') === selectedProdId || String(it.product_id || '') === selectedProdId
                );

                if (!matchedItem) {
                    soSelect.value = '';
                    soItemInput.value = '';
                    soHint.textContent = '';
                    card._activeSoItems = [];
                    if (window.jQuery && window.jQuery(soSelect).hasClass('select2-hidden-accessible')) {
                        window.jQuery(soSelect).trigger('change.select2');
                    }
                } else {
                    soItemInput.value = matchedItem.sales_order_item_id;
                    soHint.textContent = `Target: ${matchedItem.name} — Remaining ${matchedItem.remaining_qty_mt} MT`;
                }
            } else if (!selectedProdId && !activeSoId) {
                soItemInput.value = '';
                soHint.textContent = '';
            }

            const meta = productMeta[selectedProdId];
            if (meta) {
                if (meta.bag_size_kg && !bagInput.value) {
                    bagInput.value = meta.bag_size_kg;
                    autoSelectBagForSize(card);
                }
                if (meta.bag_product_id && !bagRmSelect.value) {
                    bagRmSelect.value = meta.bag_product_id;
                    if (window.jQuery && window.jQuery(bagRmSelect).hasClass('select2-hidden-accessible')) {
                        window.jQuery(bagRmSelect).trigger('change.select2');
                    }
                }
            }
            updateBagPreview(card);
        }

        prodSelect.addEventListener('change', handleProductChange);

        bagInput.addEventListener('input', () => {
            autoSelectBagForSize(card);
            updateBagPreview(card);
        });
        [mtInput, packInput].forEach(el => el.addEventListener('input', () => updateBagPreview(card)));

        if (rmModeSelect) {
            rmModeSelect.addEventListener('change', () => updateRawMaterialSummary(card));
        }

        card.querySelectorAll('.rm-row').forEach(row => bindRmRowEvents(card, row));

        function handleSoChange() {
            const soId = soSelect.value;
            soItemInput.value = '';
            soHint.textContent = '';
            card._activeSoItems = [];
            if (!soId) return;

            fetch(`{{ route('production.logs.so-items') }}?sales_order_id=${soId}`)
                .then(r => r.json())
                .then(data => {
                    const items = data.items || [];
                    card._activeSoItems = items;
                    if (!items.length) return;
                    const first = items[0];
                    soItemInput.value = first.sales_order_item_id;
                    soHint.textContent = `Target: ${first.name} — Remaining ${first.remaining_qty_mt} MT`;
                    const targetProdId = first.head_product_id || first.product_id;
                    if (targetProdId) {
                        prodSelect.value = String(targetProdId);
                        if (window.jQuery && window.jQuery(prodSelect).hasClass('select2-hidden-accessible')) {
                            window.jQuery(prodSelect).trigger('change.select2');
                        }
                    }
                    if (first.bag_size_kg) {
                        bagInput.value = first.bag_size_kg;
                        autoSelectBagForSize(card);
                    }
                    updateBagPreview(card);
                });
        }
        soSelect.addEventListener('change', handleSoChange);

        const laborTypeSelect = card.querySelector('.entry-labor-type');
        const laborValInput = card.querySelector('.entry-labor-value');
        if (laborTypeSelect && laborValInput) {
            const syncLaborMode = () => {
                laborValInput.placeholder = laborTypeSelect.value === 'cost' ? 'Labor Cost' : 'No. of Workers';
            };
            syncLaborMode();
            laborTypeSelect.addEventListener('change', function () {
                laborValInput.value = '0';
                syncLaborMode();
            });
        }

    }

    if (entriesContainer && !entriesContainer.dataset.delegatedBound) {
        entriesContainer.dataset.delegatedBound = '1';

        entriesContainer.addEventListener('change', function (e) {
            const target = e.target;
            const card = target.closest('.entry-card');
            if (!card) return;

            if (target.classList.contains('entry-rm-product')) {
                const row = target.closest('.rm-row');
                if (row) syncRmRowVariantOptions(row);
                updateRawMaterialSummary(card);
            } else if (target.classList.contains('entry-rm-variant') || target.classList.contains('entry-rm-mode')) {
                updateRawMaterialSummary(card);
            }
        });

        entriesContainer.addEventListener('input', function (e) {
            const target = e.target;
            const card = target.closest('.entry-card');
            if (!card) return;

            if (target.classList.contains('entry-rm-value')) {
                updateRawMaterialSummary(card);
            }
        });

        entriesContainer.addEventListener('click', function (e) {
            const addBtn = e.target.closest('.add-rm-btn');
            if (addBtn) {
                const card = addBtn.closest('.entry-card');
                if (!card) return;
                const rowsWrap = card.querySelector('.rm-rows');
                const rowCount = rowsWrap.querySelectorAll('.rm-row').length;
                const clone = rowsWrap.querySelector('.rm-row').cloneNode(true);
                stripSelect2Clones(clone);
                clone.querySelectorAll('select, input').forEach(el => {
                    el.name = el.name.replace(/raw_materials\]\[\d+\]/, `raw_materials][${rowCount}]`);
                    el.required = false;
                    el.value = '';
                });
                const varWrap = clone.querySelector('.entry-rm-variant-wrap');
                if (varWrap) varWrap.classList.add('d-none');
                const calcEl = clone.querySelector('.entry-rm-calc-preview');
                if (calcEl) calcEl.textContent = '';
                const rmBtn = clone.querySelector('.remove-rm-btn');
                if (rmBtn) rmBtn.classList.remove('d-none');
                bindRmRowEvents(card, clone);
                rowsWrap.appendChild(clone);
                if (window.erpSearchableSelect) window.erpSearchableSelect.enhance(clone);
                updateRawMaterialSummary(card);
                return;
            }

            const removeBtn = e.target.closest('.remove-rm-btn');
            if (removeBtn) {
                const card = removeBtn.closest('.entry-card');
                const row = removeBtn.closest('.rm-row');
                if (row && card && card.querySelectorAll('.rm-row').length > 1) {
                    row.remove();
                    updateRawMaterialSummary(card);
                }
            }
        });

        if (window.jQuery) {
            window.jQuery(entriesContainer).on('select2:select select2:clear', 'select', function () {
                const sel = this;
                if (sel.dataset.erpSearch !== '1') {
                    sel.dispatchEvent(new Event('change', { bubbles: true }));
                }
                const row = sel.closest('.rm-row');
                const card = sel.closest('.entry-card');
                if (sel.classList.contains('entry-rm-product') && row && card) {
                    syncRmRowVariantOptions(row);
                    updateRawMaterialSummary(card);
                }
            });
        }
    }

    const firstCard = entriesContainer.querySelector('.entry-card');
    bindCardEvents(firstCard);

    if (firstCard.querySelector('.entry-so-select').value) {
        firstCard.querySelector('.entry-so-select').dispatchEvent(new Event('change'));
    }

    document.getElementById('addEntryBtn').addEventListener('click', function () {
        const clone = firstCard.cloneNode(true);
        stripSelect2Clones(clone);
        const idx = nextEntryIndex++;
        clone.dataset.entryIndex = idx;
        clone.querySelector('.entry-title').textContent = `Product Entry #${idx + 1}`;
        clone.querySelectorAll('select, input, textarea').forEach(el => {
            if (el.name) el.name = el.name.replace(/entries\[\d+\]/, `entries[${idx}]`);
            if (el.tagName === 'INPUT' && el.type !== 'hidden') {
                if (el.classList.contains('entry-packing-type')) {
                    el.value = 'Manual';
                } else if (el.classList.contains('entry-labor-value')) {
                    el.value = '0';
                } else {
                    el.value = '';
                }
            } else if (el.tagName === 'SELECT') {
                el.selectedIndex = 0;
            }
        });
        clone.querySelector('.entry-bag-conversion-preview').textContent = '';
        clone.querySelector('.entry-so-item-hint').textContent = '';
        const errBox = clone.querySelector('.entry-rm-error');
        if (errBox) {
            errBox.classList.add('d-none');
            errBox.textContent = '';
        }
        const rmRows = clone.querySelector('.rm-rows');
        while (rmRows.children.length > 1) rmRows.lastElementChild.remove();
        const firstCalc = rmRows.querySelector('.entry-rm-calc-preview');
        if (firstCalc) firstCalc.textContent = '';
        const firstVarWrap = rmRows.querySelector('.entry-rm-variant-wrap');
        if (firstVarWrap) firstVarWrap.classList.add('d-none');

        const removeBtn = clone.querySelector('.remove-entry-btn');
        removeBtn.classList.remove('d-none');
        removeBtn.addEventListener('click', () => clone.remove());

        bindCardEvents(clone);
        updateRawMaterialSummary(clone);
        entriesContainer.appendChild(clone);
        if (window.erpSearchableSelect) window.erpSearchableSelect.enhance(clone);
    });

    plantLogForm.addEventListener('submit', function (e) {
        let firstInvalidCard = null;
        entriesContainer.querySelectorAll('.entry-card').forEach((card, cardIdx) => {
            const mode = card.querySelector('.entry-rm-mode')?.value || 'percentage';
            const errBox = card.querySelector('.entry-rm-error');

            let pctSum = 0;
            let validCount = 0;
            let hasIncompleteRow = false;

            card.querySelectorAll('.rm-row').forEach(row => {
                const prodId = row.querySelector('.entry-rm-product')?.value || '';
                const val = parseFloat(row.querySelector('.entry-rm-value')?.value || '0');
                if (prodId !== '' || val > 0) {
                    if (prodId === '' || !(val > 0)) {
                        hasIncompleteRow = true;
                    } else {
                        validCount++;
                        pctSum += val;
                    }
                }
            });

            let errorText = '';
            if (validCount === 0 && !hasIncompleteRow) {
                errorText = `Product Entry #${cardIdx + 1}: Please enter at least one raw material or input finished good.`;
            } else if (hasIncompleteRow) {
                errorText = `Product Entry #${cardIdx + 1}: Select an input item and enter a quantity/percentage greater than 0 for every row.`;
            } else if (mode === 'percentage' && Math.abs(pctSum - 100) > 0.01) {
                const formatted = pctSum.toFixed(2).replace(/\.?0+$/, '');
                errorText = `Product Entry #${cardIdx + 1}: Raw material percentages must total 100% (currently ${formatted}%).`;
            }

            if (errorText) {
                e.preventDefault();
                if (errBox) {
                    errBox.textContent = errorText;
                    errBox.classList.remove('d-none');
                }
                if (!firstInvalidCard) firstInvalidCard = card;
            } else if (errBox) {
                errBox.classList.add('d-none');
            }
        });

        if (firstInvalidCard) {
            firstInvalidCard.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
    });
});
</script>
@endpush
