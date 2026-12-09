@extends('layouts.duralux')

@section('title', 'Sample ' . $sample->sample_number . ' | SaaS ERP')
@section('page-title', 'Lab Sample ' . $sample->sample_number)
@section('breadcrumb', 'Quality Control')

@section('content')
    @if(session('success'))<x-ui.toast :auto="true" type="success" title="{{ session('success') }}" />@endif
    @if(session('error'))<x-ui.toast :auto="true" type="error" title="{{ session('error') }}" />@endif
    @if($errors->any())<x-ui.toast :auto="true" type="error" title="{{ $errors->first() }}" />@endif
    @php $fmt = fn ($v) => $v === null ? '-' : format_decimal($v, 4, ','); $k = 0; @endphp

    <div class="erp-single-panel bg-white">
        <div class="d-flex justify-content-between align-items-center mb-3">
            <div>
                <span class="badge bg-soft-{{ $sample->status === 'open' ? 'warning' : ($sample->result === 'passed' ? 'success' : 'danger') }} text-{{ $sample->status === 'open' ? 'warning' : ($sample->result === 'passed' ? 'success' : 'danger') }} me-2">
                    {{ $sample->status === 'open' ? 'Waiting for results' : ($sample->result === 'passed' ? 'Passed' : 'Out of specification') }}</span>
                <span class="text-muted fs-13">{{ $sample->sample_type === 'release' ? 'Release sample' : 'In-process sample' }}</span>
            </div>
            <a href="{{ route('production.lab.index') }}" class="btn btn-sm btn-light">All samples</a>
        </div>

        <div class="row g-3 mb-3 fs-13">
            <div class="col-md-3"><div class="text-muted fs-11 text-uppercase fw-bold">Material</div>{{ $sample->product?->name }}</div>
            <div class="col-md-3"><div class="text-muted fs-11 text-uppercase fw-bold">Batch</div>{{ $sample->batch?->batch_number ?? '-' }} @if($sample->quantity_mt)<span class="text-muted">({{ $fmt($sample->quantity_mt) }} MT)</span>@endif</div>
            <div class="col-md-2"><div class="text-muted fs-11 text-uppercase fw-bold">Tank</div>{{ $sample->tank?->code ?? '-' }}</div>
            <div class="col-md-2"><div class="text-muted fs-11 text-uppercase fw-bold">Sampled</div>{{ $sample->sampled_at->format('d M Y H:i') }}</div>
            <div class="col-md-2"><div class="text-muted fs-11 text-uppercase fw-bold">Retain until</div>{{ $sample->retain_until?->format('d M Y') }}</div>
            <div class="col-md-3"><div class="text-muted fs-11 text-uppercase fw-bold">Instrument</div>{{ $sample->machine?->name ?? '-' }}
                @if($overdue)<span class="badge bg-danger">calibration overdue</span>@endif</div>
            <div class="col-md-3"><div class="text-muted fs-11 text-uppercase fw-bold">Plan</div>{{ $sample->plan?->name }}</div>
            <div class="col-md-3"><div class="text-muted fs-11 text-uppercase fw-bold">Disposition</div>{{ $sample->disposition ?? '-' }}</div>
            <div class="col-md-3"><div class="text-muted fs-11 text-uppercase fw-bold">Tested by</div>{{ $sample->tester?->name ?? '-' }} {{ $sample->tested_at?->format('d M Y H:i') }}</div>
        </div>

        @if($sample->action)<div class="alert alert-danger fs-13 py-2"><i class="feather-alert-triangle me-1"></i>{{ $sample->action }}</div>@endif

        @if($sample->status === 'open')
            @if($overdue)
                <div class="alert alert-danger fs-13">Result entry is blocked: {{ $sample->machine?->name }} calibration was due on {{ $sample->machine?->next_maintenance_due_date?->format('d M Y') }}. Calibrate it first (maintenance work order).</div>
            @endif
            <form method="POST" action="{{ route('production.lab.results', $sample->id) }}">
                @csrf
                <table class="table align-middle fs-13">
                    <thead class="bg-light text-muted"><tr><th>Parameter</th><th>Specification</th><th style="width:220px">Result</th><th></th></tr></thead>
                    <tbody>
                        @foreach($plan?->parameters ?? [] as $p)
                            @php
                                $labels = $service->isRange($p->name) ? ['IBP', 'FBP'] : [null];
                                $spec = ($p->min_value !== null && $p->max_value !== null) ? rtrim(rtrim(number_format($p->min_value, 4), '0'), '.') . ' - ' . rtrim(rtrim(number_format($p->max_value, 4), '0'), '.')
                                    : ($p->min_value !== null ? '>= ' . rtrim(rtrim(number_format($p->min_value, 4), '0'), '.') : '<= ' . rtrim(rtrim(number_format((float) $p->max_value, 4), '0'), '.'));
                            @endphp
                            @foreach($labels as $label)
                                <tr>
                                    <td>{{ $p->name }} @if($label)<span class="text-muted">({{ $label }})</span>@endif</td>
                                    <td>{{ $spec }}</td>
                                    <td>
                                        <input type="hidden" name="readings[{{ $k }}][parameter_id]" value="{{ $p->id }}">
                                        <input type="hidden" name="readings[{{ $k }}][label]" value="{{ $label }}">
                                        <input type="number" step="0.0001" name="readings[{{ $k }}][value]" value="{{ old("readings.$k.value", !$label ? ($calculated[$p->id] ?? null) : null) }}" class="form-control form-control-sm" @disabled($overdue)>
                                        @if(!$label && isset($calculated[$p->id]))<input type="hidden" name="readings[{{ $k }}][calculated]" value="1">@endif
                                    </td>
                                    <td class="fs-12 text-muted">@if(!$label && isset($calculated[$p->id]))calculated from the parent batches (weighted average); overwrite to enter a measured value @endif</td>
                                </tr>
                                @php $k++; @endphp
                            @endforeach
                        @endforeach
                    </tbody>
                </table>
                <button class="btn btn-primary" @disabled($overdue)>Save results</button>
                @if($sample->sample_type === 'release')<span class="text-muted fs-12 ms-2">A release sample needs every parameter.</span>@endif
            </form>
        @else
            <table class="table align-middle fs-13">
                <thead class="bg-light text-muted"><tr><th>Parameter</th><th class="text-end">Result</th><th>Specification</th><th>Outcome</th></tr></thead>
                <tbody>
                    @foreach($sample->results as $r)
                        <tr>
                            <td>{{ $r->displayName() }}@if($r->calculated)<span class="fs-11 text-muted"> calculated from parent batches</span>@endif</td>
                            <td class="text-end fw-bold">{{ $fmt($r->value) }}</td><td>{{ $r->specText() }}</td>
                            <td><span class="badge bg-soft-{{ $r->outcome === 'pass' ? 'success' : 'danger' }} text-{{ $r->outcome === 'pass' ? 'success' : 'danger' }}">{{ $r->outcome === 'pass' ? 'Pass' : 'Out of spec' }}</span></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>

            @if($sample->sample_type === 'release')
                @if($sample->coa)
                    <a href="{{ route('production.lab.coas.show', $sample->coa->id) }}" class="btn btn-success"><i class="feather-file-text me-1"></i>{{ $sample->coa->coa_number }} (released)</a>
                @elseif($sample->result === 'passed')
                    <form method="POST" action="{{ route('production.lab.coa.issue', $sample->id) }}" onsubmit="return confirm('Release the Certificate of Analysis for batch {{ $sample->batch?->batch_number }}? The stock moves from quarantine to released.');">@csrf
                        <button class="btn btn-success">Release Certificate of Analysis</button>
                    </form>
                @endif
            @endif
        @endif
    </div>
@endsection
