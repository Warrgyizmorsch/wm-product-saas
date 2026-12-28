@extends('layouts.duralux')

@section('title', __('purchase.create_purchase_order') . ' | SaaS ERP')
@section('page-title', __('purchase.new_purchase_order'))
@section('breadcrumb')
    <a href="{{ route('purchase.orders.index') }}">{{ __('purchase.purchase_orders') }}</a> &gt; {{ __('purchase.create') }}
@endsection

@push('styles')
    <link rel="stylesheet" href="{{ asset('assets/vendors/css/select2.min.css') }}">
    <link rel="stylesheet" href="{{ asset('assets/vendors/css/select2-theme.min.css') }}">
    <style>
        .odoo-sheet {
            background: #ffffff;
            border-radius: 4px;
        }

        /* Prevent Select2 container from causing overflow in table cells */
        .select2-container {
            width: 100% !important;
            max-width: 100% !important;
        }

        /* Desktop: fixed layout fits container width without horizontal scrollbar */
        @media (min-width: 992px) {
            #poItemsTable {
                table-layout: fixed;
                width: 100% !important;
            }
            .table-responsive {
                overflow-x: hidden !important;
            }
        }

        /* Mobile/Tablet: keep line-item table columns readable inside horizontal scroll container */
        @media (max-width: 991.98px) {
            #poItemsTable {
                min-width: 780px;
                table-layout: auto;
            }
            #poItemsTable th {
                white-space: nowrap;
            }
        }
        
        .tax-column, .discount-column {
            display: none;
        }
        .summary-input-group {
            width: 180px;
        }

        /* WCAG 2.4.7 Focus Visible: ensure every keyboard Tab stop has a visible focus indicator */
        #createPoForm input:focus,
        #createPoForm select:focus,
        #createPoForm textarea:focus,
        #createPoForm button:focus,
        #createPoForm a:focus,
        #createPoForm .select2-selection:focus,
        #createPoForm .ql-editor:focus,
        #createPoForm .ql-picker-label:focus {
            outline: 2px solid #2563eb !important;
            outline-offset: 2px;
            box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.25) !important;
        }

        /* Mobile touch target minimum (WCAG / A11Y-01: >= 44px on narrow viewports) */
        @media (max-width: 767.98px) {
            #createPoForm .form-control,
            #createPoForm .form-select,
            #createPoForm .form-control-sm,
            #createPoForm .form-select-sm,
            #createPoForm .btn,
            #createPoForm button {
                min-height: 44px;
            }
            #createPoForm .btn,
            #createPoForm button {
                min-width: 44px;
            }
            #createPoForm .select2-container .select2-selection--single {
                min-height: 44px !important;
                height: auto !important;
                display: flex;
                align-items: center;
            }
            #createPoForm .select2-container .select2-selection--single .select2-selection__arrow {
                height: 42px !important;
            }
            #fastBarcodeScanInput {
                min-height: 44px;
                min-width: 140px;
            }
        }
    </style>
@endpush

@section('content')
    @php
        $currency = tenant()?->settings['currency'] ?? 'INR';
    @endphp
    <div class="row text-dark">
        <div class="col-12">
            <div class="card border-0 shadow-sm p-4 p-md-5 bg-white">
                <form action="{{ route('purchase.orders.store') }}" method="POST" id="createPoForm" class="odoo-sheet">
                    @csrf
                    <input type="hidden" name="rfq_id" value="{{ $selectedRfqId ?? old('rfq_id', request('rfq_id')) }}">
                    <input type="hidden" name="reference" value="{{ $prefilledReference ?? old('reference', request('reference')) }}">
                    <input type="hidden" name="supplier_quotation_number" value="{{ $prefilledSupplierQuoteNo ?? old('supplier_quotation_number', request('supplier_quotation_number')) }}">
                    @foreach($requisitionItemIds ?? [] as $itemId)
                        <input type="hidden" name="requisition_item_ids[]" value="{{ $itemId }}">
                    @endforeach

                    <!-- Header bar -->
                    <div class="d-flex justify-content-between align-items-center mb-4 pb-2 border-bottom flex-wrap gap-2">
                        <div>
                            <h4 class="fw-bold text-dark mb-0">{{ __('purchase.create_purchase_order') }}</h4>
                            <small class="text-muted fs-12">{{ __('purchase.create_po_help') }}</small>
                        </div>
                    </div>

                    @if(!empty($selectedRfqId) && !empty($prefilledReference))
                        <div class="alert alert-info py-2 px-3 mb-4 d-flex align-items-center justify-content-between rounded border-0 shadow-2xs" style="background-color: #eff6ff; color: #1e40af; border: 1px solid #bfdbfe !important;">
                            <div class="d-flex align-items-center gap-2">
                                <i class="feather-link fs-16 text-primary"></i>
                                <div>
                                    <span class="fw-bold">{{ __('purchase.converted_from_rfq') }}:</span>
                                    <span class="badge bg-primary text-white ms-1">{{ $prefilledReference }}</span>
                                    @if(!empty($prefilledSupplierQuoteNo))
                                        <span class="ms-2 text-muted">&bull; <strong>{{ __('purchase.supplier_quotation_no') }}:</strong> {{ $prefilledSupplierQuoteNo }}</span>
                                    @endif
                                </div>
                            </div>
                            <a href="{{ route('purchase.rfqs.show', $selectedRfqId) }}" class="btn btn-xs btn-outline-primary bg-white" target="_blank">
                                <i class="feather-external-link me-1"></i>{{ __('purchase.view_rfq') }}
                            </a>
                        </div>
                    @endif

                    <div class="row g-4 fs-13 text-dark">
                        <!-- Left Panel: Supplier & Location details -->
                        <div class="col-md-6 border-end">
                            <h6 class="fw-bold text-primary mb-3">{{ __('purchase.supplier_location_details') }}</h6>

                            <x-ui.odoo-form-ui type="select" label="{{ __('purchase.location_warehouse') }}" name="location" id="locationSelect" required="true">
                                <option value="">{{ __('purchase.select_warehouse') }}</option>
                                @foreach($warehouses as $w)
                                    <option value="{{ $w->name }}" @selected(old('location', request('location')) == $w->name || request('warehouse_id') == $w->id)>{{ $w->name }}</option>
                                @endforeach
                            </x-ui.odoo-form-ui>

                            @php
                                $activeCompany = company() ?? (current_company_id() ? \App\Domains\HRMS\Models\Company::find(current_company_id()) : null) ?? \App\Domains\HRMS\Models\Company::first();
                                $companyGstin = strtoupper(trim((string) ($activeCompany?->gst_number ?? $activeCompany?->tax_number ?? $activeCompany?->gstin ?? '')));
                                if (empty($companyGstin)) {
                                    $gstConfig = \App\Models\GstConfiguration::getForCurrentContext();
                                    if ($gstConfig && $gstConfig->seller_gstin) {
                                        $companyGstin = strtoupper(trim((string) $gstConfig->seller_gstin));
                                    }
                                }
                                $companyCleanGst = preg_replace('/[^0-9A-Za-z]/', '', $companyGstin);
                                $companyGstPrefix = substr($companyCleanGst, 0, 2);
                                $companyState = strtolower(trim((string) ($activeCompany?->state ?? '')));
                            @endphp

                            <x-ui.odoo-form-ui type="select" label="{{ __('purchase.supplier_name') }}" name="vendor_id" id="vendorSelect" required="true" data-company-gst-prefix="{{ $companyGstPrefix }}" data-company-state="{{ $companyState }}">
                                <option value="">{{ __('purchase.select_supplier') }}</option>
                                @foreach($vendors as $v)
                                    @php
                                        $vendorGstin = strtoupper(trim((string) ($v->gstin ?? $v->tax_number ?? '')));
                                        $vendorCleanGst = preg_replace('/[^0-9A-Za-z]/', '', $vendorGstin);
                                        $vendorGstPrefix = substr($vendorCleanGst, 0, 2);
                                        $vendorState = strtolower(trim((string) ($v->billing_state ?? $v->state ?? '')));

                                        // Determine GST type based on first 2 digits of Company GST vs Vendor GSTIN
                                        if (!empty($companyGstPrefix) && !empty($vendorGstPrefix)) {
                                            $computedGstType = ($companyGstPrefix === $vendorGstPrefix) ? 'cgst_sgst' : 'igst';
                                        } elseif (!empty($companyState) && !empty($vendorState)) {
                                            $computedGstType = ($companyState === $vendorState) ? 'cgst_sgst' : 'igst';
                                        } else {
                                            $computedGstType = 'cgst_sgst';
                                        }
                                    @endphp
                                    <option value="{{ $v->id }}" 
                                        data-code="{{ $v->code }}" 
                                        data-phone="{{ $v->phone }}" 
                                        data-email="{{ $v->email }}"
                                        data-address="{{ $v->address }}"
                                        data-gst-prefix="{{ $vendorGstPrefix }}"
                                        data-gst-type="{{ $computedGstType }}"
                                        @selected(old('vendor_id', $selectedVendorId ?? request('vendor_id')) == $v->id)>
                                        {{ $v->name }} {{ $v->code ? '('.$v->code.')' : '' }}
                                    </option>
                                @endforeach
                            </x-ui.odoo-form-ui>

                            <x-ui.odoo-form-ui type="input" label="{{ __('purchase.po_no') }}" name="po_number_dummy" value="[{{ __('purchase.auto_generated') }}]" readonly="true" />

                            <x-ui.odoo-form-ui type="select" label="{{ __('purchase.load_from_pr') }}" name="purchase_requisition_id" id="requisitionSelect">
                                <option value="">{{ __('purchase.direct_po_no_pr') }}</option>
                                @foreach($requisitions as $pr)
                                    <option value="{{ $pr->id }}" @selected($selectedRequisitionId == $pr->id)>
                                        {{ $pr->requisition_number }} ({{ $pr->requester?->name ?? 'System' }} - {{ $pr->requisition_date->format('d-M-Y') }})
                                    </option>
                                @endforeach
                            </x-ui.odoo-form-ui>
                        </div>

                        <!-- Right Panel: Dates, Discount & Tax Types -->
                        <div class="col-md-6">
                            <h6 class="fw-bold text-primary mb-3">{{ __('purchase.dates_options') }}</h6>

                            <x-ui.odoo-form-ui type="input" label="{{ __('purchase.order_date') }}" name="date" inputType="date" :value="old('date', date('Y-m-d'))" required="true" />
                            <x-ui.odoo-form-ui type="input" label="{{ __('purchase.delivery_date') }}" name="delivery_date" id="deliveryDateInput" inputType="date" :value="old('delivery_date', $prefilledExpectedDate ?? '')" />

                            <x-ui.odoo-form-ui type="select" label="{{ __('purchase.discount_option') }}" name="discount_type" id="discountTypeSelect" required="true">
                                <option value="without_discount" @selected(old('discount_type') === 'without_discount')>{{ __('purchase.without_discount') }}</option>
                                <option value="item_wise" @selected(old('discount_type') === 'item_wise')>{{ __('purchase.discount_item_level') }}</option>
                                <option value="order_wise" @selected(old('discount_type') === 'order_wise')>{{ __('purchase.discount_order_level') }}</option>
                            </x-ui.odoo-form-ui>

                            <x-ui.odoo-form-ui type="select" label="{{ __('purchase.tax_option') }}" name="tax_type" id="taxTypeSelect" required="true">
                                <option value="without_tax" @selected(old('tax_type') === 'without_tax')>{{ __('purchase.without_tax') }}</option>
                                <option value="item_wise_tax" @selected(old('tax_type') === 'item_wise_tax')>{{ __('purchase.item_wise_tax') }}</option>
                                <option value="order_wise_tax" @selected(old('tax_type', 'order_wise_tax') === 'order_wise_tax')>{{ __('purchase.order_wise_tax') }}</option>
                            </x-ui.odoo-form-ui>

                            @php
                                $defaultGstType = 'cgst_sgst';
                                $initialVendorId = old('vendor_id', request('vendor_id'));
                                if ($initialVendorId) {
                                    $initialVendor = $vendors->firstWhere('id', $initialVendorId);
                                    if ($initialVendor) {
                                        $iVGstin = strtoupper(trim((string) ($initialVendor->gstin ?? $initialVendor->tax_number ?? '')));
                                        $iVClean = preg_replace('/[^0-9A-Za-z]/', '', $iVGstin);
                                        $iVPrefix = substr($iVClean, 0, 2);
                                        if (!empty($companyGstPrefix) && !empty($iVPrefix)) {
                                            $defaultGstType = ($companyGstPrefix === $iVPrefix) ? 'cgst_sgst' : 'igst';
                                        }
                                    }
                                }
                            @endphp
                            <div id="gstTypeContainer">
                                <x-ui.odoo-form-ui type="select" label="{{ __('purchase.gst_type') }}" name="gst_type" id="gstTypeSelect" required="true">
                                    <option value="cgst_sgst" @selected(old('gst_type', $defaultGstType) === 'cgst_sgst')>{{ __('purchase.gst_intra_state') }}</option>
                                    <option value="igst" @selected(old('gst_type', $defaultGstType) === 'igst')>{{ __('purchase.gst_inter_state') }}</option>
                                </x-ui.odoo-form-ui>
                            </div>

                            <x-ui.odoo-form-ui type="select" :label="__('purchase.freight_terms')" name="freight_terms" id="freightTermsSelect">
                                <option value="to_pay" @selected(old('freight_terms', 'to_pay') === 'to_pay')>{{ __('purchase.freight_to_pay') }}</option>
                                <option value="to_be_billed" @selected(old('freight_terms') === 'to_be_billed')>{{ __('purchase.freight_to_be_billed') }}</option>
                                <option value="prepaid" @selected(old('freight_terms') === 'prepaid')>{{ __('purchase.freight_prepaid') }}</option>
                                <option value="customer_pickup" @selected(old('freight_terms') === 'customer_pickup')>{{ __('purchase.freight_customer_pickup') }}</option>
                            </x-ui.odoo-form-ui>

                            <x-ui.odoo-form-ui type="input" :label="__('purchase.freight_amount') . ' (' . active_currency_symbol() . ')'" name="freight_amount" id="freightAmountInput" inputType="number" step="0.01" min="0" :value="old('freight_amount', '0.00')" />
                        </div>
                    </div>

                    <!-- Items Table -->
                    <div class="mt-5">
                        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3 pb-2 border-bottom">
                            <h5 class="fw-bold text-dark mb-0 fs-14"><i class="feather-layers text-primary me-2"></i>{{ __('purchase.po_line_items') }}</h5>
                            <div class="d-flex align-items-center gap-2" style="width: 100%; max-width: 420px;">
                                <div class="input-group input-group-sm shadow-2xs rounded overflow-hidden" style="border: 1px solid #cbd5e1 !important;">
                                    <span class="input-group-text bg-primary text-white border-0 px-3 fw-semibold"><i class="feather-camera me-1"></i> {{ __('purchase.barcode') }}</span>
                                    <input type="text" id="fastBarcodeScanInput" class="form-control border-0 bg-white" placeholder="{{ __('purchase.scan_barcode_sku') }}" aria-label="{{ __('purchase.scan_barcode_sku') }}" autocomplete="off" style="font-size: 13px;">
                                    <button type="button" class="btn btn-primary border-0 px-3" id="fastBarcodeScanBtn" aria-label="Scan barcode or SKU"><i class="feather-search"></i></button>
                                </div>
                            </div>
                        </div>
                        <div class="table-responsive">
                            <x-ui.odoo-form-ui type="table" id="poItemsTable">
                                <thead>
                                    <tr>
                                        <th style="width: 9%">{{ __('purchase.type') }}</th>
                                        <th style="width: 34%">{{ __('purchase.product') }} <span class="text-danger">*</span></th>
                                        <th class="text-end" style="width: 8%">{{ __('purchase.qty') }} <span class="text-danger">*</span></th>
                                        <th class="text-end" style="width: 8%">{{ __('purchase.rate') }} ({{ active_currency_symbol() }}) <span class="text-danger">*</span></th>
                                        <th class="text-end" style="width: 8%">{{ __('purchase.amount') }} ({{ active_currency_symbol() }})</th>
                                        
                                        <!-- Discount Columns -->
                                        <th class="text-end discount-column" style="width: 6%">{{ __('purchase.disc_percent') }}</th>
                                        <th class="text-end discount-column" style="width: 8%">{{ __('purchase.disc_amt') }} ({{ active_currency_symbol() }})</th>
                                        
                                        <!-- Tax Columns (Item Wise) -->
                                        <th class="text-end tax-column" style="width: 8%">{{ __('purchase.tax_percent') }}</th>
                                        <th class="text-end tax-column" style="width: 10%">{{ __('purchase.tax_amt') }} ({{ active_currency_symbol() }})</th>

                                        <th class="text-end" style="width: 11%">{{ __('purchase.total_amt') }} ({{ active_currency_symbol() }})</th>
                                        <th style="width: 3%"></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <!-- Prefilled items (if loaded from request query or old input) -->
                                    @if(old('items') && is_array(old('items')))
                                        @foreach(old('items') as $idx => $item)
                                            <tr class="item-row" data-index="{{ $idx }}">
                                                <td>
                                                    <select name="items[{{ $idx }}][line_type]" class="odoo-table-select line-type-select" data-row="{{ $idx }}" aria-label="Line type">
                                                        <option value="stock" @selected(($item['line_type'] ?? 'stock') === 'stock')>{{ __('purchase.stock') }}</option>
                                                        <option value="asset" @selected(($item['line_type'] ?? 'stock') === 'asset')>{{ __('purchase.asset') }}</option>
                                                        <option value="expense" @selected(($item['line_type'] ?? 'stock') === 'expense')>{{ __('purchase.expense') }}</option>
                                                    </select>
                                                </td>
                                                <td>
                                                    <x-ui.odoo-form-ui type="select" name="items[{{ $idx }}][product_id]" class="product-select" required="true">
                                                        <option value="">{{ __('purchase.select_product') }}</option>
                                                        @foreach($products as $p)
                                                            <option value="{{ $p->id }}" data-cost="{{ convert_from_base($p->unit_cost ?? $p->cost_price ?? 0.00) }}" data-tax-rate="{{ $p->gst_rate ?? 0.00 }}" @selected($p->id == $item['product_id'])>
                                                                {{ $p->name }} ({{ $p->sku ?: __('purchase.no_sku') }})
                                                            </option>
                                                        @endforeach
                                                    </x-ui.odoo-form-ui>
                                                    <input type="text" name="items[{{ $idx }}][description]" class="odoo-table-input item-description-input d-none mt-1" placeholder="{{ __('purchase.describe_item_placeholder') }}" value="{{ $item['description'] ?? '' }}">
                                                    <select name="items[{{ $idx }}][asset_category_id]" class="odoo-table-select asset-category-select d-none mt-1" data-row="{{ $idx }}">
                                                        <option value="">{{ __('purchase.select_category') }}</option>
                                                        @foreach($assetCategories as $cat)
                                                            <option value="{{ $cat->id }}" @selected(($item['asset_category_id'] ?? null) == $cat->id)>{{ $cat->name }}</option>
                                                        @endforeach
                                                    </select>
                                                    <select name="items[{{ $idx }}][chart_of_account_id]" class="odoo-table-select expense-account-select d-none mt-1" data-row="{{ $idx }}">
                                                        <option value="">{{ __('purchase.select_account') }}</option>
                                                        @foreach($expenseAccounts as $acc)
                                                            <option value="{{ $acc->id }}" @selected(($item['chart_of_account_id'] ?? null) == $acc->id)>{{ $acc->code }} - {{ $acc->name }}</option>
                                                        @endforeach
                                                    </select>
                                                </td>
                                                <td>
                                                    <x-ui.odoo-form-ui type="input" inputType="number" name="items[{{ $idx }}][quantity]" class="text-end qty-input" step="0.0001" min="0.0001" required="true" :value="$item['quantity']" />
                                                </td>
                                                <td>
                                                    <x-ui.odoo-form-ui type="input" inputType="number" name="items[{{ $idx }}][rate]" class="text-end rate-input" step="0.01" min="0" required="true" :value="$item['rate']" />
                                                </td>
                                                <td>
                                                    <x-ui.odoo-form-ui type="input" inputType="number" name="items[{{ $idx }}][amount]" class="text-end amount-input" step="0.01" min="0" readonly="true" :value="$item['quantity'] * $item['rate']" />
                                                </td>
                                                <!-- Discount -->
                                                <td class="discount-column">
                                                    <x-ui.odoo-form-ui type="input" inputType="number" name="items[{{ $idx }}][discount_percent]" class="text-end disc-percent-input" step="0.01" min="0" max="100" value="0.00" />
                                                </td>
                                                <td class="discount-column">
                                                    <x-ui.odoo-form-ui type="input" inputType="number" name="items[{{ $idx }}][discount_amount]" class="text-end disc-amount-input" step="0.01" readonly="true" value="0.00" />
                                                </td>
                                                <!-- Tax rates (Percent and Amount columns) -->
                                                <td class="tax-column">
                                                    <x-ui.odoo-form-ui type="input" inputType="number" name="items[{{ $idx }}][tax_percent]" class="text-end tax-percent-input" step="0.01" min="0" value="0.00" />
                                                    <!-- Hidden splits calculated by JS -->
                                                    <input type="hidden" name="items[{{ $idx }}][cgst_percent]" class="cgst-percent-input" value="0.00">
                                                    <input type="hidden" name="items[{{ $idx }}][sgst_percent]" class="sgst-percent-input" value="0.00">
                                                    <input type="hidden" name="items[{{ $idx }}][igst_percent]" class="igst-percent-input" value="0.00">
                                                    <input type="hidden" name="items[{{ $idx }}][cgst_amount]" class="cgst-amount-input" value="0.00">
                                                    <input type="hidden" name="items[{{ $idx }}][sgst_amount]" class="sgst-amount-input" value="0.00">
                                                    <input type="hidden" name="items[{{ $idx }}][igst_amount]" class="igst-amount-input" value="0.00">
                                                </td>
                                                <td class="tax-column">
                                                    <x-ui.odoo-form-ui type="input" inputType="number" name="items[{{ $idx }}][tax_amount]" class="text-end tax-amount-input" step="0.01" readonly="true" value="0.00" />
                                                </td>
                                                <td>
                                                    <x-ui.odoo-form-ui type="input" inputType="number" name="items[{{ $idx }}][total_amount]" class="text-end total-amount-input" step="0.01" readonly="true" value="{{ $item['quantity'] * $item['rate'] }}" />
                                                </td>
                                                <td class="text-center">
                                                    <button type="button" class="btn btn-sm btn-link text-danger remove-row-btn p-1 border-0" aria-label="Remove line"><i class="feather-trash-2 fs-14"></i></button>
                                                </td>
                                            </tr>
                                        @endforeach
                                    @elseif(count($prefilledItems) > 0)
                                        @foreach($prefilledItems as $idx => $item)
                                            <tr class="item-row" data-index="{{ $idx }}">
                                                <td>
                                                    <select name="items[{{ $idx }}][line_type]" class="odoo-table-select line-type-select" data-row="{{ $idx }}" aria-label="Line type">
                                                        <option value="stock" selected>{{ __('purchase.stock') }}</option>
                                                        <option value="asset">{{ __('purchase.asset') }}</option>
                                                        <option value="expense">{{ __('purchase.expense') }}</option>
                                                    </select>
                                                </td>
                                                <td>
                                                    <x-ui.odoo-form-ui type="select" name="items[{{ $idx }}][product_id]" class="product-select" required="true">
                                                        <option value="">{{ __('purchase.select_product') }}</option>
                                                        @foreach($products as $p)
                                                            <option value="{{ $p->id }}" data-cost="{{ convert_from_base($p->unit_cost ?? $p->cost_price ?? 0.00) }}" data-tax-rate="{{ $p->gst_rate ?? 0.00 }}" @selected($p->id == $item['product_id'])>
                                                                {{ $p->name }} ({{ $p->sku ?: __('purchase.no_sku') }})
                                                            </option>
                                                        @endforeach
                                                    </x-ui.odoo-form-ui>
                                                    <input type="text" name="items[{{ $idx }}][description]" class="odoo-table-input item-description-input d-none mt-1" placeholder="{{ __('purchase.describe_item_placeholder') }}" value="{{ $item['description'] ?? '' }}">
                                                    <select name="items[{{ $idx }}][asset_category_id]" class="odoo-table-select asset-category-select d-none mt-1" data-row="{{ $idx }}">
                                                        <option value="">{{ __('purchase.select_category') }}</option>
                                                        @foreach($assetCategories as $cat)
                                                            <option value="{{ $cat->id }}" @selected(($item['asset_category_id'] ?? null) == $cat->id)>{{ $cat->name }}</option>
                                                        @endforeach
                                                    </select>
                                                    <select name="items[{{ $idx }}][chart_of_account_id]" class="odoo-table-select expense-account-select d-none mt-1" data-row="{{ $idx }}">
                                                        <option value="">{{ __('purchase.select_account') }}</option>
                                                        @foreach($expenseAccounts as $acc)
                                                            <option value="{{ $acc->id }}" @selected(($item['chart_of_account_id'] ?? null) == $acc->id)>{{ $acc->code }} - {{ $acc->name }}</option>
                                                        @endforeach
                                                    </select>
                                                </td>
                                                <td>
                                                    <x-ui.odoo-form-ui type="input" inputType="number" name="items[{{ $idx }}][quantity]" class="text-end qty-input" step="0.0001" min="0.0001" required="true" :value="$item['quantity']" />
                                                </td>
                                                <td>
                                                    <x-ui.odoo-form-ui type="input" inputType="number" name="items[{{ $idx }}][rate]" class="text-end rate-input" step="0.01" min="0" required="true" :value="$item['rate']" />
                                                </td>
                                                <td>
                                                    <x-ui.odoo-form-ui type="input" inputType="number" name="items[{{ $idx }}][amount]" class="text-end amount-input" step="0.01" min="0" readonly="true" :value="$item['quantity'] * $item['rate']" />
                                                </td>
                                                <!-- Discount -->
                                                <td class="discount-column">
                                                    <x-ui.odoo-form-ui type="input" inputType="number" name="items[{{ $idx }}][discount_percent]" class="text-end disc-percent-input" step="0.01" min="0" max="100" value="0.00" />
                                                </td>
                                                <td class="discount-column">
                                                    <x-ui.odoo-form-ui type="input" inputType="number" name="items[{{ $idx }}][discount_amount]" class="text-end disc-amount-input" step="0.01" readonly="true" value="0.00" />
                                                </td>
                                                <!-- Tax rates (Percent and Amount columns) -->
                                                <td class="tax-column">
                                                    <x-ui.odoo-form-ui type="input" inputType="number" name="items[{{ $idx }}][tax_percent]" class="text-end tax-percent-input" step="0.01" min="0" value="0.00" />
                                                    <!-- Hidden splits calculated by JS -->
                                                    <input type="hidden" name="items[{{ $idx }}][cgst_percent]" class="cgst-percent-input" value="0.00">
                                                    <input type="hidden" name="items[{{ $idx }}][sgst_percent]" class="sgst-percent-input" value="0.00">
                                                    <input type="hidden" name="items[{{ $idx }}][igst_percent]" class="igst-percent-input" value="0.00">
                                                    <input type="hidden" name="items[{{ $idx }}][cgst_amount]" class="cgst-amount-input" value="0.00">
                                                    <input type="hidden" name="items[{{ $idx }}][sgst_amount]" class="sgst-amount-input" value="0.00">
                                                    <input type="hidden" name="items[{{ $idx }}][igst_amount]" class="igst-amount-input" value="0.00">
                                                </td>
                                                <td class="tax-column">
                                                    <x-ui.odoo-form-ui type="input" inputType="number" name="items[{{ $idx }}][tax_amount]" class="text-end tax-amount-input" step="0.01" readonly="true" value="0.00" />
                                                </td>
                                                <td>
                                                    <x-ui.odoo-form-ui type="input" inputType="number" name="items[{{ $idx }}][total_amount]" class="text-end total-amount-input" step="0.01" readonly="true" value="{{ $item['quantity'] * $item['rate'] }}" />
                                                </td>
                                                <td class="text-center">
                                                    <button type="button" class="btn btn-sm btn-link text-danger remove-row-btn p-1 border-0" aria-label="Remove line"><i class="feather-trash-2 fs-14"></i></button>
                                                </td>
                                            </tr>
                                        @endforeach
                                    @else
                                        <!-- One blank row template -->
                                        <tr class="item-row" data-index="0">
                                            <td>
                                                <select name="items[0][line_type]" class="odoo-table-select line-type-select" data-row="0" aria-label="Line type">
                                                    <option value="stock" selected>{{ __('purchase.stock') }}</option>
                                                    <option value="asset">{{ __('purchase.asset') }}</option>
                                                    <option value="expense">{{ __('purchase.expense') }}</option>
                                                </select>
                                            </td>
                                            <td>
                                                <x-ui.odoo-form-ui type="select" name="items[0][product_id]" class="product-select" required="true">
                                                    <option value="">{{ __('purchase.select_product') }}</option>
                                                    @foreach($products as $p)
                                                        <option value="{{ $p->id }}" data-cost="{{ convert_from_base($p->unit_cost ?? $p->cost_price ?? 0.00) }}" data-tax-rate="{{ $p->gst_rate ?? 0.00 }}">{{ $p->name }} ({{ $p->sku ?: __('purchase.no_sku') }})</option>
                                                    @endforeach
                                                </x-ui.odoo-form-ui>
                                                <input type="text" name="items[0][description]" class="odoo-table-input item-description-input d-none mt-1" placeholder="{{ __('purchase.describe_item_placeholder') }}">
                                                <select name="items[0][asset_category_id]" class="odoo-table-select asset-category-select d-none mt-1" data-row="0">
                                                    <option value="">{{ __('purchase.select_category') }}</option>
                                                    @foreach($assetCategories as $cat)
                                                        <option value="{{ $cat->id }}">{{ $cat->name }}</option>
                                                    @endforeach
                                                </select>
                                                <select name="items[0][chart_of_account_id]" class="odoo-table-select expense-account-select d-none mt-1" data-row="0">
                                                    <option value="">{{ __('purchase.select_account') }}</option>
                                                    @foreach($expenseAccounts as $acc)
                                                        <option value="{{ $acc->id }}">{{ $acc->code }} - {{ $acc->name }}</option>
                                                    @endforeach
                                                </select>
                                            </td>
                                            <td>
                                                <x-ui.odoo-form-ui type="input" inputType="number" name="items[0][quantity]" class="text-end qty-input" step="0.0001" min="0.0001" required="true" placeholder="0" />
                                            </td>
                                            <td>
                                                <x-ui.odoo-form-ui type="input" inputType="number" name="items[0][rate]" class="text-end rate-input" step="0.01" min="0" required="true" placeholder="0.00" />
                                            </td>
                                            <td>
                                                <x-ui.odoo-form-ui type="input" inputType="number" name="items[0][amount]" class="text-end amount-input" step="0.01" min="0" readonly="true" placeholder="0.00" />
                                            </td>
                                            <!-- Discount -->
                                            <td class="discount-column">
                                                <x-ui.odoo-form-ui type="input" inputType="number" name="items[0][discount_percent]" class="text-end disc-percent-input" step="0.01" min="0" max="100" value="0.00" />
                                            </td>
                                            <td class="discount-column">
                                                <x-ui.odoo-form-ui type="input" inputType="number" name="items[0][discount_amount]" class="text-end disc-amount-input" step="0.01" readonly="true" value="0.00" />
                                            </td>
                                            <!-- Tax rates (Percent and Amount columns) -->
                                            <td class="tax-column">
                                                <x-ui.odoo-form-ui type="input" inputType="number" name="items[0][tax_percent]" class="text-end tax-percent-input" step="0.01" min="0" placeholder="0" />
                                                <!-- Hidden splits calculated by JS -->
                                                <input type="hidden" name="items[0][cgst_percent]" class="cgst-percent-input" value="0.00">
                                                <input type="hidden" name="items[0][sgst_percent]" class="sgst-percent-input" value="0.00">
                                                <input type="hidden" name="items[0][igst_percent]" class="igst-percent-input" value="0.00">
                                                <input type="hidden" name="items[0][cgst_amount]" class="cgst-amount-input" value="0.00">
                                                <input type="hidden" name="items[0][sgst_amount]" class="sgst-amount-input" value="0.00">
                                                <input type="hidden" name="items[0][igst_amount]" class="igst-amount-input" value="0.00">
                                            </td>
                                            <td class="tax-column">
                                                <x-ui.odoo-form-ui type="input" inputType="number" name="items[0][tax_amount]" class="text-end tax-amount-input" step="0.01" readonly="true" placeholder="0.00" />
                                            </td>
                                            <td>
                                                <x-ui.odoo-form-ui type="input" inputType="number" name="items[0][total_amount]" class="text-end total-amount-input" step="0.01" readonly="true" placeholder="0.00" />
                                            </td>
                                            <td class="text-center">
                                                <button type="button" class="btn btn-sm btn-link text-danger remove-row-btn p-1 border-0" disabled aria-label="Remove line"><i class="feather-trash-2 fs-14"></i></button>
                                            </td>
                                        </tr>
                                    @endif
                                </tbody>
                            </x-ui.odoo-form-ui>
                        </div>
                        <div class="mt-3">
                            <button type="button" class="btn btn-sm btn-soft-primary px-3 fw-bold" id="addRowBtn">
                                <i class="feather-plus me-1"></i> {{ __('purchase.add_line') }}
                            </button>
                        </div>
                    </div>

                    <!-- Bottom Details & Totals Summary -->
                    <div class="row mt-5 pt-3 border-top g-4">
                        <!-- Left side: Rich text editor notes -->
                        <div class="col-md-7">
                            <x-ui.odoo-form-ui type="editor" label="{{ __('purchase.terms_notes') }}" name="notes" placeholder="{{ __('purchase.notes_placeholder') }}">
                                {!! old('notes', $prefilledNotes ?? '') !!}
                            </x-ui.odoo-form-ui>
                        </div>
                        
                        <!-- Right side: Calculation Breakdown -->
                        <div class="col-md-5 d-flex flex-column align-items-end fs-13">
                            <div class="card border-0 shadow-sm w-100" style="max-width: 380px; background: #ffffff; border-radius: 8px; border: 1px solid #cbd5e1 !important; overflow: hidden;">
                                <div class="fw-bold py-3 px-3 text-white" style="background-color: #2563eb; font-size: 12px; letter-spacing: 0.5px; text-transform: uppercase;">
                                    {{ __('purchase.order_summary') }}
                                </div>
                                <div class="p-3 bg-white text-dark">
                                    <!-- Items Subtotal (Gross) -->
                                    <div class="d-flex justify-content-between align-items-center mb-3" id="summaryItemsSubtotalRow">
                                        <label for="summaryItemsSubtotalText" class="text-muted fs-13 fw-semibold mb-0">{{ __('purchase.items_subtotal') }}:</label>
                                        <input type="text" id="summaryItemsSubtotalText" class="form-control form-control-sm text-end fw-bold" style="width: 140px; height: 32px; border: 1px solid #cbd5e1; border-radius: 4px; color: #334155; background-color: #f8fafc;" readonly value="0.00">
                                        <input type="hidden" name="subtotal" id="summarySubtotal" value="0.00">
                                    </div>

                                    <!-- Total Discount -->
                                    <div class="d-flex justify-content-between align-items-center mb-3" id="summaryDiscountRow">
                                        <label for="summaryDiscount" class="text-muted fs-13 fw-semibold mb-0" id="summaryDiscountLabel">{{ __('purchase.discount_amount') }}</label>
                                        <input type="number" name="discount_amount" id="summaryDiscount" class="form-control form-control-sm text-end fw-bold" style="width: 140px; height: 32px; border: 1px solid #cbd5e1; border-radius: 4px; color: #334155;" step="0.01" value="0.00">
                                    </div>

                                    <!-- Taxable Subtotal -->
                                    <div class="d-flex justify-content-between align-items-center mb-3" id="summaryTaxableSubtotalRow">
                                        <label for="summarySubtotalText" class="text-muted fs-13 fw-semibold mb-0">{{ __('purchase.taxable_subtotal') }}</label>
                                        <input type="text" id="summarySubtotalText" class="form-control form-control-sm text-end fw-bold" style="width: 140px; height: 32px; border: 1px solid #cbd5e1; border-radius: 4px; color: #334155; background-color: #f8fafc;" readonly value="0.00">
                                        <input type="text" id="summaryGrossText" class="d-none" readonly value="0.00">
                                    </div>

                                    <!-- Tax Rate (Percent) -->
                                    <div class="d-flex justify-content-between align-items-center mb-3" id="orderTaxPercentRow">
                                        <label for="orderTaxPercent" class="text-muted fs-13 fw-semibold mb-0">{{ __('purchase.tax_rate_percent') }}</label>
                                        <input type="number" id="orderTaxPercent" class="form-control form-control-sm text-end fw-bold" style="width: 140px; height: 32px; border: 1px solid #cbd5e1; border-radius: 4px; color: #334155;" min="0" step="0.01" value="0.00">
                                    </div>

                                    <!-- Hidden splits submitted to backend -->
                                    <input type="hidden" name="cgst_amount" id="summaryCgst" value="0.00">
                                    <input type="hidden" name="sgst_amount" id="summarySgst" value="0.00">
                                    <input type="hidden" name="igst_amount" id="summaryIgst" value="0.00">

                                    <!-- Tax Amount -->
                                    <div class="d-flex justify-content-between align-items-center mb-3" id="summaryTaxRow">
                                        <label for="summaryTaxText" class="text-muted fs-13 fw-semibold mb-0">{{ __('purchase.tax_amount') }}</label>
                                        <input type="text" id="summaryTaxText" class="form-control form-control-sm text-end fw-bold" style="width: 140px; height: 32px; border: 1px solid #cbd5e1; border-radius: 4px; color: #334155; background-color: #f8fafc;" readonly value="0.00">
                                        <input type="hidden" name="tax_amount" id="summaryTax" value="0.00">
                                    </div>

                                    <!-- Freight Charges -->
                                    <div class="d-flex justify-content-between align-items-center mb-3" id="summaryFreightRow">
                                        <label for="summaryFreightText" class="text-muted fs-13 fw-semibold mb-0">{{ __('purchase.freight_charges') }}</label>
                                        <input type="text" id="summaryFreightText" class="form-control form-control-sm text-end fw-bold" style="width: 140px; height: 32px; border: 1px solid #cbd5e1; border-radius: 4px; color: #334155; background-color: #f8fafc;" readonly value="0.00">
                                    </div>

                                    <!-- Grand Total -->
                                    <div class="d-flex justify-content-between align-items-center pt-2 border-top">
                                        <label for="summaryGrandtotalText" class="fw-bold fs-13 mb-0" style="color: #2563eb;">{{ __('purchase.grand_total') }}</label>
                                        <input type="text" id="summaryGrandtotalText" class="form-control form-control-sm text-end fw-extrabold" style="width: 140px; height: 32px; border: 1px solid #2563eb; border-radius: 4px; background-color: #eff6ff; color: #2563eb;" readonly value="0.00">
                                        <input type="hidden" name="grand_total" id="summaryGrandtotal" value="0.00">
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Bottom Action Buttons (like Lead form) -->
                    <div class="d-flex align-items-center justify-content-end gap-2 mt-4 pt-3 border-top">
                        <x-ui.button href="{{ route('purchase.orders.index') }}" variant="light" class="border px-4 py-2 fs-13">
                            {{ __('purchase.cancel') }}
                        </x-ui.button>
                        <x-ui.button type="submit" variant="primary" icon="feather-save" class="px-4 py-2 fs-13 fw-bold shadow-sm">
                            {{ __('purchase.save_draft_po') }}
                        </x-ui.button>
                    </div>
                </form>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
    <script src="{{ asset('assets/vendors/js/select2.min.js') }}"></script>
    <script src="{{ asset('assets/vendors/js/select2-active.min.js') }}"></script>
    <script>
        $(document).ready(function() {
            // Initialize Select2 dropdowns
            function initSelect2(context) {
                $(context).find('.odoo-select2').select2({
                    theme: 'bootstrap-5',
                    width: '100%'
                });
            }
            initSelect2(document);

            function toggleRow($el, show) {
                if (show) {
                    $el.removeClass('d-none').addClass('d-flex');
                } else {
                    $el.addClass('d-none').removeClass('d-flex');
                }
            }

            // Toggle Columns based on Tax Type and Discount Type
            function adjustLayout() {
                const discType = $('select[name="discount_type"]').val() || $('#discountTypeSelect').val();
                const taxType = $('select[name="tax_type"]').val() || $('#taxTypeSelect').val();

                // 1. Discount option changes
                if (discType === 'item_wise') {
                    $('.discount-column').show();
                    toggleRow($('#summaryDiscountRow'), true);
                    $('#summaryDiscountLabel').text('Discount Amount');
                    $('#summaryDiscount').prop('readonly', true).css('background-color', '#f8fafc');
                } else if (discType === 'order_wise') {
                    $('.discount-column').hide();
                    $('.disc-percent-input').val('0.00');
                    $('.disc-amount-input').val('0.00');
                    toggleRow($('#summaryDiscountRow'), true);
                    $('#summaryDiscountLabel').text('Discount Amount');
                    $('#summaryDiscount').prop('readonly', false).css('background-color', '#ffffff');
                } else {
                    // without_discount
                    $('.discount-column').hide();
                    $('.disc-percent-input').val('0.00');
                    $('.disc-amount-input').val('0.00');
                    toggleRow($('#summaryDiscountRow'), false);
                    $('#summaryDiscount').val('0.00');
                }

                // 2. Tax option changes
                if (taxType === 'item_wise_tax') {
                    $('.tax-column').show();
                    toggleRow($('#orderTaxPercentRow'), false);
                    $('#orderTaxPercent').val('0.00');
                    toggleRow($('#summaryTaxRow'), true);
                    $('#gstTypeContainer').show();
                } else if (taxType === 'order_wise_tax') {
                    $('.tax-column').hide();
                    $('.tax-percent-input, .tax-amount-input').val('0.00');
                    $('.cgst-percent-input, .sgst-percent-input, .igst-percent-input').val('0.00');
                    $('.cgst-amount-input, .sgst-amount-input, .igst-amount-input').val('0.00');
                    toggleRow($('#orderTaxPercentRow'), true);
                    $('#orderTaxPercent').prop('readonly', false).css('background-color', '#ffffff');
                    toggleRow($('#summaryTaxRow'), true);
                    $('#gstTypeContainer').show();
                } else {
                    // without_tax
                    $('.tax-column').hide();
                    $('.tax-percent-input, .tax-amount-input').val('0.00');
                    $('.cgst-percent-input, .sgst-percent-input, .igst-percent-input').val('0.00');
                    $('.cgst-amount-input, .sgst-amount-input, .igst-amount-input').val('0.00');
                    toggleRow($('#orderTaxPercentRow'), false);
                    $('#orderTaxPercent').val('0.00');
                    toggleRow($('#summaryTaxRow'), false);
                    $('#gstTypeContainer').hide();
                    $('#summaryCgst, #summarySgst, #summaryIgst, #summaryTax').val('0.00');
                }

                calculateAll();
            }

            $(document).on('change', '#discountTypeSelect, #taxTypeSelect, #gstTypeSelect, select[name="discount_type"], select[name="tax_type"], select[name="gst_type"]', adjustLayout);
            adjustLayout(); // run initial layout adjustments

            // Recalculations Engine
            function calculateAll() {
                const discType = $('select[name="discount_type"]').val();
                const taxType = $('select[name="tax_type"]').val();
                const gstType = $('select[name="gst_type"]').val();
                
                let subtotal = 0.00;
                let totalItemDiscount = 0.00;
                let totalItemTax = 0.00;

                let totalCgst = 0.00;
                let totalSgst = 0.00;
                let totalIgst = 0.00;

                // Pass 1: Compute subtotal and item-wise discounts
                $('#poItemsTable tbody tr.item-row').each(function() {
                    const $row = $(this);
                    const qty = parseFloat($row.find('.qty-input').val()) || 0;
                    const rate = parseFloat($row.find('.rate-input').val()) || 0;
                    
                    const amount = qty * rate;
                    $row.find('.amount-input').val(amount.toFixed(2));
                    subtotal += amount;

                    if (discType === 'item_wise') {
                        const discPercent = parseFloat($row.find('.disc-percent-input').val()) || 0;
                        const rowDiscount = amount * (discPercent / 100);
                        $row.find('.disc-amount-input').val(rowDiscount.toFixed(2));
                        totalItemDiscount += rowDiscount;
                    } else {
                        $row.find('.disc-amount-input').val('0.00');
                    }
                });

                // Resolve order-level discount and proportional distribution ratio
                let finalDiscount = 0.00;
                if (discType === 'item_wise') {
                    finalDiscount = totalItemDiscount;
                    $('#summaryDiscount').val(finalDiscount.toFixed(2));
                } else if (discType === 'order_wise') {
                    finalDiscount = parseFloat($('#summaryDiscount').val()) || 0.00;
                } else {
                    finalDiscount = 0.00;
                    $('#summaryDiscount').val('0.00');
                }

                const orderDiscountRatio = (discType === 'order_wise' && subtotal > 0)
                    ? Math.min(1, Math.max(0, finalDiscount / subtotal))
                    : 0;

                // Pass 2: Compute item-wise taxes on net taxable amount (after item & proportional order discount)
                $('#poItemsTable tbody tr.item-row').each(function() {
                    const $row = $(this);
                    const amount = parseFloat($row.find('.amount-input').val()) || 0;
                    const rowDiscount = (discType === 'item_wise') ? (parseFloat($row.find('.disc-amount-input').val()) || 0) : 0;
                    const orderDiscountShare = (discType === 'order_wise') ? (amount * orderDiscountRatio) : 0;
                    const taxableAmount = Math.max(0, amount - rowDiscount - orderDiscountShare);

                    // Row Tax calculations
                    let rowTax = 0.00;
                    if (taxType === 'item_wise_tax') {
                        const taxPercent = parseFloat($row.find('.tax-percent-input').val()) || 0;
                        
                        let cgstPct = 0.00;
                        let sgstPct = 0.00;
                        let igstPct = 0.00;

                        if (gstType === 'cgst_sgst') {
                            cgstPct = taxPercent / 2;
                            sgstPct = taxPercent / 2;
                            igstPct = 0;
                        } else {
                            cgstPct = 0;
                            sgstPct = 0;
                            igstPct = taxPercent;
                        }

                        $row.find('.cgst-percent-input').val(cgstPct.toFixed(2));
                        $row.find('.sgst-percent-input').val(sgstPct.toFixed(2));
                        $row.find('.igst-percent-input').val(igstPct.toFixed(2));

                        const cgstAmt = taxableAmount * (cgstPct / 100);
                        const sgstAmt = taxableAmount * (sgstPct / 100);
                        const igstAmt = taxableAmount * (igstPct / 100);

                        $row.find('.cgst-amount-input').val(cgstAmt.toFixed(2));
                        $row.find('.sgst-amount-input').val(sgstAmt.toFixed(2));
                        $row.find('.igst-amount-input').val(igstAmt.toFixed(2));

                        totalCgst += cgstAmt;
                        totalSgst += sgstAmt;
                        totalIgst += igstAmt;

                        rowTax = cgstAmt + sgstAmt + igstAmt;
                        $row.find('.tax-amount-input').val(rowTax.toFixed(2));
                        totalItemTax += rowTax;
                    } else {
                        $row.find('.tax-percent-input').val('0.00');
                        $row.find('.tax-amount-input').val('0.00');
                        $row.find('.cgst-percent-input, .sgst-percent-input, .igst-percent-input').val('0.00');
                        $row.find('.cgst-amount-input, .sgst-amount-input, .igst-amount-input').val('0.00');
                    }

                    const rowTotal = taxableAmount + rowTax;
                    $row.find('.total-amount-input').val(rowTotal.toFixed(2));
                });

                // Update subtotal
                $('#summarySubtotal').val(subtotal.toFixed(2));
                $('#summaryItemsSubtotalText').val(subtotal.toFixed(2));

                const grossTotal = Math.max(0, subtotal - finalDiscount);
                $('#summaryGrossText').val(grossTotal.toFixed(2));
                $('#summarySubtotalText').val(grossTotal.toFixed(2));

                // Resolve tax totals
                let finalTax = 0.00;
                if (taxType === 'item_wise_tax') {
                    finalTax = totalItemTax;
                } else if (taxType === 'order_wise_tax') {
                    const orderTaxPercent = parseFloat($('#orderTaxPercent').val()) || 0;

                    let cgstPct = 0;
                    let sgstPct = 0;
                    let igstPct = 0;

                    if (gstType === 'cgst_sgst') {
                        cgstPct = orderTaxPercent / 2;
                        sgstPct = orderTaxPercent / 2;
                        igstPct = 0;
                    } else {
                        cgstPct = 0;
                        sgstPct = 0;
                        igstPct = orderTaxPercent;
                    }

                    totalCgst = grossTotal * (cgstPct / 100);
                    totalSgst = grossTotal * (sgstPct / 100);
                    totalIgst = grossTotal * (igstPct / 100);

                    finalTax = totalCgst + totalSgst + totalIgst;
                } else {
                    totalCgst = 0.00;
                    totalSgst = 0.00;
                    totalIgst = 0.00;
                    finalTax = 0.00;
                }

                $('#summaryCgst').val(totalCgst.toFixed(2));
                $('#summarySgst').val(totalSgst.toFixed(2));
                $('#summaryIgst').val(totalIgst.toFixed(2));
                $('#summaryTaxText').val(finalTax.toFixed(2));
                $('#summaryTax').val(finalTax.toFixed(2));

                // Update GST breakdown labels and rows
                if (taxType !== 'without_tax' && finalTax > 0) {
                    toggleRow($('#summaryGstBreakdownSection'), true);
                    if (gstType === 'igst') {
                        toggleRow($('#cgstRow'), false);
                        toggleRow($('#sgstRow'), false);
                        toggleRow($('#igstRow'), true);
                        $('#igstText').val(totalIgst.toFixed(2));
                    } else {
                        toggleRow($('#cgstRow'), true);
                        toggleRow($('#sgstRow'), true);
                        toggleRow($('#igstRow'), false);
                        $('#cgstText').val(totalCgst.toFixed(2));
                        $('#sgstText').val(totalSgst.toFixed(2));
                    }
                } else {
                    toggleRow($('#summaryGstBreakdownSection'), false);
                }

                // Freight
                const freightAmount = parseFloat($('#freightAmountInput').val()) || 0.00;
                $('#summaryFreightText').val(freightAmount.toFixed(2));
                if (freightAmount > 0) {
                    toggleRow($('#summaryFreightRow'), true);
                } else {
                    toggleRow($('#summaryFreightRow'), false);
                }

                const grandTotal = grossTotal + finalTax + freightAmount;
                $('#summaryGrandtotal').val(grandTotal.toFixed(2));
                $('#summaryGrandtotalText').val(grandTotal.toFixed(2));
            }

            // Calculations triggers
            $(document).on('input change', '.qty-input, .rate-input, .disc-percent-input, .tax-percent-input, #freightAmountInput, #summaryDiscount, #orderTaxPercent', calculateAll);
            $('#summaryDiscount, #orderTaxPercent').on('input', calculateAll);

            // Toggle Asset Category / Expense Account selects based on line Type,
            // and relax the Product requirement to match backend validation
            // (product_id is required_unless line_type is asset/expense).
            function applyLineTypeVisibility($row) {
                const type = $row.find('.line-type-select').val();
                const $productSelect = $row.find('.product-select');
                const $descriptionInput = $row.find('.item-description-input');
                const $categorySelect = $row.find('.asset-category-select');
                const $accountSelect = $row.find('.expense-account-select');
                const isNonStock = (type === 'asset' || type === 'expense');

                $categorySelect.toggleClass('d-none', type !== 'asset');
                $accountSelect.toggleClass('d-none', type !== 'expense');
                // Product stays selectable for Asset/Expense too (e.g. capitalizing units
                // of a product you already stock/trade) — Description is an alternative
                // for one-off purchases that aren't in the product catalog, not a
                // replacement. Only Stock strictly requires picking a product.
                $descriptionInput.toggleClass('d-none', !isNonStock);

                if (isNonStock) {
                    $productSelect.prop('required', false);
                    $descriptionInput.prop('placeholder', "Describe it here if it's not a catalog product...");
                } else {
                    $productSelect.prop('required', true);
                    $descriptionInput.val('');
                    $categorySelect.val('');
                    $accountSelect.val('');
                }

                if (type !== 'asset') {
                    $categorySelect.val('');
                }
                if (type !== 'expense') {
                    $accountSelect.val('');
                }
            }

            $(document).on('change', '.line-type-select', function() {
                applyLineTypeVisibility($(this).closest('tr'));
            });
            $('#poItemsTable tbody tr.item-row').each(function() {
                applyLineTypeVisibility($(this));
            });

            // Vendor select GST type auto-resolution
            function applyVendorGstType(isInitialLoad = false) {
                const vendorId = $('#vendorSelect').val();
                if (!vendorId) return;

                const selected = $('#vendorSelect').find('option[value="' + vendorId + '"]');

                // If on initial load and old('gst_type') was supplied, keep user's old input
                if (isInitialLoad && {{ old('gst_type') ? 'true' : 'false' }}) {
                    return;
                }

                // Primary rule: Compare first 2 digits of Company GST vs Vendor GSTIN
                const companyPrefix = ($('#vendorSelect').attr('data-company-gst-prefix') || '{{ $companyGstPrefix }}').trim().toUpperCase();
                const vendorPrefix = (selected.attr('data-gst-prefix') || '').trim().toUpperCase();
                let determinedGstType = selected.attr('data-gst-type');

                if (companyPrefix && vendorPrefix) {
                    determinedGstType = (companyPrefix === vendorPrefix) ? 'cgst_sgst' : 'igst';
                }

                if (determinedGstType) {
                    $('#gstTypeSelect').val(determinedGstType).trigger('change');
                }

                if ($('#taxTypeSelect').val() !== 'without_tax') {
                    calculateAll();
                }
            }

            $('#vendorSelect').on('change select2:select', function() {
                applyVendorGstType(false);
            });

            if ($('#vendorSelect').val()) {
                applyVendorGstType(true);
            }

            // Handle Product Selection - prefill rate & tax (only prefill tax if item_wise_tax)
            $(document).on('change select2:select', '.product-select', function() {
                const opt = this.options[this.selectedIndex];
                if (!opt) return;
                const cost = parseFloat($(opt).attr('data-cost')) || 0.00;
                $(this).closest('tr').find('.rate-input').val(cost.toFixed(2)).trigger('input');
                const currentTaxType = $('select[name="tax_type"]').val() || $('#taxTypeSelect').val();
                if (currentTaxType === 'item_wise_tax') {
                    const taxRate = parseFloat($(opt).attr('data-tax-rate'));
                    if (!isNaN(taxRate) && taxRate >= 0) {
                        $(this).closest('tr').find('.tax-percent-input').val(taxRate.toFixed(2)).trigger('input');
                    }
                } else {
                    $(this).closest('tr').find('.tax-percent-input').val('0.00');
                }
            });

            // Dynamic Rows Addition
            let rowIdx = $('#poItemsTable tbody tr').length - 1;

            $('#addRowBtn').on('click', function() {
                rowIdx++;
                const newRow = `
                    <tr class="item-row" data-index="${rowIdx}">
                        <td>
                            <select name="items[${rowIdx}][line_type]" class="odoo-table-select line-type-select" data-row="${rowIdx}" aria-label="Line type">
                                <option value="stock" selected>{{ __('purchase.stock') }}</option>
                                <option value="asset">{{ __('purchase.asset') }}</option>
                                <option value="expense">{{ __('purchase.expense') }}</option>
                            </select>
                        </td>
                        <td>
                            <select name="items[${rowIdx}][product_id]" class="odoo-table-select odoo-select2 product-select" required style="border-radius:0;">
                                <option value="">{{ __('purchase.select_product') }}</option>
                                @foreach($products as $p)
                                    <option value="{{ $p->id }}" data-cost="{{ convert_from_base($p->unit_cost ?? $p->cost_price ?? 0.00) }}" data-tax-rate="{{ $p->gst_rate ?? 0.00 }}">{{ $p->name }} ({{ $p->sku ?: __('purchase.no_sku') }})</option>
                                @endforeach
                            </select>
                            <input type="text" name="items[${rowIdx}][description]" class="odoo-table-input item-description-input d-none mt-1" placeholder="{{ __('purchase.describe_item_placeholder') }}">
                            <select name="items[${rowIdx}][asset_category_id]" class="odoo-table-select asset-category-select d-none mt-1" data-row="${rowIdx}">
                                <option value="">{{ __('purchase.select_category') }}</option>
                                @foreach($assetCategories as $cat)
                                    <option value="{{ $cat->id }}">{{ $cat->name }}</option>
                                @endforeach
                            </select>
                            <select name="items[${rowIdx}][chart_of_account_id]" class="odoo-table-select expense-account-select d-none mt-1" data-row="${rowIdx}">
                                <option value="">{{ __('purchase.select_account') }}</option>
                                @foreach($expenseAccounts as $acc)
                                    <option value="{{ $acc->id }}">{{ $acc->code }} - {{ $acc->name }}</option>
                                @endforeach
                            </select>
                        </td>
                        <td>
                            <input type="number" name="items[${rowIdx}][quantity]" class="odoo-table-input text-end qty-input" step="0.0001" min="0.0001" required placeholder="0">
                        </td>
                        <td>
                            <input type="number" name="items[${rowIdx}][rate]" class="odoo-table-input text-end rate-input" step="0.01" min="0" required placeholder="0.00">
                        </td>
                        <td>
                            <input type="number" name="items[${rowIdx}][amount]" class="odoo-table-input text-end amount-input" step="0.01" readonly placeholder="0.00">
                        </td>
                        <!-- Discount -->
                        <td class="discount-column">
                            <input type="number" name="items[${rowIdx}][discount_percent]" class="odoo-table-input text-end disc-percent-input" step="0.01" min="0" max="100" value="0.00">
                        </td>
                        <td class="discount-column">
                            <input type="number" name="items[${rowIdx}][discount_amount]" class="odoo-table-input text-end disc-amount-input" step="0.01" readonly value="0.00">
                        </td>
                        <!-- Tax rates (Percent and Amount columns) -->
                        <td class="tax-column">
                            <input type="number" name="items[${rowIdx}][tax_percent]" class="odoo-table-input text-end tax-percent-input" step="0.01" min="0" value="0.00">
                            <!-- Hidden splits calculated by JS -->
                            <input type="hidden" name="items[${rowIdx}][cgst_percent]" class="cgst-percent-input" value="0.00">
                            <input type="hidden" name="items[${rowIdx}][sgst_percent]" class="sgst-percent-input" value="0.00">
                            <input type="hidden" name="items[${rowIdx}][igst_percent]" class="igst-percent-input" value="0.00">
                            <input type="hidden" name="items[${rowIdx}][cgst_amount]" class="cgst-amount-input" value="0.00">
                            <input type="hidden" name="items[${rowIdx}][sgst_amount]" class="sgst-amount-input" value="0.00">
                            <input type="hidden" name="items[${rowIdx}][igst_amount]" class="igst-amount-input" value="0.00">
                        </td>
                        <td class="tax-column">
                            <input type="number" name="items[${rowIdx}][tax_amount]" class="odoo-table-input text-end tax-amount-input" step="0.01" readonly value="0.00">
                        </td>
                        <td>
                            <input type="number" name="items[${rowIdx}][total_amount]" class="odoo-table-input text-end total-amount-input" step="0.01" readonly placeholder="0.00">
                        </td>
                        <td class="text-center">
                            <button type="button" class="btn btn-sm btn-link text-danger remove-row-btn p-1 border-0" aria-label="Remove line"><i class="feather-trash-2 fs-14"></i></button>
                        </td>
                    </tr>
                `;
                const $tr = $(newRow);
                $('#poItemsTable tbody').append($tr);
                initSelect2($tr);
                applyLineTypeVisibility($tr);
                updateRemoveRowButtons();
                adjustLayout();
            });

            $(document).on('click', '.remove-row-btn', function() {
                $(this).closest('tr').remove();
                updateRemoveRowButtons();
                calculateAll();
            });

            function updateRemoveRowButtons() {
                const count = $('#poItemsTable tbody tr.item-row').length;
                if (count <= 1) {
                    $('#poItemsTable tbody tr.item-row').find('.remove-row-btn').prop('disabled', true);
                } else {
                    $('#poItemsTable tbody tr.item-row').find('.remove-row-btn').prop('disabled', false);
                }
            }
            updateRemoveRowButtons();

            // Load Items Dynamically from Purchase Requisition selection
            $('#requisitionSelect').on('change', function() {
                const prId = $(this).val();
                if (!prId) return;

                if (!confirm('{{ __('purchase.confirm_load_requisition_items') }}')) {
                    $(this).val('').trigger('change.select2');
                    return;
                }

                $.ajax({
                    url: "{{ route('purchase.orders.get-requisition-items') }}",
                    type: 'GET',
                    data: { requisition_id: prId },
                    success: function(res) {
                        if (res.success && res.items.length > 0) {
                            if (res.expected_date) {
                                $('#deliveryDateInput').val(res.expected_date);
                            }
                            if (res.items[0] && res.items[0].warehouse_name && res.items[0].warehouse_name !== '—') {
                                $('#locationSelect').val(res.items[0].warehouse_name).trigger('change');
                            }
                            $('#poItemsTable tbody').empty();
                            rowIdx = -1;
                            res.items.forEach(function(item) {
                                rowIdx++;
                                const trMarkup = `
                                    <tr class="item-row" data-index="${rowIdx}">
                                        <td>
                                            <select name="items[${rowIdx}][line_type]" class="odoo-table-select line-type-select" data-row="${rowIdx}" aria-label="Line type">
                                                <option value="stock" selected>Stock</option>
                                                <option value="asset">Asset</option>
                                                <option value="expense">Expense</option>
                                            </select>
                                        </td>
                                        <td>
                                            <select name="items[${rowIdx}][product_id]" class="odoo-table-select odoo-select2 product-select" required style="border-radius:0;">
                                                <option value="">{{ __('purchase.select_product') }}</option>
                                                @foreach($products as $p)
                                                    <option value="{{ $p->id }}" data-cost="{{ convert_from_base($p->unit_cost ?? $p->cost_price ?? 0.00) }}" data-tax-rate="{{ $p->gst_rate ?? 0.00 }}">${item.product_name}</option>
                                                @endforeach
                                            </select>
                                            <input type="text" name="items[${rowIdx}][description]" class="odoo-table-input item-description-input d-none mt-1" placeholder="Describe what's being purchased...">
                                            <select name="items[${rowIdx}][asset_category_id]" class="odoo-table-select asset-category-select d-none mt-1" data-row="${rowIdx}">
                                                <option value="">Select category...</option>
                                                @foreach($assetCategories as $cat)
                                                    <option value="{{ $cat->id }}">{{ $cat->name }}</option>
                                                @endforeach
                                            </select>
                                            <select name="items[${rowIdx}][chart_of_account_id]" class="odoo-table-select expense-account-select d-none mt-1" data-row="${rowIdx}">
                                                <option value="">Select account...</option>
                                                @foreach($expenseAccounts as $acc)
                                                    <option value="{{ $acc->id }}">{{ $acc->code }} - {{ $acc->name }}</option>
                                                @endforeach
                                            </select>
                                        </td>
                                        <td>
                                            <input type="number" name="items[${rowIdx}][quantity]" class="odoo-table-input text-end qty-input" step="0.0001" min="0.0001" required value="${item.quantity}">
                                        </td>
                                        <td>
                                            <input type="number" name="items[${rowIdx}][rate]" class="odoo-table-input text-end rate-input" step="0.01" min="0" required value="${item.rate}">
                                        </td>
                                        <td>
                                            <input type="number" name="items[${rowIdx}][amount]" class="odoo-table-input text-end amount-input" step="0.01" readonly value="${(item.quantity * item.rate).toFixed(2)}">
                                        </td>
                                        <!-- Discount -->
                                        <td class="discount-column">
                                            <input type="number" name="items[${rowIdx}][discount_percent]" class="odoo-table-input text-end disc-percent-input" step="0.01" min="0" max="100" value="0.00">
                                        </td>
                                        <td class="discount-column">
                                            <input type="number" name="items[${rowIdx}][discount_amount]" class="odoo-table-input text-end disc-amount-input" step="0.01" readonly value="0.00">
                                        </td>
                                        <!-- Tax rates (Percent and Amount columns) -->
                                        <td class="tax-column">
                                            <input type="number" name="items[${rowIdx}][tax_percent]" class="odoo-table-input text-end tax-percent-input" step="0.01" min="0" value="0.00">
                                            <!-- Hidden splits calculated by JS -->
                                            <input type="hidden" name="items[${rowIdx}][cgst_percent]" class="cgst-percent-input" value="0.00">
                                            <input type="hidden" name="items[${rowIdx}][sgst_percent]" class="sgst-percent-input" value="0.00">
                                            <input type="hidden" name="items[${rowIdx}][igst_percent]" class="igst-percent-input" value="0.00">
                                            <input type="hidden" name="items[${rowIdx}][cgst_amount]" class="cgst-amount-input" value="0.00">
                                            <input type="hidden" name="items[${rowIdx}][sgst_amount]" class="sgst-amount-input" value="0.00">
                                            <input type="hidden" name="items[${rowIdx}][igst_amount]" class="igst-amount-input" value="0.00">
                                        </td>
                                        <td class="tax-column">
                                            <input type="number" name="items[${rowIdx}][tax_amount]" class="odoo-table-input text-end tax-amount-input" step="0.01" readonly value="0.00">
                                        </td>
                                        <td>
                                            <input type="number" name="items[${rowIdx}][total_amount]" class="odoo-table-input text-end total-amount-input" step="0.01" readonly value="${(item.quantity * item.rate).toFixed(2)}">
                                        </td>
                                        <td class="text-center">
                                            <button type="button" class="btn btn-sm btn-link text-danger remove-row-btn p-1 border-0" aria-label="Remove line"><i class="feather-trash-2 fs-14"></i></button>
                                        </td>
                                    </tr>
                                `;
                                const $tr = $(trMarkup);
                                $('#poItemsTable tbody').append($tr);
                                $tr.find('.product-select').val(item.product_id);
                                applyLineTypeVisibility($tr);
                            });

                            initSelect2($('#poItemsTable tbody'));
                            updateRemoveRowButtons();
                            adjustLayout();
                        } else {
                            alert('{{ __('purchase.alert_no_items_found') }}');
                        }
                    },
                    error: function() {
                        alert('{{ __('purchase.alert_server_error') }}');
                    }
                });
            });

            // Initial Calculations trigger
            calculateAll();

            // Fast Barcode Scan Lookup for Purchase Orders
            function handlePoBarcodeScan() {
                const input = $('#fastBarcodeScanInput');
                const code = input.val().trim();
                if (!code) return;

                $.ajax({
                    url: "{{ route('inventory.products.barcodeLookup') }}",
                    data: { code: code },
                    success: function(res) {
                        if (res.success && res.product) {
                            const prod = res.product;
                            let targetRow = null;
                            let isNewRow = false;

                            // 1. Look for existing row with SAME product
                            $('#poItemsTable tbody tr.item-row').each(function() {
                                const sel = $(this).find('.product-select');
                                if (sel.length && sel.val() == prod.id) {
                                    targetRow = $(this);
                                    return false;
                                }
                            });

                            // 2. If no matching row found, look for empty row
                            if (!targetRow) {
                                $('#poItemsTable tbody tr.item-row').each(function() {
                                    const sel = $(this).find('.product-select');
                                    if (sel.length && (!sel.val() || sel.val() === '')) {
                                        targetRow = $(this);
                                        isNewRow = true;
                                        return false;
                                    }
                                });
                            }

                            // 3. If no empty row found, create new row
                            if (!targetRow) {
                                $('#addPoItemBtn').click();
                                targetRow = $('#poItemsTable tbody tr.item-row').last();
                                isNewRow = true;
                            }

                            const selectEl = targetRow.find('.product-select');
                            if (selectEl.length) {
                                if (!selectEl.find(`option[value="${prod.id}"]`).length) {
                                    selectEl.append(`<option value="${prod.id}" data-cost="${prod.cost_price || prod.unit_cost}" data-name="${prod.name}">${prod.name} (${prod.sku})</option>`);
                                }
                                if (selectEl.val() != prod.id) {
                                    selectEl.val(prod.id).trigger('change');
                                }
                                targetRow.find('.rate-input').val(prod.cost_price || prod.unit_cost);

                                // Qty increment or initial set
                                const qtyInput = targetRow.find('.qty-input');
                                if (qtyInput.length) {
                                    const currentQty = parseFloat(qtyInput.val()) || 0;
                                    if (!isNewRow && currentQty > 0) {
                                        qtyInput.val(currentQty + 1);
                                    } else {
                                        if (currentQty === 0) {
                                            qtyInput.val(1);
                                        }
                                    }
                                }

                                calculateAll();
                            }
                            input.val('');
                        }
                    },
                    error: function(err) {
                        alert('Product Not Found for scanned code: ' + code);
                        input.val('');
                    }
                });
            }

            $('#fastBarcodeScanInput').on('keypress', function(e) {
                if (e.which === 13) {
                    e.preventDefault();
                    handlePoBarcodeScan();
                }
            });
            $('#fastBarcodeScanBtn').on('click', function(e) {
                e.preventDefault();
                handlePoBarcodeScan();
            });
        });
    </script>
@endpush
