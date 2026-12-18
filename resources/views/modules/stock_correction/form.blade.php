@extends('layouts.duralux')

@section('title', __('stock_correction.stock_corrections') . ' | SaaS ERP')
@section('page-title', __('stock_correction.stock_corrections'))
@section('breadcrumb', $correction ? $correction->correction_number : __('stock_correction.new'))

@php
    $c = $correction;
    $cfg = [
        'products' => $products,
        'orders' => $productionOrders,
        'pos' => $purchaseOrders,
        'init' => [
            'sourceType' => old('source_type', $c?->source_type ?? ''),
            'sourceId' => old('source_id', $c?->source_id ?? ''),
            'fromId' => old('from_product_id', $c?->from_product_id ?? ''),
            'toId' => old('to_product_id', $c?->to_product_id ?? ''),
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

        <h5 class="fw-bold mb-1">{{ $c ? $c->correction_number : __('stock_correction.new') }}</h5>
        <p class="text-muted fs-12 mb-3">Transfer or convert Raw Materials and Finished Good pack variants in a selected warehouse. References are optional.</p>

        <input type="hidden" name="type" value="product">
        <input type="hidden" name="source_type" :value="sourceType">
        <input type="hidden" name="source_id" :value="sourceId">
        <input type="hidden" name="from_product_id" :value="fromId">
        <input type="hidden" name="to_product_id" :value="toId">
        <input type="hidden" name="to_quantity" :value="toQtyValue">

        <div class="row g-3">
            <div class="col-md-6">
                <label class="form-label fs-12 fw-semibold">{{ __('stock_correction.warehouse') }} <span class="text-danger">*</span></label>
                <select name="warehouse_id" class="form-select form-select-sm" required>
                    @foreach($warehouses as $w)
                        <option value="{{ $w->id }}" @selected(old('warehouse_id', $c?->warehouse_id) == $w->id)>{{ $w->name }}</option>
                    @endforeach
                </select>
            </div>

            <div class="col-md-6">
                <label class="form-label fs-12 fw-semibold">Reference (Optional)</label>
                <div class="d-flex gap-2">
                    <select class="form-select form-select-sm" x-model="sourceType" @change="sourceId = ''" style="max-width: 190px;">
                        <option value="">None (Direct)</option>
                        @if($productionOrders->isNotEmpty())
                            <option value="production_order">{{ __('stock_correction.source_production_order') }}</option>
                        @endif
                        @if($purchaseOrders->isNotEmpty())
                            <option value="purchase_order">{{ __('stock_correction.source_purchase_order') }}</option>
                        @endif
                    </select>
                    <select class="form-select form-select-sm" x-model="sourceId" @change="onSource()" x-show="sourceType !== ''" x-cloak>
                        <option value="">Select Order...</option>
                        <template x-for="o in sourceOptions" :key="sourceType + o.id">
                            <option :value="o.id" x-text="o.label"></option>
                        </template>
                    </select>
                </div>
            </div>

            <div class="col-md-6">
                <label class="form-label fs-12 fw-semibold">{{ __('stock_correction.from_product') }} <span class="text-danger">*</span></label>
                <select class="form-select form-select-sm" x-model="fromId" @change="onFrom()" required>
                    <option value="">Select Raw Material / FG Variant...</option>
                    <template x-for="p in products" :key="'f' + p.id">
                        <option :value="p.id" x-text="p.name + (p.sku ? ' (' + p.sku + ')' : '')"></option>
                    </template>
                </select>
            </div>

            <div class="col-md-6">
                <label class="form-label fs-12 fw-semibold">{{ __('stock_correction.to_product') }} <span class="text-danger">*</span></label>
                <select class="form-select form-select-sm" x-model="toId" required>
                    <option value="">Select Target Raw Material / FG Variant...</option>
                    <template x-for="p in toOptions" :key="'t' + p.id">
                        <option :value="p.id" x-text="p.name + (p.sku ? ' (' + p.sku + ')' : '')"></option>
                    </template>
                </select>
            </div>

            <div class="col-md-3">
                <label class="form-label fs-12 fw-semibold">{{ __('stock_correction.quantity') }} <span class="text-muted fw-normal" x-text="fromProduct ? '(' + fromProduct.unit + ')' : ''"></span> <span class="text-danger">*</span></label>
                <input type="number" step="0.0001" min="0.0001" name="from_quantity" class="form-control form-control-sm" x-model="qty" @input="if (!toQtyTouched) toQty = qty" required>
                <div class="fs-11 text-muted" x-show="kg > 0" x-text="fmt(kg) + ' kg'"></div>
            </div>

            <div class="col-md-3">
                <label class="form-label fs-12 fw-semibold">{{ __('stock_correction.becomes') }} <span class="text-muted fw-normal" x-text="toProduct ? '(' + toProduct.unit + ')' : ''"></span></label>
                <input type="number" step="0.0001" min="0.0001" class="form-control form-control-sm" :value="toQtyValue" @input="toQty = $event.target.value; toQtyTouched = true">
            </div>

            <div class="col-md-3">
                <label class="form-label fs-12 fw-semibold">{{ __('stock_correction.extra_cost') }}</label>
                <input type="number" step="0.01" min="0" name="extra_cost" class="form-control form-control-sm" value="{{ old('extra_cost', $c?->extra_cost) }}" placeholder="{{ __('stock_correction.extra_cost_ph') }}">
            </div>

            <div class="col-md-3">
                <label class="form-label fs-12 fw-semibold">{{ __('stock_correction.reason') }}</label>
                <input type="text" name="reason" maxlength="1000" class="form-control form-control-sm" value="{{ old('reason', $c?->reason) }}" placeholder="Optional reason...">
            </div>

            <div class="col-12">
                <div class="form-check mb-1">
                    <input type="checkbox" class="form-check-input" id="sc-process" name="process_required" value="1" x-model="process">
                    <label for="sc-process" class="form-check-label fs-12 fw-semibold">{{ __('stock_correction.process_required') }}</label>
                </div>
                <textarea name="process_description" rows="2" class="form-control form-control-sm" x-show="process" x-cloak maxlength="2000"
                          placeholder="{{ __('stock_correction.process_ph') }}">{{ old('process_description', $c?->process_description) }}</textarea>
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
            products: cfg.products,
            orders: cfg.orders,
            pos: cfg.pos,
            fmt: fmt,
            sourceType: cfg.init.sourceType || '',
            sourceId: cfg.init.sourceId || '',
            fromId: cfg.init.fromId || '',
            toId: cfg.init.toId || '',
            qty: cfg.init.qty,
            toQty: cfg.init.toQty,
            toQtyTouched: cfg.init.toQty !== '' && cfg.init.toQty !== null,
            process: cfg.init.process,
            prod(id) { return this.products.find(p => String(p.id) === String(id)); },
            get fromProduct() { return this.prod(this.fromId); },
            get toProduct() { return this.prod(this.toId); },
            get sourceOptions() {
                return this.sourceType === 'production_order'
                    ? this.orders.map(o => ({ id: o.id, label: o.number + ' — ' + (o.product || '') + ' (' + fmt(o.quantity) + ')' }))
                    : this.pos.map(o => ({ id: o.id, label: o.number }));
            },
            get toOptions() {
                return this.products.filter(p => String(p.id) !== String(this.fromId));
            },
            get kg() {
                const f = this.fromProduct;
                if (!f) return 0;
                const u = String(f.unit || '').toUpperCase();
                if (u === 'MT') return Number(this.qty || 0) * 1000;
                if (u === 'KG') return Number(this.qty || 0);
                return 0;
            },
            get toQtyValue() {
                return this.toQtyTouched ? this.toQty : (this.qty !== '' && this.qty !== null ? this.qty : '');
            },
            onSource() {
                if (this.sourceType === 'production_order') {
                    const o = this.orders.find(x => String(x.id) === String(this.sourceId));
                    if (o && o.product_id) this.fromId = o.product_id;
                    if (o && !this.qty) this.qty = o.quantity;
                }
            },
            onFrom() {
                if (String(this.toId) === String(this.fromId)) {
                    this.toId = '';
                }
            },
        };
    }
</script>
@endsection
