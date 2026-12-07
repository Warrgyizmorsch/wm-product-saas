@extends('layouts.duralux')

@section('title', __('crm.quotations') . ' | SaaS ERP')
@section('page-title', __('crm.quotations'))
@section('breadcrumb', __('crm.crm') . ' / ' . __('crm.quotations'))

@section('page-actions')
    <div class="d-flex align-items-center gap-2">
        <x-ui.import-export-dropdown 
            type="quotations" 
            :can-import="false" 
            :can-download-template="false" 
            export-route="{{ route('crm.quotations.export') }}" />
    </div>
@endsection

@section('content')

    @php
        $sortBy = request('sort_by', 'quotation_date');
        $sortOrder = request('sort_order', 'desc');
    @endphp

    <div class="erp-single-panel">
        @if ($errors->any())
            <div class="alert alert-danger mb-3 alert-dismissible fade show fs-12 py-2" role="alert">
                <ul class="mb-0 ps-3 text-start">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close" style="padding: 0.75rem 1rem;"></button>
            </div>
        @endif
        
        <!-- Toolbar: Sort, Filters -->
        <div class="d-flex align-items-center mb-3">
            <h5 class="fw-bold text-dark mb-0">{{ __('crm.quotations_listing') }}</h5>
            <div class="d-flex gap-2 ms-auto">
                <!-- Custom Sort Component -->
                <x-ui.sort-dropdown :label="__('crm.sort')">
                    <a href="{{ request()->fullUrlWithQuery(['sort_by' => 'quotation_date', 'sort_order' => 'desc']) }}" class="dropdown-item {{ $sortBy === 'quotation_date' && $sortOrder === 'desc' ? 'active' : '' }}">
                        <span>{{ __('crm.quotation_date_latest') }}</span>
                    </a>
                    <a href="{{ request()->fullUrlWithQuery(['sort_by' => 'quotation_date', 'sort_order' => 'asc']) }}" class="dropdown-item {{ $sortBy === 'quotation_date' && $sortOrder === 'asc' ? 'active' : '' }}">
                        <span>{{ __('crm.quotation_date_oldest') }}</span>
                    </a>
                    <div class="dropdown-divider"></div>
                    <a href="{{ request()->fullUrlWithQuery(['sort_by' => 'quotation_number', 'sort_order' => 'asc']) }}" class="dropdown-item {{ $sortBy === 'quotation_number' && $sortOrder === 'asc' ? 'active' : '' }}">
                        <span>{{ __('crm.quotation_number_az') }}</span>
                    </a>
                    <a href="{{ request()->fullUrlWithQuery(['sort_by' => 'quotation_number', 'sort_order' => 'desc']) }}" class="dropdown-item {{ $sortBy === 'quotation_number' && $sortOrder === 'desc' ? 'active' : '' }}">
                        <span>{{ __('crm.quotation_number_za') }}</span>
                    </a>
                    <div class="dropdown-divider"></div>
                    <a href="{{ request()->fullUrlWithQuery(['sort_by' => 'total_amount', 'sort_order' => 'desc']) }}" class="dropdown-item {{ $sortBy === 'total_amount' && $sortOrder === 'desc' ? 'active' : '' }}">
                        <span>{{ __('crm.total_amount_high_low') }}</span>
                    </a>
                    <a href="{{ request()->fullUrlWithQuery(['sort_by' => 'total_amount', 'sort_order' => 'asc']) }}" class="dropdown-item {{ $sortBy === 'total_amount' && $sortOrder === 'asc' ? 'active' : '' }}">
                        <span>{{ __('crm.total_amount_low_high') }}</span>
                    </a>
                    <div class="dropdown-divider"></div>
                    <a href="{{ request()->fullUrlWithQuery(['sort_by' => 'customer_name', 'sort_order' => 'asc']) }}" class="dropdown-item {{ $sortBy === 'customer_name' && $sortOrder === 'asc' ? 'active' : '' }}">
                        <span>{{ __('crm.customer_name_az') }}</span>
                    </a>
                    <a href="{{ request()->fullUrlWithQuery(['sort_by' => 'customer_name', 'sort_order' => 'desc']) }}" class="dropdown-item {{ $sortBy === 'customer_name' && $sortOrder === 'desc' ? 'active' : '' }}">
                        <span>{{ __('crm.customer_name_za') }}</span>
                    </a>
                </x-ui.sort-dropdown>

                <!-- Custom Filter Component -->
                <form method="GET" action="{{ route('crm.quotations.index') }}" class="d-inline">
                    <x-ui.filter :label="__('crm.filter')" offset="0, 5">
                        <h6 class="fw-bold text-dark fs-12 mb-3"><i class="feather-sliders me-1 text-primary"></i> {{ __('crm.filter_options') }}</h6>
                        
                        <div class="mb-3">
                            <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">{{ __('crm.search_keywords') }}</label>
                            <x-ui.odoo-form-ui type="input" name="search" :placeholder="__('crm.search_quotation_placeholder')" value="{{ request('search') }}" />
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">{{ __('crm.status') }}</label>
                            <x-ui.odoo-form-ui type="select" name="status">
                                <option value="">{{ __('crm.all_statuses') }}</option>
                                @foreach([
                                    'Draft' => __('crm.status_draft'),
                                    'Pending Approval' => __('crm.status_pending_approval'),
                                    'Approved' => __('crm.status_approved'),
                                    'Sent' => __('crm.status_sent'),
                                    'Quotation Sent' => __('crm.status_quotation_sent'),
                                    'Accepted' => __('crm.status_accepted'),
                                    'Rejected' => __('crm.status_rejected'),
                                    'Quotation Rework' => __('crm.status_quotation_rework')
                                ] as $statusVal => $statusLabel)
                                    <option value="{{ $statusVal }}" {{ request('status') === $statusVal ? 'selected' : '' }}>{{ $statusLabel }}</option>
                                @endforeach
                            </x-ui.odoo-form-ui>
                        </div>

                        <div class="d-flex gap-2 justify-content-end mt-4">
                            <a href="{{ route('crm.quotations.index') }}" class="btn btn-sm btn-light border">{{ __('crm.reset') }}</a>
                            <button type="submit" class="btn btn-sm btn-primary">{{ __('crm.apply_filters') }}</button>
                        </div>
                    </x-ui.filter>
                </form>
            </div>
        </div>

        <!-- Quotations List Table -->
        <div class="table-responsive">
            <x-ui.odoo-form-ui type="table" id="quotationsTable">
                <thead>
                    <tr>
                        <th style="width: 3%" class="text-center">
                            <input type="checkbox" class="form-check-input">
                        </th>
                        <th>{{ __('crm.quotation_num_col') }}</th>
                        <th>{{ __('crm.customer') }}</th>
                        <th>{{ __('crm.date') }}</th>
                        <th>{{ __('crm.expiry_date') }}</th>
                        <th class="text-end">{{ __('crm.total_amount') }}</th>
                        <th class="ps-4">{{ __('crm.status') }}</th>
                        <th class="text-end pe-4">{{ __('crm.action') }}</th>
                    </tr>
                </thead>
                <tbody class="fs-13 text-dark">
                    @forelse ($quotations as $quotation)
                        <tr>
                            <td class="text-center">
                                <input type="checkbox" class="form-check-input">
                            </td>
                            <td class="fw-bold text-primary">
                                <a href="{{ route('crm.quotations.show', $quotation->id) }}">{{ $quotation->quotation_number }}</a>
                            </td>
                            <td>
                                <span class="fw-bold text-dark">{{ $quotation->prepared_for_name }}</span>
                            </td>
                            <td>{{ $quotation->quotation_date ? $quotation->quotation_date->format('d/m/Y') : '—' }}</td>
                            <td>{{ $quotation->expiry_date ? $quotation->expiry_date->format('d/m/Y') : '—' }}</td>
                            <td class="text-end fw-bold text-dark">{{ format_currency($quotation->total_amount) }}</td>
                            <td class="ps-4">
                                @php
                                    $displayStatus = $quotation->status;
                                    $badgeClass = 'bg-soft-secondary text-secondary';
                                    if ($quotation->status === 'Quotation Sent' || $quotation->status === 'Sent') $badgeClass = 'bg-soft-info text-info';
                                    elseif ($quotation->status === 'Approved') $badgeClass = 'bg-soft-success text-success';
                                    elseif ($quotation->status === 'Rejected') $badgeClass = 'bg-soft-danger text-danger';
                                    elseif ($quotation->status === 'Pending Approval') $badgeClass = 'bg-soft-warning text-warning';
                                    elseif ($quotation->status === 'Accepted') $badgeClass = 'bg-soft-primary text-primary';
                                    elseif ($quotation->status === 'Converted') $badgeClass = 'bg-soft-success text-success';
                                @endphp
                                <span class="badge {{ $badgeClass }} px-2 py-0.5 fs-11 fw-semibold">
                                    @if($displayStatus === 'Draft') {{ __('crm.status_draft') }}
                                    @elseif($displayStatus === 'Pending Approval') {{ __('crm.status_pending_approval') }}
                                    @elseif($displayStatus === 'Approved') {{ __('crm.status_approved') }}
                                    @elseif($displayStatus === 'Sent') {{ __('crm.status_sent') }}
                                    @elseif($displayStatus === 'Quotation Sent') {{ __('crm.status_quotation_sent') }}
                                    @elseif($displayStatus === 'Accepted') {{ __('crm.status_accepted') }}
                                    @elseif($displayStatus === 'Pending') {{ __('crm.status_pending') }}
                                    @elseif($displayStatus === 'Converted') {{ __('crm.status_converted') }}
                                    @elseif($displayStatus === 'Rejected') {{ __('crm.status_rejected') }}
                                    @elseif($displayStatus === 'Quotation Rework') {{ __('crm.status_quotation_rework') }}
                                    @else {{ $displayStatus }}
                                    @endif
                                </span>
                                @include('modules.crm.quotations.partials.approval-info', ['quotation' => $quotation])
                                @if ($quotation->status === 'Rejected' && $quotation->rejection_reason)
                                    <small class="d-block text-danger fs-11 mt-1 text-truncate" style="max-width: 180px;" title="{{ __('crm.rejection_reason_label') }}: {{ $quotation->rejection_reason }}" data-bs-toggle="tooltip">
                                        <i class="feather-alert-circle me-1"></i>{{ $quotation->rejection_reason }}
                                    </small>
                                @endif
                            </td>
                            <td class="text-end pe-4">
                                <div class="d-inline-flex gap-2 align-items-center justify-content-end">
                                    @if ($quotation->salesOrder)
                                        <a href="{{ route('sales.orders.show', $quotation->salesOrder->id) }}" class="action-dropdown-btn" title="View Sales Order ({{ $quotation->salesOrder->sales_order_number }})" data-bs-toggle="tooltip" style="color: #0284c7; border-color: #bae6fd; background-color: #e0f2fe; text-decoration: none;">
                                            <i class="feather-shopping-bag"></i>
                                        </a>
                                    @elseif ($quotation->status === 'Accepted')
                                        @php
                                            // Check if quotation or its deal/lead is already converted/linked to an ERP customer
                                            $deal = $quotation->crmDeal;
                                            $hasCustomer = !empty($deal?->account?->customer_id)
                                                || !empty($quotation->crmAccount?->customer_id)
                                                || !empty($quotation->account?->customer_id)
                                                || !empty($quotation->customer);
                                        @endphp
                                        @if (!$hasCustomer)
                                            <a href="{{ $quotation->crm_deal_id ? route('crm.deals.showConvertForm', $quotation->crm_deal_id) : route('crm.quotations.showConvertForm', $quotation->id) }}" class="action-dropdown-btn" title="{{ __('crm.convert_to_customer') }}" data-bs-toggle="tooltip" style="color: #d97706; border-color: #fde68a; background-color: #fef3c7; text-decoration: none;">
                                                <i class="feather-user-check"></i>
                                            </a>
                                        @else
                                            <a href="{{ route('sales.orders.create', ['quotation_id' => $quotation->id]) }}" class="action-dropdown-btn" title="{{ __('crm.convert_to_sales_order') }}" data-bs-toggle="tooltip" style="color: #6366f1; border-color: #c7d2fe; background-color: #e0e7ff; text-decoration: none;">
                                                <i class="feather-shopping-cart"></i>
                                            </a>
                                        @endif
                                    @endif

                                    <x-ui.action-dropdown :viewUrl="route('crm.quotations.show', $quotation->id)">
                                        @if ($quotation->lead_id && $quotation->status !== 'Accepted')
                                            <li>
                                                <a href="{{ route('crm.leads.show', ['lead' => $quotation->lead_id, 'edit_quotation' => 1, 'active_quotation_id' => $quotation->id]) }}" class="dropdown-item">
                                                    <i class="feather-edit me-2 text-muted fs-12"></i>{{ __('crm.edit_quotation') }}
                                                </a>
                                            </li>
                                        @endif

                                        @if ($quotation->status === 'Pending Approval')
                                            <li>
                                                <form action="{{ route('crm.quotations.approve', $quotation->id) }}" method="POST" class="d-inline">
                                                    @csrf
                                                    <button type="submit" class="dropdown-item text-success">
                                                        <i class="feather-check me-2 text-success fs-12"></i>{{ __('crm.approve') }}
                                                    </button>
                                                </form>
                                            </li>
                                            <li>
                                                <button type="button" class="dropdown-item text-danger" onclick="openRejectModal('{{ route('crm.quotations.reject', $quotation->id) }}', '{{ $quotation->quotation_number }}')">
                                                    <i class="feather-x me-2 text-danger fs-12"></i>{{ __('crm.reject') }}
                                                </button>
                                            </li>
                                        @endif

                                        <li><hr class="dropdown-divider"></li>
                                        <li>
                                            <form action="{{ route('crm.quotations.destroy', $quotation->id) }}" method="POST" id="deleteQuoIndexForm_{{ $quotation->id }}">
                                                @csrf
                                                @method('DELETE')

                                                <button type="button" class="dropdown-item text-danger" onclick="confirmAction({ title: '{{ __('crm.delete_quotation') }}', message: '{{ __('crm.delete_quotation_confirm') }}', variant: 'danger', confirmText: '{{ __('crm.delete_quotation') }}' }, function() { document.getElementById('deleteQuoIndexForm_{{ $quotation->id }}').submit(); })">
                                                    <i class="feather-trash-2 me-2 text-danger fs-12"></i>{{ __('crm.delete_quotation') }}
                                                </button>
                                            </form>
                                        </li>
                                    </x-ui.action-dropdown>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="text-center py-5 text-muted">
                                <i class="feather-file-text fs-1 mb-2 d-block"></i>
                                {{ __('crm.no_quotations_found') }}
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </x-ui.odoo-form-ui>
        </div>

        <div class="pt-3">
            <x-ui.pagination 
                :currentPage="$quotations->currentPage()" 
                :totalPages="$quotations->lastPage()" 
                :totalResults="$quotations->total()" 
                :perPage="$quotations->perPage()" />
        </div>
    </div>
@endsection

@push('styles')
    <!-- Select2 Theme Styles -->
    <link class="select2-css" rel="stylesheet" href="{{ asset('assets/vendors/css/select2.min.css') }}">
    <link class="select2-css" rel="stylesheet" href="{{ asset('assets/vendors/css/select2-theme.min.css') }}">
    <style>
        /* Make select2 container compact for table layout */
        .select2-container--bootstrap-5 .select2-selection--single {
            padding: 2px 8px;
            height: auto;
            font-size: 11px;
            font-weight: 600;
        }
        /* Ensure status dropdown inside table has a fixed minimum width */
        .status-select + .select2-container {
            min-width: 160px !important;
            width: 160px !important;
        }
    </style>
@endpush

@push('scripts')
    <!-- Select2 Scripts -->
    <script src="{{ asset('assets/vendors/js/select2.min.js') }}"></script>
    <script src="{{ asset('assets/vendors/js/select2-active.min.js') }}"></script>
    <script>
        $(function () {
            // Auto submit status forms when changed in Select2
            $('.status-select').on('change', function() {
                $(this).closest('form').submit();
            });
        });

        function openRejectModal(actionUrl, quotationNumber = '') {
            $('#rejectQuotationForm').attr('action', actionUrl);
            if (quotationNumber) {
                $('#rejectModalQuotationNumber').text('(' + quotationNumber + ')');
            } else {
                $('#rejectModalQuotationNumber').text('');
            }
            $('#rejectionReasonInput').val('');
            const modalEl = document.getElementById('rejectQuotationModal');
            let modal = bootstrap.Modal.getInstance(modalEl);
            if (!modal) {
                modal = new bootstrap.Modal(modalEl);
            }
            modal.show();
        }
    </script>

    <!-- Rejection Reason Modal -->
    <div class="modal fade" id="rejectQuotationModal" tabindex="-1" aria-labelledby="rejectQuotationModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content border-0 shadow-lg rounded-3">
                <form id="rejectQuotationForm" method="POST" action="">
                    @csrf
                    <div class="modal-header bg-soft-danger text-danger border-bottom-0">
                        <h5 class="modal-title fw-bold" id="rejectQuotationModalLabel">
                            <i class="feather-x-circle me-2"></i>{{ __('crm.reject_quotation') }} <span id="rejectModalQuotationNumber" class="text-dark"></span>
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body p-4">
                        <p class="text-muted fs-12 mb-3">{{ __('crm.reject_quotation_subtext') }}</p>
                        
                        <div class="mb-3 text-start">
                            <label for="rejectionReasonInput" class="form-label fw-bold text-dark fs-12 mb-1">{{ __('crm.rejection_reason_label') }} <span class="text-danger">*</span></label>
                            <textarea class="form-control" id="rejectionReasonInput" name="rejection_reason" rows="4" placeholder="{{ __('crm.rejection_reason_placeholder') }}" required></textarea>
                        </div>
                    </div>
                    <div class="modal-footer bg-light border-top-0 px-4 py-3">
                        <button type="button" class="btn btn-light btn-sm border text-uppercase fs-11 fw-bold" data-bs-dismiss="modal">{{ __('crm.cancel') }}</button>
                        <button type="submit" class="btn btn-danger btn-sm px-4 fw-bold text-uppercase fs-11" style="background-color: #ea580c; border-color: #ea580c;">
                            <i class="feather-x-circle me-1"></i> {{ __('crm.confirm_rejection') }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
@endpush
