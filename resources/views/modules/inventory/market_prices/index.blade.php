@extends('layouts.duralux')

@section('title', 'Weekly Market Prices | SaaS ERP')
@section('page-title', 'Weekly Market Prices')
@section('breadcrumb', 'Inventory / Weekly Market Prices')

@section('page-actions')
    @if($canEnter)
        <a href="{{ route('inventory.market-prices.create') }}" class="btn btn-sm btn-primary fw-bold"><i class="feather-plus me-1"></i>Enter weekly prices</a>
    @endif
@endsection

@section('content')
<div class="text-muted fs-11 mb-3">
    The market price per MT of each joint product is entered for a week (Monday to Sunday) and approved by the managing director.
    The latest approved price on or before the production date is the sales value at split-off used to share the joint cost of a production run.
    A price stays pending, and is not used, until it is approved.
</div>

@forelse($weeks as $w)
    @php
        $monday = \Illuminate\Support\Carbon::parse($w['week']);
        $badge = fn ($status) => match ($status) { 'approved' => 'success', 'rejected' => 'danger', default => 'warning' };
    @endphp
    <div class="card border-0 shadow-sm mb-3">
        <div class="card-body">
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
                <h6 class="fw-bold mb-0">
                    Week of {{ $monday->format('d M Y') }}
                    <span class="text-muted fs-11 fw-normal ms-1">to {{ $monday->copy()->addDays(6)->format('d M Y') }}</span>
                </h6>
                @if($canEnter && $w['rows']->contains(fn ($r) => $r->status !== 'approved') )
                    <a href="{{ route('inventory.market-prices.create', ['week' => $w['week']]) }}" class="btn btn-sm btn-light border fw-semibold"><i class="feather-edit-2 me-1"></i>Edit this week</a>
                @endif
            </div>

            <div class="table-responsive">
                <table class="table table-sm align-middle fs-12 mb-0">
                    <thead class="bg-light text-uppercase fs-10 fw-bold text-muted">
                        <tr>
                            <th>Product</th>
                            <th class="text-end">Price per MT</th>
                            <th>Status</th>
                            <th>Entered by</th>
                            <th>Approved / rejected by</th>
                            <th>Remarks</th>
                        </tr>
                    </thead>
                    <tbody>
                    @foreach($w['rows'] as $r)
                        <tr>
                            <td class="fw-bold">{{ $r->product?->name ?? ('Product #' . $r->product_id) }}<div class="text-muted fs-10 fw-normal">{{ $r->product?->sku }}</div></td>
                            <td class="text-end font-monospace">{{ format_decimal($r->price) }}</td>
                            <td><span class="badge bg-soft-{{ $badge($r->status) }} text-{{ $badge($r->status) }}">{{ ucfirst($r->status) }}</span></td>
                            <td>{{ $r->enteredBy?->name ?? '-' }}<div class="text-muted fs-10">{{ $r->updated_at?->format('d M Y H:i') }}</div></td>
                            <td>
                                @if($r->approvedBy)
                                    {{ $r->approvedBy->name }}<div class="text-muted fs-10">{{ $r->approved_at?->format('d M Y H:i') }}</div>
                                @else
                                    <span class="text-muted">-</span>
                                @endif
                            </td>
                            <td class="fs-11">{{ $r->remarks ?: '-' }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>

            @if($canApprove && $w['pending'] > 0)
                <form method="POST" action="{{ route('inventory.market-prices.decide', $w['week']) }}" class="row g-2 align-items-end mt-3 pt-3 border-top">
                    @csrf
                    <div class="col-lg-6">
                        <label class="form-label fs-11 fw-bold text-uppercase text-muted mb-1">Reason (needed only to reject)</label>
                        <input type="text" name="reason" maxlength="1000" class="form-control form-control-sm" placeholder="Why the prices are rejected">
                    </div>
                    <div class="col-lg-6 d-flex gap-2">
                        <button type="submit" name="action" value="approve" class="btn btn-sm btn-success fw-bold"
                                onclick="return confirm('Approve the {{ $w['pending'] }} pending price(s) of the week of {{ $monday->format('d M Y') }}? Approved prices cannot be changed.')">
                            <i class="feather-check me-1"></i>Approve {{ $w['pending'] }} pending price(s)
                        </button>
                        <button type="submit" name="action" value="reject" class="btn btn-sm btn-light border text-danger fw-bold">
                            <i class="feather-x me-1"></i>Reject
                        </button>
                    </div>
                </form>
            @endif
        </div>
    </div>
@empty
    <div class="card border-0 shadow-sm">
        <div class="card-body text-center text-muted py-5">No market price has been entered yet.@if($canEnter) Use "Enter weekly prices" to add the first week.@endif</div>
    </div>
@endforelse
@endsection
