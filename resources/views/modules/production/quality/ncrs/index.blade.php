@extends('layouts.duralux')

@section('title', 'Non-Conformance Reports Log (NCR) | SaaS ERP')
@section('page-title', 'Non-Conformance Reports (NCR)')
@section('breadcrumb', 'NCR')

@section('page-actions')
    <a href="{{ route('production.ncrs.create') }}" class="btn btn-danger">
        <i class="feather-plus me-2"></i>Log Quality Defect (NCR)
    </a>
@endsection

@section('content')
    {{-- Toast alerts --}}

    <div class="erp-single-panel">
        <!-- Toolbar: Sort, Filters -->
        <div class="d-flex align-items-center mb-3">
            <h5 class="fw-bold text-dark mb-0">Non-Conformance Reports Log</h5>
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
                    <a href="{{ request()->fullUrlWithQuery(['sort_by' => 'ncr_number', 'sort_order' => 'asc']) }}" class="dropdown-item {{ $sortBy === 'ncr_number' && $sortOrder === 'asc' ? 'active' : '' }}">
                        <span>NCR Number (Asc)</span>
                    </a>
                    <a href="{{ request()->fullUrlWithQuery(['sort_by' => 'ncr_number', 'sort_order' => 'desc']) }}" class="dropdown-item {{ $sortBy === 'ncr_number' && $sortOrder === 'desc' ? 'active' : '' }}">
                        <span>NCR Number (Desc)</span>
                    </a>
                </x-ui.sort-dropdown>

                <!-- Custom Filter Component -->
                <form method="GET" action="{{ route('production.ncrs.index') }}" class="d-inline">
                    <x-ui.filter label="Filter" offset="0, 5">
                        <h6 class="fw-bold text-dark fs-12 mb-3"><i class="feather-sliders me-1 text-primary"></i>{{ __('production.filter_options') }}</h6>
                        
                        <div class="mb-3">
                            <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">{{ __('production.search_keywords') }}</label>
                            <x-ui.input name="search" placeholder="Search NCR number or description..." value="{{ request('search') }}" />
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">{{ __('production.category') }}</label>
                            <x-ui.select name="category" :options="[
                                '' => 'All Categories',
                                'material' => 'Material Defect',
                                'process' => 'Process Defect',
                                'machine' => 'Machine Defect',
                                'human_error' => 'Human Error',
                                'subcontract' => 'Subcontract Receipt'
                            ]" selected="{{ request('category') }}" data-select2-selector="default" />
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">{{ __('production.status') }}</label>
                            <x-ui.select name="status" :options="[
                                '' => 'All Statuses',
                                'open' => 'Open',
                                'under_review' => 'Under Review',
                                'disposition' => 'Decided (Ready to Close)',
                                'closed' => 'Closed'
                            ]" selected="{{ request('status') }}" data-select2-selector="default" />
                        </div>

                        <div class="d-flex gap-2 justify-content-end mt-4">
                            <a href="{{ route('production.ncrs.index') }}" class="btn btn-sm btn-light border">{{ __('production.reset') }}</a>
                            <button type="submit" class="btn btn-sm btn-primary">{{ __('production.apply_filters') }}</button>
                        </div>
                    </x-ui.filter>
                </form>
            </div>
        </div>

        <!-- NCR Table -->
        <x-ui.odoo-form-ui type="table">
            <thead>
                <tr>
                    <th>NCR Number</th>
                    <th>Source</th>
                    <th>{{ __('production.category') }}</th>
                    <th>Disposition</th>
                    <th>{{ __('production.status') }}</th>
                    <th>Production Order &amp; Product</th>
                    <th>Operation</th>
                    <th>QC record</th>
                    <th class="text-end">Qty</th>
                    <th>{{ __('production.created_at') }}</th>
                    <th class="text-end">{{ __('production.actions') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse($ncrs as $ncr)
                    <tr>
                        <td class="font-monospace fw-bold text-danger">
                            <a href="{{ route('production.ncrs.show', $ncr->id) }}" class="text-danger hover-danger">
                                {{ $ncr->ncr_number }}
                            </a>
                        </td>
                        <td><span class="badge bg-soft-secondary text-dark">{{ $ncr->sourceLabel() }}</span></td>
                        <td class="text-capitalize text-dark fw-medium">{{ str_replace('_', ' ', $ncr->category) }}</td>
                        <td>
                            @if($ncr->disposition_type === 'rework')
                                <span class="badge bg-light text-warning border border-warning px-2.5 py-1 text-uppercase">Rework</span>
                            @elseif($ncr->disposition_type === 'scrap')
                                <span class="badge bg-light text-danger border border-danger px-2.5 py-1 text-uppercase">Scrap</span>
                            @elseif($ncr->disposition_type === 'use_as_is')
                                <span class="badge bg-light text-success border border-success px-2.5 py-1 text-uppercase">Use As-Is</span>
                            @elseif($ncr->disposition_type === 'mixed')
                                <span class="badge bg-light text-info border border-info px-2.5 py-1 text-uppercase">Mixed</span>
                            @else
                                <span class="badge bg-light text-secondary border border-secondary px-2.5 py-1 text-uppercase">{{ __('production.pending') }}</span>
                            @endif
                        </td>
                        <td>
                            @if($ncr->status === 'closed')
                                <span class="erp-badge-active">{{ __('production.closed') }}</span>
                            @elseif($ncr->status === 'open')
                                <span class="erp-badge-draft text-danger">Open</span>
                            @elseif($ncr->status === 'under_review')
                                <span class="erp-badge-pending">Under Review</span>
                            @else
                                <span class="erp-badge-draft text-uppercase">{{ $ncr->status }}</span>
                            @endif
                        </td>
                        <td>
                            @if($ncr->order)
                                <div class="d-flex flex-column">
                                    <a href="{{ route('production.orders.show', $ncr->order->id) }}" class="fw-bold text-primary">
                                        {{ $ncr->order->order_number }}
                                    </a>
                                    @if($ncr->order->product)
                                        <span class="text-muted fs-11 text-truncate" style="max-width: 180px;">
                                            {{ $ncr->order->product->name }}
                                        </span>
                                    @endif
                                </div>
                            @else
                                <span class="text-muted">—</span>
                            @endif
                        </td>
                        <td class="text-dark">
                            {{ $ncr->operation ? trim($ncr->operation->operation_number . ' ' . $ncr->operation->name) : ($ncr->source === 'final_qc' ? 'Whole order' : '—') }}
                        </td>
                        <td>
                            @if($ncr->inspection)
                                <a href="{{ route('production.inspections.show', $ncr->inspection->id) }}" class="fw-semibold text-primary font-monospace">
                                    {{ $ncr->inspection->inspection_number ?: '#' . $ncr->inspection->id }}
                                </a>
                            @else
                                <span class="text-muted">—</span>
                            @endif
                        </td>
                        <td class="text-end font-monospace">{{ $ncr->quantity !== null ? qty_format($ncr->quantity) : '—' }}</td>
                        <td class="text-muted">{{ $ncr->created_at->format('d/m/Y H:i') }}</td>
                        <td class="text-end">
                            {{-- QU-04: a CAPA is raised only from an NCR, one per NCR --}}
                            @if($ncr->capa)
                                <a href="{{ route('production.capas.show', $ncr->capa->id) }}" class="btn btn-xs btn-light border fs-11 me-1" title="View CAPA {{ $ncr->capa->capa_number }}">View CAPA</a>
                            @else
                                <form method="POST" action="{{ route('production.quality.capas.raise') }}" class="d-inline">
                                    @csrf
                                    <input type="hidden" name="ncr_id" value="{{ $ncr->id }}">
                                    <button type="submit" class="btn btn-xs btn-light border fs-11 me-1" title="Raise an Open CAPA against this NCR">Raise CAPA</button>
                                </form>
                            @endif
                            <x-ui.action-dropdown :viewUrl="route('production.ncrs.show', $ncr->id)" />
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="11" class="text-center py-4 text-muted">
                            <i class="feather-alert-circle me-2 fs-16"></i>No Non-Conformance Reports (NCR) found.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </x-ui.odoo-form-ui>

        <x-ui.pagination :paginator="$ncrs" />
    </div>
@endsection
