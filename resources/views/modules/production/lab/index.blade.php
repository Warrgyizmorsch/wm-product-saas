@extends('layouts.duralux')

@section('title', 'Lab Samples | SaaS ERP')
@section('page-title', 'Lab Samples (QC-03)')
@section('breadcrumb', 'Quality Control')

@section('content')
    @if(session('success'))<x-ui.toast :auto="true" type="success" title="{{ session('success') }}" />@endif
    @if(session('error'))<x-ui.toast :auto="true" type="error" title="{{ session('error') }}" />@endif
    @if($errors->any())<x-ui.toast :auto="true" type="error" title="{{ $errors->first() }}" />@endif
    @php $fmt = fn ($v) => $v === null ? '-' : format_decimal($v, 4, ','); @endphp

    <div class="erp-single-panel bg-white">
        {{-- Instruments and their calibration --}}
        @if($instruments->isNotEmpty())
            <div class="row g-2 mb-3">
                @foreach($instruments as $m)
                    <div class="col-md-4">
                        <div class="border rounded p-2 fs-13 {{ $m->calibration_overdue ? 'border-danger bg-soft-danger' : '' }}">
                            <div class="fw-bold">{{ $m->name }} <span class="text-muted">({{ $m->code }})</span></div>
                            <div class="fs-12">Calibration due {{ $m->next_maintenance_due_date?->format('d M Y') ?? '-' }}
                                @if($m->calibration_overdue)<span class="badge bg-danger ms-1">OVERDUE: result entry blocked</span>@else<span class="badge bg-soft-success text-success ms-1">Current</span>@endif
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif

        {{-- Register a sample --}}
        <div class="card mb-3"><div class="card-body">
            <h6 class="fw-bold mb-2">Register a sample</h6>
            <form method="POST" action="{{ route('production.lab.store') }}" class="row g-2 align-items-end fs-13">
                @csrf
                <div class="col-md-2">
                    <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Type</label>
                    <select name="sample_type" class="form-select form-select-sm" required>
                        <option value="in_process">In-process</option>
                        <option value="release">Release (for a CoA)</option>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Batch</label>
                    <select name="production_batch_id" class="form-select form-select-sm" required>
                        <option value="">Select...</option>
                        @foreach($batches as $b)<option value="{{ $b->id }}">{{ $b->batch_number }} - {{ $b->product?->name }} ({{ $fmt($b->actual_quantity) }} MT)</option>@endforeach
                    </select>
                </div>
                <div class="col-md-2"><label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Covers (MT)</label><input type="number" step="0.0001" min="0" name="quantity_mt" class="form-control form-control-sm"></div>
                <div class="col-md-3">
                    <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Instrument</label>
                    <select name="machine_id" class="form-select form-select-sm">
                        <option value="">None</option>
                        @foreach($instruments as $m)<option value="{{ $m->id }}">{{ $m->name }}</option>@endforeach
                    </select>
                </div>
                <div class="col-md-2"><button class="btn btn-sm btn-primary w-100">Register</button></div>
            </form>
        </div></div>

        @if($open->isNotEmpty())
            <div class="alert alert-warning fs-13 py-2">
                <span class="fw-bold">Waiting for results:</span>
                @foreach($open as $s)<a href="{{ route('production.lab.show', $s->id) }}" class="badge bg-white text-dark border ms-1">{{ $s->sample_number }} {{ $s->batch?->batch_number ?? $s->product?->name }}</a>@endforeach
            </div>
        @endif

        {{-- QC-03 filters --}}
        <form method="GET" class="row g-2 align-items-end mb-3 fs-13">
            <div class="col-md-3">
                <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Material</label>
                <select name="product_id" class="form-select form-select-sm"><option value="">All</option>@foreach($products as $p)<option value="{{ $p->id }}" @selected(($filters['product_id'] ?? '') == $p->id)>{{ $p->name }}</option>@endforeach</select>
            </div>
            <div class="col-md-2"><label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Parameter</label><input type="text" name="parameter" value="{{ $filters['parameter'] ?? '' }}" class="form-control form-control-sm"></div>
            <div class="col-md-2"><label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">From</label><input type="date" name="from" value="{{ $filters['from'] ?? '' }}" class="form-control form-control-sm"></div>
            <div class="col-md-2"><label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">To</label><input type="date" name="to" value="{{ $filters['to'] ?? '' }}" class="form-control form-control-sm"></div>
            <div class="col-md-2">
                <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Show</label>
                <select name="outcome" class="form-select form-select-sm"><option value="">All results</option><option value="fail" @selected(($filters['outcome'] ?? '') === 'fail')>Out of spec only</option></select>
            </div>
            <div class="col-md-auto"><button class="btn btn-sm btn-light-brand">Show</button></div>
        </form>

        <div class="table-responsive">
            <table class="table table-hover align-middle fs-13 mb-0">
                <thead class="bg-light text-muted">
                    <tr><th>Sample</th><th>Date</th><th>Material</th><th>Batch / covers</th><th>Parameter</th><th class="text-end">Result</th><th>Spec</th><th>Status</th><th>Action</th><th>Disposition</th></tr>
                </thead>
                <tbody>
                    @forelse($rows as $r)
                        @php $s = $r->sample; @endphp
                        <tr>
                            <td><a href="{{ route('production.lab.show', $s->id) }}" class="fw-bold text-primary">{{ $s->sample_number }}</a><div class="fs-11 text-muted">{{ $s->sample_type === 'release' ? 'Release' : 'In-process' }}</div></td>
                            <td>{{ $s->sampled_at->format('d M Y') }}</td>
                            <td>{{ $s->product?->name }}</td>
                            <td>{{ $s->batch?->batch_number ?? '-' }}@if($s->quantity_mt)<div class="fs-11 text-muted">{{ $fmt($s->quantity_mt) }} MT</div>@endif</td>
                            <td>{{ $r->displayName() }}@if($r->calculated)<div class="fs-11 text-muted">calculated from parent batches</div>@endif</td>
                            <td class="text-end fw-bold">{{ $fmt($r->value) }}</td>
                            <td>{{ $r->specText() }}</td>
                            <td><span class="badge bg-soft-{{ $r->outcome === 'pass' ? 'success' : 'danger' }} text-{{ $r->outcome === 'pass' ? 'success' : 'danger' }}">{{ $r->outcome === 'pass' ? 'Pass' : 'Out of spec' }}</span></td>
                            <td class="fs-12">{{ $r->outcome === 'fail' ? $s->action : '' }}</td>
                            <td>{{ $s->disposition }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="10" class="text-center text-muted py-4">No results yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endsection
