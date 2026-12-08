@extends('layouts.duralux')

@section('title', 'Gate Pass ' . $pass->gate_pass_number . ' | SaaS ERP')
@section('page-title', 'Gate Pass ' . $pass->gate_pass_number)
@section('breadcrumb')
    <a href="{{ route('weighbridge.gate-passes.index') }}">Gate passes</a> &gt; {{ $pass->gate_pass_number }}
@endsection

@section('page-actions')
    <div class="d-flex gap-2 flex-wrap d-print-none">
        <a href="{{ route('weighbridge.gate-passes.index') }}" class="btn btn-sm btn-light border fw-semibold"><i class="feather-arrow-left me-1"></i>Back</a>
        @if($pass->status !== 'exited')
            <form method="POST" action="{{ route('weighbridge.gate-passes.exit', $pass->id) }}" class="d-inline">
                @csrf
                <button class="btn btn-sm btn-success fw-bold" onclick="return confirm('Mark this vehicle as left the plant?')"><i class="feather-log-out me-1"></i>Mark as left the plant</button>
            </form>
        @endif
        <button onclick="window.print()" class="btn btn-sm btn-light border fw-semibold"><i class="feather-printer me-1"></i>Print</button>
    </div>
@endsection

@section('content')
<div class="card border-0 shadow-sm mx-auto" style="max-width: 760px;">
    <div class="card-body p-4">
        <div class="d-flex justify-content-between align-items-start mb-3">
            <div>
                <div class="fs-10 text-muted text-uppercase fw-bold">Gate pass · rejected goods going out</div>
                <h4 class="fw-bold mb-0">{{ $pass->gate_pass_number }}</h4>
            </div>
            <span class="badge {{ $pass->status === 'exited' ? 'bg-soft-success text-success' : 'bg-soft-warning text-warning' }} fs-12">{{ $pass->status === 'exited' ? 'Left the plant' : 'Issued' }}</span>
        </div>
        <table class="table table-sm fs-13 mb-3">
            <tr><th style="width:30%">Vehicle</th><td class="font-monospace fw-bold">{{ $pass->vehicle_number }}</td></tr>
            <tr><th>Driver</th><td>{{ $pass->driver_name ?: '-' }}</td></tr>
            <tr><th>Vendor</th><td>{{ $pass->vendor?->name }}</td></tr>
            <tr><th>Goods</th><td>{{ $pass->product?->name }}, {{ rtrim(rtrim(number_format((float) $pass->quantity, 4, '.', ','), '0'), '.') }} {{ $pass->ticket?->uom_code }}</td></tr>
            <tr><th>Weighbridge ticket</th><td>{{ $pass->ticket?->ticket_number }}</td></tr>
            <tr><th>Return challan</th><td>{{ $pass->returnChallan?->challan_number }}</td></tr>
            <tr><th>Reason</th><td>{{ $pass->reason }}</td></tr>
            <tr><th>Issued</th><td>{{ $pass->issued_at?->format('d M Y H:i') }}</td></tr>
            <tr><th>Left the plant</th><td>{{ $pass->exited_at?->format('d M Y H:i') ?? '-' }}</td></tr>
        </table>
        <div class="row text-center mt-4 pt-3 fs-11 text-muted">
            <div class="col-4"><div class="border-top pt-1">Issued by</div></div>
            <div class="col-4"><div class="border-top pt-1">Security</div></div>
            <div class="col-4"><div class="border-top pt-1">Driver</div></div>
        </div>
    </div>
</div>
@endsection
