@extends('layouts.duralux')

@section('title', __('stock_correction.stock_corrections') . ' | SaaS ERP')
@section('page-title', __('stock_correction.stock_corrections'))
@section('breadcrumb', $correction ? $correction->correction_number : __('stock_correction.new'))

@php
    $c = $correction;
    $qcBefore = $c?->qcStages->firstWhere('stage', 'before')?->quality_plan_id;
    $qcAfter = $c?->qcStages->firstWhere('stage', 'after')?->quality_plan_id;
    $cfg = [
        'products' => $products, 'orders' => $productionOrders, 'pos' => $purchaseOrders,
        'init' => [
            'type' => old('type', $c?->type ?? 'product'),
            'sourceType' => old('source_type', $c?->source_type ?? 'production_order'),
            'sourceId' => old('source_id', $c?->source_id),
            'fromId' => old('from_product_id', $c?->from_product_id),
            'toId' => old('to_product_id', $c?->to_product_id),
            'qty' => old('from_quantity', $c ? (float) $c->from_quantity : ''),
            'toQty' => old('to_quantity', $c ? (float) $c->to_quantity : ''),
            'process' => (bool) old('process_required', $c?->process_required ?? false),
        ],
    ];
@endphp

@section('content')
<div class="erp-single-panel">
    @if(session('error'))<div class="alert alert-danger py-2 fs-12">{{ session('error') }}</div>@endif
    @if($errors->any())<div class="alert alert-danger py-2 fs-12">{{ $errors->first() }}</div>@endif

    <form method="POST" action="{{ $c ? route('stock-corrections.update', $c->id) : route('stock-corrections.store') }}" x-data="scForm(@js($cfg))">
        @csrf
        @if($c) @method('PUT') @endif

        <h5 class="fw-bold mb-3">{{ $c ? $c->correction_number : __('stock_correction.new') }}</h5>

        <div class="mb-3">
            <label class="form-label fs-12 fw-semibold d-block">{{ __('stock_correction.kind') }}</label>
            <div class="btn-group btn-group-sm">
                <input type="radio" class="btn-check" name="type" id="sc-type-product" value="product" x-model="type">
                <label class="btn btn-outline-primary" for="sc-type-product">{{ __('stock_correction.kind_product') }}</label>
                <input type="radio" class="btn-check" name="type" id="sc-type-repack" value="repack" x-model="type">
                <label class="btn btn-outline-primary" for="sc-type-repack">{{ __('stock_correction.kind_repack') }}</label>
            </div>
            <div class="fs-12 text-muted mt-1" x-show="type === 'product'">{{ __('stock_correction.kind_product_hint') }}</div>
            <div class="alert alert-info py-1 px-2 fs-12 mt-2" x-show="type === 'repack'" x-cloak>
                <i class="feather-info me-1"></i>{{ __('stock_correction.repack_hint') }}
            </div>
        </div>

        {{-- what is posted --}}
        <input type="hidden" name="source_type" :value="type === 'product' ? sourceType : ''">
        <input type="hidden" name="source_id" :value="type === 'product' ? sourceId : ''">
        <input type="hidden" name="from_product_id" :value="fromId">
        <input type="hidden" name="to_product_id" :value="toId">
        <input type="hidden" name="to_quantity" :value="toQtyValue">

        <div class="row g-3">
            {{-- Product correction: the source --}}
            <template x-if="type === 'product'">
                <div class="col-md-6">
                    <label class="form-label fs-12 fw-semibold">{{ __('stock_correction.linked_to') }}</label>
                    <select class="form-select form-select-sm mb-2" x-model="sourceType" @change="sourceId = ''; fromId = ''">
                        <option value="production_order">{{ __('stock_correction.source_production_order') }}</option>
                        <option value="purchase_order">{{ __('stock_correction.source_purchase_order') }}</option>
                    </select>
                    <select class="form-select form-select-sm" x-model="sourceId" @change="onSource()">
                        <option value="">—</option>
                        <template x-for="o in sourceOptions" :key="sourceType + o.id"><option :value="o.id" x-text="o.label"></option></template>
                    </select>
                </div>
            </template>

            <div class="col-md-6">
                <label class="form-label fs-12 fw-semibold">{{ __('stock_correction.from_product') }}</label>
                {{-- production order: fixed = its product; purchase order: a product of its lines; repack: any product of a family --}}
                <template x-if="type === 'product' && sourceType === 'production_order'">
                    <input type="text" class="form-control form-control-sm bg-light" readonly :value="fromProduct ? fromProduct.name : '—'">
                </template>
                <template x-if="type === 'product' && sourceType === 'purchase_order'">
                    {{-- the wrapper div goes away with the template, so the searchable-select box is removed with it --}}
                    <div>
                        <select class="form-select form-select-sm" x-model="fromId" @change="onFrom()">
                            <option value="">—</option>
                            <template x-for="i in poItems" :key="'i' + i.product_id"><option :value="i.product_id" x-text="i.name + ' — ' + fmt(i.received) + ' / ' + fmt(i.quantity)"></option></template>
                        </select>
                    </div>
                </template>
                <template x-if="type === 'repack'">
                    <div>
                        <select class="form-select form-select-sm" x-model="fromId" @change="onFrom()">
                            <option value="">—</option>
                            <template x-for="p in products.filter(p => p.family)" :key="'f' + p.id"><option :value="p.id" x-text="p.name"></option></template>
                        </select>
                    </div>
                </template>
            </div>

            <div class="col-md-6">
                <label class="form-label fs-12 fw-semibold" x-text="type === 'repack' ? @js(__('stock_correction.to_pack')) : @js(__('stock_correction.to_product'))"></label>
                <select class="form-select form-select-sm" x-model="toId">
                    <option value="">—</option>
                    <template x-for="p in toOptions" :key="'t' + p.id"><option :value="p.id" x-text="p.name + (p.sku ? ' (' + p.sku + ')' : '')"></option></template>
                </select>
                <div class="fs-11 text-muted mt-1" x-show="type === 'repack' && fromProduct" x-text="@js(__('stock_correction.same_family')) + ' ' + (fromProduct ? fromProduct.family : '')"></div>
            </div>

            <div class="col-md-6">
                <label class="form-label fs-12 fw-semibold">{{ __('stock_correction.warehouse') }}</label>
                <select name="warehouse_id" class="form-select form-select-sm">
                    @foreach($warehouses as $w)
                        <option value="{{ $w->id }}" @selected(old('warehouse_id', $c?->warehouse_id) == $w->id)>{{ $w->name }}</option>
                    @endforeach
                </select>
            </div>

            <div class="col-md-3">
                <label class="form-label fs-12 fw-semibold">{{ __('stock_correction.quantity') }} <span class="text-muted fw-normal" x-text="fromProduct ? '(' + unit(fromProduct) + ')' : ''"></span></label>
                <input type="number" step="0.0001" min="0" name="from_quantity" class="form-control form-control-sm" x-model="qty" @input="toQtyTouched = false">
                <div class="fs-11 text-muted" x-show="kg > 0" x-text="fmt(kg) + ' kg'"></div>
            </div>
            <div class="col-md-3">
                <label class="form-label fs-12 fw-semibold">{{ __('stock_correction.becomes') }} <span class="text-muted fw-normal" x-text="toProduct ? '(' + unit(toProduct) + ')' : ''"></span></label>
                <input type="number" step="0.0001" min="0" class="form-control form-control-sm" :readonly="type === 'repack'" :class="type === 'repack' && 'bg-light'"
                       :value="toQtyValue" @input="toQty = $event.target.value; toQtyTouched = true">
            </div>

            <div class="col-md-6">
                <label class="form-label fs-12 fw-semibold">{{ __('stock_correction.extra_cost') }}</label>
                <input type="number" step="0.01" min="0" name="extra_cost" class="form-control form-control-sm" value="{{ old('extra_cost', $c?->extra_cost) }}" placeholder="{{ __('stock_correction.extra_cost_ph') }}">
            </div>
            <div class="col-md-6">
                <label class="form-label fs-12 fw-semibold">{{ __('stock_correction.reason') }}</label>
                <input type="text" name="reason" maxlength="1000" class="form-control form-control-sm" value="{{ old('reason', $c?->reason) }}">
            </div>

            <div class="col-12">
                <div class="form-check mb-1">
                    <input type="checkbox" class="form-check-input" id="sc-process" name="process_required" value="1" x-model="process">
                    <label for="sc-process" class="form-check-label fs-12 fw-semibold">{{ __('stock_correction.process_required') }}</label>
                </div>
                <textarea name="process_description" rows="2" class="form-control form-control-sm" x-show="process" x-cloak maxlength="2000"
                          placeholder="{{ __('stock_correction.process_ph') }}">{{ old('process_description', $c?->process_description) }}</textarea>
            </div>

            <div class="col-md-6">
                <label class="form-label fs-12 fw-semibold">{{ __('stock_correction.qc_before') }}</label>
                <select name="qc_before_plan_id" class="form-select form-select-sm">
                    <option value="">{{ __('stock_correction.qc_none') }}</option>
                    @foreach($plans as $p)<option value="{{ $p->id }}" @selected(old('qc_before_plan_id', $qcBefore) == $p->id)>{{ $p->name }}</option>@endforeach
                </select>
            </div>
            <div class="col-md-6">
                <label class="form-label fs-12 fw-semibold">{{ __('stock_correction.qc_after') }}</label>
                <select name="qc_after_plan_id" class="form-select form-select-sm">
                    <option value="">{{ __('stock_correction.qc_none') }}</option>
                    @foreach($plans as $p)<option value="{{ $p->id }}" @selected(old('qc_after_plan_id', $qcAfter) == $p->id)>{{ $p->name }}</option>@endforeach
                </select>
            </div>
        </div>

        <div class="d-flex gap-2 pt-3 border-top mt-4">
            <button type="submit" name="action" value="save" class="btn btn-light border">{{ __('stock_correction.save_draft') }}</button>
            <button type="submit" name="action" value="submit" class="btn btn-primary">{{ __('stock_correction.save_and_send') }}</button>
            <a href="{{ $c ? route('stock-corrections.show', $c->id) : route('stock-corrections.index') }}" class="btn btn-secondary">{{ __('production.cancel') }}</a>
        </div>
    </form>
</div>

<script>
    function scForm(cfg) {
        const fmt = (n) => { const v = Math.round(Number(n || 0) * 10000) / 10000; return Number.isInteger(v) ? String(v) : v.toFixed(4); };
        return {
            products: cfg.products, orders: cfg.orders, pos: cfg.pos, fmt: fmt,
            type: cfg.init.type, sourceType: cfg.init.sourceType || 'production_order', sourceId: cfg.init.sourceId || '',
            fromId: cfg.init.fromId || '', toId: cfg.init.toId || '', qty: cfg.init.qty, toQty: cfg.init.toQty,
            toQtyTouched: cfg.init.toQty !== '' && cfg.init.toQty !== null, process: cfg.init.process,
            prod(id) { return this.products.find(p => String(p.id) === String(id)); },
            unit(p) { return p.weight > 0 ? 'bag' : (p.unit || 'kg'); },
            get fromProduct() { return this.prod(this.fromId); },
            get toProduct() { return this.prod(this.toId); },
            get sourceOptions() {
                return this.sourceType === 'production_order'
                    ? this.orders.map(o => ({ id: o.id, label: o.number + ' — ' + (o.product || '') + ' (' + fmt(o.quantity) + ')' }))
                    : this.pos.map(o => ({ id: o.id, label: o.number }));
            },
            get poItems() { const o = this.pos.find(x => String(x.id) === String(this.sourceId)); return o ? o.items : []; },
            get toOptions() {
                const f = this.fromProduct;
                return this.products.filter(p => String(p.id) !== String(this.fromId) && (this.type !== 'repack' || (f && f.family && p.family === f.family)));
            },
            get kg() { const f = this.fromProduct; return Number(this.qty || 0) * (f && f.weight > 0 ? f.weight : 1); },
            get calcToQty() { const t = this.toProduct; return this.toId ? this.kg / (t && t.weight > 0 ? t.weight : 1) : 0; },
            get toQtyValue() { return (this.type === 'repack' || !this.toQtyTouched) ? (this.calcToQty ? Math.round(this.calcToQty * 10000) / 10000 : '') : this.toQty; },
            onSource() {
                if (this.sourceType === 'production_order') {
                    const o = this.orders.find(x => String(x.id) === String(this.sourceId));
                    this.fromId = o ? o.product_id : '';
                    if (o && !this.qty) this.qty = o.quantity;
                } else { this.fromId = ''; }
            },
            onFrom() { this.toId = ''; },
        };
    }
</script>
@endsection
