@extends('layouts.duralux')

@section('title', 'ECO ' . $eco->eco_number . ' | SaaS ERP')
@section('page-title', 'ECO Order: ' . $eco->eco_number)
@section('breadcrumb', 'ECO Management')

@section('page-actions')
    <div class="d-flex align-items-center gap-2">
        <a href="{{ route('production.ecos.index') }}" class="btn btn-outline-secondary btn-sm">
            <i class="feather-arrow-left me-1"></i> Back to ECO Hub
        </a>
    </div>
@endsection

@section('content')
    <div class="erp-single-panel bg-white">
        @if (session('success'))
            <x-ui.toast :auto="true" type="success" title="{{ session('success') }}" />
        @endif
        @if (session('warning'))
            <x-ui.toast :auto="true" type="warning" title="{{ session('warning') }}" />
        @endif
        @if (session('error'))
            <x-ui.toast :auto="true" type="error" title="{{ session('error') }}" />
        @endif

        <x-ui.odoo-form-ui type="sheet">
            <!-- Header & Order Actions -->
            <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-4 pb-3 border-bottom">
                <div>
                    <div class="d-flex align-items-center gap-2 mb-1">
                        <h3 class="fw-bold text-dark mb-0">{{ $eco->eco_number }}</h3>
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
                    </div>
                    <p class="text-muted fs-14 mb-0">{{ $eco->title }}</p>
                </div>

                <div class="d-flex flex-wrap gap-2">
                    @can('update', $eco)
                        <a href="{{ route('production.ecos.edit', $eco->id) }}" class="btn btn-outline-primary btn-sm">
                            <i class="feather-edit-2 me-1"></i>{{ __('production.edit') }}
                        </a>
                        <form method="POST" action="{{ route('production.ecos.notify', $eco->id) }}" class="d-inline">
                            @csrf
                            <button type="submit" class="btn btn-outline-info btn-sm">
                                <i class="feather-bell me-1"></i>{{ __('production.eco_resend_notification') }}
                            </button>
                        </form>
                    @endcan

                    @can('complete', $eco)
                        <form method="POST" action="{{ route('production.ecos.complete', $eco->id) }}" class="d-inline">
                            @csrf
                            <button type="submit" class="btn btn-success btn-sm">
                                <i class="feather-check-circle me-1"></i>{{ __('production.eco_mark_completed') }}
                            </button>
                        </form>
                    @endcan

                    @can('cancel', $eco)
                        <button type="button" class="btn btn-outline-warning btn-sm" data-bs-toggle="modal" data-bs-target="#ecoCancelModal">
                            <i class="feather-slash me-1"></i>{{ __('production.cancel') }}
                        </button>
                    @endcan

                    @can('delete', $eco)
                        <form method="POST" action="{{ route('production.ecos.destroy', $eco->id) }}" class="d-inline" onsubmit="return confirm('Delete this ECO order?');">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn btn-outline-danger btn-sm">
                                <i class="feather-trash-2 me-1"></i>{{ __('production.delete') }}
                            </button>
                        </form>
                    @endcan
                </div>
            </div>

            <!-- Metadata Grid -->
            <div class="row g-4 mb-4 fs-13 text-dark">
                <div class="col-md-3">
                    <span class="text-uppercase fs-11 fw-bold text-muted d-block">Change Scope</span>
                    <span class="fw-bold text-dark">{{ str_replace('_', ' ', $eco->change_type) }}</span>
                </div>
                <div class="col-md-3">
                    <span class="text-uppercase fs-11 fw-bold text-muted d-block">{{ __('production.eco_due_date') }}</span>
                    <span class="fw-bold text-dark font-monospace">
                        {{ $eco->effective_date ? $eco->effective_date->format('Y-m-d') : '-' }}
                    </span>
                </div>
                <div class="col-md-3">
                    <span class="text-uppercase fs-11 fw-bold text-muted d-block">{{ __('production.created_by') }}</span>
                    <span class="fw-bold text-dark">{{ $eco->creator ? $eco->creator->name : 'System' }}</span>
                </div>
                <div class="col-md-3">
                    <span class="text-uppercase fs-11 fw-bold text-muted d-block">Issued At</span>
                    <span class="fw-bold text-dark font-monospace">{{ $eco->created_at ? $eco->created_at->format('Y-m-d H:i') : '-' }}</span>
                </div>
                @if($eco->reason)
                    <div class="col-md-12">
                        <span class="text-uppercase fs-11 fw-bold text-muted d-block">{{ __('production.reason') }}</span>
                        <p class="mb-0 text-dark">{{ $eco->reason }}</p>
                    </div>
                @endif
                @if($eco->description)
                    <div class="col-md-12">
                        <span class="text-uppercase fs-11 fw-bold text-muted d-block">Rework Instructions</span>
                        <p class="mb-0 text-dark whitespace-pre-line">{{ $eco->description }}</p>
                    </div>
                @endif
            </div>

            <!-- Target BOM / Routing & Direct Revision Creation Shortcuts -->
            <h6 class="fw-bold text-dark mt-4 mb-3">
                <i class="feather-git-branch text-primary me-2"></i>Target Master Data &amp; Version Creation
            </h6>
            <div class="row g-3 mb-4">
                @if($eco->currentBom)
                    <div class="col-md-6">
                        <div class="card border shadow-none h-100">
                            <div class="card-body">
                                <div class="d-flex justify-content-between align-items-start mb-2">
                                    <div>
                                        <span class="badge bg-soft-primary text-primary mb-1">{{ __('production.bom') }}</span>
                                        <h6 class="fw-bold mb-0">{{ $eco->currentBom->bom_number }}</h6>
                                        <div class="small text-muted">{{ $eco->currentBom->bom_name ?: '-' }}</div>
                                    </div>
                                    <span class="badge bg-soft-secondary text-dark font-monospace">v{{ $eco->currentBom->version }}</span>
                                </div>
                                @if($eco->currentBom->product)
                                    <div class="small text-dark mb-3">
                                        <strong>Product:</strong> {{ $eco->currentBom->product->name }} ({{ $eco->currentBom->product->sku }})
                                    </div>
                                @endif
                                <div class="d-flex flex-wrap gap-2">
                                    <a href="{{ route('production.boms.show', $eco->currentBom->id) }}" class="btn btn-sm btn-outline-secondary">
                                        <i class="feather-eye me-1"></i>View BOM
                                    </a>
                                    @can('create', \App\Domains\Production\Models\ProductionBom::class)
                                        <form method="POST" action="{{ route('production.boms.create-revision', $eco->currentBom->id) }}" class="d-inline">
                                            @csrf
                                            <button type="submit" class="btn btn-sm btn-primary">
                                                <i class="feather-copy me-1"></i>Create New BOM Version
                                            </button>
                                        </form>
                                    @endcan
                                </div>
                            </div>
                        </div>
                    </div>
                @endif

                @if($eco->currentRouting)
                    <div class="col-md-6">
                        <div class="card border shadow-none h-100">
                            <div class="card-body">
                                <div class="d-flex justify-content-between align-items-start mb-2">
                                    <div>
                                        <span class="badge bg-soft-info text-info mb-1">{{ __('production.routing') }}</span>
                                        <h6 class="fw-bold mb-0">{{ $eco->currentRouting->routing_number ?: ('#' . $eco->currentRouting->id) }}</h6>
                                        <div class="small text-muted">{{ $eco->currentRouting->name }}</div>
                                    </div>
                                    <span class="badge bg-soft-secondary text-dark font-monospace">v{{ $eco->currentRouting->version }}</span>
                                </div>
                                <div class="small text-dark mb-3">
                                    <strong>Status:</strong> {{ ucfirst($eco->currentRouting->status) }}
                                </div>
                                <div class="d-flex flex-wrap gap-2">
                                    <a href="{{ route('production.routing.show', $eco->currentRouting->id) }}" class="btn btn-sm btn-outline-secondary">
                                        <i class="feather-eye me-1"></i>View Routing
                                    </a>
                                    @can('duplicate', $eco->currentRouting)
                                        <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#ecoNewRoutingVersionModal">
                                            <i class="feather-copy me-1"></i>Create New Routing Version
                                        </button>
                                    @endcan
                                </div>
                            </div>
                        </div>
                    </div>
                @endif
            </div>

            <!-- Related Newer BOM / Routing Versions -->
            @if($relatedBoms->isNotEmpty() || $relatedRoutings->isNotEmpty())
                <h6 class="fw-bold text-dark mt-4 mb-3">
                    <i class="feather-layers text-primary me-2"></i>Related BOM / Routing Versions
                </h6>
                <x-ui.odoo-form-ui type="table">
                    <thead>
                        <tr>
                            <th>Type</th>
                            <th>Number &amp; Name</th>
                            <th>Version</th>
                            <th>{{ __('production.status') }}</th>
                            <th class="text-end">{{ __('production.actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($relatedBoms as $rb)
                            <tr>
                                <td><span class="badge bg-soft-primary text-primary">{{ __('production.bom') }}</span></td>
                                <td>
                                    <a href="{{ route('production.boms.show', $rb->id) }}" class="fw-semibold text-decoration-none">
                                        {{ $rb->bom_number }}
                                    </a>
                                    @if($rb->bom_name)
                                        <span class="text-muted small">&middot; {{ $rb->bom_name }}</span>
                                    @endif
                                </td>
                                <td class="font-monospace">v{{ $rb->version }}</td>
                                <td><span class="badge bg-soft-secondary text-dark">{{ ucfirst(str_replace('_', ' ', $rb->status)) }}</span></td>
                                <td class="text-end">
                                    <a href="{{ route('production.boms.show', $rb->id) }}" class="btn btn-xs btn-light border">View</a>
                                    @if($rb->isPendingApproval())
                                        @can('approve', $rb)
                                            <form method="POST" action="{{ route('production.ecos.boms.approve', $rb->id) }}" class="d-inline">
                                                @csrf
                                                <button type="submit" class="btn btn-xs btn-success">{{ __('production.eco_accept') }}</button>
                                            </form>
                                        @endcan
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                        @foreach($relatedRoutings as $rr)
                            <tr>
                                <td><span class="badge bg-soft-info text-info">{{ __('production.routing') }}</span></td>
                                <td>
                                    <a href="{{ route('production.routing.show', $rr->id) }}" class="fw-semibold text-decoration-none">
                                        {{ $rr->routing_number ?: ('#' . $rr->id) }}
                                    </a>
                                    <span class="text-muted small">&middot; {{ $rr->name }}</span>
                                </td>
                                <td class="font-monospace">v{{ $rr->version }}</td>
                                <td><span class="badge bg-soft-secondary text-dark">{{ ucfirst(str_replace('_', ' ', $rr->status)) }}</span></td>
                                <td class="text-end">
                                    <a href="{{ route('production.routing.show', $rr->id) }}" class="btn btn-xs btn-light border">View</a>
                                    @if($rr->isPendingApproval())
                                        @can('approve', $rr)
                                            <form method="POST" action="{{ route('production.ecos.routings.approve', $rr->id) }}" class="d-inline">
                                                @csrf
                                                <button type="submit" class="btn btn-xs btn-success">{{ __('production.eco_accept') }}</button>
                                            </form>
                                        @endcan
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-ui.odoo-form-ui>
            @endif

            <!-- Order Activity & Notification History -->
            <h6 class="fw-bold text-dark mt-4 mb-3">
                <i class="feather-clock text-primary me-2"></i>Activity &amp; Notification History
            </h6>
            <x-ui.odoo-form-ui type="table">
                <thead>
                    <tr>
                        <th style="width: 18%">Action</th>
                        <th style="width: 22%">User</th>
                        <th style="width: 40%">Notes</th>
                        <th style="width: 20%">Date</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($eco->approvals as $log)
                        <tr>
                            <td><span class="badge bg-soft-secondary text-dark">{{ $log->action }}</span></td>
                            <td>{{ $log->user?->name ?? 'System' }}</td>
                            <td>{{ $log->comments ?: '-' }}</td>
                            <td class="font-monospace small">{{ $log->created_at?->format('Y-m-d H:i') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="text-center text-muted py-3">No activity recorded yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </x-ui.odoo-form-ui>
        </x-ui.odoo-form-ui>
    </div>

    @can('cancel', $eco)
        <x-ui.modal
            id="ecoCancelModal"
            title="Cancel ECO Order"
            formAction="{{ route('production.ecos.cancel', $eco->id) }}"
            formMethod="POST"
            submitText="Confirm Cancel"
            :closeText="__('production.close')"
            :static="true"
        >
            <x-ui.odoo-form-ui type="textarea" label="Cancellation Reason" name="reason" placeholder="Optional reason for cancelling this rework order..." rows="3" />
        </x-ui.modal>
    @endcan

    @if($eco->currentRouting)
        @can('duplicate', $eco->currentRouting)
            <x-ui.modal
                id="ecoNewRoutingVersionModal"
                title="Create New Routing Version"
                formAction="{{ route('production.routing.duplicate', $eco->currentRouting->id) }}"
                formMethod="POST"
                submitText="Open New Version Form"
                :closeText="__('production.cancel')"
                :static="true"
            >
                <div class="mb-3">
                    <span class="text-muted small">Current Routing Version:</span>
                    <strong class="ms-1 font-monospace">{{ $eco->currentRouting->version }} (Rev {{ $eco->currentRouting->revision }})</strong>
                </div>
                <x-ui.odoo-form-ui type="input" :label="__('production.new_version_name')" name="new_version" placeholder="e.g. 1.0.1 or 2.0.0" :required="true" />
            </x-ui.modal>
        @endcan
    @endif
@endsection
