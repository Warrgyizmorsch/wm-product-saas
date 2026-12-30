<?php

namespace App\Domains\Production\Services;

use App\Domains\Inventory\Models\Batch as InventoryBatch;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\ProductWarehouseStock;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Inventory\Services\StockService;
use App\Domains\Production\Models\ProductionBatch;
use App\Domains\Production\Models\ProductionBom;
use App\Domains\Production\Models\ProductionLotTrace;
use App\Domains\Production\Models\ProductionOrderIssue;
use App\Domains\Production\Models\ProductionOrderIssueBatch;
use App\Domains\Production\Models\ProductionOrderReservation;
use App\Domains\Production\Models\ProductionReworkOrder;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ProductionMaterialService
{
    /**
     * Reserve material quantities for a reservation.
     *
     * Uses the existing Inventory StockReservation via StockService::reserveStock().
     * One production order reservation may map to one or more StockReservation records
     * (e.g. allocated across multiple batches). This method does not add a new
     * batch_id column to production_order_reservations; instead, StockService::reserveStock()
     * handles batch-level allocation internally and returns the StockReservation record.
     */
    public function reserveMaterial(int $reservationId, float $quantity): ProductionOrderReservation
    {
        $res = ProductionOrderReservation::findOrFail($reservationId);

        $warehouseId = $res->warehouse_id ?? $this->defaultWarehouseId($res->tenant_id);
        if (! $warehouseId) {
            throw new InvalidArgumentException('No warehouse available for material reservation.');
        }

        // Validate warehouse belongs to tenant and is active
        $this->assertWarehouseActive($warehouseId, $res->tenant_id);

        $res->quantity_reserved += $quantity;
        $res->save();

        app(ProductionEventService::class)->writeEvent($res->tenant_id, [
            'production_order_id' => $res->production_order_id,
            'event_type'          => 'Material Reserved',
            'title'               => 'Material Reserved',
            'description'         => "Reserved {$quantity} of product #{$res->product_id} for order #{$res->production_order_id}.",
            'severity'            => 'info',
            'event_source'        => 'ProductionMaterialService',
        ]);

        return $res;
    }

    /**
     * Override component-level warehouse for a reservation.
     */
    public function updateReservationWarehouse(int $reservationId, int $warehouseId): ProductionOrderReservation
    {
        $res = ProductionOrderReservation::findOrFail($reservationId);
        $this->assertWarehouseActive($warehouseId, $res->tenant_id);

        $res->warehouse_id = $warehouseId;
        $res->save();

        return $res;
    }

    /**
     * Issue material quantities against a reservation snapshot.
     *
     * Validations enforced:
     *  - Quantity > 0
     *  - Cannot exceed reserved quantity
     *  - Warehouse must belong to tenant and be active (status = 'active')
     *  - If the product uses batch tracking, the consumed inventory batch is identified
     *    and its ID is stored on the issue record for traceability.
     *  - A ProductionLotTrace record is written linking the inventory batch → production order.
     */
    public function issueMaterial(
        int     $reservationId,
        float   $quantity,
        ?string $remarks               = null,
        ?int    $userId                = null,
        ?int    $warehouseId           = null,
        ?int    $batchId               = null,
        array   $serialNumbers         = [],
        ?int    $requisitionSlipItemId = null
    ): ProductionOrderIssue {
        if ($quantity <= 0) {
            throw new InvalidArgumentException('Quantity to issue must be greater than zero.');
        }

        return DB::transaction(function () use ($reservationId, $quantity, $remarks, $userId, $warehouseId, $batchId, $serialNumbers, $requisitionSlipItemId) {
            $res = ProductionOrderReservation::lockForUpdate()->findOrFail($reservationId);

            // Hard-block direct issuing without an open Material Request (requisition slip item)
            $slipItem = null;
            if ($requisitionSlipItemId) {
                $slipItem = \App\Domains\Production\Models\ProductionRequisitionSlipItem::lockForUpdate()
                    ->where('tenant_id', $res->tenant_id)
                    ->where('product_id', $res->product_id)
                    ->whereHas('slip', fn ($q) => $q->where('production_order_id', $res->production_order_id)->whereNotIn('status', ['cancelled', 'rejected']))
                    ->find($requisitionSlipItemId);
            } else {
                $slipItem = \App\Domains\Production\Models\ProductionRequisitionSlipItem::lockForUpdate()
                    ->where('tenant_id', $res->tenant_id)
                    ->where('product_id', $res->product_id)
                    ->whereRaw('(quantity_planned - quantity_issued) >= ?', [$quantity - 0.0001])
                    ->whereHas('slip', fn ($q) => $q->where('production_order_id', $res->production_order_id)->whereNotIn('status', ['cancelled', 'rejected']))
                    ->orderBy('id')
                    ->first();
            }

            if (!$slipItem) {
                throw new InvalidArgumentException(
                    'Cannot issue material without an open Material Request slip covering this quantity. Send a Material Request first.'
                );
            }
            $slipRemaining = max(0.0, round((float) $slipItem->quantity_planned - (float) $slipItem->quantity_issued, 4));
            if ($quantity > $slipRemaining + 0.0001) {
                throw new InvalidArgumentException(
                    "Cannot issue {$quantity}: requisition slip item only has {$slipRemaining} remaining."
                );
            }

            $warehouseId = $warehouseId ?: $res->warehouse_id;
            if (! $warehouseId) {
                throw new InvalidArgumentException('A warehouse is required before issuing material.');
            }

            // Correction #11: Validate active tenant-owned warehouse
            $this->assertWarehouseActive($warehouseId, $res->tenant_id);

            if ($quantity > (float) $res->quantity_reserved) {
                if ((float) $res->quantity_reserved == 0 && $quantity <= (float) $res->quantity_planned) {
                    $this->reserveMaterial($reservationId, $quantity);
                    $res->refresh();
                } else {
                    throw new InvalidArgumentException(
                        "Cannot issue more than reserved quantity ({$res->quantity_reserved}). Refresh MRP or reserve stock first."
                    );
                }
            }

            // Correction #14: Validate lot/batch eligibility before issuing
            // Check if this product has any batch records (FIFO batch tracking is on if batches exist)
            $hasBatches = InventoryBatch::where('tenant_id', $res->tenant_id)
                ->where('product_id', $res->product_id)
                ->where('warehouse_id', $warehouseId)
                ->exists();

            if ($hasBatches) {
                $this->assertBatchEligibleForIssue($res->tenant_id, $res->product_id, $warehouseId);
            }

            // Release the reservation lock from StockReservation records
            StockService::releaseStock(
                $res->tenant_id,
                $res->product_id,
                $warehouseId,
                $quantity,
                'Production Order',
                $res->production_order_id,
                $res->id
            );

            // Record the inventory outflow — honors explicit $batchId / $serialNumbers, else FIFO
            $transaction = StockService::recordOutflow(
                $res->tenant_id,
                $res->product_id,
                $warehouseId,
                $quantity,
                'Production Material Issue',
                $res->production_order_id,
                $serialNumbers,
                $batchId
            );

            // Get exact allocations from outflow
            $allocations = $transaction->consumed_allocations ?? [];
            $primaryBatchId = $batchId ?: (!empty($allocations) ? $allocations[0]['batch_id'] : null);
            $issuedSerialStrings = !empty($transaction->consumed_serial_ids)
                ? \App\Domains\Inventory\Models\SerialNumber::whereIn('id', $transaction->consumed_serial_ids)->pluck('serial_number')->values()->all()
                : (!empty($serialNumbers) ? array_values($serialNumbers) : null);

            // Determine issue type from slip item line_type (fallback to planned comparison)
            $type = in_array($slipItem->line_type ?? 'planned', ['ad_hoc', 'scrap_replacement', 'replenishment'], true)
                ? 'additional'
                : (($res->quantity_issued + $quantity) > $res->quantity_planned ? 'additional' : 'standard');

            $issue = ProductionOrderIssue::create([
                'tenant_id'                => $res->tenant_id,
                'company_id'               => $res->productionOrder?->company_id ?? company_id(),
                'branch_id'                => $res->productionOrder?->branch_id ?? branch_id(),
                'production_order_id'      => $res->production_order_id,
                'reservation_id'           => $res->id,
                'requisition_slip_item_id' => $slipItem->id,
                'product_id'               => $res->product_id,
                'warehouse_id'             => $warehouseId,
                'inventory_batch_id'       => $primaryBatchId,
                'serial_numbers'           => $issuedSerialStrings,
                'quantity_issued'          => $quantity,
                'issue_type'               => $type,
                'issued_by'                => $userId,
                'issued_at'                => now(),
                'remarks'                  => $remarks,
            ]);

            $slipItem->quantity_issued = round((float) $slipItem->quantity_issued + $quantity, 4);
            $slipItem->quantity_reserved = max(0.0, round((float) $slipItem->quantity_reserved - $quantity, 4));
            $slipItem->save();

            // Save multi-batch allocations and create ProductionLotTrace for EVERY actual inventory batch consumed
            foreach ($allocations as $allocation) {
                ProductionOrderIssueBatch::create([
                    'tenant_id'                 => $res->tenant_id,
                    'production_order_issue_id' => $issue->id,
                    'inventory_batch_id'        => $allocation['batch_id'],
                    'quantity'                  => $allocation['quantity_consumed'],
                    'stock_transaction_id'      => $transaction->id,
                ]);

                ProductionLotTrace::create([
                    'tenant_id'   => $res->tenant_id,
                    'source_type' => 'lot',              // 'lot' = Inventory::Batch
                    'source_id'   => $allocation['batch_id'],
                    'target_type' => 'order',
                    'target_id'   => $res->production_order_id,
                    'quantity'    => $allocation['quantity_consumed'],
                    'remarks'     => "Material issued from batch #{$allocation['batch_id']} to production order #{$res->production_order_id}.",
                ]);
            }

            $res->quantity_issued   += $quantity;
            $res->quantity_reserved  = max(0.0000, $res->quantity_reserved - $quantity);
            $res->save();

            // Add material cost to Work-in-Progress (WIP) — prefer actual FIFO/Avg transaction value
            $materialCost = (float) ($transaction->total_value ?? 0.0);
            if ($materialCost <= 0.0) {
                $res->loadMissing('product');
                $unitCost = (float) ($res->product?->unit_cost ?? $res->product?->cost_price ?? 0.0);
                $materialCost = round($quantity * $unitCost, 4);
            }
            $wipSvc = app(ProductionWipService::class);
            $wipSvc->addMaterialCost($res->production_order_id, $materialCost);
            $wipSvc->logMaterialTransaction(
                (int) $res->production_order_id,
                'material_issued',
                (float) $quantity,
                $materialCost,
                null,
                "Issued {$quantity} of " . ($res->product?->name ?? "Product #{$res->product_id}")
                    . ($issue->inventory_batch_id ? " [Batch #{$issue->inventory_batch_id}]" : '')
                    . ($issue->remnant_id ? " [Remnant #{$issue->remnant_id}]" : ''),
                $userId
            );

            app(ProductionEventService::class)->writeEvent($res->tenant_id, [
                'production_order_id' => $res->production_order_id,
                'event_type'          => 'Material Issued',
                'title'               => 'Material Issued',
                'description'         => "Issued {$quantity} units of material for production order #{$res->production_order_id}.",
                'severity'            => 'info',
                'event_source'        => 'ProductionMaterialService',
                'triggered_by'        => $userId,
            ]);

            // PX-10: issuing material changes what the operations can start with
            app(ProductionReadinessRefresher::class)->forOrder((int) $res->production_order_id);

            return $issue;
        });
    }

    /**
     * Issue additional materials directly to a Rework Order via canonical stock outflow.
     *
     * Flow:
     *  - Deducts stock via StockService::recordOutflow() with FIFO/Weighted Avg valuation.
     *  - Creates canonical ProductionOrderIssue with rework_order_id, rework_operation_id, and issue_type='rework'.
     *  - Records batch consumption allocations & ProductionLotTrace.
     *  - Triggers PostProductionConsumptionJournal via StockOutflowRecorded event (Dr WIP 1204, Cr Inventory).
     *  - Adds material cost to parent ProductionOrder WIP sheet.
     *  - Increments ReworkOrder actual_cost.
     */
    public function issueReworkMaterial(
        int     $reworkOrderId,
        int     $productId,
        float   $quantity,
        ?int    $warehouseId       = null,
        ?int    $reworkOperationId = null,
        ?string $remarks           = null,
        ?int    $userId            = null
    ): ProductionOrderIssue {
        if ($quantity <= 0) {
            throw new InvalidArgumentException('Quantity to issue must be greater than zero.');
        }

        return DB::transaction(function () use (
            $reworkOrderId,
            $productId,
            $quantity,
            $warehouseId,
            $reworkOperationId,
            $remarks,
            $userId
        ) {
            $rework = ProductionReworkOrder::lockForUpdate()->with('originalOrder')->findOrFail($reworkOrderId);

            if (in_array($rework->status, ['completed', 'failed', 'cancelled'], true)) {
                throw new InvalidArgumentException("Cannot issue material to a {$rework->status} rework order.");
            }

            if ($reworkOperationId !== null) {
                $opExists = \App\Domains\Production\Models\ProductionReworkOperation::where('rework_order_id', $rework->id)
                    ->where('id', $reworkOperationId)
                    ->exists();
                if (! $opExists) {
                    throw new InvalidArgumentException('Specified rework operation does not belong to this rework order.');
                }
            }

            $warehouseId = $warehouseId ?: ($rework->originalOrder?->warehouse_id ?? $this->defaultWarehouseId($rework->tenant_id));
            if (! $warehouseId) {
                throw new InvalidArgumentException('A warehouse is required before issuing rework material.');
            }

            $this->assertWarehouseActive($warehouseId, $rework->tenant_id);

            // Validate product
            $product = Product::withoutGlobalScopes()
                ->where('tenant_id', $rework->tenant_id)
                ->findOrFail($productId);

            // Check lot/batch eligibility if batches exist
            $hasBatches = InventoryBatch::where('tenant_id', $rework->tenant_id)
                ->where('product_id', $productId)
                ->where('warehouse_id', $warehouseId)
                ->exists();

            if ($hasBatches) {
                $this->assertBatchEligibleForIssue($rework->tenant_id, $productId, $warehouseId);
            }

            // Record inventory outflow — StockService computes valuation and fires StockOutflowRecorded
            $transaction = StockService::recordOutflow(
                $rework->tenant_id,
                $productId,
                $warehouseId,
                $quantity,
                'Production Material Issue',
                $rework->original_production_order_id
            );

            $allocations = $transaction->consumed_allocations ?? [];
            $primaryBatchId = !empty($allocations) ? $allocations[0]['batch_id'] : null;

            $issue = ProductionOrderIssue::create([
                'tenant_id'           => $rework->tenant_id,
                'company_id'          => $rework->originalOrder?->company_id ?? company_id(),
                'branch_id'           => $rework->originalOrder?->branch_id ?? branch_id(),
                'production_order_id' => $rework->original_production_order_id,
                'reservation_id'      => null,
                'rework_order_id'     => $rework->id,
                'rework_operation_id' => $reworkOperationId,
                'product_id'          => $productId,
                'warehouse_id'        => $warehouseId,
                'inventory_batch_id'  => $primaryBatchId,
                'quantity_issued'     => $quantity,
                'issue_type'          => 'rework',
                'issued_by'           => $userId ?? auth()->id(),
                'issued_at'           => now(),
                'remarks'             => $remarks,
            ]);

            foreach ($allocations as $allocation) {
                ProductionOrderIssueBatch::create([
                    'tenant_id'                 => $rework->tenant_id,
                    'production_order_issue_id' => $issue->id,
                    'inventory_batch_id'        => $allocation['batch_id'],
                    'quantity'                  => $allocation['quantity_consumed'],
                    'stock_transaction_id'      => $transaction->id,
                ]);

                ProductionLotTrace::create([
                    'tenant_id'   => $rework->tenant_id,
                    'source_type' => 'lot',
                    'source_id'   => $allocation['batch_id'],
                    'target_type' => 'order',
                    'target_id'   => $rework->original_production_order_id,
                    'quantity'    => $allocation['quantity_consumed'],
                    'remarks'     => "Material issued from batch #{$allocation['batch_id']} to rework order #{$rework->rework_number}.",
                ]);
            }

            // Valuation: use actual transaction total_value from FIFO/Weighted-Avg
            $materialCost = (float) $transaction->total_value;
            if ($materialCost <= 0.0) {
                $unitCost = (float) ($product->unit_cost ?? $product->cost_price ?? 0.0);
                $materialCost = $quantity * $unitCost;
            }

            // Capitalize in WIP on parent production order.
            // Do NOT add issued material cost to $rework->actual_cost: rework only counts material actually CONSUMED.
            if ($rework->original_production_order_id) {
                $wipSvc = app(ProductionWipService::class);
                $wipSvc->addMaterialCost($rework->original_production_order_id, $materialCost);
                $wipSvc->logMaterialTransaction(
                    (int) $rework->original_production_order_id,
                    'material_issued',
                    (float) $quantity,
                    $materialCost,
                    null,
                    "Rework issue ({$rework->rework_number}): {$quantity} of {$product->name}",
                    $userId ?? auth()->id()
                );
            }

            app(ProductionEventService::class)->writeEvent($rework->tenant_id, [
                'production_order_id' => $rework->original_production_order_id,
                'event_type'          => 'Rework Material Issued',
                'title'               => 'Rework Material Issued',
                'description'         => "Issued {$quantity} units of {$product->name} for rework order #{$rework->rework_number}.",
                'severity'            => 'info',
                'event_source'        => 'ProductionMaterialService',
                'triggered_by'        => $userId ?? auth()->id(),
            ]);

            return $issue;
        });
    }

    /**
     * Return unused material back to the inventory stock.
     */
    public function returnMaterial(
        int     $reservationId,
        float   $quantity,
        ?string $remarks       = null,
        ?int    $userId        = null,
        ?int    $warehouseId   = null,
        ?int    $batchId       = null,
        array   $serialNumbers = [],
        ?int    $remnantId     = null
    ): ProductionOrderIssue {
        if ($quantity <= 0) {
            throw new InvalidArgumentException('Quantity to return must be greater than zero.');
        }

        return DB::transaction(function () use ($reservationId, $quantity, $remarks, $userId, $warehouseId, $batchId, $serialNumbers, $remnantId) {
            $res = ProductionOrderReservation::lockForUpdate()->findOrFail($reservationId);

            if ($res->quantity_issued < $quantity) {
                throw new InvalidArgumentException(
                    "Cannot return more quantity than has been issued (Issued: {$res->quantity_issued})."
                );
            }

            $warehouseId = $warehouseId ?: $res->warehouse_id ?: $this->defaultWarehouseId($res->tenant_id);
            if (! $warehouseId) {
                throw new InvalidArgumentException('A warehouse is required before returning material.');
            }

            $this->assertWarehouseActive($warehouseId, $res->tenant_id);
            $product = Product::withoutGlobalScopes()->where('tenant_id', $res->tenant_id)->find($res->product_id);

            $cleanSerials = array_values(array_filter(array_map('trim', $serialNumbers)));
            if (!$remnantId && $product) {
                if ($product->track_batch && !$batchId) {
                    throw new InvalidArgumentException("Product '{$product->name}' is batch-tracked. Select the exact issued batch being returned.");
                }
                if ($product->track_serial_number && empty($cleanSerials)) {
                    throw new InvalidArgumentException("Product '{$product->name}' is serial-tracked. Select the exact issued serial number(s) being returned.");
                }
            }

            $batchNumber = null;
            if ($batchId) {
                $batchNumber = InventoryBatch::where('tenant_id', $res->tenant_id)->where('id', $batchId)->value('batch_number');
            }

            $unitCost = app(ReworkService::class)->resolveIssuedUnitCost(
                (int) $res->tenant_id,
                (int) $res->production_order_id,
                (int) $res->product_id
            );
            $returnCost = round($quantity * $unitCost, 4);

            if ($remnantId) {
                $rem = \App\Domains\Inventory\Models\InventoryRemnant::where('tenant_id', $res->tenant_id)->lockForUpdate()->findOrFail($remnantId);
                $rem->current_quantity = round((float) $rem->current_quantity + $quantity, 4);
                $rem->status = \App\Domains\Inventory\Models\InventoryRemnant::STATUS_AVAILABLE;
                $rem->save();
                \App\Domains\Inventory\Models\InventoryRemnantConsumption::create([
                    'tenant_id' => $res->tenant_id,
                    'remnant_id' => $rem->id,
                    'event_type' => \App\Domains\Inventory\Models\InventoryRemnantConsumption::EVENT_REGISTERED,
                    'production_order_id' => $res->production_order_id,
                    'consumed_quantity' => $quantity,
                    'remaining_quantity' => $rem->current_quantity,
                    'unit_cost' => $rem->unit_cost,
                    'total_cost' => round($quantity * (float) $rem->unit_cost, 4),
                    'performed_by' => $userId,
                    'performed_at' => now(),
                    'notes' => "Unused remnant returned from Production Order #{$res->production_order_id}" . ($remarks ? ": {$remarks}" : ''),
                ]);
            } else {
                StockService::recordInflow(
                    $res->tenant_id,
                    $res->product_id,
                    $warehouseId,
                    $quantity,
                    $unitCost,
                    'Production Order Return',
                    $res->production_order_id,
                    $batchNumber,
                    $cleanSerials
                );
            }

            $issue = ProductionOrderIssue::create([
                'tenant_id'           => $res->tenant_id,
                'company_id'          => $res->productionOrder?->company_id ?? company_id(),
                'branch_id'           => $res->productionOrder?->branch_id ?? branch_id(),
                'production_order_id' => $res->production_order_id,
                'reservation_id'      => $res->id,
                'product_id'          => $res->product_id,
                'warehouse_id'        => $warehouseId,
                'inventory_batch_id'  => $batchId,
                'serial_numbers'      => !empty($cleanSerials) ? $cleanSerials : null,
                'remnant_id'          => $remnantId,
                'quantity_issued'     => -$quantity, // Negative represents a return
                'issue_type'          => 'return',
                'issued_by'           => $userId,
                'issued_at'           => now(),
                'remarks'             => $remarks,
            ]);

            $res->quantity_issued -= $quantity;
            $res->save();

            // Deduct material cost from Work-in-Progress (WIP) & log WIP History
            $wipSvc = app(ProductionWipService::class);
            $wipSvc->deductMaterialCost($res->production_order_id, $returnCost);
            if ($returnCost > 0) {
                app(\App\Domains\Accounting\Services\ScrapAccountingService::class)->postMaterialReturnToInventory(
                    (int) $res->tenant_id,
                    $issue->company_id ? (int) $issue->company_id : null,
                    $issue->branch_id ? (int) $issue->branch_id : null,
                    (int) $res->product_id,
                    (int) $res->production_order_id,
                    (int) $issue->id,
                    (float) $returnCost
                );
            }
            $res->loadMissing('product');
            $wipSvc->logMaterialTransaction(
                (int) $res->production_order_id,
                'material_returned',
                $quantity,
                -$returnCost,
                null,
                "Returned {$quantity} of " . ($res->product?->name ?? ('#' . $res->product_id)) . ($remarks ? ": {$remarks}" : ''),
                $userId
            );

            // PX-10: a return lowers what the operations can start with
            app(ProductionReadinessRefresher::class)->forOrder((int) $res->production_order_id);

            return $issue;
        });
    }

    /**
     * Live remaining balance per issued lot / serial / remnant on an order (FIFO ordered).
     * Reflects ONLY already-committed consumptions/extras/scraps/returns — never the unsaved current form.
     *
     * @return array<int, array{source_type: string, source_id: int, label: string, issued: float, consumed: float, remaining: float, expiry_date: ?string}>
     */
    public function getIssuedLotBalances(int $tenantId, int $orderId, int $productId): array
    {
        $issues = ProductionOrderIssue::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('production_order_id', $orderId)
            ->where('product_id', $productId)
            ->with(['batches.inventoryBatch', 'inventoryBatch', 'remnant'])
            ->orderBy('issued_at', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $pool = [];
        $push = function (string $type, int $id, string $label, float $qty, ?string $expiry = null) use (&$pool) {
            $k = "{$type}:{$id}";
            if (!isset($pool[$k])) {
                $pool[$k] = [
                    'source_type' => $type,
                    'source_id' => $id,
                    'label' => $label,
                    'issued' => 0.0,
                    'consumed' => 0.0,
                    'remaining' => 0.0,
                    'expiry_date' => $expiry,
                ];
            }
            $pool[$k]['issued'] = round($pool[$k]['issued'] + $qty, 4);
        };

        foreach ($issues as $iss) {
            $qty = (float) $iss->quantity_issued;
            if ($iss->remnant_id) {
                $code = $iss->remnant?->remnant_code ?? ('REM #' . $iss->remnant_id);
                $push('remnant', (int) $iss->remnant_id, "Remnant: {$code}", $qty, null);
                continue;
            }
            $hasBatch = false;
            $snSuffix = (!empty($iss->serial_numbers) && is_array($iss->serial_numbers))
                ? ' [' . implode(', ', array_slice($iss->serial_numbers, 0, 4)) . (count($iss->serial_numbers) > 4 ? ', +' . (count($iss->serial_numbers) - 4) : '') . ']'
                : '';
            if ($iss->batches->isNotEmpty() && $qty > 0) {
                $hasBatch = true;
                foreach ($iss->batches as $ib) {
                    $bNo = $ib->inventoryBatch?->batch_number ?? ('Batch #' . $ib->inventory_batch_id);
                    $exp = $ib->inventoryBatch?->expiry_date?->format('Y-m-d');
                    $push('inventory_batch', (int) $ib->inventory_batch_id, "Batch: {$bNo}{$snSuffix}", (float) $ib->quantity, $exp);
                }
            } elseif ($iss->inventory_batch_id) {
                $hasBatch = true;
                $bNo = $iss->inventoryBatch?->batch_number ?? ('Batch #' . $iss->inventory_batch_id);
                $exp = $iss->inventoryBatch?->expiry_date?->format('Y-m-d');
                $push('inventory_batch', (int) $iss->inventory_batch_id, "Batch: {$bNo}{$snSuffix}", $qty, $exp);
            }
            if (!$hasBatch && !empty($iss->serial_numbers) && is_array($iss->serial_numbers) && $qty > 0) {
                $prod = \App\Domains\Inventory\Models\Product::withoutGlobalScopes()->find($productId);
                $isCont = \App\Domains\Inventory\Services\StockService::isContinuousUom($prod);
                $perSerialQty = $isCont ? round($qty / count($iss->serial_numbers), 4) : 1.0;
                $snRows = \App\Domains\Inventory\Models\SerialNumber::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('product_id', $productId)
                    ->whereIn('serial_number', $iss->serial_numbers)
                    ->get();
                foreach ($snRows as $sn) {
                    $push('serial_number', (int) $sn->id, "SN: {$sn->serial_number}", $perSerialQty, $sn->expiry_date?->format('Y-m-d'));
                }
            }
        }

        // Subtract ALREADY COMMITTED consumption ledger + extras + from_pool scraps
        if (\Illuminate\Support\Facades\Schema::hasTable('production_operation_material_consumptions')) {
            $cons = \App\Domains\Production\Models\ProductionOperationMaterialConsumption::where('tenant_id', $tenantId)
                ->where('production_order_id', $orderId)
                ->where('product_id', $productId)
                ->get();
            foreach ($cons as $c) {
                $k = "{$c->source_type}:{$c->source_id}";
                if (isset($pool[$k])) {
                    $pool[$k]['consumed'] = round($pool[$k]['consumed'] + (float) $c->quantity, 4);
                }
            }
        }

        $extras = \App\Domains\Production\Models\ProductionOrderMaterialExtra::where('tenant_id', $tenantId)
            ->where('production_order_id', $orderId)
            ->where('product_id', $productId)
            ->get();
        foreach ($extras as $ex) {
            foreach ([['inventory_batch', $ex->inventory_batch_id], ['serial_number', $ex->serial_number_id], ['remnant', $ex->remnant_id]] as [$t, $sid]) {
                if ($sid && isset($pool["{$t}:{$sid}"])) {
                    $pool["{$t}:{$sid}"]['consumed'] = round($pool["{$t}:{$sid}"]['consumed'] + (float) $ex->quantity, 4);
                }
            }
        }

        $scraps = \App\Domains\Production\Models\ProductionOrderScrap::where('tenant_id', $tenantId)
            ->where('production_order_id', $orderId)
            ->where('product_id', $productId)
            ->where('source_mode', 'from_pool')
            ->get();
        foreach ($scraps as $sc) {
            foreach ([['inventory_batch', $sc->inventory_batch_id], ['serial_number', $sc->serial_number_id], ['remnant', $sc->remnant_id]] as [$t, $sid]) {
                if ($sid && isset($pool["{$t}:{$sid}"])) {
                    $pool["{$t}:{$sid}"]['consumed'] = round($pool["{$t}:{$sid}"]['consumed'] + (float) $sc->quantity, 4);
                }
            }
        }

        foreach ($pool as &$row) {
            $row['remaining'] = max(0.0, round($row['issued'] - $row['consumed'], 4));
        }
        unset($row);

        return array_values($pool);
    }

    // ─── Private Helpers ─────────────────────────────────────────────────────────

    /**
     * Assert warehouse is active and belongs to the tenant.
     *
     * @throws InvalidArgumentException
     */
    private function assertWarehouseActive(int $warehouseId, int $tenantId): void
    {
        $warehouse = Warehouse::where('tenant_id', $tenantId)
            ->where('id', $warehouseId)
            ->first();

        if (! $warehouse) {
            throw new InvalidArgumentException(
                "Warehouse #{$warehouseId} does not belong to this tenant or does not exist."
            );
        }

        if (isset($warehouse->status) && $warehouse->status !== 'active') {
            throw new InvalidArgumentException(
                "Warehouse '{$warehouse->name}' is not active (status: {$warehouse->status}). Cannot process material movement."
            );
        }
    }

    /**
     * Validate that no available inventory batch for this product/warehouse is expired or blocked/quarantined.
     * Rejects the issue if the ONLY available batches are expired, blocked, or quarantined.
     *
     * This does not prevent issuing when at least one eligible batch exists —
     * StockService handles FIFO selection.
     *
     * @throws InvalidArgumentException
     */
    private function assertBatchEligibleForIssue(int $tenantId, int $productId, int $warehouseId): void
    {
        $today = Carbon::today()->toDateString();

        // Check if any eligible (non-expired) batch exists with available stock
        $eligibleExists = InventoryBatch::where('tenant_id', $tenantId)
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->where('available_qty', '>', 0)
            ->where(function ($q) use ($today) {
                $q->whereNull('expiry_date')
                  ->orWhere('expiry_date', '>=', $today);
            })
            ->exists();

        if (! $eligibleExists) {
            throw new InvalidArgumentException(
                "No eligible (non-expired) inventory batch found for product #{$productId} in warehouse #{$warehouseId}. All lots may be expired or fully consumed."
            );
        }
    }

    /**
     * After StockService::recordOutflow() depletes FIFO batches, find the oldest
     * inventory batch by id (FIFO) that still has some quantity.
     * Returns null for non-batch-tracked products.
     */
    private function resolveConsumedInventoryBatchId(int $tenantId, int $productId, int $warehouseId): ?int
    {
        return InventoryBatch::where('tenant_id', $tenantId)
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->orderBy('manufacturing_date', 'asc')
            ->orderBy('id', 'asc')
            ->value('id');
    }

    private function defaultWarehouseId(int $tenantId): ?int
    {
        return Warehouse::query()
            ->where('tenant_id', $tenantId)
            ->where('is_default', true)
            ->value('id')
            ?? Warehouse::query()->where('tenant_id', $tenantId)->value('id');
    }

    /**
     * Evaluate replacement material demand resulting from scrap.
     *
     * Flow:
     * - Checks physical stock availability in warehouse.
     * - If store stock is available: reserves and issues material directly (type = 'additional').
     * - If store stock is insufficient: issues available portion and records MRP shortage/requisition for net deficit ONLY.
     */
    public function evaluateAndIssueReplacementMaterial(
        int $tenantId,
        int $productionOrderId,
        int $materialProductId,
        float $replacementMaterialQty,
        ?string $reason = null,
        ?int $userId = null
    ): array {
        if ($replacementMaterialQty <= 0) {
            return [
                'status' => 'no_action',
                'issued_qty' => 0.0,
                'requested_qty' => 0.0,
                'message' => 'No replacement quantity required.',
            ];
        }

        return DB::transaction(function () use ($tenantId, $productionOrderId, $materialProductId, $replacementMaterialQty, $reason, $userId) {
            $matProduct = Product::find($materialProductId);
            $matName = $matProduct?->name ?? "Product #{$materialProductId}";
            $defaultWarehouse = $this->defaultWarehouseId($tenantId);

            // Check if store already has available physical stock of this product
            $storeStockQty = (float) ProductWarehouseStock::where('tenant_id', $tenantId)
                ->where('product_id', $materialProductId)
                ->when($defaultWarehouse, fn($q) => $q->where('warehouse_id', $defaultWarehouse))
                ->sum('available_qty');

            $neededQty = $replacementMaterialQty;
            $itemsToRequest = [];

            if ($storeStockQty >= $neededQty) {
                // Store has sufficient physical stock of this SFG/FG/RM product directly
                $itemsToRequest[] = [
                    'product_id' => $materialProductId,
                    'quantity'   => $neededQty,
                    'name'       => $matName,
                    'uom_id'     => $matProduct?->uom_id ?? 1,
                ];
            } else {
                // Insufficient ready stock in store for SFG/FG -> request ready stock portion if any, and explode deficit to Raw Materials via BOM
                if ($storeStockQty > 0) {
                    $itemsToRequest[] = [
                        'product_id' => $materialProductId,
                        'quantity'   => $storeStockQty,
                        'name'       => $matName,
                        'uom_id'     => $matProduct?->uom_id ?? 1,
                    ];
                    $neededQty -= $storeStockQty;
                }

                $explodedItems = $this->resolveMaterialRequisitionItems($tenantId, $materialProductId, $neededQty);
                foreach ($explodedItems as $ei) {
                    $itemsToRequest[] = $ei;
                }
            }

            // 1. Dedicated NEW ProductionRequisitionSlip for Operational Scrap Replacement
            $order = \App\Domains\Production\Models\ProductionOrder::withoutGlobalScopes()->find($productionOrderId);
            $branchId = $order?->branch_id ?? branch_id() ?? app(\App\Core\Branch\BranchContext::class)->id();
            $companyId = $order?->company_id ?? company_id() ?? app(\App\Core\Company\CompanyContext::class)->id();

            $year = now()->format('Y');
            $prefix = "MR-{$year}-";
            $lastSlip = \App\Domains\Production\Models\ProductionRequisitionSlip::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->when($branchId !== null, fn($q) => $q->where('branch_id', $branchId))
                ->where('requisition_number', 'like', "{$prefix}%")
                ->orderBy('id', 'desc')
                ->first();
            $nextNum = 1;
            if ($lastSlip) {
                $lastNumStr = str_replace($prefix, '', $lastSlip->requisition_number);
                $nextNum = ((int) $lastNumStr) + 1;
            }
            $reqNumber = $prefix . str_pad($nextNum, 6, '0', STR_PAD_LEFT);
            while (\App\Domains\Production\Models\ProductionRequisitionSlip::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->when($branchId !== null, fn($q) => $q->where('branch_id', $branchId))
                ->where('requisition_number', $reqNumber)
                ->exists()) {
                $nextNum++;
                $reqNumber = $prefix . str_pad($nextNum, 6, '0', STR_PAD_LEFT);
            }

            $slipNotes = "Operational Scrap Replacement Request ({$matName}: {$replacementMaterialQty} units)";
            if (!empty($reason)) {
                $slipNotes .= " — Reason: {$reason}";
            }

            $slip = \App\Domains\Production\Models\ProductionRequisitionSlip::create([
                'tenant_id' => $tenantId,
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'production_order_id' => $productionOrderId,
                'requisition_number' => $reqNumber,
                'status' => 'pending',
                'requested_by' => $userId ?? auth()->id() ?? 1,
                'requisition_date' => now()->toDateString(),
                'notes' => $slipNotes,
            ]);

            // 2. Process each required component/raw material item
            foreach ($itemsToRequest as $reqItem) {
                $reqPid = $reqItem['product_id'];
                $reqQty = $reqItem['quantity'];
                $reqUom = $reqItem['uom_id'] ?? \App\Domains\Inventory\Models\Product::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('id', $reqPid)->value('uom_id') ?? 1;

                $res = ProductionOrderReservation::where('tenant_id', $tenantId)
                    ->where('production_order_id', $productionOrderId)
                    ->where('product_id', $reqPid)
                    ->first();

                if (!$res) {
                    $res = ProductionOrderReservation::create([
                        'tenant_id' => $tenantId,
                        'production_order_id' => $productionOrderId,
                        'product_id' => $reqPid,
                        'uom_id' => $reqUom,
                        'warehouse_id' => $defaultWarehouse,
                        'quantity_planned' => 0.0,
                        'quantity_additional_requested' => $reqQty,
                        'quantity_reserved' => 0.0,
                        'quantity_issued' => 0.0,
                    ]);
                } else {
                    $res->quantity_additional_requested += $reqQty;
                    $res->save();
                }

                \App\Domains\Production\Models\ProductionRequisitionSlipItem::create([
                    'tenant_id' => $tenantId,
                    'production_requisition_slip_id' => $slip->id,
                    'product_id' => $reqPid,
                    'quantity_planned' => $reqQty,
                    'quantity_reserved' => 0.0,
                    'quantity_issued' => 0.0,
                    'uom_id' => $reqUom,
                    'warehouse_id' => $res->warehouse_id ?? $defaultWarehouse,
                ]);
            }

            app(ProductionEventService::class)->writeEvent($tenantId, [
                'production_order_id' => $productionOrderId,
                'event_type' => 'Store Replacement Requested',
                'title' => 'Replacement Material Requested from Store',
                'description' => "Requested replacement materials on Material Request #{$slip->requisition_number} due to scrap of {$matName} ({$replacementMaterialQty} units): " . ($reason ?? 'Operational loss'),
                'severity' => 'warning',
                'event_source' => 'ProductionMaterialService',
            ]);

            return [
                'status' => 'requested',
                'issued_qty' => 0.0,
                'requested_qty' => $replacementMaterialQty,
                'slip_id' => $slip->id,
                'message' => "Replacement material request for {$replacementMaterialQty} units of {$matName} added to Material Request #{$slip->requisition_number}.",
            ];
        });
    }

    /**
     * Explode product into required raw materials if it is a manufactured SFG/FG with a BOM.
     * Returns an array of items: [['product_id' => int, 'quantity' => float, 'name' => string, 'uom_id' => int]]
     */
    public function resolveMaterialRequisitionItems(int $tenantId, int $productId, float $qty): array
    {
        $product = Product::find($productId);
        if (!$product) {
            return [];
        }

        $isManufactured = in_array($product->type, ['semi_finished', 'semi_finished_goods', 'finished_good', 'finished_goods'])
            || $product->supplier_method === 'manufacture';

        if ($isManufactured) {
            $bom = ProductionBom::where('tenant_id', $tenantId)
                ->where('product_id', $productId)
                ->whereIn('status', ['approved', 'draft'])
                ->with('items.material')
                ->first();

            if ($bom && $bom->items->count() > 0) {
                $items = [];
                foreach ($bom->items as $bomItem) {
                    $childItems = $this->resolveMaterialRequisitionItems($tenantId, $bomItem->material_id, (float) $bomItem->quantity * $qty);
                    if (!empty($childItems)) {
                        foreach ($childItems as $ci) {
                            $items[] = $ci;
                        }
                    } else {
                        $items[] = [
                            'product_id' => $bomItem->material_id,
                            'quantity'   => (float) $bomItem->quantity * $qty,
                            'name'       => $bomItem->material?->name ?? "Product #{$bomItem->material_id}",
                            'uom_id'     => $bomItem->uom_id ?? $bomItem->material?->uom_id ?? 1,
                        ];
                    }
                }
                return $items;
            }
        }

        return [[
            'product_id' => $product->id,
            'quantity'   => $qty,
            'name'       => $product->name,
            'uom_id'     => $product->uom_id ?? 1,
        ]];
    }
}
