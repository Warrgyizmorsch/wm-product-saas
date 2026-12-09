@extends('layouts.duralux')

@section('title', 'Dispatch Tickets | SaaS ERP')
@section('page-title', 'Dispatch Tickets')
@section('breadcrumb', 'Weighbridge / Dispatch tickets')

@section('page-actions')
    <div class="d-flex gap-2 flex-wrap">
        <a href="{{ route('weighbridge.dispatch.create') }}" class="btn btn-sm btn-primary fw-bold"><i class="feather-plus me-1"></i>New Dispatch Ticket</a>
        <a href="{{ route('weighbridge.tickets.index') }}" class="btn btn-sm btn-light border fw-semibold"><i class="feather-arrow-down-left me-1"></i>Inward Tickets</a>
    </div>
@endsection

@section('content')
@php $n = fn ($v, $d = 4) => rtrim(rtrim(number_format((float) $v, $d, '.', ','), '0'), '.'); @endphp
<div class="card border-0 shadow-sm">
    <div class="card-body">
        <form method="GET" class="row g-2 mb-3">
            <div class="col-md-3"><input type="text" name="q" value="{{ request('q') }}" class="form-control form-control-sm" placeholder="Ticket or vehicle number"></div>
            <div class="col-md-2"><input type="date" name="from" value="{{ request('from') }}" class="form-control form-control-sm"></div>
            <div class="col-md-2"><input type="date" name="to" value="{{ request('to') }}" class="form-control form-control-sm"></div>
            <div class="col-md-2"><button class="btn btn-sm btn-light border w-100">Filter</button></div>
        </form>

        <div class="table-responsive">
            <table class="table align-middle fs-12 mb-0">
                <thead class="bg-light text-uppercase fs-10 fw-bold text-muted">
                    <tr>
                        <th>Ticket</th><th>Date</th><th>Vehicle</th><th>Customer / SO</th><th>Product</th><th>Batch</th>
                        <th class="text-end">Gross MT</th><th class="text-end">Tare MT</th><th class="text-end">Net MT</th>
                        <th class="text-end">Unloaded MT</th><th class="text-end">Short MT</th><th>Invoice</th><th>Status</th>
                    </tr>
                </thead>
                <tbody>
                @forelse($tickets as $t)
                    <tr>
                        <td><a href="{{ route('weighbridge.dispatch.show', $t->id) }}" class="fw-bold">{{ $t->ticket_number }}</a></td>
                        <td>{{ $t->ticket_date?->toDateString() }}</td>
                        <td class="font-monospace">{{ $t->vehicle_number }}</td>
                        <td>{{ $t->customer?->company_name ?: $t->customer?->name }}<div class="text-muted fs-10">SO-{{ $t->salesOrder?->sales_order_number }}</div></td>
                        <td>{{ $t->product?->name }}<div class="text-muted fs-10">{{ $t->tank?->code }}</div></td>
                        <td class="fs-11">{{ $t->batch_numbers }}</td>
                        <td class="text-end font-monospace">{{ $n($t->gross_kg / 1000, 3) }}</td>
                        <td class="text-end font-monospace">
                            {{ $n($t->tare_kg / 1000, 3) }}
                            @if($t->tare_flag)<i class="feather-alert-triangle text-warning" title="Tare differs {{ $t->tare_variance_percent }}% from this vehicle's last tare (more than 1%)"></i>@endif
                        </td>
                        <td class="text-end font-monospace fw-bold">{{ $n($t->net_qty) }}</td>
                        <td class="text-end font-monospace">{{ $t->unloaded_qty !== null ? $n($t->unloaded_qty) : '-' }}</td>
                        <td class="text-end font-monospace {{ ($t->short_qty ?? 0) > 0 ? 'text-danger fw-bold' : '' }}">{{ $t->short_qty !== null ? $n($t->short_qty) : '-' }}</td>
                        <td>@if($t->invoice)<a href="{{ route('sales.invoices.show', $t->invoice_id) }}">{{ $t->invoice->invoice_number }}</a>@else<span class="text-muted">-</span>@endif</td>
                        <td>
                            @if($t->invoice_id)<span class="badge bg-soft-success text-success">Shipped</span>
                            @elseif($t->isAwaitingManualApproval())<span class="badge bg-soft-warning text-warning">Manual weight to approve</span>
                            @else<span class="badge bg-soft-secondary text-secondary">In yard</span>@endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="13" class="text-center text-muted py-4">No dispatch tickets yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-3"><x-ui.pagination :paginator="$tickets" /></div>
    </div>
</div>
@endsection
