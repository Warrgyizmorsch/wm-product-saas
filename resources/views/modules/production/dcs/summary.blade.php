@extends('layouts.duralux')

@section('title', 'DCS Daily Summary | SaaS ERP')
@section('page-title', 'DCS Daily Summary')
@section('breadcrumb', 'DCS / Plant Data')

@section('content')
    @php
        $fmt = fn ($v) => $v === null ? '-' : format_decimal($v, 4, ',');
        $tags = $data['tags'];
    @endphp
    <div class="erp-single-panel bg-white">
        @include('modules.production.dcs._nav', ['active' => 'summary'])

        <form method="GET" action="{{ route('production.dcs.summary') }}" class="row g-2 align-items-end mb-3 fs-13">
            <div class="col-md-3">
                <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Run</label>
                <select name="run" class="form-select form-select-sm">
                    <option value="">All runs</option>
                    @foreach($runs as $r)<option value="{{ $r }}" @selected($run === $r)>{{ $r }}</option>@endforeach
                </select>
            </div>
            <div class="col-md-2"><label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">From</label><input type="date" name="from" value="{{ $from }}" class="form-control form-control-sm"></div>
            <div class="col-md-2"><label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">To</label><input type="date" name="to" value="{{ $to }}" class="form-control form-control-sm"></div>
            <div class="col-md-auto"><button class="btn btn-sm btn-primary">Show</button></div>
        </form>

        <p class="text-muted fs-12">Per day: flow meters show the MT of the day (sum of the hours that count), temperature and pressure show the average. Gap = hours that were Bad or missing, whether or not they were later substituted.</p>

        <div class="table-responsive">
            <table class="table table-sm table-bordered align-middle fs-13 text-center mb-0">
                <thead class="bg-light text-muted">
                    <tr>
                        <th class="text-start">Date</th>
                        @foreach($tags as $tag)
                            <th><div class="fw-bold text-dark">{{ $tag->code }}</div><div class="fs-11">{{ $tag->is_flow ? 'MT per day' : $tag->unit . ' avg' }}</div></th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @forelse($data['dates'] as $date)
                        <tr>
                            <td class="text-start fw-bold">
                                <a href="{{ route('production.dcs.index', ['run' => $run, 'date' => $date]) }}">{{ \Carbon\Carbon::parse($date)->format('d M Y') }}</a>
                            </td>
                            @foreach($tags as $tag)
                                @php $c = $data['cells'][$date][$tag->id] ?? null; @endphp
                                <td>
                                    @if(!$c) <span class="text-muted">-</span>
                                    @else
                                        <div class="fw-bold">{{ $fmt($c['value']) }}</div>
                                        <div class="fs-11 text-muted">{{ $c['hours'] }} h
                                            @if($c['gap'] > 0) · <span class="text-danger fw-bold">{{ $c['gap'] }} gap</span>@endif
                                            @if($c['pending'] > 0) · <span class="text-warning">{{ $c['pending'] }} pending</span>@elseif($c['substituted'] > 0) · <span class="text-info">{{ $c['substituted'] }} subst.</span>@endif
                                        </div>
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @empty
                        <tr><td colspan="{{ $tags->count() + 1 }}" class="text-center text-muted py-4">No hourly data for this selection.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endsection
