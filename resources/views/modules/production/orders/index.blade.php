@extends('layouts.duralux')

@section('title', __('production.production_orders') . ' | SaaS ERP')
@section('page-title', __('production.production_order_execution'))
@section('breadcrumb', __('production.production_orders'))

@push('styles')
    <link rel="stylesheet" href="{{ asset('assets/vendors/css/select2.min.css') }}">
    <link rel="stylesheet" href="{{ asset('assets/vendors/css/select2-theme.min.css') }}">
@endpush

@push('scripts')
    <script src="{{ asset('assets/vendors/js/select2.min.js') }}"></script>
    <script src="{{ asset('assets/vendors/js/select2-active.min.js') }}"></script>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const headerCheckbox = document.getElementById('check-all-orders');
            const rowCheckboxes = document.querySelectorAll('.order-checkbox');
            const normalToolbar = document.getElementById('normal-toolbar');
            const bulkActionsToolbar = document.getElementById('bulk-actions-toolbar');
            const bulkActionsLabel = document.querySelector('.bulk-actions-label');

            function updateToolbarVisibility() {
                const selectedCheckboxes = document.querySelectorAll('.order-checkbox:checked');
                const selectedCount = selectedCheckboxes.length;

                if (selectedCount > 0) {
                    if (normalToolbar) normalToolbar.classList.add('d-none');
                    if (bulkActionsToolbar) bulkActionsToolbar.classList.remove('d-none');
                    if (bulkActionsLabel) {
                        bulkActionsLabel.textContent = `Selected Actions (${selectedCount})`;
                    }
                } else {
                    if (normalToolbar) normalToolbar.classList.remove('d-none');
                    if (bulkActionsToolbar) bulkActionsToolbar.classList.add('d-none');
                    if (bulkActionsLabel) {
                        bulkActionsLabel.textContent = 'Selected Actions (0)';
                    }
                }
            }

            if (headerCheckbox) {
                headerCheckbox.addEventListener('change', function () {
                    rowCheckboxes.forEach(cb => {
                        cb.checked = headerCheckbox.checked;
                    });
                    updateToolbarVisibility();
                });
            }

            rowCheckboxes.forEach(cb => {
                cb.addEventListener('change', function () {
                    const allChecked = Array.from(rowCheckboxes).every(r => r.checked);
                    const someChecked = Array.from(rowCheckboxes).some(r => r.checked);
                    if (headerCheckbox) {
                        headerCheckbox.checked = allChecked;
                        headerCheckbox.indeterminate = someChecked && !allChecked;
                    }
                    updateToolbarVisibility();
                });
            });

            document.querySelectorAll('.bulk-action-btn').forEach(btn => {
                btn.addEventListener('click', function () {
                    const action = this.getAttribute('data-action');
                    const selectedCheckboxes = document.querySelectorAll('.order-checkbox:checked');
                    if (selectedCheckboxes.length === 0) {
                        confirmAction(@js(__('production.select_one_order_first')), null, {
                            title: @js(__('production.no_selection') ?? 'No Selection'),
                            confirmButtonText: @js(__('production.ok') ?? 'OK'),
                            confirmButtonClass: 'btn-primary'
                        });
                        return;
                    }

                    let confirmMessage = '';
                    let title = 'Confirm Action';
                    let variant = 'primary';
                    let confirmText = 'Confirm';

                    switch (action) {
                        case 'release':
                            title = @js(__('production.release_selected'));
                            confirmMessage = @js(__('production.confirm_release_selected')).replace(':count', selectedCheckboxes.length);
                            variant = 'primary';
                            confirmText = @js(__('production.release_order'));
                            break;
                        case 'complete':
                            title = @js(__('production.complete_selected'));
                            confirmMessage = @js(__('production.confirm_complete_selected')).replace(':count', selectedCheckboxes.length);
                            variant = 'success';
                            confirmText = @js(__('production.complete_order'));
                            break;
                        case 'cancel':
                            title = @js(__('production.cancel_selected_orders'));
                            confirmMessage = @js(__('production.confirm_cancel_selected_orders')).replace(':count', selectedCheckboxes.length);
                            variant = 'warning';
                            confirmText = @js(__('production.cancel_order'));
                            break;
                        case 'delete':
                            title = @js(__('production.delete_selected_orders'));
                            confirmMessage = @js(__('production.confirm_delete_selected_orders')).replace(':count', selectedCheckboxes.length);
                            variant = 'danger';
                            confirmText = @js(__('production.delete'));
                            break;
                    }

                    confirmAction(
                        confirmMessage,
                        function() {
                            const form = document.getElementById('bulk-action-form');
                            const container = document.getElementById('bulk-action-inputs-container');
                            container.innerHTML = '';

                            const actionInput = document.createElement('input');
                            actionInput.type = 'hidden';
                            actionInput.name = 'action';
                            actionInput.value = action;
                            container.appendChild(actionInput);

                            selectedCheckboxes.forEach(cb => {
                                const hiddenInput = document.createElement('input');
                                hiddenInput.type = 'hidden';
                                hiddenInput.name = 'ids[]';
                                hiddenInput.value = cb.value;
                                container.appendChild(hiddenInput);
                            });

                            form.submit();
                        },
                        {
                            title: title,
                            confirmButtonText: confirmText,
                            confirmButtonClass: 'btn-' + variant
                        }
                    );
                });
            });
        });
    </script>
@endpush

@section('page-actions')
    <x-ui.button :href="route('production.orders.create')" variant="primary" icon="feather-plus">
        {{ __('production.create_direct_order') }}
    </x-ui.button>
@endsection

@section('content')
<div class="erp-single-panel">

    {{-- Hidden Bulk Action Form --}}
    <form id="bulk-action-form" action="{{ route('production.orders.bulk-action') }}" method="POST" class="d-none">
        @csrf
        <div id="bulk-action-inputs-container"></div>
    </form>

    {{-- Toolbar: Title + Sort + Filter + Bulk Actions --}}
    @php
        $sortBy = request('sort_by', 'id');
        $sortOrder = request('sort_order', 'desc');
    @endphp
    <div class="d-flex align-items-center mb-3">
        <h5 class="fw-bold text-dark mb-0">{{ __('production.production_orders') }}</h5>
        <div class="d-flex gap-2 ms-auto">
            {{-- Normal Toolbar --}}
            <div id="normal-toolbar" class="d-flex gap-2">
                {{-- Sort Dropdown --}}
                <x-ui.sort-dropdown :label="__('production.sort')">
                    <a href="{{ request()->fullUrlWithQuery(['sort_by' => 'id', 'sort_order' => 'desc']) }}"
                       class="dropdown-item {{ $sortBy === 'id' && $sortOrder === 'desc' ? 'active' : '' }}">
                        <span>{{ __('production.sort_newest_first') }}</span>
                    </a>
                    <a href="{{ request()->fullUrlWithQuery(['sort_by' => 'id', 'sort_order' => 'asc']) }}"
                       class="dropdown-item {{ $sortBy === 'id' && $sortOrder === 'asc' ? 'active' : '' }}">
                        <span>{{ __('production.sort_oldest_first') }}</span>
                    </a>
                    <div class="dropdown-divider"></div>
                    <a href="{{ request()->fullUrlWithQuery(['sort_by' => 'order_number', 'sort_order' => 'asc']) }}"
                       class="dropdown-item {{ $sortBy === 'order_number' && $sortOrder === 'asc' ? 'active' : '' }}">
                        <span>{{ __('production.order_number_asc') }}</span>
                    </a>
                    <a href="{{ request()->fullUrlWithQuery(['sort_by' => 'order_number', 'sort_order' => 'desc']) }}"
                       class="dropdown-item {{ $sortBy === 'order_number' && $sortOrder === 'desc' ? 'active' : '' }}">
                        <span>{{ __('production.order_number_desc') }}</span>
                    </a>
                    <div class="dropdown-divider"></div>
                    <a href="{{ request()->fullUrlWithQuery(['sort_by' => 'end_date', 'sort_order' => 'asc']) }}"
                       class="dropdown-item {{ $sortBy === 'end_date' && $sortOrder === 'asc' ? 'active' : '' }}">
                        <span>{{ __('production.due_date_earliest') }}</span>
                    </a>
                    <a href="{{ request()->fullUrlWithQuery(['sort_by' => 'end_date', 'sort_order' => 'desc']) }}"
                       class="dropdown-item {{ $sortBy === 'end_date' && $sortOrder === 'desc' ? 'active' : '' }}">
                        <span>{{ __('production.due_date_latest') }}</span>
                    </a>
                </x-ui.sort-dropdown>

                {{-- Filter Overlay --}}
                <form method="GET" action="{{ route('production.orders.index') }}" class="d-inline">
                    <x-ui.filter :label="__('ui.filter')" offset="0, 5">
                        <h6 class="fw-bold text-dark fs-12 mb-3"><i class="feather-sliders me-1 text-primary"></i> {{ __('production.filter_options') }}</h6>

                        <div class="mb-3">
                            <label for="orders-filter-search" class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">{{ __('production.search_keywords') }}</label>
                            <x-ui.odoo-form-ui type="input" id="orders-filter-search" name="search" :placeholder="__('production.search_orders_placeholder')" value="{{ request('search') }}" aria-label="{{ __('production.search_keywords') }}" />
                        </div>

                        <div class="mb-3">
                            <label for="orders-filter-status" class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">{{ __('production.status') }}</label>
                            <x-ui.odoo-form-ui type="select" id="orders-filter-status" name="status" aria-label="{{ __('production.status') }}">
                                <option value="">{{ __('production.all_statuses') }}</option>
                                <option value="draft" {{ request('status') === 'draft' ? 'selected' : '' }}>{{ __('production.draft') }}</option>
                                <option value="locked" {{ request('status') === 'locked' ? 'selected' : '' }}>{{ __('production.locked') }}</option>
                                <option value="released" {{ request('status') === 'released' ? 'selected' : '' }}>{{ __('production.released') }}</option>
                                <option value="in_progress" {{ request('status') === 'in_progress' ? 'selected' : '' }}>{{ __('production.in_progress') }}</option>
                                <option value="completed" {{ request('status') === 'completed' ? 'selected' : '' }}>{{ __('production.completed') }}</option>
                                <option value="closed" {{ request('status') === 'closed' ? 'selected' : '' }}>{{ __('production.closed') }}</option>
                                <option value="cancelled" {{ request('status') === 'cancelled' ? 'selected' : '' }}>{{ __('production.cancelled') }}</option>
                            </x-ui.odoo-form-ui>
                        </div>

                        <div class="mb-3">
                            <label for="orders-filter-mode" class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">{{ __('production.production_mode') }}</label>
                            <x-ui.odoo-form-ui type="select" id="orders-filter-mode" name="production_mode" aria-label="{{ __('production.production_mode') }}">
                                <option value="">{{ __('production.all_production_modes') }}</option>
                                <option value="standard" {{ request('production_mode') === 'standard' ? 'selected' : '' }}>{{ __('production.standard') }}</option>
                                <option value="batch" {{ request('production_mode') === 'batch' ? 'selected' : '' }}>{{ __('production.batch') }}</option>
                                <option value="serial" {{ request('production_mode') === 'serial' ? 'selected' : '' }}>{{ __('production.serial') }}</option>
                                <option value="batch_serial" {{ request('production_mode') === 'batch_serial' ? 'selected' : '' }}>{{ __('production.batch_and_serial') }}</option>
                            </x-ui.odoo-form-ui>
                        </div>

                        <div class="mb-3">
                            <label for="orders-filter-start-date" class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">{{ __('production.scheduled_dates') }}</label>
                            <div class="d-flex gap-2">
                                <x-ui.odoo-form-ui type="input" id="orders-filter-start-date" name="start_date" value="{{ request('start_date') }}" aria-label="Start date" />
                                <x-ui.odoo-form-ui type="input" id="orders-filter-end-date" name="end_date" value="{{ request('end_date') }}" aria-label="End date" />
                            </div>
                        </div>

                        <div class="d-flex gap-2 justify-content-end mt-4">
                            <x-ui.button :href="route('production.orders.index')" variant="light" class="border">{{ __('production.reset') }}</x-ui.button>
                            <x-ui.button type="submit" variant="primary">{{ __('production.apply_filters') }}</x-ui.button>
                        </div>
                    </x-ui.filter>
                </form>

                {{-- Export Options --}}
                <x-ui.import-export-dropdown type="orders" :can-import="false" :can-download-template="false" />
            </div>

            {{-- Bulk Actions Toolbar (initially hidden) --}}
            <div id="bulk-actions-toolbar" class="d-flex gap-2 d-none">
                <x-ui.bulk-actions :label="__('production.selected_actions') . ' (0)'" id="bulk-actions-dropdown">
                    <button type="button" class="dropdown-item text-primary bulk-action-btn" data-action="release">
                        <i class="feather-play me-2 text-primary"></i> {{ __('production.release_selected') }}
                    </button>
                    <button type="button" class="dropdown-item text-success bulk-action-btn" data-action="complete">
                        <i class="feather-check-circle me-2 text-success"></i> {{ __('production.complete_selected') }}
                    </button>
                    <button type="button" class="dropdown-item text-warning bulk-action-btn" data-action="cancel">
                        <i class="feather-slash me-2 text-warning"></i> {{ __('production.cancel_selected_orders') }}
                    </button>
                    <div class="dropdown-divider"></div>
                    <button type="button" class="dropdown-item text-danger bulk-action-btn" data-action="delete">
                        <i class="feather-trash-2 text-danger"></i> {{ __('production.delete_selected_orders') }}
                    </button>
                </x-ui.bulk-actions>
            </div>
        </div>
    </div>

    {{-- Orders Table --}}
    <div class="table-responsive">
        <x-ui.odoo-form-ui type="table">
            <thead>
                <tr>
                    <th style="width:3%" class="text-center">
                        <label for="check-all-orders" class="visually-hidden">Select all production orders</label>
                        <input type="checkbox" id="check-all-orders" class="form-check-input" aria-label="Select all production orders">
                    </th>
                    <th style="width:14%">{{ __('production.order_number') }}</th>
                    <th style="width:22%">{{ __('production.finished_product') }}</th>
                    <th style="width:12%" class="text-center">{{ __('production.ordered_qty') }}</th>
                    <th style="width:12%" class="text-center">{{ __('production.quantity_produced') }}</th>
                    <th style="width:18%">{{ __('production.scheduled_dates') }}</th>
                    <th style="width:10%">{{ __('production.status') }}</th>
                    <th style="width:9%" class="text-end">{{ __('production.actions') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse($orders as $order)
                    <tr>
                        <td class="text-center">
                            <input type="checkbox" class="form-check-input order-checkbox" value="{{ $order->id }}" aria-label="Select production order {{ $order->order_number }}">
                        </td>
                        <td>
                            <a href="{{ route('production.orders.show', $order->id) }}" class="fw-bold text-primary hover-primary">
                                {{ $order->order_number }}
                            </a>
                            @if($order->plan)
                                <div class="fs-11 text-muted">Plan: {{ $order->plan->plan_number }}</div>
                            @endif
                            @if($order->project)
                                <div class="fs-11 mt-0.5">
                                    <a href="{{ route('projects.show', $order->project->project_code) }}"
                                        class="text-decoration-none text-muted hover-primary" target="_blank"
                                        title="{{ __('projects.project') }}: {{ $order->project->name }}">
                                        <i class="feather-folder me-0.5 text-primary fs-10"></i>{{ $order->project->project_code }}
                                    </a>
                                    @if($order->projectTask)
                                        <span class="text-muted">/</span>
                                        <a href="{{ route('projects.tasks.show', [$order->project, $order->projectTask]) }}"
                                            class="text-decoration-none text-muted hover-primary" target="_blank"
                                            title="{{ __('projects.task') }}: {{ $order->projectTask->title }}">
                                            <i class="feather-check-square me-0.5 text-info fs-10"></i>{{ $order->projectTask->task_code }}
                                        </a>
                                    @endif
                                </div>
                            @endif

                            {{-- Subcontract Badges & Exception Pills --}}
                            @php
                                $extOps = $order->operations ? $order->operations->filter(fn($o) => $o->is_external) : collect();
                                $hasExt = $extOps->isNotEmpty();
                                $hasInt = $order->operations ? $order->operations->contains(fn($o) => !$o->is_external) : false;
                                $isHybrid = $hasExt && $hasInt;
                                $isPureSubcontract = $hasExt && !$hasInt;
                                // SF-2: what goes to the vendor comes from the BOM (operation tick / rows)
                                $hasVendorMat = $extOps->contains(fn($o) => (bool) $o->vendor_supplies_materials);
                                $hasCompanyMat = !$hasVendorMat && $extOps->isNotEmpty();

                                $missingVendor = $extOps->contains(fn($o) => empty($o->vendor_id));
                                $qcHold = $extOps->contains(fn($o) => $o->status === 'subcontract_qc_pending');
                                // H-02 / N-18: overdue = a dispatch slip still at the vendor past its expected-back date,
                                // or (no slip) past the one shared date rule (dispatch + processing + receipt time)
                                $delayedVendor = $extOps->contains(function ($o) {
                                    if (in_array($o->status, ['completed', 'cancelled', 'skipped'])) return false;
                                    $late = $o->deliveryChallans
                                        ->whereIn('status', \App\Domains\Production\Models\DeliveryChallan::AT_VENDOR_STATUSES)
                                        ->contains(fn ($c) => $c->expected_return_date && $c->expected_return_date->endOfDay()->lt(now()));
                                    if ($late) return true;
                                    // no slip (nothing of ours sent): late once the shared date rule (dispatch + processing + receipt) has passed
                                    return $o->deliveryChallans->isEmpty() && $o->actual_start_time
                                        && app(\App\Domains\Production\Services\SubcontractDates::class)->expectedReturnDate($o, \Illuminate\Support\Carbon::parse($o->actual_start_time))->lt(now());
                                });
                            @endphp

                            @if($hasExt)
                                <div class="d-flex flex-wrap gap-1 mt-1">
                                    @if($isHybrid)
                                        <span class="badge bg-soft-primary text-primary font-monospace fs-10" title="Hybrid Routing (Internal + Subcontract)">{{ __('production.hybrid') }}</span>
                                    @elseif($isPureSubcontract)
                                        <span class="badge bg-soft-info text-info font-monospace fs-10" title="Subcontract Routing">{{ __('production.subcontract') }}</span>
                                    @endif

                                    @if($hasCompanyMat)
                                        <span class="badge bg-soft-secondary text-secondary font-monospace fs-10" title="Company Supplied Material">{{ __('production.company_material') }}</span>
                                    @elseif($hasVendorMat)
                                        <span class="badge bg-soft-secondary text-secondary font-monospace fs-10" title="Vendor Supplied Material">{{ __('production.vendor_material') }}</span>
                                    @endif

                                    @if($missingVendor)
                                        <span class="badge bg-danger text-white fs-10" title="Missing Subcontract Vendor Configuration"><i class="feather-alert-triangle me-1"></i>{{ __('production.vendor_missing') }}</span>
                                    @endif
                                    @if($qcHold)
                                        <span class="badge bg-warning text-dark fs-10" title="Subcontract Receipt Pending Quality Inspection"><i class="feather-clock me-1"></i>{{ __('production.qc_pending') }}</span>
                                    @endif
                                    @if($delayedVendor)
                                        <span class="badge bg-danger text-white fs-10" title="Vendor Return Overdue"><i class="feather-clock me-1"></i>{{ __('production.overdue') }}</span>
                                    @endif
                                </div>
                            @endif
                        </td>
                        <td>
                            <div class="d-flex flex-column">
                                <span class="fw-semibold text-dark">{{ $order->product->name }}</span>
                                <small class="text-muted font-monospace fs-10">{{ $order->product->sku }}</small>
                            </div>
                        </td>
                        <td class="text-center fw-semibold text-dark">{{ number_format($order->quantity_ordered, 2) }}</td>
                        <td class="text-center fw-bold text-success">{{ number_format($order->quantity_produced, 2) }}</td>
                        <td>
                            <div class="fs-12 text-dark">{{ $order->start_date->format('Y-m-d') }} &rarr; {{ $order->end_date->format('Y-m-d') }}</div>
                            @if($order->actual_start_date)
                                <div class="fs-11 text-info">{{ __('production.started') }}: {{ $order->actual_start_date->format('m-d H:i') }}</div>
                            @endif
                        </td>
                        <td>
                            @if($order->isDraft())
                                <span class="erp-badge-draft">{{ __('production.draft') }}</span>
                            @elseif($order->isLocked())
                                <span class="badge bg-soft-warning text-dark" title="{{ __('production.locked_order_note') }}"><i class="feather-lock me-1"></i>{{ __('production.locked') }}</span>
                            @elseif($order->isReleased())
                                <span class="erp-badge-pending">{{ __('production.released') }}</span>
                            @elseif($order->isInProgress())
                                <span class="badge bg-soft-info text-info">{{ __('production.in_progress') }}</span>
                            @elseif($order->isCompleted())
                                <span class="erp-badge-active">{{ __('production.completed') }}</span>
                            @elseif($order->isClosed())
                                <span class="badge bg-soft-dark text-dark">{{ __('production.closed') }}</span>
                            @elseif($order->isCancelled())
                                <span class="badge bg-soft-danger text-danger">{{ __('production.cancelled') }}</span>
                            @else
                                <span class="erp-badge-draft text-uppercase">{{ $order->status }}</span>
                            @endif
                        </td>
                        <td class="text-end">
                            <x-ui.action-dropdown :viewUrl="route('production.orders.show', $order->id)">
                                @if($order->isDraft() && !$order->materialsRequestedAndReserved())
                                    <li>
                                        <a href="{{ route('production.orders.edit', $order->id) }}" class="dropdown-item">
                                            <i class="feather-edit me-2 text-muted fs-12"></i>{{ __('production.edit_draft') }}
                                        </a>
                                    </li>
                                @endif
                            </x-ui.action-dropdown>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="text-center py-5 text-muted">
                            <i class="feather-package fs-24 d-block mb-2"></i>
                            {{ __('production.no_production_orders_found') }} <a href="{{ route('production.orders.create') }}" class="text-primary">{{ __('production.create_first_order') }}</a>
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </x-ui.odoo-form-ui>
    </div>

    {{-- Pagination --}}
    <x-ui.pagination :paginator="$orders" />
</div>
@endsection
