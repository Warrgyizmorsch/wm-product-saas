@extends('layouts.duralux')

@section('title', __('purchase.new_goods_receipt') . ' | SaaS ERP')
@section('page-title', __('purchase.create_goods_receipt_note'))
@section('breadcrumb', __('ui.purchase') . ' / ' . __('purchase.goods_receipt_notes') . ' / ' . __('purchase.create'))

@section('page-actions')
    <x-ui.button href="{{ route('grns.index') }}" variant="light" icon="feather-arrow-left" class="border">
        {{ __('purchase.back_to_grns') }}
    </x-ui.button>
 @endsection   
@push('styles')
<style>
    .grn-table-wrapper {
        overflow-x: hidden !important;
        overflow-y: hidden !important;
        max-width: 100% !important;
    }
    @media (max-width: 991.98px) {
        .grn-table-wrapper {
            overflow-x: auto !important;
        }
    }
    .grn-table-wrapper::-webkit-scrollbar {
        height: 5px;
    }
    .grn-table-wrapper::-webkit-scrollbar-track {
        background: transparent;
    }
    .grn-table-wrapper::-webkit-scrollbar-thumb {
        background: #cbd5e1;
        border-radius: 4px;
    }
    .grn-table-wrapper::-webkit-scrollbar-thumb:hover {
        background: #94a3b8;
    }
    #grnItemsTable {
        table-layout: fixed !important;
        width: 100% !important;
        margin-bottom: 0 !important;
    }
    #grnItemsTable td, #grnItemsTable th {
        vertical-align: middle !important;
    }
    .product-select-container {
        min-width: 0 !important;
        max-width: 100% !important;
        overflow: hidden !important;
    }
    .product-select-dropdown,
    .select2-container {
        max-width: 100% !important;
        width: 100% !important;
    }
    .select2-container--bootstrap-5 .select2-selection--single,
    .select2-container .select2-selection--single {
        max-width: 100% !important;
        overflow: hidden !important;
    }
    .select2-container--bootstrap-5 .select2-selection--single .select2-selection__rendered,
    .select2-container .select2-selection--single .select2-selection__rendered {
        white-space: nowrap !important;
        overflow: hidden !important;
        text-overflow: ellipsis !important;
        max-width: 100% !important;
        display: block !important;
        padding-right: 18px !important;
    }
</style>
@endpush

@section('content')
    @php
        $currency = tenant()?->settings['currency'] ?? 'INR';
    @endphp

    <div class="row text-dark">
        <div class="col-12">
            <!-- Toast Notifications -->

            <form action="{{ route('grns.store') }}" method="POST" id="grnCreateForm">
                @csrf

                <!-- Single Card Odoo Sheet Layout -->
                <x-ui.odoo-form-ui type="sheet" class="shadow-sm rounded border-0">
                    <div class="border-bottom py-3 px-4 d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <div class="d-flex align-items-center">
                            <h5 class="fw-bold text-dark mb-0 me-3"><i class="feather-plus-circle text-primary me-2"></i>{{ __('purchase.new_goods_receipt') }}</h5>
                            <span class="badge bg-soft-primary text-primary px-2.5 py-1 fw-bold fs-11 font-monospace">{{ $grnNumber }}</span>
                        </div>
                    </div>

                    <div class="p-4 p-md-5">
                        @if ($errors->any())
                            <div class="alert alert-danger mb-4">
                                <h6 class="fw-bold mb-2"><i class="feather-alert-triangle me-1"></i>Validation Errors:</h6>
                                <ul class="mb-0 ps-3">
                                    @foreach ($errors->all() as $error)
                                        <li>{{ $error }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif
                        <!-- Header Form Controls -->
                        <div class="row g-3 fs-13 pb-4 border-bottom">
                            <div class="col-md-6 border-end">
                                <h6 class="fw-bold text-primary mb-3">{{ __('purchase.po_supplier_details') }}</h6>

                                <x-ui.odoo-form-ui type="select" label="{{ __('purchase.select_po') }} (Optional / Direct GRN)" name="purchase_order_id" id="po_selector" :required="false" :error-text="$errors->first('purchase_order_id')">
                                    <option value="">-- Direct GRN (No Purchase Order) / Choose Approved PO --</option>
                                    @foreach($approvedOrders as $po)
                                        @php
                                            $ordQty = (float)$po->items->sum('quantity');
                                            $recQty = (float)$po->items->sum('received_qty');
                                            $remQty = max(0.0, $ordQty - $recQty);
                                        @endphp
                                        <option value="{{ $po->id }}" @selected($selectedPo && $selectedPo->id === $po->id)>
                                            {{ $po->purchase_order_number }} - {{ $po->vendor?->name }} (Rem Qty: {{ number_format($remQty, 2) }})
                                        </option>
                                    @endforeach
                                </x-ui.odoo-form-ui>

                                <div class="row g-2">
                                    <div class="col-md-6">
                                        <x-ui.odoo-form-ui type="select" label="{{ __('purchase.supplier_vendor') }}" name="vendor_id" id="vendor_id" :required="true" :error-text="$errors->first('vendor_id')">
                                            <option value="">-- Choose Supplier / Vendor --</option>
                                            @foreach($vendors as $v)
                                                <option value="{{ $v->id }}" @selected(old('vendor_id', $selectedPo?->vendor_id) == $v->id)>
                                                    {{ $v->name }}
                                                </option>
                                            @endforeach
                                        </x-ui.odoo-form-ui>
                                    </div>
                                    <div class="col-md-6">
                                        <x-ui.odoo-form-ui type="select" label="{{ __('purchase.warehouse') }}" name="warehouse_id" id="warehouse_id" :required="true" :error-text="$errors->first('warehouse_id')">
                                            <option value="">{{ __('purchase.select_warehouse_placeholder') }}</option>
                                            @foreach($warehouses as $wh)
                                                <option value="{{ $wh->id }}" @selected(($selectedPo && $selectedPo->warehouse?->id === $wh->id) || $loop->first)>
                                                    {{ $wh->name }}
                                                </option>
                                            @endforeach
                                        </x-ui.odoo-form-ui>
                                    </div>
                                </div>

                                <x-ui.odoo-form-ui type="input" inputType="date" label="{{ __('purchase.receipt_date') }}" name="received_date" id="received_date" value="{{ old('received_date', date('Y-m-d')) }}" :required="true" :error-text="$errors->first('received_date')" />
                            </div>

                            <div class="col-md-6">
                                <h6 class="fw-bold text-primary mb-3">{{ __('purchase.challan_logistics_details') }}</h6>

                                <div class="row g-2">
                                    <div class="col-md-6">
                                        <x-ui.odoo-form-ui type="input" label="{{ __('purchase.challan_invoice_no') }}" name="challan_number" id="challan_number" value="{{ old('challan_number') }}" placeholder="{{ __('purchase.supplier_challan_no') }}" :error-text="$errors->first('challan_number')" />
                                    </div>
                                    <div class="col-md-6">
                                        <x-ui.odoo-form-ui type="input" inputType="date" label="{{ __('purchase.challan_date') }}" name="challan_date" id="challan_date" value="{{ old('challan_date', date('Y-m-d')) }}" :error-text="$errors->first('challan_date')" />
                                    </div>
                                </div>

                                <div class="mb-2">
                                    <x-ui.odoo-form-ui type="select" label="{{ __('purchase.transporter_name') }}" name="transporter_id" id="transporter_id" :error-text="$errors->first('transporter_id')">
                                        <option value="">{{ __('purchase.choose_transporter') }}</option>
                                        <option value="__ADD_NEW__" class="fw-bold text-primary">{{ __('purchase.add_new_transporter') }}</option>
                                        @foreach($transporters as $transporter)
                                            <option value="{{ $transporter->id }}" {{ old('transporter_id') == $transporter->id ? 'selected' : '' }}>
                                                {{ $transporter->name }} @if($transporter->transporter_id) ({{ $transporter->transporter_id }}) @endif
                                            </option>
                                        @endforeach
                                    </x-ui.odoo-form-ui>
                                </div>

                                <div class="row g-2">
                                    <div class="col-md-6">
                                        <x-ui.odoo-form-ui type="input" label="{{ __('purchase.vehicle_number') }}" name="vehicle_number" id="vehicle_number" value="{{ old('vehicle_number') }}" placeholder="e.g. MH-12-AB-1234" :error-text="$errors->first('vehicle_number')" />
                                    </div>
                                    <div class="col-md-6">
                                        <x-ui.odoo-form-ui type="input" label="{{ __('purchase.lr_number') }}" name="lr_number" id="lr_number" value="{{ old('lr_number') }}" placeholder="Lorry Receipt / Docket No" :error-text="$errors->first('lr_number')" />
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Notes Section -->
                        <div class="mt-3 mb-4">
                            <x-ui.odoo-form-ui type="textarea" label="{{ __('purchase.store_receipt_remarks') }}" name="notes" placeholder="{{ __('purchase.store_receipt_remarks_placeholder') }}" rows="2" :error-text="$errors->first('notes')">{{ old('notes') }}</x-ui.odoo-form-ui>
                        </div>

                        <!-- Item Matrix Section using Common Odoo Table Component -->
                        <div class="mt-4">
                            <div class="d-flex align-items-center justify-content-between mb-3 pb-2 border-bottom flex-wrap gap-2">
                                <div class="d-flex align-items-center gap-3">
                                    <h6 class="fw-bold text-primary mb-0"><i class="feather-layers text-primary me-2"></i>{{ __('purchase.received_products_matrix') }}</h6>
                                    <button type="button" class="btn btn-sm btn-outline-primary fw-semibold" id="btnAddItemRow">
                                        <i class="feather-plus me-1"></i>{{ __('purchase.add_item') }}
                                    </button>
                                </div>
                                <div class="d-flex align-items-center gap-2" style="width: 380px;">
                                    <div class="input-group input-group-sm shadow-2xs rounded overflow-hidden" style="border: 1px solid #cbd5e1 !important;">
                                        <span class="input-group-text bg-primary text-white border-0 px-3 fw-semibold"><i class="feather-camera me-1"></i> {{ __('purchase.barcode') }}</span>
                                        <input type="text" id="fastBarcodeScanInput" class="form-control border-0 bg-white" placeholder="{{ __('purchase.scan_barcode_placeholder') }}" autocomplete="off" style="font-size: 13px;">
                                        <button type="button" class="btn btn-primary border-0 px-3" id="fastBarcodeScanBtn"><i class="feather-search"></i></button>
                                    </div>
                                </div>
                            </div>

                             <div class="table-responsive grn-table-wrapper border rounded bg-white">
                                <x-ui.odoo-form-ui type="table" id="grnItemsTable">
                                    <thead class="table-light">
                                        <tr>
                                            <th style="width: 3%;">#</th>
                                            <th style="width: 25%;">{{ __('purchase.product_description') }}</th>
                                            <th style="width: 8%;" class="text-center po-col">{{ __('purchase.ordered') }}</th>
                                            <th style="width: 8%;" class="text-center po-col">{{ __('purchase.prev_received') }}</th>
                                            <th style="width: 8%;" class="text-center po-col">{{ __('purchase.remaining_qty') }}</th>
                                            <th style="width: 10%;" class="text-center">{{ __('purchase.receive_qty') }} <span class="text-danger">*</span></th>
                                            <th style="width: 9%;" class="text-center">{{ __('purchase.reject_qty') }}</th>
                                            <th style="width: 9%;" class="text-center">{{ __('purchase.accepted') }}</th>
                                            <th style="width: 10%;" class="text-end">{{ __('purchase.unit_rate') }} ({{ active_currency_symbol() }})</th>
                                            <th style="width: 11%;" class="text-end">{{ __('purchase.total_amount') }} ({{ active_currency_symbol() }})</th>
                                            <th style="width: 4%;" class="text-center remove-col"></th>
                                        </tr>
                                    </thead>
                                    <tbody id="grnItemsTbody">
                                        <tr>
                                            <td colspan="11" class="text-center py-4 text-muted">
                                                <i class="feather-info me-1"></i>{{ __('purchase.select_po_to_load_details') }}
                                            </td>
                                        </tr>
                                    </tbody>
                                    <tfoot class="table-light fw-bold" id="grnItemsTfoot" style="display: none;">
                                        <tr>
                                            <td colspan="5" class="text-end" id="footTotalLabel">{{ __('purchase.totals') }}:</td>
                                            <td class="text-center font-monospace text-primary fs-13" id="footTotalReceive">0.00</td>
                                            <td class="text-center font-monospace text-danger fs-13" id="footTotalReject">0.00</td>
                                            <td class="text-center font-monospace text-success fs-13" id="footTotalAccepted">0.00</td>
                                            <td></td>
                                            <td class="text-end font-monospace text-dark fs-13" id="footTotalAmount">0.00</td>
                                            <td></td>
                                        </tr>
                                    </tfoot>
                                </x-ui.odoo-form-ui>
                            </div>
                        </div>

                        <!-- Bottom Action Buttons -->
                        <div class="d-flex align-items-center justify-content-end gap-2 mt-4 pt-3 border-top">
                            <x-ui.button href="{{ route('grns.index') }}" variant="light" class="border px-4 py-2 fs-13">
                                {{ __('purchase.cancel') }}
                            </x-ui.button>
                            <x-ui.button type="submit" variant="primary" icon="feather-save" class="px-4 py-2 fs-13 fw-bold shadow-sm">
                                {{ __('purchase.save_grn') }}
                            </x-ui.button>
                        </div>
                    </div>
                </x-ui.odoo-form-ui>
            </form>
        </div>
    </div>

    <!-- Quick Transporter Add Modal Component -->
    <x-ui.modal id="quickTransporterModal" title="<i class='feather-truck text-primary me-2'></i>{{ __('purchase.quick_add_transporter') }}" size="lg" :centered="true" :showFooter="false">
        <form id="quickTransporterForm">
            @csrf
            <div class="p-1">
                <!-- Section 1: Basic Logistics Info -->
                <h6 class="fw-bold text-primary mb-3"><i class="feather-info me-1.5"></i>{{ __('purchase.basic_transporter_info') }}</h6>
                <div class="row g-3 mb-3">
                    <div class="col-md-7">
                        <x-ui.odoo-form-ui type="input" :label="__('purchase.transporter_name')" name="name" :placeholder="__('purchase.transporter_placeholder')" :required="true" />
                    </div>
                    <div class="col-md-5">
                        <x-ui.odoo-form-ui type="input" :label="__('purchase.transporter_code')" name="code" value="{{ $autoCode }}" placeholder="e.g. TRP-0005" />
                    </div>
                    <div class="col-md-7">
                        <x-ui.odoo-form-ui type="input" :label="__('purchase.eway_transporter_id')" name="transporter_id" placeholder="e.g. 27AAACM1234F1Z1" />
                    </div>
                    <div class="col-md-5">
                        <x-ui.odoo-form-ui type="select" :label="__('purchase.transport_mode')" name="transport_mode" :searchable="false">
                            <option value="road">{{ __('purchase.road_transport') }}</option>
                            <option value="rail">{{ __('purchase.rail_logistics') }}</option>
                            <option value="air">{{ __('purchase.air_freight') }}</option>
                            <option value="sea">{{ __('purchase.sea_cargo') }}</option>
                            <option value="multimodal">{{ __('purchase.multimodal') }}</option>
                        </x-ui.odoo-form-ui>
                    </div>
                </div>

                <hr class="my-3 text-muted opacity-25">

                <!-- Section 2: Taxation & Contact Info -->
                <h6 class="fw-bold text-primary mb-3"><i class="feather-shield me-1.5"></i>{{ __('purchase.taxation_contact_details') }}</h6>
                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <x-ui.odoo-form-ui type="input" :label="__('purchase.gstin_number')" name="gstin" placeholder="e.g. 27AAAAA0000A1Z5" />
                    </div>
                    <div class="col-md-6">
                        <x-ui.odoo-form-ui type="input" :label="__('purchase.pan_number')" name="pan_number" placeholder="e.g. ABCDE1234F" />
                    </div>
                    <div class="col-md-6">
                        <x-ui.odoo-form-ui type="input" inputType="tel" :label="__('purchase.phone_mobile')" name="phone" :placeholder="__('purchase.phone_mobile')" oninput="this.value = this.value.replace(/[^0-9]/g, '')" />
                    </div>
                    <div class="col-md-6">
                        <x-ui.odoo-form-ui type="input" inputType="email" :label="__('purchase.email_address')" name="email" placeholder="dispatch@transporter.com" />
                    </div>
                    <div class="col-md-6">
                        <x-ui.odoo-form-ui type="input" :label="__('purchase.city')" name="city" :placeholder="__('purchase.city')" />
                    </div>
                    <div class="col-md-6">
                        <x-ui.odoo-form-ui type="input" :label="__('purchase.state')" name="state" :placeholder="__('purchase.state')" />
                    </div>
                </div>

                <!-- Footer Action Buttons -->
                <div class="d-flex justify-content-end align-items-center gap-2 pt-3 border-top mt-3">
                    <button type="button" class="btn btn-light border fw-semibold" data-bs-dismiss="modal">{{ __('purchase.cancel') }}</button>
                    <button type="submit" class="btn btn-primary fw-bold px-4" id="saveQuickTransporterBtn">
                        <i class="feather-save me-1.5"></i>{{ __('purchase.save_transporter') }}
                    </button>
                </div>
            </div>
        </form>
    </x-ui.modal>
@endsection

@push('scripts')
<script>
    const availableProducts = @json($productsPayload);

    // Trigger Quick Add Transporter Modal when "+ Add New Transporter" option is selected
    $(document).on('change', '#transporter_id', function() {
        if ($(this).val() === '__ADD_NEW__') {
            $(this).val('');
            if ($(this).data('select2')) {
                $(this).val(null).trigger('change.select2');
            }
            const modalEl = document.getElementById('quickTransporterModal');
            const modalInstance = bootstrap.Modal.getOrCreateInstance(modalEl);
            modalInstance.show();
        }
    });

    // Quick Transporter AJAX Store
    $(document).on('submit', '#quickTransporterForm', function(e) {
        e.preventDefault();
        const form = $(this);
        const $btn = $('#saveQuickTransporterBtn');

        // Clear previous errors
        form.find('.is-invalid').removeClass('is-invalid');
        form.find('.invalid-feedback.ajax-feedback').remove();
        form.find('.transporter-alert-error').remove();

        // Client-side email validation check
        const emailInput = form.find('input[name="email"]');
        const emailVal = emailInput.val().trim();
        if (emailVal && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(emailVal)) {
            emailInput.addClass('is-invalid');
            emailInput.parent().find('.invalid-feedback.ajax-feedback').remove();
            emailInput.after('<div class="invalid-feedback d-block fs-11 mt-1 ajax-feedback">The email field must be a valid email address.</div>');
            emailInput.focus();
            return false;
        }

        $btn.prop('disabled', true).text('Saving...');

        $.ajax({
            url: "{{ route('platform.transporters.quick-create') }}",
            type: "POST",
            data: form.serialize(),
            success: function(response) {
                $btn.prop('disabled', false).text('Save Transporter');
                if (response.success && response.transporter) {
                    const t = response.transporter;
                    const labelText = t.name + (t.transporter_id ? ` (${t.transporter_id})` : (t.gstin ? ` (${t.gstin})` : ''));
                    const newOpt = new Option(labelText, t.id, true, true);
                    $('#transporter_id').append(newOpt).trigger('change');

                    const modalEl = document.getElementById('quickTransporterModal');
                    const modalInstance = bootstrap.Modal.getInstance(modalEl);
                    if (modalInstance) modalInstance.hide();
                    form[0].reset();
                    form.find('.is-invalid').removeClass('is-invalid');
                    form.find('.invalid-feedback.ajax-feedback').remove();
                }
            },
            error: function(err) {
                $btn.prop('disabled', false).text('Save Transporter');
                if (err.status === 422 && err.responseJSON && err.responseJSON.errors) {
                    const errors = err.responseJSON.errors;
                    let firstField = null;
                    $.each(errors, function(field, messages) {
                        const $input = form.find('[name="' + field + '"]');
                        if ($input.length) {
                            $input.addClass('is-invalid');
                            $input.parent().find('.invalid-feedback.ajax-feedback').remove();
                            $input.after('<div class="invalid-feedback d-block fs-11 mt-1 ajax-feedback">' + messages[0] + '</div>');
                            if (!firstField) firstField = $input;
                        } else {
                            form.find('.p-1').prepend('<div class="alert alert-danger py-2 px-3 fs-12 mb-3 transporter-alert-error">' + messages[0] + '</div>');
                        }
                    });
                    if (firstField) {
                        firstField.focus();
                    }
                } else {
                    const msg = err.responseJSON?.message || 'Error saving transporter. Please check the details and try again.';
                    form.find('.p-1').prepend('<div class="alert alert-danger py-2 px-3 fs-12 mb-3 transporter-alert-error">' + msg + '</div>');
                }
            }
        });
    });

    // Realtime clear invalid feedback on input/change
    $(document).on('input change', '#quickTransporterForm input, #quickTransporterForm select', function() {
        $(this).removeClass('is-invalid');
        $(this).parent().find('.invalid-feedback.ajax-feedback').remove();
        $('#quickTransporterForm').find('.transporter-alert-error').remove();
    });

    // Email blur validation for quick transporter form
    $(document).on('blur', '#quickTransporterForm input[name="email"]', function() {
        const val = $(this).val().trim();
        if (val && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(val)) {
            $(this).addClass('is-invalid');
            $(this).parent().find('.invalid-feedback.ajax-feedback').remove();
            $(this).after('<div class="invalid-feedback d-block fs-11 mt-1 ajax-feedback">The email field must be a valid email address.</div>');
        }
    });

    function showWarningModal(title, message, callback) {
        if (typeof confirmAction === 'function') {
            confirmAction({
                title: title || 'Validation Warning',
                message: message || 'Please review the form warnings before saving.',
                variant: 'warning',
                confirmText: 'Got It / Fix Errors',
                cancelButtonText: 'Dismiss',
                onConfirm: function() {
                    if (typeof callback === 'function') {
                        callback();
                    } else {
                        var firstError = $('.bg-soft-danger:visible, .border-danger:visible, .is-invalid:visible, [id^="batch_error_"]:visible').first();
                        if (firstError.length) {
                            var remarkRow = firstError.closest('.remark-row');
                            if (remarkRow.length && !remarkRow.is(':visible')) {
                                remarkRow.slideDown(150);
                            }
                            $('html, body').animate({
                                scrollTop: firstError.offset().top - 160
                            }, 450);
                        }
                    }
                }
            });
        }
    }

    var manualRowCounter = 0;

    $(document).ready(function() {
        $('#po_selector').on('change', function() {
            var poId = $(this).val();
            if (!poId) {
                $('.po-col').hide();
                $('.remove-col').show();
                $('#btnAddItemRow').show();
                $('.remark-colspan').attr('colspan', 7);
                $('#footTotalLabel').attr('colspan', 2);
                $('#grnItemsTbody').empty();
                addManualItemRow();
                return;
            }

            $('.po-col').show();
            $('.remove-col').hide();
            $('#btnAddItemRow').hide();
            $('.remark-colspan').attr('colspan', 10);
            $('#footTotalLabel').attr('colspan', 5);

            var url = "{{ route('grns.get-po-items', ':poId') }}".replace(':poId', poId);
            
            $('#grnItemsTbody').html('<tr><td colspan="11" class="text-center py-4 text-muted"><div class="spinner-border spinner-border-sm text-primary me-2"></div>{{ __('purchase.js_loading_po_items') }}</td></tr>');

            $.ajax({
                url: url,
                type: 'GET',
                success: function(res) {
                    if (res.success) {
                        $('#vendor_id').val(res.vendor_id).trigger('change');
                        if (res.warehouse_id) {
                            $('#warehouse_id').val(res.warehouse_id).trigger('change');
                        }

                        renderPoItems(res.items);
                    } else {
                        showWarningModal('Failed to Load PO', '{{ __('purchase.js_failed_to_load_po_details') }}');
                    }
                },
                error: function() {
                    showWarningModal('Error Fetching PO', '{{ __('purchase.js_error_fetching_po_items') }}');
                    resetGrnItems();
                }
            });
        });

        if ($('#po_selector').val()) {
            $('#po_selector').trigger('change');
        } else {
            $('.po-col').hide();
            $('.remove-col').show();
            $('#btnAddItemRow').show();
            $('.remark-colspan').attr('colspan', 7);
            $('#footTotalLabel').attr('colspan', 2);
            addManualItemRow();
        }

        $(document).on('click', '#btnAddItemRow', function(e) {
            e.preventDefault();
            addManualItemRow();
        });

        function resetGrnItems() {
            $('#vendor_id').val('');
            $('#itemsCountBadge').text('0 {{ __('purchase.items') }}');
            $('#grnItemsTbody').html('<tr><td colspan="11" class="text-center py-4 text-muted"><i class="feather-info me-1"></i>{{ __('purchase.select_po_to_load_details') }}</td></tr>');
            $('#grnItemsTfoot').hide();
        }

        function renderPoItems(items) {
            if (!items || items.length === 0) {
                $('#grnItemsTbody').html('<tr><td colspan="11" class="text-center py-4 text-muted">{{ __('purchase.js_no_pending_items_found') }}</td></tr>');
                $('#grnItemsTfoot').hide();
                return;
            }

            var html = '';
            items.forEach(function(item, idx) {
                var remaining = parseFloat(item.remaining_qty);
                var defaultRec = remaining > 0 ? remaining : 0;
                var defaultRej = 0;
                var defaultAcc = defaultRec - defaultRej;
                var unitRate = parseFloat(item.unit_rate);
                var totalAmt = defaultAcc * unitRate;

                var isSerialTracked = item.track_serial_number;
                var isBatchTracked = item.track_batch;

                var trackingBadgeHtml = '';
                if (isSerialTracked && isBatchTracked) {
                    trackingBadgeHtml = `<span class="badge bg-soft-primary text-primary fs-10 px-2 py-0.5 ms-2"><i class="feather-layers me-1"></i>Batch + Serial</span>`;
                } else if (isSerialTracked) {
                    trackingBadgeHtml = `<span class="badge bg-soft-primary text-primary fs-10 px-2 py-0.5 ms-2"><i class="feather-hash me-1"></i>Serial Tracked</span>`;
                } else if (isBatchTracked) {
                    trackingBadgeHtml = `<span class="badge bg-soft-warning text-warning fs-10 px-2 py-0.5 ms-2"><i class="feather-layers me-1"></i>Batch Tracked</span>`;
                }

                var isAutoExpanded = isSerialTracked || isBatchTracked;
                var defaultPrefix = (item.product_code || 'SN-').replace(/[^a-zA-Z0-9]/g, '').toUpperCase() + '-';

                var trackingSectionHtml = '';
                if (isBatchTracked) {
                    var defaultBatchNo1 = 'BAT-' + (item.product_code || 'LOT').replace(/[^a-zA-Z0-9]/g, '') + '-01';
                    var defaultMfg = new Date().toISOString().split('T')[0];
                    var defaultExp = '';

                    trackingSectionHtml += `
                        <div class="col-md-7 mb-2">
                            <div class="d-flex align-items-center justify-content-between mb-1.5">
                                <label class="form-label fs-11 fw-bold text-uppercase text-warning mb-0">
                                    <i class="feather-layers me-1"></i>Batch / Lot Inward Allocation
                                </label>
                                <button type="button" class="btn btn-xs btn-outline-warning fw-semibold btn-add-batch-row" data-idx="${idx}" data-code="${item.product_code || 'LOT'}">
                                    <i class="feather-plus me-1"></i>+ Add Another Batch / Lot
                                </button>
                            </div>
                            <div id="batch_rows_container_${idx}" class="d-grid gap-2">
                                <div class="batch-split-row border p-2 rounded-3 bg-white shadow-xs" data-batch-idx="0">
                                    <div class="row g-2 align-items-center">
                                        <div class="col-md-3">
                                            <label class="fs-10 text-muted mb-0 fw-semibold">Batch No <span class="text-danger">*</span></label>
                                            <input type="text" class="form-control form-control-sm font-monospace fw-bold text-dark" name="items[${idx}][batches][0][batch_number]" placeholder="e.g. BAT-01" value="${defaultBatchNo1}" required>
                                        </div>
                                        <div class="col-md-2">
                                            <label class="fs-10 text-muted mb-0 fw-semibold">Qty Rec. <span class="text-danger">*</span></label>
                                            <input type="number" step="0.0001" min="0.0001" class="form-control form-control-sm text-center font-monospace fw-bold text-primary batch-qty-input" data-idx="${idx}" name="items[${idx}][batches][0][received_qty]" value="${defaultAcc.toFixed(2)}" required>
                                        </div>
                                        <div class="col-md-3">
                                            <label class="fs-10 text-muted mb-0 fw-semibold">Mfg Date</label>
                                            <input type="date" class="form-control form-control-sm text-dark fs-11" name="items[${idx}][batches][0][manufacturing_date]" value="${defaultMfg}">
                                        </div>
                                        <div class="col-md-3">
                                            <label class="fs-10 text-muted mb-0 fw-semibold">Expiry Date</label>
                                            <input type="date" class="form-control form-control-sm text-dark fs-11" name="items[${idx}][batches][0][expiry_date]" value="${defaultExp}">
                                        </div>
                                        <div class="col-md-1 text-center pt-3">
                                            <button type="button" class="btn btn-xs btn-link text-muted p-0 border-0 disabled" title="Primary Batch Line" disabled style="opacity: 0.3;">
                                                <i class="feather-trash-2 fs-14"></i>
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <div id="batch_error_${idx}" class="mt-1.5 fs-11 fw-bold p-2 rounded shadow-xs" style="display: none;"></div>
                            <span class="fs-10 text-muted mt-1 d-block"><i class="feather-info me-1"></i>Default: 1 GRN line = 1 batch. Split into multiple batches if received in separate lots.</span>
                        </div>
                    `;
                }
                if (isSerialTracked) {
                    var isContinuous = Boolean(item.is_continuous_uom);
                    var sizingMode = item.serial_sizing_mode || 'flexible';
                    var qtyPerSerial = parseFloat(item.qty_per_serial || 0);
                    var initExpected = isContinuous
                        ? (sizingMode === 'semi_fixed' && qtyPerSerial > 0 ? Math.ceil(defaultAcc / qtyPerSerial) : 1)
                        : Math.round(defaultAcc);
                    var badgeInitLabel = isContinuous
                        ? ('0 / ' + initExpected + ' Serial(s) — auto-gen if blank')
                        : ('0 / ' + initExpected + ' Serials');

                    trackingSectionHtml += `
                        <div class="col-md-7">
                            <div class="d-flex align-items-center justify-content-between mb-1.5">
                                <label class="form-label fs-11 fw-bold text-uppercase text-primary mb-0">
                                    <i class="feather-hash me-1"></i>Serial Numbers (Scan / Manual)
                                </label>
                                <div class="d-flex align-items-center gap-2">
                                    <span class="badge bg-soft-warning text-warning fs-11 serial-count-badge" id="serial_count_badge_${idx}">
                                        ${badgeInitLabel}
                                    </span>
                                    <button type="button" class="btn btn-xs btn-soft-primary fw-semibold btn-auto-serial" 
                                            data-idx="${idx}" data-product-id="${item.product_id}" data-product="${item.product_name}" data-prefix="${defaultPrefix}" data-start="${item.next_serial_start || 1001}" data-count="${initExpected}">
                                        <i class="feather-zap me-1"></i>Auto-Generate
                                    </button>
                                </div>
                            </div>
                            <textarea class="form-control form-control-sm fs-12 text-dark font-monospace serial-textarea" 
                                      name="items[${idx}][serial_numbers]" id="serial_input_${idx}" data-idx="${idx}" data-product-id="${item.product_id}"
                                      data-is-continuous="${isContinuous ? '1' : '0'}" data-sizing-mode="${sizingMode}" data-qty-per-serial="${qtyPerSerial || ''}" rows="2"
                                      placeholder="${isContinuous ? 'Leave blank to auto-generate per sizing rule, or enter serials manually...' : 'Scan barcodes or enter serial numbers separated by comma or new line...'}"></textarea>
                            ${isContinuous && sizingMode === 'flexible' ? `
                            <div class="d-flex flex-wrap gap-2 mt-1 align-items-center">
                                <input type="number" step="0.0001" min="0.0001" name="items[${idx}][serial_base_qty]" data-idx="${idx}" class="form-control form-control-sm font-monospace serial-base-qty-input" style="width: 190px;" placeholder="Base qty/serial (Flexible)">
                                <span class="fs-10 text-muted">Continuous UOM (Flexible): leave serials blank + set base qty to auto-generate.</span>
                            </div>` : (isContinuous ? `
                            <div class="fs-10 text-info mt-1"><i class="feather-info me-1"></i>Semi-Fixed: ${qtyPerSerial || 'full qty'} / serial (remainder on last). Leave blank to auto-generate.</div>` : '')}
                            <div id="serial_dup_msg_${idx}" class="mt-1" style="display: none;"></div>
                            <span class="fs-10 text-muted">${isContinuous ? 'Optional manual override' : 'Each scanned barcode or comma/newline registers 1 unique Serial Number'}${isBatchTracked ? ' (or fill per batch when splitting batches)' : ''}.</span>
                        </div>
                    `;
                }

                html += `
                    <tr class="grn-item-row" data-idx="${idx}">
                        <td class="text-center fw-semibold text-muted row-number">${idx + 1}</td>
                        <td>
                            <div class="d-flex align-items-center justify-content-between">
                                <div>
                                    <div class="fw-bold text-dark d-flex align-items-center">
                                        ${item.product_name} ${trackingBadgeHtml}
                                    </div>
                                    <div class="fs-11 text-muted">HSN: <strong>${item.hsn_sac || item.product_code || 'N/A'}</strong> | UOM: <strong>${item.uom_name}</strong></div>
                                </div>
                                <button type="button" class="btn btn-xs ${isAutoExpanded ? 'bg-soft-danger text-danger' : 'bg-soft-primary text-primary'} border-0 btn-toggle-remark ms-2 px-2 py-1 rounded-pill fw-semibold" data-target="#remark_row_${idx}">
                                    <i class="${isAutoExpanded ? 'feather-minus' : 'feather-plus'} me-1 fs-11"></i><span class="btn-lbl">${isAutoExpanded ? '{{ __('purchase.hide_lbl') }}' : '{{ __('purchase.note_lbl') }}'}</span>
                                </button>
                            </div>
                            <input type="hidden" name="items[${idx}][purchase_order_item_id]" value="${item.purchase_order_item_id ?? ''}">
                            <input type="hidden" name="items[${idx}][product_id]" value="${item.product_id ?? ''}">
                        </td>
                        <td class="text-center font-monospace font-semibold po-col">${item.ordered_qty.toFixed(2)}</td>
                        <td class="text-center font-monospace text-muted po-col">${item.previous_received_qty.toFixed(2)}</td>
                        <td class="text-center font-monospace fw-bold text-danger item-remaining po-col" data-remaining="${remaining}">
                            ${remaining.toFixed(2)}
                        </td>
                        <td>
                            <input type="number" step="0.0001" min="0" max="${remaining}" 
                                   class="odoo-table-input text-center font-monospace fw-bold input-receive" 
                                   name="items[${idx}][received_qty]" 
                                   value="${defaultRec.toFixed(2)}" required>
                        </td>
                        <td>
                            <input type="number" step="0.0001" min="0" 
                                   class="odoo-table-input text-center font-monospace input-reject text-danger" 
                                   name="items[${idx}][rejected_qty]" 
                                   value="${defaultRej.toFixed(2)}">
                        </td>
                        <td class="text-center font-monospace fw-bold text-success cell-accepted">
                            ${defaultAcc.toFixed(2)}
                        </td>
                        <td class="text-end font-monospace">
                            <input type="hidden" name="items[${idx}][unit_rate]" value="${unitRate.toFixed(2)}">
                            ${unitRate.toFixed(2)}
                        </td>
                        <td class="text-end font-monospace fw-bold text-dark cell-total">
                            ${totalAmt.toFixed(2)}
                        </td>
                        <td class="text-center remove-col" style="${poSelected ? 'display:none;' : ''}">
                            <button type="button" class="btn btn-xs btn-link text-danger remove-grn-row-btn p-0 border-0" title="Remove Item">
                                <i class="feather-trash-2 fs-14"></i>
                            </button>
                        </td>
                    </tr>
                    <tr id="remark_row_${idx}" class="remark-row bg-white" style="${isAutoExpanded ? '' : 'display: none;'}">
                        <td class="border-0"></td>
                        <td colspan="10" class="py-2 px-3 border-top-0 remark-colspan">
                            <div class="p-3 rounded-3 border bg-white shadow-xs">
                                <div class="row g-3">
                                    ${trackingSectionHtml}
                                    
                                    <div class="${trackingSectionHtml ? 'col-md-5' : 'col-md-12'}">
                                        <label class="form-label fs-11 fw-bold text-uppercase text-muted mb-1.5">
                                            <i class="feather-message-square me-1"></i>{{ __('purchase.rejection_reason_remarks') }}
                                        </label>
                                        <textarea class="form-control form-control-sm fs-12 text-dark" 
                                                  name="items[${idx}][remarks]" 
                                                  rows="2" 
                                                  placeholder="{{ __('purchase.js_enter_rejection_remarks') }} ${item.product_name}..."></textarea>
                                    </div>
                                </div>
                            </div>
                        </td>
                    </tr>
                `;
            });

            var poSelected = !!$('#po_selector').val();

            $('#grnItemsTbody').html(html);
            if (poSelected) {
                $('.remove-col').hide();
            } else {
                $('.remove-col').show();
            }
            updateRowNumbers();
            $('#grnItemsTfoot').show();

            recalculateTotals();
        }

        function addManualItemRow(preselectProdId) {
            var idx = 'm_' + (manualRowCounter++);
            var poSelected = !!$('#po_selector').val();

            var prodOptions = '<option value="">{{ __('purchase.select_product') }}</option>';
            availableProducts.forEach(function(p) {
                var sel = (preselectProdId && preselectProdId == p.id) ? 'selected' : '';
                prodOptions += `<option value="${p.id}" ${sel} data-code="${p.code}" data-hsn="${p.hsn_sac || ''}" data-uom="${p.uom_name}" data-rate="${p.cost_price}" data-serial="${p.track_serial_number ? 1 : 0}" data-batch="${p.track_batch ? 1 : 0}">${p.name} (${p.code || 'N/A'})</option>`;
            });

            var rowHtml = `
                <tr class="grn-item-row manual-item-row" data-idx="${idx}">
                    <td class="text-center fw-semibold text-muted row-number">#</td>
                    <td>
                        <div class="d-flex align-items-center justify-content-between">
                            <div class="flex-grow-1 me-2 product-select-container">
                                <select class="odoo-table-select odoo-select2 product-select-dropdown" name="items[${idx}][product_id]" id="product_select_${idx}" data-idx="${idx}" required>
                                    ${prodOptions}
                                </select>
                                <div class="fs-11 text-muted mt-1 product-info-text" id="prod_info_${idx}"></div>
                            </div>
                            <button type="button" class="btn btn-xs bg-soft-primary text-primary border-0 btn-toggle-remark px-2 py-1 rounded-pill fw-semibold ms-1" data-target="#remark_row_${idx}">
                                <i class="feather-plus me-1 fs-11"></i><span class="btn-lbl">{{ __('purchase.note_lbl') }}</span>
                            </button>
                        </div>
                        <input type="hidden" name="items[${idx}][purchase_order_item_id]" value="">
                    </td>
                    <td class="text-center font-monospace text-muted po-col" style="${poSelected ? '' : 'display:none;'}">—</td>
                    <td class="text-center font-monospace text-muted po-col" style="${poSelected ? '' : 'display:none;'}">—</td>
                    <td class="text-center font-monospace text-muted po-col" style="${poSelected ? '' : 'display:none;'}">—</td>
                    <td>
                        <input type="number" step="0.0001" min="0.0001" 
                                class="odoo-table-input text-center font-monospace fw-bold input-receive" 
                                name="items[${idx}][received_qty]" 
                                value="1.00" required>
                    </td>
                    <td>
                        <input type="number" step="0.0001" min="0" 
                                class="odoo-table-input text-center font-monospace input-reject text-danger" 
                                name="items[${idx}][rejected_qty]" 
                                value="0.00">
                    </td>
                    <td class="text-center font-monospace fw-bold text-success cell-accepted">
                        1.00
                    </td>
                    <td>
                        <input type="number" step="0.01" min="0" 
                                class="odoo-table-input text-end font-monospace input-unit-rate" 
                                name="items[${idx}][unit_rate]" 
                                value="0.00">
                    </td>
                    <td class="text-end font-monospace fw-bold text-dark cell-total">
                        0.00
                    </td>
                    <td class="text-center remove-col">
                        <button type="button" class="btn btn-xs btn-link text-danger remove-grn-row-btn p-0 border-0" title="Remove Item">
                            <i class="feather-trash-2 fs-14"></i>
                        </button>
                    </td>
                </tr>
                <tr id="remark_row_${idx}" class="remark-row bg-white" style="display: none;">
                    <td class="border-0"></td>
                    <td colspan="${poSelected ? 10 : 7}" class="py-2 px-3 border-top-0 remark-colspan">
                        <div class="p-3 rounded-3 border bg-white shadow-xs">
                            <div class="row g-3">
                                <div class="col-md-7 tracking-section-container" id="tracking_container_${idx}" style="display: none;"></div>
                                <div class="col-md-12" id="remarks_container_${idx}">
                                    <label class="form-label fs-11 fw-bold text-uppercase text-muted mb-1.5">
                                        <i class="feather-message-square me-1"></i>{{ __('purchase.rejection_reason_remarks') }}
                                    </label>
                                    <textarea class="form-control form-control-sm fs-12 text-dark" 
                                              name="items[${idx}][remarks]" 
                                              rows="2" 
                                              placeholder="{{ __('purchase.js_enter_rejection_remarks') }}..."></textarea>
                                </div>
                            </div>
                        </div>
                    </td>
                </tr>
            `;

            if ($('#grnItemsTbody tr').length === 1 && $('#grnItemsTbody td[colspan]').length) {
                $('#grnItemsTbody').empty();
            }

            $('#grnItemsTbody').append(rowHtml);
            $('#grnItemsTfoot').show();

            var $select = $('#product_select_' + idx);
            if ($.fn.select2) {
                $select.select2({
                    theme: "bootstrap-5",
                    width: "100%"
                });
            }

            if (preselectProdId) {
                $select.val(preselectProdId).trigger('change');
            }

            updateRowNumbers();
            recalculateTotals();
        }

        $(document).on('change', '.product-select-dropdown', function() {
            var selectedOpt = $(this).find('option:selected');
            var idx = $(this).data('idx');
            var prodId = $(this).val();

            if (!prodId) {
                $('#prod_info_' + idx).html('');
                $('#tracking_container_' + idx).html('').hide();
                $('#remarks_container_' + idx).removeClass('col-md-5').addClass('col-md-12');
                return;
            }

            var prodObj = availableProducts.find(function(p) { return String(p.id) === String(prodId); });

            var code = prodObj ? (prodObj.code || '') : (selectedOpt.data('code') || selectedOpt.attr('data-code') || '');
            var hsn = prodObj ? (prodObj.hsn_sac || '') : (selectedOpt.data('hsn') || selectedOpt.attr('data-hsn') || '');
            var uom = prodObj ? (prodObj.uom_name || 'Pcs') : (selectedOpt.data('uom') || selectedOpt.attr('data-uom') || 'Pcs');
            var rate = prodObj ? (parseFloat(prodObj.cost_price) || 0) : (parseFloat(selectedOpt.data('rate') || selectedOpt.attr('data-rate')) || 0);
            var isSerial = prodObj ? (prodObj.track_serial_number === true || prodObj.track_serial_number == 1) : (selectedOpt.attr('data-serial') == '1');
            var isBatch = prodObj ? (prodObj.track_batch === true || prodObj.track_batch == 1) : (selectedOpt.attr('data-batch') == '1');
            var prodName = prodObj ? prodObj.name : selectedOpt.text();

            var trackingBadgeHtml = '';
            if (isSerial) {
                trackingBadgeHtml = `<span class="badge bg-soft-primary text-primary fs-10 px-2 py-0.5 ms-2"><i class="feather-hash me-1"></i>Serial Tracked</span>`;
            } else if (isBatch) {
                trackingBadgeHtml = `<span class="badge bg-soft-warning text-warning fs-10 px-2 py-0.5 ms-2"><i class="feather-layers me-1"></i>Batch Tracked</span>`;
            }

            $('#prod_info_' + idx).html(`HSN: <strong>${hsn || code || 'N/A'}</strong> | UOM: <strong>${uom}</strong>${trackingBadgeHtml}`);

            var row = $('tr.grn-item-row[data-idx="' + idx + '"]');
            var rateInput = row.find('.input-unit-rate');
            rateInput.val(rate.toFixed(2));

            var currentAcc = Math.max(1, Math.round(parseFloat(row.find('.cell-accepted').text()) || parseFloat(row.find('.input-receive').val()) || 1));

            var trackingHtml = '';
            var defaultPrefix = (code || 'SN-').replace(/[^a-zA-Z0-9]/g, '').toUpperCase() + '-';

            if (isBatch) {
                var defaultBatchNo = 'BAT-' + (code || 'LOT').replace(/[^a-zA-Z0-9]/g, '') + '-01';
                var defaultMfg = new Date().toISOString().split('T')[0];

                trackingHtml += `
                    <div class="mb-2">
                    <div class="d-flex align-items-center justify-content-between mb-1.5">
                        <label class="form-label fs-11 fw-bold text-uppercase text-warning mb-0">
                            <i class="feather-layers me-1"></i>Batch / Lot Inward Allocation
                        </label>
                        <button type="button" class="btn btn-xs btn-outline-warning fw-semibold btn-add-batch-row" data-idx="${idx}" data-code="${code || 'LOT'}">
                            <i class="feather-plus me-1"></i>+ Add Another Batch / Lot
                        </button>
                    </div>
                    <div id="batch_rows_container_${idx}" class="d-grid gap-2">
                        <div class="batch-split-row border p-2 rounded-3 bg-white shadow-xs" data-batch-idx="0">
                            <div class="row g-2 align-items-center">
                                <div class="col-md-3">
                                    <label class="fs-10 text-muted mb-0 fw-semibold">Batch No <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control form-control-sm font-monospace fw-bold text-dark" name="items[${idx}][batches][0][batch_number]" value="${defaultBatchNo}" required>
                                </div>
                                <div class="col-md-2">
                                    <label class="fs-10 text-muted mb-0 fw-semibold">Qty Rec. <span class="text-danger">*</span></label>
                                    <input type="number" step="0.0001" min="0.0001" class="form-control form-control-sm text-center font-monospace fw-bold text-primary batch-qty-input" data-idx="${idx}" name="items[${idx}][batches][0][received_qty]" value="${currentAcc.toFixed(2)}" required>
                                </div>
                                <div class="col-md-3">
                                    <label class="fs-10 text-muted mb-0 fw-semibold">Mfg Date</label>
                                    <input type="date" class="form-control form-control-sm text-dark fs-11" name="items[${idx}][batches][0][manufacturing_date]" value="${defaultMfg}">
                                </div>
                                <div class="col-md-3">
                                    <label class="fs-10 text-muted mb-0 fw-semibold">Expiry Date</label>
                                    <input type="date" class="form-control form-control-sm text-dark fs-11" name="items[${idx}][batches][0][expiry_date]" value="">
                                </div>
                            </div>
                        </div>
                    </div>
                    <div id="batch_error_${idx}" class="mt-1.5 fs-11 fw-bold p-2 rounded shadow-xs" style="display: none;"></div>
                    </div>
                `;
            }
            if (isSerial) {
                var nextStart = prodObj ? (prodObj.next_serial_start || 1001) : 1001;
                trackingHtml += `
                    <div class="d-flex align-items-center justify-content-between mb-1.5">
                        <label class="form-label fs-11 fw-bold text-uppercase text-primary mb-0">
                            <i class="feather-hash me-1"></i>Serial Numbers (Scan / Manual)
                        </label>
                        <div class="d-flex align-items-center gap-2">
                            <span class="badge bg-soft-warning text-warning fs-11 serial-count-badge" id="serial_count_badge_${idx}">0 / ${currentAcc} Serials</span>
                            <button type="button" class="btn btn-xs btn-soft-primary fw-semibold btn-auto-serial" 
                                    data-idx="${idx}" data-product-id="${prodId}" data-product="${prodName}" data-prefix="${defaultPrefix}" data-start="${nextStart}" data-count="${currentAcc}">
                                <i class="feather-zap me-1"></i>Auto-Generate
                            </button>
                        </div>
                    </div>
                    <textarea class="form-control form-control-sm fs-12 text-dark font-monospace serial-textarea" 
                              name="items[${idx}][serial_numbers]" id="serial_input_${idx}" data-idx="${idx}" data-product-id="${prodId}" rows="2"
                              placeholder="Scan barcodes or enter serial numbers separated by comma or new line..."></textarea>
                    <div id="serial_dup_msg_${idx}" class="mt-1" style="display: none;"></div>
                    <span class="fs-10 text-muted">Each scanned barcode or comma/newline registers 1 unique Serial Number${isBatch ? ' (linked to batch above)' : ''}.</span>
                `;
            }

            var trackingContainer = $('#tracking_container_' + idx);
            var remarksContainer = $('#remarks_container_' + idx);
            var remarkRow = $('#remark_row_' + idx);
            var toggleBtn = row.find('.btn-toggle-remark');

            if (isSerial || isBatch) {
                trackingContainer.html(trackingHtml).show();
                remarksContainer.removeClass('col-md-12').addClass('col-md-5');
                if (!remarkRow.is(':visible')) {
                    remarkRow.slideDown(150);
                    toggleBtn.find('i').removeClass('feather-plus').addClass('feather-minus');
                    toggleBtn.removeClass('bg-soft-primary text-primary').addClass('bg-soft-danger text-danger');
                    toggleBtn.find('.btn-lbl').text('{{ __('purchase.hide_lbl') }}');
                }
            } else {
                trackingContainer.html('').hide();
                remarksContainer.removeClass('col-md-5').addClass('col-md-12');
            }

            recalculateTotals();
            row.find('.input-receive').trigger('input');
        });

        $(document).on('click', '.remove-grn-row-btn', function() {
            var row = $(this).closest('tr.grn-item-row');
            var idx = row.data('idx');
            $('#remark_row_' + idx).remove();
            row.remove();

            if ($('#grnItemsTbody tr.grn-item-row').length === 0) {
                var poSelected = !!$('#po_selector').val();
                if (!poSelected) {
                    addManualItemRow();
                } else {
                    resetGrnItems();
                }
            } else {
                updateRowNumbers();
                recalculateTotals();
            }
        });

        function updateRowNumbers() {
            $('#grnItemsTbody tr.grn-item-row').each(function(i) {
                $(this).find('.row-number').text(i + 1);
            });
            var count = $('#grnItemsTbody tr.grn-item-row').length;
            $('#itemsCountBadge').text(count + ' ' + (count === 1 ? '{{ __('purchase.item') }}' : '{{ __('purchase.items') }}'));
        }

        $(document).on('click', '.btn-toggle-remark', function() {
            var target = $($(this).data('target'));
            var icon = $(this).find('i');
            var lbl = $(this).find('.btn-lbl');

            target.slideToggle(150);
            if (icon.hasClass('feather-plus')) {
                icon.removeClass('feather-plus').addClass('feather-minus');
                $(this).removeClass('bg-soft-primary text-primary').addClass('bg-soft-danger text-danger');
                lbl.text('{{ __('purchase.hide_lbl') }}');
            } else {
                icon.removeClass('feather-minus').addClass('feather-plus');
                $(this).removeClass('bg-soft-danger text-danger').addClass('bg-soft-primary text-primary');
                lbl.text('{{ __('purchase.note_lbl') }}');
            }
        });

        function updateAutoSerialPreview() {
            var prefix = $('#auto_serial_prefix').val().trim();
            var startNo = parseInt($('#auto_serial_start').val()) || 1001;
            var count = parseInt($('#auto_serial_count').val()) || 1;
            if (count <= 0) count = 1;

            var endNo = startNo + count - 1;
            if (count === 1) {
                $('#auto_serial_preview_text').text(prefix + startNo + ' (1 serial)');
            } else if (count === 2) {
                $('#auto_serial_preview_text').text(prefix + startNo + ', ' + prefix + endNo + ' (2 serials)');
            } else {
                $('#auto_serial_preview_text').text(prefix + startNo + ' ... ' + prefix + endNo + ' (' + count + ' serials)');
            }
        }

        $(document).on('input change', '#auto_serial_prefix, #auto_serial_start, #auto_serial_count', function() {
            updateAutoSerialPreview();
        });

        $(document).on('change', '#auto_serial_prefix', function() {
            var prodId = $('#auto_serial_prod_id').val();
            var prefix = $(this).val().trim();
            if (prodId) {
                $.ajax({
                    url: "{{ route('grns.next-serial-sequence') }}",
                    type: 'GET',
                    data: { product_id: prodId, prefix: prefix },
                    success: function(res) {
                        if (res.success && res.next_number) {
                            $('#auto_serial_start').val(res.next_number);
                            updateAutoSerialPreview();
                        }
                    }
                });
            }
        });

        $(document).on('click', '.btn-auto-serial', function() {
            var idx = $(this).data('idx');
            var prodId = $(this).data('product-id') || $('tr.grn-item-row[data-idx="' + idx + '"]').find('.product-select-dropdown').val() || $('tr.grn-item-row[data-idx="' + idx + '"]').find('input[name$="[product_id]"]').val();
            var product = $(this).data('product');
            var prefix = $(this).data('prefix') || 'SN-';
            var count = parseInt($(this).data('count')) || 1;
            var suggestedStart = parseInt($(this).data('start')) || 1001;

            var row = $('tr.grn-item-row[data-idx="' + idx + '"]');
            var acc = Math.round(parseFloat(row.find('.cell-accepted').text()) || count);

            $('#auto_serial_target_idx').val(idx);
            $('#auto_serial_prod_id').val(prodId);
            $('#autoSerialModalTitle').html('<i class="feather-zap me-1"></i>Auto-Generate Serials (' + product + ')');
            $('#auto_serial_prefix').val(prefix);
            $('#auto_serial_start').val(suggestedStart);
            $('#auto_serial_count').val(acc > 0 ? acc : 1);
            updateAutoSerialPreview();

            if (prodId) {
                $.ajax({
                    url: "{{ route('grns.next-serial-sequence') }}",
                    type: 'GET',
                    data: { product_id: prodId, prefix: prefix },
                    success: function(res) {
                        if (res.success && res.next_number) {
                            $('#auto_serial_start').val(res.next_number);
                            updateAutoSerialPreview();
                        }
                    }
                });
            }

            var modal = new bootstrap.Modal(document.getElementById('autoSerialModal'));
            modal.show();
        });

        $('#btn_confirm_auto_serial').on('click', function() {
            var idx = $('#auto_serial_target_idx').val();
            var prefix = $('#auto_serial_prefix').val().trim();
            var startNo = parseInt($('#auto_serial_start').val()) || 1001;
            var count = parseInt($('#auto_serial_count').val()) || 1;

            var serials = [];
            for (var i = 0; i < count; i++) {
                serials.push(prefix + (startNo + i));
            }

            var textarea = $('#serial_input_' + idx);
            textarea.val(serials.join(', ')).trigger('input');

            var modalEl = document.getElementById('autoSerialModal');
            var modal = bootstrap.Modal.getInstance(modalEl);
            if (modal) modal.hide();
        });

        $(document).on('click', '.btn-add-batch-row', function() {
            var idx = $(this).data('idx');
            var prodCode = $(this).data('code') || 'LOT';
            var container = $('#batch_rows_container_' + idx);
            var batchCount = container.children('.batch-split-row').length;
            var nextNum = (batchCount + 1).toString().padStart(2, '0');
            var batchNo = 'BAT-' + prodCode.replace(/[^a-zA-Z0-9]/g, '') + '-' + nextNum;
            var defaultMfg = new Date().toISOString().split('T')[0];
            // Inherit common expiry date from primary batch row (auto-fill, overridable per row)
            var primaryExp = container.find('.batch-split-row:first input[name$="[expiry_date]"]').val() || '';
            var isAlsoSerial = $('#serial_input_' + idx).length > 0;

            var serialBoxHtml = isAlsoSerial ? `
                        <div class="col-12 mt-1">
                            <label class="fs-10 text-primary mb-0 fw-semibold">Serial Numbers for this Batch (comma/newline; optional per-serial override)</label>
                            <textarea class="form-control form-control-sm font-monospace fs-11 batch-serial-textarea" data-idx="${idx}" name="items[${idx}][batches][${batchCount}][serial_numbers]" rows="1" placeholder="SN-001, SN-002..."></textarea>
                        </div>` : '';

            var newRowHtml = `
                <div class="batch-split-row border p-2 rounded-3 bg-white shadow-xs mt-2" data-batch-idx="${batchCount}">
                    <div class="row g-2 align-items-center">
                        <div class="col-md-3">
                            <label class="fs-10 text-muted mb-0 fw-semibold">Batch No <span class="text-danger">*</span></label>
                            <input type="text" 
                                   class="form-control form-control-sm font-monospace fw-bold text-dark" 
                                   name="items[${idx}][batches][${batchCount}][batch_number]" 
                                   placeholder="e.g. BAT-${nextNum}" 
                                   value="${batchNo}"
                                   required>
                        </div>
                        <div class="col-md-2">
                            <label class="fs-10 text-muted mb-0 fw-semibold">Qty Rec. <span class="text-danger">*</span></label>
                            <input type="number" step="0.0001" min="0.0001" 
                                   class="form-control form-control-sm text-center font-monospace fw-bold text-primary batch-qty-input" 
                                   name="items[${idx}][batches][${batchCount}][received_qty]" 
                                   value="1" required>
                        </div>
                        <div class="col-md-3">
                            <label class="fs-10 text-muted mb-0 fw-semibold">Mfg Date</label>
                            <input type="date" 
                                   class="form-control form-control-sm text-dark fs-11" 
                                   name="items[${idx}][batches][${batchCount}][manufacturing_date]" 
                                   value="${defaultMfg}">
                        </div>
                        <div class="col-md-3">
                            <label class="fs-10 text-muted mb-0 fw-semibold">Expiry Date</label>
                            <input type="date" 
                                   class="form-control form-control-sm text-dark fs-11 batch-expiry-input" 
                                   name="items[${idx}][batches][${batchCount}][expiry_date]" 
                                   value="${primaryExp}">
                        </div>
                        <div class="col-md-1 text-center pt-3">
                            <button type="button" class="btn btn-xs btn-link text-danger remove-batch-subrow-btn p-0 border-0" title="Remove Batch Line">
                                <i class="feather-trash-2 fs-14"></i>
                            </button>
                        </div>
                        ${serialBoxHtml}
                    </div>
                </div>
            `;

            container.append(newRowHtml);
            // If primary batch row exists and this item is batch+serial, also ensure row 0 has its own per-batch serial box
            if (isAlsoSerial && !container.find('.batch-split-row:first textarea[name$="[serial_numbers]"]').length) {
                container.find('.batch-split-row:first .row:first').append(`
                    <div class="col-12 mt-1">
                        <label class="fs-10 text-primary mb-0 fw-semibold">Serial Numbers for this Batch (comma/newline)</label>
                        <textarea class="form-control form-control-sm font-monospace fs-11 batch-serial-textarea" data-idx="${idx}" name="items[${idx}][batches][0][serial_numbers]" rows="1" placeholder="SN-001, SN-002..."></textarea>
                    </div>
                `);
            }
        });

        // Auto-propagate primary batch expiry to blank sibling batch rows (user can still override each row)
        $(document).on('change', '.batch-split-row:first input[name$="[expiry_date]"]', function () {
            var val = $(this).val();
            if (!val) return;
            $(this).closest('.d-grid').find('.batch-split-row:not(:first) input[name$="[expiry_date]"]').each(function () {
                if (!$(this).val()) $(this).val(val);
            });
        });

        $(document).on('click', '.remove-batch-subrow-btn', function() {
            var container = $(this).closest('.d-grid');
            var idxId = container.attr('id');
            $(this).closest('.batch-split-row').remove();
            if (idxId) {
                var idx = idxId.replace('batch_rows_container_', '');
                validateBatchAllocations(idx);
            }
        });

        function validateBatchAllocations(idx) {
            var row = $('tr.grn-item-row[data-idx="' + idx + '"]');
            var accVal = parseFloat(row.find('.cell-accepted').text()) || 0;
            var container = $('#batch_rows_container_' + idx);
            var errorDiv = $('#batch_error_' + idx);

            if (!container.length || !container.find('.batch-qty-input').length) return true;

            var totalAllocated = 0;
            container.find('.batch-qty-input').each(function() {
                totalAllocated += parseFloat($(this).val()) || 0;
            });

            totalAllocated = Math.round(totalAllocated * 10000) / 10000;
            var roundedAccepted = Math.round(accVal * 10000) / 10000;

            if (totalAllocated > roundedAccepted) {
                container.find('.batch-qty-input').addClass('border-danger text-danger');
                errorDiv.removeClass('bg-soft-success text-success bg-soft-info text-info bg-soft-warning text-warning')
                        .addClass('bg-soft-danger text-danger border border-danger-subtle d-block')
                        .html('<i class="feather-alert-triangle me-1 fs-12"></i>Batch Allocation Error: Total Batch Qty (' + totalAllocated + ') exceeds Accepted Item Qty (' + roundedAccepted + '). Please reduce batch quantities before saving.');
                return false;
            } else if (totalAllocated < roundedAccepted) {
                container.find('.batch-qty-input').removeClass('border-danger text-danger');
                errorDiv.removeClass('bg-soft-danger text-danger bg-soft-success text-success')
                        .addClass('bg-soft-warning text-warning border border-warning-subtle d-block')
                        .html('<i class="feather-info me-1 fs-12"></i>Batch Allocation Notice: Allocated ' + totalAllocated + ' of ' + roundedAccepted + ' Accepted Qty. Remaining ' + (Math.round((roundedAccepted - totalAllocated)*10000)/10000) + ' unassigned.');
                return true;
            } else {
                container.find('.batch-qty-input').removeClass('border-danger text-danger');
                errorDiv.removeClass('bg-soft-danger text-danger bg-soft-warning text-warning')
                        .addClass('bg-soft-success text-success border border-success-subtle d-block')
                        .html('<i class="feather-check-circle me-1 fs-12"></i>100% Batch Quantity Allocated (' + totalAllocated + ' / ' + roundedAccepted + ').');
                return true;
            }
        }

        $(document).on('input change', '.batch-qty-input', function() {
            var container = $(this).closest('.d-grid');
            var idxId = container.attr('id');
            if (idxId) {
                var idx = idxId.replace('batch_rows_container_', '');
                validateBatchAllocations(idx);
            }
        });

        $('form').on('submit', function(e) {
            var firstErrorIdx = null;
            var hasBatchError = false;

            $('.grn-item-row').each(function() {
                var idx = $(this).data('idx');
                if (!validateBatchAllocations(idx)) {
                    hasBatchError = true;
                    if (firstErrorIdx === null) {
                        firstErrorIdx = idx;
                    }
                }
            });

            if (hasBatchError) {
                e.preventDefault();
                showWarningModal(
                    'Batch Quantity Error',
                    'Total Batch Quantity allocated exceeds the Accepted Quantity for one or more items. Click below to jump directly to the error.',
                    function() {
                        if (firstErrorIdx !== null) {
                            var remarkRow = $('#remark_row_' + firstErrorIdx);
                            var toggleBtn = $('tr.grn-item-row[data-idx="' + firstErrorIdx + '"]').find('.btn-toggle-remark');
                            
                            if (remarkRow.length && !remarkRow.is(':visible')) {
                                remarkRow.slideDown(150);
                                toggleBtn.find('i').removeClass('feather-plus').addClass('feather-minus');
                                toggleBtn.removeClass('bg-soft-primary text-primary').addClass('bg-soft-danger text-danger');
                                toggleBtn.find('.btn-lbl').text('{{ __('purchase.hide_lbl') }}');
                            }

                            var targetError = $('#batch_error_' + firstErrorIdx);
                            if (targetError.length) {
                                $('html, body').animate({
                                    scrollTop: targetError.offset().top - 180
                                }, 450, function() {
                                    $('#batch_rows_container_' + firstErrorIdx).find('.batch-qty-input.border-danger').first().focus();
                                });
                            }
                        }
                    }
                );
                return false;
            }

            var firstDupErrorIdx = null;
            var hasDupSerialError = false;
            var dupErrorDetails = '';

            $('.grn-item-row').each(function() {
                var row = $(this);
                var idx = row.data('idx');
                var accVal = parseFloat(row.find('.cell-accepted').text()) || 0;
                var serialTextarea = $('#serial_input_' + idx);
                var prodId = serialTextarea.data('product-id') || row.find('.product-select-dropdown').val() || row.find('input[name$="[product_id]"]').val();

                if (serialTextarea.length && accVal > 0) {
                    var items = collectLineSerials(idx);
                    
                    var counts = {};
                    var internalDups = [];
                    items.forEach(function(s) {
                        counts[s] = (counts[s] || 0) + 1;
                        if (counts[s] === 2) internalDups.push(s);
                    });

                    var prodObj = availableProducts.find(p => String(p.id) === String(prodId));
                    var existingDb = prodObj && prodObj.existing_serials ? prodObj.existing_serials : [];
                    var dbDups = items.filter(s => existingDb.includes(s));

                    var combinedDups = [...new Set([...internalDups, ...dbDups])];
                    if (combinedDups.length > 0) {
                        hasDupSerialError = true;
                        if (firstDupErrorIdx === null) {
                            firstDupErrorIdx = idx;
                            dupErrorDetails = combinedDups.slice(0, 3).join(', ') + (combinedDups.length > 3 ? '...' : '');
                        }
                    }
                }
            });

            if (hasDupSerialError) {
                e.preventDefault();
                showWarningModal(
                    'Duplicate Serial Numbers',
                    'One or more serial numbers already exist in inventory or are duplicated (' + dupErrorDetails + '). Serial numbers must be globally unique per product.',
                    function() {
                        if (firstDupErrorIdx !== null) {
                            var remarkRow = $('#remark_row_' + firstDupErrorIdx);
                            var toggleBtn = $('tr.grn-item-row[data-idx="' + firstDupErrorIdx + '"]').find('.btn-toggle-remark');
                            
                            if (remarkRow.length && !remarkRow.is(':visible')) {
                                remarkRow.slideDown(150);
                                toggleBtn.find('i').removeClass('feather-plus').addClass('feather-minus');
                                toggleBtn.removeClass('bg-soft-primary text-primary').addClass('bg-soft-danger text-danger');
                                toggleBtn.find('.btn-lbl').text('{{ __('purchase.hide_lbl') }}');
                            }

                            var targetSerial = $('#serial_input_' + firstDupErrorIdx);
                            if (targetSerial.length) {
                                $('html, body').animate({
                                    scrollTop: targetSerial.offset().top - 180
                                }, 450, function() {
                                    targetSerial.focus();
                                });
                            }
                        }
                    }
                );
                return false;
            }

            var firstSerialErrorIdx = null;
            var hasSerialError = false;
            var serialRequiredCount = 0;
            var serialEnteredCount = 0;

            $('.grn-item-row').each(function() {
                var row = $(this);
                var idx = row.data('idx');
                var accVal = parseFloat(row.find('.cell-accepted').text()) || 0;
                var serialTextarea = $('#serial_input_' + idx);
                
                if (serialTextarea.length && accVal > 0) {
                    var isContinuous = String(serialTextarea.attr('data-is-continuous') || '0') === '1';
                    var items = collectLineSerials(idx);
                    var uniqueSerials = [...new Set(items)];
                    var requiredCount = getExpectedSerialCount(idx, accVal);
                    // Continuous UOMs allow blank serials (auto-generated on backend per Option C4)
                    if (isContinuous && uniqueSerials.length === 0) {
                        return;
                    }
                    if (!isContinuous && uniqueSerials.length < requiredCount) {
                        hasSerialError = true;
                        if (firstSerialErrorIdx === null) {
                            firstSerialErrorIdx = idx;
                            serialRequiredCount = requiredCount;
                            serialEnteredCount = uniqueSerials.length;
                        }
                    }
                }
            });

            if (hasSerialError) {
                e.preventDefault();
                showWarningModal(
                    'Serial Numbers Required',
                    'One or more serial-tracked items require serial numbers (' + serialEnteredCount + ' of ' + serialRequiredCount + ' entered). Please provide all required serials or use Auto-Generate before saving.',
                    function() {
                        if (firstSerialErrorIdx !== null) {
                            var remarkRow = $('#remark_row_' + firstSerialErrorIdx);
                            var toggleBtn = $('tr.grn-item-row[data-idx="' + firstSerialErrorIdx + '"]').find('.btn-toggle-remark');
                            
                            if (remarkRow.length && !remarkRow.is(':visible')) {
                                remarkRow.slideDown(150);
                                toggleBtn.find('i').removeClass('feather-plus').addClass('feather-minus');
                                toggleBtn.removeClass('bg-soft-primary text-primary').addClass('bg-soft-danger text-danger');
                                toggleBtn.find('.btn-lbl').text('{{ __('purchase.hide_lbl') }}');
                            }

                            var targetSerial = $('#serial_input_' + firstSerialErrorIdx);
                            if (targetSerial.length) {
                                $('html, body').animate({
                                    scrollTop: targetSerial.offset().top - 180
                                }, 450, function() {
                                    targetSerial.focus();
                                });
                            }
                        }
                    }
                );
                return false;
            }
        });

        var serialCheckTimers = {};

        function collectLineSerials(idx) {
            var all = [];
            var mainTa = $('#serial_input_' + idx);
            if (mainTa.length) {
                (mainTa.val() || '').split(/[\r\n,;]+/).forEach(function (s) {
                    s = s.trim();
                    if (s.length > 0) all.push(s);
                });
            }
            $('.batch-serial-textarea[data-idx="' + idx + '"], textarea[name^="items[' + idx + '][batches]["][name$="[serial_numbers]"]').each(function () {
                ($(this).val() || '').split(/[\r\n,;]+/).forEach(function (s) {
                    s = s.trim();
                    if (s.length > 0) all.push(s);
                });
            });
            return all;
        }

        function getExpectedSerialCount(idx, accVal) {
            var ta = $('#serial_input_' + idx);
            var isContinuous = String(ta.attr('data-is-continuous') || '0') === '1';
            if (!isContinuous) {
                return Math.round(accVal);
            }
            var mode = ta.attr('data-sizing-mode') || 'flexible';
            var chunk = 0;
            if (mode === 'semi_fixed') {
                chunk = parseFloat(ta.attr('data-qty-per-serial') || '0');
            } else {
                chunk = parseFloat($('input[name="items[' + idx + '][serial_base_qty]"]').val() || '0');
            }
            if (chunk > 0) {
                return Math.max(1, Math.ceil((accVal - 0.0001) / chunk));
            }
            return accVal > 0 ? 1 : 0;
        }

        function refreshLineSerialStatus(idx) {
            var textarea = $('#serial_input_' + idx);
            if (!textarea.length) return;
            var row = $('tr.grn-item-row[data-idx="' + idx + '"]');
            var prodId = textarea.data('product-id') || row.find('.product-select-dropdown').val() || row.find('input[name$="[product_id]"]').val();
            var accRaw = parseFloat(row.find('.cell-accepted').text()) || 0;
            var isContinuous = String(textarea.attr('data-is-continuous') || '0') === '1';
            var accVal = getExpectedSerialCount(idx, accRaw);

            var items = collectLineSerials(idx);
            var uniqueSerials = [...new Set(items)];
            var count = uniqueSerials.length;

            var internalDups = [];
            var seen = {};
            items.forEach(function(s) {
                if (seen[s]) internalDups.push(s);
                else seen[s] = true;
            });
            internalDups = [...new Set(internalDups)];

            var badge = $('#serial_count_badge_' + idx);
            var errorBox = $('#serial_dup_msg_' + idx);

            var prodObj = availableProducts.find(p => String(p.id) === String(prodId));
            var existingDb = prodObj && prodObj.existing_serials ? prodObj.existing_serials : [];
            var dbDups = uniqueSerials.filter(s => existingDb.includes(s));

            function renderErrors(allDups) {
                if (allDups.length > 0) {
                    textarea.addClass('border-danger text-danger');
                    badge.removeClass('bg-soft-success text-success bg-soft-warning text-warning')
                         .addClass('bg-soft-danger text-danger')
                         .html('<i class="feather-alert-triangle me-1"></i>Duplicates Found (' + allDups.length + ')');
                    errorBox.show().html(`
                        <div class="alert alert-danger py-1 px-2.5 fs-11 mb-0 border-0 rounded-2 shadow-xs">
                            <i class="feather-alert-triangle me-1"></i><strong>Duplicate Serial Detected:</strong> ${allDups.slice(0, 5).join(', ')}${allDups.length > 5 ? '... (+' + (allDups.length - 5) + ' more)' : ''} already exists in inventory or is duplicated. Each serial number must be globally unique!
                        </div>
                    `);
                } else {
                    textarea.removeClass('border-danger text-danger');
                    errorBox.hide().html('');
                    if (accVal > 0 && count === accVal) {
                        badge.removeClass('bg-soft-warning text-warning bg-soft-danger text-danger')
                             .addClass('bg-soft-success text-success')
                             .html('<i class="feather-check-circle me-1"></i>' + count + ' / ' + accVal + ' Serials Verified');
                    } else if (count > 0) {
                        badge.removeClass('bg-soft-success text-success bg-soft-danger text-danger')
                             .addClass('bg-soft-warning text-warning')
                             .text(count + ' / ' + accVal + ' Serials Entered');
                    } else if (isContinuous) {
                        badge.removeClass('bg-soft-success text-success bg-soft-danger text-danger')
                             .addClass('bg-soft-warning text-warning')
                             .text('0 / ' + accVal + ' Serial(s) — auto-gen if blank');
                    } else {
                        badge.removeClass('bg-soft-success text-success bg-soft-danger text-danger')
                             .addClass('bg-soft-warning text-warning')
                             .text('0 / ' + accVal + ' Serials');
                    }
                }
            }

            var currentDups = [...new Set([...internalDups, ...dbDups])];
            renderErrors(currentDups);

            clearTimeout(serialCheckTimers[idx]);
            if (prodId && uniqueSerials.length > 0) {
                serialCheckTimers[idx] = setTimeout(function() {
                    $.ajax({
                        url: "{{ route('grns.validate-serials') }}",
                        type: 'POST',
                        data: {
                            _token: "{{ csrf_token() }}",
                            product_id: prodId,
                            serials: uniqueSerials
                        },
                        success: function(res) {
                            var combined = [...new Set([...internalDups, ...(res.all_duplicates || [])])];
                            renderErrors(combined);
                        }
                    });
                }, 350);
            }
        }

        $(document).on('input change', '.serial-textarea, .batch-serial-textarea, .serial-base-qty-input', function() {
            var el = $(this);
            var idx = el.data('idx');
            if (idx === undefined) {
                var m = (el.attr('name') || '').match(/^items\[(\d+)\]/);
                if (m) idx = m[1];
            }
            if (idx !== undefined) refreshLineSerialStatus(idx);
        });

        $(document).on('input change', '.input-receive, .input-reject, .input-unit-rate', function() {
            var row = $(this).closest('tr.grn-item-row');
            var idx = row.data('idx');
            var isPoRow = !row.hasClass('manual-item-row');

            var receiveInput = row.find('.input-receive');
            var rejectInput = row.find('.input-reject');
            var rateInput = row.find('.input-unit-rate');

            var recVal = parseFloat(receiveInput.val()) || 0;
            var rejVal = parseFloat(rejectInput.val()) || 0;

            if (isPoRow) {
                var remaining = parseFloat(row.find('.item-remaining').data('remaining')) || 0;
                if (recVal > remaining) {
                    showWarningModal('Quantity Exceeded', '{{ __('purchase.js_rec_qty_exceed_rem') }} (' + remaining.toFixed(2) + ')');
                    recVal = remaining;
                    receiveInput.val(recVal.toFixed(2));
                }
            }

            if (rejVal > recVal) {
                showWarningModal('Quantity Exceeded', '{{ __('purchase.js_rej_qty_exceed_rec') }} (' + recVal.toFixed(2) + ')');
                rejVal = recVal;
                rejectInput.val(rejVal.toFixed(2));
            }

            var remarkRow = $('#remark_row_' + idx);
            var toggleBtn = row.find('.btn-toggle-remark');
            if (rejVal > 0 && !remarkRow.is(':visible')) {
                remarkRow.slideDown(150);
                toggleBtn.find('i').removeClass('feather-plus').addClass('feather-minus');
                toggleBtn.removeClass('bg-soft-primary text-primary').addClass('bg-soft-danger text-danger');
                toggleBtn.find('.btn-lbl').text('{{ __('purchase.hide_lbl') }}');
            }

            var accVal = Math.max(0, recVal - rejVal);
            var rateVal = rateInput.length ? (parseFloat(rateInput.val()) || 0) : (parseFloat(row.find('td:nth-child(9)').text()) || 0);
            var totalAmt = accVal * rateVal;

            row.find('.cell-accepted').text(accVal.toFixed(2));
            row.find('.cell-total').text(totalAmt.toFixed(2));

            // Sync auto-generate serial count
            row.find('.btn-auto-serial').attr('data-count', Math.max(1, Math.round(accVal)));

            $('#serial_input_' + idx).trigger('input');
            recalculateTotals();
        });

        function recalculateTotals() {
            var totalRec = 0;
            var totalRej = 0;
            var totalAcc = 0;
            var totalAmt = 0;

            $('tr.grn-item-row').each(function() {
                var rec = parseFloat($(this).find('.input-receive').val()) || 0;
                var rej = parseFloat($(this).find('.input-reject').val()) || 0;
                var acc = parseFloat($(this).find('.cell-accepted').text()) || 0;
                var amt = parseFloat($(this).find('.cell-total').text()) || 0;

                totalRec += rec;
                totalRej += rej;
                totalAcc += acc;
                totalAmt += amt;
            });

            $('#footTotalReceive').text(totalRec.toFixed(2));
            $('#footTotalReject').text(totalRej.toFixed(2));
            $('#footTotalAccepted').text(totalAcc.toFixed(2));
            $('#footTotalAmount').text(totalAmt.toFixed(2));
        }
    });
</script>

<div class="modal fade" id="autoSerialModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-primary text-white py-2.5 px-3">
                <h6 class="modal-title fw-bold text-white fs-13 mb-0" id="autoSerialModalTitle">
                    <i class="feather-zap me-1"></i>Auto-Generate Serial Numbers
                </h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-3">
                <input type="hidden" id="auto_serial_target_idx" value="">
                <input type="hidden" id="auto_serial_prod_id" value="">
                <div class="mb-2">
                    <label class="form-label fs-11 fw-bold text-muted text-uppercase mb-1">Prefix</label>
                    <input type="text" id="auto_serial_prefix" class="form-control form-control-sm font-monospace" placeholder="e.g. SN-LAP-">
                </div>
                <div class="mb-2">
                    <div class="d-flex align-items-center justify-content-between mb-1">
                        <label class="form-label fs-11 fw-bold text-muted text-uppercase mb-0">Start Number</label>
                        <span class="fs-10 text-success fw-bold"><i class="feather-check me-0.5"></i>Next Available</span>
                    </div>
                    <input type="number" id="auto_serial_start" class="form-control form-control-sm font-monospace" value="1001" min="1">
                </div>
                <div class="mb-2">
                    <label class="form-label fs-11 fw-bold text-muted text-uppercase mb-1">Quantity</label>
                    <input type="number" id="auto_serial_count" class="form-control form-control-sm font-monospace" value="1" min="1">
                </div>
                <div class="p-2 rounded bg-light border fs-11 text-muted mb-3 font-monospace" id="auto_serial_preview_box" style="word-break: break-all;">
                    Preview: <span class="fw-bold text-dark" id="auto_serial_preview_text">...</span>
                </div>
                <div class="d-grid">
                    <button type="button" class="btn btn-sm btn-primary fw-semibold" id="btn_confirm_auto_serial">
                        <i class="feather-check-circle me-1"></i>Generate & Fill
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
    function handleGrnBarcodeScan() {
        const input = document.getElementById('fastBarcodeScanInput');
        const code = input ? input.value.trim() : '';
        if (!code) return;

        fetch("{{ route('inventory.products.barcodeLookup') }}?code=" + encodeURIComponent(code), {
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        })
            .then(res => res.json())
            .then(data => {
                if (data.success && data.product) {
                    const prod = data.product;
                    let existing = availableProducts.find(p => String(p.id) === String(prod.id));
                    if (!existing) {
                        availableProducts.push({
                            id: prod.id,
                            name: prod.name,
                            code: prod.sku || prod.barcode || '',
                            hsn_sac: prod.hsn_sac || '',
                            uom_name: prod.uom || 'Pcs',
                            cost_price: prod.cost_price || 0,
                            track_serial_number: !!prod.track_serial_number,
                            track_batch: !!prod.track_batch
                        });
                    }

                    let foundMatch = false;
                    
                    document.querySelectorAll('#grnItemsTbody tr.grn-item-row').forEach(row => {
                        const prodSelect = row.querySelector('.product-select-dropdown');
                        const prodHidden = row.querySelector('input[name$="[product_id]"]');
                        const currentProdId = prodSelect ? prodSelect.value : (prodHidden ? prodHidden.value : null);

                        if (currentProdId == prod.id) {
                            const rxInput = row.querySelector('.input-receive');
                            if (rxInput) {
                                rxInput.value = (parseFloat(rxInput.value) || 0) + 1;
                                $(rxInput).trigger('input');
                                foundMatch = true;

                                if (data.is_serial && data.serial_number) {
                                    const rowIdx = row.getAttribute('data-idx');
                                    const serialArea = document.querySelector(`#serial_input_${rowIdx}`);
                                    if (serialArea) {
                                        let currentVals = serialArea.value.split(/[\r\n,]+/).map(s => s.trim()).filter(Boolean);
                                        if (!currentVals.includes(data.serial_number)) {
                                            currentVals.push(data.serial_number);
                                            serialArea.value = currentVals.join(', ');
                                            $(serialArea).trigger('input');
                                        }
                                    }
                                }
                            }
                        }
                    });

                    if (!foundMatch) {
                        const poSelected = !!$('#po_selector').val();
                        if (!poSelected) {
                            addManualItemRow(prod.id);
                            foundMatch = true;

                            if (data.is_serial && data.serial_number) {
                                setTimeout(function() {
                                    const lastRow = $('#grnItemsTbody tr.manual-item-row').last();
                                    const lastIdx = lastRow.data('idx');
                                    const sInput = $('#serial_input_' + lastIdx);
                                    if (sInput.length) {
                                        sInput.val(data.serial_number).trigger('input');
                                    }
                                }, 150);
                            }
                        } else {
                            alert('Scanned item (' + prod.name + ') is not present in the selected Purchase Order items.');
                        }
                    }
                    input.value = '';
                } else {
                    alert('Product Not Found for scanned code: ' + code);
                    input.value = '';
                }
            })
            .catch(err => {
                alert('Barcode lookup failed: ' + code);
                input.value = '';
            });
    }

    document.getElementById('fastBarcodeScanInput')?.addEventListener('keypress', function(e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            handleGrnBarcodeScan();
        }
    });
    document.getElementById('fastBarcodeScanBtn')?.addEventListener('click', function(e) {
        e.preventDefault();
        handleGrnBarcodeScan();
    });
</script>
@endpush
