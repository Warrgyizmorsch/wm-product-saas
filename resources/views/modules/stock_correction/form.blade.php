@extends('layouts.duralux')

@section('title', __('stock_correction.stock_corrections') . ' | SaaS ERP')
@section('page-title', __('stock_correction.stock_corrections'))
@section('breadcrumb', $correction ? $correction->correction_number : __('stock_correction.new'))

@section('page-actions')
    <div class="d-flex align-items-center gap-2">
        <x-ui.button :href="$correction ? route('stock-corrections.show', $correction->id) : route('stock-corrections.index')" variant="light" class="border">
            Back to List
        </x-ui.button>
    </div>
@endsection

@php
    $c = $correction;
    $initWarehouseId = old('warehouse_id', $c?->warehouse_id ?? ($warehouses->first()?->id ?? ''));
    $initSourceType = old('source_type', $c?->source_type ?? '');
    $initSourceId = old('source_id', $c?->source_id ?? '');
    $initFromId = old('from_product_id', $c?->from_product_id ?? '');
    $initToId = old('to_product_id', $c?->to_product_id ?? '');
    $initQty = old('from_quantity', $c ? (float) $c->from_quantity : '');
    $initToQty = old('to_quantity', $c ? (float) $c->to_quantity : '');
    $initProcess = (bool) old('process_required', $c?->process_required ?? false);
@endphp

@section('content')
<div class="erp-single-panel">
    @if(session('error'))
        <x-ui.toast :auto="true" type="error" :title="session('error')" />
    @endif
    @if($errors->any())
        <x-ui.toast :auto="true" type="error" :title="$errors->first()" />
    @endif

    <form method="POST" action="{{ $c ? route('stock-corrections.update', $c->id) : route('stock-corrections.store') }}" id="stockCorrectionForm" class="odoo-sheet">
        @csrf
        @if($c) @method('PUT') @endif

        <x-ui.odoo-form-ui type="sheet">
            <div class="d-flex justify-content-between align-items-center mb-4 pb-3 border-bottom flex-wrap gap-2">
                <div>
                    <h4 class="fw-bold text-dark mb-1">{{ $c ? $c->correction_number : __('stock_correction.new') }}</h4>
                    <p class="text-muted fs-12 mb-0">
                        Convert or repack available inventory in a warehouse between Raw Materials and Finished Good pack variants. References are optional.
                    </p>
                </div>
                <span class="badge bg-soft-primary text-primary px-3 py-1.5 fs-12">
                    {{ $c ? __('stock_correction.status_' . $c->status) : 'New Draft' }}
                </span>
            </div>

            {{-- Section 1: Warehouse & Optional Reference --}}
            <div class="row g-3 mb-4 pb-3 border-bottom">
                <div class="col-md-5">
                    <label class="form-label fs-12 fw-semibold">Source Warehouse <span class="text-danger">*</span></label>
                    <select name="warehouse_id" id="scWarehouseSelect" class="form-select form-select-sm" data-searchable="true" data-no-ajax="true" required>
                        @foreach($warehouses as $w)
                            <option value="{{ $w->id }}" @selected((string) $initWarehouseId === (string) $w->id)>
                                {{ $w->name }}{{ $w->is_default ? ' (Default)' : '' }}
                            </option>
                        @endforeach
                    </select>
                    <div class="fs-11 text-muted mt-1" id="scWarehouseStockSummary"></div>
                </div>

                <div class="col-md-7">
                    <label class="form-label fs-12 fw-semibold">Reference Document (Optional)</label>
                    <div class="row g-2">
                        <div class="col-md-5">
                            <select name="source_type" id="scSourceTypeSelect" class="form-select form-select-sm" data-no-search>
                                <option value="">None (Direct Stock Correction)</option>
                                <option value="sales_order" @selected($initSourceType === 'sales_order')>Sales Order (Production)</option>
                                <option value="plant_log" @selected($initSourceType === 'plant_log')>Daily Plant Log</option>
                                <option value="vendor_bill" @selected($initSourceType === 'vendor_bill')>Purchase Invoice</option>
                            </select>
                        </div>
                        <div class="col-md-7 @if($initSourceType === '') d-none @endif" id="scSourceIdWrap">
                            <select name="source_id" id="scSourceIdSelect" class="form-select form-select-sm" data-searchable="true" data-no-ajax="true">
                                <option value="">Select Reference...</option>
                            </select>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Section 2: From Product (Stock Validated) -> To Product --}}
            <div class="row g-3 mb-4 pb-3 border-bottom">
                <div class="col-md-6">
                    <label class="form-label fs-12 fw-semibold">{{ __('stock_correction.from_product') }} (In Stock Only) <span class="text-danger">*</span></label>
                    <select name="from_product_id" id="scFromProductSelect" class="form-select form-select-sm @error('from_product_id') is-invalid @enderror" data-searchable="true" data-no-ajax="true" required>
                        <option value="">Select Product with Available Stock...</option>
                    </select>
                    @error('from_product_id')
                        <div class="invalid-feedback d-block">{{ $message }}</div>
                    @enderror
                    <div class="mt-2" id="scAvailableStockBadge"></div>
                </div>

                <div class="col-md-6">
                    <label class="form-label fs-12 fw-semibold">{{ __('stock_correction.to_product') }} <span class="text-danger">*</span></label>
                    <select name="to_product_id" id="scToProductSelect" class="form-select form-select-sm @error('to_product_id') is-invalid @enderror" data-searchable="true" data-no-ajax="true" required>
                        <option value="">Select Target Product...</option>
                    </select>
                    @error('to_product_id')
                        <div class="invalid-feedback d-block">{{ $message }}</div>
                    @enderror
                    <div class="fs-11 text-muted mt-2" id="scToProductMeta"></div>
                </div>
            </div>

            {{-- Section 3: Quantity Conversion & Inventory Cap --}}
            <div class="row g-3 mb-4 pb-3 border-bottom">
                <div class="col-md-3">
                    <label class="form-label fs-12 fw-semibold">
                        {{ __('stock_correction.quantity') }}
                        <span class="text-muted fw-normal" id="scFromUnitLabel"></span>
                        <span class="text-danger">*</span>
                    </label>
                    <input type="number" step="0.0001" min="0.0001" name="from_quantity" id="scFromQtyInput"
                           class="form-control form-control-sm font-monospace @error('from_quantity') is-invalid @enderror"
                           value="{{ $initQty }}" placeholder="e.g., 2.500" required>
                    <div class="fs-11 text-muted mt-1" id="scFromKgPreview"></div>
                    <div class="fs-11 text-danger fw-semibold mt-1 d-none" id="scQtyStockError"></div>
                    @error('from_quantity')
                        <div class="invalid-feedback d-block">{{ $message }}</div>
                    @enderror
                </div>

                <div class="col-md-3">
                    <label class="form-label fs-12 fw-semibold">
                        {{ __('stock_correction.becomes') }}
                        <span class="text-muted fw-normal" id="scToUnitLabel"></span>
                    </label>
                    <input type="number" step="0.0001" min="0.0001" name="to_quantity" id="scToQtyInput"
                           class="form-control form-control-sm font-monospace @error('to_quantity') is-invalid @enderror"
                           value="{{ $initToQty }}" placeholder="Auto-calculated">
                    <div class="fs-11 text-muted mt-1" id="scToKgPreview"></div>
                    @error('to_quantity')
                        <div class="invalid-feedback d-block">{{ $message }}</div>
                    @enderror
                </div>

                <div class="col-md-3">
                    <label class="form-label fs-12 fw-semibold">{{ __('stock_correction.extra_cost') }} ({{ active_currency_symbol() }})</label>
                    <input type="number" step="0.01" min="0" name="extra_cost" class="form-control form-control-sm font-monospace"
                           value="{{ old('extra_cost', $c?->extra_cost) }}" placeholder="{{ __('stock_correction.extra_cost_ph') }}">
                </div>

                <div class="col-md-3">
                    <label class="form-label fs-12 fw-semibold">{{ __('stock_correction.reason') }}</label>
                    <input type="text" name="reason" maxlength="1000" class="form-control form-control-sm"
                           value="{{ old('reason', $c?->reason) }}" placeholder="Optional reason...">
                </div>
            </div>

            {{-- Section 4: Optional Rework Process --}}
            <div class="mb-4">
                <div class="form-check mb-2">
                    <input type="checkbox" class="form-check-input" id="scProcessCheck" name="process_required" value="1" @checked($initProcess)>
                    <label for="scProcessCheck" class="form-check-label fs-12 fw-semibold">{{ __('stock_correction.process_required') }}</label>
                </div>
                <textarea name="process_description" id="scProcessDesc" rows="2" class="form-control form-control-sm @if(!$initProcess) d-none @endif" maxlength="2000"
                          placeholder="{{ __('stock_correction.process_ph') }}">{{ old('process_description', $c?->process_description) }}</textarea>
            </div>

            <div class="d-flex gap-2 pt-3 border-top">
                <button type="submit" name="action" value="save" id="scBtnDraft" class="btn btn-light border">{{ __('stock_correction.save_draft') }}</button>
                <button type="submit" name="action" value="submit" id="scBtnSubmit" class="btn btn-primary">{{ __('stock_correction.save_and_send') }}</button>
                <a href="{{ $c ? route('stock-corrections.show', $c->id) : route('stock-corrections.index') }}" class="btn btn-secondary ms-auto">{{ __('production.cancel') }}</a>
            </div>
        </x-ui.odoo-form-ui>
    </form>
</div>
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const PRODUCTS = @json($products);
    const WAREHOUSE_STOCKS = @json($warehouseStocks);
    const REFERENCES = @json($references);
    const INIT = {
        fromId: @json((string) $initFromId),
        toId: @json((string) $initToId),
        sourceType: @json((string) $initSourceType),
        sourceId: @json((string) $initSourceId),
        toQtyTouched: @json($initToQty !== '' && $initToQty !== null),
    };

    const PRODUCT_MAP = Object.fromEntries(PRODUCTS.map(p => [String(p.id), p]));

    const form = document.getElementById('stockCorrectionForm');
    const warehouseSel = document.getElementById('scWarehouseSelect');
    const whSummaryEl = document.getElementById('scWarehouseStockSummary');
    const sourceTypeSel = document.getElementById('scSourceTypeSelect');
    const sourceIdWrap = document.getElementById('scSourceIdWrap');
    const sourceIdSel = document.getElementById('scSourceIdSelect');
    const fromSel = document.getElementById('scFromProductSelect');
    const toSel = document.getElementById('scToProductSelect');
    const availBadge = document.getElementById('scAvailableStockBadge');
    const toMetaEl = document.getElementById('scToProductMeta');
    const fromQtyInput = document.getElementById('scFromQtyInput');
    const toQtyInput = document.getElementById('scToQtyInput');
    const fromUnitLbl = document.getElementById('scFromUnitLabel');
    const toUnitLbl = document.getElementById('scToUnitLabel');
    const fromKgPrev = document.getElementById('scFromKgPreview');
    const toKgPrev = document.getElementById('scToKgPreview');
    const qtyErrorEl = document.getElementById('scQtyStockError');
    const processCheck = document.getElementById('scProcessCheck');
    const processDesc = document.getElementById('scProcessDesc');
    const btnDraft = document.getElementById('scBtnDraft');
    const btnSubmit = document.getElementById('scBtnSubmit');

    let toQtyTouched = INIT.toQtyTouched;

    function fmt(n) {
        const v = Math.round(Number(n || 0) * 10000) / 10000;
        return Number.isInteger(v) ? String(v) : v.toFixed(4).replace(/\.?0+$/, '');
    }

    function rebuildSelectOptions(sel, html, selectedVal) {
        if (window.jQuery && window.jQuery(sel).data('select2')) {
            try { window.jQuery(sel).select2('destroy'); } catch (e) {}
        }
        delete sel.dataset.erpSearch;
        sel.innerHTML = html;
        if (selectedVal !== undefined && selectedVal !== null) {
            sel.value = String(selectedVal);
        }
        if (window.erpSearchableSelect && !sel.hasAttribute('data-no-search')) {
            window.erpSearchableSelect.enhance(sel);
        }
    }

    function currentStockMap() {
        return WAREHOUSE_STOCKS[String(warehouseSel.value)] || {};
    }

    function renderSourceOptions(selectedId = '') {
        const sType = sourceTypeSel.value;
        if (!sType || !REFERENCES[sType]) {
            sourceIdWrap.classList.add('d-none');
            rebuildSelectOptions(sourceIdSel, '<option value="">Select Reference...</option>', '');
            return;
        }
        sourceIdWrap.classList.remove('d-none');
        const list = REFERENCES[sType] || [];
        let html = '<option value="">Select Reference...</option>';
        list.forEach(item => {
            html += `<option value="${item.id}">${item.label}</option>`;
        });
        rebuildSelectOptions(sourceIdSel, html, selectedId);
    }

    function renderFromProducts(preferredId = '') {
        const stockMap = currentStockMap();
        const inStockProducts = PRODUCTS.filter(p => Number(stockMap[String(p.id)] || 0) > 0.00005);
        const rmList = inStockProducts.filter(p => p.type === 'raw_material');
        const fgList = inStockProducts.filter(p => p.type !== 'raw_material');

        let html = '<option value="">Select Product with Available Stock...</option>';
        if (rmList.length > 0) {
            html += '<optgroup label="Raw Materials">';
            rmList.forEach(p => {
                const avail = Number(stockMap[String(p.id)] || 0);
                html += `<option value="${p.id}">${p.name} (${p.sku}) — Stock: ${fmt(avail)} ${p.unit}</option>`;
            });
            html += '</optgroup>';
        }
        if (fgList.length > 0) {
            html += '<optgroup label="Finished Good Pack Variants">';
            fgList.forEach(p => {
                const avail = Number(stockMap[String(p.id)] || 0);
                html += `<option value="${p.id}">${p.name} (${p.sku}) — Stock: ${fmt(avail)} ${p.unit}</option>`;
            });
            html += '</optgroup>';
        }

        const canSelectPreferred = preferredId && Number(stockMap[String(preferredId)] || 0) > 0.00005;
        rebuildSelectOptions(fromSel, html, canSelectPreferred ? preferredId : '');

        if (inStockProducts.length === 0) {
            whSummaryEl.innerHTML = '<span class="text-danger fw-semibold"><i class="feather-alert-triangle me-1"></i>No products have available stock in this warehouse.</span>';
        } else {
            whSummaryEl.textContent = `${inStockProducts.length} item(s) available in stock in this warehouse.`;
        }
    }

    function renderToProducts(preferredId = '') {
        const selectedFrom = String(fromSel.value || '');
        const stockMap = currentStockMap();
        const targets = PRODUCTS.filter(p => String(p.id) !== selectedFrom);
        const rmList = targets.filter(p => p.type === 'raw_material');
        const fgList = targets.filter(p => p.type !== 'raw_material');

        let html = '<option value="">Select Target Raw Material / FG Variant...</option>';
        if (rmList.length > 0) {
            html += '<optgroup label="Raw Materials">';
            rmList.forEach(p => {
                const cur = Number(stockMap[String(p.id)] || 0);
                html += `<option value="${p.id}">${p.name} (${p.sku}) [Cur: ${fmt(cur)} ${p.unit}]</option>`;
            });
            html += '</optgroup>';
        }
        if (fgList.length > 0) {
            html += '<optgroup label="Finished Good Pack Variants">';
            fgList.forEach(p => {
                const cur = Number(stockMap[String(p.id)] || 0);
                html += `<option value="${p.id}">${p.name} (${p.sku}) [Cur: ${fmt(cur)} ${p.unit}]</option>`;
            });
            html += '</optgroup>';
        }

        const keep = preferredId && String(preferredId) !== selectedFrom ? preferredId : '';
        rebuildSelectOptions(toSel, html, keep);
    }

    function updateStockAndConversions() {
        const stockMap = currentStockMap();
        const fromProd = PRODUCT_MAP[String(fromSel.value)];
        const toProd = PRODUCT_MAP[String(toSel.value)];
        const available = fromProd ? Number(stockMap[String(fromProd.id)] || 0) : 0;

        // 1. Update Available Stock badge + input max
        if (fromProd) {
            fromUnitLbl.textContent = `(${fromProd.unit})`;
            fromQtyInput.max = String(available);
            const kgAvail = available * fromProd.unit_kg;
            const bagsText = fromProd.bag_size_kg > 0
                ? ` · ${fmt(kgAvail / fromProd.bag_size_kg)} × ${fmt(fromProd.bag_size_kg)} kg bags`
                : '';
            availBadge.innerHTML = `<span class="badge bg-soft-success text-success fs-11 px-2.5 py-1.5 font-monospace">Available in Warehouse: ${fmt(available)} ${fromProd.unit} (${Math.round(kgAvail).toLocaleString()} kg${bagsText})</span>`;
        } else {
            fromUnitLbl.textContent = '';
            fromQtyInput.removeAttribute('max');
            availBadge.innerHTML = '<span class="fs-11 text-muted">Select a source product to see available warehouse stock.</span>';
        }

        if (toProd) {
            toUnitLbl.textContent = `(${toProd.unit})`;
            const curTo = Number(stockMap[String(toProd.id)] || 0);
            toMetaEl.textContent = `Current stock in warehouse: ${fmt(curTo)} ${toProd.unit}` +
                (toProd.bag_size_kg > 0 ? ` · Pack size: ${fmt(toProd.bag_size_kg)} kg` : '');
        } else {
            toUnitLbl.textContent = '';
            toMetaEl.textContent = '';
        }

        // 2. Compute kg & converted Target quantity
        const qtyVal = parseFloat(fromQtyInput.value || '0');
        const fromKg = (fromProd && qtyVal > 0) ? qtyVal * fromProd.unit_kg : 0;

        if (fromKg > 0) {
            const fromBags = fromProd.bag_size_kg > 0 ? ` · ${fmt(fromKg / fromProd.bag_size_kg)} bags` : '';
            fromKgPrev.textContent = `= ${Math.round(fromKg).toLocaleString()} kg${fromBags}`;
        } else {
            fromKgPrev.textContent = '';
        }

        if (!toQtyTouched) {
            if (fromProd && toProd && qtyVal > 0) {
                const converted = (qtyVal * fromProd.unit_kg) / toProd.unit_kg;
                toQtyInput.value = fmt(converted);
            } else if (qtyVal > 0) {
                toQtyInput.value = fmt(qtyVal);
            } else {
                toQtyInput.value = '';
            }
        }

        const toQtyVal = parseFloat(toQtyInput.value || '0');
        const toKg = (toProd && toQtyVal > 0) ? toQtyVal * toProd.unit_kg : 0;
        if (toKg > 0) {
            const toBags = toProd.bag_size_kg > 0 ? ` · ${fmt(toKg / toProd.bag_size_kg)} × ${fmt(toProd.bag_size_kg)} kg bags` : '';
            toKgPrev.textContent = `= ${Math.round(toKg).toLocaleString()} kg${toBags}`;
        } else {
            toKgPrev.textContent = '';
        }

        // 3. Strict live inventory validation
        let hasStockErr = false;
        if (fromProd && available <= 0.00005) {
            hasStockErr = true;
            qtyErrorEl.textContent = `No stock available for ${fromProd.name} in this warehouse.`;
        } else if (fromProd && qtyVal > available + 0.00005) {
            hasStockErr = true;
            qtyErrorEl.textContent = `Cannot convert ${fmt(qtyVal)} ${fromProd.unit}. Only ${fmt(available)} ${fromProd.unit} is available in inventory.`;
        }

        qtyErrorEl.classList.toggle('d-none', !hasStockErr);
        fromQtyInput.classList.toggle('is-invalid', hasStockErr);
        btnDraft.disabled = hasStockErr;
        btnSubmit.disabled = hasStockErr;
    }

    function bindSelectAndSelect2(sel, handler) {
        sel.addEventListener('change', handler);
        if (window.jQuery) {
            window.jQuery(sel).on('select2:select select2:clear', handler);
        }
    }

    bindSelectAndSelect2(warehouseSel, function () {
        const prevFrom = fromSel.value;
        const prevTo = toSel.value;
        renderFromProducts(prevFrom);
        renderToProducts(prevTo);
        toQtyTouched = false;
        updateStockAndConversions();
    });

    bindSelectAndSelect2(fromSel, function () {
        const prevTo = toSel.value;
        renderToProducts(prevTo);
        toQtyTouched = false;
        updateStockAndConversions();
    });

    bindSelectAndSelect2(toSel, function () {
        toQtyTouched = false;
        updateStockAndConversions();
    });

    sourceTypeSel.addEventListener('change', () => renderSourceOptions(''));
    fromQtyInput.addEventListener('input', () => {
        toQtyTouched = false;
        updateStockAndConversions();
    });
    toQtyInput.addEventListener('input', () => {
        toQtyTouched = true;
        updateStockAndConversions();
    });

    processCheck.addEventListener('change', function () {
        processDesc.classList.toggle('d-none', !this.checked);
    });

    form.addEventListener('submit', function (e) {
        updateStockAndConversions();
        if (btnSubmit.disabled) {
            e.preventDefault();
            fromQtyInput.focus();
        }
    });

    // Initial render
    renderSourceOptions(INIT.sourceId);
    renderFromProducts(INIT.fromId);
    renderToProducts(INIT.toId);
    updateStockAndConversions();
});
</script>
@endpush
