@extends('layouts.duralux')

@section('title', 'CoA Register | SaaS ERP')
@section('page-title', 'Certificate of Analysis Register (QC-02)')
@section('breadcrumb', 'Quality Control')

@section('content')
    @php $fmt = fn ($v) => $v === null ? '-' : format_decimal($v, 4, ','); @endphp
    <div class="erp-single-panel bg-white">
        <form method="GET" class="row g-2 align-items-end mb-3 fs-13">
            <div class="col-md-3">
                <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Material</label>
                <select name="product_id" class="form-select form-select-sm"><option value="">All</option>@foreach($products as $p)<option value="{{ $p->id }}" @selected(($filters['product_id'] ?? '') == $p->id)>{{ $p->name }}</option>@endforeach</select>
            </div>
            <div class="col-md-2"><label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Batch</label><input type="text" name="batch" value="{{ $filters['batch'] ?? '' }}" class="form-control form-control-sm"></div>
            <div class="col-md-2"><label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">From</label><input type="date" name="from" value="{{ $filters['from'] ?? '' }}" class="form-control form-control-sm"></div>
            <div class="col-md-2"><label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">To</label><input type="date" name="to" value="{{ $filters['to'] ?? '' }}" class="form-control form-control-sm"></div>
            <div class="col-md-2">
                <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Outcome</label>
                <select name="outcome" class="form-select form-select-sm"><option value="">All</option><option value="pass" @selected(($filters['outcome'] ?? '') === 'pass')>Pass</option><option value="fail" @selected(($filters['outcome'] ?? '') === 'fail')>Fail</option></select>
            </div>
            <div class="col-md-auto"><button class="btn btn-sm btn-light-brand">Show</button></div>
        </form>

        <div class="table-responsive">
            <table class="table table-hover align-middle fs-13 mb-0">
                <thead class="bg-light text-muted"><tr><th>CoA no</th><th>Batch</th><th>Material</th><th>Parameter</th><th class="text-end">Result</th><th>Spec</th><th>Outcome</th><th>Released on</th><th>Signed by</th></tr></thead>
                <tbody>
                    @forelse($coas as $c)
                        @foreach($c->lines as $i => $l)
                            <tr>
                                @if($i === 0)
                                    <td rowspan="{{ count($c->lines) }}" class="fw-bold"><a href="{{ route('production.lab.coas.show', $c->id) }}" class="text-primary">{{ $c->coa_number }}</a></td>
                                    <td rowspan="{{ count($c->lines) }}">{{ $c->batch_number }}</td>
                                    <td rowspan="{{ count($c->lines) }}">{{ $c->product?->name }}</td>
                                @endif
                                <td>{{ $l['parameter'] }}</td>
                                <td class="text-end fw-bold">{{ $fmt($l['value']) }}</td>
                                <td>{{ $l['spec'] }}</td>
                                <td><span class="badge bg-soft-{{ $l['outcome'] === 'Pass' ? 'success' : 'danger' }} text-{{ $l['outcome'] === 'Pass' ? 'success' : 'danger' }}">{{ $l['outcome'] }}</span></td>
                                @if($i === 0)
                                    <td rowspan="{{ count($c->lines) }}">{{ $c->released_at->format('d M Y') }}</td>
                                    <td rowspan="{{ count($c->lines) }}">{{ $c->signer?->name ?? '-' }}</td>
                                @endif
                            </tr>
                        @endforeach
                    @empty
                        <tr><td colspan="9" class="text-center text-muted py-4">No Certificate of Analysis released yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <p class="text-muted fs-12 mt-2 mb-0">Retain samples are kept 90 days from sampling.</p>
    </div>
@endsection
