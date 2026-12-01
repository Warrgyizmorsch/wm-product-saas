@extends('layouts.duralux')

@section('title', __('projects.title') . ' | SaaS ERP')
@section('page-title', __('projects.title'))
@section('breadcrumb', __('projects.title'))

@include('modules.projects._panel-styles')

@push('styles')
    <style>
        .erp-single-panel {
            display: flex !important;
            flex-direction: column !important;
            min-height: calc(100vh - 180px) !important;
        }
        .table-responsive {
            position: relative;
        }
        .table-responsive:has(.dropdown.show) {
            overflow: visible !important;
        }
    </style>
@endpush

@push('scripts')
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const headerCheckbox = document.getElementById('check-all-projects');
            const rowCheckboxes = document.querySelectorAll('.project-checkbox');
            const bulkActionsToolbar = document.getElementById('bulk-actions-toolbar');
            const bulkActionsLabel = document.querySelector('#bulk-actions-toolbar .bulk-actions-label');

            function updateToolbarVisibility() {
                const selectedCount = document.querySelectorAll('.project-checkbox:checked').length;

                if (bulkActionsToolbar) {
                    bulkActionsToolbar.classList.toggle('d-none', selectedCount === 0);
                }
                if (bulkActionsLabel) {
                    bulkActionsLabel.textContent = @js(__('projects.selected_actions')) + ` (${selectedCount})`;
                }
            }

            if (headerCheckbox) {
                headerCheckbox.addEventListener('change', function () {
                    rowCheckboxes.forEach(cb => { cb.checked = headerCheckbox.checked; });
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
                    const selectedCheckboxes = document.querySelectorAll('.project-checkbox:checked');

                    if (selectedCheckboxes.length === 0) {
                        confirmAction(@js(__('projects.select_one_first')), null, {
                            title: @js(__('projects.no_selection')),
                            confirmButtonText: @js(__('projects.ok')),
                            confirmButtonClass: 'btn-primary'
                        });
                        return;
                    }

                    let title = '';
                    let confirmMessage = '';
                    let confirmText = '';
                    let variant = 'primary';

                    if (action === 'delete') {
                        title = @js(__('projects.delete_selected'));
                        confirmMessage = @js(__('projects.confirm_delete_selected')).replace(':count', selectedCheckboxes.length);
                        confirmText = @js(__('projects.delete'));
                        variant = 'danger';
                    }

                    confirmAction(
                        confirmMessage,
                        function () {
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

            document.querySelectorAll('#project-filter-form [data-ajax-url]').forEach(function (select) {
                if (!window.jQuery || !jQuery.fn.select2) {
                    return;
                }

                jQuery(select).select2({
                    theme: 'bootstrap-5',
                    width: '100%',
                    placeholder: select.getAttribute('data-placeholder') || '',
                    allowClear: true,
                    minimumInputLength: 2,
                    dropdownParent: jQuery(select).closest('.erp-filter-dropdown'),
                    ajax: {
                        url: select.getAttribute('data-ajax-url'),
                        dataType: 'json',
                        delay: 250,
                        data: function (params) {
                            return { q: params.term };
                        },
                        processResults: function (data) {
                            return { results: data.results };
                        },
                    },
                });
            });

            document.querySelectorAll('#project-filter-form [data-local-select2]').forEach(function (select) {
                if (!window.jQuery || !jQuery.fn.select2) {
                    return;
                }

                jQuery(select).select2({
                    theme: 'bootstrap-5',
                    width: '100%',
                    dropdownParent: jQuery(select).closest('.erp-filter-dropdown'),
                });
            });

            // Create Project Modal: Sales Order Selection & Auto-fill
            const soSelect = document.getElementById('modal_sales_order_id');
            const nameInput = document.getElementById('modal_project_name');

            if (soSelect && nameInput) {
                let isAutoFilled = !nameInput.value;

                function updateProjectNameFromSO() {
                    const selectedOption = soSelect.options[soSelect.selectedIndex];
                    const suggestedName = selectedOption ? selectedOption.getAttribute('data-suggested-name') : '';

                    if (suggestedName) {
                        if (isAutoFilled || !nameInput.value.trim()) {
                            nameInput.value = suggestedName;
                            isAutoFilled = true;
                        }
                    } else if (isAutoFilled) {
                        nameInput.value = '';
                        isAutoFilled = true;
                    }
                }

                soSelect.addEventListener('change', updateProjectNameFromSO);
                if (window.jQuery) {
                    jQuery(soSelect).on('change.select2 select2:select', updateProjectNameFromSO);
                }

                nameInput.addEventListener('input', function () {
                    isAutoFilled = false;
                });

                if (soSelect.value && !nameInput.value.trim()) {
                    updateProjectNameFromSO();
                }
            }

            @if (request()->filled('sales_order_id') || request()->boolean('create'))
                const createModalEl = document.getElementById('createProjectModal');
                if (createModalEl && window.bootstrap) {
                    bootstrap.Modal.getOrCreateInstance(createModalEl).show();
                }
            @endif
        });
    </script>
@endpush

@section('page-actions')
    @can('create', \App\Domains\Projects\Models\Project::class)
        <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#createProjectModal">
            <i class="feather-plus me-2"></i>{{ __('projects.new_project') }}
        </button>
    @endcan
@endsection

@section('content')
    <div class="erp-single-panel bg-white p-4 rounded-3 border">

        <!-- Toolbar: Sort, Filters -->
        <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
            <h5 class="fw-bold text-dark mb-0">
                <i class="feather-briefcase me-2 text-primary"></i>{{ __('projects.project_directory') }}
            </h5>
            <div class="d-flex flex-wrap gap-2 ms-auto">
                <div id="bulk-actions-toolbar" class="d-none">
                    <x-ui.bulk-actions :label="__('projects.selected_actions') . ' (0)'" id="bulk-actions-dropdown">
                        <button type="button" class="dropdown-item text-danger bulk-action-btn" data-action="delete">
                            <i class="feather-trash-2 me-2 text-danger"></i> {{ __('projects.delete_selected') }}
                        </button>
                    </x-ui.bulk-actions>
                </div>

                <form id="project-filter-form" method="GET" action="{{ route('projects.index') }}" class="d-inline">
                    <x-ui.filter :label="__('ui.filter')" offset="0, 5">
                        <h6 class="fw-bold text-dark fs-12 mb-3"><i class="feather-sliders me-1 text-primary"></i> {{ __('projects.filter_options') }}</h6>

                        <div class="mb-3">
                            <label for="projectFilterSearch" class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">{{ __('projects.search_keywords') }}</label>
                            <x-ui.odoo-form-ui type="input" id="projectFilterSearch" name="search" placeholder="{{ __('projects.search_placeholder') }}" value="{{ request('search') }}" />
                        </div>

                        <div class="mb-3">
                            <label for="projectFilterClient" class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">{{ __('projects.client') }}</label>
                            <x-ui.odoo-form-ui type="select" id="projectFilterClient" name="client_id"
                                :searchable="false" data-ajax-url="{{ route('projects.lookups.clients') }}"
                                data-placeholder="{{ __('projects.search_client_placeholder') }}">
                                @if ($selectedClient)
                                    <option value="{{ $selectedClient->id }}" selected>{{ $selectedClient->name }}</option>
                                @endif
                            </x-ui.odoo-form-ui>
                        </div>

                        <div class="mb-3">
                            <label for="projectFilterOwner" class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">{{ __('projects.owner') }}</label>
                            <x-ui.odoo-form-ui type="select" id="projectFilterOwner" name="owner_id"
                                :searchable="false" data-ajax-url="{{ route('projects.lookups.owners') }}"
                                data-placeholder="{{ __('projects.search_owner_placeholder') }}">
                                @if ($selectedOwner)
                                    <option value="{{ $selectedOwner->id }}" selected>{{ $selectedOwner->name }}</option>
                                @endif
                            </x-ui.odoo-form-ui>
                        </div>

                        <div class="mb-3">
                            <label for="projectFilterStatus" class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">{{ __('projects.status') }}</label>
                            <x-ui.odoo-form-ui type="select" id="projectFilterStatus" name="status" :searchable="false" data-local-select2="1">
                                <option value="">{{ __('projects.all_statuses') }}</option>
                                @foreach ($statuses as $status)
                                    <option value="{{ $status }}" @selected(request('status') === $status)>{{ __('projects.statuses.' . $status) }}</option>
                                @endforeach
                            </x-ui.odoo-form-ui>
                        </div>

                        <div class="mb-3">
                            <label for="projectFilterPriority" class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">{{ __('projects.priority') }}</label>
                            <x-ui.odoo-form-ui type="select" id="projectFilterPriority" name="priority" :searchable="false" data-local-select2="1">
                                <option value="">{{ __('projects.all_priorities') }}</option>
                                @foreach ($priorities as $priority)
                                    <option value="{{ $priority }}" @selected(request('priority') === $priority)>{{ __('projects.priorities.' . $priority) }}</option>
                                @endforeach
                            </x-ui.odoo-form-ui>
                        </div>

                        <div class="mb-3">
                            <span class="form-label fw-bold fs-11 text-uppercase text-muted mb-1 d-block">{{ __('projects.start_date') }} / {{ __('projects.end_date') }}</span>
                            <div class="d-flex gap-2">
                                <x-ui.odoo-form-ui type="input" inputType="date" id="projectFilterStartDate" name="start_date" aria-label="{{ __('projects.start_date') }}" value="{{ request('start_date') }}" />
                                <x-ui.odoo-form-ui type="input" inputType="date" id="projectFilterEndDate" name="end_date" aria-label="{{ __('projects.end_date') }}" value="{{ request('end_date') }}" />
                            </div>
                        </div>

                        <div class="d-flex gap-2 justify-content-end mt-4">
                            <a href="{{ route('projects.index') }}" class="btn btn-sm btn-light border">{{ __('projects.reset') }}</a>
                            <button type="submit" class="btn btn-sm btn-primary">{{ __('projects.apply_filters') }}</button>
                        </div>
                    </x-ui.filter>
                </form>

                <a href="{{ route('projects.export', request()->query()) }}" class="btn btn-primary">
                    <i class="feather-download me-2"></i>{{ __('projects.export') }}
                </a>
            </div>
        </div>

        <!-- Projects Table -->
        <div class="table-responsive">
            <x-ui.odoo-form-ui type="table">
                <thead>
                    <tr>
                        <th style="width: 3%" class="text-center">
                            <input type="checkbox" id="check-all-projects" class="form-check-input" aria-label="{{ __('projects.select_all', ['default' => 'Select all projects']) }}">
                        </th>
                        <x-table.sort-header column="code" label="{{ __('projects.code') }}" style="width: 12%" />
                        <x-table.sort-header column="name" label="{{ __('projects.name') }}" style="width: 20%" />
                        <x-table.sort-header column="client" label="{{ __('projects.client') }}" style="width: 15%" />
                        <x-table.sort-header column="owner" label="{{ __('projects.owner') }}" style="width: 13%" />
                        <x-table.sort-header column="priority" label="{{ __('projects.priority') }}" style="width: 10%" />
                        <x-table.sort-header column="status" label="{{ __('projects.status') }}" style="width: 10%" />
                        <x-table.sort-header column="start_date" label="{{ __('projects.start_date') }}" style="width: 8%" />
                        <x-table.sort-header column="end_date" label="{{ __('projects.end_date') }}" style="width: 9%" />
                        <th class="text-end fw-bold text-dark" style="width: 10%">{{ __('projects.actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($projects as $project)
                        <tr>
                            <td class="text-center">
                                <input type="checkbox" class="form-check-input project-checkbox" value="{{ $project->id }}" aria-label="{{ __('projects.select_project', ['default' => 'Select project']) }} {{ $project->project_code }}">
                            </td>
                            <td>
                                <a href="{{ route('projects.show', $project) }}" class="fw-bold text-primary hover-primary">
                                    {{ $project->project_code }}
                                </a>
                            </td>
                            <td>
                                <span class="fw-semibold text-dark">{{ $project->name }}</span>
                            </td>
                            <td class="fw-medium text-dark">{{ $project->customer?->name ?: '—' }}</td>
                            <td class="fw-medium text-dark">{{ $project->owner?->name ?: '—' }}</td>
                            <td>
                                <span class="badge {{ match($project->priority) {
                                    'Critical' => 'bg-soft-danger text-danger',
                                    'High' => 'bg-soft-warning text-warning',
                                    'Medium' => 'bg-soft-info text-info',
                                    default => 'bg-soft-dark text-dark',
                                } }} px-2 py-0.5 fs-11 fw-semibold">
                                    {{ $project->priority_label }}
                                </span>
                            </td>
                            <td>
                                @php
                                    $projectStatusVariant = match ($project->status) {
                                        'Draft' => 'secondary',
                                        'Active' => 'success',
                                        'On Hold' => 'warning',
                                        'Completed' => 'info',
                                        'Closed' => 'dark',
                                        'Cancelled' => 'danger',
                                        default => 'secondary',
                                    };
                                @endphp
                                <x-ui.badge variant="{{ $projectStatusVariant }}" soft class="px-2 py-0.5 fs-11 fw-semibold">
                                    {{ $project->status_label }}
                                </x-ui.badge>
                            </td>
                            <td class="fw-medium text-dark">{{ $project->start_date?->format('d/m/Y') ?: '—' }}</td>
                            <td class="fw-medium text-dark">{{ $project->end_date?->format('d/m/Y') ?: '—' }}</td>
                            <td class="text-end">
                                <x-ui.action-dropdown :viewUrl="route('projects.show', $project)">
                                    <li>
                                        <form method="POST" action="{{ route('projects.destroy', $project) }}" onsubmit="return confirmFormSubmit(event, @js(__('projects.confirm_delete')));">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="dropdown-item text-danger">
                                                <i class="feather-trash-2 me-2 text-danger fs-12"></i>{{ __('projects.delete') }}
                                            </button>
                                        </form>
                                    </li>
                                </x-ui.action-dropdown>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="10" class="text-center py-4 text-muted">
                                <i class="feather-info me-2 fs-16"></i>{{ __('projects.no_projects') }}
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </x-ui.odoo-form-ui>
        </div>

        <x-ui.pagination :currentPage="$projects->currentPage()" :totalPages="$projects->lastPage()" :totalResults="$projects->total()" :perPage="$projects->perPage()" />
    </div>

    @can('create', \App\Domains\Projects\Models\Project::class)
        <x-ui.modal id="createProjectModal" title="{{ __('projects.new_project') }}" size="md" :scrollable="true" :static="true" :showFooter="false">
            <form action="{{ route('projects.store') }}" method="POST">
                @csrf
                @php $isCreateReopen = old('_modal') === 'createProjectModal'; @endphp
                <input type="hidden" name="_modal" value="createProjectModal">
                <input type="hidden" name="owner_id" value="{{ $isCreateReopen ? old('owner_id', auth()->id()) : auth()->id() }}">
                <input type="hidden" name="start_date" value="{{ $isCreateReopen ? old('start_date', now()->format('Y-m-d')) : now()->format('Y-m-d') }}">
                <input type="hidden" name="priority" value="{{ $isCreateReopen ? old('priority', \App\Domains\Projects\Models\Project::PRIORITY_MEDIUM) : \App\Domains\Projects\Models\Project::PRIORITY_MEDIUM }}">
                <input type="hidden" name="status" value="{{ $isCreateReopen ? old('status', \App\Domains\Projects\Models\Project::STATUS_DRAFT) : \App\Domains\Projects\Models\Project::STATUS_DRAFT }}">

                <p class="text-muted fs-12 mb-3">{{ __('projects.code_auto_generated', ['code' => $nextCode]) }}</p>

                <x-ui.odoo-form-ui type="select" label="{{ __('projects.sales_order') }}" name="sales_order_id"
                    id="modal_sales_order_id" :searchable="true"
                    :helperText="__('projects.sales_order_help_text')"
                    :errorText="$isCreateReopen ? $errors->first('sales_order_id') : null">
                    <option value="">{{ __('projects.select_sales_order_placeholder') }}</option>
                    @foreach ($confirmedSalesOrders ?? [] as $so)
                        <option value="{{ $so->id }}"
                            data-suggested-name="{{ $so->customer ? $so->customer->name . ' - ' . $so->sales_order_number : 'Delivery: ' . $so->sales_order_number }}"
                            @selected(($isCreateReopen ? old('sales_order_id') : request('sales_order_id')) == $so->id)>
                            {{ $so->sales_order_number }}{{ $so->customer ? ' — ' . $so->customer->name : '' }} ({{ format_currency($so->total_amount) }})
                        </option>
                    @endforeach
                </x-ui.odoo-form-ui>

                <x-ui.odoo-form-ui type="input" label="{{ __('projects.project_name') }}" name="name"
                    id="modal_project_name" maxlength="255"
                    :value="$isCreateReopen ? old('name') : null" :required="true"
                    :errorText="$isCreateReopen ? $errors->first('name') : null" />

                <div class="d-flex gap-2 justify-content-end pt-3 border-top mt-4">
                    <button type="button" class="btn btn-light-brand" data-bs-dismiss="modal">{{ __('projects.cancel') }}</button>
                    <button type="submit" class="btn btn-primary px-4">
                        <i class="feather-check-circle me-2"></i>{{ __('projects.save_project') }}
                    </button>
                </div>
            </form>
        </x-ui.modal>
    @endcan

    {{-- Bulk Actions Hidden Form --}}
    <form id="bulk-action-form" action="{{ route('projects.bulk-action') }}" method="POST" style="display: none;">
        @csrf
        <div id="bulk-action-inputs-container"></div>
    </form>

    @include('modules.projects._modal-reopen-script')
@endsection
