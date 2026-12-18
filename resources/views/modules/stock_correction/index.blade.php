@extends('layouts.duralux')

@section('title', __('stock_correction.stock_corrections') . ' | SaaS ERP')
@section('page-title', __('stock_correction.stock_corrections'))
@section('breadcrumb', __('stock_correction.stock_corrections'))

@section('page-actions')
    <div class="d-flex align-items-center gap-2">
        <a href="{{ route('stock-corrections.create') }}" class="btn btn-sm btn-primary">
            <i class="feather-plus me-1"></i>{{ __('stock_correction.new') }}
        </a>
    </div>
@endsection

@section('content')
<div class="erp-single-panel">
    @if(session('success'))<div class="alert alert-success py-2 fs-12">{{ session('success') }}</div>@endif
    @if(session('error'))<div class="alert alert-danger py-2 fs-12">{{ session('error') }}</div>@endif
    @php $q4 = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.') ?: '0'; @endphp

    <div class="d-flex align-items-center justify-content-between mb-3 flex-wrap gap-2">
        <h5 class="fw-bold text-dark mb-0">{{ __('stock_correction.stock_corrections') }}</h5>
        <form method="GET" class="d-flex gap-2 flex-wrap">
            <input type="text" name="search" value="{{ request('search') }}" class="form-control form-control-sm" style="width: 150px;" placeholder="SC-...">
            <select name="warehouse_id" class="form-select form-select-sm" style="width: auto;" onchange="this.form.submit()">
                <option value="">All Warehouses</option>
                @foreach($warehouses ?? [] as $w)
                    <option value="{{ $w->id }}" @selected(request('warehouse_id') == $w->id)>{{ $w->name }}</option>
                @endforeach
            </select>
            <select name="status" class="form-select form-select-sm" style="width: auto;" onchange="this.form.submit()">
                <option value="">{{ __('production.all_statuses') }}</option>
                @foreach(['draft', 'submitted', 'approved', 'rejected', 'completed', 'cancelled'] as $s)
                    <option value="{{ $s }}" @selected(request('status') === $s)>{{ __('stock_correction.status_' . $s) }} ({{ $counts[$s] ?? 0 }})</option>
                @endforeach
            </select>
            <button type="submit" class="btn btn-sm btn-light border">Filter</button>
        </form>
    </div>

    <div class="table-responsive">
        <table class="table table-hover align-middle fs-12">
            <thead class="table-light">
                <tr>
                    <th>#</th>
                    <th>{{ __('stock_correction.warehouse') }}</th>
                    <th>{{ __('stock_correction.from_product') }}</th>
                    <th>{{ __('stock_correction.to_product') }}</th>
                    <th class="text-end">{{ __('stock_correction.quantity') }}</th>
                    <th class="text-end">kg</th>
                    <th>{{ __('production.status') }}</th>
                    <th>{{ __('stock_correction.requested_by') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse($corrections as $c)
                    <tr>
                        <td><a href="{{ route('stock-corrections.show', $c->id) }}" class="fw-bold font-monospace">{{ $c->correction_number }}</a></td>
                        <td class="text-muted">{{ $c->warehouse?->name ?? '—' }}</td>
                        <td class="fw-semibold">{{ $c->fromProduct?->name }}</td>
                        <td class="fw-semibold">{{ $c->toProduct?->name }}</td>
                        <td class="text-end font-monospace">
                            {{ $q4($c->from_quantity) }} {{ $c->fromProduct?->uom?->code ?? 'MT' }}
                            → {{ $q4($c->to_quantity) }} {{ $c->toProduct?->uom?->code ?? 'MT' }}
                        </td>
                        <td class="text-end font-monospace text-muted">{{ $q4($c->quantity_kg) }} kg</td>
                        <td><span class="badge bg-soft-primary text-primary">{{ __('stock_correction.status_' . $c->status) }}</span></td>
                        <td>{{ $c->requester?->name ?? '—' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="text-center text-muted py-5">{{ __('stock_correction.none') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    {{ $corrections->links() }}
</div>
@endsection
