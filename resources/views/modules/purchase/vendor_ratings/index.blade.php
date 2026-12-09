@extends('layouts.duralux')

@section('title', 'Vendor Rating | SaaS ERP')
@section('page-title', 'Vendor Rating Scorecard')
@section('breadcrumb', 'Purchase / Vendor Rating')

@php
    $num = fn ($v) => \App\Domains\Purchase\Services\VendorRatingService::num($v);
    $monthValue = $month->format('Y-m');
@endphp

@section('page-actions')
    <div class="d-flex gap-2 flex-wrap">
        <a href="{{ route('purchase.vendor-capas.index') }}" class="btn btn-sm btn-light border fw-semibold"><i class="feather-alert-circle me-1"></i>Vendor CAPAs</a>
    </div>
@endsection

@section('content')
<div class="card border-0 shadow-sm mb-3">
    <div class="card-body">
        <div class="row g-2 align-items-end">
            <div class="col-lg-8">
                <form method="GET" class="row g-2 align-items-end">
                    <div class="col-md-4">
                        <label class="form-label fs-11 fw-bold text-uppercase text-muted mb-1">Month</label>
                        <input type="month" name="month" value="{{ $monthValue }}" class="form-control form-control-sm">
                    </div>
                    <div class="col-md-5">
                        <label class="form-label fs-11 fw-bold text-uppercase text-muted mb-1">Vendor</label>
                        <select name="vendor_id" class="form-select form-select-sm">
                            <option value="">All vendors</option>
                            @foreach($vendors as $v)
                                <option value="{{ $v->id }}" @selected((string) request('vendor_id') === (string) $v->id)>{{ $v->code ? $v->code . ' · ' : '' }}{{ $v->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-3"><button class="btn btn-sm btn-light border w-100"><i class="feather-filter me-1"></i>Show</button></div>
                </form>
            </div>
            <div class="col-lg-4">
                @if($canEdit)
                <div class="d-flex gap-2 justify-content-lg-end flex-wrap">
                    {{-- Run now: this month so far, any time. An interim snapshot, no CAPA. --}}
                    <form method="POST" action="{{ route('purchase.vendor-ratings.calculate') }}">
                        @csrf
                        <input type="hidden" name="month" value="{{ now()->format('Y-m') }}">
                        <input type="hidden" name="vendor_id" value="{{ request('vendor_id') }}">
                        <button type="submit" class="btn btn-sm btn-primary fw-bold" title="Rates {{ now()->format('F Y') }} up to today and keeps the result as a snapshot">
                            <i class="feather-play me-1"></i>Run scorecard now
                        </button>
                    </form>
                    @if($monthValue !== now()->format('Y-m'))
                        <form method="POST" action="{{ route('purchase.vendor-ratings.calculate') }}">
                            @csrf
                            <input type="hidden" name="month" value="{{ $monthValue }}">
                            <input type="hidden" name="vendor_id" value="{{ request('vendor_id') }}">
                            <button type="submit" class="btn btn-sm btn-light border fw-semibold" onclick="return confirm('Run the rating of {{ $month->format('F Y') }}? It is saved as a new snapshot; existing cards are not changed.')">
                                <i class="feather-refresh-cw me-1"></i>Run {{ $month->format('M Y') }}
                            </button>
                        </form>
                    @endif
                </div>
                @endif
            </div>
        </div>
        <div class="text-muted fs-11 mt-2">
            Weights: quality {{ $weights['quality'] }}, delivery {{ $weights['delivery'] }}, price {{ $weights['price'] }}, documents {{ $weights['documents'] }}.
            Grade A at 90 or more, B from 75 to 89.99, C below 75. The month-end card is made automatically on the 1st of every month for the month before and never changes;
            "Run scorecard now" rates the month so far at any time. Every run is kept as a snapshot below.
        </div>
    </div>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-body">
        @php $shownRun = $ratings->first(); @endphp
        <h6 class="fw-bold mb-3">
            {{ $month->format('F Y') }}
            @if($shownRun)
                <span class="badge {{ $shownRun->run_type === 'monthly' ? 'bg-soft-success text-success' : 'bg-soft-secondary text-secondary' }} ms-1">{{ $shownRun->typeLabel() }}</span>
                <span class="text-muted fs-11 fw-normal ms-1">
                    {{ $shownRun->period_start?->format('d M') }} to {{ $shownRun->period_end?->format('d M Y') }}, calculated {{ $shownRun->calculated_at?->format('d M Y H:i') }}
                </span>
            @endif
        </h6>
        <div class="table-responsive">
            <table class="table align-middle fs-12 mb-0">
                <thead class="bg-light text-uppercase fs-10 fw-bold text-muted">
                    <tr>
                        <th>Vendor</th>
                        <th class="text-end">Quality ({{ $weights['quality'] }})</th>
                        <th class="text-end">Delivery ({{ $weights['delivery'] }})</th>
                        <th class="text-end">Price ({{ $weights['price'] }})</th>
                        <th class="text-end">Documents ({{ $weights['documents'] }})</th>
                        <th class="text-end">Total</th>
                        <th>Grade</th>
                        <th>CAPA</th>
                    </tr>
                </thead>
                <tbody>
                @forelse($ratings as $r)
                    <tr>
                        <td>
                            <a href="{{ route('purchase.vendor-ratings.show', $r->id) }}" class="fw-bold">{{ $r->vendor_name }}</a>
                            <div class="text-muted fs-10">{{ $r->vendor?->code }}</div>
                        </td>
                        <td class="text-end font-monospace">{{ $num($r->quality_score) }}<div class="text-muted fs-10">{{ $num($r->accepted_qty) }} of {{ $num($r->received_qty) }} MT accepted</div></td>
                        <td class="text-end font-monospace">{{ $num($r->delivery_score) }}<div class="text-muted fs-10">{{ $r->deliveries_on_time }} of {{ $r->deliveries }} on time</div></td>
                        <td class="text-end font-monospace">{{ $num($r->price_score) }}</td>
                        <td class="text-end font-monospace">{{ $num($r->documents_score) }}<div class="text-muted fs-10">{{ $r->documents_received }} of {{ $r->documents_required }} documents</div></td>
                        <td class="text-end font-monospace fw-bold">{{ $num($r->total_score) }}</td>
                        <td><span class="badge bg-soft-{{ $r->gradeBadge() }} text-{{ $r->gradeBadge() }} fs-12">{{ $r->grade }}</span></td>
                        <td>
                            @if($r->capa)
                                <a href="{{ route('purchase.vendor-capas.show', $r->capa->id) }}">{{ $r->capa->capa_number }}</a>
                                <span class="badge {{ $r->capa->isOpen() ? 'bg-soft-warning text-warning' : 'bg-soft-success text-success' }}">{{ $r->capa->isOpen() ? 'Open' : 'Closed' }}</span>
                            @else
                                <span class="text-muted">-</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="text-center text-muted py-4">No rating for {{ $month->format('F Y') }} yet. Use "Calculate now", or wait for the automatic run on the 1st of the next month.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <div class="text-muted fs-11 mt-3">
            A part with no data in the month shows n/a (for example no vendor bill for the price, or no document check on the tickets); the total is then scaled over the parts that have data. Click a vendor to see every delivery behind the score.
        </div>
    </div>
</div>

<div class="card border-0 shadow-sm mt-3">
    <div class="card-body">
        <h6 class="fw-bold mb-3">All snapshots (every month, newest first)</h6>
        <div class="table-responsive">
            <table class="table table-sm align-middle fs-12 mb-0">
                <thead class="bg-light text-uppercase fs-10 fw-bold text-muted">
                    <tr><th>Month</th><th>Taken</th><th>Card</th><th>Covers up to</th><th>By</th><th class="text-end">Vendors</th><th>Grades</th><th></th></tr>
                </thead>
                <tbody>
                @forelse($history as $run)
                    @php $isShown = $ratings->isNotEmpty() && $ratings->first()->run_key === $run['key']; @endphp
                    <tr class="{{ $isShown ? 'table-active' : '' }}">
                        <td class="fw-bold">{{ $run['month']?->format('M Y') }}</td>
                        <td>{{ $run['at']?->format('d M Y H:i') }}</td>
                        <td><span class="badge {{ $run['type'] === 'monthly' ? 'bg-soft-success text-success' : 'bg-soft-secondary text-secondary' }}">{{ $run['label'] }}</span></td>
                        <td>{{ $run['until']?->format('d M Y') }}</td>
                        <td>{{ $run['by'] ? ($userNames[$run['by']] ?? 'User ' . $run['by']) : 'Automatic month-end run' }}</td>
                        <td class="text-end">{{ $run['count'] }}</td>
                        <td class="fs-11">{{ $run['grades'] }}</td>
                        <td class="text-end">
                            @if($isShown) <span class="text-muted fs-11">shown above</span>
                            @else <a href="{{ route('purchase.vendor-ratings.index', array_filter(['month' => $run['month']->format('Y-m'), 'run' => $run['key']])) }}">Open</a> @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="text-center text-muted py-3">No snapshot yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <div class="text-muted fs-11 mt-2">A snapshot never changes. The month-end card is the first run of a finished month and the only one that raises a CAPA; later runs of that month are re-runs, and a run of the month still going on is an interim run.</div>
    </div>
</div>
@endsection
