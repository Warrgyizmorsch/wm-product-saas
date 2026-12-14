@extends('layouts.duralux')

@section('title', 'Sales Orders to Produce | SaaS ERP')
@section('page-title', 'Production Queue (Sales Orders)')
@section('breadcrumb', 'Sales Orders to Produce')

@section('page-actions')
    <div class="d-flex align-items-center gap-2">
        <x-ui.button :href="route('production.logs.create')" variant="primary" icon="feather-edit-3">
            Log Daily Production
        </x-ui.button>
    </div>
@endsection

@section('content')
    <div class="erp-single-panel">
        <div class="d-flex align-items-center justify-content-between mb-3 flex-wrap gap-2">
            <div>
                <h5 class="fw-bold text-dark mb-0">Confirmed Sales Orders</h5>
                <small class="text-muted">Only items and quantities to produce are displayed (pricing and financial rates are hidden).</small>
            </div>
            <form method="GET" action="{{ route('production.orders.index') }}" class="d-flex gap-2">
                <input type="text" name="search" value="{{ request('search') }}" class="form-control form-control-sm" placeholder="Search SO number...">
                <button type="submit" class="btn btn-sm btn-primary">Search</button>
                @if(request('search'))
                    <a href="{{ route('production.orders.index') }}" class="btn btn-sm btn-light border">Reset</a>
                @endif
            </form>
        </div>

        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead class="table-light">
                    <tr>
                        <th>SO Number</th>
                        <th>Order Date</th>
                        <th>Delivery Date</th>
                        <th>Items &amp; Pending Qty to Produce</th>
                        <th>Status</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($orders as $order)
                        <tr>
                            <td>
                                <a href="{{ route('production.orders.show', $order->id) }}" class="fw-bold font-monospace text-primary">
                                    {{ $order->sales_order_number }}
                                </a>
                            </td>
                            <td class="text-muted">{{ $order->order_date?->format('d M Y') ?? '—' }}</td>
                            <td class="text-muted">{{ $order->shipment_date?->format('d M Y') ?? '—' }}</td>
                            <td>
                                @foreach($order->items as $item)
                                    @php
                                        $prod = $item->product;
                                        $orderedMt = $prod ? $prod->toMetricTons((float) $item->quantity) : (float) $item->quantity;
                                        $producedMt = (float) ($item->produced_qty ?? 0);
                                        $pendingMt = max(0.0, round($orderedMt - $producedMt, 4));
                                    @endphp
                                    <div class="fs-12 py-0.5">
                                        <strong>{{ $prod?->name ?? $item->item_name }}</strong>:
                                        <span class="font-monospace text-dark">{{ rtrim(rtrim(number_format($orderedMt, 3), '0'), '.') ?: '0' }} MT</span>
                                        <span class="text-muted">({{ number_format($orderedMt * 1000, 0) }} kg @if($prod && $prod->effectiveBagSizeKg()) &middot; {{ rtrim(rtrim(number_format($prod->bagsCount((float) $item->quantity), 1), '0'), '.') }} bags @endif)</span>
                                        &middot;
                                        <span class="{{ $pendingMt > 0 ? 'text-warning fw-semibold' : 'text-success fw-semibold' }}">
                                            Remaining: {{ rtrim(rtrim(number_format($pendingMt, 3), '0'), '.') ?: '0' }} MT
                                        </span>
                                    </div>
                                @endforeach
                            </td>
                            <td><x-ui.status-badge :status="$order->status" size="sm" /></td>
                            <td class="text-end">
                                <div class="d-inline-flex gap-1">
                                    <a href="{{ route('production.orders.show', $order->id) }}" class="btn btn-xs btn-light border">View</a>
                                    <a href="{{ route('production.logs.create', ['sales_order_id' => $order->id]) }}" class="btn btn-xs btn-primary">Log Output</a>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="text-center text-muted py-5">No confirmed sales orders waiting for production.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="mt-3">
            {{ $orders->links() }}
        </div>
    </div>
@endsection
