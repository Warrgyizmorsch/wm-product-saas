<?php

namespace App\Domains\Sales\Services;

use App\Domains\Accounting\Services\JournalService;
use App\Domains\Platform\Models\PaymentTerm;
use App\Domains\Sales\Events\InvoicePosted;
use App\Domains\Sales\Models\DispatchOrder;
use App\Domains\Sales\Models\Invoice;
use App\Domains\Sales\Models\PaymentAllocation;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * One invoice per vehicle (VCI PDF 8.1: "one e-invoice per vehicle, 21 invoices"). Called when a dispatch ships:
 * the invoice is for exactly the quantity that left, priced from the sales order line, posted at once (Dr Receivable / Cr Sales / Cr output GST),
 * the sales-order advance is applied the same way the Invoice screen does it, and the sandbox e-invoice (IRN) and e-way bill are issued.
 * Failing to post the invoice is an error, not a silent skip: the caller's transaction rolls the shipment back.
 */
class DispatchInvoicingService
{
    public function __construct(
        private readonly SalesInvoiceCreationService $creator,
        private readonly EInvoiceService $einvoice,
        private readonly EWayBillService $eway,
        private readonly JournalService $journals,
    ) {}

    public function invoiceDispatch(DispatchOrder $dispatch): Invoice
    {
        if ($dispatch->invoice_id) {
            return Invoice::withoutGlobalScopes()->findOrFail($dispatch->invoice_id);
        }

        $dispatch->loadMissing('items.product', 'salesOrder.items');
        $order = $dispatch->salesOrder;
        if (!$order) {
            throw new InvalidArgumentException("Dispatch {$dispatch->dispatch_number} has no sales order, so it cannot be invoiced.");
        }

        $lines = [];
        foreach ($dispatch->items as $item) {
            $soItem = $order->items->firstWhere('id', $item->sales_order_item_id) ?? $order->items->firstWhere('product_id', $item->product_id);
            if (!$soItem) {
                throw new InvalidArgumentException("Dispatch {$dispatch->dispatch_number}: no sales order line for {$item->product?->name}.");
            }
            $lines[] = [
                'product_id' => $item->product_id,
                'sales_order_item_id' => $soItem->id,
                'warehouse_id' => $item->warehouse_id,
                'item_name' => $soItem->item_name ?: $item->product?->name,
                'quantity' => (float) ($item->quantity_dispatched ?? $item->quantity_ordered),
                'unit_price' => convert_from_base((float) $soItem->unit_price),
                'tax_rate' => (float) $soItem->tax_rate,
            ];
        }

        $invoiceDate = Carbon::parse($dispatch->dispatch_date);
        $invoice = DB::transaction(function () use ($dispatch, $order, $lines, $invoiceDate) {
            $invoice = $this->creator->createDraftInvoice([
                'tenant_id' => $dispatch->tenant_id,
                'company_id' => $dispatch->company_id ?? $order->company_id,
                'branch_id' => $dispatch->branch_id ?? $order->branch_id,
                'customer_id' => $order->customer_id,
                'sales_order_id' => $order->id,
                'invoice_date' => $invoiceDate->toDateString(),
                'due_date' => $invoiceDate->copy()->addDays($this->dueDays($order->payment_terms, (int) $dispatch->tenant_id))->toDateString(),
                'payment_terms' => $order->payment_terms,
                'notes' => "Dispatch {$dispatch->dispatch_number}, vehicle {$dispatch->vehicle_number}.",
                'gst_type' => $order->gst_type ?: null, // the sales order already carries intra-state (CGST+SGST) or inter-state (IGST)
                'tax_mode' => $order->tax_mode ?: 'exclusive',
                'items' => $lines,
            ]);

            // The goods have left: the invoice is posted, not left as a draft
            $invoice->status = 'Posted';
            $invoice->save();

            foreach ($lines as $line) {
                $order->items->firstWhere('id', $line['sales_order_item_id'])?->increment('invoiced_qty', $line['quantity']);
            }
            $this->applyAdvances($invoice, $order->id);

            $dispatch->update(['invoice_id' => $invoice->id]);

            return $invoice;
        });

        // Journal: Dr Receivable / Cr Sales / Cr output GST, then the advance adjustment (the listener does both)
        event(new InvoicePosted($invoice));
        if ($this->journals->activePosting((int) $invoice->tenant_id, 'Invoice', $invoice->id) === null) {
            throw new InvalidArgumentException("Invoice {$invoice->invoice_number} could not be posted to the ledger. See Accounting > posting failures for the reason.");
        }

        $this->issueGovernmentDocuments($invoice->refresh(), $dispatch);

        return $invoice->refresh();
    }

    /** Sales-order advances (payment allocations with no invoice yet) are applied oldest first, exactly as the Invoice screen does. */
    private function applyAdvances(Invoice $invoice, int $salesOrderId): void
    {
        $open = PaymentAllocation::where('sales_order_id', $salesOrderId)->whereNull('invoice_id')->where('allocated_amount', '>', 0)->orderBy('id')->get();
        $remaining = (float) $invoice->balance_due;

        foreach ($open as $allocation) {
            if ($remaining <= 0.009) {
                break;
            }
            $have = (float) $allocation->allocated_amount;
            $apply = round(min($have, $remaining), 2);

            if ($apply < $have - 0.009) {
                PaymentAllocation::create([
                    'tenant_id' => $allocation->tenant_id, 'company_id' => $allocation->company_id, 'branch_id' => $allocation->branch_id,
                    'customer_payment_id' => $allocation->customer_payment_id, 'sales_order_id' => $allocation->sales_order_id,
                    'invoice_id' => null, 'allocated_amount' => round($have - $apply, 2),
                ]);
            }
            $allocation->update(['invoice_id' => $invoice->id, 'allocated_amount' => $apply]);

            $invoice->amount_paid = round((float) $invoice->amount_paid + $apply, 2);
            $remaining = max(0.0, round($remaining - $apply, 2));
        }

        $invoice->balance_due = max(0, round((float) $invoice->total_amount - (float) $invoice->amount_paid, 2));
        $invoice->status = $invoice->balance_due <= 0.009 ? 'Paid' : ((float) $invoice->amount_paid > 0 ? 'Partially Paid' : 'Posted');
        $invoice->save();
    }

    /** Sandbox IRN and e-way bill. A failure leaves the invoice posted and shows on it (e-invoice status Failed), it does not undo the shipment. */
    private function issueGovernmentDocuments(Invoice $invoice, DispatchOrder $dispatch): void
    {
        try {
            $this->einvoice->generateSandbox($invoice);
        } catch (\Throwable $e) {
            Log::error("Sandbox e-invoice failed for {$invoice->invoice_number}: " . $e->getMessage());
        }
        $invoice->refresh();
        if ($invoice->einvoice_status !== 'Generated') {
            $invoice->update(['einvoice_status' => 'Failed', 'einvoice_error' => 'The sandbox e-invoice could not be generated. See the application log.']);
        }

        try {
            $this->eway->generateSandbox($invoice, [
                'vehicle_no' => $dispatch->vehicle_number,
                'transport_doc_no' => $dispatch->dispatch_number,
                'transport_doc_date' => Carbon::parse($dispatch->dispatch_date)->toDateString(),
            ]);
        } catch (\Throwable $e) {
            Log::error("Sandbox e-way bill failed for {$invoice->invoice_number}: " . $e->getMessage());
        }
        $invoice->refresh();
        if ($invoice->eway_bill_status !== 'Generated') {
            $invoice->update(['eway_bill_status' => 'Failed', 'eway_bill_error' => 'The sandbox e-way bill could not be generated. See the application log.']);
        }
        if ($invoice->eway_bill_no) {
            $dispatch->update(['eway_bill_number' => $invoice->eway_bill_no, 'eway_bill_date' => Carbon::parse($dispatch->dispatch_date)->toDateString()]);
        }
    }

    /** Days from the payment terms master by name ("Net 30 Days" = 30); the invoice is due on delivery when the terms are not found. */
    private function dueDays(?string $terms, int $tenantId): int
    {
        if (!$terms) {
            return 0;
        }

        return (int) (PaymentTerm::where('tenant_id', $tenantId)->where('name', $terms)->value('due_days') ?? 0);
    }
}
