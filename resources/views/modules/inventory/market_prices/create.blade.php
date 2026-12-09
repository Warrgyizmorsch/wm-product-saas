@extends('layouts.duralux')

@section('title', 'Enter Weekly Market Prices | SaaS ERP')
@section('page-title', 'Enter Weekly Market Prices')
@section('breadcrumb', 'Inventory / Weekly Market Prices / Enter')

@section('page-actions')
    <a href="{{ route('inventory.market-prices.index') }}" class="btn btn-sm btn-light border fw-semibold"><i class="feather-arrow-left me-1"></i>Back</a>
@endsection

@section('content')
<div class="card border-0 shadow-sm mb-3">
    <div class="card-body">
        <form method="GET" action="{{ route('inventory.market-prices.create') }}" class="row g-2 align-items-end">
            <div class="col-md-4">
                <label class="form-label fs-11 fw-bold text-uppercase text-muted mb-1">Week (any day of it)</label>
                <input type="date" name="week" value="{{ $week }}" class="form-control form-control-sm">
            </div>
            <div class="col-md-2"><button class="btn btn-sm btn-light border w-100"><i class="feather-calendar me-1"></i>Show week</button></div>
            <div class="col-md-6 text-muted fs-11">
                Prices are kept for the week starting Monday {{ \Illuminate\Support\Carbon::parse($week)->format('d M Y') }}
                (to Sunday {{ \Illuminate\Support\Carbon::parse($week)->addDays(6)->format('d M Y') }}).
            </div>
        </form>
    </div>
</div>

<form method="POST" action="{{ route('inventory.market-prices.store') }}">
    @csrf
    <input type="hidden" name="week_start" value="{{ $week }}">
    <div class="card border-0 shadow-sm">
        <div class="card-body">
            <h6 class="fw-bold mb-3">Joint products: price per MT</h6>
            <div class="table-responsive">
                <table class="table align-middle fs-12 mb-0">
                    <thead class="bg-light text-uppercase fs-10 fw-bold text-muted">
                        <tr><th>Product</th><th class="text-end">Last approved price</th><th style="width: 220px;">Price per MT</th><th>This week</th></tr>
                    </thead>
                    <tbody>
                    @forelse($products as $p)
                        @php
                            $row = $existing->get($p->id);
                            $prev = $previous[$p->id] ?? null;
                            $locked = $row && $row->status === 'approved';
                            $value = old('prices.' . $p->id, $row ? format_decimal($row->price) : ($prev ? format_decimal($prev['price']) : ''));
                        @endphp
                        <tr>
                            <td class="fw-bold">{{ $p->name }}<div class="text-muted fs-10 fw-normal">{{ $p->sku }}</div></td>
                            <td class="text-end font-monospace">
                                @if($prev) {{ format_decimal($prev['price']) }}<div class="text-muted fs-10">week of {{ \Illuminate\Support\Carbon::parse($prev['week_start'])->format('d M Y') }}</div>
                                @else <span class="text-muted">-</span> @endif
                            </td>
                            <td>
                                <input type="number" step="any" min="0" name="prices[{{ $p->id }}]" value="{{ $value }}"
                                       class="form-control form-control-sm text-end font-monospace" @disabled($locked)>
                            </td>
                            <td>
                                @if($row)
                                    <span class="badge bg-soft-{{ $row->statusBadge() }} text-{{ $row->statusBadge() }}">{{ ucfirst($row->status) }}</span>
                                    @if($locked)<span class="text-muted fs-10 ms-1">approved, cannot be changed</span>@endif
                                @else
                                    <span class="text-muted fs-11">not entered</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="text-center text-muted py-4">No joint product found. Mark a product as type "joint product" first.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>

            <div class="mt-3">
                <label class="form-label fs-11 fw-bold text-uppercase text-muted mb-1">Remarks (optional)</label>
                <input type="text" name="remarks" maxlength="1000" value="{{ old('remarks') }}" class="form-control form-control-sm" placeholder="Source of the prices, for example the market report">
            </div>
            <div class="text-muted fs-11 mt-2">
                Leave a price empty to skip that product. A product already prefilled with the last approved price must be re-checked, because saving makes it a new pending price for this week.
                Saved prices wait for the managing director's approval.
            </div>
            <div class="mt-3">
                <button type="submit" class="btn btn-sm btn-primary fw-bold" @disabled($products->isEmpty())><i class="feather-save me-1"></i>Save for approval</button>
            </div>
        </div>
    </div>
</form>
@endsection
