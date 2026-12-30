<?php

namespace App\Domains\Sales\Services;

use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Inventory\Services\StockService;
use App\Domains\Production\Models\ProductionMaintenanceWorkOrder;
use App\Domains\Production\Models\ProductionMaintenanceWorkOrderSpare;
use App\Domains\Production\Models\ProductionOrderReservation;
use App\Domains\Production\Models\ProductionRequisitionSlip;
use App\Domains\Production\Models\ProductionRequisitionSlipItem;
use App\Domains\Production\Services\MaintenanceWorkOrderLogService;
use App\Domains\Purchase\Models\PurchaseRequisition;
use App\Domains\Purchase\Models\PurchaseRequisitionItem;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class MaterialRequestService
{
    public function reserve(int $tenantId, int $itemId, float $quantity, ?int $requestedWh): float
    {
        return DB::transaction(function () use ($tenantId, $itemId, $quantity, $requestedWh) {
            $item = ProductionRequisitionSlipItem::lockForUpdate()->findOrFail($itemId);
            $slip = $item->slip;

            // Block issuing material against a failed or cancelled rework order
            if ($slip->rework_order_id) {
                $reworkOrder = \App\Domains\Production\Models\ProductionReworkOrder::find($slip->rework_order_id);
                if ($reworkOrder && in_array($reworkOrder->status, ['failed', 'cancelled'], true)) {
                    throw new InvalidArgumentException("Cannot issue material: Rework order {$reworkOrder->rework_number} is {$reworkOrder->status}.");
                }
            }

            $sameProductItems = ProductionRequisitionSlipItem::where('production_requisition_slip_id', $slip->id)
                ->where('product_id', $item->product_id)
                ->get();

            $warehouseId = $requestedWh
                ?? $item->warehouse_id
                ?? Warehouse::where('tenant_id', $tenantId)->orderByDesc('is_default')->first()?->id;

            if (!$warehouseId) {
                throw new InvalidArgumentException('No warehouse resolved for stock reservation.');
            }

            $availableQty = StockService::getAvailableStock($item->product_id, $warehouseId);
            $qtyToReserve = min($quantity, $availableQty);

            if ($qtyToReserve <= 0) {
                throw new InvalidArgumentException('No available stock in the selected warehouse to reserve.');
            }

            if ($slip->isMaintenance()) {
                StockService::reserveStock(
                    $tenantId,
                    $item->product_id,
                    $warehouseId,
                    $qtyToReserve,
                    'MaintenanceWorkOrder',
                    $slip->maintenance_work_order_id,
                    $item->id
                );

                // Sequentially allocate reserve across matching items of this product
                $remRes = $qtyToReserve;
                foreach ($sameProductItems as $pItem) {
                    if ($remRes <= 0) break;

                    $pRemToRes = max(0.0, (float)$pItem->quantity_planned - ((float)$pItem->quantity_issued + (float)$pItem->quantity_reserved));
                    if ($pRemToRes > 0) {
                        $alloc = min($remRes, $pRemToRes);
                        $pItem->warehouse_id = $warehouseId;
                        $pItem->quantity_reserved += $alloc;
                        $pItem->save();

                        $remRes -= $alloc;
                    }
                }

                $this->updateSlipStatus($slip);

                return $qtyToReserve;
            }

            StockService::reserveStock(
                $tenantId,
                $item->product_id,
                $warehouseId,
                $qtyToReserve,
                'Production Order',
                $slip->production_order_id,
                $item->id
            );

            $poReservation = ProductionOrderReservation::firstOrCreate(
                [
                    'tenant_id'           => $tenantId,
                    'production_order_id' => $slip->production_order_id,
                    'product_id'          => $item->product_id,
                    'warehouse_id'        => $warehouseId,
                ],
                [
                    'bom_item_id'       => null,
                    'quantity_planned'  => $sameProductItems->sum('quantity_planned'),
                    'quantity_reserved' => 0.0,
                    'quantity_issued'   => 0.0,
                    'uom_id'            => $item->uom_id,
                ]
            );
            $poReservation->increment('quantity_reserved', $qtyToReserve);

            // Sequentially allocate reserve across matching items of this product
            $remRes = $qtyToReserve;
            foreach ($sameProductItems as $pItem) {
                if ($remRes <= 0) break;

                $pRemToRes = max(0.0, (float)$pItem->quantity_planned - ((float)$pItem->quantity_issued + (float)$pItem->quantity_reserved));
                if ($pRemToRes > 0) {
                    $alloc = min($remRes, $pRemToRes);
                    $pItem->warehouse_id = $warehouseId;
                    $pItem->quantity_reserved += $alloc;
                    $pItem->save();

                    $remRes -= $alloc;
                }
            }

            $this->updateSlipStatus($slip);

            return $qtyToReserve;
        });
    }

    public function issue(int $tenantId, int $itemId, float $quantity, ?int $warehouseId, ?string $remarks): float
    {
        return DB::transaction(function () use ($tenantId, $itemId, $quantity, $warehouseId, $remarks) {
            $item = ProductionRequisitionSlipItem::lockForUpdate()->findOrFail($itemId);
            $slip = $item->slip;

            // Block issuing material against a failed or cancelled rework order
            if ($slip->rework_order_id) {
                $reworkOrder = \App\Domains\Production\Models\ProductionReworkOrder::find($slip->rework_order_id);
                if ($reworkOrder && in_array($reworkOrder->status, ['failed', 'cancelled'], true)) {
                    throw new InvalidArgumentException("Cannot issue material: Rework order {$reworkOrder->rework_number} is {$reworkOrder->status}.");
                }
            }

            $sameProductItems = ProductionRequisitionSlipItem::where('production_requisition_slip_id', $slip->id)
                ->where('product_id', $item->product_id)
                ->get();

            $resolvedWarehouseId = $warehouseId ?: ($item->warehouse_id ?? Warehouse::where('tenant_id', $tenantId)->orderByDesc('is_default')->first()?->id);
            if (!$resolvedWarehouseId) {
                throw new InvalidArgumentException('No warehouse resolved for material issue.');
            }

            $totalPlanned = (float) $sameProductItems->sum('quantity_planned');
            $totalIssued = (float) $sameProductItems->sum('quantity_issued');
            $totalReserved = (float) $sameProductItems->sum('quantity_reserved');
            $totalRemainingToIssue = max(0.0, $totalPlanned - $totalIssued);

            if ($quantity > $totalRemainingToIssue) {
                throw new InvalidArgumentException("Cannot issue more than the remaining planned quantity ({$totalRemainingToIssue}).");
            }

            $availableQty = StockService::getAvailableStock($item->product_id, $resolvedWarehouseId);
            $maxAllowed = $totalReserved + $availableQty;
            if ($quantity > $maxAllowed) {
                throw new InvalidArgumentException("Cannot issue {$quantity} units. Only {$maxAllowed} units are available.");
            }

            if ($slip->isMaintenance()) {
                $stockTxn = StockService::recordOutflow(
                    $tenantId,
                    $item->product_id,
                    $resolvedWarehouseId,
                    $quantity,
                    'MaintenanceWorkOrder',
                    $slip->maintenance_work_order_id
                );

                // Sequentially allocate issue quantity across matching items of this product
                $remIssue = $quantity;
                foreach ($sameProductItems as $pItem) {
                    if ($remIssue <= 0) break;

                    $pRemaining = max(0.0, (float)$pItem->quantity_planned - (float)$pItem->quantity_issued);
                    if ($pRemaining > 0) {
                        $alloc = min($remIssue, $pRemaining);

                        $qtyFromRes = min($alloc, (float)$pItem->quantity_reserved);
                        $pItem->quantity_reserved -= $qtyFromRes;
                        $pItem->quantity_issued += $alloc;
                        $pItem->save();

                        $remIssue -= $alloc;
                    }
                }

                // Sync to ProductionMaintenanceWorkOrderSpare
                $spare = ProductionMaintenanceWorkOrderSpare::where('tenant_id', $tenantId)
                    ->where('production_requisition_slip_item_id', $item->id)
                    ->first();

                if (!$spare) {
                    $spare = ProductionMaintenanceWorkOrderSpare::where('tenant_id', $tenantId)
                        ->where('maintenance_work_order_id', $slip->maintenance_work_order_id)
                        ->where('product_id', $item->product_id)
                        ->first();
                }

                $unitCost  = (float) $stockTxn->unit_cost;
                $totalCost = (float) ($stockTxn->total_cost ?? $stockTxn->total_value);

                if ($spare) {
                    $newIssuedQty = (float) $spare->issued_qty + $quantity;
                    $newTotalCost = (float) $spare->total_cost + $totalCost;
                    $newUnitCost  = $newIssuedQty > 0 ? round($newTotalCost / $newIssuedQty, 2) : $unitCost;

                    $spare->update([
                        'warehouse_id'         => $resolvedWarehouseId,
                        'issued_qty'           => $newIssuedQty,
                        'unit_cost'            => $newUnitCost,
                        'total_cost'           => $newTotalCost,
                        'stock_transaction_id' => $stockTxn->id,
                    ]);
                }

                // Recalculate Maintenance Work Order costs
                $wo = ProductionMaintenanceWorkOrder::find($slip->maintenance_work_order_id);
                if ($wo) {
                    $sumSparesCost = (float) ProductionMaintenanceWorkOrderSpare::where('tenant_id', $tenantId)
                        ->where('maintenance_work_order_id', $wo->id)
                        ->sum('total_cost');

                    $wo->update([
                        'spare_parts_cost' => $sumSparesCost,
                        'total_cost'       => round((float) $wo->mechanic_cost + $sumSparesCost + (float)($wo->additional_cost ?? 0.0), 2),
                    ]);

                    app(MaintenanceWorkOrderLogService::class)->recordSpareIssued(
                        $wo,
                        $item->product_id,
                        $resolvedWarehouseId,
                        $quantity,
                        $totalCost,
                        auth()->id() ?: 1
                    );
                }

                $this->updateSlipStatus($slip);

                return $quantity;
            }

            $stockTxn = StockService::recordOutflow(
                $tenantId,
                $item->product_id,
                $resolvedWarehouseId,
                $quantity,
                $slip->isRework() ? 'ReworkOrder' : 'Production Order',
                $slip->isRework() ? $slip->rework_order_id : $slip->production_order_id
            );

            // Sequentially allocate issue quantity across matching items of this product
            $remIssue = $quantity;
            foreach ($sameProductItems as $pItem) {
                if ($remIssue <= 0) break;

                $pRemaining = max(0.0, (float)$pItem->quantity_planned - (float)$pItem->quantity_issued);
                if ($pRemaining > 0) {
                    $alloc = min($remIssue, $pRemaining);

                    $qtyFromRes = min($alloc, (float)$pItem->quantity_reserved);
                    $pItem->quantity_reserved -= $qtyFromRes;
                    $pItem->quantity_issued += $alloc;
                    $pItem->save();

                    $remIssue -= $alloc;
                }
            }

            $poReservation = ProductionOrderReservation::where('tenant_id', $tenantId)
                ->where('production_order_id', $slip->production_order_id)
                ->where('product_id', $item->product_id)
                ->where('warehouse_id', $resolvedWarehouseId)
                ->first();

            if (!$poReservation) {
                $poReservation = ProductionOrderReservation::where('tenant_id', $tenantId)
                    ->where('production_order_id', $slip->production_order_id)
                    ->where('product_id', $item->product_id)
                    ->first();
            }

            $companyId = $slip->company_id ?? $slip->order?->company_id ?? company_id() ?? app(\App\Core\Company\CompanyContext::class)->id();
            $branchId  = $slip->branch_id ?? $slip->order?->branch_id ?? branch_id() ?? app(\App\Core\Branch\BranchContext::class)->id();

            $issueType = $slip->isRework()
                ? 'rework'
                : (in_array($item->line_type ?? $slip->slip_type ?? 'planned', ['ad_hoc', 'scrap_replacement', 'replenishment'], true) ? 'additional' : 'standard');

            $issueId = DB::table('production_order_issues')->insertGetId([
                'tenant_id'                => $tenantId,
                'company_id'               => $companyId,
                'branch_id'                => $branchId,
                'production_order_id'      => $slip->production_order_id,
                'reservation_id'           => $poReservation?->id,
                'requisition_slip_item_id' => $item->id,
                'rework_order_id'          => $slip->rework_order_id,
                'rework_operation_id'      => $item->rework_operation_id,
                'product_id'               => $item->product_id,
                'warehouse_id'             => $resolvedWarehouseId,
                'quantity_issued'          => $quantity,
                'issue_type'               => $issueType,
                'issued_at'                => now(),
                'issued_by'                => auth()->id() ?: 1,
                'remarks'                  => $remarks,
                'created_at'               => now(),
                'updated_at'               => now(),
            ]);

            if ($stockTxn) {
                \App\Domains\Production\Models\ProductionOrderIssueBatch::create([
                    'tenant_id'                 => $tenantId,
                    'company_id'                => $companyId,
                    'branch_id'                 => $branchId,
                    'production_order_issue_id' => $issueId,
                    'inventory_batch_id'        => $stockTxn->batch_id,
                    'quantity'                  => $quantity,
                    'stock_transaction_id'      => $stockTxn->id,
                ]);
            }

            // Resolve actual issued material cost (StockTransaction uses total_value, not total_cost)
            $itemCost = (float) ($stockTxn?->total_value ?? 0.0);
            if ($itemCost <= 0.0) {
                $unitCost = (float) ($stockTxn?->unit_cost ?? 0.0);
                if ($unitCost <= 0.0) {
                    $prod = \App\Domains\Inventory\Models\Product::find($item->product_id);
                    $unitCost = (float) ($prod?->unit_cost ?? $prod?->cost_price ?? 0.0);
                }
                $itemCost = round($unitCost * $quantity, 4);
            }

            // Capitalize both normal and rework Store MR issues onto the parent production order's WIP.
            // Do NOT add issued material cost to $rework->actual_cost: rework only counts material actually CONSUMED.
            if ($slip->production_order_id && $itemCost > 0) {
                app(\App\Domains\Production\Services\ProductionWipService::class)->addMaterialCost((int) $slip->production_order_id, $itemCost);
            }

            if ($poReservation) {
                $poReservation->increment('quantity_issued', $quantity);
                $poReservation->decrement('quantity_reserved', min($quantity, $poReservation->quantity_reserved));
            }

            $this->updateSlipStatus($slip);

            return $quantity;
        });
    }

    public function createPurchaseRequisition(int $tenantId, int $itemId, ?int $warehouseId, ?string $notes): PurchaseRequisition
    {
        return DB::transaction(function () use ($tenantId, $itemId, $warehouseId, $notes) {
            $item = ProductionRequisitionSlipItem::findOrFail($itemId);
            $slip = $item->slip;

            $remainingToIssue = max(0.0, (float) $item->quantity_planned - (float) $item->quantity_issued);
            $shortageQty = max(0.0, $remainingToIssue - (float) $item->quantity_reserved);

            if ($shortageQty <= 0) {
                throw new InvalidArgumentException('No un-issued remaining quantity for this item.');
            }

            $year = now()->format('Y');
            $prefix = "PR-{$year}-";
            $lastPr = PurchaseRequisition::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('requisition_number', 'like', "{$prefix}%")
                ->orderBy('id', 'desc')
                ->first();

            $nextNum = 1;
            if ($lastPr) {
                $lastNumStr = str_replace($prefix, '', $lastPr->requisition_number);
                $nextNum = ((int) $lastNumStr) + 1;
            }
            $requisitionNumber = $prefix . str_pad($nextNum, 6, '0', STR_PAD_LEFT);
            while (PurchaseRequisition::withoutGlobalScopes()->where('requisition_number', $requisitionNumber)->exists()) {
                $nextNum++;
                $requisitionNumber = $prefix . str_pad($nextNum, 6, '0', STR_PAD_LEFT);
            }

            $pr = PurchaseRequisition::create([
                'tenant_id'          => $tenantId,
                'company_id'         => company_id() ?? auth()->user()?->company_id,
                'branch_id'          => branch_id() ?? auth()->user()?->branch_id,
                'requisition_number' => $requisitionNumber,
                'requisition_date'   => now()->toDateString(),
                'status'             => 'Draft',
                'source_type'        => 'material_request',
                'source_id'          => $slip->id,
                'notes'              => $notes ?: 'Generated from Material Request #' . $slip->requisition_number,
                'requested_by'       => auth()->id() ?: 1,
            ]);

            PurchaseRequisitionItem::create([
                'purchase_requisition_id' => $pr->id,
                'tenant_id'               => $tenantId,
                'product_id'              => $item->product_id,
                'quantity'                => $shortageQty,
                'uom_id'                  => $item->uom_id,
                'warehouse_id'            => $warehouseId ?: $item->warehouse_id,
                'estimated_unit_cost'     => $item->product->unit_cost ?? 0.0,
                'notes'                   => "PR generated for shortage of {$item->product->name}",
            ]);

            return $pr;
        });
    }

    /**
     * Create a SINGLE Purchase Requisition with ALL selected items as line items.
     * Consolidates items by product_id so multiple items of the same product are merged.
     */
    public function createBulkPurchaseRequisition(int $tenantId, array $itemIds, ?int $warehouseId, ?string $notes): PurchaseRequisition
    {
        return DB::transaction(function () use ($tenantId, $itemIds, $warehouseId, $notes) {

            $groupedByProduct = [];
            $slip = null;

            foreach ($itemIds as $itemId) {
                $item = ProductionRequisitionSlipItem::with('product')->find((int) $itemId);
                if (!$item) continue;

                $slip = $slip ?? $item->slip;
                $resolvedWh = $warehouseId ?: $item->warehouse_id;

                $remainingToIssue = max(0.0, (float) $item->quantity_planned - (float) $item->quantity_issued);
                $shortageQty = max(0.0, $remainingToIssue - (float) $item->quantity_reserved);

                if ($shortageQty <= 0) {
                    continue;
                }

                $productId = $item->product_id;
                if (!isset($groupedByProduct[$productId])) {
                    $groupedByProduct[$productId] = [
                        'item' => $item,
                        'totalQty' => 0.0,
                        'resolvedWh' => $resolvedWh,
                    ];
                }

                $groupedByProduct[$productId]['totalQty'] += $shortageQty;
            }

            if (empty($groupedByProduct)) {
                throw new InvalidArgumentException('No items with remaining required quantity found for the selected items.');
            }

            // Generate single PR number
            $year   = now()->format('Y');
            $prefix = "PR-{$year}-";
            $lastPr = PurchaseRequisition::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('requisition_number', 'like', "{$prefix}%")
                ->orderBy('id', 'desc')
                ->first();

            $nextNum = $lastPr
                ? ((int) str_replace($prefix, '', $lastPr->requisition_number)) + 1
                : 1;

            $requisitionNumber = $prefix . str_pad($nextNum, 6, '0', STR_PAD_LEFT);
            while (PurchaseRequisition::withoutGlobalScopes()->where('requisition_number', $requisitionNumber)->exists()) {
                $nextNum++;
                $requisitionNumber = $prefix . str_pad($nextNum, 6, '0', STR_PAD_LEFT);
            }

            // Create ONE PR
            $pr = PurchaseRequisition::create([
                'tenant_id'          => $tenantId,
                'company_id'         => company_id() ?? auth()->user()?->company_id,
                'branch_id'          => branch_id() ?? auth()->user()?->branch_id,
                'requisition_number' => $requisitionNumber,
                'requisition_date'   => now()->toDateString(),
                'status'             => 'Draft',
                'source_type'        => 'material_request',
                'source_id'          => $slip?->id,
                'notes'              => $notes ?: 'Bulk PR from Material Request #' . ($slip?->requisition_number ?? ''),
                'requested_by'       => auth()->id() ?: 1,
            ]);

            // Add consolidated PR line items by product
            foreach ($groupedByProduct as $productId => $group) {
                PurchaseRequisitionItem::create([
                    'purchase_requisition_id' => $pr->id,
                    'tenant_id'               => $tenantId,
                    'product_id'              => $productId,
                    'quantity'                => $group['totalQty'],
                    'uom_id'                  => $group['item']->uom_id,
                    'warehouse_id'            => $group['resolvedWh'],
                    'estimated_unit_cost'     => $group['item']->product?->unit_cost ?? 0.0,
                    'notes'                   => "Consolidated PR for {$group['item']->product?->name}",
                ]);
            }

            return $pr;
        });
    }


    public function updateSlipStatus(ProductionRequisitionSlip $slip): void
    {
        $items = $slip->items;
        if ($items->isEmpty()) {
            return;
        }

        $allIssued = true;
        $anyIssued = false;
        $allReservedOrIssued = true;
        $anyReserved = false;

        foreach ($items as $item) {
            $planned  = (float) $item->quantity_planned;
            $issued   = (float) $item->quantity_issued;
            $reserved = (float) $item->quantity_reserved;

            if ($issued < $planned) {
                $allIssued = false;
            }
            if ($issued > 0) {
                $anyIssued = true;
            }
            if (($issued + $reserved) < $planned) {
                $allReservedOrIssued = false;
            }
            if ($reserved > 0) {
                $anyReserved = true;
            }
        }

        if ($allIssued) {
            $slip->status = 'Fully Issued';
        } elseif ($anyIssued || $allReservedOrIssued) {
            $slip->status = 'Partially Issued';
        } elseif ($anyReserved) {
            $slip->status = 'Reserved';
        } else {
            $slip->status = 'Pending';
        }

        $slip->save();
    }
}
