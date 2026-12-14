@extends('layouts.duralux')

@section('title', __('purchase.bill') . " {$bill->bill_number} | SaaS ERP")
@section('page-title', __('purchase.vendor_bill_details'))
@section('breadcrumb')
    <a href="{{ route('purchase.bills.index') }}">{{ __('purchase.vendor_bills') }}</a> &gt; {{ $bill->bill_number }}
@endsection

@section('page-actions')
    <div class="d-flex gap-2 flex-wrap text-dark">
        <a href="{{ route('purchase.bills.index') }}" class="btn btn-light border fs-12">
            <i class="feather-arrow-left me-2"></i>{{ __('purchase.back_to_bills') }}
        </a>
        <a href="{{ route('purchase.bills.pdf', $bill->id) }}" class="btn btn-outline-secondary border fs-12 fw-semibold" target="_blank">
            <i class="feather-printer me-1.5"></i>PDF / Print
        </a>

        {{-- A bill held by 3-way match can't be paid or offset until released. --}}
        @if($bill->due_amount > 0 && !$bill->isOnHold())
            @php
                $availAdvAction = (float)($availableAdvance ?? 0);
            @endphp
            @if($availAdvAction > 0)
                <form action="{{ route('purchase.bills.apply-advance', $bill->id) }}" method="POST" class="d-inline">
                    @csrf
                    <button type="submit" class="btn btn-primary text-white fs-12 fw-bold shadow-sm me-1" style="background-color: #714B67; border-color: #714B67;">
                        <i class="feather-check-circle me-1.5"></i>Apply Vendor Advance Credit
                    </button>
                </form>
            @endif
            <a href="{{ route('purchase.payments.create', ['bill_id' => $bill->id]) }}" class="btn btn-success text-white fs-12 fw-bold shadow-sm">
                <i class="feather-credit-card me-2"></i>{{ __('purchase.register_vendor_payment') }}
            </a>
        @endif
    </div>
@endsection

@section('content')
    <div class="erp-single-panel bg-white p-4 shadow-sm rounded border-0 text-dark">
        <!-- Status Bar -->
        <div class="d-flex align-items-center justify-content-between flex-wrap gap-3 pb-3 mb-4 border-bottom">
            <div>
                <span class="fs-11 text-muted text-uppercase fw-bold d-block mb-1 letter-spacing-1">{{ __('purchase.vendor_bill') }}</span>
                <h4 class="fw-bold text-dark mb-1">{{ $bill->bill_number }}</h4>
                <span class="fs-13 text-muted">
                    {{ __('purchase.supplier_vendor') }}:&nbsp;<strong class="text-dark">{{ $bill->vendor?->name }}</strong>
                    @if($bill->goodsReceiptNote)
                        &nbsp;·&nbsp;GRN:&nbsp;<span class="fw-semibold text-dark font-monospace">{{ $bill->goodsReceiptNote->grn_number }}</span>
                    @endif
                </span>
            </div>

            <div class="d-flex align-items-center gap-2">
                @php
                    $statusText = match($bill->status) {
                        'Paid' => 'PAID',
                        'Partially Paid' => 'PARTIALLY PAID',
                        'Unpaid' => 'UNPAID',
                        'Posted' => 'POSTED',
                        'Cancelled' => 'CANCELLED',
                        'On Hold' => 'ON HOLD',
                        default => strtoupper($bill->status),
                    };
                    $badgeClass = match($bill->status) {
                        'Paid' => 'success',
                        'Partially Paid' => 'info',
                        'Unpaid' => 'danger',
                        'Posted', 'Draft' => 'warning',
                        'On Hold' => 'primary',
                        'Cancelled' => 'secondary',
                        default => 'secondary',
                    };
                @endphp
                @if($bill->is_inter_company)
                    @php
                        $icBadge = match($bill->inter_company_status) {
                            'synced' => 'info',
                            'pending_dispatch' => 'warning',
                            'company_not_found' => 'danger',
                            default => 'secondary',
                        };
                        $icLabel = match($bill->inter_company_status) {
                            'pending_dispatch' => 'PENDING DO IN SELLER',
                            'company_not_found' => 'COMPANY NOT FOUND',
                            default => 'INTER-COMPANY SYNCED',
                        };
                    @endphp
                    <span class="badge bg-soft-{{ $icBadge }} text-{{ $icBadge }} px-2.5 py-1.5 fs-11 fw-bold">
                        <i class="feather-repeat me-1"></i>{{ $icLabel }}
                    </span>
                @endif
                <span class="badge bg-soft-{{ $badgeClass }} text-{{ $badgeClass }} px-3 py-1.5 fs-13 fw-bold">
                    {{ $statusText }}
                </span>
            </div>
        </div>

        @if($bill->is_inter_company && ($bill->inter_company_warning || $bill->inter_company_linked_order_number))
            <div class="alert alert-{{ $bill->inter_company_status === 'pending_dispatch' ? 'warning' : ($bill->inter_company_status === 'company_not_found' ? 'danger' : 'info') }} border p-3 mb-4 rounded shadow-sm d-print-none">
                <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 fs-12">
                    <div>
                        <i class="feather-{{ $bill->inter_company_status === 'pending_dispatch' ? 'alert-triangle' : 'repeat' }} me-1.5"></i>
                        <strong>Inter-Company Invoice:</strong>
                        @if($bill->inter_company_linked_order_number)
                            Linked Sales Invoice <span class="font-monospace fw-bold">{{ $bill->inter_company_linked_order_number }}</span>
                            @if($bill->inter_company_target_company_name)
                                ({{ $bill->inter_company_target_company_name }})
                            @endif
                        @endif
                        @if($bill->inter_company_warning)
                            <div class="text-muted mt-1">{{ $bill->inter_company_warning }}</div>
                        @endif
                    </div>
                </div>
            </div>
        @endif

        @php
            $availAdv = (float)($availableAdvance ?? 0);
            $isFreightEligible = ($bill->freight_terms === 'to_pay' || $bill->freight_terms === 'to_be_billed');
            $isProRata = ($bill->tax_type === 'item_wise_tax' && $isFreightEligible && $bill->freight_tax_method === 'pro_rata' && $bill->freight_amount > 0);
        @endphp

        @if($availAdv > 0)
            <div class="alert alert-info border-info p-3 mb-4 rounded shadow-sm">
                <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                    <div>
                        <strong class="text-dark fs-13"><i class="feather-info text-info me-1.5"></i>Vendor Advance Credit Available:</strong>
                        <span class="text-success fw-bold font-monospace fs-14 ms-1">{{ format_currency($availAdv) }}</span>
                        <small class="text-muted d-block fs-11 mt-0.5">This supplier has available advance credit that can be applied to settle this bill.</small>
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        @if($bill->due_amount > 0)
                            <form action="{{ route('purchase.bills.apply-advance', $bill->id) }}" method="POST" class="d-inline">
                                @csrf
                                <button type="submit" class="btn btn-primary btn-sm fw-bold shadow-sm" style="background-color: #714B67; border-color: #714B67;">
                                    <i class="feather-check-circle me-1"></i>Apply Vendor Advance Credit
                                </button>
                            </form>
                        @endif
                        <span class="badge bg-primary text-white p-2 fs-12">{{ __('purchase.net_payable_from_bank') }}: {{ format_currency(max(0, $bill->due_amount - $availAdv)) }}</span>
                    </div>
                </div>
            </div>
        @endif

        @php
            $isServiceBill = $bill->items->every(fn($i) => empty($i->product_id) && empty($i->goods_receipt_note_item_id));
        @endphp

        <!-- Metadata Row -->
        <div class="row g-3 mb-4 fs-13 text-dark border-bottom pb-3">
            <div class="col-md-2">
                <span class="text-muted d-block fs-11 text-uppercase fw-bold">{{ __('purchase.vendor_invoice_no') }}</span>
                <strong class="font-monospace fs-14">{{ $bill->vendor_invoice_number ?: '—' }}</strong>
            </div>
            <div class="col-md-2">
                <span class="text-muted d-block fs-11 text-uppercase fw-bold">{{ __('purchase.bill_date') }}</span>
                <strong>{{ $bill->bill_date ? $bill->bill_date->format('d-M-Y') : '—' }}</strong>
            </div>

            @if($isServiceBill)
                <div class="col-md-2">
                    <span class="text-muted d-block fs-11 text-uppercase fw-bold">Service Type</span>
                    <strong class="text-primary fw-semibold">{{ $bill->items->first()?->description ?: 'Freight & Service Charge' }}</strong>
                </div>
                <div class="col-md-2">
                    <span class="text-muted d-block fs-11 text-uppercase fw-bold">GST Mechanism</span>
                    <strong class="text-capitalize">
                        @if($bill->gst_type === 'rcm')
                            <span class="badge bg-soft-warning text-warning border border-warning-subtle">RCM (Reverse Charge)</span>
                        @elseif($bill->gst_type === 'igst')
                            Inter-State (IGST)
                        @else
                            Intra-State (CGST+SGST)
                        @endif
                    </strong>
                </div>
                <div class="col-md-2">
                    <span class="text-muted d-block fs-11 text-uppercase fw-bold">Source Reference</span>
                    @if($bill->goodsReceiptNote)
                        <span class="fw-bold text-dark font-monospace">
                            <i class="feather-file-text me-1"></i>{{ $bill->goodsReceiptNote->grn_number }}
                        </span>
                    @else
                        <span class="text-muted fs-12">Direct Service Bill</span>
                    @endif
                </div>
            @else
                <div class="col-md-2">
                    <span class="text-muted d-block fs-11 text-uppercase fw-bold">Discount / Tax Options</span>
                    <strong class="text-capitalize d-block">{{ str_replace('_', ' ', $bill->discount_type ?: 'without_discount') }}</strong>
                    <small class="text-muted text-capitalize d-block">{{ str_replace('_', ' ', $bill->tax_type ?: 'order_wise_tax') }}</small>
                </div>
                <div class="col-md-2">
                    <span class="text-muted d-block fs-11 text-uppercase fw-bold">GST Type</span>
                    <strong class="text-capitalize">{{ $bill->gst_type === 'igst' ? 'Inter-State (IGST)' : 'Intra-State (CGST+SGST)' }}</strong>
                </div>
                <div class="col-md-2">
                    <span class="text-muted d-block fs-11 text-uppercase fw-bold">Freight Terms &amp; Method</span>
                    <strong class="text-capitalize d-block">{{ str_replace('_', ' ', $bill->freight_terms ?: 'To Pay') }}</strong>
                    @if($bill->freight_amount > 0)
                        <span class="text-primary fw-bold font-monospace d-inline-block">{{ format_currency($bill->freight_amount) }}</span>
                        <span class="badge bg-soft-primary text-primary fs-11 ms-1">
                            {{ $bill->freight_tax_method === 'pro_rata' ? 'Pro-Rata Apportionment' : ($bill->freight_tax_method === 'manual' ? 'Custom Tax Rate' : 'Highest GST Rate') }}
                        </span>
                    @endif
                </div>
            @endif

            <div class="col-md-2 text-md-end">
                <span class="text-muted d-block fs-11 text-uppercase fw-bold">{{ __('purchase.grand_total') }}</span>
                <strong class="fs-16 font-monospace text-primary">{{ format_currency($bill->grand_total) }}</strong>
            </div>
        </div>

        @php
            // Calculate total gross taxable value for Pro-Rata apportionment
            $grossTaxableValue = 0;
            foreach ($bill->items as $bItem) {
                $grossTaxableValue += ((float)$bItem->quantity * (float)$bItem->unit_rate);
            }
            $hasProRataFreight = (float)$bill->freight_amount > 0 && ($bill->freight_allocation_method ?? 'by_amount') !== 'none';
            $isProRata = $hasProRataFreight && in_array($bill->freight_terms, ['to_be_billed', 'prepaid']);
            if ($bill->discount_amount > 0 && $bill->discount_type === 'order_wise') {
                $grossTaxableValue = max(0.01, $grossTaxableValue - (float)$bill->discount_amount);
            }
            $isServiceBill = $bill->items->every(fn($i) => empty($i->product_id) && empty($i->goods_receipt_note_item_id));
        @endphp

        <!-- Billed Items Table -->
        <h6 class="fw-bold text-dark mb-2">{{ $isServiceBill ? 'Billed Services & Charges' : __('purchase.billed_items') }}</h6>
        <div class="table-responsive rounded border mb-4">
            <table class="table table-bordered table-sm align-middle fs-13 text-dark mb-0">
                <thead class="table-light fs-11 text-uppercase text-muted fw-semibold">
                    <tr>
                        <th class="ps-3" style="width: 5%;">#</th>
                        <th style="width: 32%;">{{ $isServiceBill ? 'Item / Service Description' : __('purchase.product') }}</th>
                        <th class="text-center" style="width: 10%;">{{ $isServiceBill ? 'Qty / Job' : __('purchase.billed_qty') }}</th>
                        <th class="text-end" style="width: 12%;">{{ $isServiceBill ? 'Service Rate' : __('purchase.unit_rate') }}</th>
                        <th class="text-end" style="width: 12%;">Amount ({{ active_currency_symbol() }})</th>

                        @if($isProRata)
                            <th class="text-end text-primary" style="width: 12%;">Freight Share ({{ active_currency_symbol() }})</th>
                        @endif

                        <th class="text-center" style="width: 9%;">Tax Rate</th>
                        <th class="text-end" style="width: 11%;">Tax Amount</th>
                        <th class="text-end pe-3" style="width: 13%;">{{ __('purchase.total_amount') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($bill->items as $idx => $item)
                        @php
                            $qty = (float)$item->quantity;
                            $rate = (float)$item->unit_rate;
                            $lineSub = $qty * $rate;

                            $itemFreightShare = 0;
                            if ($isProRata && $grossTaxableValue > 0) {
                                $ratio = $lineSub / $grossTaxableValue;
                                $itemFreightShare = (float)$bill->freight_amount * $ratio;
                            }

                            $lineTaxableBase = $lineSub + $itemFreightShare;
                            $taxRate = (float)($item->tax_percentage ?? 0);
                            $lineTax = $lineTaxableBase * ($taxRate / 100);
                            $lineTotal = (float)$item->total_amount;
                            if ($lineTotal <= 0 || ($isProRata && $lineTotal <= $lineSub)) {
                                $lineTotal = round($lineTaxableBase + $lineTax, 2);
                            }
                        @endphp
                        <tr>
                            <td class="ps-3 text-muted fw-semibold">{{ $idx + 1 }}</td>
                            <td style="max-width: 340px; white-space: normal; word-break: break-word;">
                                @if($item->product)
                                    <strong class="text-dark">{{ $item->product->name }}</strong>
                                    @if($item->product->sku)
                                        <small class="text-muted d-block">{{ __('purchase.sku') }}: {{ $item->product->sku }}</small>
                                    @endif
                                @elseif(!empty($item->description))
                                    <strong class="text-dark d-block text-wrap" style="word-break: break-word;">{{ $item->description }}</strong>
                                @elseif($item->grnItem?->product)
                                    <strong class="text-dark">{{ $item->grnItem->product->name }}</strong>
                                    @if($item->grnItem->product->sku)
                                        <small class="text-muted d-block">{{ __('purchase.sku') }}: {{ $item->grnItem->product->sku }}</small>
                                    @endif
                                @else
                                    @php
                                        $displayServiceTitle = 'Freight & Logistics Service Charge';
                                        if ($bill->dispatchOrder) {
                                            $displayServiceTitle = "Freight Service — Dispatch #{$bill->dispatchOrder->dispatch_number}";
                                        } elseif ($bill->goodsReceiptNote) {
                                            $displayServiceTitle = "Inbound Freight Service — GRN #{$bill->goodsReceiptNote->grn_number}";
                                        }
                                    @endphp
                                    <strong class="text-dark d-block mb-1">{{ $displayServiceTitle }}</strong>
                                    <small class="text-muted d-block text-wrap fs-11" style="max-width: 320px; word-break: break-word; white-space: normal;">
                                        {{ $bill->notes ?: 'Freight & Logistics Service Charge' }}
                                    </small>
                                @endif
                            </td>
                            <td class="text-center font-monospace">{{ $isServiceBill ? '1 (Job)' : $qty }}</td>
                            <td class="text-end font-monospace">{{ format_currency($rate) }}</td>
                            <td class="text-end font-monospace">{{ format_currency($lineSub) }}</td>

                            @if($isProRata)
                                <td class="text-end font-monospace text-primary fw-semibold">+{{ format_currency($itemFreightShare) }}</td>
                            @endif

                            <td class="text-center font-monospace">{{ $taxRate }}%</td>
                            <td class="text-end font-monospace text-muted">{{ format_currency($lineTax) }}</td>
                            <td class="text-end pe-3 font-monospace fw-bold text-dark">{{ format_currency($lineTotal) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <!-- Financial Summary Breakdown Card (Matching Absolute ERP Standards) -->
        <div class="row mb-4">
            <div class="col-md-6 offset-md-6">
                <div class="border rounded p-3 bg-light-50 fs-13 text-dark">
                    <div class="d-flex justify-content-between mb-2">
                        <span class="text-muted">{{ __('purchase.subtotal') }}:</span>
                        <strong class="font-monospace">{{ format_currency($bill->subtotal) }}</strong>
                    </div>

                    @if($bill->discount_amount > 0)
                        <div class="d-flex justify-content-between mb-2 text-danger">
                            <span>{{ __('purchase.discount') }}:</span>
                            <strong class="font-monospace">-{{ format_currency($bill->discount_amount) }}</strong>
                        </div>
                        <div class="d-flex justify-content-between mb-2 border-top pt-1">
                            <span class="text-muted">Items Taxable Value:</span>
                            <strong class="font-monospace">{{ format_currency(max(0, $bill->subtotal - $bill->discount_amount)) }}</strong>
                        </div>
                    @endif

                    @if($bill->freight_amount > 0 && !$isProRata && $bill->tax_type !== 'order_wise_tax')
                        <div class="d-flex justify-content-between mb-2 text-primary">
                            <span>Add: Freight Charges:</span>
                            <strong class="font-monospace">+{{ format_currency($bill->freight_amount) }}</strong>
                        </div>
                    @elseif($bill->freight_amount > 0 && $isProRata)
                        <div class="d-flex justify-content-between mb-2 text-primary">
                            <span>Freight Charges (Apportioned Pro-Rata to Items):</span>
                            <strong class="font-monospace">+{{ format_currency($bill->freight_amount) }}</strong>
                        </div>
                    @elseif($bill->freight_amount > 0 && $bill->tax_type === 'order_wise_tax')
                        <div class="d-flex justify-content-between mb-2 text-primary">
                            <span>Add: Freight Charges:</span>
                            <strong class="font-monospace">+{{ format_currency($bill->freight_amount) }}</strong>
                        </div>
                        <div class="d-flex justify-content-between mb-2 border-top pt-1 fw-bold">
                            <span>Total Taxable Base (Items + Freight):</span>
                            <strong class="font-monospace">{{ format_currency(max(0, $bill->subtotal - $bill->discount_amount) + $bill->freight_amount) }}</strong>
                        </div>
                    @endif

                    <hr class="my-2">

                    @php
                        $displayCgst = $bill->cgst_amount > 0 ? (float)$bill->cgst_amount : ($bill->gst_type !== 'igst' ? round((float)$bill->tax_amount / 2, 2) : 0);
                        $displaySgst = $bill->sgst_amount > 0 ? (float)$bill->sgst_amount : ($bill->gst_type !== 'igst' ? round((float)$bill->tax_amount / 2, 2) : 0);
                        $displayIgst = $bill->igst_amount > 0 ? (float)$bill->igst_amount : ($bill->gst_type === 'igst' ? round((float)$bill->tax_amount, 2) : 0);
                    @endphp

                    @if($bill->gst_type === 'igst')
                        <div class="d-flex justify-content-between mb-2 text-muted">
                            <span>IGST (Integrated Tax):</span>
                            <strong class="font-monospace">+{{ format_currency($displayIgst) }}</strong>
                        </div>
                    @else
                        <div class="d-flex justify-content-between mb-2 text-muted">
                            <span>CGST (Central Tax):</span>
                            <strong class="font-monospace">+{{ format_currency($displayCgst) }}</strong>
                        </div>
                        <div class="d-flex justify-content-between mb-2 text-muted">
                            <span>SGST (State Tax):</span>
                            <strong class="font-monospace">+{{ format_currency($displaySgst) }}</strong>
                        </div>
                    @endif

                    <hr class="my-2">

                    <div class="d-flex justify-content-between fw-bold fs-15 text-primary">
                        <span>{{ __('purchase.grand_total') }}:</span>
                        <strong class="font-monospace">{{ format_currency($bill->grand_total) }}</strong>
                    </div>

                    @if((float) $bill->tds_amount > 0)
                        <div class="d-flex justify-content-between text-muted mt-2">
                            <span>Less: TDS {{ $bill->tdsSection?->code }} @ {{ rtrim(rtrim(number_format((float) $bill->tds_rate, 3), '0'), '.') }}% on {{ format_currency((float) $bill->tds_base_amount + (float) $bill->tds_catchup_base) }}:</span>
                            <strong class="font-monospace">-{{ format_currency($bill->tds_amount) }}</strong>
                        </div>
                    @elseif($bill->tds_section_id && $bill->tds_reason === 'below_threshold')
                        <div class="small text-muted mt-2">TDS {{ $bill->tdsSection?->code }}: below the threshold, nothing deducted.</div>
                    @endif

                    @if($bill->returnsTotal() > 0)
                        <div class="d-flex justify-content-between text-warning mt-2">
                            <span>Less: Debit Notes / Returns:</span>
                            <strong class="font-monospace">-{{ format_currency($bill->returnsTotal()) }}</strong>
                        </div>
                    @endif

                    @if((float) $bill->tds_amount > 0 || $bill->returnsTotal() > 0)
                        <div class="d-flex justify-content-between fw-bold text-dark mt-2 pt-2 border-top">
                            <span>Net Payable to Vendor:</span>
                            <strong class="font-monospace">{{ format_currency($bill->netPayable()) }}</strong>
                        </div>
                    @endif
                </div>
            </div>
        </div>

        @php
            $returnsTotal = (float) $bill->purchaseReturns->where('status', 'Completed')->sum('total_refund_amount');
        @endphp
        <!-- Payment Breakdown Cards -->
        <div class="row g-3 mb-4">
            <div class="{{ $returnsTotal > 0 ? 'col-md-3' : 'col-md-4' }}">
                <div class="p-3 border rounded bg-light-50">
                    <span class="fs-11 text-uppercase text-muted fw-bold d-block mb-1">{{ __('purchase.grand_total') }}</span>
                    <h4 class="fw-bold text-dark mb-0">{{ format_currency($bill->grand_total) }}</h4>
                </div>
            </div>
            @if($returnsTotal > 0)
                <div class="col-md-3">
                    <div class="p-3 border rounded bg-light-50 border-warning-subtle">
                        <span class="fs-11 text-uppercase text-warning fw-bold d-block mb-1">
                            <i class="feather-corner-up-left me-1"></i>Debit Notes / Returns
                        </span>
                        <h4 class="fw-bold text-warning mb-0">-{{ format_currency($returnsTotal) }}</h4>
                    </div>
                </div>
            @endif
            <div class="{{ $returnsTotal > 0 ? 'col-md-3' : 'col-md-4' }}">
                <div class="p-3 border rounded bg-light-50">
                    <span class="fs-11 text-uppercase text-success fw-bold d-block mb-1">{{ __('purchase.paid_settled_amount') }}</span>
                    <h4 class="fw-bold text-success mb-0">{{ format_currency($bill->paid_amount) }}</h4>
                </div>
            </div>
            <div class="{{ $returnsTotal > 0 ? 'col-md-3' : 'col-md-4' }}">
                <div class="p-3 border rounded bg-light-50">
                    <span class="fs-11 text-uppercase text-danger fw-bold d-block mb-1">{{ __('purchase.net_balance_due') }}</span>
                    <h4 class="fw-bold text-danger mb-0">{{ format_currency($bill->due_amount) }}</h4>
                </div>
            </div>
        </div>

        <!-- Allocated Payments History -->
        <div class="d-flex justify-content-between align-items-center mb-2">
            <h6 class="fw-bold text-dark mb-0">{{ __('purchase.allocated_payments_ledger') }}</h6>
            @if($bill->due_amount > 0)
                <a href="{{ route('purchase.payments.create', ['bill_id' => $bill->id]) }}" class="btn btn-sm btn-success text-white fw-bold py-1 px-3 fs-12">
                    <i class="feather-plus me-1"></i>{{ __('purchase.register_payment') }}
                </a>
            @endif
        </div>

        @if($bill->allocations->count() > 0)
            <div class="table-responsive rounded border mb-4">
                <table class="table table-bordered table-sm align-middle fs-13 text-dark mb-0">
                    <thead class="table-light fs-11 text-uppercase text-muted fw-semibold">
                        <tr>
                            <th class="ps-3">{{ __('purchase.payment_number') }}</th>
                            <th>{{ __('purchase.date') }}</th>
                            <th>{{ __('purchase.payment_method') }}</th>
                            <th>{{ __('purchase.reference_utr_no') }}</th>
                            <th class="text-end pe-3">{{ __('purchase.allocated_amount') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($bill->allocations as $alloc)
                            <tr>
                                <td class="ps-3 fw-bold text-primary">{{ $alloc->payment?->payment_number }}</td>
                                <td>{{ $alloc->payment?->payment_date ? $alloc->payment->payment_date->format('d-M-Y') : '—' }}</td>
                                <td><span class="badge bg-soft-info text-info fs-11 fw-semibold">{{ $alloc->payment?->payment_method }}</span></td>
                                <td class="font-monospace">{{ $alloc->payment?->reference_number ?: 'N/A' }}</td>
                                <td class="text-end pe-3 font-monospace fw-bold text-success">{{ format_currency($alloc->allocated_amount) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <div class="text-center py-3 text-muted fs-12 border rounded mb-4">
                <i class="feather-info me-1"></i>{{ __('purchase.no_payments_registered_yet') }}
            </div>
        @endif

        @if($bill->purchaseReturns->count() > 0)
            <!-- Debit Notes & Purchase Returns Applied -->
            <div class="d-flex justify-content-between align-items-center mb-2">
                <h6 class="fw-bold text-dark mb-0">
                    <i class="feather-corner-up-left text-warning me-1"></i>{{ __('purchase.purchase_returns') }} & Debit Notes Applied
                </h6>
            </div>
            <div class="table-responsive rounded border mb-4">
                <table class="table table-bordered table-sm align-middle fs-13 text-dark mb-0">
                    <thead class="table-light fs-11 text-uppercase text-muted fw-semibold">
                        <tr>
                            <th class="ps-3">{{ __('purchase.return_number') }}</th>
                            <th>{{ __('purchase.date') }}</th>
                            <th>{{ __('purchase.status') }}</th>
                            <th>{{ __('purchase.reason') }}</th>
                            <th class="text-end pe-3">Adjusted / Refund Amount</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($bill->purchaseReturns as $ret)
                            <tr>
                                <td class="ps-3 fw-bold">
                                    <a href="{{ route('purchase.returns.show', $ret->id) }}" class="text-primary text-decoration-none">
                                        <i class="feather-file-text me-1"></i>{{ $ret->return_number }}
                                    </a>
                                </td>
                                <td>{{ $ret->return_date ? \Carbon\Carbon::parse($ret->return_date)->format('d-M-Y') : '—' }}</td>
                                <td>
                                    <span class="badge {{ $ret->status === 'Completed' ? 'bg-success' : 'bg-warning text-dark' }} fs-11 fw-semibold">
                                        {{ $ret->status }}
                                    </span>
                                </td>
                                <td class="text-muted">{{ $ret->reason ?: 'Goods Return / Quality Rejection' }}</td>
                                <td class="text-end pe-3 font-monospace fw-bold text-warning">-{{ format_currency($ret->total_refund_amount) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <!-- Freight & Stock Valuation Revaluation Notes (Positioned at Bottom of Bill) -->
        @if($bill->freight_terms === 'to_pay')
            <div class="alert alert-warning border-warning p-3 mb-4 rounded shadow-sm">
                <div class="d-flex align-items-center gap-2">
                    <i class="feather-info text-warning fs-18"></i>
                    <div>
                        <strong class="text-dark fs-13">{{ __('purchase.freight_terms') }}: {{ __('purchase.freight_to_pay') }}</strong>
                        <p class="mb-0 fs-12 text-muted">Freight charges were <strong>not</strong> added to this Material Vendor Invoice. Pay 3rd party Transporter via <strong>Landed Cost Voucher</strong> to update item stock valuation.</p>
                    </div>
                </div>
            </div>
        @endif

        @if(!empty($bill->landed_cost_revaluation_data) && !empty($bill->landed_cost_revaluation_data['revaluation_items']))
            <div class="alert alert-info border-info p-3 mb-4 rounded shadow-sm">
                <div class="d-flex align-items-start gap-2">
                    <i class="feather-info text-info fs-18 mt-0.5"></i>
                    <div class="w-100">
                        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
                            <strong class="text-dark fs-13"><i class="feather-box text-primary me-1"></i>Stock Valuation Note: Landed Cost Updated for Received Items</strong>
                            <span class="badge bg-primary text-white font-monospace fs-11 px-2.5 py-1">
                                Allocation: {{ ($bill->landed_cost_revaluation_data['allocation_method'] ?? '') === 'by_quantity' ? 'Equal Allocation per Unit Qty' : 'Proportional to Item Value (By Amount)' }}
                            </span>
                        </div>
                        <p class="mb-2 fs-12 text-muted">Base freight of <strong>{{ format_currency($bill->landed_cost_revaluation_data['total_base_freight'] ?? $bill->freight_amount) }}</strong> was allocated to GRN received items. Effective Landed Stock Rate updated in Stock Ledger:</p>
                        <div class="table-responsive">
                            <table class="table table-sm table-bordered bg-white fs-12 mb-0 shadow-xs rounded">
                                <thead class="bg-light">
                                    <tr>
                                        <th>Product Item</th>
                                        <th class="text-center">SKU</th>
                                        <th class="text-center">Qty</th>
                                        <th class="text-end">Base PO Cost</th>
                                        <th class="text-end">Allocated Freight</th>
                                        <th class="text-end">Freight / Unit</th>
                                        <th class="text-end text-primary">Effective Landed Cost / Unit</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($bill->landed_cost_revaluation_data['revaluation_items'] as $revItem)
                                        <tr>
                                            <td><strong class="text-dark">{{ $revItem['product_name'] }}</strong></td>
                                            <td class="text-center"><span class="font-monospace text-muted">{{ $revItem['sku'] }}</span></td>
                                            <td class="text-center">{{ $revItem['quantity'] }}</td>
                                            <td class="text-end font-monospace">{{ format_currency($revItem['base_unit_cost']) }}</td>
                                            <td class="text-end font-monospace text-success">+{{ format_currency($revItem['freight_share']) }}</td>
                                            <td class="text-end font-monospace text-success">+{{ format_currency($revItem['freight_per_unit']) }}</td>
                                            <td class="text-end font-monospace fw-bold text-primary">{{ format_currency($revItem['new_landed_cost']) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        @endif

    </div>

@endsection
