@extends('layouts.duralux')

@section('title', $order->sales_order_number . ' — Production | SaaS ERP')
@section('page-title', 'Production Target: ' . $order->sales_order_number)
@section('breadcrumb', $order->sales_order_number)

@section('page-actions')
    <div class="d-flex align-items-center gap-2">
        <x-ui.button :href="route('production.logs.create', ['sales_order_id' => $order->id])" variant="primary" icon="feather-edit-3">
            Log Daily Output for SO
        </x-ui.button>
        <x-ui.button :href="route('production.orders.index')" variant="light" class="border">
            Back to Queue
        </x-ui.button>
    </div>
@endsection

@section('content')
    <div class="erp-single-panel">
        <div class="row g-3 mb-4">
            <div class="col-md-3">
                <div class="card border h-100"><div class="card-body">
                    <small class="text-muted text-uppercase fw-bold">Sales Order</small>
                    <div class="fs-5 fw-bold font-monospace text-primary mt-1">{{ $order->sales_order_number }}</div>
                </div></div>
            </div>
            <div class="col-md-3">
                <div class="card border h-100"><div class="card-body">
                    <small class="text-muted text-uppercase fw-bold">Order Date</small>
                    <div class="fw-semibold text-dark mt-1">{{ $order->order_date?->format('d M Y') ?? '—' }}</div>
                </div></div>
            </div>
            <div class="col-md-3">
                <div class="card border h-100"><div class="card-body">
                    <small class="text-muted text-uppercase fw-bold">Target Delivery</small>
                    <div class="fw-semibold text-dark mt-1">{{ $order->shipment_date?->format('d M Y') ?? '—' }}</div>
                </div></div>
            </div>
            <div class="col-md-3">
                <div class="card border h-100"><div class="card-body">
                    <small class="text-muted text-uppercase fw-bold">Status</small>
                    <div class="mt-2"><x-ui.status-badge :status="$order->status" /></div>
                </div></div>
            </div>
        </div>

        @if($order->notes)
            <div class="alert alert-light border fs-12 mb-4">
                <strong>Order Notes:</strong> {{ $order->notes }}
            </div>
        @endif

        <h6 class="fw-bold text-dark mb-3">Items &amp; Quantities to Produce</h6>
        <div class="table-responsive mb-4">
            <table class="table table-bordered align-middle">
                <thead class="table-light">
                    <tr>
                        <th>Item</th>
                        <th>Pack / Bag Spec</th>
                        <th class="text-end">Ordered (MT)</th>
                        <th class="text-end">Ordered (kg / Bags)</th>
                        <th class="text-end">Produced (MT)</th>
                        <th class="text-end">Remaining (MT)</th>
                        <th class="text-end">Action</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($order->items as $item)
                        @php
                            $prod = $item->product;
                            $orderedMt = $prod ? $prod->toMetricTons((float) $item->quantity) : (float) $item->quantity;
                            $producedMt = (float) ($item->produced_qty ?? 0);
                            $remainingMt = max(0.0, round($orderedMt - $producedMt, 4));
                            $bagSizeKg = $prod?->effectiveBagSizeKg();
                        @endphp
                        <tr>
                            <td class="fw-semibold">
                                {{ $prod?->name ?? $item->item_name }}
                                @if($prod?->sku)
                                    <div class="fs-11 text-muted font-monospace">{{ $prod->sku }}</div>
                                @endif
                                @if($item->description)
                                    <div class="fs-11 text-muted">{{ $item->description }}</div>
                                @endif
                            </td>
                            <td>
                                @if($prod && $prod->isHeadProduct())
                                    <span class="badge bg-soft-primary text-primary">Head Product ({{ $prod->variants->count() }} child packs)</span>
                                @elseif($bagSizeKg)
                                    <span class="badge bg-soft-info text-info">{{ rtrim(rtrim(number_format($bagSizeKg, 2), '0'), '.') }} kg Bags</span>
                                @else
                                    <span class="text-muted">Bulk / MT</span>
                                @endif
                            </td>
                            <td class="text-end font-monospace fw-bold">{{ rtrim(rtrim(number_format($orderedMt, 3), '0'), '.') ?: '0' }} MT</td>
                            <td class="text-end fs-12 text-muted font-monospace">
                                {{ number_format($orderedMt * 1000, 0) }} kg
                                @if($bagSizeKg)
                                    / {{ rtrim(rtrim(number_format(($orderedMt * 1000) / $bagSizeKg, 1), '0'), '.') }} bags
                                @endif
                            </td>
                            <td class="text-end font-monospace text-success fw-semibold">{{ rtrim(rtrim(number_format($producedMt, 3), '0'), '.') ?: '0' }} MT</td>
                            <td class="text-end font-monospace {{ $remainingMt > 0 ? 'text-warning fw-bold' : 'text-success fw-bold' }}">
                                {{ rtrim(rtrim(number_format($remainingMt, 3), '0'), '.') ?: '0' }} MT
                            </td>
                            <td class="text-end">
                                <a href="{{ route('production.logs.create', ['sales_order_id' => $order->id, 'sales_order_item_id' => $item->id]) }}" class="btn btn-xs btn-primary">
                                    Log Output
                                </a>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <h6 class="fw-bold text-dark mb-3">Plant Logs Against This Order</h6>
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle">
                <thead class="table-light">
                    <tr>
                        <th>Date</th>
                        <th>Plant</th>
                        <th>Shift / Mode</th>
                        <th>Item Packed</th>
                        <th>Supervisor</th>
                        <th class="text-end">Produced</th>
                        <th class="text-end">View</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($logs as $log)
                        @foreach($log->entries as $entry)
                            <tr>
                                <td class="font-monospace">{{ $log->log_date?->format('d M Y') }}</td>
                                <td class="fw-semibold">{{ $log->plant?->name }}</td>
                                <td>{{ $log->log_mode === 'shift' ? ($log->shift?->name ?? $log->shift_name ?? 'Shift') : 'Whole Day' }}</td>
                                <td>{{ $entry->product?->name }}</td>
                                <td>{{ $entry->supervisor_name }}</td>
                                <td class="text-end font-monospace fw-bold text-success">
                                    {{ rtrim(rtrim(number_format($entry->produced_qty_mt, 3), '0'), '.') }} MT
                                    @if($entry->bags_count)
                                        <span class="text-muted fs-11">({{ rtrim(rtrim(number_format($entry->bags_count, 1), '0'), '.') }} bags)</span>
                                    @endif
                                </td>
                                <td class="text-end">
                                    <a href="{{ route('production.logs.show', $log->id) }}" class="btn btn-xs btn-light border">Open Log</a>
                                </td>
                            </tr>
                        @endforeach
                    @empty
                        <tr><td colspan="7" class="text-center text-muted py-4">No plant production logged yet for this order.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endsection
