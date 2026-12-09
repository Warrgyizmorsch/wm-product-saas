@extends('layouts.duralux')

@section('title', 'New Joint Production Run | SaaS ERP')
@section('page-title', 'New Joint Production Run')
@section('breadcrumb', 'Production')

@section('content')
    @if(session('error'))<x-ui.toast :auto="true" type="error" title="{{ session('error') }}" />@endif
    @if($errors->any())<x-ui.toast :auto="true" type="error" title="{{ $errors->first() }}" />@endif

    <div class="erp-single-panel bg-white" style="max-width: 760px;">
        <p class="text-muted fs-13">A joint run takes ONE input (the BOM's input product) and makes all the BOM's outputs by yield %. The planned material is the BOM scaled to the quantity; it is requested and issued shift by shift.</p>
        <form method="POST" action="{{ route('production.joint.store') }}" class="row g-3 fs-13">
            @csrf
            <div class="col-12">
                <label class="form-label fw-bold fs-11 text-uppercase text-muted">Joint BOM</label>
                <select name="bom_id" class="form-select" required>
                    <option value="">Select...</option>
                    @foreach($boms as $bom)
                        <option value="{{ $bom->id }}" @selected(old('bom_id') == $bom->id)>
                            {{ $bom->bom_number }} - {{ $bom->bom_name }} ({{ $bom->outputs->count() }} outputs)
                        </option>
                    @endforeach
                </select>
                @if($boms->isEmpty())<div class="text-danger fs-12 mt-1">No approved joint BOM exists.</div>@endif
            </div>
            <div class="col-md-4"><label class="form-label fw-bold fs-11 text-uppercase text-muted">Input quantity (MT)</label><input type="number" step="0.0001" min="0" name="quantity" value="{{ old('quantity', 600) }}" class="form-control" required></div>
            <div class="col-md-4"><label class="form-label fw-bold fs-11 text-uppercase text-muted">Run number</label><input type="text" name="order_number" value="{{ old('order_number') }}" class="form-control" placeholder="Auto (CT-yymm-nn)"></div>
            <div class="col-md-2"><label class="form-label fw-bold fs-11 text-uppercase text-muted">Start</label><input type="date" name="start_date" value="{{ old('start_date', now()->toDateString()) }}" class="form-control"></div>
            <div class="col-md-2"><label class="form-label fw-bold fs-11 text-uppercase text-muted">End</label><input type="date" name="end_date" value="{{ old('end_date', now()->addDays(4)->toDateString()) }}" class="form-control"></div>

            @foreach($boms as $bom)
                <div class="col-12">
                    <div class="border rounded p-2 fs-12 bg-light">
                        <div class="fw-bold mb-1">{{ $bom->bom_number }} standard yields (per 100 MT input)</div>
                        @foreach($bom->outputs->sortBy('sequence') as $o)
                            <span class="badge bg-white text-dark border me-1 mb-1">{{ $o->product?->name }} {{ rtrim(rtrim(number_format($o->yield_percentage, 4), '0'), '.') }}%</span>
                        @endforeach
                    </div>
                </div>
            @endforeach

            <div class="col-12 d-flex gap-2">
                <button class="btn btn-primary">Create run</button>
                <a href="{{ route('production.joint.index') }}" class="btn btn-light">Cancel</a>
            </div>
        </form>
    </div>
@endsection
