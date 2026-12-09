@extends('layouts.duralux')

@section('title', 'DCS to ERP Reconciliation | SaaS ERP')
@section('page-title', 'DCS to ERP Reconciliation (PRD-04)')
@section('breadcrumb', 'DCS / Plant Data')

@section('content')
    @php
        $fmt = fn ($v) => $v === null ? '-' : format_decimal($v, 4, ',');
        $flowTags = $tags->where('is_flow', true);
    @endphp
    <div class="erp-single-panel bg-white">
        @include('modules.production.dcs._nav', ['active' => 'recon'])

        <form method="GET" action="{{ route('production.dcs.reconciliation') }}" class="row g-2 align-items-end mb-3 fs-13">
            <div class="col-md-3">
                <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Run</label>
                <select name="run" class="form-select form-select-sm">
                    <option value="">All runs</option>
                    @foreach($runs as $r)<option value="{{ $r }}" @selected($run === $r)>{{ $r }}</option>@endforeach
                </select>
            </div>
            <div class="col-md-2"><label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">From</label><input type="date" name="from" value="{{ $from }}" class="form-control form-control-sm"></div>
            <div class="col-md-2"><label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">To</label><input type="date" name="to" value="{{ $to }}" class="form-control form-control-sm"></div>
            <div class="col-md-2">
                <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Tag</label>
                <select name="tag_id" class="form-select form-select-sm">
                    <option value="">All tags</option>
                    @foreach($tags as $t)<option value="{{ $t->id }}" @selected($tagId === $t->id)>{{ $t->code }}</option>@endforeach
                </select>
            </div>
            <div class="col-md-auto"><button class="btn btn-sm btn-primary">Show</button></div>
        </form>

        <p class="text-muted fs-12">
            Instrument totals against what the ERP posted for the run: the tar issued to the run's orders for the feed meter, the finished goods received for a product meter.
            Pass criterion {{ $limits['totalizer'] }}%. The ERP holds hourly and shift totals, not raw seconds.
        </p>

        <div class="table-responsive mb-4">
            <table class="table table-hover align-middle fs-13 mb-0">
                <thead class="bg-light text-muted">
                    <tr><th>Tag</th><th>Description</th><th class="text-end">DCS total</th><th class="text-end">ERP posted</th><th class="text-end">Variance %</th><th>Result</th><th>Data quality</th><th class="text-end">Gap hours</th><th>Note</th></tr>
                </thead>
                <tbody>
                    @forelse($rows as $r)
                        @php $tag = $r['tag']; @endphp
                        <tr>
                            <td class="fw-bold text-primary">{{ $tag->code }}</td>
                            <td>{{ $tag->name }}<div class="fs-11 text-muted">{{ $tag->parameterLabel() }} · {{ $tag->unit }}</div></td>
                            @if($r['is_flow'])
                                <td class="text-end fw-bold">
                                    {{ $fmt($r['dcs_total']) }} MT
                                    <div class="fs-11 text-muted fw-normal">
                                        {{ $r['basis'] }}@if($r['basis'] === 'Totalizer') {{ $fmt($r['totalizer_start']->value) }} to {{ $fmt($r['totalizer_end']->value) }}@endif
                                        @if($r['basis'] === 'Totalizer' && $r['hourly_sum'] !== null) · hourly sum {{ $fmt($r['hourly_sum']) }}@endif
                                    </div>
                                </td>
                                <td class="text-end">{{ $r['erp_posted'] === null ? '-' : $fmt($r['erp_posted']) . ' MT' }}</td>
                                <td class="text-end">{{ $r['variance_pct'] === null ? '-' : ($r['variance_pct'] > 0 ? '+' : '') . $fmt($r['variance_pct']) }}</td>
                                <td>
                                    @if($r['within_limit'] === null)
                                        <span class="badge bg-soft-secondary text-muted">Not posted</span>
                                    @elseif($r['within_limit'])
                                        <span class="badge bg-soft-success text-success">Pass</span>
                                    @else
                                        <span class="badge bg-soft-danger text-danger">Needs approval</span>
                                    @endif
                                </td>
                            @else
                                <td class="text-end" colspan="4">
                                    <span class="text-muted fs-12">Average</span> <span class="fw-bold">{{ $fmt($r['avg']) }}</span>
                                    <span class="text-muted fs-12 ms-2">Min</span> {{ $fmt($r['min']) }}
                                    <span class="text-muted fs-12 ms-2">Max</span> {{ $fmt($r['max']) }} {{ $tag->unit }}
                                </td>
                            @endif
                            <td>
                                <span class="badge bg-soft-{{ $r['quality'] === 'Good' ? 'success' : ($r['gap_open'] > 0 ? 'danger' : 'info') }} text-dark">{{ $r['quality'] }}</span>
                            </td>
                            <td class="text-end {{ $r['gap_hours'] > 0 ? 'fw-bold text-warning' : '' }}">{{ $r['gap_hours'] }}</td>
                            <td class="fs-12">{{ implode('. ', $r['note']) ?: '-' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="text-center text-muted py-4">No DCS data for this selection.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="row g-4">
            {{-- Totalizer readings --}}
            <div class="col-lg-7">
                <h6 class="fw-bold text-dark"><i class="feather-hash me-1 text-primary"></i> Totalizer readings</h6>
                <div class="table-responsive mb-3">
                    <table class="table table-sm align-middle fs-13 mb-0">
                        <thead class="bg-light text-muted"><tr><th>Tag</th><th>Date and time</th><th class="text-end">Reading</th><th>Run</th><th>Remarks</th><th></th></tr></thead>
                        <tbody>
                            @forelse($totalizers as $t)
                                <tr>
                                    <td class="fw-bold">{{ $t->tag?->code }}</td>
                                    <td>{{ $t->reading_at->format('d M Y H:i') }}</td>
                                    <td class="text-end">{{ $fmt($t->value) }}</td>
                                    <td>{{ $t->run_reference ?? '-' }}</td>
                                    <td>{{ $t->remarks }}</td>
                                    <td class="text-end">
                                        <form method="POST" action="{{ route('production.dcs.totalizers.destroy', $t->id) }}" onsubmit="return confirm('Remove this totalizer reading?');">@csrf @method('DELETE')<button class="btn btn-xs btn-outline-danger"><i class="feather-trash-2"></i></button></form>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="6" class="text-center text-muted py-3">No totalizer reading. Without two readings the DCS total is the sum of the hourly values.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <form method="POST" action="{{ route('production.dcs.totalizers.store') }}" class="border rounded p-3 bg-light fs-13">
                    @csrf
                    <div class="fw-bold text-dark mb-2">Add a totalizer reading</div>
                    <div class="row g-2 align-items-end">
                        <div class="col-md-3">
                            <label class="form-label fs-11 text-uppercase text-muted mb-1">Flow meter *</label>
                            <select name="tag_id" class="form-select form-select-sm" required>@foreach($flowTags as $t)<option value="{{ $t->id }}">{{ $t->code }}</option>@endforeach</select>
                        </div>
                        <div class="col-md-3"><label class="form-label fs-11 text-uppercase text-muted mb-1">Date *</label><input type="date" name="read_date" class="form-control form-control-sm" required></div>
                        <div class="col-md-2"><label class="form-label fs-11 text-uppercase text-muted mb-1">Time *</label><input type="time" name="read_time" value="00:00" class="form-control form-control-sm" required></div>
                        <div class="col-md-4"><label class="form-label fs-11 text-uppercase text-muted mb-1">Reading *</label><input type="number" step="any" name="value" class="form-control form-control-sm" required placeholder="118420.0"></div>
                        <div class="col-md-4"><input type="text" name="run_reference" value="{{ $run }}" list="tot-runs" class="form-control form-control-sm" placeholder="Run reference" maxlength="40"><datalist id="tot-runs">@foreach($runs as $r)<option value="{{ $r }}">@endforeach</datalist></div>
                        <div class="col-md-5"><input type="text" name="remarks" class="form-control form-control-sm" placeholder="Remarks (optional)"></div>
                        <div class="col-md-3"><button class="btn btn-sm btn-primary w-100">Save reading</button></div>
                    </div>
                </form>
            </div>

            {{-- S14 quick checks --}}
            <div class="col-lg-5">
                <h6 class="fw-bold text-dark"><i class="feather-shield me-1 text-primary"></i> Posting controls (S14)</h6>
                @if($quick)
                    <div class="alert alert-{{ $quick['status'] === 'pass' ? 'success' : ($quick['status'] === 'invalid' ? 'secondary' : 'danger') }} fs-13 py-2">{{ $quick['message'] }}</div>
                @endif
                <form method="GET" action="{{ route('production.dcs.reconciliation') }}" class="border rounded p-3 mb-3 fs-13">
                    <input type="hidden" name="run" value="{{ $run }}"><input type="hidden" name="from" value="{{ $from }}"><input type="hidden" name="to" value="{{ $to }}">
                    <input type="hidden" name="qc_type" value="charge">
                    <div class="fw-bold mb-1">Manual charge entry against FT-101</div>
                    <div class="text-muted fs-12 mb-2">An operator-keyed charge more than {{ $limits['totalizer'] }}% away from the flow meter delivery is flagged for approval.</div>
                    <div class="row g-2">
                        <div class="col-6"><input type="number" step="any" name="qc_measured" class="form-control form-control-sm" placeholder="Operator keyed MT (120.0)" value="{{ request('qc_type') === 'charge' ? request('qc_measured') : '' }}" required></div>
                        <div class="col-6"><input type="number" step="any" name="qc_reference" class="form-control form-control-sm" placeholder="FT-101 delivery MT (118.9)" value="{{ request('qc_type') === 'charge' ? request('qc_reference') : '' }}" required></div>
                        <div class="col-12"><button class="btn btn-sm btn-outline-primary">Check</button></div>
                    </div>
                </form>
                <form method="GET" action="{{ route('production.dcs.reconciliation') }}" class="border rounded p-3 fs-13">
                    <input type="hidden" name="run" value="{{ $run }}"><input type="hidden" name="from" value="{{ $from }}"><input type="hidden" name="to" value="{{ $to }}">
                    <input type="hidden" name="qc_type" value="dip">
                    <div class="fw-bold mb-1">Flow meter sum against the dip-based receipt</div>
                    <div class="text-muted fs-12 mb-2">Dip-based quantity more than {{ $limits['dip'] }}% away from the flow meter sum needs approval with a reason.</div>
                    <div class="row g-2">
                        <div class="col-6"><input type="number" step="any" name="qc_measured" class="form-control form-control-sm" placeholder="Dip-based MT (357.2)" value="{{ request('qc_type') === 'dip' ? request('qc_measured') : '' }}" required></div>
                        <div class="col-6"><input type="number" step="any" name="qc_reference" class="form-control form-control-sm" placeholder="Flow meter sum MT (354.0)" value="{{ request('qc_type') === 'dip' ? request('qc_reference') : '' }}" required></div>
                        <div class="col-12"><button class="btn btn-sm btn-outline-primary">Check</button></div>
                    </div>
                </form>
            </div>
        </div>
    </div>
@endsection
