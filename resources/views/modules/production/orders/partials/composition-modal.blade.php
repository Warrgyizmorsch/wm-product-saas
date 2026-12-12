{{--
    P2-01 — one-time composition of a production order (the BOM is not touched).
      create : inside the Add form. "Apply" keeps the lines in this page; saving the order posts them and the order waits for approval.
      revise : on the order page after a rejection. Its own form posts a new version (the quantity may change).
    Percentage mode: kg of a line = percentage x (quantity x weight of the product made); the line's own quantity = kg / its weight (bags).
    Manual mode: type the quantity of each line in its own unit (bags, kg ...). Components: any product of this branch (the Product scope).
    $compMode: 'create' | 'revise'   $compAction: revise URL   $compPrefill: ['mode','reason','quantity','items'=>[['material_id','percentage','quantity']]]
    $compTargetId: product made (revise)   $compTargetName
--}}
@php
    $compMode = $compMode ?? 'create';
    $isRevise = $compMode === 'revise';
    $compPrefill = $compPrefill ?? ['mode' => 'percentage', 'reason' => '', 'quantity' => 1, 'items' => []];
    $compProducts = \App\Domains\Inventory\Models\Product::query()->where('status', 'active')->with('uom:id,name,code')->orderBy('name')
        ->get(['id', 'name', 'sku', 'weight', 'uom_id'])
        ->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'sku' => $p->sku, 'weight' => (float) $p->weight, 'unit' => $p->uom?->code ?: ($p->uom?->name ?: '')])
        ->values();
@endphp
<style>
    .pc-backdrop { position: fixed; inset: 0; background: rgba(15,23,42,.45); z-index: 1060; display: flex; align-items: flex-start; justify-content: center; padding: 40px 16px; overflow-y: auto; }
    .pc-modal { background: #fff; border-radius: 10px; width: 100%; max-width: 980px; box-shadow: 0 20px 50px rgba(0,0,0,.25); }
</style>
<div x-data="compositionForm(@js(['mode' => $compMode, 'prefill' => $compPrefill, 'products' => $compProducts, 'targetId' => $compTargetId ?? null]))" class="pc-wrap">
    @if($isRevise)
    <form method="POST" action="{{ $compAction }}" @submit="beforeSubmit($event)">
        @csrf
    @endif

    {{-- the button + what is applied --}}
    <div class="d-flex align-items-center gap-2 flex-wrap">
        <button type="button" class="btn btn-sm {{ $isRevise ? 'btn-warning' : 'btn-outline-primary' }}" @click="openModal()">
            <i class="feather-sliders me-1"></i>{{ $isRevise ? __('production.composition_revise') : __('production.composition_button') }}
        </button>
        <span class="fs-12 text-success" x-show="applied" x-cloak>
            <i class="feather-check-circle me-1"></i><span x-text="items.filter(i => i.material_id).length"></span> {{ __('production.composition_applied') }}
        </span>
        <button type="button" class="btn btn-xs btn-light border" x-show="applied && !isRevise" x-cloak @click="clearApplied()">{{ __('production.composition_remove') }}</button>
    </div>

    {{-- what is posted --}}
    <template x-if="applied || isRevise">
        <div>
            <input type="hidden" name="use_composition" value="1" x-bind:disabled="!applied && !isRevise">
            <input type="hidden" name="composition[mode]" :value="mode">
            <input type="hidden" name="composition[reason]" :value="reason">
            <input type="hidden" name="composition[quantity]" :value="quantity">
            <template x-for="(it, i) in items.filter(x => x.material_id)" :key="'h' + i">
                <div>
                    <input type="hidden" :name="'composition[items][' + i + '][material_id]'" :value="it.material_id">
                    <input type="hidden" :name="'composition[items][' + i + '][percentage]'" :value="mode === 'percentage' ? it.percentage : ''">
                    <input type="hidden" :name="'composition[items][' + i + '][quantity]'" :value="mode === 'manual' ? it.quantity : ''">
                </div>
            </template>
        </div>
    </template>

    <div class="pc-backdrop" x-show="open" x-cloak @keydown.escape.window="open = false">
        <div class="pc-modal" @keydown.enter="if ($event.target.tagName !== 'TEXTAREA') $event.preventDefault()">
            <div class="d-flex align-items-center px-3 py-2 border-bottom">
                <div class="fw-bold"><i class="feather-sliders me-1"></i>{{ __('production.composition_title') }}</div>
                <button type="button" class="btn-close ms-auto" @click="open = false" aria-label="Close"></button>
            </div>
            <div class="px-3 pt-3">
                <div class="alert alert-info py-2 fs-12 mb-3">{{ __('production.composition_hint') }}</div>
                <div class="row g-3 mb-3">
                    <div class="col-md-4">
                        <label class="form-label fs-12 fw-semibold">{{ __('production.composition_qty') }} <span class="text-muted fw-normal" x-show="targetWeight > 0" x-text="'(' + fmt(totalKg) + ' kg)'"></span></label>
                        <input type="number" step="0.0001" min="0" class="form-control form-control-sm" x-model="quantity" @input="syncHeaderQty()">
                    </div>
                    <div class="col-md-8">
                        <label class="form-label fs-12 fw-semibold">{{ __('production.composition_mode') }}</label>
                        <div class="btn-group btn-group-sm d-block">
                            <input type="radio" class="btn-check" id="pc-mode-pct-{{ $compMode }}" value="percentage" x-model="mode">
                            <label class="btn btn-outline-primary" for="pc-mode-pct-{{ $compMode }}">{{ __('production.composition_mode_pct') }}</label>
                            <input type="radio" class="btn-check" id="pc-mode-man-{{ $compMode }}" value="manual" x-model="mode">
                            <label class="btn btn-outline-primary" for="pc-mode-man-{{ $compMode }}">{{ __('production.composition_mode_manual') }}</label>
                        </div>
                    </div>
                </div>
                <label class="form-label fs-12 fw-semibold">{{ __('production.composition_reason') }} <span class="text-danger">*</span></label>
                <textarea rows="2" class="form-control form-control-sm mb-3" maxlength="1000" x-model="reason" placeholder="{{ __('production.composition_reason_ph') }}"></textarea>

                <table class="table table-sm fs-12 mb-1 align-middle">
                    <thead class="text-muted text-uppercase fs-11">
                        <tr>
                            <th style="width:42%">{{ __('production.component_name') }}</th>
                            <th style="width:16%" class="text-end" x-text="mode === 'percentage' ? '%' : @js(__('production.composition_qty_line'))"></th>
                            <th class="text-end">{{ __('production.composition_line_qty') }}</th>
                            <th class="text-end">kg</th>
                            <th style="width:36px"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="(it, i) in items" :key="'r' + i">
                            <tr>
                                <td>
                                    <select class="form-select form-select-sm" x-model="it.material_id">
                                        <option value="">—</option>
                                        <template x-for="p in products" :key="p.id">
                                            <option :value="p.id" x-text="p.name + (p.sku ? ' (' + p.sku + ')' : '')"></option>
                                        </template>
                                    </select>
                                </td>
                                <td>
                                    <input type="number" step="0.0001" min="0" class="form-control form-control-sm text-end"
                                           x-show="mode === 'percentage'" x-model="it.percentage" placeholder="%">
                                    <input type="number" step="0.0001" min="0" class="form-control form-control-sm text-end"
                                           x-show="mode === 'manual'" x-model="it.quantity">
                                </td>
                                <td class="text-end" x-text="it.material_id ? fmt(lineQty(it)) + ' ' + unitOf(it) : '—'"></td>
                                <td class="text-end" x-text="it.material_id ? fmt(lineKg(it)) : '—'"></td>
                                <td><button type="button" class="btn btn-xs btn-light border text-danger" @click="items.splice(i, 1)" x-show="items.length > 1">&times;</button></td>
                            </tr>
                        </template>
                    </tbody>
                    <tfoot x-show="mode === 'percentage'">
                        <tr class="fw-semibold">
                            <td class="text-end">{{ __('production.composition_total') }}</td>
                            <td class="text-end" :class="Math.abs(totalPct - 100) <= 0.0001 ? 'text-success' : 'text-danger'" x-text="fmt(totalPct) + ' %'"></td>
                            <td colspan="3"></td>
                        </tr>
                    </tfoot>
                </table>
                <button type="button" class="btn btn-xs btn-light border mb-2" @click="items.push({material_id: '', percentage: '', quantity: ''})">+ {{ __('production.composition_add_line') }}</button>
                <div class="alert alert-warning py-1 px-2 fs-12" x-show="problem" x-text="problem" x-cloak></div>
            </div>
            <div class="d-flex gap-2 px-3 py-3 border-top">
                @if($isRevise)
                    <button type="submit" class="btn btn-primary btn-sm" :disabled="!!problem">{{ __('production.composition_submit_revision') }}</button>
                @else
                    <button type="button" class="btn btn-primary btn-sm" :disabled="!!problem" @click="apply()">{{ __('production.composition_apply') }}</button>
                @endif
                <button type="button" class="btn btn-light border btn-sm" @click="open = false">{{ __('production.cancel') }}</button>
            </div>
        </div>
    </div>

    @if($isRevise)
    </form>
    @endif
</div>

@once
<script>
    function compositionForm(cfg) {
        const fmt = (n) => { const v = Math.round(Number(n || 0) * 10000) / 10000; return Number.isInteger(v) ? String(v) : v.toFixed(4); };
        const pre = cfg.prefill || {};
        const items = (pre.items && pre.items.length ? pre.items : [{ material_id: '', percentage: '', quantity: '' }])
            .map(i => ({ material_id: i.material_id || '', percentage: i.percentage ?? '', quantity: i.quantity ?? '' }));
        return {
            isRevise: cfg.mode === 'revise',
            products: cfg.products,
            targetId: cfg.targetId,
            open: false,
            applied: cfg.mode === 'revise',
            mode: pre.mode || 'percentage',
            reason: pre.reason || '',
            quantity: pre.quantity ?? 1,
            items: items,
            fmt: fmt,
            prod(id) { return this.products.find(p => String(p.id) === String(id)); },
            get targetProductId() {
                if (this.isRevise) return this.targetId;
                const el = document.getElementById('product_select');
                return el ? el.value : this.targetId;
            },
            get targetWeight() { const p = this.prod(this.targetProductId); return p && p.weight > 0 ? p.weight : 0; },
            get totalKg() { return Number(this.quantity || 0) * (this.targetWeight > 0 ? this.targetWeight : 1); },
            get totalPct() { return this.items.reduce((s, i) => s + (i.material_id ? Number(i.percentage || 0) : 0), 0); },
            lineKg(it) {
                const p = this.prod(it.material_id); const w = p && p.weight > 0 ? p.weight : 1;
                return this.mode === 'percentage' ? Number(it.percentage || 0) / 100 * this.totalKg : Number(it.quantity || 0) * w;
            },
            lineQty(it) {
                const p = this.prod(it.material_id); const w = p && p.weight > 0 ? p.weight : 1;
                return this.mode === 'percentage' ? this.lineKg(it) / w : Number(it.quantity || 0);
            },
            unitOf(it) { const p = this.prod(it.material_id); return p && p.weight > 0 ? 'bag' : (p && p.unit ? p.unit : 'kg'); },
            get problem() {
                const used = this.items.filter(i => i.material_id);
                if (!(Number(this.quantity) > 0)) return @js(__('production.composition_err_qty'));
                if (!String(this.reason).trim()) return @js(__('production.composition_err_reason'));
                if (!used.length) return @js(__('production.composition_err_lines'));
                const ids = used.map(i => String(i.material_id));
                if (new Set(ids).size !== ids.length) return @js(__('production.composition_err_dup'));
                if (ids.includes(String(this.targetProductId))) return @js(__('production.composition_err_self'));
                if (this.mode === 'percentage') {
                    if (used.some(i => !(Number(i.percentage) > 0))) return @js(__('production.composition_err_pct_line'));
                    if (Math.abs(this.totalPct - 100) > 0.0001) return @js(__('production.composition_err_pct_total'));
                } else if (used.some(i => !(Number(i.quantity) > 0))) {
                    return @js(__('production.composition_err_qty_line'));
                }
                return '';
            },
            openModal() {
                if (!this.isRevise) {
                    const q = document.querySelector('input[name="quantity_ordered"]');
                    if (q && q.value) this.quantity = q.value;
                    if (!this.targetProductId) { alert(@js(__('production.composition_pick_product'))); return; }
                }
                this.open = true;
            },
            syncHeaderQty() {
                if (this.isRevise) return;
                const q = document.querySelector('input[name="quantity_ordered"]');
                if (q) { q.value = this.quantity; q.dispatchEvent(new Event('input', { bubbles: true })); }
            },
            // tells the order form (BOM workspace + roll-up) that a composition is in use
            announce() {
                if (this.isRevise) return;
                const rows = this.applied ? this.items.filter(i => i.material_id).map(i => {
                    const p = this.prod(i.material_id);
                    return { product_id: Number(i.material_id), name: p ? p.name : '', sku: p ? p.sku : '', qty: this.lineQty(i), unit: this.unitOf(i), kg: this.lineKg(i) };
                }) : [];
                window.dispatchEvent(new CustomEvent('po-composition', { detail: { applied: this.applied, rows: rows } }));
            },
            apply() { if (this.problem) return; this.applied = true; this.open = false; this.announce(); },
            clearApplied() { this.applied = false; this.announce(); },
            beforeSubmit(e) { if (this.problem) { e.preventDefault(); this.open = true; } },
        };
    }
</script>
@endonce
