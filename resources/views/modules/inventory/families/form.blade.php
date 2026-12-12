@extends('layouts.duralux')

@php $isEdit = $family !== null; @endphp
@section('title', ($isEdit ? __('inventory.family_edit') : __('inventory.family_new')) . ' | SaaS ERP')
@section('page-title', $isEdit ? __('inventory.family_edit') : __('inventory.family_new'))
@section('breadcrumb', __('inventory.product_families'))

@section('content')
<div class="erp-single-panel">
    <h5 class="fw-bold text-dark mb-1">{{ $isEdit ? __('inventory.family_edit') . ': ' . $family->code : __('inventory.family_new') }}</h5>
    <p class="text-muted fs-12 mb-4">{{ __('inventory.family_hint') }}</p>

    @if($errors->any())
        <div class="alert alert-danger"><ul class="mb-0">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>
    @endif

    <form method="POST" action="{{ $isEdit ? route('inventory.families.update', $family->id) : route('inventory.families.store') }}" class="row g-3">
        @csrf
        @if($isEdit) @method('PUT') @endif

        <div class="col-md-4">
            <label class="form-label">{{ __('inventory.family_code') }} <span class="text-danger">*</span></label>
            <input type="text" name="code" value="{{ old('code', $family?->code) }}" maxlength="60" class="form-control text-uppercase" placeholder="FFG-1" @if($isEdit) readonly @else required @endif>
            @if($isEdit)
                <div class="fs-11 text-muted mt-1">{{ __('inventory.family_code_locked') }}</div>
            @endif
        </div>
        <div class="col-md-8">
            <label class="form-label">{{ __('inventory.family_name') }} <span class="text-danger">*</span></label>
            <input type="text" name="name" value="{{ old('name', $family?->name) }}" maxlength="255" class="form-control" required>
        </div>

        @if($family?->isBagFamily())
            <div class="col-12"><div class="alert alert-info py-1 px-2 fs-12 mb-0">{{ __('inventory.family_bag_note') }}</div></div>
        @endif

        <div class="col-12">
            <label class="form-label">{{ __('inventory.family_products') }}</label>
            <select name="product_ids[]" class="form-select" multiple data-placeholder="{{ __('inventory.family_products') }}">
                @php $picked = collect(old('product_ids', $memberIds))->map(fn ($v) => (int) $v)->all(); @endphp
                @foreach($products as $p)
                    <option value="{{ $p->id }}" @selected(in_array($p->id, $picked, true))>
                        {{ $p->name }} ({{ $p->sku }})@if($p->family && $p->family !== $family?->code) — {{ __('inventory.family_in_other', ['code' => $p->family]) }}@endif
                    </option>
                @endforeach
            </select>
            <div class="fs-11 text-muted mt-1">{{ __('inventory.family_products_hint') }}</div>
        </div>

        <div class="col-12 d-flex gap-2">
            <button type="submit" class="btn btn-primary">{{ __('inventory.family_save') }}</button>
            <a href="{{ route('inventory.families.index') }}" class="btn btn-light border">{{ __('inventory.cancel') }}</a>
        </div>
    </form>
</div>
@endsection
