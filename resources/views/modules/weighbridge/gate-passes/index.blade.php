@extends('layouts.duralux')

@section('title', 'Gate Passes | SaaS ERP')
@section('page-title', 'Gate Passes')
@section('breadcrumb', 'Weighbridge / Gate passes')

@section('content')
<div class="card border-0 shadow-sm">
    <div class="card-body">
        <div class="table-responsive">
            <table class="table align-middle fs-12 mb-0">
                <thead class="bg-light text-uppercase fs-10 fw-bold text-muted">
                    <tr><th>Gate pass</th><th>Issued</th><th>Vehicle</th><th>Vendor</th><th>Item</th><th class="text-end">Quantity</th><th>Ticket</th><th>Return challan</th><th>Status</th></tr>
                </thead>
                <tbody>
                @forelse($passes as $p)
                    <tr>
                        <td><a href="{{ route('weighbridge.gate-passes.show', $p->id) }}" class="fw-bold">{{ $p->gate_pass_number }}</a></td>
                        <td>{{ $p->issued_at?->format('d M Y H:i') }}</td>
                        <td class="font-monospace">{{ $p->vehicle_number }}</td>
                        <td>{{ $p->vendor?->name }}</td>
                        <td>{{ $p->product?->name }}</td>
                        <td class="text-end font-monospace">{{ rtrim(rtrim(number_format((float) $p->quantity, 4, '.', ','), '0'), '.') }}</td>
                        <td>@if($p->ticket)<a href="{{ route('weighbridge.tickets.show', $p->ticket->id) }}">{{ $p->ticket->ticket_number }}</a>@endif</td>
                        <td>@if($p->returnChallan)<a href="{{ route('weighbridge.return-challans.show', $p->returnChallan->id) }}">{{ $p->returnChallan->challan_number }}</a>@endif</td>
                        <td><span class="badge {{ $p->status === 'exited' ? 'bg-soft-success text-success' : 'bg-soft-warning text-warning' }}">{{ $p->status === 'exited' ? 'Left the plant' : 'Issued' }}</span></td>
                    </tr>
                @empty
                    <tr><td colspan="9" class="text-center text-muted py-4">No gate passes yet. One is issued when a rejected tanker is sent back.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-3"><x-ui.pagination :paginator="$passes" /></div>
    </div>
</div>
@endsection
