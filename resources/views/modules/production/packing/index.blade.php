@extends('layouts.duralux')

@section('title', __('production.packing_orders') . ' | SaaS ERP')
@section('page-title', __('production.packing_orders'))
@section('breadcrumb', __('production.packing_orders'))

@section('content')
<div class="erp-single-panel">
    <div class="d-flex align-items-center mb-3">
        <h5 class="fw-bold text-dark mb-0">{{ __('production.packing_orders') }}</h5>
        <div class="d-flex gap-2 ms-auto">
            <form method="GET" class="d-flex gap-2">
                <input type="text" name="search" value="{{ request('search') }}" class="form-control form-control-sm" placeholder="{{ __('production.search') }}">
                <select name="status" class="form-select form-select-sm" onchange="this.form.submit()">
                    <option value="">{{ __('production.all_statuses') }}</option>
                    @foreach(\App\Domains\Production\Models\ProductionOrder::STATUSES as $status)
                        <option value="{{ $status }}" @selected(request('status') === $status)>{{ ucfirst(str_replace('_', ' ', $status)) }} ({{ $statusCounts[$status] ?? 0 }})</option>
                    @endforeach
                </select>
            </form>
            @can('create', \App\Domains\Production\Models\ProductionOrder::class)
                <a href="{{ route('production.packing.create') }}" class="btn btn-sm btn-primary">
                    <i class="feather-plus me-1"></i>{{ __('production.new_packing_order') }}
                </a>
            @endcan
        </div>
    </div>

    <div class="table-responsive">
        <table class="table table-hover align-middle">
            <thead>
                <tr>
                    <th>{{ __('production.order_number') }}</th>
                    <th>{{ __('production.packed_product') }}</th>
                    <th class="text-end">{{ __('production.bags_to_pack') }}</th>
                    <th class="text-end">{{ __('production.packed_so_far') }}</th>
                    <th>{{ __('production.unpacked_product') }}</th>
                    <th>{{ __('production.packing_bag') }}</th>
                    <th>{{ __('production.status') }}</th>
                    <th>{{ __('production.packing_due_date') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse($orders as $order)
                    <tr>
                        <td><a href="{{ route('production.orders.show', $order->id) }}" class="fw-bold">{{ $order->order_number }}</a></td>
                        <td>{{ $order->product?->name }}</td>
                        <td class="text-end">{{ rtrim(rtrim(number_format((float) $order->quantity_ordered, 4, '.', ''), '0'), '.') }}</td>
                        <td class="text-end">{{ rtrim(rtrim(number_format((float) $order->quantity_produced, 4, '.', ''), '0'), '.') }}</td>
                        <td>{{ $names[$order->packing_source_product_id] ?? '—' }}</td>
                        <td>{{ $names[$order->packing_bag_product_id] ?? '—' }}</td>
                        <td><span class="badge bg-soft-primary text-primary">{{ ucfirst(str_replace('_', ' ', $order->status)) }}</span></td>
                        <td>{{ $order->end_date?->format('d M Y') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="text-center text-muted py-4">{{ __('production.no_packing_orders') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{ $orders->links() }}
</div>
@endsection
