@extends('layouts.duralux')

@section('title', 'Weighbridge Tickets | SaaS ERP')
@section('page-title', 'Weighbridge Tickets')
@section('breadcrumb', 'Weighbridge / Tickets')

@section('page-actions')
    <div class="d-flex gap-2 flex-wrap">
        <a href="{{ route('weighbridge.tickets.create') }}" class="btn btn-sm btn-primary fw-bold"><i class="feather-plus me-1"></i>New Ticket</a>
        <a href="{{ route('weighbridge.dispatch.index') }}" class="btn btn-sm btn-light border fw-semibold"><i class="feather-truck me-1"></i>Dispatch Tickets</a>
        <a href="{{ route('weighbridge.receive') }}" class="btn btn-sm btn-light border fw-semibold"><i class="feather-package me-1"></i>GRN from Tickets</a>
    </div>
@endsection

@section('content')
<div class="card border-0 shadow-sm">
    <div class="card-body">
        <form method="GET" class="row g-2 mb-3">
            <div class="col-md-4"><input type="text" name="q" value="{{ request('q') }}" class="form-control form-control-sm" placeholder="Ticket or vehicle number"></div>
            <div class="col-md-3">
                <select name="disposition" class="form-select form-select-sm">
                    <option value="">All quality results</option>
                    <option value="pending" @selected(request('disposition') === 'pending')>No decision yet</option>
                    <option value="accepted" @selected(request('disposition') === 'accepted')>Accepted</option>
                    <option value="rejected" @selected(request('disposition') === 'rejected')>Rejected</option>
                </select>
            </div>
            <div class="col-md-2"><button class="btn btn-sm btn-light border w-100">Filter</button></div>
        </form>

        <div class="table-responsive">
            <table class="table align-middle fs-12 mb-0">
                <thead class="bg-light text-uppercase fs-10 fw-bold text-muted">
                    <tr>
                        <th>Ticket</th><th>Date</th><th>Vehicle</th><th>Vendor / PO</th><th>Item</th>
                        <th class="text-end">Gross kg</th><th class="text-end">Tare kg</th><th class="text-end">Net kg</th><th class="text-end">Quantity</th>
                        <th>Mode</th><th>Quality</th><th>Yard</th><th>GRN</th>
                    </tr>
                </thead>
                <tbody>
                @forelse($tickets as $t)
                    <tr>
                        <td><a href="{{ route('weighbridge.tickets.show', $t->id) }}" class="fw-bold">{{ $t->ticket_number }}</a></td>
                        <td>{{ $t->ticket_date?->toDateString() }}</td>
                        <td class="font-monospace">{{ $t->vehicle_number }}</td>
                        <td>{{ $t->vendor?->name }}<div class="text-muted fs-10">{{ $t->purchaseOrder?->purchase_order_number }}</div></td>
                        <td>{{ $t->product?->name }}</td>
                        <td class="text-end font-monospace">{{ rtrim(rtrim(number_format($t->gross_kg, 3, '.', ','), '0'), '.') }}</td>
                        <td class="text-end font-monospace">
                            {{ rtrim(rtrim(number_format($t->tare_kg, 3, '.', ','), '0'), '.') }}
                            @if($t->tare_flag)<i class="feather-alert-triangle text-warning" title="Tare differs {{ $t->tare_variance_percent }}% from this vehicle's last tare (more than 1%)"></i>@endif
                        </td>
                        <td class="text-end font-monospace fw-bold">{{ rtrim(rtrim(number_format($t->net_kg, 3, '.', ','), '0'), '.') }}</td>
                        <td class="text-end font-monospace">{{ rtrim(rtrim(number_format($t->net_qty, 4, '.', ','), '0'), '.') }} {{ $t->uom_code }}</td>
                        <td>
                            @if($t->mode === 'manual')
                                <span class="badge {{ $t->manual_status === 'approved' ? 'bg-soft-success text-success' : 'bg-soft-warning text-warning' }}">Manual · {{ $t->manual_status }}</span>
                            @else
                                <span class="badge bg-soft-secondary text-secondary">Auto</span>
                            @endif
                        </td>
                        <td>
                            @php $qc = $t->qcLabel(); @endphp
                            <span class="badge {{ $qc === 'Accepted' ? 'bg-soft-success text-success' : ($qc === 'Rejected' ? 'bg-soft-danger text-danger' : 'bg-soft-secondary text-secondary') }}">{{ $qc }}</span>
                            @if($t->location)<div class="fs-10 text-danger">{{ $t->location }}</div>@endif
                        </td>
                        <td>{{ $t->yard_status === 'in_yard' ? 'In yard' : 'Left' }}</td>
                        <td>@if($t->goodsReceiptNote)<a href="{{ route('grns.show', $t->goods_receipt_note_id) }}">{{ $t->goodsReceiptNote->grn_number }}</a>@else <span class="text-muted">-</span>@endif</td>
                    </tr>
                @empty
                    <tr><td colspan="13" class="text-center text-muted py-4">No tickets yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-3"><x-ui.pagination :paginator="$tickets" /></div>
    </div>
</div>
@endsection
