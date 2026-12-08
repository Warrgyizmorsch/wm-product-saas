<?php

namespace App\Domains\Purchase\Services;

use App\Domains\Purchase\Models\VendorBill;
use App\Domains\Purchase\Models\VendorBillItem;
use App\Domains\Purchase\Models\GoodsReceiptNote;
use App\Domains\Purchase\Models\PurchaseOrder;
use App\Domains\Purchase\Models\VendorPayment;
use App\Domains\Purchase\Models\VendorPaymentAllocation;
use App\Domains\Purchase\Models\PurchaseAdvancePayment;
use App\Domains\Purchase\Repositories\VendorBillRepository;
use App\Domains\Accounting\Services\JournalService;
use App\Domains\Accounting\Repositories\ChartOfAccountRepositoryInterface;
use App\Domains\Accounting\Models\Journal;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\ProductWarehouseStock;
use App\Domains\Inventory\Models\StockTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class VendorBillService
{
    public function __construct(
        protected VendorBillRepository $billRepo,
        protected JournalService $journalService,
        protected ChartOfAccountRepositoryInterface $accountRepo,
        protected ThreeWayMatchService $matcher,
    ) {}

    public function storeBill(array $validated, int $tenantId): VendorBill
    {
        app(\App\Domains\Accounting\Services\FiscalPeriodService::class)
            ->assertOpenPeriodForDate(\Carbon\Carbon::parse($validated['bill_date']));

        // The screen's permission is checked by the controller; the PO row is read without the "own rows only" scope, otherwise a bill
        // maker who did not create the PO would lose the PO link and its GST / freight terms.
        $po = !empty($validated['purchase_order_id']) ? PurchaseOrder::withoutRbacScope()->find($validated['purchase_order_id']) : null;
        $grn = !empty($validated['goods_receipt_note_id']) ? GoodsReceiptNote::find($validated['goods_receipt_note_id']) : null;

        $vendorId = $validated['vendor_id'] ?? $po?->vendor_id ?? $grn?->vendor_id;

        return DB::transaction(function () use ($validated, $po, $grn, $vendorId, $tenantId) {
            if ($grn) {
                // Lock the GRN so concurrent bills for it run one at a time, then refuse a second live bill for the same vendor
                // (a to-pay freight bill from a different vendor is still allowed).
                $grn = GoodsReceiptNote::lockForUpdate()->find($grn->id);
                $alreadyBilled = VendorBill::where('goods_receipt_note_id', $grn->id)
                    ->where('vendor_id', $vendorId)
                    ->where('status', '!=', 'Cancelled')
                    ->exists();
                if ($alreadyBilled) {
                    throw new \DomainException("A vendor bill already exists for GRN {$grn->grn_number}.");
                }

                // A bill made from the PO before receipt covers the whole order (tracker 20): no second bill for its later GRNs
                $covering = $this->coveringPoBill($grn, (int) $vendorId);
                if ($covering) {
                    throw new \DomainException("GRN {$grn->grn_number} is already covered by bill {$covering->bill_number}, made from the purchase order.");
                }
            }

            $billNumber = $this->billRepo->getNextBillNumber($tenantId);

            $discountType = $validated['discount_type'] ?? $po?->discount_type ?? 'without_discount';
            
            $hasItemTax = false;
            if (!empty($validated['items'])) {
                foreach ($validated['items'] as $it) {
                    if ((float)($it['tax_rate'] ?? $it['tax_percentage'] ?? 0) > 0) {
                        $hasItemTax = true;
                        break;
                    }
                }
            }
            $taxType = $validated['tax_type'] ?? $po?->tax_type ?? ($hasItemTax ? 'item_wise_tax' : 'order_wise_tax');
            $gstType = $validated['gst_type'] ?? $po?->gst_type ?? 'cgst_sgst';
            $freightTerms = $validated['freight_terms'] ?? $po?->freight_terms ?? 'to_pay';
            $freightAllocationMethod = $validated['freight_allocation_method'] ?? 'by_amount';

            // Freight Terms Logic: "to_pay" means Freight is paid to 3rd party Transporter via Landed Cost Voucher.
            // Therefore, Freight Amount MUST NOT be billed on Material Vendor Bill!
            $isFreightBilledOnInvoice = in_array($freightTerms, ['to_be_billed', 'prepaid']);
            $rawFreight = $validated['freight_amount'] ?? null;
            $freightAmount = $isFreightBilledOnInvoice ? ($rawFreight !== null ? convert_to_base((float)$rawFreight) : (float)($po?->freight_amount ?? 0)) : 0.0;

            // Inherit order tax percent from PO if not explicitly provided
            $poOrderTaxPercent = 0.0;
            if ($po && $po->tax_type === 'order_wise_tax') {
                $poTaxable = max(0, (float)$po->subtotal - (float)$po->discount_amount);
                $poTax = (float)$po->tax_amount ?: ((float)$po->cgst_amount + (float)$po->sgst_amount + (float)$po->igst_amount);
                if ($poTaxable > 0 && $poTax > 0) {
                    $poOrderTaxPercent = round(($poTax / $poTaxable) * 100, 2);
                }
            }

            $orderTaxPercent = isset($validated['order_tax_percent'])
                ? (float)$validated['order_tax_percent']
                : (isset($validated['tax_rate']) ? (float)$validated['tax_rate'] : $poOrderTaxPercent);

            $freightTaxPercent = $isFreightBilledOnInvoice ? (float)($validated['freight_tax_percent'] ?? $orderTaxPercent) : 0.0;

            $subtotal = 0;
            $sumItemDiscounts = 0;
            $sumItemTaxes = 0;

            $itemsData = [];

            foreach ($validated['items'] as $item) {
                $qty = (float)$item['quantity'];
                $price = convert_to_base((float)($item['unit_price'] ?? $item['unit_rate'] ?? 0));
                $discPct = (float)($item['discount_percent'] ?? 0);
                $taxRate = (float)($item['tax_rate'] ?? $item['tax_percentage'] ?? 0);

                $lineSubtotal = $qty * $price;
                $lineDisc = ($discountType === 'item_wise') ? ($lineSubtotal * ($discPct / 100)) : 0;
                $lineNetSubtotal = max(0, $lineSubtotal - $lineDisc);

                $lineTax = ($taxType === 'item_wise_tax') ? ($lineNetSubtotal * ($taxRate / 100)) : 0;

                $subtotal += $lineSubtotal;
                $sumItemDiscounts += $lineDisc;
                $sumItemTaxes += $lineTax;

                $itemsData[] = [
                    'item'            => $item,
                    'qty'             => $qty,
                    'price'           => $price,
                    'disc_pct'        => $discPct,
                    'disc_amt'        => $lineDisc,
                    'tax_rate'        => $taxRate,
                    'line_subtotal'   => $lineSubtotal,
                    'line_tax'        => $lineTax,
                    'line_total'      => $lineNetSubtotal + $lineTax,
                ];
            }

            if ($discountType === 'order_wise') {
                $discountAmount = convert_to_base((float)($validated['discount_amount'] ?? 0));
            } elseif ($discountType === 'item_wise') {
                $discountAmount = $sumItemDiscounts;
            } else {
                $discountAmount = 0;
            }

            $grossBeforeTax = max(0, $subtotal - $discountAmount);
            $totalQtySum = array_sum(array_column($itemsData, 'qty'));

            $freightTaxMethod = $validated['freight_tax_method'] ?? 'highest_rate';

            if ($taxType === 'without_tax' || !$isFreightBilledOnInvoice || $freightAmount <= 0) {
                $itemsTaxAmount = 0;
                $freightTaxAmount = 0;
                if ($taxType === 'order_wise_tax') {
                    $itemsTaxAmount = $grossBeforeTax * ($orderTaxPercent / 100);
                } elseif ($taxType === 'item_wise_tax') {
                    $itemsTaxAmount = $sumItemTaxes;
                }
            } else {
                if ($taxType === 'order_wise_tax') {
                    $itemsTaxAmount = $grossBeforeTax * ($orderTaxPercent / 100);
                } else {
                    $itemsTaxAmount = $sumItemTaxes;
                }

                if ($freightTaxMethod === 'pro_rata' && $grossBeforeTax > 0) {
                    $freightTaxAmount = 0.0;
                    foreach ($itemsData as $itemInfo) {
                        $itemNetSub = max(0, $itemInfo['line_subtotal'] - $itemInfo['disc_amt']);
                        $ratio = $itemNetSub / $grossBeforeTax;
                        $itemFreightShare = $freightAmount * $ratio;
                        $itemTaxRate = ($taxType === 'item_wise_tax') ? $itemInfo['tax_rate'] : $orderTaxPercent;
                        $freightTaxAmount += $itemFreightShare * ($itemTaxRate / 100);
                    }
                } elseif ($freightTaxMethod === 'manual') {
                    $freightTaxAmount = $freightAmount * ($freightTaxPercent / 100);
                } else {
                    // highest_rate (default)
                    $maxTaxRate = 0.0;
                    if ($taxType === 'order_wise_tax') {
                        $maxTaxRate = $orderTaxPercent;
                    } else {
                        foreach ($itemsData as $itemInfo) {
                            if ($itemInfo['tax_rate'] > $maxTaxRate) {
                                $maxTaxRate = $itemInfo['tax_rate'];
                            }
                        }
                    }
                    $freightTaxAmount = $freightAmount * ($maxTaxRate / 100);
                }
            }

            $taxAmount = $itemsTaxAmount + $freightTaxAmount;

            $cgstAmount = 0.0;
            $sgstAmount = 0.0;
            $igstAmount = 0.0;

            if ($taxAmount > 0) {
                if ($gstType === 'igst') {
                    $igstAmount = round($taxAmount, 4);
                } else {
                    $cgstAmount = round($taxAmount / 2, 4);
                    $sgstAmount = round($taxAmount - $cgstAmount, 4);
                }
            }

            $adjustment = convert_to_base((float) ($validated['adjustment'] ?? 0));
            $grandTotal = max(0, $grossBeforeTax + $freightAmount + $taxAmount + $adjustment);

            // Calculate Landed Cost Revaluation Data and update Stock Valuation
            $revaluationData = null;
            $isCapitalizeAllocation = !in_array($freightAllocationMethod, ['none', 'direct_expense']);
            $hasFreightRevaluation = $isFreightBilledOnInvoice && $freightAmount > 0 && $isCapitalizeAllocation;

            $revaluationItems = [];
            $affectedProductWarehouse = [];
            $processedTxnIds = [];

            // Pre-load all products in a single batch query to prevent N+1 queries for large bills (100-300 items)
            $allProductIds = array_filter(array_map(function ($row) use ($po) {
                $item = $row['item'];
                $poItem = $po ? $po->items->firstWhere('id', $item['purchase_order_item_id'] ?? null) : null;
                return $item['product_id'] ?? $poItem?->product_id;
            }, $itemsData));
            $productsById = !empty($allProductIds) ? Product::whereIn('id', $allProductIds)->get()->keyBy('id') : collect();

            // Pre-load all GRN transactions in 1 query if linked to GRN
            $grnTxnsByProduct = collect();
            if ($grn) {
                $grnTxnsByProduct = StockTransaction::where('tenant_id', $tenantId)
                    ->where('warehouse_id', $grn->warehouse_id)
                    ->where('type', 'IN')
                    ->where('reference_type', 'Purchase Receipt')
                    ->where('reference_id', $grn->id)
                    ->get()
                    ->groupBy('product_id');
            }

            foreach ($itemsData as $row) {
                $item = $row['item'];
                $poItem = $po ? $po->items->firstWhere('id', $item['purchase_order_item_id'] ?? null) : null;
                $productId = $item['product_id'] ?? $poItem?->product_id;
                $product = $productId ? ($productsById[$productId] ?? null) : null;

                $itemNetSub = max(0, $row['line_subtotal'] - $row['disc_amt']);
                $freightShare = 0.0;
                if ($hasFreightRevaluation) {
                    if ($freightAllocationMethod === 'by_quantity' && $totalQtySum > 0) {
                        $freightShare = round($freightAmount * ($row['qty'] / $totalQtySum), 4);
                    } else {
                        // by_amount (default)
                        $freightShare = ($grossBeforeTax > 0) ? round($freightAmount * ($itemNetSub / $grossBeforeTax), 4) : 0;
                    }
                }

                $freightPerUnit = ($row['qty'] > 0 && $hasFreightRevaluation) ? round($freightShare / $row['qty'], 4) : 0;
                $baseUnitCost = $row['price'];
                $newLandedCost = round($baseUnitCost + $freightPerUnit, 4);

                if ($hasFreightRevaluation) {
                    $revaluationItems[] = [
                        'product_id' => $productId,
                        'product_name' => $product?->name ?? 'Item #' . $productId,
                        'sku' => $product?->sku ?? 'SKU-N/A',
                        'quantity' => $row['qty'],
                        'base_unit_cost' => $baseUnitCost,
                        'freight_share' => $freightShare,
                        'freight_per_unit' => $freightPerUnit,
                        'new_landed_cost' => $newLandedCost,
                    ];
                }

                // 1. Update matching StockTransaction for this GRN and product only if cost changed or freight applied
                if ($product && $grn && isset($grnTxnsByProduct[$productId])) {
                    $availableTxns = $grnTxnsByProduct[$productId]->reject(fn($t) => in_array($t->id, $processedTxnIds));
                    
                    $matchedTxn = null;
                    if ($availableTxns->count() === 1) {
                        $matchedTxn = $availableTxns->first();
                    } else {
                        $matchedTxn = $availableTxns->first(fn($t) => abs((float)$t->quantity - (float)$row['qty']) < 0.001) ?? $availableTxns->first();
                    }

                    if ($matchedTxn) {
                        $processedTxnIds[] = $matchedTxn->id;

                        // Freight already put on this stock by a POSTED Landed Cost Voucher must survive the bill
                        // (voucher first, bill later): add it back per unit, otherwise the bill resets the cost.
                        $voucherExtra = (float) DB::table('landed_cost_items as lci')
                            ->join('landed_cost_vouchers as lcv', 'lcv.id', '=', 'lci.landed_cost_voucher_id')
                            ->where('lci.tenant_id', $tenantId)
                            ->where('lci.goods_receipt_note_id', $grn->id)
                            ->where('lci.product_id', $productId)
                            ->where('lcv.status', 'Posted')
                            ->whereNull('lcv.deleted_at')
                            ->sum('lci.allocated_cost');
                        $txnQty = (float) $matchedTxn->quantity;
                        if ($voucherExtra > 0 && $txnQty > 0) {
                            $newLandedCost = round($newLandedCost + ($voucherExtra / $txnQty), 4);
                        }

                        // Only perform update and queue for avg cost recalculation if the cost actually changed!
                        if (abs((float)$matchedTxn->unit_cost - $newLandedCost) > 0.0001) {
                            $matchedTxn->unit_cost = $newLandedCost;
                            $matchedTxn->total_value = round($newLandedCost * (float)$matchedTxn->quantity, 4);
                            $matchedTxn->save();

                            $key = "{$productId}_{$grn->warehouse_id}";
                            $affectedProductWarehouse[$key] = [
                                'product_id'   => $productId,
                                'warehouse_id' => $grn->warehouse_id,
                            ];
                        }
                    }
                }
            }

            // 2. Recalculate warehouse stock unit_cost only for products whose cost actually changed
            if (!empty($affectedProductWarehouse)) {
                $affectedProductIds = array_column($affectedProductWarehouse, 'product_id');
                
                $activeInTxns = StockTransaction::where('tenant_id', $tenantId)
                    ->whereIn('product_id', $affectedProductIds)
                    ->where('warehouse_id', $grn->warehouse_id)
                    ->where('type', 'IN')
                    ->where('balance_qty', '>', 0)
                    ->get()
                    ->groupBy('product_id');

                $warehouseStocks = ProductWarehouseStock::where('tenant_id', $tenantId)
                    ->whereIn('product_id', $affectedProductIds)
                    ->where('warehouse_id', $grn->warehouse_id)
                    ->get()
                    ->keyBy('product_id');

                foreach ($affectedProductWarehouse as $pair) {
                    $pId = $pair['product_id'];
                    $wId = $pair['warehouse_id'];

                    $inTxns = $activeInTxns[$pId] ?? collect();
                    $totalVal = $inTxns->sum(fn($t) => (float)$t->unit_cost * (float)$t->balance_qty);
                    $totalQty = $inTxns->sum(fn($t) => (float)$t->balance_qty);
                    $newAvgCost = ($totalQty > 0) ? round($totalVal / $totalQty, 4) : 0.0;

                    if (isset($warehouseStocks[$pId])) {
                        $whStock = $warehouseStocks[$pId];
                        $whStock->unit_cost = $newAvgCost;
                        $whStock->save();
                    }

                    $prod = $productsById[$pId] ?? null;
                    if ($prod && !$prod->cost_price) {
                        $prod->cost_price = $newAvgCost;
                        $prod->save();
                    }
                }
            }

            if ($hasFreightRevaluation) {
                $revaluationData = [
                    'mode' => $freightTerms,
                    'allocation_method' => $freightAllocationMethod,
                    'total_base_freight' => $freightAmount,
                    'total_freight_tax' => $freightTaxAmount,
                    'revaluation_items' => $revaluationItems,
                ];
            }

            $bill = $this->billRepo->create([
                'tenant_id'                    => $tenantId,
                'bill_number'                  => $billNumber,
                'vendor_invoice_number'        => $validated['vendor_invoice_number'] ?? $validated['vendor_bill_number'] ?? null,
                'discount_type'                => $discountType,
                'tax_type'                     => $taxType,
                'discount_amount'              => $discountAmount,
                'gst_type'                     => $gstType,
                'freight_terms'                => $freightTerms,
                'freight_amount'               => $freightAmount,
                'freight_tax_method'           => $freightTaxMethod,
                'freight_allocation_method'    => $freightAllocationMethod,
                'landed_cost_revaluation_data' => $revaluationData,
                'cgst_amount'                  => $cgstAmount,
                'sgst_amount'                  => $sgstAmount,
                'igst_amount'                  => $igstAmount,
                'goods_receipt_note_id'        => $grn?->id,
                'is_po_bill'                   => !empty($validated['is_po_bill']),
                'purchase_order_id'            => $po?->id,
                'vendor_id'                    => $vendorId,
                'bill_date'                    => $validated['bill_date'],
                'due_date'                     => $validated['due_date'],
                'status'                       => 'Unpaid',
                'subtotal'                     => $subtotal,
                'tax_amount'                   => $taxAmount,
                'adjustment'                   => $adjustment,
                'grand_total'                  => $grandTotal,
                'paid_amount'                  => 0,
                'due_amount'                   => round($grandTotal, 4),
                ...VendorBillTdsService::fromInput($validated),
                'notes'                        => $validated['notes'] ?? null,
                'created_by'                   => auth()->id() ?: 1,
            ]);

            foreach ($itemsData as $row) {
                $item = $row['item'];
                $poItem = $po ? $po->items->firstWhere('id', $item['purchase_order_item_id'] ?? null) : null;
                $productId = $item['product_id'] ?? $poItem?->product_id;

                $itemNetSub = max(0, $row['line_subtotal'] - $row['disc_amt']);
                $itemTaxRate = ($taxType === 'order_wise_tax') ? $orderTaxPercent : $row['tax_rate'];

                $itemFreightShare = 0.0;
                if ($isFreightBilledOnInvoice && $freightAmount > 0) {
                    if ($freightAllocationMethod === 'by_quantity' && $totalQtySum > 0) {
                        $itemFreightShare = round($freightAmount * ($row['qty'] / $totalQtySum), 4);
                    } else {
                        $itemFreightShare = ($grossBeforeTax > 0) ? round($freightAmount * ($itemNetSub / $grossBeforeTax), 4) : 0;
                    }
                }

                $lineTaxableBase = $itemNetSub + $itemFreightShare;
                $lineTax = $lineTaxableBase * ($itemTaxRate / 100);
                $finalLineTotal = round($lineTaxableBase + $lineTax, 4);

                VendorBillItem::create([
                    'tenant_id'                  => $tenantId,
                    'vendor_bill_id'             => $bill->id,
                    'product_id'                 => $productId,
                    'goods_receipt_note_item_id' => $item['goods_receipt_note_item_id'] ?? null,
                    'quantity'                   => $row['qty'],
                    'unit_rate'                  => $row['price'],
                    'tax_percentage'             => $itemTaxRate,
                    'total_amount'               => $finalLineTotal,
                ]);
            }

            // 3-way match (PO ↔ GRN ↔ bill). In 'hold' mode a bill with
            // exceptions stays On Hold: no GL posting until it is released.
            if ($this->matcher->apply($bill)) {
                return $bill;
            }

            // Dispatch BillPosted event to automatically trigger Accounting GL Journal Posting
            event(new \App\Domains\Purchase\Events\BillPosted($bill));
            app(\App\Domains\Accounting\Listeners\PostPurchaseBillJournal::class)->handle(new \App\Domains\Purchase\Events\BillPosted($bill));

            return $bill;
        });
    }

    // ───────────── Bill from a GRN or from a PO (tracker item 20) ─────────────

    /** The live bill made from the PO before receipt that covers this GRN's PO (other than a bill already linked to this very GRN). */
    public function coveringPoBill(GoodsReceiptNote $grn, ?int $vendorId = null): ?VendorBill
    {
        if (!$grn->purchase_order_id) {
            return null;
        }

        return VendorBill::where('tenant_id', $grn->tenant_id)
            ->where('purchase_order_id', $grn->purchase_order_id)
            ->where('is_po_bill', true)
            ->where('vendor_id', $vendorId ?? $grn->vendor_id)
            ->where('status', '!=', 'Cancelled')
            ->where(fn ($q) => $q->whereNull('goods_receipt_note_id')->orWhere('goods_receipt_note_id', '!=', $grn->id))
            ->first();
    }

    /**
     * Bill for the RECEIVED quantity of a GRN (the vendor's whole invoice, rejected goods included), at the PO rate with the PO's GST,
     * made by the normal bill service: same GST, stock-cost, journal and 3-way match as a bill typed on the bill screen.
     */
    public function createBillFromGrn(GoodsReceiptNote $grn, int $tenantId, ?string $invoiceNumber = null, ?string $invoiceDate = null): VendorBill
    {
        $grn->loadMissing(['items.purchaseOrderItem', 'vendor']);
        $po = $grn->purchase_order_id ? PurchaseOrder::withoutRbacScope()->find($grn->purchase_order_id) : null;

        $items = [];
        foreach ($grn->items as $line) {
            $poItem = $line->purchaseOrderItem;
            $rate = (float) ($poItem?->rate ?: $line->unit_rate);
            $items[] = [
                'product_id' => $line->product_id,
                'goods_receipt_note_item_id' => $line->id,
                'purchase_order_item_id' => $line->purchase_order_item_id,
                'quantity' => (float) $line->received_qty,
                'unit_price' => convert_from_base($rate),
                'discount_percent' => (float) ($poItem?->discount_percent ?? 0),
                'tax_percentage' => $this->poLineTaxPercent($poItem),
            ];
        }

        $billDate = $invoiceDate ?: ($grn->received_date?->toDateString() ?? now()->toDateString());

        return $this->storeBill([
            'bill_date' => $billDate,
            'due_date' => $this->dueDateFor($grn->vendor, $billDate),
            'purchase_order_id' => $po?->id,
            'goods_receipt_note_id' => $grn->id,
            'vendor_id' => $grn->vendor_id,
            'vendor_invoice_number' => $invoiceNumber,
            'gst_type' => $po?->gst_type,
            'tax_type' => $po?->tax_type ?? 'item_wise_tax',
            'notes' => "Bill for the full received quantity of GRN {$grn->grn_number} (rejected goods are returned on a debit note).",
            'items' => $items,
        ], $tenantId);
    }

    /**
     * Bill made from the purchase order BEFORE any receipt. Allowed only while the PO has no GRN and no live bill. The bill covers the
     * whole order; its first GRN is linked to it (linkPoBillToGrn) and no GRN of that PO is billed again.
     */
    public function createBillFromPo(PurchaseOrder $po, int $tenantId, ?string $invoiceNumber, string $billDate, ?string $dueDate, ?string $notes = null): VendorBill
    {
        if (!in_array($po->status, ['Approved', 'Issued'], true)) {
            throw new \DomainException("Purchase order {$po->purchase_order_number} is {$po->status}: only an Approved or Issued order can be billed before receipt.");
        }
        if (GoodsReceiptNote::where('tenant_id', $tenantId)->where('purchase_order_id', $po->id)->where('status', '!=', 'Cancelled')->exists()) {
            throw new \DomainException('Goods were already received on this purchase order: make the bill from the GRN instead.');
        }
        $existing = VendorBill::where('tenant_id', $tenantId)->where('purchase_order_id', $po->id)->where('status', '!=', 'Cancelled')->first();
        if ($existing) {
            throw new \DomainException("Purchase order {$po->purchase_order_number} already has bill {$existing->bill_number}.");
        }

        $po->loadMissing(['items', 'vendor']);
        $items = [];
        foreach ($po->items as $poItem) {
            $items[] = [
                'product_id' => $poItem->product_id,
                'purchase_order_item_id' => $poItem->id,
                'quantity' => (float) $poItem->quantity,
                'unit_price' => convert_from_base((float) $poItem->rate),
                'discount_percent' => (float) ($poItem->discount_percent ?? 0),
                'tax_percentage' => $this->poLineTaxPercent($poItem),
            ];
        }

        return $this->storeBill([
            'bill_date' => $billDate,
            'due_date' => $dueDate ?: $this->dueDateFor($po->vendor, $billDate),
            'purchase_order_id' => $po->id,
            'vendor_id' => $po->vendor_id,
            'vendor_invoice_number' => $invoiceNumber,
            'gst_type' => $po->gst_type,
            'tax_type' => $po->tax_type ?? 'item_wise_tax',
            'is_po_bill' => true,
            'notes' => trim("Bill made from purchase order {$po->purchase_order_number} before receipt. " . ($notes ?? '')),
            'items' => $items,
        ], $tenantId);
    }

    /**
     * Called when a GRN is made: the FIRST GRN of a PO that has a bill made from the PO is linked to that bill (GRN and line links);
     * no new match run (the bill is already posted). Later GRNs stay unbilled: coveringPoBill() stops a second bill for them.
     */
    public function linkPoBillToGrn(GoodsReceiptNote $grn): ?VendorBill
    {
        if (!$grn->purchase_order_id) {
            return null;
        }

        $bill = VendorBill::where('tenant_id', $grn->tenant_id)->where('purchase_order_id', $grn->purchase_order_id)
            ->where('is_po_bill', true)->where('vendor_id', $grn->vendor_id)->where('status', '!=', 'Cancelled')
            ->whereNull('goods_receipt_note_id')->with('items')->first();
        if (!$bill) {
            return null;
        }

        $otherGrn = GoodsReceiptNote::where('tenant_id', $grn->tenant_id)->where('purchase_order_id', $grn->purchase_order_id)
            ->where('id', '!=', $grn->id)->where('status', '!=', 'Cancelled')->exists();
        if ($otherGrn) {
            return null;
        }

        $grn->loadMissing('items');
        $bill->forceFill(['goods_receipt_note_id' => $grn->id])->save();
        foreach ($bill->items as $billItem) {
            $line = $grn->items->firstWhere('product_id', $billItem->product_id);
            if ($line) {
                $billItem->forceFill(['goods_receipt_note_item_id' => $line->id])->save();
            }
        }

        return $bill;
    }

    /** The GST % of a PO line: its tax percent, else CGST + SGST + IGST percents. */
    private function poLineTaxPercent($poItem): float
    {
        if (!$poItem) {
            return 0.0;
        }

        return $poItem->tax_percent !== null
            ? (float) $poItem->tax_percent
            : (float) (($poItem->cgst_percent ?? 0) + ($poItem->sgst_percent ?? 0) + ($poItem->igst_percent ?? 0));
    }

    /** Bill date plus the days named in the vendor's payment terms ("Net 30 Days" gives 30), 30 when none. */
    private function dueDateFor($vendor, string $billDate): string
    {
        $days = 30;
        if ($vendor && preg_match_all('/(\d+)\s*days?/i', (string) $vendor->payment_terms, $m) && !empty($m[1])) {
            $days = (int) end($m[1]);
        }

        return \Carbon\Carbon::parse($billDate)->addDays($days)->toDateString();
    }

    public function getAvailableVendorAdvance(int $vendorId, int $tenantId, ?int $purchaseOrderId = null): float
    {
        // Self-heal: ensure any existing PurchaseAdvancePayment records are mirrored in VendorPayment
        $missingPoAdvances = PurchaseAdvancePayment::where('tenant_id', $tenantId)
            ->where('vendor_id', $vendorId)
            ->whereNotIn('payment_number', function ($q) use ($tenantId) {
                $q->select('payment_number')->from('vendor_payments')->where('tenant_id', $tenantId);
            })
            ->get();

        foreach ($missingPoAdvances as $poAdv) {
            VendorPayment::create([
                'tenant_id'         => $tenantId,
                'company_id'        => $poAdv->company_id,
                'branch_id'         => $poAdv->branch_id,
                'payment_number'    => $poAdv->advance_number,
                'vendor_id'         => $poAdv->vendor_id,
                'purchase_order_id' => $poAdv->purchase_order_id,
                'payment_type'      => 'Advance',
                'payment_method'    => $poAdv->payment_method,
                'payment_date'      => $poAdv->payment_date,
                'amount'            => $poAdv->amount,
                'reference_number'  => $poAdv->reference_number,
                'status'            => 'Posted',
                'notes'             => $poAdv->notes,
                'created_by'        => $poAdv->created_by,
            ]);
        }

        $advancesQuery = VendorPayment::where('tenant_id', $tenantId)
            ->where('vendor_id', $vendorId)
            ->where('payment_type', 'Advance')
            ->where('status', '!=', 'cancelled');

        if ($purchaseOrderId) {
            $advancesQuery->where(function ($q) use ($purchaseOrderId) {
                $q->where('purchase_order_id', $purchaseOrderId)
                  ->orWhereNull('purchase_order_id');
            });
        }

        $advances = $advancesQuery->get();

        $totalAvailable = 0.0;
        foreach ($advances as $adv) {
            $allocated = (float) $adv->allocations()->sum('allocated_amount');
            $remaining = max(0.0, (float) $adv->amount - $allocated);
            $totalAvailable += $remaining;
        }

        return round($totalAvailable, 4);
    }

    public function applyAdvanceCredit(VendorBill $bill, int $tenantId): bool
    {
        if ($bill->isOnHold()) {
            throw new \InvalidArgumentException("Bill {$bill->bill_number} is on hold for a PO/GRN mismatch. Release it before applying advance.");
        }

        return DB::transaction(function () use ($bill, $tenantId) {
            $due = (float) $bill->due_amount;
            if ($due <= 0.001) {
                return false;
            }

            $poId = $bill->purchase_order_id ?? $bill->goodsReceiptNote?->purchase_order_id;
            $advAvailable = $this->getAvailableVendorAdvance($bill->vendor_id, $tenantId, $poId);
            if ($advAvailable <= 0.001) {
                return false;
            }

            $amountToApply = min($due, $advAvailable);
            $remainingToAllocate = $amountToApply;

            $advancesQuery = VendorPayment::where('tenant_id', $tenantId)
                ->where('vendor_id', $bill->vendor_id)
                ->where('payment_type', 'Advance')
                ->where('status', '!=', 'cancelled');

            if ($poId) {
                $advances = $advancesQuery->where(function ($q) use ($poId) {
                        $q->where('purchase_order_id', $poId)
                          ->orWhereNull('purchase_order_id');
                    })
                    ->orderByRaw("CASE WHEN purchase_order_id = ? THEN 0 ELSE 1 END", [$poId])
                    ->orderBy('payment_date')
                    ->orderBy('id')
                    ->get();
            } else {
                $advances = $advancesQuery->orderBy('payment_date')->orderBy('id')->get();
            }

            foreach ($advances as $adv) {
                if ($remainingToAllocate <= 0.001) {
                    break;
                }

                $alreadyAllocated = (float) $adv->allocations()->sum('allocated_amount');
                $unallocated = max(0.0, (float) $adv->amount - $alreadyAllocated);

                if ($unallocated <= 0.001) {
                    continue;
                }

                $chunk = min($remainingToAllocate, $unallocated);

                VendorPaymentAllocation::create([
                    'tenant_id'         => $tenantId,
                    'company_id'        => $bill->company_id,
                    'branch_id'         => $bill->branch_id,
                    'vendor_payment_id' => $adv->id,
                    'vendor_bill_id'    => $bill->id,
                    'allocated_amount'  => $chunk,
                ]);

                $remainingToAllocate -= $chunk;
            }

            $newPaid = round((float)($bill->paid_amount ?? 0) + $amountToApply, 4);
            $newDue = $bill->dueAfterPaying($newPaid);
            $status = ($newDue <= 0.0001) ? 'Paid' : 'Partially Paid';

            $bill->update([
                'paid_amount' => $newPaid,
                'due_amount'  => $newDue,
                'status'      => $status,
            ]);

            $this->postAdvanceSettlementJournal($bill, $amountToApply, $tenantId);

            return true;
        });
    }

    protected function postAdvanceSettlementJournal(VendorBill $bill, float $appliedAmount, int $tenantId): void
    {
        try {
            $payableAccount = $this->accountRepo->findByCode('2010', $tenantId)
                ?? $this->accountRepo->getByType('liability')->first();

            $advanceAccount = $this->accountRepo->findByCode('1410', $tenantId)
                ?? $this->accountRepo->findByCode('1400', $tenantId)
                ?? $this->accountRepo->getByType('asset')->last();

            if ($payableAccount && $advanceAccount) {
                $vendorName = $bill->vendor?->name ?? ('Vendor #' . $bill->vendor_id);
                $lines = [
                    [
                        'chart_of_account_id' => $payableAccount->id,
                        'debit'               => (float)$appliedAmount,
                        'description'         => "Bill Settlement via Advance Credit ({$bill->bill_number})",
                    ],
                    [
                        'chart_of_account_id' => $advanceAccount->id,
                        'credit'              => (float)$appliedAmount,
                        'description'         => "Advance Credit Applied for {$vendorName}",
                    ],
                ];

                $this->journalService->post($lines, [
                    'tenant_id'      => $tenantId,
                    'journal_date'   => now(),
                    'source'         => Journal::SOURCE_PURCHASE,
                    'reference_type' => 'vendor_bill_advance_settlement',
                    'reference_id'   => $bill->id,
                    'memo'           => "Advance Credit Adjustment of ₹{$appliedAmount} for Bill {$bill->bill_number}",
                    'posted_by'      => auth()->id(),
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('VendorBillService: Failed to post advance settlement journal', [
                'bill_id' => $bill->id,
                'error'   => $e->getMessage(),
            ]);
        }
    }
}
