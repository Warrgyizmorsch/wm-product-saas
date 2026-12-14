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
                ],
            ]);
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
                        <x-ui.odoo-form-ui type="select" label="Shift" name="shift_id">
                            <option value="">Select Shift / Custom</option>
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
                                    <select name="entries[0][sales_order_id]" class="form-select form-select-sm entry-so-select">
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
                                    <select name="entries[0][product_id]" class="form-select form-select-sm entry-product-select" required>
                                        <option value="">Select Product...</option>
                                        @foreach($finishedProducts as $fp)
                                            <option value="{{ $fp->id }}" data-bag-kg="{{ $fp->effectiveBagSizeKg() }}" data-bag-rm="{{ $fp->bag_product_id ?? $fp->resolveEmptyBagProduct()?->id }}" @selected(old('entries.0.product_id') == $fp->id)>
                                                {{ $fp->name }} @if($fp->parent) ({{ $fp->parent->name }}) @endif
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
                                    <select name="entries[0][labor_type]" class="form-select form-select-sm">
                                        <option value="count" @selected(old('entries.0.labor_type', 'count') === 'count')>No. of Laborers</option>
                                        <option value="cost" @selected(old('entries.0.labor_type') === 'cost')>Labor Cost</option>
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label fw-semibold fs-12">Labor Count / Cost <span class="text-danger">*</span></label>
                                    <input type="number" step="0.01" min="0" name="entries[0][labor_value]" class="form-control form-control-sm" value="{{ old('entries.0.labor_value', '0') }}" required>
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
                                    <select name="entries[0][bag_product_id]" class="form-select form-select-sm entry-bag-product-select">
                                        <option value="">Auto-resolve from product / none</option>
                                        @foreach($rawMaterials as $rm)
                                            <option value="{{ $rm->id }}">{{ $rm->name }} ({{ $rm->sku }})</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-md-8">
                                    <label class="form-label fw-semibold fs-12">Remarks</label>
                                    <input type="text" name="entries[0][remarks]" class="form-control form-control-sm" value="{{ old('entries.0.remarks') }}" placeholder="Optional production remarks...">
                                </div>
                            </div>

                            {{-- Raw Materials / Items Used --}}
                            <div class="border-top pt-3">
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <span class="fw-bold fs-12 text-dark">Items Used (Raw Materials in MT — Empty Bags Auto-Deducted Separately)</span>
                                    <button type="button" class="btn btn-xs btn-light border add-rm-btn">+ Add Item Used</button>
                                </div>
                                <div class="rm-rows d-flex flex-column gap-2">
                                    <div class="row g-2 align-items-center rm-row">
                                        <div class="col-md-6">
                                            <select name="entries[0][raw_materials][0][product_id]" class="form-select form-select-sm">
                                                <option value="">Select Raw Material (optional)...</option>
                                                @foreach($rawMaterials as $rm)
                                                    <option value="{{ $rm->id }}">{{ $rm->name }} ({{ $rm->sku }})</option>
                                                @endforeach
                                            </select>
                                        </div>
                                        <div class="col-md-4">
                                            <input type="number" step="0.0001" min="0.0001" name="entries[0][raw_materials][0][quantity_mt]" class="form-control form-control-sm" placeholder="Qty used (MT)">
                                        </div>
                                        <div class="col-md-2">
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
    const logModeSelect = document.getElementById('logModeSelect');
    const shiftWrapper = document.getElementById('shiftWrapper');
    const entriesContainer = document.getElementById('entriesContainer');
    let nextEntryIndex = 1;

    function syncShiftVisibility() {
        shiftWrapper.style.display = logModeSelect.value === 'shift' ? '' : 'none';
    }
    logModeSelect.addEventListener('change', syncShiftVisibility);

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

        prodSelect.addEventListener('change', function () {
            const meta = productMeta[this.value];
            if (meta) {
                if (meta.bag_size_kg && !bagInput.value) bagInput.value = meta.bag_size_kg;
                if (meta.bag_product_id && !bagRmSelect.value) bagRmSelect.value = meta.bag_product_id;
            }
            updateBagPreview(card);
        });

        [mtInput, packInput, bagInput].forEach(el => el.addEventListener('input', () => updateBagPreview(card)));

        soSelect.addEventListener('change', function () {
            const soId = this.value;
            soItemInput.value = '';
            soHint.textContent = '';
            if (!soId) return;

            fetch(`{{ route('production.logs.so-items') }}?sales_order_id=${soId}`)
                .then(r => r.json())
                .then(data => {
                    const items = data.items || [];
                    if (!items.length) return;
                    const first = items[0];
                    soItemInput.value = first.sales_order_item_id;
                    soHint.textContent = `Target: ${first.name} — Remaining ${first.remaining_qty_mt} MT`;
                    if (!first.is_head_product && first.product_id) {
                        prodSelect.value = String(first.product_id);
                        prodSelect.dispatchEvent(new Event('change'));
                    } else if (first.child_packs && first.child_packs.length) {
                        prodSelect.value = String(first.child_packs[0].id);
                        prodSelect.dispatchEvent(new Event('change'));
                    }
                });
        });

        card.querySelector('.add-rm-btn').addEventListener('click', function () {
            const entryIdx = card.dataset.entryIndex;
            const rowsWrap = card.querySelector('.rm-rows');
            const rowCount = rowsWrap.querySelectorAll('.rm-row').length;
            const clone = rowsWrap.querySelector('.rm-row').cloneNode(true);
            clone.querySelectorAll('select, input').forEach(el => {
                el.name = el.name.replace(/raw_materials\]\[\d+\]/, `raw_materials][${rowCount}]`);
                el.value = '';
            });
            const rmBtn = clone.querySelector('.remove-rm-btn');
            rmBtn.classList.remove('d-none');
            rmBtn.addEventListener('click', () => clone.remove());
            rowsWrap.appendChild(clone);
        });
    }

    const firstCard = entriesContainer.querySelector('.entry-card');
    bindCardEvents(firstCard);

    if (firstCard.querySelector('.entry-so-select').value) {
        firstCard.querySelector('.entry-so-select').dispatchEvent(new Event('change'));
    }

    document.getElementById('addEntryBtn').addEventListener('click', function () {
        const clone = firstCard.cloneNode(true);
        const idx = nextEntryIndex++;
        clone.dataset.entryIndex = idx;
        clone.querySelector('.entry-title').textContent = `Product Entry #${idx + 1}`;
        clone.querySelectorAll('select, input, textarea').forEach(el => {
            if (el.name) el.name = el.name.replace(/entries\[\d+\]/, `entries[${idx}]`);
            if (el.tagName === 'INPUT' && el.type !== 'hidden') {
                el.value = el.classList.contains('entry-packing-type') ? 'Manual' : '';
            } else if (el.tagName === 'SELECT') {
                el.selectedIndex = 0;
            }
        });
        clone.querySelector('.entry-bag-conversion-preview').textContent = '';
        clone.querySelector('.entry-so-item-hint').textContent = '';
        const rmRows = clone.querySelector('.rm-rows');
        while (rmRows.children.length > 1) rmRows.lastElementChild.remove();

        const removeBtn = clone.querySelector('.remove-entry-btn');
        removeBtn.classList.remove('d-none');
        removeBtn.addEventListener('click', () => clone.remove());

        bindCardEvents(clone);
        entriesContainer.appendChild(clone);
    });
});
</script>
@endpush
