@extends('layouts.duralux')

@section('title', 'New Purchase Invoice | SaaS ERP')
@section('page-title', 'New Purchase Invoice')
@section('breadcrumb')
    <a href="{{ route('purchase.bills.index') }}">{{ __('purchase.vendor_bills') }}</a> &gt; New Purchase Invoice
@endsection

@section('page-actions')
    <div class="d-flex align-items-center gap-2">
        <x-ui.button :href="route('purchase.bills.create-service')" variant="light" class="border" icon="feather-truck">
            Freight / Service Bill
        </x-ui.button>
        <x-ui.button :href="route('purchase.bills.index')" variant="light" class="border">Back to Bills</x-ui.button>
    </div>
@endsection

@section('content')
    <div class="erp-single-panel">
        @if ($errors->any())
            <x-ui.toast :auto="true" type="error" title="Validation Failed: {{ $errors->first() }}" />
        @endif
        @if (session('error'))
            <x-ui.toast :auto="true" type="error" :title="session('error')" />
        @endif

        <form action="{{ route('purchase.bills.store') }}" method="POST" id="directPurchaseInvoiceForm">
            @csrf
            <input type="hidden" name="discount_type" value="without_discount">
            <input type="hidden" name="freight_terms" value="to_pay">

            <div class="card border mb-4">
                <div class="card-header bg-light py-2">
                    <h6 class="fw-bold mb-0 fs-13"><i class="feather-file-text me-1 text-primary"></i>Purchase Invoice Details</h6>
                </div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label fs-12 fw-semibold">Vendor / Supplier <span class="text-danger">*</span></label>
                            <select name="vendor_id" id="directVendorSelect" class="form-select form-select-sm" data-searchable="true" data-no-ajax="true" required>
                                <option value="">Select Vendor...</option>
                                @foreach($vendors as $v)
                                    <option value="{{ $v->id }}" @selected(old('vendor_id') == $v->id)>
                                        {{ $v->name }}{{ $v->is_self_company ? ' (Self-Company)' : '' }}
                                    </option>
                                @endforeach
                            </select>
                        </div>

                        <div class="col-md-4 d-none" id="interCompanyBranchWrap">
                            <label class="form-label fs-12 fw-semibold">Seller Company Branch <span class="text-danger">*</span></label>
                            <select name="inter_company_target_branch_id" id="interCompanyBranchSelect" class="form-select form-select-sm">
                                <option value="">-- Select Seller Branch --</option>
                            </select>
                            <small class="text-muted fs-11">Auto-posts Sales Invoice in selected seller branch.</small>
                        </div>

                        <div class="col-md-4">
                            <label class="form-label fs-12 fw-semibold">Receiving Warehouse <span class="text-danger">*</span></label>
                            <select name="warehouse_id" id="directWarehouseSelect" class="form-select form-select-sm" required>
                                @foreach($warehouses as $wh)
                                    <option value="{{ $wh->id }}" @selected(old('warehouse_id') == $wh->id)>{{ $wh->name }}{{ $wh->is_default ? ' (Default)' : '' }}</option>
                                @endforeach
                            </select>
                        </div>

                        <div class="col-md-4">
                            <label class="form-label fs-12 fw-semibold">Vendor Invoice No.</label>
                            <input type="text" name="vendor_invoice_number" class="form-control form-control-sm font-monospace" value="{{ old('vendor_invoice_number') }}" placeholder="e.g. INV-2026-001">
                        </div>

                        <div class="col-md-2">
                            <label class="form-label fs-12 fw-semibold">Bill Date <span class="text-danger">*</span></label>
                            <input type="date" name="bill_date" class="form-control form-control-sm" value="{{ old('bill_date', now()->toDateString()) }}" required>
                        </div>

                        <div class="col-md-2">
                            <label class="form-label fs-12 fw-semibold">Due Date <span class="text-danger">*</span></label>
                            <input type="date" name="due_date" class="form-control form-control-sm" value="{{ old('due_date', now()->addDays(30)->toDateString()) }}" required>
                        </div>

                        <div class="col-md-4">
                            <label class="form-label fs-12 fw-semibold">Tax Option</label>
                            <select name="tax_type" id="directTaxType" class="form-select form-select-sm">
                                <option value="item_wise_tax" @selected(old('tax_type', 'item_wise_tax') === 'item_wise_tax')>Item Level Tax (GST %)</option>
                                <option value="without_tax" @selected(old('tax_type') === 'without_tax')>Without Tax</option>
                            </select>
                        </div>

                        <div class="col-md-4" id="directGstWrap">
                            <label class="form-label fs-12 fw-semibold">GST Type</label>
                            <select name="gst_type" class="form-select form-select-sm">
                                <option value="cgst_sgst" @selected(old('gst_type', 'cgst_sgst') === 'cgst_sgst')>Intra-State (CGST + SGST)</option>
                                <option value="igst" @selected(old('gst_type') === 'igst')>Inter-State (IGST)</option>
                            </select>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Items Table --}}
            <div class="card border">
                <div class="card-header bg-light py-2 d-flex justify-content-between align-items-center">
                    <h6 class="fw-bold mb-0 fs-13"><i class="feather-box me-1 text-primary"></i>Purchased Items (Direct Stock Inflow)</h6>
                    <button type="button" class="btn btn-sm btn-soft-primary" id="addPurchaseItemBtn">
                        <i class="feather-plus me-1"></i>Add Item
                    </button>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0" id="directBillItemsTable">
                        <thead class="table-light">
                            <tr>
                                <th style="width: 38%;">Product <span class="text-danger">*</span></th>
                                <th style="width: 14%;">Quantity <span class="text-danger">*</span></th>
                                <th style="width: 16%;">Unit Rate ({{ active_currency_symbol() }}) <span class="text-danger">*</span></th>
                                <th style="width: 12%;" class="tax-col">Tax (%)</th>
                                <th style="width: 14%;" class="text-end">Line Total</th>
                                <th style="width: 6%;" class="text-center"></th>
                            </tr>
                        </thead>
                        <tbody id="directBillItemsBody">
                            <tr class="bill-item-row">
                                <td>
                                    <select name="items[0][product_id]" class="form-select form-select-sm item-product" required>
                                        <option value="">Select Product...</option>
                                        @foreach($products as $p)
                                            <option value="{{ $p->id }}" data-cost="{{ (float) ($p->cost_price ?? 0) }}" data-tax="{{ (float) ($p->gst_rate ?? 0) }}" data-uom="{{ $p->uom?->code ?? 'MT' }}">
                                                {{ $p->name }} ({{ $p->sku }}) [{{ $p->uom?->code ?? 'MT' }}]
                                            </option>
                                        @endforeach
                                    </select>
                                    <input type="hidden" name="items[0][warehouse_id]" class="item-warehouse" value="">
                                </td>
                                <td>
                                    <input type="number" step="0.0001" min="0.0001" name="items[0][quantity]" class="form-control form-control-sm font-monospace item-qty" placeholder="0.00" required>
                                </td>
                                <td>
                                    <input type="number" step="0.01" min="0" name="items[0][unit_price]" class="form-control form-control-sm font-monospace item-rate" value="0" required>
                                </td>
                                <td class="tax-col">
                                    <input type="number" step="0.01" min="0" max="100" name="items[0][tax_rate]" class="form-control form-control-sm font-monospace item-tax" value="0">
                                </td>
                                <td class="text-end font-monospace fw-bold item-total">{{ active_currency_symbol() }}0.00</td>
                                <td class="text-center">
                                    <button type="button" class="btn btn-xs btn-light border text-danger remove-item-btn d-none">&times;</button>
                                </td>
                            </tr>
                        </tbody>
                        <tfoot class="table-light">
                            <tr>
                                <td colspan="4" class="text-end fw-semibold">Subtotal:</td>
                                <td class="text-end font-monospace fw-semibold" id="summarySubtotal">{{ active_currency_symbol() }}0.00</td>
                                <td></td>
                            </tr>
                            <tr id="summaryTaxRow">
                                <td colspan="4" class="text-end fw-semibold">Total Tax:</td>
                                <td class="text-end font-monospace fw-semibold" id="summaryTax">{{ active_currency_symbol() }}0.00</td>
                                <td></td>
                            </tr>
                            <tr>
                                <td colspan="4" class="text-end fw-bold fs-14">Grand Total:</td>
                                <td class="text-end font-monospace fw-bold fs-14 text-primary" id="summaryGrandTotal">{{ active_currency_symbol() }}0.00</td>
                                <td></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
                <div class="card-footer bg-white d-flex justify-content-end gap-2 py-3">
                    <x-ui.button :href="route('purchase.bills.index')" variant="light" class="border">Cancel</x-ui.button>
                    <button type="submit" class="btn btn-primary px-4">
                        <i class="feather-save me-1"></i>Post Purchase Invoice
                    </button>
                </div>
            </div>
        </form>
    </div>
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const SELF_BRANCHES = @json($selfCompanyBranches ?? []);
    const CURRENCY_SYM = @json(active_currency_symbol());

    const vendorSelect = document.getElementById('directVendorSelect');
    const icWrap = document.getElementById('interCompanyBranchWrap');
    const icSelect = document.getElementById('interCompanyBranchSelect');
    const warehouseSelect = document.getElementById('directWarehouseSelect');
    const taxTypeSelect = document.getElementById('directTaxType');
    const gstWrap = document.getElementById('directGstWrap');
    const itemsBody = document.getElementById('directBillItemsBody');
    let nextRowIdx = 1;

    function syncInterCompanyBranch() {
        const info = SELF_BRANCHES[String(vendorSelect.value)];
        if (info && Array.isArray(info.branches) && info.branches.length > 0) {
            icSelect.innerHTML = '<option value="">-- Select Seller Branch --</option>' +
                info.branches.map(b => `<option value="${b.id}">${b.name}${b.code ? ' (' + b.code + ')' : ''}</option>`).join('');
            icWrap.classList.remove('d-none');
            icSelect.required = true;
        } else {
            icWrap.classList.add('d-none');
            icSelect.required = false;
            icSelect.value = '';
        }
    }

    vendorSelect.addEventListener('change', syncInterCompanyBranch);
    if (window.jQuery) {
        window.jQuery(vendorSelect).on('select2:select select2:clear', syncInterCompanyBranch);
    }
    syncInterCompanyBranch();

    function syncItemWarehouses() {
        const whId = warehouseSelect.value;
        itemsBody.querySelectorAll('.item-warehouse').forEach(el => { el.value = whId; });
    }
    warehouseSelect.addEventListener('change', syncItemWarehouses);
    syncItemWarehouses();

    function recalculate() {
        const withTax = taxTypeSelect.value !== 'without_tax';
        gstWrap.classList.toggle('d-none', !withTax);
        document.getElementById('summaryTaxRow').classList.toggle('d-none', !withTax);
        document.querySelectorAll('#directBillItemsTable .tax-col').forEach(el => el.classList.toggle('d-none', !withTax));

        let sub = 0, taxTotal = 0;
        itemsBody.querySelectorAll('.bill-item-row').forEach(row => {
            const qty = parseFloat(row.querySelector('.item-qty')?.value || '0');
            const rate = parseFloat(row.querySelector('.item-rate')?.value || '0');
            const taxPct = withTax ? parseFloat(row.querySelector('.item-tax')?.value || '0') : 0;

            const lineSub = qty * rate;
            const lineTax = lineSub * (taxPct / 100);
            const lineTotal = lineSub + lineTax;

            sub += lineSub;
            taxTotal += lineTax;
            row.querySelector('.item-total').textContent = CURRENCY_SYM + lineTotal.toFixed(2);
        });

        document.getElementById('summarySubtotal').textContent = CURRENCY_SYM + sub.toFixed(2);
        document.getElementById('summaryTax').textContent = CURRENCY_SYM + taxTotal.toFixed(2);
        document.getElementById('summaryGrandTotal').textContent = CURRENCY_SYM + (sub + taxTotal).toFixed(2);
    }

    taxTypeSelect.addEventListener('change', recalculate);

    itemsBody.addEventListener('change', function (e) {
        if (e.target.classList.contains('item-product')) {
            const opt = e.target.selectedOptions[0];
            const row = e.target.closest('.bill-item-row');
            if (opt && row) {
                const cost = parseFloat(opt.dataset.cost || '0');
                const tax = parseFloat(opt.dataset.tax || '0');
                if (cost > 0) row.querySelector('.item-rate').value = cost;
                row.querySelector('.item-tax').value = tax;
                recalculate();
            }
        }
    });

    itemsBody.addEventListener('input', recalculate);

    itemsBody.addEventListener('click', function (e) {
        const btn = e.target.closest('.remove-item-btn');
        if (btn && itemsBody.querySelectorAll('.bill-item-row').length > 1) {
            btn.closest('.bill-item-row').remove();
            recalculate();
        }
    });

    document.getElementById('addPurchaseItemBtn').addEventListener('click', function () {
        const idx = nextRowIdx++;
        const clone = itemsBody.querySelector('.bill-item-row').cloneNode(true);
        clone.querySelectorAll('select, input').forEach(el => {
            if (el.name) el.name = el.name.replace(/items\[\d+\]/, `items[${idx}]`);
            if (el.tagName === 'SELECT') el.selectedIndex = 0;
            else if (el.classList.contains('item-warehouse')) el.value = warehouseSelect.value;
            else if (el.classList.contains('item-qty')) el.value = '';
            else el.value = '0';
        });
        clone.querySelector('.item-total').textContent = CURRENCY_SYM + '0.00';
        clone.querySelector('.remove-item-btn').classList.remove('d-none');
        itemsBody.appendChild(clone);
        recalculate();
    });

    recalculate();
});
</script>
@endpush
