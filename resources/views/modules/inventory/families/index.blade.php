@extends('layouts.duralux')

@section('title', __('inventory.product_families') . ' | SaaS ERP')
@section('page-title', __('inventory.product_families'))
@section('breadcrumb', __('inventory.product_families'))

@section('content')
<div class="erp-single-panel">
    <div class="d-flex align-items-center mb-1">
        <h5 class="fw-bold text-dark mb-0">{{ __('inventory.product_families') }}</h5>
        @can('create', \App\Domains\Inventory\Models\Product::class)
            <a href="{{ route('inventory.families.create') }}" class="btn btn-sm btn-primary ms-auto">
                <i class="feather-plus me-1"></i>{{ __('inventory.family_new') }}
            </a>
        @endcan
    </div>
    <p class="text-muted fs-12 mb-3">{{ __('inventory.family_hint') }}</p>

    <div class="table-responsive">
        <table class="table table-hover align-middle">
            <thead>
                <tr>
                    <th style="width:18%">{{ __('inventory.family_code') }}</th>
                    <th>{{ __('inventory.family_name') }}</th>
                    <th class="text-end" style="width:14%">{{ __('inventory.family_products_count') }}</th>
                    <th style="width:160px"></th>
                </tr>
            </thead>
            <tbody>
                @forelse($families as $family)
                    <tr>
                        <td class="fw-bold">{{ $family->code }}</td>
                        <td>
                            {{ $family->name }}
                            @if($family->isBagFamily())
                                <div class="fs-11 text-muted">{{ __('inventory.family_bag_note') }}</div>
                            @endif
                        </td>
                        <td class="text-end">{{ $counts[$family->code] ?? 0 }}</td>
                        <td class="text-end">
                            <a href="{{ route('inventory.families.edit', $family->id) }}" class="btn btn-xs btn-light border">{{ __('inventory.edit') }}</a>
                            @can('create', \App\Domains\Inventory\Models\Product::class)
                                @unless($family->isBagFamily())
                                    <form method="POST" action="{{ route('inventory.families.destroy', $family->id) }}" class="d-inline"
                                          onsubmit="return confirm(@js(__('inventory.family_delete_confirm')))">
                                        @csrf @method('DELETE')
                                        <button type="submit" class="btn btn-xs btn-light border text-danger">{{ __('inventory.delete') }}</button>
                                    </form>
                                @endunless
                            @endcan
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="text-center text-muted py-4">{{ __('inventory.family_none') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
