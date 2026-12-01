@extends('layouts.duralux')

@section('title', 'Rework Orders Register | SaaS ERP')
@section('page-title', 'Rework Orders')
@section('breadcrumb', 'Rework')

@section('content')
    {{-- Toast alerts --}}

    <div class="erp-single-panel">
        <!-- Toolbar: Sort, Filters -->
        <div class="d-flex align-items-center mb-3">
            <h5 class="fw-bold text-dark mb-0">Rework Orders Log</h5>
            <div class="d-flex gap-2 ms-auto">
                <!-- Sort dropdown -->
                @php
                    $sortBy = request('sort_by', 'id');
                    $sortOrder = request('sort_order', 'desc');
                @endphp
                <x-ui.sort-dropdown label="Sort">
                    <a href="{{ request()->fullUrlWithQuery(['sort_by' => 'id', 'sort_order' => 'desc']) }}" class="dropdown-item {{ $sortBy === 'id' && $sortOrder === 'desc' ? 'active' : '' }}">
                        <span>{{ __('production.sort_newest_first') }}</span>
                    </a>
                    <a href="{{ request()->fullUrlWithQuery(['sort_by' => 'id', 'sort_order' => 'asc']) }}" class="dropdown-item {{ $sortBy === 'id' && $sortOrder === 'asc' ? 'active' : '' }}">
                        <span>{{ __('production.sort_oldest_first') }}</span>
                    </a>
                    <div class="dropdown-divider"></div>
                    <a href="{{ request()->fullUrlWithQuery(['sort_by' => 'cost_estimate', 'sort_order' => 'asc']) }}" class="dropdown-item {{ $sortBy === 'cost_estimate' && $sortOrder === 'asc' ? 'active' : '' }}">
                        <span>Est Cost (Asc)</span>
                    </a>
                    <a href="{{ request()->fullUrlWithQuery(['sort_by' => 'cost_estimate', 'sort_order' => 'desc']) }}" class="dropdown-item {{ $sortBy === 'cost_estimate' && $sortOrder === 'desc' ? 'active' : '' }}">
                        <span>Est Cost (Desc)</span>
                    </a>
                </x-ui.sort-dropdown>

                <!-- Custom Filter Component -->
                <form method="GET" action="{{ route('production.rework.index') }}" class="d-inline">
                    <x-ui.filter label="Filter" offset="0, 5">
                        <h6 class="fw-bold text-dark fs-12 mb-3"><i class="feather-sliders me-1 text-primary"></i>{{ __('production.filter_options') }}</h6>
                        
                        <div class="mb-3">
                            <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">{{ __('production.search_keywords') }}</label>
                            <x-ui.input name="search" placeholder="Search rework order number..." value="{{ request('search') }}" />
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">{{ __('production.status') }}</label>
                            <x-ui.select name="status" :options="[
                                '' => 'All Statuses',
                                'draft' => 'Draft',
                                'scheduled' => 'Scheduled',
                                'running' => 'Running / In Progress',
                                'completed' => 'Completed',
                                'failed' => 'Failed'
                            ]" selected="{{ request('status') }}" data-select2-selector="default" />
                        </div>

                        <div class="d-flex gap-2 justify-content-end mt-4">
                            <a href="{{ route('production.rework.index') }}" class="btn btn-sm btn-light border">{{ __('production.reset') }}</a>
                            <button type="submit" class="btn btn-sm btn-primary">{{ __('production.apply_filters') }}</button>
                        </div>
                    </x-ui.filter>
                </form>
            </div>
        </div>

        <!-- Rework Table -->
        <x-ui.odoo-form-ui type="table">
            <thead>
                <tr>
                    <th>Rework Number</th>
                    <th>Linked NCR</th>
                    <th>Production Order &amp; Product</th>
                    <th>Operation</th>
                    <th>Type</th>
                    <th class="text-end">Qty</th>
                    <th>{{ __('production.status') }}</th>
                    <th class="text-end">Est. / Actual Cost</th>
                    <th class="text-end">{{ __('production.actions') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse($reworks as $rwk)
                    <tr>
                        <td class="font-monospace fw-bold text-dark">
                            <a href="{{ route('production.rework.show', $rwk->id) }}" class="text-dark hover-primary">
                                {{ $rwk->rework_number }}
                            </a>
                        </td>
                        <td>
                            @if($rwk->ncr)
                                <a href="{{ route('production.ncrs.show', $rwk->ncr->id) }}" class="font-monospace fw-semibold text-danger">
                                    {{ $rwk->ncr->ncr_number }}
                                </a>
                            @else
                                <span class="text-muted">—</span>
                            @endif
                        </td>
                        <td>
                            @if($rwk->originalOrder)
                                <div class="d-flex flex-column">
                                    <a href="{{ route('production.orders.show', $rwk->originalOrder->id) }}" class="fw-bold text-primary">
                                        {{ $rwk->originalOrder->order_number }}
                                    </a>
                                    @if($rwk->originalOrder->product)
                                        <span class="text-muted fs-11 text-truncate" style="max-width: 180px;">
                                            {{ $rwk->originalOrder->product->name }}
                                        </span>
                                    @endif
                                </div>
                            @else
                                <span class="text-muted">—</span>
                            @endif
                        </td>
                        <td class="fs-12 text-dark">
                            {{ $rwk->operation ? trim($rwk->operation->operation_number . ' ' . $rwk->operation->name) : ($rwk->ncr?->source === 'final_qc' ? 'Whole order' : '—') }}
                        </td>
                        <td class="fs-12 text-dark">
                            {{ $rwk->typeLabel() }}
                            @if($rwk->rework_location === \App\Domains\Production\Models\ProductionReworkOrder::LOCATION_VENDOR)
                                <div class="text-muted fs-11">Vendor</div>
                            @elseif($rwk->rework_location === \App\Domains\Production\Models\ProductionReworkOrder::LOCATION_IN_HOUSE)
                                <div class="text-muted fs-11">In-house</div>
                            @endif
                        </td>
                        <td class="text-end font-monospace fw-semibold">
                            {{ $rwk->quantity !== null ? qty_format($rwk->quantity) : '—' }}
                        </td>
                        <td>
                            @if($rwk->status === 'completed')
                                <span class="erp-badge-active">{{ __('production.completed_schedules') }}</span>
                            @elseif($rwk->status === 'failed')
                                <span class="badge bg-soft-danger text-danger text-uppercase px-2 py-1 fs-10">{{ __('production.failed') }}</span>
                            @elseif($rwk->status === 'running')
                                <span class="erp-badge-pending">{{ __('production.running') }}</span>
                            @else
                                <span class="erp-badge-draft text-uppercase">{{ $rwk->status }}</span>
                            @endif
                        </td>
                        <td class="text-end">
                            <div class="text-muted fs-11">{{ format_currency($rwk->cost_estimate) }}</div>
                            <div class="fw-bold text-dark fs-12">{{ format_currency($rwk->actual_cost) }}</div>
                        </td>
                        <td class="text-end">
                            <x-ui.action-dropdown :viewUrl="route('production.rework.show', $rwk->id)" />
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="9" class="text-center py-4 text-muted">
                            <i class="feather-alert-circle me-2 fs-16"></i>No Rework Orders found.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </x-ui.odoo-form-ui>

        <div class="mt-4">
            {{ $reworks->links() }}
        </div>
    </div>
@endsection
