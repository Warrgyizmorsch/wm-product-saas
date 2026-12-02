@extends('layouts.duralux')

@section('title', __('purchase.create_rfq') . ' | SaaS ERP')
@section('page-title', __('purchase.new_rfq'))
@section('breadcrumb')
    <a href="{{ route('purchase.rfqs.index') }}">{{ __('purchase.rfqs') }}</a> &gt; {{ __('purchase.create') }}
@endsection

@push('styles')
    <!-- Select2 Theme Styles -->
    <link rel="stylesheet" href="{{ asset('assets/vendors/css/select2.min.css') }}">
    <link rel="stylesheet" href="{{ asset('assets/vendors/css/select2-theme.min.css') }}">
    <style>
        .select2-container--bootstrap-5 .select2-selection--multiple .select2-selection__choice {
            background-color: #714B67 !important;
            color: #fff !important;
            border: none !important;
            font-size: 11px !important;
            font-weight: 600 !important;
        }
        .select2-container--bootstrap-5 .select2-selection--multiple .select2-selection__choice__remove {
            color: #fff !important;
            border-right: 1px solid rgba(255, 255, 255, 0.2) !important;
            margin-right: 5px !important;
        }
        .select2-container--bootstrap-5 .select2-selection--multiple .select2-selection__choice__remove:hover {
            background-color: rgba(255, 255, 255, 0.2) !important;
        }
        .selected-vendors-badges .badge {
            background-color: #f1eef1 !important;
            color: #714B67 !important;
            border: 1px solid #e1d6df !important;
            font-weight: 600;
        }
    </style>
@endpush

@section('content')
    <div class="row text-dark">
        <div class="col-12">
            <!-- Professional Flat Form Sheet -->
            <div class="card border-0 shadow-sm p-4 p-md-5 bg-white">
                <form action="{{ route('purchase.rfqs.store') }}" method="POST" id="createRfqForm" class="odoo-sheet">
                    @csrf

                    <!-- Top header bar -->
                    <div class="d-flex justify-content-between align-items-center mb-4 pb-2 border-bottom flex-wrap gap-2">
                        <div>
                            <h4 class="fw-bold text-dark mb-0">{{ __('purchase.create_rfq') }}</h4>
                            <small class="text-muted fs-12">{{ __('purchase.create_rfq_help') }}</small>
                        </div>
                    </div>

                    <div class="row g-4 fs-13 text-dark">
                        <!-- Left Column -->
                        <div class="col-md-6 border-end">
                            <h6 class="fw-bold text-primary mb-3">{{ __('purchase.general_information') }}</h6>

                            <x-ui.odoo-form-ui type="input" label="{{ __('purchase.rfq_date') }}" name="rfq_date" inputType="date" :value="old('rfq_date', date('Y-m-d'))" required="true" />
                            
                            <x-ui.odoo-form-ui type="select" label="{{ __('purchase.source_requisition') }}" name="purchase_requisition_id" id="requisitionSelect" class="select2-simple">
                                <option value="">{{ __('purchase.select_approved_pr') }}</option>
                                @foreach($requisitions as $pr)
                                    <option value="{{ $pr->id }}" @selected($selectedRequisitionId == $pr->id)>
                                        {{ $pr->requisition_number }} (Requested by: {{ $pr->requester?->name ?? '—' }})
                                    </option>
                                @endforeach
                            </x-ui.odoo-form-ui>
                        </div>

                        <!-- Right Column -->
                        <div class="col-md-6">
                            <h6 class="fw-bold text-primary mb-3">{{ __('purchase.additional_details') }}</h6>
                            <x-ui.odoo-form-ui type="textarea" label="{{ __('purchase.notes') }}" name="notes" rows="6" placeholder="{{ __('purchase.notes_placeholder_rfq') }}">{{ old('notes') }}</x-ui.odoo-form-ui>
                        </div>
                    </div>

                    <!-- Line Items Section -->
                    <div class="mt-5">
                        <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                            <h5 class="fw-bold text-dark mb-0"><i class="feather-layers text-primary me-2"></i>{{ __('purchase.inquiry_line_items') }}</h5>
                            
                            <!-- Bulk Supplier Assignment controls -->
                            <div class="d-flex align-items-center gap-2 bg-light p-2 rounded border shadow-sm">
                                <span class="fs-12 fw-bold text-muted text-uppercase me-1"><i class="feather-truck text-primary me-1"></i>{{ __('purchase.bulk_supplier') }}</span>
                                <div style="width: 220px;">
                                    <select id="bulkSupplierSelect" class="form-select form-select-sm fw-semibold select2-simple">
                                        <option value="">{{ __('purchase.select_supplier') }}</option>
                                        @foreach($vendors as $v)
                                            <option value="{{ $v->id }}">{{ $v->name }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <button type="button" class="btn btn-sm btn-primary px-3 fw-bold d-flex align-items-center gap-1" id="bulkAddSupplierBtn" style="background-color: #714B67; border-color: #714B67;">
                                    <i class="feather-user-plus fs-12"></i> {{ __('purchase.add') }}
                                </button>
                                <button type="button" class="btn btn-sm btn-soft-danger px-3 fw-bold d-flex align-items-center gap-1" id="bulkRemoveSupplierBtn">
                                    <i class="feather-user-minus fs-12"></i> {{ __('purchase.remove') }}
                                </button>
                            </div>
                        </div>

                        <div class="table-responsive border rounded shadow-sm">
                            <table class="odoo-table mb-0" id="rfqItemsTable" style="table-layout: fixed; width: 100%;">
                                <thead class="bg-light">
                                    <tr>
                                        <th style="width: 4%;" class="text-center">
                                            <input type="checkbox" id="selectAllItems" class="form-check-input">
                                        </th>
                                        <th style="width: 32%">{{ __('purchase.product') }} <span class="text-danger">*</span></th>
                                        <th style="width: 30%">{{ __('purchase.assigned_suppliers') }} <span class="text-danger">*</span></th>
                                        <th class="text-end" style="width: 14%">{{ __('purchase.quantity') }} <span class="text-danger">*</span></th>
                                        <th class="text-end" style="width: 15%">{{ __('purchase.est_cost_rs') }} ({{ active_currency_symbol() }})</th>
                                        <th class="text-center" style="width: 5%"></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <!-- Prefilled items if linked to PR -->
                                    @forelse($prefilledItems as $index => $item)
                                        <tr class="item-row" data-index="{{ $index }}">
                                            <td class="text-center">
                                                <input type="checkbox" class="form-check-input row-item-checkbox">
                                            </td>
                                            <td>
                                                <select name="items[{{ $index }}][product_id]" required class="odoo-table-select product-select select2-simple">
                                                    <option value="">{{ __('purchase.select_product') }}</option>
                                                    @foreach($products as $p)
                                                        <option value="{{ $p->id }}" data-cost="{{ round(convert_from_base((float)($p->unit_cost ?? 0.00)), 2) }}" data-vendor="{{ $p->preferred_vendor_id }}" @selected($item['product_id'] == $p->id)>{!! htmlspecialchars_decode($p->name) !!} ({{ $p->sku ?: __('purchase.no_sku') }})</option>
                                                    @endforeach
                                                </select>
                                            </td>
                                            <td>
                                                <div class="d-flex align-items-center w-100 px-1">
                                                    <div class="selected-vendors-badges d-flex flex-wrap gap-1 align-items-center" style="flex-grow: 1;">
                                                        <!-- Badges get rendered here dynamically via JS -->
                                                    </div>
                                                    <select name="items[{{ $index }}][vendor_ids][]" class="vendor-hidden-select d-none" multiple required>
                                                        @foreach($vendors as $v)
                                                            <option value="{{ $v->id }}" @selected(isset($item['vendor_id']) && $item['vendor_id'] == $v->id)>{{ $v->name }}</option>
                                                        @endforeach
                                                    </select>
                                                </div>
                                            </td>
                                            <td>
                                                <input type="number" name="items[{{ $index }}][quantity]" class="odoo-table-input text-end qty-input" step="0.0001" min="0.0001" required value="{{ (float)$item['quantity'] }}" placeholder="0.00">
                                            </td>
                                            <td>
                                                <input type="number" name="items[{{ $index }}][estimated_cost]" class="odoo-table-input text-end cost-input" step="0.01" min="0" value="{{ $item['estimated_cost'] }}" placeholder="0.00">
                                            </td>
                                            <td class="text-center">
                                                <button type="button" class="btn btn-sm btn-link text-danger remove-row-btn p-1 border-0"><i class="feather-trash-2 fs-14"></i></button>
                                            </td>
                                        </tr>
                                    @empty
                                        <tr class="item-row" data-index="0">
                                            <td class="text-center">
                                                <input type="checkbox" class="form-check-input row-item-checkbox">
                                            </td>
                                            <td>
                                                <select name="items[0][product_id]" required class="odoo-table-select product-select select2-simple">
                                                    <option value="">{{ __('purchase.select_product') }}</option>
                                                    @foreach($products as $p)
                                                        <option value="{{ $p->id }}" data-cost="{{ round(convert_from_base((float)($p->unit_cost ?? 0.00)), 2) }}" data-vendor="{{ $p->preferred_vendor_id }}">{!! htmlspecialchars_decode($p->name) !!} ({{ $p->sku ?: __('purchase.no_sku') }})</option>
                                                    @endforeach
                                                </select>
                                            </td>
                                            <td>
                                                <div class="d-flex align-items-center w-100 px-1">
                                                    <div class="selected-vendors-badges d-flex flex-wrap gap-1 align-items-center" style="flex-grow: 1;">
                                                        <!-- Badges get rendered here dynamically via JS -->
                                                    </div>
                                                    <select name="items[0][vendor_ids][]" class="vendor-hidden-select d-none" multiple required>
                                                        @foreach($vendors as $v)
                                                            <option value="{{ $v->id }}">{{ $v->name }}</option>
                                                        @endforeach
                                                    </select>
                                                </div>
                                            </td>
                                            <td>
                                                <input type="number" name="items[0][quantity]" class="odoo-table-input text-end qty-input" step="0.0001" min="0.0001" required placeholder="0.00">
                                            </td>
                                            <td>
                                                <input type="number" name="items[0][estimated_cost]" class="odoo-table-input text-end cost-input" step="0.01" min="0" placeholder="0.00">
                                            </td>
                                            <td class="text-center">
                                                <button type="button" class="btn btn-sm btn-link text-danger remove-row-btn p-1 border-0" disabled><i class="feather-trash-2 fs-14"></i></button>
                                            </td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                        <div class="mt-3">
                            <button type="button" class="btn btn-sm btn-soft-primary px-3 fw-bold" id="addRowBtn">
                                <i class="feather-plus me-1"></i> {{ __('purchase.add_line') }}
                            </button>
                        </div>
                    </div>

                    <!-- Bottom Action Buttons (like Lead form) -->
                    <div class="d-flex align-items-center justify-content-end gap-2 mt-4 pt-3 border-top">
                        <x-ui.button href="{{ route('purchase.rfqs.index') }}" variant="light" class="border px-4 py-2 fs-13">
                            {{ __('purchase.cancel') }}
                        </x-ui.button>
                        <x-ui.button type="submit" variant="primary" icon="feather-save" class="px-4 py-2 fs-13 fw-bold shadow-sm">
                            {{ __('purchase.save_rfq') }}
                        </x-ui.button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Row Template for Dynamic Lines -->
    <template id="rowTemplate">
        <tr class="item-row" data-index="__INDEX__">
            <td class="text-center">
                <input type="checkbox" class="form-check-input row-item-checkbox">
            </td>
            <td>
                <select name="items[__INDEX__][product_id]" class="odoo-table-select product-select select2-simple" required>
                    <option value="">{{ __('purchase.select_product') }}</option>
                    @foreach($products as $p)
                        <option value="{{ $p->id }}" data-cost="{{ round(convert_from_base((float)($p->unit_cost ?? 0.00)), 2) }}" data-vendor="{{ $p->preferred_vendor_id }}">{!! htmlspecialchars_decode($p->name) !!} ({{ $p->sku ?: __('purchase.no_sku') }})</option>
                    @endforeach
                </select>
            </td>
            <td>
                <div class="d-flex align-items-center w-100 px-1">
                    <div class="selected-vendors-badges d-flex flex-wrap gap-1 align-items-center" style="flex-grow: 1;">
                        <!-- Badges get rendered here dynamically via JS -->
                    </div>
                    <select name="items[__INDEX__][vendor_ids][]" class="vendor-hidden-select d-none" multiple required>
                        @foreach($vendors as $v)
                            <option value="{{ $v->id }}">{{ $v->name }}</option>
                        @endforeach
                    </select>
                </div>
            </td>
            <td>
                <input type="number" name="items[__INDEX__][quantity]" class="odoo-table-input text-end qty-input" step="0.0001" min="0.0001" required placeholder="0.00">
            </td>
            <td>
                <input type="number" name="items[__INDEX__][estimated_cost]" class="odoo-table-input text-end cost-input" step="0.01" min="0" placeholder="0.00">
            </td>
            <td class="text-center">
                <button type="button" class="btn btn-sm btn-link text-danger remove-row-btn p-1 border-0"><i class="feather-trash-2 fs-14"></i></button>
            </td>
        </tr>
    </template>
@endsection

@push('scripts')
    <!-- Select2 Vendor Scripts -->
    <script src="{{ asset('assets/vendors/js/select2.min.js') }}"></script>
    <script src="{{ asset('assets/vendors/js/select2-active.min.js') }}"></script>
    <script>
        $(document).ready(function() {
            // Initialize select2
            function initSelect2(context) {
                $(context).find('.select2-simple').select2({
                    theme: 'bootstrap-5',
                    width: '100%'
                });
            }
            initSelect2(document);

            // Function to update the displayed badges from hidden select values
            function updateBadgeDisplay(row) {
                const $row = $(row);
                const $select = $row.find('.vendor-hidden-select');
                const $badgeContainer = $row.find('.selected-vendors-badges');
                const $inlineSelect = $badgeContainer.find('.inline-vendor-select');
                if ($inlineSelect.length && $inlineSelect.data('select2')) {
                    $inlineSelect.select2('destroy');
                }
                $badgeContainer.empty();
                
                const selectedOptions = $select.find('option:selected');
                if (selectedOptions.length === 0) {
                    $badgeContainer.html('<span class="text-muted fs-11 italic me-2">{{ __('purchase.no_supplier') }}</span>');
                } else {
                    $badgeContainer.removeClass('p-1 rounded border border-danger bg-soft-danger');
                    selectedOptions.each(function() {
                        const id = $(this).val();
                        const name = $(this).text();
                        $badgeContainer.append(`
                            <span class="badge d-inline-flex align-items-center gap-1 border me-1 mb-1" style="background-color: #f1eef1; color: #714B67; border-color: #e1d6df; padding: 4px 8px; line-height: 1.2;" title="${name}">
                                ${name}
                                <span class="remove-vendor-btn cursor-pointer fw-bold text-danger ms-1" data-vendor-id="${id}" style="font-size: 13px; line-height: 1;">&times;</span>
                            </span>
                        `);
                    });
                }
                
                // Add the plus badge at the end of the badge list
                $badgeContainer.append(`
                    <span class="badge bg-light text-secondary border cursor-pointer edit-item-vendors-btn py-1 mb-1" style="line-height: 1.2;" title="{{ __('purchase.add') }}">
                        <i class="feather-plus me-0.5"></i> {{ __('purchase.add') }}
                    </span>
                `);
            }

            // Run on initial static rows
            $('#rfqItemsTable tbody tr.item-row').each(function() {
                updateBadgeDisplay(this);
            });

            // Handle product cost pre-filling and auto vendor pre-filling
            $(document).on('change', '.product-select', function() {
                const option = this.options[this.selectedIndex];
                const cost = parseFloat($(option).attr('data-cost')) || 0.00;
                const vendorId = $(option).attr('data-vendor');
                
                const $row = $(this).closest('tr');
                $row.find('.cost-input').val(cost.toFixed(2));
                
                const $select = $row.find('.vendor-hidden-select');
                if (vendorId) {
                    $select.val([vendorId]);
                } else {
                    $select.val([]);
                }
                updateBadgeDisplay($row);
            });

            // Dynamic items table rows
            let rowIdx = {{ count($prefilledItems) > 0 ? count($prefilledItems) : 1 }};

            function addRow(data = null) {
                let html = $('#rowTemplate').html();
                html = html.replace(/__INDEX__/g, rowIdx);
                
                const $newTr = $(html);
                $('#rfqItemsTable tbody').append($newTr);
                initSelect2($newTr);

                if (data) {
                    $newTr.find('.product-select').val(data.product_id).trigger('change.select2');
                    $newTr.find('.qty-input').val(data.quantity.toFixed(4));
                    $newTr.find('.cost-input').val(data.estimated_cost.toFixed(2));
                    
                    const $select = $newTr.find('.vendor-hidden-select');
                    if (data.vendor_id) {
                        $select.val([data.vendor_id]);
                    } else {
                        $select.val([]);
                    }
                }
                
                updateBadgeDisplay($newTr);
                rowIdx++;
                updateRemoveRowButtons();
            }

            $('#addRowBtn').on('click', function() {
                addRow();
            });

            // Requisition Change listener -> Pull items via AJAX
            $('#requisitionSelect').on('change', function() {
                const reqId = $(this).val();
                if (!reqId) {
                    return;
                }

                $.ajax({
                    url: '{{ route("purchase.rfqs.get-requisition-items") }}',
                    method: 'GET',
                    data: { requisition_id: reqId },
                    success: function(response) {
                        if (response.success) {
                            $('#rfqItemsTable tbody').empty();
                            rowIdx = 0;

                            if (response.items.length === 0) {
                                addRow();
                                return;
                            }

                            response.items.forEach(function(item) {
                                addRow(item);
                            });
                        }
                    },
                    error: function(xhr) {
                        console.error('Error loading PR items:', xhr);
                    }
                });
            });

            // Remove row button click
            $(document).on('click', '.remove-row-btn', function() {
                $(this).closest('tr').remove();
                updateRemoveRowButtons();
            });

            function updateRemoveRowButtons() {
                const rowCount = $('#rfqItemsTable tbody tr').length;
                if (rowCount <= 1) {
                    $('.remove-row-btn').prop('disabled', true);
                } else {
                    $('.remove-row-btn').prop('disabled', false);
                }
            }

            updateRemoveRowButtons(); // run on load

            // --- Inline Vendor Selection via Dropdown (replaces Modal) ---
            $(document).on('click', '.edit-item-vendors-btn', function(e) {
                e.stopPropagation();
                const $row = $(this).closest('tr');
                const $select = $row.find('.vendor-hidden-select');
                const currentVals = $select.val() || [];
                
                // Build dropdown options containing non-selected vendors
                let optionsHtml = '<option value="">{{ __('purchase.choose') }}</option>';
                let availableCount = 0;
                $select.find('option').each(function() {
                    const id = $(this).val();
                    const name = $(this).text();
                    if (!currentVals.includes(id)) {
                        optionsHtml += `<option value="${id}">${name}</option>`;
                        availableCount++;
                    }
                });
                
                const $dropdown = $(`
                    <select class="inline-vendor-select form-select form-select-sm border" data-no-search style="font-size: 11px; padding: 2px 4px; border-radius: 4px; width: 130px; height: 24px; vertical-align: middle; background-color: #fff; color: #333;">
                        ${optionsHtml}
                    </select>
                `);
                
                $(this).replaceWith($dropdown);
                if (typeof $.fn.select2 === 'function' && availableCount > 5) {
                    $dropdown.select2({
                        theme: 'bootstrap-5',
                        width: '190px',
                        selectionCssClass: 'erp-s2-sm',
                        dropdownCssClass: 'erp-s2-sm-dropdown',
                        minimumResultsForSearch: 0,
                        placeholder: '{{ __('purchase.choose') }}'
                    });
                    $dropdown.on('select2:close', function() {
                        setTimeout(() => {
                            if ($row.find('.inline-vendor-select').length) {
                                updateBadgeDisplay($row);
                            }
                        }, 50);
                    });
                    $dropdown.select2('open');
                } else {
                    $dropdown.focus();
                }
            });

            // Handle dropdown change event to add supplier
            $(document).on('change', '.inline-vendor-select', function() {
                const $row = $(this).closest('tr');
                const $select = $row.find('.vendor-hidden-select');
                const selectedVal = $(this).val();
                
                if (selectedVal) {
                    let currentVals = $select.val() || [];
                    if (!currentVals.includes(selectedVal)) {
                        currentVals.push(selectedVal);
                        $select.val(currentVals);
                    }
                }
                updateBadgeDisplay($row);
            });

            // Revert back to normal display when losing focus (plain select only)
            $(document).on('blur', '.inline-vendor-select', function() {
                if ($(this).data('select2')) {
                    return;
                }
                const $row = $(this).closest('tr');
                setTimeout(() => {
                    if ($row.find('.inline-vendor-select').length) {
                        updateBadgeDisplay($row);
                    }
                }, 150);
            });

            // Handle clicking 'x' on a vendor badge to remove it
            $(document).on('click', '.remove-vendor-btn', function(e) {
                e.stopPropagation();
                const $row = $(this).closest('tr');
                const $select = $row.find('.vendor-hidden-select');
                const vendorIdToRemove = $(this).attr('data-vendor-id');
                
                let currentVals = $select.val() || [];
                currentVals = currentVals.filter(id => id != vendorIdToRemove);
                
                $select.val(currentVals);
                updateBadgeDisplay($row);
            });

            // --- Bulk Action Events ---
            // Select All Checkbox
            $('#selectAllItems').on('change', function() {
                const isChecked = $(this).prop('checked');
                $('.row-item-checkbox').prop('checked', isChecked);
            });

            $(document).on('change', '.row-item-checkbox', function() {
                const total = $('.row-item-checkbox').length;
                const checked = $('.row-item-checkbox:checked').length;
                $('#selectAllItems').prop('checked', total === checked);
            });

            // Bulk Add Supplier
            $('#bulkAddSupplierBtn').on('click', function() {
                const selectedVendorId = $('#bulkSupplierSelect').val();
                if (!selectedVendorId) {
                    showAppToast('warning', '{{ __('purchase.js_select_supplier_first') }}');
                    return;
                }

                const checkedRows = $('.row-item-checkbox:checked');
                if (checkedRows.length === 0) {
                    showAppToast('warning', '{{ __('purchase.js_select_checkboxes') }}');
                    return;
                }

                checkedRows.each(function() {
                    const $row = $(this).closest('tr');
                    const $select = $row.find('.vendor-hidden-select');
                    let currentVals = $select.val() || [];
                    
                    if (!currentVals.includes(selectedVendorId)) {
                        currentVals.push(selectedVendorId);
                        $select.val(currentVals);
                        updateBadgeDisplay($row);
                    }
                });
            });

            // Bulk Remove Supplier
            $('#bulkRemoveSupplierBtn').on('click', function() {
                const selectedVendorId = $('#bulkSupplierSelect').val();
                if (!selectedVendorId) {
                    showAppToast('warning', '{{ __('purchase.js_select_supplier_first') }}');
                    return;
                }

                const checkedRows = $('.row-item-checkbox:checked');
                if (checkedRows.length === 0) {
                    showAppToast('warning', '{{ __('purchase.js_select_checkboxes') }}');
                    return;
                }

                checkedRows.each(function() {
                    const $row = $(this).closest('tr');
                    const $select = $row.find('.vendor-hidden-select');
                    let currentVals = $select.val() || [];
                    
                    const index = currentVals.indexOf(selectedVendorId);
                    if (index > -1) {
                        currentVals.splice(index, 1);
                        $select.val(currentVals);
                        updateBadgeDisplay($row);
                    }
                });
            });

            // Form Submit Validation: Every item must have at least 1 supplier assigned
            $('#createRfqForm').on('submit', function(e) {
                let hasItems = false;
                let missingSupplier = false;
                let firstMissingRow = null;

                $('#rfqItemsTable tbody tr.item-row').each(function() {
                    hasItems = true;
                    const $row = $(this);
                    const selectedVendors = $row.find('.vendor-hidden-select').val() || [];
                    if (selectedVendors.length === 0) {
                        missingSupplier = true;
                        if (!firstMissingRow) {
                            firstMissingRow = $row;
                        }
                        $row.find('.selected-vendors-badges').addClass('p-1 rounded border border-danger bg-soft-danger');
                    } else {
                        $row.find('.selected-vendors-badges').removeClass('p-1 rounded border border-danger bg-soft-danger');
                    }
                });

                if (!hasItems) {
                    e.preventDefault();
                    showAppToast('warning', '{{ __('purchase.alert_no_items_found') }}');
                    return false;
                }

                if (missingSupplier) {
                    e.preventDefault();
                    showAppToast('warning', '{{ __('purchase.js_assign_supplier_to_all_items') }}');
                    if (firstMissingRow) {
                        firstMissingRow[0].scrollIntoView({ behavior: 'smooth', block: 'center' });
                    }
                    return false;
                }
            });
        });
    </script>
@endpush
