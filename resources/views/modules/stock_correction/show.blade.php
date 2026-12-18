@extends('layouts.duralux')

@section('title', $c->correction_number . ' | SaaS ERP')
@section('page-title', __('stock_correction.stock_corrections'))
@section('breadcrumb', $c->correction_number)

@php
    $q4 = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.') ?: '0';
    $unitOf = fn ($p) => $p?->uom?->code ?: 'MT';
@endphp

@section('content')
<div class="erp-single-panel">
    @if(session('success'))<div class="alert alert-success py-2 fs-12">{{ session('success') }}</div>@endif
    @if(session('error'))<div class="alert alert-danger py-2 fs-12">{{ session('error') }}</div>@endif

    <div class="d-flex align-items-center gap-2 mb-3 flex-wrap">
        <h5 class="fw-bold mb-0 font-monospace">{{ $c->correction_number }}</h5>
        <span class="badge bg-soft-primary text-primary">{{ __('stock_correction.status_' . $c->status) }}</span>
        <div class="ms-auto d-flex gap-2 flex-wrap">
            <a href="{{ route('stock-corrections.index') }}" class="btn btn-sm btn-light border">Back to List</a>
            @if($c->isEditable())
                <a href="{{ route('stock-corrections.edit', $c->id) }}" class="btn btn-sm btn-light border"><i class="feather-edit me-1"></i>{{ __('stock_correction.edit') }}</a>
                <form method="POST" action="{{ route('stock-corrections.submit', $c->id) }}">@csrf
                    <button class="btn btn-sm btn-primary">{{ __('stock_correction.send_for_approval') }}</button>
                </form>
            @endif
            @if($c->status === 'submitted' && $canApprove)
                <form method="POST" action="{{ route('stock-corrections.approve', $c->id) }}" class="d-flex gap-1">@csrf
                    <input type="text" name="note" class="form-control form-control-sm" style="width:180px" placeholder="{{ __('stock_correction.note_optional') }}">
                    <button class="btn btn-sm btn-success" onclick="return confirm('{{ __('stock_correction.confirm_approve') }}')">{{ __('stock_correction.approve') }}</button>
                </form>
                <form method="POST" action="{{ route('stock-corrections.reject', $c->id) }}" class="d-flex gap-1">@csrf
                    <input type="text" name="note" required class="form-control form-control-sm" style="width:200px" placeholder="{{ __('stock_correction.note_required') }}">
                    <button class="btn btn-sm btn-outline-danger">{{ __('stock_correction.reject') }}</button>
                </form>
            @endif
            @if($c->status === 'approved' && (! $c->process_required || $c->process_status === 'done'))
                <form method="POST" action="{{ route('stock-corrections.complete', $c->id) }}" onsubmit="return confirm('{{ __('stock_correction.confirm_complete') }}')">@csrf
                    <button class="btn btn-sm btn-success"><i class="feather-check-circle me-1"></i>{{ __('stock_correction.complete') }}</button>
                </form>
            @endif
            @if(! $c->isFinished() && $c->status !== 'submitted')
                <form method="POST" action="{{ route('stock-corrections.cancel', $c->id) }}" onsubmit="return confirm('{{ __('stock_correction.confirm_cancel') }}')">@csrf
                    <button class="btn btn-sm btn-outline-secondary">{{ __('stock_correction.cancel') }}</button>
                </form>
            @endif
        </div>
    </div>

    @if($c->status === 'submitted')<div class="alert alert-warning py-2 fs-12">{{ __('stock_correction.waiting_note') }}</div>@endif
    @if($c->status === 'rejected')<div class="alert alert-danger py-2 fs-12"><strong>{{ __('stock_correction.status_rejected') }}:</strong> {{ $c->decision_note }} — {{ __('stock_correction.rejected_hint') }}</div>@endif
    @if($c->status === 'completed')<div class="alert alert-success py-2 fs-12">{{ __('stock_correction.completed_note') }}</div>@endif

    <div class="row g-3 mb-3">
        <div class="col-md-6">
            <div class="card border h-100">
                <div class="card-header bg-light py-2 fw-bold fs-12">Correction Details</div>
                <div class="card-body p-0">
                    <table class="table table-sm fs-12 mb-0">
                        <tr><th class="ps-3" style="width:38%">{{ __('stock_correction.warehouse') }}</th><td>{{ $c->warehouse?->name }}</td></tr>
                        <tr><th class="ps-3">{{ __('stock_correction.from_product') }}</th><td class="fw-semibold">{{ $c->fromProduct?->name }}</td></tr>
                        <tr><th class="ps-3">{{ __('stock_correction.to_product') }}</th><td class="fw-semibold">{{ $c->toProduct?->name }}</td></tr>
                        <tr><th class="ps-3">{{ __('stock_correction.quantity') }}</th><td class="font-monospace">{{ $q4($c->from_quantity) }} {{ $unitOf($c->fromProduct) }} → {{ $q4($c->to_quantity) }} {{ $unitOf($c->toProduct) }} ({{ $q4($c->quantity_kg) }} kg)</td></tr>
                        <tr><th class="ps-3">{{ __('stock_correction.linked_to') }}</th><td>@if($source)@if(!empty($source['url']))<a href="{{ $source['url'] }}">{{ $source['label'] }}</a>@else{{ $source['label'] }}@endif ({{ $source['type'] }})@else Direct (None) @endif</td></tr>
                        <tr><th class="ps-3">{{ __('stock_correction.extra_cost') }}</th><td>{{ $c->extra_cost !== null ? format_currency($c->extra_cost) : '—' }}</td></tr>
                        <tr><th class="ps-3">{{ __('stock_correction.reason') }}</th><td>{{ $c->reason ?: '—' }}</td></tr>
                        <tr><th class="ps-3">{{ __('stock_correction.requested_by') }}</th><td>{{ $c->requester?->name }} · {{ $c->created_at?->format('d M Y H:i') }}</td></tr>
                        @if($c->decided_at)<tr><th class="ps-3">{{ $c->status === 'rejected' ? __('stock_correction.status_rejected') : __('stock_correction.status_approved') }}</th><td>{{ $c->decider?->name }} · {{ $c->decided_at->format('d M Y H:i') }}@if($c->decision_note) — {{ $c->decision_note }}@endif</td></tr>@endif
                    </table>
                </div>
            </div>
        </div>

        <div class="col-md-6">
            @if($c->process_required)
                <div class="card border h-100">
                    <div class="card-header bg-light py-2 fw-bold fs-12 d-flex align-items-center">
                        <i class="feather-tool me-1"></i>{{ __('stock_correction.process') }}
                        <span class="badge bg-light text-dark border ms-2">{{ __('stock_correction.process_' . $c->process_status) }}</span>
                    </div>
                    <div class="card-body py-2 fs-12">
                        <div class="mb-2">{{ $c->process_description }}</div>
                        @if($c->status === 'approved' && $c->process_status === 'none')
                            <form method="POST" action="{{ route('stock-corrections.process.start', $c->id) }}">@csrf
                                <button class="btn btn-sm btn-primary">{{ __('stock_correction.process_start') }}</button>
                            </form>
                        @endif
                        @if($c->process_status === 'running')
                            <form method="POST" action="{{ route('stock-corrections.process.log', $c->id) }}" class="d-flex gap-1 mb-2">@csrf
                                <input type="text" name="entry" required class="form-control form-control-sm" placeholder="{{ __('stock_correction.process_entry_ph') }}">
                                <input type="number" step="0.0001" min="0" name="quantity" class="form-control form-control-sm" style="width:110px" placeholder="{{ __('stock_correction.quantity') }}">
                                <button class="btn btn-sm btn-light border">{{ __('stock_correction.process_add') }}</button>
                            </form>
                            <form method="POST" action="{{ route('stock-corrections.process.finish', $c->id) }}" onsubmit="return confirm('{{ __('stock_correction.process_confirm_finish') }}')">@csrf
                                <button class="btn btn-sm btn-success">{{ __('stock_correction.process_finish') }}</button>
                            </form>
                        @endif
                        @if($c->processLogs->isNotEmpty())
                            <table class="table table-sm mt-2 mb-0">
                                @foreach($c->processLogs as $l)
                                    <tr>
                                        <td class="text-muted" style="width:120px">{{ $l->logged_at?->format('d M H:i') }}</td>
                                        <td><span class="badge bg-light text-dark border">{{ __('stock_correction.process_ev_' . $l->event) }}</span> {{ $l->entry }} @if($l->quantity !== null)({{ $q4($l->quantity) }})@endif</td>
                                        <td class="text-muted text-end">{{ $l->user?->name }}</td>
                                    </tr>
                                @endforeach
                            </table>
                        @endif
                    </div>
                </div>
            @else
                <div class="card border h-100">
                    <div class="card-header bg-light py-2 fw-bold fs-12">Workflow &amp; Movement</div>
                    <div class="card-body fs-12 text-muted">
                        Direct stock conversion without an intermediate rework process. Once approved, click <strong>Complete (move stock)</strong> to deduct from the source product and credit the target product in the selected warehouse.
                    </div>
                </div>
            @endif
        </div>
    </div>
</div>
@endsection
