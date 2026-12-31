<?php

namespace App\Domains\Production\Services;

use App\Domains\Inventory\Models\Batch as InventoryBatch;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Inventory\Services\StockService;
use App\Domains\Production\Models\ProductionBatch;
use App\Domains\Production\Models\ProductionLotTrace;
use App\Domains\Production\Models\ProductionOperationTimeLog;
use App\Domains\Production\Models\ProductionOrder;
use App\Domains\Production\Models\ProductionOrderOperation;
use App\Domains\Production\Models\ProductionOrderProgressLog;
use App\Domains\Production\Models\ProductionOrderReceipt;
use App\Domains\Production\Models\ProductionOrderRework;
use App\Domains\Production\Models\ProductionOrderScrap;
use App\Domains\Production\Models\ProductionQualityInspection;
use App\Domains\Production\Models\ProductionQualityPlan;
use App\Domains\Production\Models\ProductionSerialNumber;
use App\Domains\Inventory\Models\Product;
use App\Domains\Production\Models\ProductionNcr;
use App\Domains\Production\Models\ProductionWip;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ProductionExecutionService
{
    /**
     * Log shop floor execution progress against a specific operation.
     *
     * quantity_produced: units passing this operation step (output of the operation).
     * quantity_rejected: units failing quality and requiring rework or scrapping.
     * quantity_scrapped: units permanently destroyed/wasted at this operation step.
     *
     * These are operation-level accumulations used for OEE/KPI calculations.
     * They do NOT directly update ProductionOrder.quantity_produced —
     * only receiveFinishedGoods() increments the order-level quantity_produced.
     */
    public function logProgress(
        int $operationId,
        float $produced,
        float $rejected,
        float $scrapped,
        float $setupMinutes,
        float $runMinutes,
        ?string $remarks = null,
        ?int $machineId = null,
        ?int $userId = null,
        bool $completeOperation = false,
        ?string $idempotencyKey = null,
        ?int $batchId = null,
        bool $recordTimeLog = true,
        array $consumptionOverrides = [],
        array $outputSplits = []
    ): ProductionOrderProgressLog {
        return DB::transaction(function () use ($operationId, $produced, $rejected, $scrapped, $setupMinutes, $runMinutes, $remarks, $machineId, $userId, $completeOperation, $idempotencyKey, $batchId, $recordTimeLog, $consumptionOverrides, $outputSplits) {
            $op = ProductionOrderOperation::findOrFail($operationId);
            $order = $op->order;

            // Idempotency check
            if (!empty($idempotencyKey)) {
                $existingLog = ProductionOrderProgressLog::where('tenant_id', $op->tenant_id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();
                if ($existingLog) {
                    return $existingLog;
                }
            }

            // 1. Enforce Order state validity
            if ($order->isClosed() || $order->isCompleted() || $order->isCancelled()) {
                throw new InvalidArgumentException('Cannot log progress on a closed, completed, or cancelled order.');
            }

            // Enforce Operation state validity
            if ($op->is_external) {
                throw new InvalidArgumentException("Operation {$op->operation_number} is an external subcontract operation. Internal shop floor progress logging is disabled.");
            }

            if ($op->status === ProductionOrderOperation::STATUS_COMPLETED) {
                throw new InvalidArgumentException('Cannot log progress on an already completed operation.');
            }

            // QU-05: a log carries good output only — rejected units come from a failed QC and are decided on their NCR
            // (rework / scrap / use as is); the old auto rework / scrap of logged rejects and scrap is gone
            if ($rejected > 0 || $scrapped > 0) {
                throw new InvalidArgumentException('Log good output only: rejected units come from a failed QC and are reworked or scrapped on their NCR.');
            }

            // UR-07: an operation that needs a sub-assembly made inside this order cannot be logged on until ALL the operations that make it are completed
            app(ProductionReadinessService::class)->assertSubAssembliesComplete($op);

            // Prevent logging total processed quantity beyond available input WIP
            $isFirstOp = $op->isEntryOperation();

            $isFinalOp = !ProductionOrderOperation::where('tenant_id', $op->tenant_id)
                ->where('production_order_id', $op->production_order_id)
                ->where(function ($q) use ($op) {
                    $q->where('previous_operation_id', $op->id)
                      ->orWhereHas('predecessorDependencies', fn($d) => $d->where('predecessor_operation_id', $op->id))
                      ->orWhere(function ($sub) use ($op) {
                          $sub->where('sequence', '>', $op->sequence)
                              ->where(function ($w) use ($op) {
                                  if ($op->source_product_id) {
                                      $w->where('source_product_id', $op->source_product_id);
                                  } else {
                                      $w->whereNull('source_product_id');
                                  }
                              });
                      });
                })
                ->exists();

            // Resolve deterministic target Production Batch
            $batchService = app(BatchProductionService::class);
            $batch = $batchService->resolveBatchForProgress($order, $op, $batchId, $produced);

            $availableWip = app(ProductionWipService::class)->getAvailableInputWip($op, $batch->id);
            $orderAvailableWip = app(ProductionWipService::class)->getAvailableInputWip($op, null);
            $newConsumed = $isFirstOp ? (float) ($produced + $rejected) : (float) ($produced + $rejected + $scrapped);

            if ($isFirstOp) {
                if ($newConsumed > 0 && ($orderAvailableWip <= 0 || $newConsumed > $orderAvailableWip)) {
                    $targetCapacity = $op->target_produced_qty > 0 ? (float) $op->target_produced_qty : (float) $order->quantity_ordered;
                    throw new InvalidArgumentException("Cannot log progress: Target production capacity of " . number_format($targetCapacity, 2) . " units has already been reached for Order #{$order->order_number}.");
                }
            } else {
                $opFresh = $op->fresh();
                $opWip = ProductionWip::where('tenant_id', $opFresh->tenant_id)
                    ->where('production_order_id', $opFresh->production_order_id)
                    ->when($batch->id, fn($q) => $q->where(fn($sub) => $sub->whereNull('production_batch_id')->orWhere('production_batch_id', $batch->id)))
                    ->where(function ($q) use ($opFresh) {
                        $q->where('current_routing_operation_id', $opFresh->routing_operation_id)
                            ->orWhere('current_routing_operation_id', $opFresh->id);
                        if (empty($opFresh->routing_operation_id)) {
                            $q->orWhereNull('current_routing_operation_id');
                        }
                    })
                    ->where('available_quantity', '>', 0)
                    ->orderByDesc('available_quantity')
                    ->first();

                if (!$opWip) {
                    $opWip = ProductionWip::where('tenant_id', $opFresh->tenant_id)
                        ->where('production_order_id', $opFresh->production_order_id)
                        ->where(function ($q) use ($opFresh) {
                            $q->where('current_routing_operation_id', $opFresh->routing_operation_id)
                                ->orWhere('current_routing_operation_id', $opFresh->id);
                            if (empty($opFresh->routing_operation_id)) {
                                $q->orWhereNull('current_routing_operation_id');
                            }
                        })
                        ->where('available_quantity', '>', 0)
                        ->orderByDesc('available_quantity')
                        ->first();
                }
                $availableWipFromWip = max(0.0, (float) ($opWip?->available_quantity ?? $opWip?->quantity_available ?? 0.0) - (float) $opFresh->quantity_produced);
                $availableWipFromService = app(ProductionWipService::class)->getAvailableInputWip($opFresh, $batch->id);
                $orderAvailableWip = app(ProductionWipService::class)->getAvailableInputWip($opFresh, null);

                $availableWip = max($availableWipFromWip, $availableWipFromService, $orderAvailableWip);

                if ($produced > 0 && $produced > ($availableWip + 0.0001)) {
                    throw new InvalidArgumentException("Cannot process {$produced} units: Exceeds available transferred input WIP of {$availableWip} units for Batch #{$batch->batch_number}.");
                }
            }

            // Strict no-overproduction guard (silent overflowBatch removed per locked rule)
            $opTargetCap = $op->effectiveTargetQuantity();
            if ($produced > 0 && $opTargetCap > 0 && ((float) $op->quantity_produced + $produced) > ($opTargetCap + 0.0001)) {
                $remCap = max(0.0, round($opTargetCap - (float) $op->quantity_produced, 4));
                throw new InvalidArgumentException(
                    "Cannot log {$produced} units: exceeds remaining target output of {$remCap} (target {$opTargetCap}). Overproduction is disabled; return or scrap unused material instead."
                );
            }
            if (!empty($outputSplits)) {
                if (($order->production_mode ?? 'standard') === 'standard') {
                    throw new InvalidArgumentException('Batch splitting is disabled on standard-mode production orders.');
                }
                $splitSum = 0.0;
                foreach ($outputSplits as $sp) {
                    $splitSum += max(0.0, (float) ($sp['quantity'] ?? 0));
                }
                if ($splitSum > ($produced + 0.0001)) {
                    throw new InvalidArgumentException("Total split batch quantity ({$splitSum}) cannot exceed logged output ({$produced}).");
                }
            }

            // PX-09: output may not exceed what the material issued to the order covers (manager override is logged)
            app(ProductionReadinessService::class)->assertWithinReadyQty(
                $op,
                (float) ($produced + $rejected + $scrapped),
                $userId ? \App\Models\User::find($userId) : auth()->user()
            );

            // Validate total logged units against remaining planned batch capacity when rejected units are logged
            if ($batch->planned_quantity > 0 && $rejected > 0) {
                $alreadyLoggedForBatch = ProductionOrderProgressLog::where('tenant_id', $op->tenant_id)
                    ->where('operation_id', $op->id)
                    ->where('production_batch_id', $batch->id)
                    ->sum(\Illuminate\Support\Facades\DB::raw('quantity_produced + quantity_rejected'));

                $remainingBatchCapacity = max(0.0, (float)$batch->planned_quantity - (float)$alreadyLoggedForBatch);
                $totalInputQty = (float) ($produced + $rejected);

                if ($totalInputQty > ($remainingBatchCapacity + 0.0001)) {
                    throw new InvalidArgumentException(
                        "Cannot log " . number_format($totalInputQty, 2) . " total units (Produced: " . number_format($produced, 2) . 
                        ", Rejected: " . number_format($rejected, 2) . 
                        "): Exceeds remaining planned capacity of " . number_format($remainingBatchCapacity, 2) . 
                        " units for Batch #{$batch->batch_number} (Planned: " . number_format($batch->planned_quantity, 2) . ")."
                    );
                }
            }

            // Update Batch operation position safely (no backward rewinding of current_operation_id)
            $currOp = $batch->currentOperation;
            if (!$currOp || $op->sequence >= $currOp->sequence) {
                $batch->current_operation_id = $op->id;
            }
            if (!$batch->source_operation_id) {
                $batch->source_operation_id = $op->id;
            }
            if ($batch->status === ProductionBatch::STATUS_PLANNED) {
                $batch->status = ProductionBatch::STATUS_IN_PROGRESS;
            }
            $batch->save();

            // 2. Create the progress log entry
            $log = ProductionOrderProgressLog::create([
                'tenant_id' => $op->tenant_id,
                'idempotency_key' => $idempotencyKey,
                'production_order_id' => $op->production_order_id,
                'operation_id' => $op->id,
                'production_batch_id' => $batch->id,
                'quantity_produced' => $produced,
                'quantity_rejected' => $rejected,
                'quantity_scrapped' => $scrapped,
                'setup_minutes_logged' => $setupMinutes,
                'run_minutes_logged' => $runMinutes,
                'recorded_by' => $userId,
                'recorded_at' => now(),
                'machine_id' => $machineId ?? $op->machine_id,
                'remarks' => $remarks,
            ]);

            // 3. Update Operation-level metrics (accumulated per operation)
            $op->setup_time_actual += $setupMinutes;
            $op->processing_time_actual += $runMinutes;
            $op->quantity_produced += $produced;
            $op->quantity_rejected += $rejected;
            if ($completeOperation) {
                $op->status = ProductionOrderOperation::STATUS_COMPLETED;
                $op->actual_end_time = now();
            }
            $op->save();

            // PX-18: keep the order's produced quantity equal to the cumulative good output of its final FG operation
            if ($produced > 0) {
                app(ProductionOrderService::class)->syncProducedQuantity($order->fresh());
            }

            app(ProductionOrderService::class)->reconcileOperationReadiness($op->production_order_id);

            // Record per-OP raw-material consumption ledger (BOM norm × $produced, FIFO default with optional overrides)
            if ($produced > 0) {
                $this->recordOperationMaterialConsumptions($order, $op, $log, $batch, $produced, $consumptionOverrides);
                $this->generateWipSerialsIfNeeded($order, $op, $batch, $produced);
            }

            // Record physical SFG consumption for cross-assembly dependencies (Rule 7 & Rule 8, F-03)
            if ($produced > 0) {
                app(ProductionWipService::class)->recordSfgConsumption($op, $produced, $userId, $batch->id);
                app(ProductionWipService::class)->evaluateAndExecuteWipTransfers($op->id, $userId, $batch->id);
            }

            // 4. Update Batch actual_quantity ONLY on final routing operation (strictly capped — NO silent overflowBatch)
            $isAlreadyCompleted = $batch->status === ProductionBatch::STATUS_COMPLETED || ($batch->actual_quantity >= $batch->planned_quantity && $batch->planned_quantity > 0);
            if ($produced > 0 && !$isAlreadyCompleted && ($isFinalOp || $order->operations()->count() === 1)) {
                $batch->actual_quantity = round((float) $batch->actual_quantity + $produced, 4);

                $hasPendingRework = ProductionOrderRework::where('tenant_id', $order->tenant_id)
                    ->where('production_batch_id', $batch->id)
                    ->where('status', 'pending')
                    ->exists();

                $hasOpenNcr = ProductionNcr::where('tenant_id', $order->tenant_id)
                    ->where('production_order_id', $order->id)
                    ->where('status', 'open')
                    ->exists();

                $qualityPassed = !$hasPendingRework && !$hasOpenNcr;

                if ($batch->planned_quantity > 0 && $batch->actual_quantity >= ($batch->planned_quantity - 0.0001)) {
                    $batch->actual_quantity = min((float) $batch->actual_quantity, (float) $batch->planned_quantity);
                    if ($qualityPassed) {
                        $batch->status = ProductionBatch::STATUS_COMPLETED;
                    }
                }
                $batch->save();
            }

            // QU-05: no auto scrap / rework from a log any more (guard above) — faulty units are decided on their NCR

            if ($completeOperation) {
                $this->ensureQualityGatePassed($op);

                $op->status = ProductionOrderOperation::STATUS_COMPLETED;
                $op->actual_end_time = now();
                $op->save();

                app(ProductionWipService::class)->evaluateAndExecuteWipTransfers($op->id, $userId);

                // Advance next sequential operation in the same routing to READY
                $nextOp = ProductionOrderOperation::where('production_order_id', $op->production_order_id)
                    ->where('previous_operation_id', $op->id)
                    ->first();
                if (!$nextOp) {
                    $nextOp = ProductionOrderOperation::where('production_order_id', $op->production_order_id)
                        ->where(function ($q) use ($op) {
                            if ($op->routing_id) {
                                $q->where('routing_id', $op->routing_id);
                            } else {
                                $q->where('source_product_id', $op->source_product_id);
                            }
                        })
                        ->where('sequence', '>', $op->sequence)
                        ->orderBy('sequence')
                        ->first();
                }
                if ($nextOp && $nextOp->status === ProductionOrderOperation::STATUS_WAITING) {
                    $nextOp->status = ProductionOrderOperation::STATUS_READY;
                    $nextOp->save();
                }

                // Sync with corresponding ProductionScheduleOperation if exists
                $schedOp = \App\Domains\Production\Models\ProductionScheduleOperation::where('production_order_operation_id', $op->id)->first();
                if ($schedOp && $schedOp->status !== \App\Domains\Production\Models\ProductionScheduleOperation::STATUS_COMPLETED) {
                    $now = now();
                    $pausedSeconds = 0;
                    if ($schedOp->isPaused() && $schedOp->last_paused_at) {
                        $pausedSeconds = max(0, $now->timestamp - $schedOp->last_paused_at->timestamp);
                    }

                    $schedOp->update([
                        'status' => \App\Domains\Production\Models\ProductionScheduleOperation::STATUS_COMPLETED,
                        'actual_finish' => $now,
                        'accumulated_paused_seconds' => ($schedOp->accumulated_paused_seconds ?? 0) + $pausedSeconds,
                        'last_paused_at' => null,
                    ]);

                    // Also advance the NEXT sequential schedule operation in the same routing to READY!
                    if ($nextOp) {
                        $nextSchedOp = \App\Domains\Production\Models\ProductionScheduleOperation::where('production_schedule_id', $schedOp->production_schedule_id)
                            ->where('production_order_operation_id', $nextOp->id)
                            ->first();
                        if ($nextSchedOp && $nextSchedOp->status === \App\Domains\Production\Models\ProductionScheduleOperation::STATUS_WAITING) {
                            $nextSchedOp->status = \App\Domains\Production\Models\ProductionScheduleOperation::STATUS_READY;
                            $nextSchedOp->save();
                        }
                    }
                }

                // Reconcile order operation readiness for all successor operations
                if ($op->order) {
                    app(ProductionOrderService::class)->reconcileOperationReadiness($op->order);
                }
            } else {
                if ($op->status !== ProductionOrderOperation::STATUS_PAUSED) {
                    $op->status = ProductionOrderOperation::STATUS_RUNNING;
                }
                if (empty($op->actual_start_time)) {
                    $op->actual_start_time = now();
                }
            }
            $op->save();

            // Sync with the single order-level WIP card (batch identity is recorded on WIP transactions)
            $wip = app(ProductionWipService::class)->getOrCreateWipForBatchOperation(
                $op->production_order_id,
                $batch->id,
                $op->routing_operation_id ?? $op->id,
                $userId
            );
            if ($wip) {
                if (empty($wip->started_at)) {
                    $wip->started_at = now();
                    $wip->save();
                }

                app(ProductionWipService::class)->completeWipOperation(
                    $wip->id,
                    $op->id,
                    $produced,
                    $rejected,
                    $scrapped,
                    $setupMinutes,
                    $runMinutes,
                    $remarks,
                    $userId,
                    $op->status === ProductionOrderOperation::STATUS_COMPLETED,
                    $batch->id
                );

                // Centralized sub-batch & completion WIP transfer evaluation
                app(ProductionWipService::class)->evaluateAndExecuteWipTransfers($op->id, $userId);
            }

            // 4. Update parent order to in_progress on first execution log
            if ($order->isReleased()) {
                $order->status = ProductionOrder::STATUS_IN_PROGRESS;
                $order->actual_start_date = now();
                $order->save();
            }

            if ($recordTimeLog) {
                $resolvedSchedOp = isset($schedOp)
                    ? $schedOp
                    : \App\Domains\Production\Models\ProductionScheduleOperation::where('production_order_operation_id', $op->id)->first();
                if ($completeOperation && $resolvedSchedOp) {
                    $resolvedSchedOp->update([
                        'auto_pause_at'               => null,
                        'shift_warning_snoozed_until' => null,
                    ]);
                }

                $timeEventType = $completeOperation
                    ? ProductionOperationTimeLog::EVENT_COMPLETED
                    : ProductionOperationTimeLog::EVENT_PROGRESS_LOGGED;

                app(OperationTimeLogService::class)->recordEvent($op, $timeEventType, [
                    'schedule_operation' => $resolvedSchedOp,
                    'production_wip_id'  => $wip?->id,
                    'machine_id'         => $machineId ?? $resolvedSchedOp?->machine_id ?? $op->machine_id,
                    'operator_id'        => $userId,
                    'shift_id'           => $resolvedSchedOp?->active_shift_id,
                    'source_category'    => ProductionOperationTimeLog::SOURCE_USER_ACTION,
                    'occurred_at'        => $log->recorded_at ?? now(),
                    'logged_at'          => now(),
                    'duration_seconds'   => (int) round($runMinutes * 60),
                    'quantity_produced'  => $produced,
                    'is_overtime'        => (bool) ($resolvedSchedOp?->is_overtime ?? false),
                    'remarks'            => $remarks,
                    'created_by'         => $userId ?? auth()->id(),
                ]);
            }

            return $log;
        });
    }

    /**
     * Log a scrap event and post an inventory outflow.
     *
     * ── Scrap Stock Posting Rules (Correction #1) ──────────────────────────────
     *
     * There is ONE authoritative stock-posting point: logScrap().
     *
     * Distinguishing three distinct concepts:
     *  (a) Production consumption → handled by issueMaterial() (materials going into production)
     *  (b) Movement to scrap location → this method posts a StockService::recordOutflow()
     *      removing the scrapped finished/semi-finished unit from the production warehouse.
     *      The outflow is posted immediately on scrap logging (not deferred) because
     *      operational items (e.g. defective output) need immediate stock correction.
     *      IdEmpotency is enforced via scrap.stock_transaction_id: if it is already set,
     *      the outflow has been posted and the method returns early without double-posting.
     *  (c) NCR-linked quality scrap disposal → managed by ScrapService::approveDisposal()
     *      which handles approval workflow only — it does NOT re-post to inventory
     *      because the stock was already removed in step (b).
     *
     * @param int         $orderId
     * @param int|null    $operationId
     * @param int|null    $productId      Defaults to the order's finished good product
     * @param float       $quantity
     * @param string|null $reason
     * @param int|null    $userId
     * @param int|null    $warehouseId    Warehouse from which to post outflow
     */
    public function logScrap(
        int $orderId,
        ?int $operationId,
        ?int $productId,
        float $quantity,
        ?string $reason = null,
        ?int $userId = null,
        ?int $warehouseId = null,
        bool $createNcr = false,
        array $ncrParams = [],
        ?int $batchId = null,
        array $extra = []
    ): ProductionOrderScrap {
        return DB::transaction(function () use ($orderId, $operationId, $productId, $quantity, $reason, $userId, $warehouseId, $createNcr, $ncrParams, $batchId, $extra) {
            $order = ProductionOrder::findOrFail($orderId);
            $orderOp = $operationId ? ProductionOrderOperation::find($operationId) : null;
            $outputPid = $orderOp?->product_id ?? $orderOp?->source_product_id ?? $order->product_id;
            $scrapProductId = $productId ?? $outputPid;

            $measurementType = $extra['measurement_type'] ?? null;
            $length = isset($extra['length']) ? (float) $extra['length'] : null;
            $width = isset($extra['width']) ? (float) $extra['width'] : null;
            $thickness = isset($extra['thickness']) ? (float) $extra['thickness'] : null;
            $pieces = isset($extra['pieces']) ? (int) $extra['pieces'] : ($measurementType === 'count' ? (int) $quantity : 1);
            $weight = isset($extra['weight']) ? (float) $extra['weight'] : null;
            $weightUnit = $extra['weight_unit'] ?? null;
            $scrapType = $extra['scrap_type'] ?? 'operational_loss';
            $scrapWarehouseId = $extra['scrap_warehouse_id'] ?? null;
            $storageLocation = $extra['storage_location'] ?? null;

            if ($productId) {
                $prodCheck = \App\Domains\Inventory\Models\Product::withoutGlobalScopes()
                    ->where('tenant_id', $order->tenant_id)
                    ->find($productId);
                if (!$prodCheck) {
                    throw new InvalidArgumentException("Product does not belong to this tenant or does not exist.");
                }
            }

            if ($scrapWarehouseId) {
                $whCheck = \App\Domains\Inventory\Models\Warehouse::withoutGlobalScopes()
                    ->where('tenant_id', $order->tenant_id)
                    ->find($scrapWarehouseId);
                if (!$whCheck) {
                    throw new InvalidArgumentException("Scrap warehouse does not belong to this tenant or does not exist.");
                }
            }

            if ($measurementType && $quantity <= 0) {
                $product = \App\Domains\Inventory\Models\Product::withoutGlobalScopes()->where('tenant_id', $order->tenant_id)->find($scrapProductId);
                if ($product) {
                    $measService = app(\App\Domains\Inventory\Services\MaterialMeasurementService::class);
                    $quantity = $measService->calculateCanonicalQuantity($product, $measurementType, $extra);
                }
            }

            if ($quantity <= 0) {
                throw new InvalidArgumentException('Scrap quantity must be greater than zero.');
            }

            // Remaining Quantity Protection
            if ($orderOp) {
                $balance = $orderOp->getMaterialBalance((int) $scrapProductId);
                if ($balance['has_reservation'] && $balance['issued_qty'] > 0) {
                    if ($quantity > ($balance['remaining_qty'] + 0.0001)) {
                        throw new InvalidArgumentException(
                            "Cannot log scrap of " . number_format($quantity, 4) . ": Exceeds remaining disposable material quantity of " . number_format($balance['remaining_qty'], 4) . "."
                        );
                    }
                }
            }

            // Create the scrap record (stock_transaction_id null = not yet posted)
            $scrap = ProductionOrderScrap::create([
                'tenant_id' => $order->tenant_id,
                'company_id' => $order->company_id ?? company_id(),
                'branch_id' => $order->branch_id ?? branch_id(),
                'production_order_id' => $order->id,
                'production_order_operation_id' => $operationId,
                'production_batch_id' => $batchId,
                'product_id' => $scrapProductId,
                'quantity' => $quantity,
                'reason' => $reason,
                'scrap_type' => $scrapType,
                'measurement_type' => $measurementType,
                'length' => $length,
                'width' => $width,
                'thickness' => $thickness,
                'pieces' => $pieces,
                'weight' => $weight,
                'weight_unit' => $weightUnit,
                'scrap_warehouse_id' => $scrapWarehouseId,
                'storage_location' => $storageLocation,
                'recorded_by' => $userId,
                'recorded_at' => now(),
                'stock_transaction_id' => null,
            ]);

            if ($orderOp && (int) $scrapProductId === (int) $outputPid) {
                $orderOp->quantity_scrapped += $quantity;
                $orderOp->save();
            }

            // Register Quality NCR & Scrap Disposal entry so it enters Quality -> Scrap Disposals Queue
            $productModel = Product::find($scrapProductId);
            $productCost = (float) ($productModel?->unit_cost ?? $productModel?->standard_cost ?? 0.0);
            $scrapCost = round($quantity * $productCost, 2);

            $category = ((int) $scrapProductId === (int) $order->product_id) ? 'finished_good' : 'raw_material';
            $reasonLower = strtolower($reason ?? '');
            $reasonCode = 'defect';
            if (str_contains($reasonLower, 'damage') || str_contains($reasonLower, 'bent')) {
                $reasonCode = 'damage';
            } elseif (str_contains($reasonLower, 'swarf') || str_contains($reasonLower, 'excess') || str_contains($reasonLower, 'offcut')) {
                $reasonCode = 'excess';
            }

            // Legacy production_scrap_disposals write removed; active scrap pool is scrap_stocks.

            // ── Idempotent stock outflow posting ──────────────────────────────
            // If stock_transaction_id is already set, the posting has occurred.
            // Double-check is inside the transaction so it is safe under concurrent calls.
            $scrap->refresh();
            if ($scrap->isStockPosted()) {
                return $scrap;
            }

            // Resolve warehouse: prefer passed param, then default
            $resolvedWarehouseId = $warehouseId ?: $this->defaultWarehouseId($order->tenant_id);

            // Post warehouse inventory outflow ONLY if the scrapped item is a warehouse inventory item that was already received into the warehouse.
            // In-process WIP scrap (where operationId or batchId is set) does NOT deduct finished goods warehouse inventory
            // because the item has not yet been received into the warehouse.
            $isWipScrap = !empty($operationId) || !empty($batchId);
            $transaction = null;
            if ($resolvedWarehouseId && !$isWipScrap && $productId) {
                try {
                    $transaction = StockService::recordOutflow(
                        $order->tenant_id,
                        $scrapProductId,
                        $resolvedWarehouseId,
                        $quantity,
                        'Production Scrap',
                        $order->id
                    );
                } catch (\Exception $e) {
                    // Stock outflow may fail if insufficient stock.
                    // We record the scrap event regardless; the stock posting failure is noted in the event log.
                    app(ProductionEventService::class)->writeEvent($order->tenant_id, [
                        'production_order_id' => $order->id,
                        'event_type' => 'Scrap Stock Warning',
                        'title' => 'Scrap Stock Outflow Skipped',
                        'description' => "Scrap logged for order #{$order->id} but stock outflow could not be posted: " . $e->getMessage(),
                        'severity' => 'warning',
                        'event_source' => 'ProductionExecutionService',
                        'triggered_by' => $userId,
                    ]);
                }
            }

            // Mark stock as posted (idempotency guard)
            $scrap->update(['stock_transaction_id' => $transaction?->id]);

            // Update order-level scrapped quantity only for the order's own product
            if ($scrapProductId === $order->product_id) {
                $order->quantity_scrapped += $quantity;
                $order->save();
            }

            app(ProductionEventService::class)->writeEvent($order->tenant_id, [
                'production_order_id' => $order->id,
                'event_type' => 'Scrap Logged',
                'title' => 'Production Scrap Recorded',
                'description' => "Scrapped {$quantity} units on order #{$order->order_number}.",
                'severity' => 'warning',
                'event_source' => 'ProductionExecutionService',
                'triggered_by' => $userId,
            ]);

            return $scrap;
        });
    }

    /**
     * Log a rework event loop against the order.
     *
     * logRework() records that $quantity units have been identified as requiring rework.
     * This does NOT change quantity_produced or quantity_scrapped — those quantities
     * represent the final disposition of output. Reworked units remain "in process"
     * until they re-emerge from the rework loop as either:
     *  (a) Good output  → receiveFinishedGoods() is called, incrementing quantity_produced
     *  (b) Scrapped     → logScrap() is called, incrementing quantity_scrapped
     *
     * This prevents double-counting: the same unit is NOT counted as produced AND reworked.
     */
    public function logRework(
        int $orderId,
        ?int $operationId,
        float $quantity,
        ?string $reason = null,
        ?int $userId = null,
        ?int $batchId = null
    ): ProductionOrderRework {
        if ($quantity <= 0) {
            throw new InvalidArgumentException('Rework quantity must be greater than zero.');
        }

        $order = ProductionOrder::findOrFail($orderId);

        return ProductionOrderRework::create([
            'tenant_id' => $order->tenant_id,
            'company_id' => $order->company_id ?? company_id(),
            'branch_id' => $order->branch_id ?? branch_id(),
            'production_order_id' => $order->id,
            'production_order_operation_id' => $operationId,
            'production_batch_id' => $batchId,
            'quantity' => $quantity,
            'reason' => $reason,
            'status' => 'pending',
            'recorded_by' => $userId,
            'recorded_at' => now(),
        ]);
    }

    /**
     * Mark pending rework as complete.
     *
     * Rework completion means the rework loop is done; the reworked units are now
     * ready to be re-assessed. The caller must separately:
     *  - Call receiveFinishedGoods() for reworked units that passed → adds to quantity_produced
     *  - Call logScrap() for reworked units that are still defective → adds to quantity_scrapped
     *
     * This method does NOT increment quantity_produced to avoid double-counting units
     * that were already logged as produced or rejected in logProgress().
     */
    public function completeRework(int $reworkId): void
    {
        $rework = ProductionOrderRework::findOrFail($reworkId);
        $rework->status = 'completed';
        $rework->save();
    }

    /**
     * Receive Finished Goods from shop floor into inventory.
     *
     * This is the authoritative point for incrementing ProductionOrder.quantity_produced.
     * All of the following actions run atomically in a single DB transaction:
     *
     *  1. Validate warehouse (active + tenant-owned)
     *  2. Create ProductionOrderReceipt
     *  3. Increment order.quantity_produced
     *  4. Call StockService::recordInflow() — creates StockTransaction + updates ProductWarehouseStock
     *  5. If order uses batch mode, resolve the ProductionBatch and link inventory_batch_id on receipt
     *  6. If order uses serial mode, validate serial strings and store immutable JSON snapshot
     *  7. Write ProductionLotTrace from ProductionBatch → inventory batch (FG genealogy)
     *
     * @param int         $orderId
     * @param float       $quantity
     * @param string      $qualityStatus  passed | quarantine | failed
     * @param string|null $remarks
     * @param int|null    $userId
     * @param int|null    $warehouseId
     * @param string|null $productionBatchNumber  BAT-YYYY-NNNNNN to link FG batch
     * @param array       $serialNumbers  Serial number strings for serial-tracked products
     */
    public function receiveFinishedGoods(
        int $orderId,
        float $quantity,
        string $qualityStatus = 'passed',
        ?string $remarks = null,
        ?int $userId = null,
        ?int $warehouseId = null,
        ?string $productionBatchNumber = null,
        array $serialNumbers = [],
        ?string $mfgDate = null,
        ?string $expiryDate = null,
        array $serialRenames = []
    ): ProductionOrderReceipt {
        if ($quantity <= 0) {
            throw new InvalidArgumentException('Receipt quantity must be greater than zero.');
        }

        return DB::transaction(function () use ($orderId, $quantity, $qualityStatus, $remarks, $userId, $warehouseId, $productionBatchNumber, $serialNumbers, $mfgDate, $expiryDate, $serialRenames) {
            // Lock order row so concurrent receive-fg requests serialize their cap check.
            $order = ProductionOrder::lockForUpdate()->findOrFail($orderId);

            if ($order->isClosed() || $order->isCancelled()) {
                throw new InvalidArgumentException('Cannot receive finished goods on a closed or cancelled order.');
            }

            // Validate completion guardrails via domain validator
            app(ProductionOrderCompletionValidator::class)->validateCompletion($order);

            // QR-04 / QR-18: no quarantine route any more — a product with an approved plan is received only up to
            // the quantity accepted by its final QC in WIP
            if ($qualityStatus === 'quarantine') {
                throw new InvalidArgumentException('Receiving into quarantine is no longer available. Perform the final quality check in WIP, then receive the accepted units.');
            }
            app(FinalQualityGateService::class)->assertCanReceive($order, $quantity);

            $alreadyReceived = (float) ProductionOrderReceipt::where('tenant_id', $order->tenant_id)
                ->where('production_order_id', $order->id)
                ->sum('quantity_received');
            $remainingAllowed = max(0.0, round((float) $order->quantity_ordered - $alreadyReceived, 4));
            if (round($quantity, 4) > $remainingAllowed + 1e-6) {
                throw new InvalidArgumentException(
                    "Cannot receive {$quantity} units: total received would exceed ordered quantity ({$order->quantity_ordered}). Remaining receivable: {$remainingAllowed}."
                );
            }

            $warehouseId = $warehouseId ?: $this->defaultWarehouseId($order->tenant_id);

            if (!$warehouseId) {
                throw new InvalidArgumentException('A warehouse is required before receiving finished goods.');
            }

            // Validate warehouse belongs to tenant and is active
            $warehouse = Warehouse::where('tenant_id', $order->tenant_id)->where('id', $warehouseId)->first();
            if (!$warehouse) {
                throw new InvalidArgumentException("Warehouse #{$warehouseId} does not belong to this tenant.");
            }

            // ── Step 3: Increment order-level quantity_produced ───────────────
            // quantity_produced represents total finished goods accepted from this order.
            $orderReceiptsTotal = $alreadyReceived + $quantity;
            $order->quantity_produced = max((float) $order->quantity_produced, $orderReceiptsTotal);
            $order->save();

            // ── Step 4: Post inventory inflow (authoritative step) ────────────
            // Honors FG product's own tracking flags (decoupled from internal shop-floor production_mode!)
            $wip = \App\Domains\Production\Models\ProductionWip::where('production_order_id', $order->id)
                ->orderByRaw('CASE WHEN production_batch_id IS NULL THEN 0 ELSE 1 END')
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            $alreadyTransferredFgCost = $wip
                ? (float) \App\Domains\Production\Models\ProductionWipTransaction::where('wip_id', $wip->id)
                    ->where('transaction_type', 'converted_to_finished_goods')
                    ->get()
                    ->sum(fn ($t) => abs((float) $t->cost_added))
                : 0.0;
            $remainingWipCost = $wip ? max(0.0, round((float) $wip->total_value - $alreadyTransferredFgCost, 4)) : 0.0;
            $remainingToReceive = max($quantity, (float) $order->quantity_produced - $alreadyReceived);
            $fgTotalCost = 0.0;
            $unitCost = (float) ($order->product?->unit_cost ?? $order->product?->cost_price ?? 0);
            if ($unitCost > 0) {
                $fgTotalCost = round($quantity * $unitCost, 2);
            } elseif ($remainingWipCost > 0) {
                $ratio = min(1.0, $quantity / max(0.0001, $remainingToReceive));
                $fgTotalCost = round($remainingWipCost * $ratio, 2);
                $unitCost = round($fgTotalCost / max(0.0001, $quantity), 4);
            }
            $fgProduct = $order->product;

            $resolvedBatchNo = $productionBatchNumber;
            if ($fgProduct && $fgProduct->track_batch && empty($resolvedBatchNo)) {
                // Auto-rename internal WIP batch to consistent inventory format: BAT-{SKU_CLEAN}-{SEQ} (matches Purchase/GRN)
                $resolvedBatchNo = app(BatchNumberService::class)->generateFgInventoryBatchNumber((int) $order->tenant_id, $fgProduct);
            }

            $resolvedSerials = array_values(array_filter(array_map('trim', $serialNumbers)));
            if ($fgProduct && $fgProduct->track_serial_number) {
                if (empty($resolvedSerials)) {
                    // Promote final OP WIP serials (with optional rename map), else auto-generate per C4
                    $finalOpId = ProductionOrderOperation::where('production_order_id', $order->id)
                        ->whereIn('id', ProductionSerialNumber::where('tenant_id', $order->tenant_id)
                            ->where('production_order_id', $order->id)
                            ->where('product_id', $order->product_id)
                            ->whereNotIn('status', [ProductionSerialNumber::STATUS_SCRAPPED, ProductionSerialNumber::STATUS_PRODUCED])
                            ->whereNotNull('current_operation_id')
                            ->select('current_operation_id'))
                        ->orderByDesc('sequence')
                        ->value('id');
                    $wipSerials = ProductionSerialNumber::where('tenant_id', $order->tenant_id)
                        ->where('production_order_id', $order->id)
                        ->where('product_id', $order->product_id)
                        ->whereNotIn('status', [ProductionSerialNumber::STATUS_SCRAPPED, ProductionSerialNumber::STATUS_PRODUCED])
                        ->when($finalOpId, fn ($q) => $q->where('current_operation_id', $finalOpId))
                        ->orderBy('id')
                        ->limit((int) ceil($quantity))
                        ->get();
                    if ($wipSerials->isNotEmpty()) {
                        foreach ($wipSerials as $ws) {
                            $finalCode = trim((string) ($serialRenames[$ws->serial_number] ?? $ws->serial_number));
                            $resolvedSerials[] = $finalCode !== '' ? $finalCode : $ws->serial_number;
                            $ws->update(['status' => ProductionSerialNumber::STATUS_PRODUCED]);
                        }
                    } else {
                        $gen = StockService::generateSerialAllocations($fgProduct, $quantity, null, 'FG-' . preg_replace('/[^A-Za-z0-9]/', '', (string) $order->order_number) . '-', (int) $order->tenant_id);
                        $resolvedSerials = array_column($gen, 'serial_number');
                    }
                }
            }

            $transaction = StockService::recordInflow(
                $order->tenant_id,
                $order->product_id,
                $warehouseId,
                $quantity,
                $unitCost,
                'Production Order Receipt',
                $order->id,
                $resolvedBatchNo,
                $resolvedSerials,
                $mfgDate,
                $expiryDate
            );

            // ── Step 5: Resolve the Inventory::Batch created by StockService ──
            $inventoryBatchId = $transaction->created_batch?->id;

            // ── Step 6: Snapshot received serials ───────────────
            $serialSnapshot = !empty($resolvedSerials) ? $resolvedSerials : null;

            // ── Step 2: Create production receipt record ──────────────────────
            $receipt = ProductionOrderReceipt::create([
                'tenant_id' => $order->tenant_id,
                'company_id' => $order->company_id ?? company_id(),
                'branch_id' => $order->branch_id ?? branch_id(),
                'production_order_id' => $order->id,
                'product_id' => $order->product_id,
                'warehouse_id' => $warehouseId,
                'inventory_batch_id' => $inventoryBatchId,
                'serial_numbers' => $serialSnapshot,
                'quantity_received' => $quantity,
                'quality_status' => $qualityStatus,
                'received_by' => $userId,
                'received_at' => now(),
                'remarks' => $remarks,
            ]);

            // QR-04 (QM-02 "Remove it"): the quarantine route and its auto-created inspection / empty plan are gone —
            // final QC is done in WIP before receipt (FinalQualityGateService).

            // ── Step 7: Write FG genealogy trace ─────────────────────────────
            // Link ProductionBatch → Inventory::Batch for full forward traceability.
            if ($productionBatchNumber && $inventoryBatchId) {
                $productionBatch = ProductionBatch::where('tenant_id', $order->tenant_id)
                    ->where('batch_number', $productionBatchNumber)
                    ->first();

                if ($productionBatch) {
                    // Trace: production batch → inventory batch (FG stock created)
                    ProductionLotTrace::create([
                        'tenant_id' => $order->tenant_id,
                        'source_type' => 'batch',            // production batch
                        'source_id' => $productionBatch->id,
                        'target_type' => 'lot',              // inventory batch (FG lot)
                        'target_id' => $inventoryBatchId,
                        'quantity' => $quantity,
                        'remarks' => "Finished goods received into inventory batch #{$inventoryBatchId} from production batch {$productionBatchNumber}.",
                    ]);

                    // Also update production batch actual quantity
                    $productionBatch->update([
                        'actual_quantity' => $productionBatch->actual_quantity + $quantity,
                        'manufactured_at' => $productionBatch->manufactured_at ?? now(),
                        'status' => 'completed',
                    ]);
                }
            }

            // When all ordered units are received, finalize any leftover WIP batches & upstream WIP serials on this order
            $effectiveOrdered = method_exists($order, 'effectiveQuantity') ? $order->effectiveQuantity() : (float) $order->quantity_ordered;
            if ($orderReceiptsTotal + 0.0001 >= $effectiveOrdered) {
                ProductionBatch::where('tenant_id', $order->tenant_id)
                    ->where('production_order_id', $order->id)
                    ->whereIn('status', [ProductionBatch::STATUS_PLANNED, ProductionBatch::STATUS_IN_PROGRESS])
                    ->get()
                    ->each(function (ProductionBatch $b) {
                        if ((float) $b->planned_quantity <= 0.0001) {
                            $b->update(['status' => ProductionBatch::STATUS_CONSUMED]);
                        } else {
                            $b->update([
                                'actual_quantity' => (float) $b->actual_quantity > 0 ? $b->actual_quantity : $b->planned_quantity,
                                'manufactured_at' => $b->manufactured_at ?? now(),
                                'status' => ProductionBatch::STATUS_COMPLETED,
                            ]);
                        }
                    });
                ProductionSerialNumber::where('tenant_id', $order->tenant_id)
                    ->where('production_order_id', $order->id)
                    ->where('status', ProductionSerialNumber::STATUS_PLANNED)
                    ->update(['status' => ProductionSerialNumber::STATUS_PRODUCED]);
            }

            // Sync quantities ONLY on the master order WIP — NEVER zero cumulative manufacturing cost history!
            // Accounting WIP (1204) is cleared via postFinishedGoodsReceiptFromWip() below; production cost stays visible.
            if ($wip) {
                $newAvail = max(0.0000, round((float) $wip->available_quantity - $quantity, 4));
                $newCompleted = max(0.0000, round((float) $wip->completed_quantity - $quantity, 4));
                $newActiveWipBalance = max(0.0000, round($remainingWipCost - $fgTotalCost, 4));

                $wip->update([
                    'available_quantity' => $newAvail,
                    'completed_quantity' => $newCompleted,
                    'status' => ($newCompleted <= 0 && $newAvail <= 0) ? 'completed' : $wip->status,
                ]);

                // Create WIP Transaction recording the GL transfer to Finished Goods
                \App\Domains\Production\Models\ProductionWipTransaction::create([
                    'tenant_id' => $wip->tenant_id,
                    'wip_id' => $wip->id,
                    'production_order_id' => $wip->production_order_id,
                    'production_batch_id' => null,
                    'transaction_type' => 'converted_to_finished_goods',
                    'quantity' => $quantity,
                    'cost_before' => $remainingWipCost,
                    'cost_added' => -round($fgTotalCost, 4),
                    'cost_after' => $newActiveWipBalance,
                    'remarks' => $remarks ?? "Completed WIP quantity of {$quantity} received into finished inventory (transferred to FG).",
                    'transaction_at' => now(),
                    'created_by' => $userId,
                ]);
            }

            app(\App\Domains\Accounting\Services\ScrapAccountingService::class)
                ->postFinishedGoodsReceiptFromWip($receipt, $fgTotalCost);

            app(ProductionEventService::class)->writeEvent($order->tenant_id, [
                'production_order_id' => $order->id,
                'event_type' => 'Finished Goods Received',
                'title' => 'Finished Goods Received',
                'description' => "Received {$quantity} finished goods with quality status '{$qualityStatus}'.",
                'severity' => 'success',
                'event_source' => 'ProductionExecutionService',
                'triggered_by' => $userId,
            ]);

            return $receipt;
        });
    }

    // ─── Private Helpers ─────────────────────────────────────────────────────────

    /**
     * Record per-OP raw-material consumptions strictly at BOM norm × $produced (zero extra qty allowed here).
     * Uses explicit lot/serial/remnant overrides when given, otherwise FIFO across the order's issued pool.
     */
    public function generateWipSerialsIfNeeded(
        ProductionOrder $order,
        ProductionOrderOperation $op,
        ProductionBatch $batch,
        float $produced
    ): void {
        app(SerialNumberService::class)->advanceSerialStatusesForOutput($order, $op, $batch, $produced);
    }

    public function recordOperationMaterialConsumptions(
        ProductionOrder $order,
        ProductionOrderOperation $op,
        ProductionOrderProgressLog $log,
        ProductionBatch $outputBatch,
        float $produced,
        array $overrides = []
    ): void {
        if (!\Illuminate\Support\Facades\Schema::hasTable('production_operation_material_consumptions')) {
            return;
        }
        $matSvc = app(ProductionMaterialService::class);
        $opMatSvc = app(OperationMaterialService::class);
        $resolved = $opMatSvc->resolve($op);
        $target = (float) ($op->target_produced_qty > 0 ? $op->target_produced_qty : max(1.0, (float) $order->quantity_ordered));

        $overrideByProd = collect($overrides)
            ->filter(fn ($r) => !empty($r['product_id']) && !empty($r['source_type']) && !empty($r['source_id']))
            ->groupBy(fn ($r) => (int) $r['product_id']);

        foreach ($resolved['materials'] ?? [] as $m) {
            $pid = (int) ($m['product_id'] ?? 0);
            $reqTotal = (float) ($m['required'] ?? 0);
            if ($pid <= 0 || $reqTotal <= 0 || $target <= 0) {
                continue;
            }
            $normQty = round(($reqTotal / $target) * $produced, 4);
            if ($normQty <= 0) {
                continue;
            }

            $balances = $matSvc->getIssuedLotBalances((int) $order->tenant_id, (int) $order->id, $pid);
            $byKey = collect($balances)->keyBy(fn ($b) => "{$b['source_type']}:{$b['source_id']}");

            $remaining = $normQty;
            $prodOverrides = $overrideByProd->get($pid, collect());
            if ($prodOverrides->isNotEmpty()) {
                $overrideSum = (float) $prodOverrides->sum(fn ($r) => (float) ($r['quantity'] ?? 0));
                if ($overrideSum > ($normQty + 0.0001)) {
                    throw new InvalidArgumentException(
                        "Cannot log {$overrideSum} consumed for product #{$pid} in Log Progress: exceeds BOM norm of {$normQty}. Use the EXTRA USED tab for abnormal consumption."
                    );
                }
                foreach ($prodOverrides as $ov) {
                    if ($remaining <= 0.00005) break;
                    $k = "{$ov['source_type']}:{$ov['source_id']}";
                    $avail = (float) ($byKey[$k]['remaining'] ?? 0);
                    $take = round(min((float) ($ov['quantity'] ?? $remaining), $remaining), 4);
                    if ($avail > 0 && $take > ($avail + 0.0001)) {
                        throw new InvalidArgumentException(
                            "Selected source ({$byKey[$k]['label']}) only has {$avail} remaining before this log ({$take} requested)."
                        );
                    }
                    \App\Domains\Production\Models\ProductionOperationMaterialConsumption::create([
                        'tenant_id' => $order->tenant_id,
                        'production_order_id' => $order->id,
                        'operation_id' => $op->id,
                        'progress_log_id' => $log->id,
                        'production_batch_id' => $outputBatch->id,
                        'product_id' => $pid,
                        'quantity' => $take,
                        'source_type' => (string) $ov['source_type'],
                        'source_id' => (int) $ov['source_id'],
                        'is_auto_fifo' => false,
                        'consumption_type' => $op->isRework() ? 'rework' : 'standard',
                    ]);
                    $remaining = max(0.0, round($remaining - $take, 4));
                }
            }

            // Fill remaining via FIFO across order's issued lots/serials/remnants
            if ($remaining > 0.00005) {
                foreach ($balances as $b) {
                    if ($remaining <= 0.00005) break;
                    if ($b['remaining'] <= 0.00005) continue;
                    $take = round(min($remaining, $b['remaining']), 4);
                    \App\Domains\Production\Models\ProductionOperationMaterialConsumption::create([
                        'tenant_id' => $order->tenant_id,
                        'production_order_id' => $order->id,
                        'operation_id' => $op->id,
                        'progress_log_id' => $log->id,
                        'production_batch_id' => $outputBatch->id,
                        'product_id' => $pid,
                        'quantity' => $take,
                        'source_type' => $b['source_type'],
                        'source_id' => $b['source_id'],
                        'is_auto_fifo' => true,
                        'consumption_type' => $op->isRework() ? 'rework' : 'standard',
                    ]);
                    $remaining = max(0.0, round($remaining - $take, 4));
                }
            }
            if ($remaining > 0.00005) {
                \App\Domains\Production\Models\ProductionOperationMaterialConsumption::create([
                    'tenant_id' => $order->tenant_id,
                    'production_order_id' => $order->id,
                    'operation_id' => $op->id,
                    'progress_log_id' => $log->id,
                    'production_batch_id' => $outputBatch->id,
                    'product_id' => $pid,
                    'quantity' => $remaining,
                    'source_type' => 'untracked',
                    'source_id' => null,
                    'is_auto_fifo' => true,
                    'consumption_type' => $op->isRework() ? 'rework' : 'standard',
                ]);
            }
        }
    }

    private function ensureQualityGatePassed(ProductionOrderOperation $operation): void
    {
        if (!$operation->routingOperation?->quality_required) {
            return;
        }

        $passedInspectionExists = ProductionQualityInspection::where('tenant_id', $operation->tenant_id)
            ->where('production_order_id', $operation->production_order_id)
            ->where('production_order_operation_id', $operation->id) // QF-01: the operation's own inspections only
            ->where('status', 'approved')
            ->where('result', 'passed')
            ->exists();

        if (!$passedInspectionExists) {
            throw new InvalidArgumentException('This operation requires an approved passed quality inspection before completion.');
        }
    }

    public function defaultWarehouseId(int $tenantId): ?int
    {
        return Warehouse::query()
            ->where('tenant_id', $tenantId)
            ->where('is_default', true)
            ->value('id')
            ?? Warehouse::query()->where('tenant_id', $tenantId)->value('id');
    }

    /**
     * Reconcile operation-level scrap quantity to ensure consistency with logged scrap records.
     */
    public function reconcileOperationQuantities(int $operationId): ProductionOrderOperation
    {
        $op = ProductionOrderOperation::findOrFail($operationId);
        $outputPid = $op->product_id ?? $op->source_product_id ?? $op->order?->product_id;

        $scrapSum = (float) ProductionOrderScrap::where('production_order_operation_id', $op->id)
            ->when($outputPid, function ($q) use ($outputPid) {
                $q->where(function ($sub) use ($outputPid) {
                    $sub->where('product_id', $outputPid)->orWhereNull('product_id');
                });
            })
            ->sum('quantity');

        $logScrapSum = (float) ProductionOrderProgressLog::where('operation_id', $op->id)->sum('quantity_scrapped');
        $actualScrap = max($scrapSum, $logScrapSum);

        if (abs((float) $op->quantity_scrapped - $actualScrap) > 0.0001) {
            $op->quantity_scrapped = $actualScrap;
            $op->save();
        }

        return $op;
    }

    /**
     * Batch-reconcile quantity_scrapped for all operations of an order using 2 aggregate queries.
     */
    public function reconcileOrderOperationsQuantities(ProductionOrder $order): void
    {
        $ops = $order->relationLoaded('operations')
            ? $order->operations
            : $order->operations()->get();

        if ($ops->isEmpty()) {
            return;
        }

        $opIds = $ops->pluck('id')->all();

        $scrapsByOp = ProductionOrderScrap::whereIn('production_order_operation_id', $opIds)
            ->selectRaw('production_order_operation_id, product_id, COALESCE(SUM(quantity), 0) as total_qty')
            ->groupBy('production_order_operation_id', 'product_id')
            ->get()
            ->groupBy('production_order_operation_id');

        $logScrapsByOp = ProductionOrderProgressLog::whereIn('operation_id', $opIds)
            ->selectRaw('operation_id, COALESCE(SUM(quantity_scrapped), 0) as total_qty')
            ->groupBy('operation_id')
            ->pluck('total_qty', 'operation_id');

        foreach ($ops as $op) {
            $outputPid = $op->product_id ?? $op->source_product_id ?? $order->product_id;
            $opScraps = $scrapsByOp->get($op->id, collect());
            $scrapSum = (float) $opScraps
                ->filter(fn ($row) => !$outputPid || $row->product_id === null || (int) $row->product_id === (int) $outputPid)
                ->sum('total_qty');

            $logScrapSum = (float) ($logScrapsByOp->get($op->id) ?? 0);
            $actualScrap = max($scrapSum, $logScrapSum);

            if (abs((float) $op->quantity_scrapped - $actualScrap) > 0.0001) {
                $op->quantity_scrapped = $actualScrap;
                $op->save();
            }
        }
    }
}
