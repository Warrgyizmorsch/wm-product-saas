@extends('layouts.duralux')

@section('title', 'Vendor CAPAs | SaaS ERP')
@section('page-title', 'Vendor CAPAs')
@section('breadcrumb', 'Purchase / Vendor CAPAs')

@php $num = fn ($v) => \App\Domains\Purchase\Services\VendorRatingService::num($v); @endphp

@section('page-actions')
    <a href="{{ route('purchase.vendor-ratings.index') }}" class="btn btn-sm btn-light border fw-semibold"><i class="feather-bar-chart-2 me-1"></i>Vendor Rating</a>
@endsection

@section('content')
<div class="card border-0 shadow-sm">
    <div class="card-body">
        <form method="GET" class="row g-2 mb-3">
            <div class="col-md-3">
                <select name="status" class="form-select form-select-sm">
                    <option value="">Open and closed</option>
                    <option value="open" @selected(request('status') === 'open')>Open</option>
                    <option value="closed" @selected(request('status') === 'closed')>Closed</option>
                </select>
            </div>
            <div class="col-md-2"><button class="btn btn-sm btn-light border w-100">Filter</button></div>
        </form>
        <div class="table-responsive">
            <table class="table align-middle fs-12 mb-0">
                <thead class="bg-light text-uppercase fs-10 fw-bold text-muted">
                    <tr><th>CAPA</th><th>Vendor</th><th>Month</th><th class="text-end">Score</th><th>Grade</th><th>Status</th><th>Reason</th></tr>
                </thead>
                <tbody>
                @forelse($capas as $c)
                    <tr>
                        <td><a href="{{ route('purchase.vendor-capas.show', $c->id) }}" class="fw-bold">{{ $c->capa_number }}</a></td>
                        <td>{{ $c->vendor?->name }}</td>
                        <td>{{ $c->period_month->format('M Y') }}</td>
                        <td class="text-end font-monospace">{{ $num($c->score) }}</td>
                        <td><span class="badge {{ $c->grade === 'B' ? 'bg-soft-warning text-warning' : 'bg-soft-danger text-danger' }}">{{ $c->grade }}</span></td>
                        <td><span class="badge {{ $c->isOpen() ? 'bg-soft-warning text-warning' : 'bg-soft-success text-success' }}">{{ $c->isOpen() ? 'Open' : 'Closed' }}</span></td>
                        <td class="fs-11" style="white-space:normal;min-width:260px;max-width:480px;">{{ \Illuminate\Support\Str::limit($c->reason, 220) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="text-center text-muted py-4">No vendor CAPA yet. One is raised when a monthly rating is below grade A.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-3">{{ $capas->links() }}</div>
    </div>
</div>
@endsection
