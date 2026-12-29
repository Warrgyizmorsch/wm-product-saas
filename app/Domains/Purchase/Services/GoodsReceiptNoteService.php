<?php

namespace App\Domains\Purchase\Services;

use App\Domains\Purchase\Models\GoodsReceiptNote;
use App\Domains\Purchase\Models\GoodsReceiptNoteItem;
use App\Domains\Purchase\Models\PurchaseOrder;
use App\Domains\Purchase\Models\PurchaseOrderItem;
use App\Domains\Purchase\Repositories\GoodsReceiptNoteRepository;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Inventory\Services\StockService;
use Illuminate\Support\Facades\DB;

class GoodsReceiptNoteService
{
    /** GRN created in the background by a subcontract receipt (Production), SC-03 */
    public const SOURCE_SUBCONTRACT_RECEIPT = 'subcontract_receipt';

    public function __construct(
        protected GoodsReceiptNoteRepository $grnRepo
    ) {}

    /**
     * BUG-PUR-NEG-05: a GRN cannot be dated in the future, or before the Purchase Order it receives against.
     * (No fiscal-period check here on purpose: Purchase does not call Accounting.)
     */
    public function assertReceivedDateAllowed(string $receivedDate, ?PurchaseOrder $po = null): void
    {
        $received = \Illuminate\Support\Carbon::parse($receivedDate)->startOfDay();

        if ($received->gt(now()->startOfDay())) {
            throw new \InvalidArgumentException('The received date cannot be in the future.');
        }

        if ($po && $po->date && $received->lt($po->date->copy()->startOfDay())) {
            throw new \InvalidArgumentException(
                "The received date cannot be before the Purchase Order date ({$po->date->toDateString()})."
            );
        }
    }

    public function storeGrn(array $validated, int $tenantId): GoodsReceiptNote
    {
        $assetLineIds = [];

        $grn = DB::transaction(function () use ($validated, $tenantId, &$assetLineIds) {
            $grnNumber = $this->grnRepo->getNextGrnNumber($tenantId);

            $poId = $validated['purchase_order_id'] ?? null;
            $po = $poId ? PurchaseOrder::find($poId) : null;
            $this->assertReceivedDateAllowed($validated['received_date'] ?? $validated['receipt_date'] ?? now()->toDateString(), $po);
            $vendorId = $validated['vendor_id'] ?? $po?->vendor_id;
            $warehouseId = $validated['warehouse_id'] ?? $po?->warehouse_id ?? Warehouse::where('tenant_id', $tenantId)->first()?->id;

            $transporterId = $validated['transporter_id'] ?? null;
            $transporterName = $validated['transporter_name'] ?? null;
            if ($transporterId && !$transporterName) {
                $transporterName = \App\Domains\Platform\Models\Transporter::find($transporterId)?->name;
            }

            $grn = $this->grnRepo->create([
                'tenant_id'         => $tenantId,
                'grn_number'        => $grnNumber,
                'purchase_order_id' => $poId,
                'vendor_id'         => $vendorId,
                'warehouse_id'      => $warehouseId,
                'received_date'     => $validated['received_date'] ?? $validated['receipt_date'] ?? now()->toDateString(),
                'challan_number'    => $validated['challan_number'] ?? $validated['chalan_number'] ?? null,
                'challan_date'      => $validated['challan_date'] ?? $validated['chalan_date'] ?? null,
                'vehicle_number'    => $validated['vehicle_number'] ?? null,
                'transporter_id'    => $transporterId,
                'transporter_name'  => $transporterName,
                'lr_number'         => $validated['lr_number'] ?? null,
                'status'            => 'Approved',
                'source_type'       => $validated['source_type'] ?? null,
                'source_id'         => $validated['source_id'] ?? null,
                'notes'             => $validated['notes'] ?? null,
                'created_by'        => auth()->id() ?: 1,
                'approved_by'       => auth()->id() ?: 1,
                'approved_at'       => now(),
            ]);

            foreach ($validated['items'] as $item) {
                $qtyReceived = (float)$item['received_qty'];
                $qtyRejected = (float)($item['rejected_qty'] ?? 0);
                $qtyAccepted = max(0.0, $qtyReceived - $qtyRejected);

                $poItemId = $item['purchase_order_item_id'] ?? null;
                $poItem = $poItemId ? PurchaseOrderItem::find($poItemId) : null;

                // SF-6: outsourced production work is received on Production's subcontract receipt page; only the GRN that
                // page writes may receive a subcontract PO line (it keeps the operation, the PO and the bill in step).
                if ($poItem && $poItem->production_order_operation_id && ($validated['source_type'] ?? null) !== self::SOURCE_SUBCONTRACT_RECEIPT) {
                    throw new \InvalidArgumentException('Subcontract work is received on the subcontract receipt page (dispatch slip or shop floor), not with a Purchase GRN.');
                }

                $productId = $item['product_id'] ?? $poItem?->product_id;
                $isAssetOrExpense = $poItem && in_array($poItem->line_type, ['asset', 'expense'], true);

                if (!$productId && !$isAssetOrExpense) {
                    throw new \InvalidArgumentException("Product ID is required for all receipt items.");
                }
                $product = $productId ? \App\Domains\Inventory\Models\Product::find($productId) : null;

                if ($poItem) {
                    $orderedQty = (float) $poItem->quantity;
                    $prevReceived = (float) ($poItem->received_qty ?? 0.0);

                    if (($prevReceived + $qtyReceived) > $orderedQty + 0.0001) {
                        throw new \InvalidArgumentException("Cannot receive {$qtyReceived} units. Total received would exceed ordered quantity {$orderedQty}.");
                    }
                    $remainingQty = max(0.0, $orderedQty - ($prevReceived + $qtyReceived));
                    
                    $grossPrice = (float) ($poItem->rate ?? $poItem->unit_price ?? 0.00);
                    $poQty = (float) ($poItem->quantity ?: 1);
                    $lineGrossTotal = $poQty * $grossPrice;
                    $itemDiscount = (float) ($poItem->discount_amount ?? 0.00);

                    $orderDiscShare = 0;
                    if ($po && $po->discount_type === 'order_wise' && (float)$po->discount_amount > 0 && (float)$po->subtotal > 0) {
                        $orderDiscShare = ($lineGrossTotal / (float)$po->subtotal) * (float)$po->discount_amount;
                    }
                    $totalItemDisc = ($po && $po->discount_type === 'order_wise') ? $orderDiscShare : $itemDiscount;
                    
                    $unitRate = isset($item['unit_rate']) && (float)$item['unit_rate'] >= 0
                        ? convert_to_base((float)$item['unit_rate'])
                        : (($poQty > 0) ? round(($lineGrossTotal - $totalItemDisc) / $poQty, 2) : $grossPrice);
                } else {
                    $orderedQty = 0.0;
                    $prevReceived = 0.0;
                    $remainingQty = 0.0;
                    $unitRate = isset($item['unit_rate']) ? convert_to_base((float)$item['unit_rate']) : (float)($product?->cost_price ?? $product?->unit_cost ?? 0.00);
                }

                $totalAmount = round($qtyAccepted * $unitRate, 2);

                $batchNumber = $item['batch_number'] ?? null;
                $mfgDate = $item['manufacturing_date'] ?? null;
                $expiryDate = $item['expiry_date'] ?? null;
                $snRaw = $item['serial_numbers'] ?? '';
                if (is_array($snRaw)) {
                    $serialNumbers = $snRaw;
                } else {
                    $serialNumbers = preg_split('/[\r\n,;]+/', (string)$snRaw);
                }
                $serialNumbers = array_values(array_filter(array_map('trim', $serialNumbers)));
                $serialBaseQty = !empty($item['serial_base_qty']) ? (float) $item['serial_base_qty'] : null;
                $serialMeta = [];
                if ($product && $product->track_serial_number && empty($serialNumbers) && empty($item['batches']) && StockService::isContinuousUom($product)) {
                    $gen = StockService::generateSerialAllocations($product, $qtyAccepted, $serialBaseQty, strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) ($product->sku ?: 'SN'))) . '-', $tenantId);
                    foreach ($gen as $g) {
                        $serialNumbers[] = $g['serial_number'];
                        $serialMeta[$g['serial_number']] = ['quantity' => $g['quantity']];
                    }
                }

                // Validate that serial numbers are not duplicated internally or already present in inventory
                if ($product && $product->track_serial_number && count($serialNumbers) > 0) {
                    $counts = array_count_values($serialNumbers);
                    $internalDups = array_keys(array_filter($counts, fn($c) => $c > 1));
                    if (!empty($internalDups)) {
                        throw new \Exception("Duplicate serial numbers entered for product '{$product->name}': " . implode(', ', $internalDups));
                    }

                    $companyId = company_id() ?? current_company_id();
                    $existingDuplicates = \App\Domains\Inventory\Models\SerialNumber::where('tenant_id', $tenantId)
                        ->when($companyId, fn($q) => $q->where('company_id', $companyId))
                        ->where('product_id', $productId)
                        ->whereIn('serial_number', $serialNumbers)
                        ->pluck('serial_number')
                        ->toArray();

                    if (!empty($existingDuplicates)) {
                        throw new \Exception("The following serial numbers already exist in inventory for product '{$product->name}': " . implode(', ', $existingDuplicates) . ". Serial numbers must be globally unique per product.");
                    }
                }

                $lineType = $poItem?->line_type ?? ($product && strtolower((string)($product->item_type ?? '')) === 'asset' ? PurchaseOrderItem::LINE_TYPE_ASSET : PurchaseOrderItem::LINE_TYPE_STOCK);

                $grnItem = GoodsReceiptNoteItem::create([
                    'tenant_id'              => $tenantId,
                    'goods_receipt_note_id'  => $grn->id,
                    'purchase_order_item_id' => $poItem?->id,
                    'product_id'             => $productId,
                    'line_type'              => $lineType,
                    'chart_of_account_id'    => $poItem?->chart_of_account_id,
                    'asset_category_id'      => $poItem?->asset_category_id,
                    'production_order_id'           => $poItem?->production_order_id ?? $po?->production_order_id,
                    'production_order_operation_id' => $poItem?->production_order_operation_id,
                    'production_batch_id'           => $poItem?->production_batch_id,
                    'ordered_qty'            => $orderedQty,
                    'previous_received_qty'  => $prevReceived,
                    'received_qty'           => $qtyReceived,
                    'accepted_qty'           => $qtyAccepted,
                    'rejected_qty'           => $qtyRejected,
                    'remaining_qty'          => $remainingQty,
                    'unit_rate'              => $unitRate,
                    'total_amount'           => $totalAmount,
                    'remarks'                => $item['remarks'] ?? null,
                    'batch_number'           => $batchNumber ?: null,
                    'serial_numbers'         => !empty($serialNumbers) ? $serialNumbers : null,
                    'manufacturing_date'     => $mfgDate ?: null,
                    'expiry_date'            => ($product?->track_expiry && $expiryDate) ? $expiryDate : null,
                ]);

                if ($qtyAccepted > 0 && $grnItem->line_type === PurchaseOrderItem::LINE_TYPE_ASSET) {
                    $assetLineIds[] = $grnItem->id;
                }

                // Subcontract receipt (Production, docs/production_ui_rules_review_2026-11-27.md SF-4): the goods came back
                // from the job-work vendor onto the shop floor — the GRN records the receipt only, never stock.
                $isSubcontractReceipt = ($validated['source_type'] ?? null) === self::SOURCE_SUBCONTRACT_RECEIPT;
                $shouldAffectStock = !$isSubcontractReceipt && ($poItem
                    ? $this->shouldAffectPhysicalInventory($poItem)
                    : ($product && strtolower((string)($product->item_type ?? '')) !== 'service' && strtolower((string)($product->type ?? '')) !== 'service'));

                if ($qtyAccepted > 0 && $shouldAffectStock) {
                    if (!empty($item['batches']) && is_array($item['batches'])) {
                        $sumBatchQty = 0;
                        foreach ($item['batches'] as $b) {
                            $sumBatchQty += (float)($b['received_qty'] ?? 0);
                        }
                        if ($sumBatchQty > ($qtyAccepted + 0.0001)) {
                            $prodName = $product?->name ?? 'Product';
                            throw new \Exception("Total batch allocation quantity ({$sumBatchQty}) cannot exceed accepted item quantity ({$qtyAccepted}) for product '{$prodName}'.");
                        }
                        $seenBatchSerials = [];
                        $allRecordedBatchSerials = [];
                        foreach ($item['batches'] as $b) {
                            $bQty = (float)($b['received_qty'] ?? 0);
                            if ($bQty <= 0) continue;
                            $bNo = trim((string) ($b['batch_number'] ?? ''));
                            $bMfg = $b['manufacturing_date'] ?? null;
                            $bExp = ($product?->track_expiry && !empty($b['expiry_date'])) ? $b['expiry_date'] : null;
                            $bSnRaw = $b['serial_numbers'] ?? [];
                            $bSerials = is_array($bSnRaw)
                                ? $bSnRaw
                                : preg_split('/[\r\n,;]+/', (string) $bSnRaw);
                            $bSerials = array_values(array_filter(array_map('trim', $bSerials)));
                            $bSerialMeta = [];
                            // If single batch row and no per-batch serials passed, reuse line-level serials
                            if (empty($bSerials) && count($item['batches']) === 1 && !empty($serialNumbers)) {
                                $bSerials = $serialNumbers;
                                $bSerialMeta = $serialMeta;
                            }
                            // Option C4: auto-generate continuous-UOM serials per batch when left blank
                            if ($product && $product->track_serial_number && empty($bSerials) && StockService::isContinuousUom($product)) {
                                $genPrefix = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) ($product->sku ?: 'SN'))) . '-';
                                $gen = StockService::generateSerialAllocations($product, $bQty, $serialBaseQty, $genPrefix, $tenantId);
                                foreach ($gen as $g) {
                                    $bSerials[] = $g['serial_number'];
                                    $bSerialMeta[$g['serial_number']] = ['quantity' => $g['quantity']];
                                }
                            }
                            if ($product && $product->track_serial_number) {
                                $bDup = array_intersect($seenBatchSerials, $bSerials);
                                if (!empty($bDup)) {
                                    throw new \Exception("Duplicate serial numbers across batches for '{$product->name}': " . implode(', ', $bDup));
                                }
                                $seenBatchSerials = array_merge($seenBatchSerials, $bSerials);
                                $allRecordedBatchSerials = array_merge($allRecordedBatchSerials, $bSerials);
                            }

                            StockService::recordInflow(
                                $tenantId,
                                $productId,
                                $warehouseId,
                                $bQty,
                                $unitRate,
                                'Purchase Receipt',
                                $grn->id,
                                $bNo ?: null,
                                $bSerials,
                                $bMfg,
                                $bExp,
                                $bSerialMeta,
                                $serialBaseQty
                            );
                        }
                        if (!empty($allRecordedBatchSerials) && empty($grnItem->serial_numbers)) {
                            $grnItem->update(['serial_numbers' => $allRecordedBatchSerials]);
                        }
                    } else {
                        StockService::recordInflow(
                            $tenantId,
                            $productId,
                            $warehouseId,
                            $qtyAccepted,
                            $unitRate,
                            'Purchase Receipt',
                            $grn->id,
                            $batchNumber,
                            $serialNumbers,
                            $mfgDate,
                            ($product?->track_expiry && $expiryDate) ? $expiryDate : null,
                            $serialMeta,
                            $serialBaseQty
                        );
                    }
                }

                if ($poItem) {
                    $poItem->increment('received_qty', $qtyReceived);
                }
            }

            if ($po) {
                $allReceived = true;
                $partiallyReceived = false;

                foreach ($po->fresh()->items as $pi) {
                    if ($pi->received_qty >= $pi->quantity) {
                        $partiallyReceived = true;
                    } else {
                        $allReceived = false;
                        if ($pi->received_qty > 0) {
                            $partiallyReceived = true;
                        }
                    }
                }

                if ($allReceived) {
                    $po->update([
                        'status' => 'Completed',
                        'completed_at' => now(),
                    ]);
                } elseif ($partiallyReceived) {
                    $po->update(['status' => 'Partially Received']);
                }
            }

            return $grn;
        });

        DB::afterCommit(function () use ($grn, $assetLineIds) {
            event(new \App\Domains\Purchase\Events\GoodsReceiptNoteApproved($grn));

            foreach (GoodsReceiptNoteItem::whereIn('id', $assetLineIds)->get() as $assetLine) {
                event(new \App\Domains\Purchase\Events\GrnAssetLineReceived($assetLine));
            }
        });

        return $grn;
    }

    /**
     * Approve a Draft GRN atomically, record physical stock inflows, and dispatch approval events.
     */
    public function approveGrn(GoodsReceiptNote $grn): GoodsReceiptNote
    {
        $assetLineIds = [];

        $approvedGrn = DB::transaction(function () use ($grn, &$assetLineIds) {
            $lockedGrn = GoodsReceiptNote::where('id', $grn->id)
                ->lockForUpdate()
                ->with(['items.product', 'items.purchaseOrderItem.order'])
                ->firstOrFail();

            if ($lockedGrn->status !== 'Draft') {
                throw new \InvalidArgumentException('Only Draft GRNs can be approved.');
            }

            $tenantId = (int) $lockedGrn->tenant_id;
            $targetWhId = $lockedGrn->warehouse_id
                ?? Warehouse::where('tenant_id', $tenantId)->value('id');

            if (!$targetWhId) {
                $defaultWh = Warehouse::create([
                    'tenant_id' => $tenantId,
                    'name'      => 'Main Warehouse',
                    'code'      => 'WH-MAIN-' . rand(100, 999),
                    'status'    => 'active',
                ]);
                $targetWhId = $defaultWh->id;
            }

            $isSubcontractReceipt = ($lockedGrn->source_type ?? null) === self::SOURCE_SUBCONTRACT_RECEIPT;

            foreach ($lockedGrn->items as $item) {
                if (($item->line_type ?? null) === PurchaseOrderItem::LINE_TYPE_ASSET) {
                    $assetLineIds[] = $item->id;
                }

                $qty = (float) ($item->accepted_qty > 0 ? $item->accepted_qty : $item->received_qty);
                if ($qty <= 0 || !$item->product_id) {
                    continue;
                }

                $poItem = $item->purchaseOrderItem;
                $product = $item->product;
                $shouldAffectStock = !$isSubcontractReceipt && ($poItem
                    ? $this->shouldAffectPhysicalInventory($poItem)
                    : ($product && strtolower((string) ($product->item_type ?? '')) !== 'service' && strtolower((string) ($product->type ?? '')) !== 'service'));

                if (!$shouldAffectStock) {
                    continue;
                }

                $serials = [];
                if (!empty($item->serial_numbers)) {
                    $serials = is_array($item->serial_numbers)
                        ? $item->serial_numbers
                        : array_values(array_filter(array_map('trim', explode(',', (string) $item->serial_numbers))));
                }

                StockService::recordInflow(
                    tenantId: $tenantId,
                    productId: (int) $item->product_id,
                    warehouseId: (int) $targetWhId,
                    quantity: $qty,
                    unitCost: (float) ($item->unit_rate ?? $item->unit_price ?? 0),
                    referenceType: 'GoodsReceiptNote',
                    referenceId: $lockedGrn->id,
                    batchNumber: $item->batch_number ?? null,
                    serialNumbers: $serials,
                    mfgDate: $item->manufacturing_date ?? null,
                    expiryDate: $item->expiry_date ?? null
                );
            }

            $lockedGrn->update([
                'status'       => 'Approved',
                'warehouse_id' => $targetWhId,
                'approved_by'  => auth()->id() ?: $lockedGrn->created_by,
                'approved_at'  => now(),
            ]);

            return $lockedGrn;
        });

        DB::afterCommit(function () use ($approvedGrn, $assetLineIds) {
            event(new \App\Domains\Purchase\Events\GoodsReceiptNoteApproved($approvedGrn));

            if (!empty($assetLineIds)) {
                foreach (GoodsReceiptNoteItem::whereIn('id', $assetLineIds)->get() as $assetLine) {
                    event(new \App\Domains\Purchase\Events\GrnAssetLineReceived($assetLine));
                }
            }
        });

        return $approvedGrn;
    }

    /**
     * Centralized decision to determine if a PO item / product receipt affects physical warehouse inventory.
     */
    public function shouldAffectPhysicalInventory(PurchaseOrderItem $poItem): bool
    {
        if ($poItem->line_type && $poItem->line_type !== PurchaseOrderItem::LINE_TYPE_STOCK) {
            return false;
        }

        $product = $poItem->product;
        if ($product && (strtolower((string)$product->item_type) === 'service' || strtolower((string)$product->type) === 'service')) {
            return false;
        }

        if (!empty($poItem->production_order_operation_id)) {
            return false;
        }

        if ($poItem->order && $poItem->order->is_subcontract) {
            $opId = $poItem->production_order_operation_id;
            if ($opId) {
                $op = \App\Domains\Production\Models\ProductionOrderOperation::find($opId);
                if ($op && $op->is_external) {
                    return false;
                }
            } else {
                return false;
            }
        }

        return true;
    }
}
