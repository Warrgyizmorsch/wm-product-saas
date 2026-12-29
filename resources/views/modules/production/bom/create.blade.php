@extends('layouts.duralux')

@section('title', __('production.create_bom') . ' | SaaS ERP')
@section('page-title', __('production.create_bom'))
@section('breadcrumb', __('production.create_bom'))

@section('content')
    <div class="alert alert-soft-info border border-info fs-12 mb-3">
        <i class="feather-git-branch me-1"></i>
        <strong>WIP Flow Rule:</strong> An operation consumes a previous operation's WIP only when linked via <em>Previous OP materials</em> / dependencies. Parallel operations starting from raw materials create separate WIPs that merge at the downstream assembly operation.
    </div>
    @include('modules.production.bom.partials._form', [
        'mode'                 => 'create',
        'bom'                  => null,
        'copyFromBom'          => $copyFromBom ?? null,
        'copyMode'             => $copyMode ?? null,
        'suggestedVersion'     => $suggestedVersion ?? null,
        'selectedProductId'    => $selectedProductId ?? null,
        'selectedRoutingId'    => $selectedRoutingId ?? '',
        'copyItems'            => $copyItems ?? null,
        'products'             => $products,
        'materials'            => $materials,
        'uoms'                 => $uoms,
        'routings'             => $routings,
        'routingAdvisoriesMap' => $routingAdvisoriesMap ?? [],
    ])
@endsection
