@extends('layouts.duralux')

@section('title', 'Engineering Change Orders (ECO) | SaaS ERP')
@section('page-title', 'Engineering Change Orders (ECO)')
@section('breadcrumb', 'ECO Management')

@section('page-actions')
    <div class="d-flex align-items-center gap-2">
        @can('create', \App\Domains\Production\Models\ProductionEco::class)
            <a href="{{ route('production.ecos.create') }}" class="btn btn-primary">
                <i class="feather-plus me-2"></i>{{ __('production.eco_new_rework_order') }}
            </a>
        @endcan
    </div>
@endsection

@section('content')
    @php
        $sortBy = request('sort_by', 'created_at');
        $sortOrder = request('sort_order', 'desc');
        $pendingCount = $pendingBoms->count() + $pendingRoutings->count();
    @endphp

    @if (session('success'))
        <x-ui.toast :auto="true" type="success" title="{{ session('success') }}" />
    @endif
    @if (session('warning'))
        <x-ui.toast :auto="true" type="warning" title="{{ session('warning') }}" />
    @endif
    @if (session('error'))
        <x-ui.toast :auto="true" type="error" title="{{ session('error') }}" />
    @endif

    {{-- 1. Pending BOM & Routing Approvals Queue (synced directly with BOM / Routing screens) --}}
    <div class="erp-single-panel mb-4">
        <div class="d-flex align-items-center justify-content-between mb-3">
            <div>
                <h5 class="fw-bold text-dark mb-1">
                    <i class="feather-check-square text-warning me-2"></i>{{ __('production.eco_pending_approvals_title') }}
                    <span class="badge bg-soft-warning text-warning ms-2">{{ $pendingCount }}</span>
                </h5>
                <p class="text-muted fs-12 mb-0">{{ __('production.eco_pending_approvals_desc') }}</p>
            </div>
        </div>

        <x-ui.odoo-form-ui type="table">
            <thead>
                <tr>
                    <th style="width: 10%">Type</th>
                    <th style="width: 24%">Number &amp; Name</th>
                    <th style="width: 22%">Context</th>
                    <th style="width: 10%">Version</th>
                    <th style="width: 18%">Submitted</th>
                    <th style="width: 16%" class="text-end">{{ __('production.actions') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach($pendingBoms as $bom)
                    @php
                        $latestLog = $bom->approvals->first();
                    @endphp
                    <tr>
                        <td>
                            <span class="badge bg-soft-primary text-primary">{{ __('production.bom') }}</span>
                        </td>
                        <td>
                            <a href="{{ route('production.boms.show', $bom->id) }}" class="fw-bold text-primary text-decoration-none">
                                {{ $bom->bom_number }}
                            </a>
                            <div class="small text-muted">{{ $bom->bom_name ?: '-' }}</div>
                        </td>
                        <td>
                            <span class="fw-semibold text-dark">{{ $bom->product?->name ?? __('production.no_product') }}</span>
                            @if($bom->routing)
                                <div class="small text-muted">Routing: {{ $bom->routing->routing_number }}</div>
                            @endif
                        </td>
                        <td>
                            <span class="font-monospace fw-semibold">v{{ $bom->version }}</span>
                            <div class="small text-muted">Rev {{ $bom->revision }}</div>
                        </td>
                        <td>
                            <div class="small text-dark">{{ $latestLog?->user?->name ?? $bom->creator?->name ?? '-' }}</div>
                            <div class="small text-muted">{{ ($latestLog?->created_at ?? $bom->updated_at)?->format('Y-m-d H:i') }}</div>
                        </td>
                        <td class="text-end">
                            <div class="d-inline-flex align-items-center gap-1">
                                <a href="{{ route('production.boms.show', $bom->id) }}" class="btn btn-sm btn-light border" title="View BOM">
                                    <i class="feather-eye"></i>
                                </a>
                                @can('approve', $bom)
                                    <form method="POST" action="{{ route('production.ecos.boms.approve', $bom->id) }}" class="d-inline">
                                        @csrf
                                        <button type="submit" class="btn btn-sm btn-success">
                                            <i class="feather-check me-1"></i>{{ __('production.eco_accept') }}
                                        </button>
                                    </form>
                                    <button type="button" class="btn btn-sm btn-outline-danger" data-bs-toggle="modal" data-bs-target="#rejectBomModal{{ $bom->id }}">
                                        <i class="feather-x me-1"></i>{{ __('production.reject') }}
                                    </button>
                                @endcan
                            </div>
                        </td>
                    </tr>
                @endforeach

                @foreach($pendingRoutings as $routing)
                    @php
                        $latestLog = $routing->approvals->first();
                        $bomCount = $routing->boms->count();
                    @endphp
                    <tr>
                        <td>
                            <span class="badge bg-soft-info text-info">{{ __('production.routing') }}</span>
                        </td>
                        <td>
                            <a href="{{ route('production.routing.show', $routing->id) }}" class="fw-bold text-primary text-decoration-none">
                                {{ $routing->routing_number ?: ('#' . $routing->id) }}
                            </a>
                            <div class="small text-muted">{{ $routing->name }}</div>
                        </td>
                        <td>
                            <span class="text-dark">{{ $routing->operations->count() }} operations</span>
                            <div class="small text-muted">{{ $bomCount }} linked BOM(s)</div>
                        </td>
                        <td>
                            <span class="font-monospace fw-semibold">v{{ $routing->version }}</span>
                            <div class="small text-muted">Rev {{ $routing->revision }}</div>
                        </td>
                        <td>
                            <div class="small text-dark">{{ $latestLog?->user?->name ?? $routing->creator?->name ?? '-' }}</div>
                            <div class="small text-muted">{{ ($latestLog?->created_at ?? $routing->updated_at)?->format('Y-m-d H:i') }}</div>
                        </td>
                        <td class="text-end">
                            <div class="d-inline-flex align-items-center gap-1">
                                <a href="{{ route('production.routing.show', $routing->id) }}" class="btn btn-sm btn-light border" title="View Routing">
                                    <i class="feather-eye"></i>
                                </a>
                                @can('approve', $routing)
                                    <form method="POST" action="{{ route('production.ecos.routings.approve', $routing->id) }}" class="d-inline">
                                        @csrf
                                        <button type="submit" class="btn btn-sm btn-success">
                                            <i class="feather-check me-1"></i>{{ __('production.eco_accept') }}
                                        </button>
                                    </form>
                                @endcan
                                @can('reject', $routing)
                                    <button type="button" class="btn btn-sm btn-outline-danger" data-bs-toggle="modal" data-bs-target="#rejectRoutingModal{{ $routing->id }}">
                                        <i class="feather-x me-1"></i>{{ __('production.reject') }}
                                    </button>
                                @endcan
                            </div>
                        </td>
                    </tr>
                @endforeach

                @if($pendingCount === 0)
                    <tr>
                        <td colspan="6" class="text-center py-4 text-muted">
                            {{ __('production.eco_no_pending_approvals') }}
                        </td>
                    </tr>
                @endif
            </tbody>
        </x-ui.odoo-form-ui>
    </div>

    {{-- 2. ECO Rework Orders Register --}}
    <div class="erp-single-panel">
        <div class="d-flex align-items-center mb-3 flex-wrap gap-2">
            <div>
                <h5 class="fw-bold text-dark mb-0">{{ __('production.eco_rework_orders_title') }}</h5>
                <p class="text-muted fs-12 mb-0">{{ __('production.eco_rework_orders_desc') }}</p>
            </div>
            <div class="d-flex gap-2 ms-auto">
                <x-ui.sort-dropdown label="Sort">
                    <a href="{{ request()->fullUrlWithQuery(['sort_by' => 'created_at', 'sort_order' => 'desc']) }}" class="dropdown-item {{ $sortBy === 'created_at' && $sortOrder === 'desc' ? 'active' : '' }}">
                        <span>{{ __('production.sort_newest_first') }}</span>
                    </a>
                    <a href="{{ request()->fullUrlWithQuery(['sort_by' => 'created_at', 'sort_order' => 'asc']) }}" class="dropdown-item {{ $sortBy === 'created_at' && $sortOrder === 'asc' ? 'active' : '' }}">
                        <span>{{ __('production.sort_oldest_first') }}</span>
                    </a>
                    <a href="{{ request()->fullUrlWithQuery(['sort_by' => 'effective_date', 'sort_order' => 'asc']) }}" class="dropdown-item {{ $sortBy === 'effective_date' && $sortOrder === 'asc' ? 'active' : '' }}">
                        <span>Due Date (Earliest)</span>
                    </a>
                    <div class="dropdown-divider"></div>
                    <a href="{{ request()->fullUrlWithQuery(['sort_by' => 'eco_number', 'sort_order' => 'asc']) }}" class="dropdown-item {{ $sortBy === 'eco_number' && $sortOrder === 'asc' ? 'active' : '' }}">
                        <span>ECO Number</span>
                    </a>
                </x-ui.sort-dropdown>

                <form method="GET" action="{{ route('production.ecos.index') }}" class="d-inline">
                    <x-ui.filter label="Filter" offset="0, 5">
                        <h6 class="fw-bold text-dark fs-12 mb-3"><i class="feather-sliders me-1 text-primary"></i> Filter Rework Orders</h6>

                        <div class="mb-3">
                            <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">{{ __('production.search_keywords') }}</label>
                            <x-ui.odoo-form-ui type="input" name="search" placeholder="Search ECO #, title, BOM or Routing..." value="{{ request('search') }}" />
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">{{ __('production.status') }}</label>
                            <x-ui.odoo-form-ui type="select" name="status">
                                <option value="">{{ __('production.all_statuses') }}</option>
                                <option value="open" {{ request('status') === 'open' ? 'selected' : '' }}>{{ __('production.open') }}</option>
                                <option value="completed" {{ request('status') === 'completed' ? 'selected' : '' }}>{{ __('production.completed') }}</option>
                                <option value="cancelled" {{ request('status') === 'cancelled' ? 'selected' : '' }}>{{ __('production.cancelled') }}</option>
                                <option value="draft" {{ request('status') === 'draft' ? 'selected' : '' }}>{{ __('production.draft') }}</option>
                            </x-ui.odoo-form-ui>
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Change Scope</label>
                            <x-ui.odoo-form-ui type="select" name="change_type">
                                <option value="">All Scopes</option>
                                <option value="BOM_CHANGE" {{ request('change_type') === 'BOM_CHANGE' ? 'selected' : '' }}>BOM Rework</option>
                                <option value="ROUTING_CHANGE" {{ request('change_type') === 'ROUTING_CHANGE' ? 'selected' : '' }}>Routing Rework</option>
                                <option value="BOM_AND_ROUTING_CHANGE" {{ request('change_type') === 'BOM_AND_ROUTING_CHANGE' ? 'selected' : '' }}>BOM &amp; Routing Rework</option>
                            </x-ui.odoo-form-ui>
                        </div>

                        <div class="d-flex gap-2 justify-content-end mt-4">
                            <a href="{{ route('production.ecos.index') }}" class="btn btn-sm btn-light border">{{ __('production.reset') }}</a>
                            <button type="submit" class="btn btn-sm btn-primary">{{ __('production.apply_filters') }}</button>
                        </div>
                    </x-ui.filter>
                </form>
            </div>
        </div>

        <x-ui.odoo-form-ui type="table">
            <thead>
                <tr>
                    <th style="width: 14%">ECO Number</th>
                    <th style="width: 24%">Rework Order</th>
                    <th style="width: 14%">Scope</th>
                    <th style="width: 24%">Target BOM / Routing</th>
                    <th style="width: 11%">{{ __('production.eco_due_date') }}</th>
                    <th style="width: 8%">{{ __('production.status') }}</th>
                    <th style="width: 5%" class="text-end">{{ __('production.actions') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse($ecos as $eco)
                    @php
                        $isOverdue = $eco->canBeCompleted() && $eco->effective_date && $eco->effective_date->isPast() && !$eco->effective_date->isToday();
                    @endphp
                    <tr>
                        <td>
                            <a href="{{ route('production.ecos.show', $eco->id) }}" class="fw-bold text-primary text-decoration-none">
                                {{ $eco->eco_number }}
                            </a>
                        </td>
                        <td>
                            <div class="fw-semibold text-dark">{{ $eco->title }}</div>
                            @if($eco->creator)
                                <div class="small text-muted">By {{ $eco->creator->name }}</div>
                            @endif
                        </td>
                        <td>
                            @if($eco->change_type === \App\Domains\Production\Models\ProductionEco::CHANGE_TYPE_BOM)
                                <span class="badge bg-soft-primary text-primary">BOM Rework</span>
                            @elseif($eco->change_type === \App\Domains\Production\Models\ProductionEco::CHANGE_TYPE_ROUTING)
                                <span class="badge bg-soft-info text-info">Routing Rework</span>
                            @else
                                <span class="badge bg-soft-warning text-warning">BOM &amp; Routing</span>
                            @endif
                        </td>
                        <td>
                            @if($eco->currentBom)
                                <div class="small">
                                    <strong>BOM:</strong>
                                    <a href="{{ route('production.boms.show', $eco->currentBom->id) }}" class="text-decoration-none">
                                        {{ $eco->currentBom->bom_number }} (v{{ $eco->currentBom->version }})
                                    </a>
                                    @if($eco->currentBom->product)
                                        <span class="text-muted">&middot; {{ $eco->currentBom->product->name }}</span>
                                    @endif
                                </div>
                            @endif
                            @if($eco->currentRouting)
                                <div class="small">
                                    <strong>Routing:</strong>
                                    <a href="{{ route('production.routing.show', $eco->currentRouting->id) }}" class="text-decoration-none">
                                        {{ $eco->currentRouting->routing_number ?: ('#' . $eco->currentRouting->id) }} (v{{ $eco->currentRouting->version }})
                                    </a>
                                    <span class="text-muted">&middot; {{ $eco->currentRouting->name }}</span>
                                </div>
                            @endif
                            @if(!$eco->currentBom && !$eco->currentRouting)
                                <span class="text-muted small">-</span>
                            @endif
                        </td>
                        <td>
                            <span class="font-monospace small {{ $isOverdue ? 'text-danger fw-bold' : 'text-dark' }}">
                                {{ $eco->effective_date ? $eco->effective_date->format('Y-m-d') : '-' }}
                            </span>
                            @if($isOverdue)
                                <div class="badge bg-soft-danger text-danger fs-10">Overdue</div>
                            @endif
                        </td>
                        <td>
                            @if($eco->status === \App\Domains\Production\Models\ProductionEco::STATUS_OPEN)
                                <span class="badge bg-soft-warning text-warning">{{ __('production.open') }}</span>
                            @elseif($eco->isCompleted())
                                <span class="badge bg-soft-success text-success">{{ __('production.completed') }}</span>
                            @elseif($eco->isCancelled())
                                <span class="badge bg-soft-danger text-danger">{{ __('production.cancelled') }}</span>
                            @elseif($eco->status === \App\Domains\Production\Models\ProductionEco::STATUS_DRAFT)
                                <span class="badge bg-soft-secondary text-secondary">{{ __('production.draft') }}</span>
                            @else
                                <span class="badge bg-soft-light text-dark">{{ ucfirst(str_replace('_', ' ', $eco->status)) }}</span>
                            @endif
                        </td>
                        <td class="text-end">
                            <x-ui.action-dropdown :viewUrl="route('production.ecos.show', $eco->id)">
                                @can('update', $eco)
                                    <li>
                                        <a href="{{ route('production.ecos.edit', $eco->id) }}" class="dropdown-item">
                                            <i class="feather-edit-2 me-2 text-primary"></i>{{ __('production.edit') }}
                                        </a>
                                    </li>
                                @endcan
                                @can('complete', $eco)
                                    <li>
                                        <form method="POST" action="{{ route('production.ecos.complete', $eco->id) }}">
                                            @csrf
                                            <button type="submit" class="dropdown-item text-success">
                                                <i class="feather-check-circle me-2"></i>{{ __('production.eco_mark_completed') }}
                                            </button>
                                        </form>
                                    </li>
                                @endcan
                                @can('cancel', $eco)
                                    <li>
                                        <form method="POST" action="{{ route('production.ecos.cancel', $eco->id) }}">
                                            @csrf
                                            <button type="submit" class="dropdown-item text-warning">
                                                <i class="feather-slash me-2"></i>{{ __('production.cancel') }}
                                            </button>
                                        </form>
                                    </li>
                                @endcan
                                @can('delete', $eco)
                                    <li><hr class="dropdown-divider"></li>
                                    <li>
                                        <form method="POST" action="{{ route('production.ecos.destroy', $eco->id) }}" onsubmit="return confirm('Delete this ECO order?');">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="dropdown-item text-danger">
                                                <i class="feather-trash-2 me-2"></i>{{ __('production.delete') }}
                                            </button>
                                        </form>
                                    </li>
                                @endcan
                            </x-ui.action-dropdown>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="text-center py-4 text-muted">
                            No Engineering Change Orders found.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </x-ui.odoo-form-ui>

        @if($ecos->hasPages())
            <div class="mt-3">
                {{ $ecos->links() }}
            </div>
        @endif
    </div>

    {{-- Modals rendered outside table markup --}}
    @foreach($pendingBoms as $bom)
        @can('approve', $bom)
            @php $rejectBomTitle = '<i class="feather-x-circle me-2 text-danger"></i>' . __('production.reject') . ' BOM ' . e($bom->bom_number); @endphp
            <x-ui.modal
                id="rejectBomModal{{ $bom->id }}"
                :title="$rejectBomTitle"
                formAction="{{ route('production.ecos.boms.reject', $bom->id) }}"
                formMethod="POST"
                :submitText="__('production.confirm_rejection')"
                :closeText="__('production.cancel')"
                :static="true"
            >
                <x-ui.odoo-form-ui type="textarea" :label="__('production.comments_notes')" name="comments" placeholder="Enter rejection reason..." rows="3" />
            </x-ui.modal>
        @endcan
    @endforeach

    @foreach($pendingRoutings as $routing)
        @can('reject', $routing)
            @php $rejectRoutingTitle = '<i class="feather-x-circle me-2 text-danger"></i>' . __('production.reject') . ' Routing ' . e($routing->routing_number ?: ('#' . $routing->id)); @endphp
            <x-ui.modal
                id="rejectRoutingModal{{ $routing->id }}"
                :title="$rejectRoutingTitle"
                formAction="{{ route('production.ecos.routings.reject', $routing->id) }}"
                formMethod="POST"
                :submitText="__('production.confirm_rejection')"
                :closeText="__('production.cancel')"
                :static="true"
            >
                <x-ui.odoo-form-ui type="textarea" :label="__('production.comments_notes')" name="comments" placeholder="Enter rejection reason..." rows="3" />
            </x-ui.modal>
        @endcan
    @endforeach
@endsection
