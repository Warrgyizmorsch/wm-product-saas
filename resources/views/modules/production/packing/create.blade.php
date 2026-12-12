@extends('layouts.duralux')

@php $order = $order ?? null; $isEdit = $order !== null; @endphp
@section('title', ($isEdit ? __('production.edit_packing_order') : __('production.new_packing_order')) . ' | SaaS ERP')
@section('page-title', $isEdit ? __('production.edit_packing_order') : __('production.new_packing_order'))
@section('breadcrumb', __('production.packing_orders'))

@section('content')
<div class="erp-single-panel">
    <h5 class="fw-bold text-dark mb-1">{{ $isEdit ? __('production.edit_packing_order') . ' ' . $order->order_number : __('production.new_packing_order') }}</h5>
    <p class="text-muted fs-12 mb-4">{{ __('production.packing_create_hint') }}</p>

    @if(session('error'))
        <div class="alert alert-danger">{{ session('error') }}</div>
    @endif
    @if($errors->any())
        <div class="alert alert-danger"><ul class="mb-0">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>
    @endif

    <form method="POST" action="{{ $isEdit ? route('production.packing.update', $order->id) : route('production.packing.store') }}" class="row g-3" id="packing-form">
        @csrf
        @if($isEdit) @method('PUT') @endif
        <div class="col-md-6">
            <label class="form-label">{{ __('production.unpacked_product') }} <span class="text-danger">*</span></label>
            <select name="source_product_id" id="source" class="form-select" required>
                <option value="">{{ __('production.packing_select') }}</option>
                @foreach($sources as $p)
                    <option value="{{ $p->id }}" data-family="{{ $p->family }}" @selected(old('source_product_id', $order?->packing_source_product_id) == $p->id)>{{ $p->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-6">
            <label class="form-label">{{ __('production.packed_product') }} <span class="text-danger">*</span></label>
            <select name="packed_product_id" id="packed" class="form-select" required>
                <option value="">{{ __('production.packing_select') }}</option>
                @foreach($packed as $p)
                    <option value="{{ $p->id }}" data-family="{{ $p->family }}" @selected(old('packed_product_id', $order?->product_id) == $p->id)>{{ $p->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-6">
            <label class="form-label">{{ __('production.packing_bag') }} <span class="text-danger">*</span></label>
            <select name="bag_product_id" class="form-select" required>
                <option value="">{{ __('production.packing_select') }}</option>
                @foreach($bags as $b)
                    <option value="{{ $b->id }}" @selected(old('bag_product_id', $order?->packing_bag_product_id) == $b->id)>{{ $b->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-6">
            <label class="form-label">{{ __('production.wip_warehouse') }} <span class="text-danger">*</span></label>
            <select name="warehouse_id" class="form-select" required>
                @foreach($warehouses as $w)
                    <option value="{{ $w->id }}" @selected(old('warehouse_id', $order?->packing_warehouse_id) == $w->id || (! old('warehouse_id', $order?->packing_warehouse_id) && stripos($w->name, 'wip') !== false))>{{ $w->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-4">
            <label class="form-label">{{ __('production.bags_to_pack') }} <span class="text-danger">*</span></label>
            <input type="number" name="quantity" value="{{ old('quantity', $order ? (float) $order->quantity_ordered : '') }}" step="any" min="0" class="form-control" required>
        </div>
        <div class="col-md-4">
            <label class="form-label">{{ __('production.start_date') }} <span class="text-danger">*</span></label>
            <input type="date" name="start_date" value="{{ old('start_date', $order ? $order->start_date->toDateString() : now()->toDateString()) }}" class="form-control" required>
        </div>
        <div class="col-md-4">
            <label class="form-label">{{ __('production.end_date') }} <span class="text-danger">*</span></label>
            <input type="date" name="end_date" value="{{ old('end_date', $order ? $order->end_date->toDateString() : now()->addDays(2)->toDateString()) }}" class="form-control" required>
        </div>
        <div class="col-12">
            <label class="form-label">{{ __('production.remarks') }}</label>
            <input type="text" name="description" value="{{ old('description', $order?->description) }}" class="form-control" maxlength="500">
        </div>
        <div class="col-12 d-flex gap-2">
            <button type="submit" class="btn btn-primary">{{ $isEdit ? __('production.save_changes') : __('production.create_packing_order') }}</button>
            <a href="{{ route('production.packing.index') }}" class="btn btn-light">{{ __('production.cancel') }}</a>
        </div>
    </form>
</div>

@push('scripts')
<script>
    // Only the pack sizes of the chosen unpacked product are offered (same product family).
    (function () {
        const source = document.getElementById('source');
        const packed = document.getElementById('packed');
        function filter() {
            const family = source.selectedOptions[0]?.dataset.family || '';
            Array.from(packed.options).forEach(o => {
                if (!o.value) return;
                o.hidden = !!family && o.dataset.family !== family;
            });
            if (packed.selectedOptions[0]?.hidden) packed.value = '';
        }
        source.addEventListener('change', filter);
        filter();
    })();
</script>
@endpush
@endsection
