@extends('layouts.duralux')

@section('title', 'Vendor Rating ' . $rating->vendor_name . ' | SaaS ERP')
@section('page-title', 'Vendor Rating: ' . $rating->vendor_name)
@section('breadcrumb')
    <a href="{{ route('purchase.vendor-ratings.index', ['month' => $rating->period_month->format('Y-m'), 'run' => $rating->run_key]) }}">Vendor Rating</a> &gt; {{ $rating->vendor_name }} &gt; {{ $rating->period_month->format('F Y') }}
@endsection

@php
    $num = fn ($v) => \App\Domains\Purchase\Services\VendorRatingService::num($v);
    $d = $rating->details ?? [];
    $deliveries = collect($d['deliveries'] ?? []);
    $priceLines = collect($d['price_lines'] ?? []);
    $rows = [
        ['Quality', $rating->quality_score, $weights['quality'], $num($rating->accepted_qty) . ' of ' . $num($rating->received_qty) . ' MT accepted (accepted over received x ' . $weights['quality'] . ')'],
        ['Delivery', $rating->delivery_score, $weights['delivery'], $rating->deliveries_on_time . ' of ' . $rating->deliveries . ' deliveries on time and accepted (x ' . $weights['delivery'] . ')'],
        ['Price', $rating->price_score, $weights['price'], 'PO rate against the cheapest rate of the month, billed rate against the PO rate (x ' . $weights['price'] . ')'],
        ['Documents', $rating->documents_score, $weights['documents'], $rating->documents_received . ' of ' . $rating->documents_required . ' documents received (x ' . $weights['documents'] . ')'],
    ];
@endphp

@section('page-actions')
    <a href="{{ route('purchase.vendor-ratings.index', ['month' => $rating->period_month->format('Y-m'), 'run' => $rating->run_key]) }}" class="btn btn-sm btn-light border fw-semibold"><i class="feather-arrow-left me-1"></i>Back</a>
@endsection

@section('content')
<div class="row g-3">
    <div class="col-lg-5">
        <div class="card border-0 shadow-sm">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start mb-3">
                    <div>
                        <div class="fs-11 text-uppercase fw-bold text-muted">
                            {{ $rating->period_month->format('F Y') }}
                            <span class="badge {{ $rating->run_type === 'monthly' ? 'bg-soft-success text-success' : 'bg-soft-secondary text-secondary' }} ms-1">{{ $rating->typeLabel() }}</span>
                        </div>
                        <div class="fs-11 text-muted">Covers {{ $rating->period_start?->format('d M') }} to {{ $rating->period_end?->format('d M Y') }}</div>
                        <div class="fs-3 fw-bold font-monospace">{{ $num($rating->total_score) }} <span class="fs-6 text-muted">of 100</span></div>
                    </div>
                    <span class="badge bg-soft-{{ $rating->gradeBadge() }} text-{{ $rating->gradeBadge() }} fs-3">{{ $rating->grade }}</span>
                </div>
                <table class="table table-sm fs-12 mb-3">
                    @foreach($rows as [$label, $score, $max, $how])
                        <tr>
                            <th style="width:25%">{{ $label }}</th>
                            <td class="font-monospace fw-bold text-end" style="width:25%">{{ $num($score) }} <span class="text-muted fw-normal">/ {{ $max }}</span></td>
                            <td class="text-muted fs-11">{{ $score === null ? 'No data in this month, left out of the total.' : $how }}</td>
                        </tr>
                    @endforeach
                </table>
                @if(($d['weights_used'] ?? 100) < 100)
                    <div class="alert alert-light border fs-11 py-2">The total is scaled over {{ $d['weights_used'] }} of 100 points: the parts marked n/a had no data.</div>
                @endif
                <div class="fs-11 text-muted">
                    Snapshot taken {{ $rating->calculated_at?->format('d M Y H:i') }} {{ $rating->calculated_by ? 'by hand' : 'by the monthly automatic run' }}. It does not change when the data changes later.
                </div>
                <div class="mt-3">
                    @if($rating->capa)
                        CAPA: <a href="{{ route('purchase.vendor-capas.show', $rating->capa->id) }}" class="fw-bold">{{ $rating->capa->capa_number }}</a>
                        <span class="badge {{ $rating->capa->isOpen() ? 'bg-soft-warning text-warning' : 'bg-soft-success text-success' }}">{{ $rating->capa->isOpen() ? 'Open' : 'Closed' }}</span>
                    @else
                        <span class="text-muted fs-12">No CAPA (grade A).</span>
                    @endif
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-7">
        <div class="card border-0 shadow-sm mb-3">
            <div class="card-body">
                <h6 class="fw-bold text-uppercase fs-11 text-muted mb-3">Deliveries of the month ({{ $deliveries->count() }})</h6>
                <div class="table-responsive">
                    <table class="table table-sm align-middle fs-12 mb-0">
                        <thead class="bg-light text-uppercase fs-10 fw-bold text-muted">
                            <tr><th>Ref</th><th>Date</th><th>PO</th><th class="text-end">Received</th><th class="text-end">Rejected</th><th>On time</th><th>Papers</th></tr>
                        </thead>
                        <tbody>
                        @foreach($deliveries as $x)
                            <tr>
                                <td class="fw-bold">{{ $x['ref'] }}<div class="fs-10 text-muted">{{ $x['kind'] === 'tanker' ? 'Tanker' : 'Receipt' }}</div></td>
                                <td>{{ $x['date'] }}</td>
                                <td>{{ $x['po'] }}</td>
                                <td class="text-end font-monospace">{{ $num($x['received']) }}</td>
                                <td class="text-end font-monospace {{ $x['rejected'] > 0 ? 'text-danger fw-bold' : '' }}">{{ $num($x['rejected']) }}</td>
                                <td>
                                    @if($x['on_time']) <span class="badge bg-soft-success text-success">Yes</span>
                                    @elseif($x['rejected'] > 0) <span class="badge bg-soft-danger text-danger" title="{{ $x['cause'] }}">Rejected</span>
                                    @else <span class="badge bg-soft-warning text-warning">Late</span> @endif
                                </td>
                                <td class="fs-11">
                                    @if(($x['docs_required'] ?? 0) === 0) <span class="text-muted">not checked</span>
                                    @elseif(empty($x['docs_missing'])) <span class="text-success">complete</span>
                                    @else <span class="text-danger">missing: {{ implode(', ', $x['docs_missing']) }}</span> @endif
                                </td>
                            </tr>
                            @if(!empty($x['cause']))
                                <tr><td colspan="7" class="fs-11 text-danger border-0 pt-0">{{ $x['cause'] }}</td></tr>
                            @endif
                        @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="card border-0 shadow-sm">
            <div class="card-body">
                <h6 class="fw-bold text-uppercase fs-11 text-muted mb-3">Price lines</h6>
                @if($priceLines->isEmpty())
                    <div class="text-muted fs-12">No purchase order line with a rate for the deliveries of this month.</div>
                @else
                    <table class="table table-sm align-middle fs-12 mb-0">
                        <thead class="bg-light text-uppercase fs-10 fw-bold text-muted">
                            <tr><th>PO</th><th>Item</th><th class="text-end">PO rate</th><th class="text-end">Cheapest rate</th><th class="text-end">Billed rate</th><th class="text-end">Factor</th></tr>
                        </thead>
                        <tbody>
                        @foreach($priceLines as $p)
                            <tr>
                                <td>{{ $p['po'] }}</td><td>{{ $p['item'] }}</td>
                                <td class="text-end font-monospace">{{ $num($p['po_rate']) }}</td>
                                <td class="text-end font-monospace">{{ $num($p['cheapest_rate']) }}</td>
                                <td class="text-end font-monospace">{{ $p['billed_rate'] === null ? 'no bill' : $num($p['billed_rate']) }}</td>
                                <td class="text-end font-monospace fw-bold">{{ $num($p['factor']) }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                    <div class="text-muted fs-11 mt-2">Factor 1 = full marks: the vendor had the cheapest rate of the month and billed as ordered. Lines are weighted by their value.</div>
                @endif
            </div>
        </div>
    </div>
</div>
@endsection
