@extends('layouts.duralux')

@section('title', 'DCS Hourly Sheet | SaaS ERP')
@section('page-title', 'DCS Hourly Sheet')
@section('breadcrumb', 'DCS / Plant Data')

@section('page-actions')
    <a href="{{ route('production.dcs.readings.create', ['run' => $run, 'date' => $date]) }}" class="btn btn-primary">
        <i class="feather-plus me-2"></i>Enter Hourly Reading
    </a>
@endsection

@section('content')
    @php
        $fmt = fn ($v) => $v === null ? '-' : format_decimal($v, 4, ',');
        $tags = $grid['tags'];
        $prev = \Carbon\Carbon::parse($date)->subDay()->toDateString();
        $next = \Carbon\Carbon::parse($date)->addDay()->toDateString();

        // Merge consecutive Bad hours of a tag into one gap line.
        $gaps = [];
        foreach ($bad->groupBy('tag_id') as $tagId => $rows) {
            $rows = $rows->sortBy('reading_at')->values();
            $start = null; $prevAt = null; $n = 0;
            foreach ($rows as $r) {
                if ($start !== null && $r->reading_at->equalTo($prevAt->copy()->addHour())) {
                    $prevAt = $r->reading_at; $n++;
                    continue;
                }
                if ($start !== null) { $gaps[] = ['tag' => $rows->first()->tag, 'from' => $start, 'to' => $prevAt, 'hours' => $n]; }
                $start = $r->reading_at; $prevAt = $r->reading_at; $n = 1;
            }
            if ($start !== null) { $gaps[] = ['tag' => $rows->first()->tag, 'from' => $start, 'to' => $prevAt, 'hours' => $n]; }
        }
    @endphp

    <div class="erp-single-panel bg-white">
        @include('modules.production.dcs._nav', ['active' => 'hourly'])

        <form method="GET" action="{{ route('production.dcs.index') }}" class="row g-2 align-items-end mb-3 fs-13">
            <div class="col-md-3">
                <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Run</label>
                <select name="run" class="form-select form-select-sm">
                    <option value="">All runs</option>
                    @foreach($runs as $r)
                        <option value="{{ $r }}" @selected($run === $r)>{{ $r }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Date</label>
                <input type="date" name="date" value="{{ $date }}" class="form-control form-control-sm">
            </div>
            <div class="col-md-auto">
                <button class="btn btn-sm btn-primary">Show</button>
                <a href="{{ route('production.dcs.index', ['run' => $run, 'date' => $prev]) }}" class="btn btn-sm btn-light border"><i class="feather-chevron-left"></i> Previous day</a>
                <a href="{{ route('production.dcs.index', ['run' => $run, 'date' => $next]) }}" class="btn btn-sm btn-light border">Next day <i class="feather-chevron-right"></i></a>
            </div>
        </form>

        {{-- The hourly table of PDF 6.3 --}}
        <div class="table-responsive mb-4">
            <table class="table table-sm table-bordered align-middle mb-0 fs-13 text-center">
                <thead class="bg-light text-muted">
                    <tr>
                        <th class="text-start">Time</th>
                        @foreach($tags as $tag)
                            <th>
                                <div class="fw-bold text-dark">{{ $tag->code }}</div>
                                <div class="fs-11">{{ $tag->unit }}@if($tag->normal_min !== null || $tag->normal_max !== null) · normal {{ $fmt($tag->normal_min) }}–{{ $fmt($tag->normal_max) }}@endif</div>
                            </th>
                        @endforeach
                        <th>Quality</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($grid['rows'] as $row)
                        @php
                            $q = $row['quality'];
                            $qBadge = match ($q) {
                                'good' => ['success', 'Good'],
                                'substituted' => ['info', 'Substituted'],
                                'pending' => ['warning', 'Substituted, approval pending'],
                                'bad' => ['danger', 'Bad'],
                                default => ['secondary', 'No record'],
                            };
                        @endphp
                        <tr class="{{ $row['recorded'] ? '' : 'text-muted' }}">
                            <td class="text-start fw-bold">{{ $row['hour'] }}</td>
                            @foreach($tags as $tag)
                                @php $c = $row['cells'][$tag->id] ?? null; @endphp
                                <td>
                                    @if(!$c)
                                        <span class="text-muted">-</span>
                                    @elseif($c->quality === 'bad')
                                        <span class="badge bg-soft-danger text-danger">Bad</span>
                                    @elseif($c->quality === 'substituted')
                                        <span class="{{ $c->approved_at ? 'text-info' : 'text-warning' }} fw-bold" title="Substituted: {{ $c->reason_code }}{{ $c->approved_at ? ', approved' : ', waiting for approval' }}">{{ $fmt($c->value) }} <i class="feather-repeat fs-11"></i></span>
                                    @else
                                        <span class="{{ $tag->isOutsideNormal($c->value) ? 'text-warning fw-bold' : '' }}" @if($tag->isOutsideNormal($c->value)) title="Outside the normal band" @endif>{{ $fmt($c->value) }}</span>
                                    @endif
                                </td>
                            @endforeach
                            <td><span class="badge bg-soft-{{ $qBadge[0] }} text-{{ $qBadge[0] }}">{{ $qBadge[1] }}</span></td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot class="bg-light fw-bold">
                    <tr>
                        <td class="text-start">Day total / average</td>
                        @foreach($tags as $tag)
                            @php $t = $grid['totals'][$tag->id]; @endphp
                            <td>
                                @if($t['count'] === 0) - @elseif($tag->is_flow) {{ $fmt($t['sum']) }} <span class="fs-11 text-muted">MT</span> @else {{ $fmt($t['avg']) }} <span class="fs-11 text-muted">avg</span> @endif
                                <div class="fs-11 text-muted fw-normal">{{ $t['count'] }} h counted</div>
                            </td>
                        @endforeach
                        <td></td>
                    </tr>
                </tfoot>
            </table>
        </div>
        <p class="text-muted fs-12">
            Flow tags add up to the MT of the day. Substituted hours count only after supervisor approval.
            <span class="text-warning fw-bold">Amber</span> = outside the normal band, <span class="text-info fw-bold">blue</span> = substituted and approved.
        </p>

        {{-- Alarms of the day --}}
        <h6 class="fw-bold text-dark mt-4"><i class="feather-bell me-1 text-danger"></i> Alarms on {{ \Carbon\Carbon::parse($date)->format('d M Y') }}</h6>
        <div class="table-responsive mb-4">
            <table class="table table-sm align-middle fs-13 mb-0">
                <thead class="bg-light text-muted"><tr><th>Time</th><th>Tag</th><th>Type</th><th>Value</th><th>Limit</th><th>Duration</th><th>Remarks</th></tr></thead>
                <tbody>
                    @forelse($alarms as $a)
                        <tr>
                            <td>{{ $a->alarm_at->format('H:i') }}</td>
                            <td class="fw-bold">{{ $a->tag?->code }}</td>
                            <td><span class="badge bg-soft-danger text-danger">{{ ucfirst($a->alarm_type) }}</span></td>
                            <td>{{ $fmt($a->value) }} {{ $a->tag?->unit }}</td>
                            <td>{{ $fmt($a->limit_value) }}</td>
                            <td>{{ $a->duration_minutes }} min</td>
                            <td>{{ $a->remarks }}<span class="text-muted fs-11"> · no effect on posting</span></td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="text-center text-muted py-3">No alarm on this day.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{-- Data gaps --}}
        <h6 class="fw-bold text-dark"><i class="feather-alert-circle me-1 text-warning"></i> Data gaps (quality Bad)</h6>
        <div class="table-responsive mb-3">
            <table class="table table-sm align-middle fs-13 mb-0">
                <thead class="bg-light text-muted"><tr><th>Tag</th><th>From</th><th>To</th><th>Hours</th><th class="text-end">Action</th></tr></thead>
                <tbody>
                    @forelse($gaps as $g)
                        <tr>
                            <td class="fw-bold">{{ $g['tag']?->code }}</td>
                            <td>{{ $g['from']->format('d M Y H:i') }}</td>
                            <td>{{ $g['to']->format('d M Y H:i') }}</td>
                            <td>{{ $g['hours'] }}</td>
                            <td class="text-end">
                                <button type="button" class="btn btn-xs btn-outline-primary js-fill-gap"
                                    data-tag="{{ $g['tag']?->id }}" data-from-date="{{ $g['from']->toDateString() }}" data-from-hour="{{ (int) $g['from']->format('H') }}"
                                    data-to-date="{{ $g['to']->toDateString() }}" data-to-hour="{{ (int) $g['to']->format('H') }}"
                                    data-value="{{ $g['tag'] && $g['tag']->normal_min !== null && $g['tag']->normal_max !== null ? ($g['tag']->normal_min + $g['tag']->normal_max) / 2 : '' }}">
                                    Substitute
                                </button>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="text-center text-muted py-3">No open gap.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <form method="POST" action="{{ route('production.dcs.readings.substitute') }}" id="substitute-form" class="border rounded p-3 mb-4 bg-light fs-13">
            @csrf
            <input type="hidden" name="run_reference" value="{{ $run }}">
            <div class="fw-bold text-dark mb-2">Fill a gap by substitution <span class="text-muted fw-normal">(needs a reason code and a supervisor's approval; the daily charge stays unchanged)</span></div>
            <div class="row g-2 align-items-end">
                <div class="col-md-2">
                    <label class="form-label fs-11 text-uppercase text-muted mb-1">Tag</label>
                    <select name="tag_id" class="form-select form-select-sm" required>
                        @foreach($allTags as $t)<option value="{{ $t->id }}">{{ $t->code }}</option>@endforeach
                    </select>
                </div>
                <div class="col-md-2"><label class="form-label fs-11 text-uppercase text-muted mb-1">From date</label><input type="date" name="from_date" class="form-control form-control-sm" value="{{ $date }}" required></div>
                <div class="col-md-1"><label class="form-label fs-11 text-uppercase text-muted mb-1">Hour</label><input type="number" name="from_hour" min="0" max="23" class="form-control form-control-sm" value="0" required></div>
                <div class="col-md-2"><label class="form-label fs-11 text-uppercase text-muted mb-1">To date</label><input type="date" name="to_date" class="form-control form-control-sm" value="{{ $date }}" required></div>
                <div class="col-md-1"><label class="form-label fs-11 text-uppercase text-muted mb-1">Hour</label><input type="number" name="to_hour" min="0" max="23" class="form-control form-control-sm" value="0" required></div>
                <div class="col-md-2"><label class="form-label fs-11 text-uppercase text-muted mb-1">Value per hour</label><input type="number" step="any" name="value" class="form-control form-control-sm" required></div>
                <div class="col-md-2">
                    <label class="form-label fs-11 text-uppercase text-muted mb-1">Reason code</label>
                    <select name="reason_code" class="form-select form-select-sm" required>
                        @foreach($reasonCodes as $code => $label)<option value="{{ $code }}" title="{{ $label }}">{{ $code }}</option>@endforeach
                    </select>
                </div>
                <div class="col-md-10"><input type="text" name="remarks" class="form-control form-control-sm" placeholder="Remarks (optional)"></div>
                <div class="col-md-2"><button class="btn btn-sm btn-primary w-100">Substitute</button></div>
            </div>
        </form>

        {{-- Waiting for supervisor approval --}}
        <h6 class="fw-bold text-dark"><i class="feather-user-check me-1 text-info"></i> Substitutions waiting for supervisor approval</h6>
        <form method="POST" action="{{ route('production.dcs.readings.approve') }}">
            @csrf
            <div class="table-responsive mb-2">
                <table class="table table-sm align-middle fs-13 mb-0">
                    <thead class="bg-light text-muted"><tr><th style="width:30px"></th><th>Tag</th><th>Hour</th><th>Value</th><th>Reason</th><th>Remarks</th></tr></thead>
                    <tbody>
                        @forelse($pending as $p)
                            <tr>
                                <td><input type="checkbox" name="ids[]" value="{{ $p->id }}" class="form-check-input js-pending" checked></td>
                                <td class="fw-bold">{{ $p->tag?->code }}</td>
                                <td>{{ $p->reading_at->format('d M Y H:i') }}</td>
                                <td>{{ $fmt($p->value) }} {{ $p->tag?->unit }}</td>
                                <td><span class="badge bg-soft-warning text-warning">{{ $p->reason_code }}</span></td>
                                <td>{{ $p->remarks }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="text-center text-muted py-3">Nothing is waiting for approval.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($pending->isNotEmpty())
                <button class="btn btn-sm btn-success"><i class="feather-check me-1"></i> Approve selected</button>
            @endif
        </form>
    </div>
@endsection

@push('scripts')
<script>
    document.querySelectorAll('.js-fill-gap').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var f = document.getElementById('substitute-form');
            f.tag_id.value = btn.dataset.tag;
            f.from_date.value = btn.dataset.fromDate; f.from_hour.value = btn.dataset.fromHour;
            f.to_date.value = btn.dataset.toDate; f.to_hour.value = btn.dataset.toHour;
            if (btn.dataset.value !== '') { f.value.value = btn.dataset.value; }
            f.scrollIntoView({behavior: 'smooth', block: 'center'});
            f.value.focus();
        });
    });
</script>
@endpush
