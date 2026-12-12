{{--
    "Pack into one or several sizes" (Separate packing tab). One row per pack: the user picks the BAG (universal by default) and the pack size;
    the packed product, the bags and the kg fill themselves (all editable, bags and kg are linked). Saving the order also creates one packing
    order per row, linked to this order, all taking the unpacked kg out of the chosen WIP warehouse.
      - Sized bag: the pack size defaults to the bag size. A smaller size may be picked (25 kg into a 50 kg bag, bag half empty): the stock made
        is the 25 kg product, the 50 kg bag is what is used up.
      - Universal bag: any size of the product family.
    The pack size must be a size of the family (a real product). No total check; the line under the table only shows kg planned against kg ordered.
--}}
@php
    $existingPacking = $existingPacking ?? collect();
    // Edit: the packing orders already made from this order (a released / started one is shown locked); Add: one empty row
    $fromOrders = $existingPacking->map(fn ($o) => [
        'id' => $o->id, 'product_id' => $o->product_id, 'bags' => (float) $o->quantity_ordered, 'bag_product_id' => $o->packing_bag_product_id,
    ])->values()->all();
    $oldRows = old('packing', $fromOrders ?: [['bags' => '']]);
    $whNow = old('packing_warehouse_id', $existingPacking->first()?->packing_warehouse_id);
@endphp
<div class="card border mt-4" id="packing-separate" style="display:none">
    <div class="card-header bg-light py-2 fw-bold"><i class="feather-package me-1"></i>{{ __('production.pack_into_sizes') }}</div>
    <div class="card-body">
        <div class="fs-12 text-muted mb-2">{{ __('production.pack_into_sizes_hint') }}</div>
        <div class="alert alert-info py-1 px-2 fs-12 mb-3" id="packing-family"></div>
        <div class="row g-3 mb-3">
            <div class="col-md-6">
                <label class="form-label fs-12">{{ __('production.wip_warehouse') }}</label>
                <select name="packing_warehouse_id" class="form-select form-select-sm">
                    @foreach($packingWarehouses as $w)
                        <option value="{{ $w->id }}" @selected($whNow == $w->id || (! $whNow && stripos($w->name, 'wip') !== false))>{{ $w->name }}</option>
                    @endforeach
                </select>
            </div>
        </div>
        <table class="table table-sm fs-12 mb-2">
            <thead class="text-muted text-uppercase fs-11">
                <tr>
                    <th style="width:24%">{{ __('production.packing_bag') }}</th>
                    <th style="width:16%">{{ __('production.pack_size_kg') }}</th>
                    <th>{{ __('production.packed_product') }}</th>
                    <th style="width:12%" class="text-end">{{ __('production.bags_to_pack') }}</th>
                    <th style="width:12%" class="text-end">kg</th>
                    <th style="width:40px"></th>
                </tr>
            </thead>
            <tbody id="packing-rows"></tbody>
        </table>
        <div class="d-flex flex-wrap gap-3 align-items-center">
            <button type="button" class="btn btn-sm btn-light border" id="packing-add"><i class="feather-plus me-1"></i>{{ __('production.pack_add_size') }}</button>
            <span class="fs-12" id="packing-summary"></span>
        </div>
        <div class="fs-12 text-warning mt-2" id="packing-warn" style="display:none"></div>
    </div>
</div>

<script>
    (function () {
        const packed = @js($packedProducts->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'family' => $p->family, 'weight' => (float) $p->weight])->values());
        const bags = @js($packingBags->map(fn ($b) => ['id' => $b->id, 'name' => $b->name, 'weight' => $b->weight === null ? null : (float) $b->weight])->values());
        const oldRows = @js(array_values($oldRows));
        const locked = @js($existingPacking->filter(fn ($o) => ! $o->isDraft())->mapWithKeys(fn ($o) => [$o->id => $o->order_number . ' · ' . $o->status])->all());
        const txt = {
            kgPlanned: @js(__('production.pack_kg_planned')), fraction: @js(__('production.pack_fraction_warn')), halfEmpty: @js(__('production.pack_half_empty')),
            family: @js(__('production.pack_family_line')), noFamily: @js(__('production.pack_family_none')), noProduct: @js(__('production.pack_no_product')),
        };
        const tbody = document.getElementById('packing-rows');
        let n = 0;

        const fmt = v => { v = Math.round(Number(v || 0) * 10000) / 10000; return Number.isInteger(v) ? String(v) : v.toFixed(4); };
        const productSelect = () => document.getElementById('product_select');
        const family = () => productSelect()?.selectedOptions[0]?.dataset.family || '';
        const ordered = () => parseFloat(document.querySelector('input[name="quantity_ordered"]')?.value) || 0;
        const sizesOf = fam => packed.filter(p => p.family === fam && p.weight > 0).sort((a, b) => a.weight - b.weight);
        const bagWeight = tr => { const b = bags.find(x => String(x.id) === tr.querySelector('.pk-bag').value); return b ? b.weight : null; };
        const num = el => parseFloat(el.value) || 0;

        function bagOptions(selected) {
            // universal (no weight) first and the default, then the sized bags
            const list = bags.slice().sort((a, b) => (a.weight ?? 0) - (b.weight ?? 0));
            const pick = selected || (list.find(b => b.weight === null) || list[0] || {}).id;
            return list.map(b => '<option value="' + b.id + '"' + (String(b.id) === String(pick) ? ' selected' : '') + '>' + b.name + '</option>').join('');
        }

        function addRow(row) {
            row = row || {};
            const i = n++;
            const lock = row.id && locked[row.id] ? locked[row.id] : null;
            const dis = lock ? 'disabled ' : '';
            const tr = document.createElement('tr');
            tr.dataset.touched = (row.id || row.bags) ? '1' : '';
            tr.innerHTML =
                '<td>' + (row.id ? '<input type="hidden" name="packing[' + i + '][id]" value="' + row.id + '">' : '') +
                    (lock ? '<div class="fs-11 text-muted mb-1">' + lock + '</div>' : '') +
                    '<select ' + dis + 'name="packing[' + i + '][bag_product_id]" class="form-select form-select-sm pk-bag">' + bagOptions(row.bag_product_id) + '</select></td>' +
                '<td><select ' + dis + 'class="form-select form-select-sm pk-size"></select><div class="fs-11 text-warning mt-1 pk-note"></div></td>' +
                '<td><span class="pk-prod fw-semibold">—</span><input type="hidden" ' + dis + 'name="packing[' + i + '][product_id]" class="pk-prod-id"></td>' +
                '<td><input ' + dis + 'type="number" step="any" min="0" name="packing[' + i + '][bags]" value="' + (row.bags || '') + '" class="form-control form-control-sm text-end pk-bags"></td>' +
                '<td><input ' + dis + 'type="number" step="any" min="0" class="form-control form-control-sm text-end pk-kg"></td>' +
                '<td>' + (lock ? '' : '<button type="button" class="btn btn-xs btn-light border pk-del">&times;</button>') + '</td>';
            tbody.appendChild(tr);

            // the size of an existing order comes from its packed product
            const wanted = row.product_id ? (packed.find(p => String(p.id) === String(row.product_id)) || {}).weight : null;
            fillSizes(tr, wanted);
            if (row.bags) tr.querySelector('.pk-kg').value = fmt(num(tr.querySelector('.pk-bags')) * currentSize(tr));

            tr.querySelector('.pk-bag').addEventListener('change', () => { fillSizes(tr, currentSize(tr)); recalcAll(); });
            tr.querySelector('.pk-size').addEventListener('change', () => { applySize(tr); recalcAll(); });
            tr.querySelector('.pk-bags').addEventListener('input', () => { tr.dataset.touched = '1'; tr.querySelector('.pk-kg').value = fmt(num(tr.querySelector('.pk-bags')) * currentSize(tr)); summarize(); });
            tr.querySelector('.pk-kg').addEventListener('input', () => { tr.dataset.touched = '1'; const s = currentSize(tr); tr.querySelector('.pk-bags').value = s ? fmt(num(tr.querySelector('.pk-kg')) / s) : ''; summarize(); });
            tr.querySelector('.pk-del')?.addEventListener('click', () => { tr.remove(); recalcAll(); });
            recalcAll();
        }

        function currentSize(tr) { return parseFloat(tr.querySelector('.pk-size').value) || 0; }

        // the sizes this bag can take: a sized bag up to its own size (default = its size), the universal bag every size of the family
        function fillSizes(tr, wanted) {
            const sel = tr.querySelector('.pk-size');
            const bw = bagWeight(tr);
            const sizes = sizesOf(family()).filter(p => bw === null || p.weight <= bw);
            sel.innerHTML = sizes.map(p => '<option value="' + p.weight + '">' + fmt(p.weight) + ' kg</option>').join('');
            const keep = sizes.find(p => p.weight === wanted);
            const dflt = bw === null ? sizes[0] : (sizes.find(p => p.weight === bw) || sizes[sizes.length - 1]);
            const use = keep || dflt;
            if (use) sel.value = String(use.weight);
            applySize(tr);
        }

        // size -> packed product (auto), the half-empty-bag note, bags from the kg
        function applySize(tr) {
            const size = currentSize(tr);
            const p = sizesOf(family()).find(x => x.weight === size);
            tr.querySelector('.pk-prod').textContent = p ? p.name : txt.noProduct;
            tr.querySelector('.pk-prod-id').value = p ? p.id : '';
            const bw = bagWeight(tr);
            const b = bags.find(x => String(x.id) === tr.querySelector('.pk-bag').value);
            tr.querySelector('.pk-note').textContent = (bw !== null && size && bw > size) ? txt.halfEmpty.replace(':size', fmt(size)).replace(':bag', b ? b.name : fmt(bw)) : '';
            const kg = num(tr.querySelector('.pk-kg'));
            if (kg && size) tr.querySelector('.pk-bags').value = fmt(kg / size);
        }

        // untouched rows take what is left of the ordered kg (first row all of it); touched rows keep what the user typed
        function recalcAll() {
            let used = 0;
            tbody.querySelectorAll('tr').forEach(tr => { if (tr.dataset.touched) used += num(tr.querySelector('.pk-kg')); });
            let left = Math.max(0, ordered() - used);
            tbody.querySelectorAll('tr').forEach(tr => {
                if (tr.dataset.touched) return;
                const s = currentSize(tr);
                const kg = left;
                left = 0;
                tr.querySelector('.pk-kg').value = kg > 0 ? fmt(kg) : '';
                tr.querySelector('.pk-bags').value = (kg > 0 && s) ? fmt(kg / s) : '';
            });
            summarize();
        }

        function summarize() {
            const fam = family();
            const sizes = sizesOf(fam);
            const box = document.getElementById('packing-family');
            box.textContent = fam && sizes.length
                ? txt.family.replace(':name', productSelect().selectedOptions[0].dataset.familyName || fam).replace(':sizes', sizes.map(s => fmt(s.weight)).join(' / '))
                : txt.noFamily;

            let kg = 0, fractional = false;
            tbody.querySelectorAll('tr').forEach(tr => {
                kg += num(tr.querySelector('.pk-kg'));
                const b = num(tr.querySelector('.pk-bags'));
                if (b && !Number.isInteger(Math.round(b * 10000) / 10000)) fractional = true;
            });
            document.getElementById('packing-summary').textContent = txt.kgPlanned.replace(':planned', fmt(kg)).replace(':ordered', fmt(ordered()));
            const warn = document.getElementById('packing-warn');
            warn.textContent = txt.fraction;
            warn.style.display = fractional ? '' : 'none';
        }

        // the header product (family) or quantity changed: sizes and untouched rows follow
        function onHeaderChange() {
            tbody.querySelectorAll('tr').forEach(tr => fillSizes(tr, currentSize(tr)));
            recalcAll();
        }

        document.getElementById('packing-add').addEventListener('click', () => addRow());
        window.addEventListener('po-product', () => setTimeout(onHeaderChange, 0));
        document.querySelector('input[name="quantity_ordered"]')?.addEventListener('input', recalcAll);
        (oldRows.length ? oldRows : [{}]).forEach(addRow);
        onHeaderChange();
    })();
</script>
