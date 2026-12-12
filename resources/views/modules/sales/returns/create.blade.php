@extends('layouts.duralux')

@section('title', __('crm.process_sales_return') . ' | SaaS ERP')
@section('page-title', __('crm.create_return'))
@section('breadcrumb', __('crm.sales') . ' / ' . __('crm.sales_returns') . ' / ' . __('crm.create'))

@push('styles')
    <link rel="stylesheet" href="{{ asset('assets/vendors/css/select2.min.css') }}">
    <link rel="stylesheet" href="{{ asset('assets/vendors/css/select2-theme.min.css') }}">
    <style>
        .select2-container {
            width: 100% !important;
            max-width: 100% !important;
        }
        #returnItemsTable td {
            vertical-align: top !important;
        }
        .odoo-table-input.is-invalid {
            border-bottom: 2px solid #dc3545 !important;
            color: #dc3545 !important;
        }
        .btn-disabled-save, #saveReturnBtn:disabled {
            opacity: 0.55 !important;
            cursor: not-allowed !important;
            pointer-events: auto !important;
        }
    </style>
@endpush

@section('content')
    <div class="erp-single-panel single-panal-erp bg-white p-4">

        <form action="{{ route('sales.returns.store') }}" method="POST" id="returnForm">
            @csrf

            <x-ui.odoo-form-ui type="sheet">
                <div class="mb-4 border-bottom pb-2">
                    <h4 class="fw-bold text-dark mb-0">{{ __('crm.record_customer_return') }}</h4>
                    <span class="fs-12 text-muted">{{ __('crm.record_customer_return_subtitle') }}</span>
                </div>

                @if ($errors->any())
                    <div class="alert alert-danger border-0 shadow-sm mb-4" role="alert">
                        <div class="fw-bold mb-1"><i class="feather-alert-circle me-1"></i>Please fix the following errors:</div>
                        <ul class="mb-0 ps-3 fs-12">
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <!-- Mode Switcher Bar -->
                <div class="mb-4 bg-light p-3 rounded border">
                    <label class="form-label fw-bold fs-11 text-uppercase text-muted d-block mb-2">{{ __('crm.return_creation_mode') }}</label>
                    <div class="d-flex gap-4 flex-wrap align-items-center">
                        <div class="form-check">
                            <input class="form-check-input mode-radio" type="radio" name="return_mode" id="mode_so" value="so" checked autocomplete="off">
                            <label class="form-check-label fw-bold text-dark fs-13" for="mode_so">
                                <i class="feather-file-text me-1 text-primary"></i>{{ __('crm.against_sales_order') }}
                            </label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input mode-radio" type="radio" name="return_mode" id="mode_direct" value="direct" autocomplete="off">
                            <label class="form-check-label fw-bold text-dark fs-13" for="mode_direct">
                                <i class="feather-plus-circle me-1 text-success"></i>{{ __('crm.direct_return') }}
                            </label>
                        </div>
                    </div>
                </div>

                <div class="row g-4 mb-4 fs-13 text-dark">
                    <!-- Column 1: Source Document & Customer -->
                    <div class="col-md-6 border-end pe-md-4">
                        <h6 class="fw-bold text-primary mb-3"><i class="feather-user me-2"></i>{{ __('crm.customer_sales_ref') }}</h6>
                        
                        <!-- SO Selector (SO Mode) -->
                        <div id="soSelectBlock">
                            <x-ui.odoo-form-ui type="select" :label="__('crm.sales_order_ref')" name="sales_order_id" id="salesOrderSelect" class="odoo-select2" :errorText="$errors->first('sales_order_id')">
                                <option value="">{{ __('crm.select_sales_order_placeholder') }}</option>
                                @foreach ($salesOrders as $so)
                                    @if (!$so->hasOnlyServices())
                                    <option value="{{ $so->id }}" @selected(old('sales_order_id', $prefillSalesOrderId) == $so->id)>
                                        {{ $so->sales_order_number }} ({{ __('crm.customer') }}: {{ $so->customer?->name }})
                                    </option>
                                    @endif
                                @endforeach
                            </x-ui.odoo-form-ui>

                            <div id="invoiceSelectWrapper" class="mt-3">
                                <x-ui.odoo-form-ui type="select" :label="__('crm.invoice_ref')" name="invoice_id" id="invoiceSelect" class="odoo-select2" :errorText="$errors->first('invoice_id')">
                                    <option value="">{{ __('crm.select_invoice_option') }}</option>
                                </x-ui.odoo-form-ui>
                            </div>
                        </div>

                        <!-- Customer Selector (Direct Mode) -->
                        <div id="customerSelectBlock" style="display: none;">
                            <x-ui.odoo-form-ui type="select" :label="__('crm.customer_name')" name="customer_id" id="customerSelect" class="odoo-select2" :errorText="$errors->first('customer_id')">
                                <option value="">{{ __('crm.select_customer') }}</option>
                                @foreach($customers as $c)
                                    <option value="{{ $c->id }}" @selected(old('customer_id', $prefillCustomerId) == $c->id)>
                                        {{ $c->name }} {{ $c->code ? "({$c->code})" : '' }}
                                    </option>
                                @endforeach
                            </x-ui.odoo-form-ui>
                        </div>

                        <x-ui.odoo-form-ui type="input" :label="__('crm.reason_for_return')" name="reason" :value="old('reason')" :placeholder="__('crm.reason_placeholder')" />
                    </div>

                    <!-- Column 2: Date & Return Code -->
                    <div class="col-md-6 ps-md-4">
                        <h6 class="fw-bold text-primary mb-3"><i class="feather-calendar me-2"></i>{{ __('crm.return_details') }}</h6>
                        <x-ui.odoo-form-ui type="input" :label="__('crm.return_number')" name="return_number" :value="old('return_number', $nextReturnNumber)" :readonly="true" :required="true" :errorText="$errors->first('return_number')" style="font-weight: bold;" />

                        <x-ui.odoo-form-ui type="input" inputType="date" :label="__('crm.return_date')" name="return_date" :value="old('return_date', date('Y-m-d'))" :required="true" :errorText="$errors->first('return_date')" />
                    </div>
                </div>

                <!-- Return Lines Table -->
                <div class="border-top pt-4 mt-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <div>
                            <h6 class="fw-bold text-dark mb-0 fs-14"><i class="feather-rotate-ccw me-2 text-danger"></i>{{ __('crm.items_to_return') }}</h6>
                            <span id="itemsHint" class="fs-12 text-muted">{{ __('crm.select_so_hint') }}</span>
                        </div>
                    </div>

                    <!-- Not Dispatched Warning Banner -->
                    <div id="notDispatchedAlert" class="d-none mb-3">
                        <div class="alert alert-warning border-0 shadow-sm d-flex align-items-start gap-3 p-3 mb-0 rounded-3" style="background-color: #fff8e6; border-left: 4px solid #ffc107 !important;">
                            <i class="feather-alert-triangle text-warning fs-20 flex-shrink-0 mt-1"></i>
                            <div class="flex-grow-1">
                                <h6 class="fw-bold text-dark mb-1 fs-13">{{ __('crm.order_not_dispatched_title') }}</h6>
                                <p class="text-muted fs-12 mb-0">{{ __('crm.order_not_dispatched_desc') }}</p>
                            </div>
                        </div>
                    </div>

                    <div class="table-responsive border rounded bg-white">
                        <x-ui.odoo-form-ui type="table" id="returnItemsTable">
                            <thead class="table-light fs-12">
                                <tr>
                                    <th style="width: 40%;" class="ps-3">{{ __('crm.product_details_serials') }}</th>
                                    <th style="width: 25%;">{{ __('crm.restock_warehouse') }}</th>
                                    <th class="text-end" style="width: 13%;">{{ __('crm.return_qty') }}</th>
                                    <th class="text-end pe-3" style="width: 17%;">{{ __('crm.refund_unit_price') }} ({{ active_currency_symbol() }})</th>
                                    <th class="text-center pe-3" style="width: 5%;"></th>
                                </tr>
                            </thead>
                            <tbody id="returnItemsBody" class="fs-13 text-dark">
                                <tr id="emptyItemsRow">
                                    <td colspan="5" class="text-center text-muted py-4 fs-12">
                                        <i class="feather-info me-1"></i>{{ __('crm.please_select_so_invoice') }}
                                    </td>
                                </tr>
                            </tbody>
                        </x-ui.odoo-form-ui>
                    </div>

                    <!-- Add a line button outside table (Direct Mode) -->
                    <div class="mt-3" id="directAddContainer" style="display: none;">
                        <button type="button" class="btn btn-xs btn-outline-primary fw-bold" id="addDirectItemBtn" style="font-size: 10px; padding: 2px 8px; text-transform: none !important;">
                            <i class="feather-plus me-1"></i>{{ __('crm.add_a_line') }}
                        </button>
                    </div>
                </div>

                <div class="d-flex justify-content-end gap-2 mt-4 pt-3 border-top">
                    <x-ui.button href="{{ route('sales.returns.index') }}" variant="light" class="border px-4">{{ __('crm.cancel') }}</x-ui.button>
                    <x-ui.button type="submit" id="saveReturnBtn" variant="primary" icon="feather-save" class="px-4" style="background-color: #714B67; border-color: #714B67;">{{ __('crm.save_return_draft') }}</x-ui.button>
                </div>
            </x-ui.odoo-form-ui>
        </form>
    </div>
@endsection


@push('scripts')
    <script src="{{ asset('assets/vendors/js/select2.min.js') }}"></script>
    <script src="{{ asset('assets/vendors/js/select2-active.min.js') }}"></script>
    @php
        $salesOrdersData = $salesOrders->filter(function($so) {
            return !$so->hasOnlyServices();
        })->map(function($so) use ($soDispatchedMap, $soReturnedMap) {
            $soSubtotal = (float)($so->subtotal ?: 1);
            $soDiscountType = $so->discount_type ?? 'item_wise';
            $soOrderDiscount = ($soDiscountType === 'order_wise') ? (float)($so->discount ?: 0) : 0;
            return [
                'id' => $so->id,
                'sales_order_number' => $so->sales_order_number,
                'customer_name' => $so->customer?->name,
                'items' => $so->items->filter(function($item) {
                    return !($item->product && $item->product->isService());
                })->map(function($item) use ($so, $soSubtotal, $soOrderDiscount, $soDiscountType, $soDispatchedMap, $soReturnedMap) {
                    $qty = (float)$item->quantity;
                    $grossPrice = (float)$item->unit_price;
                    $lineGrossTotal = $qty * $grossPrice;
                    $totalItemDisc = 0;
                    if ($soDiscountType === 'order_wise') {
                        $totalItemDisc = ($soSubtotal > 0 && $soOrderDiscount > 0) ? ($lineGrossTotal / $soSubtotal) * $soOrderDiscount : 0;
                    } else {
                        $totalItemDisc = (float)($item->discount ?? 0);
                    }
                    $netPrice = ($qty > 0) ? round(convert_from_base(($lineGrossTotal - $totalItemDisc) / $qty), 2) : round(convert_from_base($grossPrice), 2);

                    $dispQty = (float)($soDispatchedMap[$so->id . '_' . $item->product_id] ?? 0.0);
                    $retQty = (float)($soReturnedMap[$so->id . '_' . $item->product_id] ?? 0.0);
                    $maxReturnable = max(0.0, round($dispQty - $retQty, 4));

                    return [
                        'product_id' => $item->product_id,
                        'item_name' => $item->item_name ?? $item->product?->name ?? 'Product Item',
                        'ordered_quantity' => $qty,
                        'dispatched_quantity' => $dispQty,
                        'already_returned_quantity' => $retQty,
                        'max_returnable_quantity' => $maxReturnable,
                        'quantity' => $maxReturnable,
                        'unit_price' => $netPrice,
                        'warehouse_id' => $item->warehouse_id,
                        'warehouse_name' => $item->warehouse?->name ?? 'Main Warehouse',
                        'track_serial_number' => (bool)($item->product?->track_serial_number),
                    ];
                })->values()->toArray()
            ];
        })->values()->toArray();

        $invoicesData = $invoices->map(function($inv) use ($invDispatchedMap, $soDispatchedMap, $invReturnedMap, $soReturnedMap) {
            $invSubtotal = (float)($inv->subtotal ?: 1);
            $invDiscountType = $inv->discount_type ?? 'item_wise';
            $invOrderDiscount = ($invDiscountType === 'order_wise') ? (float)($inv->discount_amount ?: 0) : 0;
            return [
                'id' => $inv->id,
                'invoice_number' => $inv->invoice_number,
                'sales_order_id' => $inv->sales_order_id,
                'invoice_date' => $inv->invoice_date ? $inv->invoice_date->format('d/m/Y') : '',
                'total_amount' => round(convert_from_base((float)$inv->total_amount), 2),
                'gst_type' => $inv->gst_type ?? ((float)$inv->igst_amount > 0 ? 'IGST' : 'CGST + SGST'),
                'items' => $inv->items->filter(function($item) {
                    return !($item->product && $item->product->isService());
                })->map(function($item) use ($inv, $invSubtotal, $invOrderDiscount, $invDiscountType, $invDispatchedMap, $soDispatchedMap, $invReturnedMap, $soReturnedMap) {
                    $qty = (float)$item->quantity;
                    $grossPrice = (float)$item->unit_price;
                    $lineGrossTotal = $qty * $grossPrice;
                    $totalItemDisc = 0;
                    if ($invDiscountType === 'order_wise') {
                        $totalItemDisc = ($invSubtotal > 0 && $invOrderDiscount > 0) ? ($lineGrossTotal / $invSubtotal) * $invOrderDiscount : 0;
                    } else {
                        $totalItemDisc = (float)($item->discount ?? 0);
                    }
                    $netPrice = ($qty > 0) ? round(convert_from_base(($lineGrossTotal - $totalItemDisc) / $qty), 2) : round(convert_from_base($grossPrice), 2);

                    $dispQty = (float)($invDispatchedMap[$inv->id . '_' . $item->product_id] ?? ($inv->sales_order_id ? ($soDispatchedMap[$inv->sales_order_id . '_' . $item->product_id] ?? 0.0) : 0.0));
                    $retQty = (float)($invReturnedMap[$inv->id . '_' . $item->product_id] ?? ($inv->sales_order_id ? ($soReturnedMap[$inv->sales_order_id . '_' . $item->product_id] ?? 0.0) : 0.0));
                    $maxReturnable = max(0.0, round($dispQty - $retQty, 4));

                    return [
                        'product_id' => $item->product_id,
                        'item_name' => $item->item_name ?? $item->product?->name ?? 'Product Item',
                        'ordered_quantity' => $qty,
                        'dispatched_quantity' => $dispQty,
                        'already_returned_quantity' => $retQty,
                        'max_returnable_quantity' => $maxReturnable,
                        'quantity' => $maxReturnable,
                        'unit_price' => $netPrice,
                        'warehouse_id' => $item->warehouse_id,
                        'warehouse_name' => $item->warehouse?->name ?? 'Main Warehouse',
                        'track_serial_number' => (bool)($item->product?->track_serial_number),
                    ];
                })->values()->toArray()
            ];
        })->values()->toArray();
    @endphp
    <script>
        const warehouses = @json($formattedWarehouses);
        const productsList = @json($formattedProducts);
        const salesOrdersList = @json($salesOrdersData);
        const invoicesList = @json($invoicesData);
        const prefillSalesOrderId = @json($prefillSalesOrderId);
        const prefillInvoiceId = @json($prefillInvoiceId);
        const itemsBody = document.getElementById('returnItemsBody');
        const itemsHint = document.getElementById('itemsHint');
        const directAddContainer = document.getElementById('directAddContainer');
        const soSelectBlock = document.getElementById('soSelectBlock');
        const customerSelectBlock = document.getElementById('customerSelectBlock');

        const returnI18n = {
            notDispatchedYetBadge: @json(__('crm.not_dispatched_yet_badge')),
            notDispatchedShort: @json(__('crm.not_dispatched_short')),
            alreadyReturnedShort: @json(__('crm.already_returned_short')),
            dispatchedBadge: @json(__('crm.dispatched_badge_label')),
            returnedBadge: @json(__('crm.returned_badge_label')),
            maxReturnable: @json(__('crm.max_returnable_label')),
            maxReturnableQtyIs: @json(__('crm.max_returnable_qty_is')),
        };

        let directItemIndex = 0;

        function initSelect2(context) {
            $(context).find('.odoo-select2').select2({
                theme: 'bootstrap-5',
                width: '100%'
            });
        }

        $(document).ready(function() {
            initSelect2(document);

            function renderItemsList(items) {
                itemsBody.innerHTML = '';
                const mode = document.querySelector('input[name="return_mode"]:checked')?.value || 'so';
                const soId = $('#salesOrderSelect').val();

                if (!items || items.length === 0) {
                    itemsBody.innerHTML = '<tr id="emptyItemsRow"><td colspan="5" class="text-center text-muted py-4 fs-12"><i class="feather-info me-1"></i>No products found.</td></tr>';
                    $('#notDispatchedAlert').addClass('d-none');
                    validateReturnForm();
                    return;
                }

                const hasZeroReturnableAll = (mode === 'so') && Boolean(soId) && (items.length > 0) && items.every(it => (parseFloat(it.max_returnable_quantity) || 0) <= 0);

                if (hasZeroReturnableAll) {
                    $('#notDispatchedAlert').removeClass('d-none');
                } else {
                    $('#notDispatchedAlert').addClass('d-none');
                }

                items.forEach((item, index) => {
                    if (!item.product_id) return;
                    
                    const isSerial = item.track_serial_number;
                    const serialBlock = isSerial ? `
                        <div id="serial_block_${index}" class="mt-2 p-3 bg-white border border-primary-subtle rounded shadow-sm">
                            <div class="d-flex align-items-center justify-content-between mb-2">
                                <span class="fw-bold fs-11 text-dark d-flex align-items-center">
                                    <i class="feather-hash text-primary me-1 fs-12"></i>Tracked Serial Numbers (Returning):
                                </span>
                                <button type="button" class="btn btn-xs btn-outline-primary fw-semibold fetch-sold-serials-btn" data-product-id="${item.product_id}" data-warehouse-id="${item.warehouse_id}" data-idx="${index}">
                                    <i class="feather-zap me-1"></i>Auto-Fill Sold
                                </button>
                            </div>
                            <textarea name="items[${index}][serial_numbers]" id="serial_input_${index}" class="form-control form-control-sm font-monospace fs-11 text-dark" rows="2" placeholder="Scan barcode or enter returning serial numbers (1 per line or comma)..."></textarea>
                            <span class="fs-10 text-muted mt-1 d-block"><i class="feather-info me-1"></i>Restores serial numbers back to Available status in inventory upon approval.</span>
                        </div>
                    ` : '';

                    const dispQty = parseFloat(item.dispatched_quantity) || 0;
                    const retQty = parseFloat(item.already_returned_quantity) || 0;
                    const maxReturnable = (item.max_returnable_quantity !== undefined) ? parseFloat(item.max_returnable_quantity) : parseFloat(item.quantity);
                    const isNotDispatched = (mode === 'so' && dispQty <= 0);
                    const isFullyReturned = (mode === 'so' && !isNotDispatched && maxReturnable <= 0);
                    const isNotReturnable = (mode === 'so' && maxReturnable <= 0);

                    // Badge rendering
                    let badgeHtml = '';
                    if (mode === 'so') {
                        if (isNotDispatched) {
                            badgeHtml = `
                                <div class="mt-1">
                                    <span class="badge bg-soft-warning text-warning fs-11 fw-semibold d-inline-flex align-items-center">
                                        <i class="feather-alert-triangle me-1"></i>${returnI18n.notDispatchedYetBadge}
                                    </span>
                                </div>
                            `;
                        } else {
                            badgeHtml = `
                                <div class="d-flex align-items-center gap-1 mt-1 flex-wrap">
                                    <span class="badge bg-soft-info text-info fs-10 fw-semibold d-inline-flex align-items-center">
                                        <i class="feather-truck me-1"></i>${returnI18n.dispatchedBadge}: ${dispQty}
                                    </span>
                                    ${retQty > 0 ? `
                                        <span class="badge bg-soft-secondary text-muted fs-10 fw-semibold">
                                            ${returnI18n.returnedBadge}: ${retQty}
                                        </span>
                                    ` : ''}
                                </div>
                            `;
                        }
                    }

                    const row = `
                        <tr class="item-row align-top ${isNotReturnable ? 'table-light bg-light opacity-75' : ''}">
                            <td class="ps-3 pe-2 py-2">
                                <strong class="text-dark fs-13 d-block">${escapeHtml(item.item_name)}</strong>
                                ${badgeHtml}
                                <input type="hidden" name="items[${index}][product_id]" value="${item.product_id}" ${isNotReturnable ? 'disabled' : ''}>
                                ${!isNotReturnable ? serialBlock : ''}
                            </td>
                            <td class="px-2 py-2">
                                <span class="text-dark fw-semibold fs-12">${escapeHtml(item.warehouse_name)}</span>
                                <input type="hidden" name="items[${index}][warehouse_id]" value="${item.warehouse_id}" ${isNotReturnable ? 'disabled' : ''}>
                            </td>
                            <td class="text-end px-2 py-2">
                                <div class="d-inline-flex flex-column align-items-end" style="min-width: 120px;">
                                    ${isNotReturnable ? `
                                        <input type="number" 
                                               name="items[${index}][quantity]" 
                                               class="form-control odoo-table-input text-end fw-bold text-muted bg-light return-qty-input" 
                                               value="0" 
                                               data-max="0"
                                               min="0" 
                                               max="0" 
                                               disabled
                                               style="width: 100px; cursor: not-allowed;">
                                        <span class="text-danger fs-10 mt-1 fw-semibold">
                                            <i class="feather-x-circle me-1"></i>${isNotDispatched ? returnI18n.notDispatchedShort : returnI18n.alreadyReturnedShort}
                                        </span>
                                    ` : `
                                        <input type="number" 
                                               name="items[${index}][quantity]" 
                                               class="form-control odoo-table-input text-end fw-bold text-primary return-qty-input" 
                                               value="${maxReturnable}" 
                                               data-max="${maxReturnable}"
                                               data-dispatched="${dispQty}"
                                               data-returned="${retQty}"
                                               min="0.0001" 
                                               max="${maxReturnable}" 
                                               step="any"
                                               required 
                                               style="width: 100px;">
                                        <span class="text-muted fs-10 mt-1 font-monospace">${returnI18n.maxReturnable}: <strong class="text-dark">${maxReturnable}</strong></span>
                                        <div class="qty-error-msg text-danger fs-11 text-end mt-1 fw-semibold" style="display: none;"></div>
                                    `}
                                </div>
                            </td>
                            <td class="text-end pe-3 py-2">
                                <input type="number" 
                                       name="items[${index}][unit_price]" 
                                       class="form-control odoo-table-input text-end text-muted fw-bold ${isNotReturnable ? 'bg-light' : ''}" 
                                       value="${item.unit_price}" 
                                       min="0" 
                                       step="0.01" 
                                       ${isNotReturnable ? 'disabled' : 'required'} 
                                       style="width: 120px; margin-left: auto;">
                            </td>
                            <td class="text-center pe-3 py-2 align-middle">
                                <button type="button" class="btn btn-sm btn-link text-danger remove-row-btn p-1 border-0" title="Remove item from return">
                                    <i class="feather-trash-2 fs-15"></i>
                                </button>
                            </td>
                        </tr>
                    `;
                    const $tr = $(row);
                    $(itemsBody).append($tr);

                    $tr.find('.remove-row-btn').on('click', function() {
                        $tr.remove();
                        if (itemsBody.querySelectorAll('tr.item-row').length === 0) {
                            itemsBody.innerHTML = '<tr id="emptyItemsRow"><td colspan="5" class="text-center text-muted py-4 fs-12"><i class="feather-info me-1"></i>No products found.</td></tr>';
                            $('#notDispatchedAlert').addClass('d-none');
                        }
                        validateReturnForm();
                    });

                    attachSoldSerialsHandler($tr);
                });

                validateReturnForm();
            }

            function updateModeValidation(mode) {
                $('#notDispatchedAlert').addClass('d-none');
                if (mode === 'direct') {
                    soSelectBlock.style.display = 'none';
                    customerSelectBlock.style.display = 'block';
                    directAddContainer.style.display = 'block';
                    itemsHint.textContent = 'Add product line items manually to issue a Direct Sales Return.';

                    $('#salesOrderSelect').prop('required', false).val('').trigger('change.select2');
                    $('#customerSelect').prop('required', true);

                    if ($('#returnItemsBody tr.item-row').length === 0) {
                        itemsBody.innerHTML = '';
                        addDirectItemRow();
                    } else {
                        validateReturnForm();
                    }
                } else {
                    soSelectBlock.style.display = 'block';
                    customerSelectBlock.style.display = 'none';
                    directAddContainer.style.display = 'none';
                    itemsHint.textContent = 'Select a Sales Order / Invoice to populate return items.';

                    $('#salesOrderSelect').prop('required', true);
                    $('#customerSelect').prop('required', false).val('').trigger('change.select2');

                    itemsBody.innerHTML = '<tr id="emptyItemsRow"><td colspan="5" class="text-center text-muted py-4 fs-12"><i class="feather-info me-1"></i>Please select a Sales Order to populate items.</td></tr>';
                    if ($('#salesOrderSelect').val()) {
                        $('#salesOrderSelect').trigger('change');
                    } else {
                        validateReturnForm();
                    }
                }
            }

            function validateReturnForm() {
                let isValid = true;
                const mode = document.querySelector('input[name="return_mode"]:checked')?.value || 'so';
                const $rows = $('#returnItemsBody tr.item-row');

                if ($rows.length === 0) {
                    isValid = false;
                }

                let returnableRowsCount = 0;
                let totalReturnQty = 0;

                $rows.each(function() {
                    const $row = $(this);
                    const $qtyInput = $row.find('.return-qty-input');
                    const $errorMsg = $row.find('.qty-error-msg');

                    if ($qtyInput.prop('disabled')) {
                        return; // Skip non-returnable / disabled rows
                    }

                    returnableRowsCount++;
                    const rawVal = $qtyInput.val();
                    const val = parseFloat(rawVal);
                    const maxAttr = $qtyInput.attr('data-max');
                    const maxVal = (maxAttr !== undefined && maxAttr !== '') ? parseFloat(maxAttr) : null;

                    if (rawVal === '' || isNaN(val) || val <= 0) {
                        isValid = false;
                        $qtyInput.addClass('is-invalid');
                        if ($errorMsg.length) {
                            $errorMsg.text('Qty must be > 0').show();
                        }
                    } else if (mode === 'so' && maxVal !== null && !isNaN(maxVal) && val > maxVal) {
                        isValid = false;
                        $qtyInput.addClass('is-invalid');
                        if ($errorMsg.length) {
                            $errorMsg.text(`${returnI18n.maxReturnableQtyIs} ${maxVal}`).show();
                        }
                    } else {
                        $qtyInput.removeClass('is-invalid');
                        if ($errorMsg.length) {
                            $errorMsg.text('').hide();
                        }
                        totalReturnQty += val;
                    }
                });

                if (mode === 'so') {
                    if (!$('#salesOrderSelect').val()) {
                        isValid = false;
                    }
                    if (returnableRowsCount === 0 || totalReturnQty <= 0) {
                        isValid = false;
                    }
                }

                if (mode === 'direct' && !$('#customerSelect').val()) {
                    isValid = false;
                }

                $('#saveReturnBtn').prop('disabled', !isValid);
                if (!isValid) {
                    $('#saveReturnBtn').addClass('btn-disabled-save');
                } else {
                    $('#saveReturnBtn').removeClass('btn-disabled-save');
                }

                return isValid;
            }

            // Live event listener on return quantity inputs
            $(document).on('input change keyup blur', '.return-qty-input', function() {
                validateReturnForm();
            });

            // Sales Order Selection Handler
            $('#salesOrderSelect').on('change', function() {
                if (document.querySelector('input[name="return_mode"]:checked').value === 'direct') return;

                const soId = $(this).val();
                const $invoiceSel = $('#invoiceSelect');
                $invoiceSel.empty().append('<option value="">-- All Invoices / Select Specific Invoice --</option>');

                if (!soId) {
                    $invoiceSel.trigger('change.select2');
                    itemsBody.innerHTML = '<tr id="emptyItemsRow"><td colspan="5" class="text-center text-muted py-4 fs-12"><i class="feather-info me-1"></i>Please select a Sales Order to populate items.</td></tr>';
                    $('#notDispatchedAlert').addClass('d-none');
                    validateReturnForm();
                    return;
                }

                // Populate Invoices belonging to this Sales Order
                const currencySymbol = "{{ active_currency_symbol() }}";
                const matchingInvoices = invoicesList.filter(inv => inv.sales_order_id == soId);
                matchingInvoices.forEach(inv => {
                    const isSelected = (prefillInvoiceId && prefillInvoiceId == inv.id) ? 'selected' : '';
                    $invoiceSel.append(`<option value="${inv.id}" ${isSelected}>${inv.invoice_number} ({{ __('crm.date') }}: ${inv.invoice_date} - {{ __('crm.total') }}: ${currencySymbol}${inv.total_amount.toFixed(2)} - {{ __('crm.taxes') }}: ${inv.gst_type})</option>`);
                });

                if (matchingInvoices.length > 0) {
                    const activeInvId = (prefillInvoiceId && matchingInvoices.some(i => i.id == prefillInvoiceId)) ? prefillInvoiceId : matchingInvoices[0].id;
                    $invoiceSel.val(activeInvId).trigger('change.select2');
                    const targetInvoice = matchingInvoices.find(i => i.id == activeInvId) || matchingInvoices[0];
                    renderItemsList(targetInvoice.items);
                } else {
                    $invoiceSel.trigger('change.select2');
                    const selectedSo = salesOrdersList.find(so => so.id == soId);
                    if (selectedSo) {
                        renderItemsList(selectedSo.items);
                    } else {
                        validateReturnForm();
                    }
                }
            });

            // Invoice Selection Handler
            $('#invoiceSelect').on('change', function() {
                const invId = $(this).val();
                if (invId) {
                    const selectedInv = invoicesList.find(inv => inv.id == invId);
                    if (selectedInv) {
                        renderItemsList(selectedInv.items);
                    }
                } else {
                    const soId = $('#salesOrderSelect').val();
                    if (soId) {
                        const selectedSo = salesOrdersList.find(so => so.id == soId);
                        if (selectedSo) {
                            renderItemsList(selectedSo.items);
                        }
                    }
                }
            });

            // Customer Selection Handler for Direct Mode
            $('#customerSelect').on('change', function() {
                validateReturnForm();
            });

            // Mode Switching Handler
            document.querySelectorAll('input[name="return_mode"]').forEach(radio => {
                radio.addEventListener('change', function() {
                    updateModeValidation(this.value);
                });
            });

            // Initialize Mode Validation state & auto-trigger initial selected SO
            const initialMode = document.querySelector('input[name="return_mode"]:checked').value;
            updateModeValidation(initialMode);
            if (initialMode === 'so' && $('#salesOrderSelect').val()) {
                $('#salesOrderSelect').trigger('change');
            }

            // Add Direct Item Row Handler
            $('#addDirectItemBtn').on('click', addDirectItemRow);

            function addDirectItemRow() {
                const idx = directItemIndex++;
                const productOptions = productsList.map(p => 
                    `<option value="${p.id}" data-price="${p.selling_price}" data-serial="${p.track_serial_number ? '1' : '0'}">${escapeHtml(p.name)} ${p.sku ? `(${escapeHtml(p.sku)})` : ''}</option>`
                ).join('');

                const warehouseOptions = warehouses.map(w => 
                    `<option value="${w.id}">${escapeHtml(w.name)}</option>`
                ).join('');

                const newRow = `
                    <tr class="item-row align-top" id="direct_row_${idx}">
                        <td class="ps-3 pe-2 py-2">
                            <select name="items[${idx}][product_id]" class="form-select odoo-table-select product-select odoo-select2 fw-semibold" data-idx="${idx}" required>
                                <option value="">-- Select Product --</option>
                                ${productOptions}
                            </select>
                            <div id="serial_block_${idx}" class="mt-2 p-3 bg-white border border-primary-subtle rounded shadow-sm" style="display: none;">
                                <div class="d-flex align-items-center justify-content-between mb-2">
                                    <span class="fw-bold fs-11 text-dark d-flex align-items-center">
                                        <i class="feather-hash text-primary me-1 fs-12"></i>Tracked Serial Numbers (Returning):
                                    </span>
                                    <button type="button" class="btn btn-xs btn-outline-primary fw-semibold fetch-sold-serials-btn" data-idx="${idx}">
                                        <i class="feather-zap me-1"></i>Auto-Fill Sold
                                    </button>
                                </div>
                                <textarea name="items[${idx}][serial_numbers]" id="serial_input_${idx}" class="form-control form-control-sm font-monospace fs-11 text-dark" rows="2" placeholder="Scan barcode or enter returning serial numbers (1 per line or comma)..."></textarea>
                                <span class="fs-10 text-muted mt-1 d-block"><i class="feather-info me-1"></i>Restores serial numbers back to Available status in inventory upon approval.</span>
                            </div>
                        </td>
                        <td class="px-2 py-2">
                            <select name="items[${idx}][warehouse_id]" class="form-select odoo-table-select warehouse-select odoo-select2" data-idx="${idx}" required>
                                ${warehouseOptions}
                            </select>
                        </td>
                        <td class="text-end px-2 py-2">
                            <div class="d-inline-flex flex-column align-items-end" style="min-width: 120px;">
                                <input type="number" name="items[${idx}][quantity]" class="form-control odoo-table-input text-end dispatch-qty-input fw-bold return-qty-input" value="1" min="0.0001" step="any" required style="width: 100px;">
                                <div class="qty-error-msg text-danger fs-11 text-end mt-1 fw-semibold" style="display: none;"></div>
                            </div>
                        </td>
                        <td class="text-end pe-3 py-2">
                            <input type="number" name="items[${idx}][unit_price]" class="form-control odoo-table-input text-end unit-price-input fw-bold" value="0.00" min="0" step="0.01" required style="width: 120px; margin-left: auto;">
                        </td>
                        <td class="text-center px-2 py-2">
                            <button type="button" class="btn btn-sm btn-link text-danger remove-row-btn p-1 border-0" data-idx="${idx}" title="Remove line item">
                                <i class="feather-trash-2 fs-14"></i>
                            </button>
                        </td>
                    </tr>
                `;

                const $tr = $(newRow);
                $(itemsBody).append($tr);
                initSelect2($tr);

                // Auto update price and serial block on product change
                $tr.find('.product-select').on('change', function() {
                    const selectedOpt = $(this).find('option:selected');
                    const price = selectedOpt.data('price') || 0;
                    const isSerial = selectedOpt.data('serial') == 1;

                    $tr.find('.unit-price-input').val(price);
                    const block = document.getElementById(`serial_block_${idx}`);
                    if (block) {
                        block.style.display = isSerial ? 'block' : 'none';
                    }
                    validateReturnForm();
                });

                // Remove Row Handler
                $tr.find('.remove-row-btn').on('click', function() {
                    $tr.remove();
                    if (itemsBody.querySelectorAll('tr.item-row').length === 0) {
                        itemsBody.innerHTML = '<tr id="emptyItemsRow"><td colspan="5" class="text-center text-muted py-4 fs-12"><i class="feather-info me-1"></i>No items selected.</td></tr>';
                    }
                    validateReturnForm();
                });

                attachSoldSerialsHandler($tr);
                validateReturnForm();
            }

            function attachSoldSerialsHandler($tr) {
                $tr.find('.fetch-sold-serials-btn').on('click', function() {
                    const prodId = $(this).data('product-id') || $tr.find('.product-select').val();
                    const whId = $(this).data('warehouse-id') || $tr.find('.warehouse-select').val();
                    const idx = $(this).data('idx');

                    if (!prodId) {
                        alert('Please select a product first.');
                        return;
                    }

                    fetch(`{{ route('sales.dispatches.available-serials') }}?product_id=${prodId}&warehouse_id=${whId}&status=Sold`)
                        .then(res => res.json())
                        .then(data => {
                            if (data.serials && data.serials.length) {
                                const qty = parseFloat($tr.find('.return-qty-input').val()) || 1;
                                const serialsToFill = data.serials.slice(0, qty).join("\n");
                                document.getElementById(`serial_input_${idx}`).value = serialsToFill;
                            } else {
                                alert('No sold serial numbers found for this product/warehouse.');
                            }
                        })
                        .catch(() => {
                            alert('Unable to fetch sold serial numbers.');
                        });
                });
            }

            function escapeHtml(value) {
                const element = document.createElement('div');
                element.textContent = value;
                return element.innerHTML;
            }

            // Form Submit Listener for Validation Check
            document.getElementById('returnForm').addEventListener('submit', function(e) {
                if (!validateReturnForm()) {
                    e.preventDefault();
                    return false;
                }
            });
        });
    </script>
@endpush
