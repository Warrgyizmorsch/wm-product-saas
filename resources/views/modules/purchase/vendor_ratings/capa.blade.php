@extends('layouts.duralux')

@section('title', 'CAPA ' . $capa->capa_number . ' | SaaS ERP')
@section('page-title', 'Vendor CAPA ' . $capa->capa_number)
@section('breadcrumb')
    <a href="{{ route('purchase.vendor-capas.index') }}">Vendor CAPAs</a> &gt; {{ $capa->capa_number }}
@endsection

@php
    $num = fn ($v) => \App\Domains\Purchase\Services\VendorRatingService::num($v);
    $open = $capa->isOpen();
@endphp

@section('page-actions')
    <div class="d-flex gap-2 flex-wrap">
        @if($capa->rating)
            <a href="{{ route('purchase.vendor-ratings.show', $capa->rating->id) }}" class="btn btn-sm btn-light border fw-semibold"><i class="feather-bar-chart-2 me-1"></i>Open the rating</a>
        @endif
        <a href="{{ route('purchase.vendor-capas.index') }}" class="btn btn-sm btn-light border fw-semibold"><i class="feather-arrow-left me-1"></i>Back</a>
    </div>
@endsection

@section('content')
<div class="row g-3">
    <div class="col-lg-4">
        <div class="card border-0 shadow-sm">
            <div class="card-body">
                <table class="table table-sm fs-12 mb-0">
                    <tr><th style="width:35%">CAPA</th><td class="fw-bold">{{ $capa->capa_number }}</td></tr>
                    <tr><th>Vendor</th><td>{{ $capa->vendor?->name }}</td></tr>
                    <tr><th>Month</th><td>{{ $capa->period_month->format('F Y') }}</td></tr>
                    <tr><th>Score</th><td class="font-monospace fw-bold">{{ $num($capa->score) }} of 100 · grade {{ $capa->grade }}</td></tr>
                    <tr><th>Status</th><td><span class="badge {{ $open ? 'bg-soft-warning text-warning' : 'bg-soft-success text-success' }}">{{ $open ? 'Open' : 'Closed' }}</span></td></tr>
                    @unless($open)
                        <tr><th>Closed</th><td>{{ $capa->closed_at?->format('d M Y H:i') }} by {{ $capa->closer?->name }}</td></tr>
                        @if($capa->closing_remarks)<tr><th>Remarks</th><td>{{ $capa->closing_remarks }}</td></tr>@endif
                    @endunless
                </table>
                <h6 class="fw-bold text-uppercase fs-11 text-muted mt-3 mb-2">Why it was raised</h6>
                <div class="fs-12">{{ $capa->reason }}</div>
            </div>
        </div>
    </div>

    <div class="col-lg-8">
        <div class="card border-0 shadow-sm mb-3">
            <div class="card-body">
                <form method="POST" action="{{ route('purchase.vendor-capas.update', $capa->id) }}">
                    @csrf @method('PUT')
                    <div class="row g-3">
                        <div class="col-12">
                            <label class="form-label fs-11 fw-bold text-uppercase text-muted">Root cause (why is this happening?)</label>
                            <textarea name="root_cause" rows="3" class="form-control" @disabled(!$open)>{{ old('root_cause', $capa->root_cause) }}</textarea>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fs-11 fw-bold text-uppercase text-muted">Corrective action</label>
                            <textarea name="corrective_action" rows="3" class="form-control" @disabled(!$open)>{{ old('corrective_action', $capa->corrective_action) }}</textarea>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fs-11 fw-bold text-uppercase text-muted">Preventive action</label>
                            <textarea name="preventive_action" rows="3" class="form-control" @disabled(!$open)>{{ old('preventive_action', $capa->preventive_action) }}</textarea>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fs-11 fw-bold text-uppercase text-muted">Owner</label>
                            <select name="owner_id" class="form-select" @disabled(!$open)>
                                <option value="">None</option>
                                @foreach($users as $u)
                                    <option value="{{ $u->id }}" @selected((string) old('owner_id', $capa->owner_id) === (string) $u->id)>{{ $u->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fs-11 fw-bold text-uppercase text-muted">Target date</label>
                            <input type="date" name="target_date" value="{{ old('target_date', $capa->target_date?->toDateString()) }}" class="form-control" @disabled(!$open)>
                        </div>
                    </div>
                    @if($open)
                        @if($canEdit)
                            <button type="submit" class="btn btn-primary fw-bold mt-3"><i class="feather-save me-1"></i>Save</button>
                        @endif
                    @endif
                </form>
            </div>
        </div>

        @if($open)
            @if($canEdit)
            <div class="card border-0 shadow-sm">
                <div class="card-body">
                    <h6 class="fw-bold text-uppercase fs-11 text-muted mb-3">Close this CAPA</h6>
                    <form method="POST" action="{{ route('purchase.vendor-capas.close', $capa->id) }}" onsubmit="return confirm('Close CAPA {{ $capa->capa_number }}? It cannot be reopened.')">
                        @csrf
                        <textarea name="closing_remarks" rows="2" class="form-control mb-2" placeholder="Closing remarks (optional)"></textarea>
                        <div class="form-text mb-2">Save the root cause and an action first; closing needs both.</div>
                        <button type="submit" class="btn btn-success fw-bold"><i class="feather-check-circle me-1"></i>Close CAPA</button>
                    </form>
                </div>
            </div>
            @endif
        @endif
    </div>
</div>
@endsection
