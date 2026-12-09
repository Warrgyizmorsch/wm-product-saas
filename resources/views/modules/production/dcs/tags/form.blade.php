@extends('layouts.duralux')

@php $isEdit = $tag->exists; @endphp
@section('title', ($isEdit ? 'Edit' : 'New') . ' DCS Tag | SaaS ERP')
@section('page-title', ($isEdit ? 'Edit' : 'New') . ' DCS Tag')
@section('breadcrumb', 'DCS / Plant Data')

@section('content')
    @php
        $v = fn (string $f, $default = null) => old($f, $tag->{$f} ?? $default);
        $num = fn ($x) => $x === null || $x === '' ? '' : $x + 0;
    @endphp
    <div class="erp-single-panel bg-white">
        @include('modules.production.dcs._nav', ['active' => 'tags'])
        <form method="POST" action="{{ $isEdit ? route('production.dcs.tags.update', $tag->id) : route('production.dcs.tags.store') }}">
            @csrf
            @if($isEdit) @method('PUT') @endif
            <div class="row g-3 fs-13">
                <div class="col-md-3"><label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Tag code *</label><input type="text" name="code" value="{{ $v('code') }}" class="form-control form-control-sm" maxlength="30" required></div>
                <div class="col-md-5"><label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Description *</label><input type="text" name="name" value="{{ $v('name') }}" class="form-control form-control-sm" maxlength="150" required></div>
                <div class="col-md-2">
                    <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Parameter *</label>
                    <select name="parameter" class="form-select form-select-sm" required>
                        @foreach(\App\Domains\Production\Models\ProductionDcsTag::PARAMETERS as $key => $label)<option value="{{ $key }}" @selected($v('parameter') === $key)>{{ $label }}</option>@endforeach
                    </select>
                </div>
                <div class="col-md-2"><label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Unit *</label><input type="text" name="unit" value="{{ $v('unit') }}" class="form-control form-control-sm" maxlength="20" placeholder="MT/h, °C, bar" required></div>

                <div class="col-md-4">
                    <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Instrument (machine)</label>
                    <select name="machine_id" class="form-select form-select-sm">
                        <option value="">None</option>
                        @foreach($machines as $m)<option value="{{ $m->id }}" @selected((int) $v('machine_id') === $m->id)>{{ $m->code }} - {{ $m->name }}</option>@endforeach
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Product measured (flow meters)</label>
                    <select name="product_id" class="form-select form-select-sm">
                        <option value="">None</option>
                        @foreach($products as $p)<option value="{{ $p->id }}" @selected((int) $v('product_id') === $p->id)>{{ $p->name }} ({{ $p->sku }})</option>@endforeach
                    </select>
                </div>
                <div class="col-md-2"><label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Sort order</label><input type="number" min="0" name="sort_order" value="{{ $v('sort_order', 0) }}" class="form-control form-control-sm"></div>
                <div class="col-md-2 d-flex align-items-end gap-3">
                    <div class="form-check"><input type="checkbox" class="form-check-input" name="in_hourly_sheet" value="1" id="hs" @checked($v('in_hourly_sheet', true))><label for="hs" class="form-check-label">Hourly sheet</label></div>
                    <div class="form-check"><input type="checkbox" class="form-check-input" name="is_active" value="1" id="ac" @checked($v('is_active', true))><label for="ac" class="form-check-label">Active</label></div>
                </div>

                <div class="col-md-3"><label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Normal minimum</label><input type="number" step="any" name="normal_min" value="{{ $num($v('normal_min')) }}" class="form-control form-control-sm"></div>
                <div class="col-md-3"><label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Normal maximum</label><input type="number" step="any" name="normal_max" value="{{ $num($v('normal_max')) }}" class="form-control form-control-sm"></div>
                <div class="col-md-3"><label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Alarm low</label><input type="number" step="any" name="alarm_low" value="{{ $num($v('alarm_low')) }}" class="form-control form-control-sm"></div>
                <div class="col-md-3"><label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Alarm high</label><input type="number" step="any" name="alarm_high" value="{{ $num($v('alarm_high')) }}" class="form-control form-control-sm"></div>

                <div class="col-md-3"><label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Calibration factor *</label><input type="number" step="0.000001" name="correction_factor" value="{{ $num($v('correction_factor', 1)) }}" class="form-control form-control-sm" required></div>
                <div class="col-md-3"><label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Factor effective from</label><input type="date" name="correction_effective_from" value="{{ $tag->correction_effective_from?->toDateString() ?? old('correction_effective_from') }}" class="form-control form-control-sm"></div>
                <div class="col-md-6"><label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">ERP use</label><input type="text" name="erp_use" value="{{ $v('erp_use') }}" class="form-control form-control-sm" maxlength="500" placeholder="Totalizer gives the backflush charge quantity"></div>
            </div>
            <div class="d-flex justify-content-end gap-2 mt-4 pt-3 border-top">
                <a href="{{ route('production.dcs.tags.index') }}" class="btn btn-light border px-4">Cancel</a>
                <button class="btn btn-primary px-4"><i class="feather-check me-1"></i> Save tag</button>
            </div>
        </form>
    </div>
@endsection
