@extends('layouts.duralux')

@section('title', $coa->coa_number . ' | SaaS ERP')
@section('page-title', 'Certificate of Analysis ' . $coa->coa_number)
@section('breadcrumb', 'Quality Control')

@section('content')
    @php $fmt = fn ($v) => $v === null ? '-' : format_decimal($v, 4, ','); @endphp
    @if(session('success'))<x-ui.toast :auto="true" type="success" title="{{ session('success') }}" />@endif
    <div class="erp-single-panel bg-white" style="max-width: 820px;">
        <div class="d-flex justify-content-between align-items-start mb-3 d-print-none">
            <a href="{{ route('production.lab.coas.index') }}" class="btn btn-sm btn-light">CoA register</a>
            <button onclick="window.print()" class="btn btn-sm btn-primary"><i class="feather-printer me-1"></i>Print</button>
        </div>

        <div class="text-center mb-3">
            <h4 class="fw-bold mb-0">Certificate of Analysis</h4>
            <div class="text-muted fs-13">{{ $coa->coa_number }}</div>
        </div>
        <table class="table table-borderless fs-13 mb-3">
            <tr><td class="text-muted" style="width:25%">Material</td><td class="fw-bold">{{ $coa->product?->name }}</td><td class="text-muted" style="width:25%">Batch</td><td class="fw-bold">{{ $coa->batch_number }}</td></tr>
            <tr><td class="text-muted">Sample</td><td>{{ $coa->sample?->sample_number }}</td><td class="text-muted">Sampled</td><td>{{ $coa->sample?->sampled_at?->format('d M Y H:i') }}</td></tr>
            <tr><td class="text-muted">Released on</td><td>{{ $coa->released_at->format('d M Y H:i') }}</td><td class="text-muted">Retain sample until</td><td>{{ $coa->retain_until?->format('d M Y') }}</td></tr>
        </table>
        <table class="table table-bordered align-middle fs-13">
            <thead class="bg-light"><tr><th>Parameter</th><th class="text-end">Result</th><th>Specification</th><th>Outcome</th></tr></thead>
            <tbody>
                @foreach($coa->lines as $l)
                    <tr><td>{{ $l['parameter'] }}@if(!empty($l['calculated']))<div class="fs-11 text-muted">weighted average of the merged batches</div>@endif</td><td class="text-end fw-bold">{{ $fmt($l['value']) }}</td><td>{{ $l['spec'] }}</td><td>{{ $l['outcome'] }}</td></tr>
                @endforeach
            </tbody>
        </table>
        <div class="d-flex justify-content-between mt-4 fs-13">
            <div>Status: <span class="fw-bold text-success">{{ strtoupper($coa->status) }}</span></div>
            <div>Signed by: <span class="fw-bold">{{ $coa->signer?->name ?? '-' }}</span></div>
        </div>
    </div>
@endsection
