@extends('layouts.duralux')

@section('title', 'Plant Log #' . $log->id . ' | SaaS ERP')
@section('page-title', 'Daily Plant Production Log')
@section('breadcrumb', 'Log #' . $log->id)

@section('page-actions')
    <div class="d-flex align-items-center gap-2">
        <x-ui.button :href="route('production.reports.cost', ['log_id' => $log->id])" variant="primary" icon="feather-bar-chart-2">
            Cost Report
        </x-ui.button>
        @can('delete', $log)
            <form method="POST" action="{{ route('production.logs.destroy', $log->id) }}" onsubmit="return confirm('Delete this production log and reverse its stock updates?');">
                @csrf
                @method('DELETE')
                <x-ui.button type="submit" variant="light" class="border text-danger" icon="feather-trash-2">
                    Delete &amp; Reverse Stock
                </x-ui.button>
            </form>
        @endcan
        <x-ui.button :href="route('production.logs.index')" variant="light" class="border">Back to Logs</x-ui.button>
    </div>
@endsection

@section('content')
    <div class="erp-single-panel">
        <div class="row g-3 mb-4">
            <div class="col-md-3">
                <div class="card border h-100"><div class="card-body">
                    <small class="text-muted text-uppercase fw-bold">Plant</small>
                    <div class="fw-bold text-dark fs-6 mt-1">{{ $log->plant?->name ?? '—' }} <span class="text-muted font-monospace fs-12">({{ $log->plant?->code }})</span></div>
                    <small class="text-muted">{{ $log->company?->company_name ?? $log->plant?->company?->company_name ?? '—' }} &bull; {{ $log->branch?->name ?? $log->plant?->branch?->name ?? 'All Branches' }}</small>
                </div></div>
            </div>
            <div class="col-md-3">
                <div class="card border h-100"><div class="card-body">
                    <small class="text-muted text-uppercase fw-bold">Date &amp; Mode</small>
                    <div class="fw-bold font-monospace text-dark mt-1">{{ $log->log_date?->format('d M Y') }}</div>
                    <small class="text-primary fw-semibold">{{ $log->log_mode === 'shift' ? ('Shift: ' . ($log->shift?->name ?? $log->shift_name ?? 'Shift')) : 'Whole Day' }}</small>
                </div></div>
            </div>
            <div class="col-md-3">
                <div class="card border h-100"><div class="card-body">
                    <small class="text-muted text-uppercase fw-bold">Warehouse</small>
                    <div class="fw-semibold text-dark mt-1">{{ $log->warehouse?->name ?? '—' }}</div>
                </div></div>
            </div>
            <div class="col-md-3">
                <div class="card border h-100"><div class="card-body">
                    <small class="text-muted text-uppercase fw-bold">Total Output</small>
                    @php $totalMt = (float) $log->entries->sum('produced_qty_mt'); @endphp
                    <div class="fs-5 fw-bold text-success font-monospace mt-1">{{ rtrim(rtrim(number_format($totalMt, 3), '0'), '.') ?: '0' }} MT</div>
                    <small class="text-muted">{{ number_format($totalMt * 1000, 0) }} kg</small>
                </div></div>
            </div>
        </div>

        @foreach($log->entries as $idx => $entry)
            <div class="card border mb-3">
                <div class="card-header bg-light d-flex justify-content-between align-items-center">
                    <div>
                        <span class="fw-bold text-dark">Entry #{{ $idx + 1 }}: {{ $entry->product?->name }}</span>
                        @if($entry->product?->parent)
                            <span class="badge bg-soft-primary text-primary ms-2">Head: {{ $entry->product->parent->name }}</span>
                        @endif
                        @if($entry->batch_number)
                            <span class="badge bg-soft-warning text-warning font-monospace ms-2">Batch: {{ $entry->batch_number }}</span>
                        @endif
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        @if($entry->batch_number)
                            <a href="{{ route('production.reports.cost', ['batch_number' => $entry->batch_number]) }}" class="btn btn-xs btn-light border">
                                <i class="feather-bar-chart-2 me-1"></i> Batch Cost Report
                            </a>
                        @endif
                        @if($entry->salesOrder)
                            <a href="{{ route('production.orders.show', $entry->salesOrder->id) }}" class="badge bg-soft-info text-info text-decoration-none font-monospace">
                                SO: {{ $entry->salesOrder->sales_order_number }}
                            </a>
                        @else
                            <span class="badge bg-soft-secondary text-secondary">Direct Stock (No SO)</span>
                        @endif
                    </div>
                </div>
                <div class="card-body">
                    <div class="row g-3 mb-3 fs-13">
                        <div class="col-md-3">
                            <span class="text-muted d-block fs-11 text-uppercase">Supervisor</span>
                            <strong>{{ $entry->supervisor_name }}</strong>
                        </div>
                        <div class="col-md-2">
                            <span class="text-muted d-block fs-11 text-uppercase">Running Hours</span>
                            <strong class="font-monospace">{{ rtrim(rtrim(number_format($entry->running_hours, 2), '0'), '.') ?: '0' }} hrs</strong>
                        </div>
                        <div class="col-md-2">
                            <span class="text-muted d-block fs-11 text-uppercase">Units Consumed</span>
                            <strong class="font-monospace">{{ rtrim(rtrim(number_format($entry->units_consumed, 2), '0'), '.') ?: '0' }} kWh</strong>
                        </div>
                        <div class="col-md-2">
                            <span class="text-muted d-block fs-11 text-uppercase">Labor ({{ $entry->labor_type === 'cost' ? 'Cost' : 'Count' }})</span>
                            <strong class="font-monospace">
                                @if($entry->labor_type === 'cost')
                                    {{ format_currency($entry->labor_value) }}
                                @else
                                    {{ rtrim(rtrim(number_format($entry->labor_value, 1), '0'), '.') ?: '0' }} workers
                                @endif
                            </strong>
                        </div>
                        <div class="col-md-3">
                            <span class="text-muted d-block fs-11 text-uppercase">Output &amp; Packing</span>
                            <strong class="font-monospace text-success">
                                {{ rtrim(rtrim(number_format($entry->produced_qty_mt, 3), '0'), '.') ?: '0' }} MT
                                ({{ number_format($entry->produced_qty_mt * 1000, 0) }} kg)
                            </strong>
                            <div class="fs-12 text-muted">
                                {{ $entry->packing_type ?: 'Standard' }}
                                @if($entry->bag_size_kg)
                                    &middot; {{ rtrim(rtrim(number_format($entry->bag_size_kg, 2), '0'), '.') }} kg
                                    @if($entry->bags_count)
                                        &rarr; <strong>{{ rtrim(rtrim(number_format($entry->bags_count, 1), '0'), '.') }} bags</strong>
                                    @endif
                                @endif
                            </div>
                            @if($entry->bagProduct && $entry->bag_qty_consumed > 0)
                                <div class="fs-11 text-primary">Auto-deducted {{ rtrim(rtrim(number_format($entry->bag_qty_consumed, 1), '0'), '.') }} × {{ $entry->bagProduct->name }}</div>
                            @endif
                        </div>
                    </div>

                    @if($entry->rawMaterials->isNotEmpty())
                        <div class="border-top pt-2">
                            <span class="fs-11 fw-bold text-uppercase text-muted d-block mb-1">Items Used (Raw Materials)</span>
                            <div class="d-flex flex-wrap gap-3 fs-12">
                                @foreach($entry->rawMaterials as $rm)
                                    <span class="badge bg-light text-dark border px-2 py-1">
                                        {{ $rm->product?->name }}: <strong>{{ rtrim(rtrim(number_format($rm->quantity_mt, 3), '0'), '.') }} MT</strong> ({{ number_format($rm->quantity_mt * 1000, 0) }} kg)
                                    </span>
                                @endforeach
                            </div>
                        </div>
                    @endif
                </div>
            </div>
        @endforeach
    </div>
@endsection
