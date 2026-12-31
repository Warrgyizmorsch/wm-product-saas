<?php

namespace App\Domains\Production\Services;

use App\Domains\Production\Models\ProductionBatch;
use App\Domains\Production\Models\ProductionBatchGenealogy;
use App\Domains\Production\Models\ProductionLotTrace;
use App\Domains\Production\Models\ProductionOrder;
use App\Domains\Production\Models\ProductionOrderOperation;
use Illuminate\Support\Facades\DB;

class BatchProductionService
{
    public function __construct(
        private readonly BatchNumberService $batchNumberService
    ) {
    }

    /**
     * Create a new production batch.
     */
    public function createBatch(
        int $tenantId,
        int $orderId,
        int $productId,
        float $plannedQty,
        string $status = ProductionBatch::STATUS_PLANNED,
        ?string $expiryDate = null,
        ?string $remarks = null,
        bool $allowInternalSystem = false,
        ?string $customBatchNumber = null,
        ?string $opLabel = null,
        ?string $parentBatchNumber = null
    ): ProductionBatch {
        return DB::transaction(function () use ($tenantId, $orderId, $productId, $plannedQty, $status, $expiryDate, $remarks, $allowInternalSystem, $customBatchNumber, $opLabel, $parentBatchNumber) {
            $order = \App\Domains\Production\Models\ProductionOrder::find($orderId);
            if (!$allowInternalSystem && $order && ($order->production_mode ?? 'standard') === 'standard') {
                throw new \InvalidArgumentException('Manual batch creation is not allowed in standard production mode.');
            }
            if (!$allowInternalSystem && $order && $productId === $order->product_id) {
                $sumActivePlanned = ProductionBatch::where('tenant_id', $tenantId)
                    ->where('production_order_id', $orderId)
                    ->where('product_id', $productId)
                    ->whereNotIn('status', [ProductionBatch::STATUS_CANCELLED, ProductionBatch::STATUS_CONSUMED])
                    ->sum('planned_quantity');

                $unallocatedOrderQty = max(0.0, (float) $order->quantity_ordered - (float) $sumActivePlanned);
                if ($plannedQty > $unallocatedOrderQty + 0.0001) {
                    throw new \InvalidArgumentException("Planned batch quantity (" . number_format($plannedQty, 2) . ") cannot exceed unallocated order capacity (" . number_format($unallocatedOrderQty, 2) . ").");
                }
            }

            if ($customBatchNumber !== null && trim($customBatchNumber) !== '') {
                $cleanCustom = trim($customBatchNumber);
                $batchNumber = str_starts_with(strtoupper($cleanCustom), 'WIP-') ? $cleanCustom : ('WIP-' . $cleanCustom);
                if (ProductionBatch::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('batch_number', $batchNumber)->exists()) {
                    throw new \InvalidArgumentException("WIP batch number '{$batchNumber}' already exists.");
                }
            } else {
                $batchNumber = $this->batchNumberService->generateNextNumber($tenantId, $order ?? $orderId, $productId, $opLabel, $parentBatchNumber);
            }

            $batch = ProductionBatch::create([
                'tenant_id' => $tenantId,
                'batch_number' => $batchNumber,
                'production_order_id' => $orderId,
                'product_id' => $productId,
                'planned_quantity' => $plannedQty,
                'actual_quantity' => 0.00,
                'expiry_date' => $expiryDate,
                'status' => $status,
                'remarks' => $remarks,
            ]);

            // Log trace from Order to Batch
            ProductionLotTrace::create([
                'tenant_id' => $tenantId,
                'source_type' => 'order',
                'source_id' => $orderId,
                'target_type' => 'batch',
                'target_id' => $batch->id,
                'quantity' => $plannedQty,
                'remarks' => 'Batch created from order.',
            ]);

            app(\App\Domains\Production\Services\ProductionEventService::class)->writeEvent($tenantId, [
                'production_order_id' => $orderId,
                'production_batch_id' => $batch->id,
                'event_type' => 'Batch Created',
                'title' => 'Production Batch Created',
                'description' => "Batch {$batch->batch_number} has been created.",
                'severity' => 'info',
                'event_source' => 'BatchProductionService',
            ]);

            return $batch;
        });
    }

    /**
     * Split a batch into multiple child batches.
     */
    /**
     * Compute a batch's exact effective bucket totals at an operation:
     * carried_* (from prior split/merge) + own direct logs/scraps/reworks.
     *
     * @return array{planned: float, good: float, scrap: float, rework: float, rejected: float}
     */
    private function computeBatchBuckets(int $tenantId, ProductionBatch $batch, ?int $opId): array
    {
        $ownGood = 0.0;
        $ownScrap = 0.0;
        $ownRework = 0.0;
        $ownRejected = 0.0;

        if ($opId) {
            $op = \App\Domains\Production\Models\ProductionOrderOperation::find($opId);
            $logs = \App\Domains\Production\Models\ProductionOrderProgressLog::where('tenant_id', $tenantId)
                ->where('production_batch_id', $batch->id)
                ->where('operation_id', $opId)
                ->get();
            $reworkCompleted = $op && $op->routing_operation_id
                ? (float) \App\Domains\Production\Models\ProductionWipTransaction::where('tenant_id', $tenantId)
                    ->where('production_batch_id', $batch->id)
                    ->where('from_operation_id', $op->routing_operation_id)
                    ->where('transaction_type', 'rework_completed')
                    ->sum('quantity')
                : 0.0;

            $ownGood = (float) $logs->sum('quantity_produced') + $reworkCompleted;
            $logScrap = (float) $logs->sum('quantity_scrapped');
            $dispScrap = (float) \App\Domains\Production\Models\ProductionOrderScrap::where('tenant_id', $tenantId)
                ->where('production_batch_id', $batch->id)
                ->where('production_order_operation_id', $opId)
                ->sum('quantity');
            $ownScrap = max($logScrap, $dispScrap);

            $ownRework = (float) \App\Domains\Production\Models\ProductionOrderRework::where('tenant_id', $tenantId)
                ->where('production_batch_id', $batch->id)
                ->where('production_order_operation_id', $opId)
                ->where('status', 'pending')
                ->sum('quantity');
            $ownRejected = max($ownRework, (float) $logs->sum('quantity_rejected'));
        }

        return [
            'planned'  => round((float) $batch->planned_quantity, 4),
            'good'     => round((float) ($batch->carried_good_qty ?? 0) + $ownGood, 4),
            'scrap'    => round((float) ($batch->carried_scrap_qty ?? 0) + $ownScrap, 4),
            'rework'   => round((float) ($batch->carried_rework_qty ?? 0) + $ownRework, 4),
            'rejected' => round((float) ($batch->carried_rejected_qty ?? 0) + $ownRejected, 4),
        ];
    }

    private function deriveBatchStatus(float $planned, float $good, float $scrap, float $rework, float $rejected): string
    {
        if ($good <= 0.0001 && $scrap <= 0.0001 && $rework <= 0.0001 && $rejected <= 0.0001) {
            return ProductionBatch::STATUS_PLANNED;
        }
        if ($good + $scrap >= $planned - 0.0001 && $rework <= 0.0001) {
            return ProductionBatch::STATUS_COMPLETED;
        }
        return ProductionBatch::STATUS_IN_PROGRESS;
    }

    /**
     * Recompute and persist actual_quantity and status for a batch at an operation
     * using carried_* + direct progress/scrap/rework logs.
     */
    public function syncBatchProgressFromLogs(ProductionBatch $batch, int $opId): ProductionBatch
    {
        if (in_array($batch->status, [ProductionBatch::STATUS_CONSUMED, ProductionBatch::STATUS_CANCELLED, ProductionBatch::STATUS_SCRAPPED], true)) {
            return $batch;
        }
        $buckets = $this->computeBatchBuckets((int) $batch->tenant_id, $batch, $opId);
        $newStatus = $this->deriveBatchStatus($buckets['planned'], $buckets['good'], $buckets['scrap'], $buckets['rework'], $buckets['rejected']);
        $batch->update([
            'actual_quantity' => $buckets['good'],
            'status'          => $newStatus,
        ]);
        return $batch;
    }

    /**
     * Split a parent WIP batch into 2+ child batches inside the SAME (order, operation) scope.
     * Enforces strict conservation across planned, good, scrap, rework, and rejected buckets.
     * For batch_and_serial orders, assigns parent serials by FIFO (with optional per-child serial_ids override)
     * and writes immutable serial-batch movement history.
     */
    public function splitBatch(int $tenantId, int $parentBatchId, array $splits, ?int $operationId = null): array
    {
        return DB::transaction(function () use ($tenantId, $parentBatchId, $splits, $operationId) {
            $parent = ProductionBatch::where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($parentBatchId);
            $parentOrder = $parent->order;
            if ($parentOrder && ($parentOrder->production_mode ?? 'standard') === 'standard') {
                throw new \InvalidArgumentException('Batch splitting is disabled on standard-mode production orders.');
            }
            if (in_array($parent->status, [ProductionBatch::STATUS_CONSUMED, ProductionBatch::STATUS_CANCELLED, ProductionBatch::STATUS_SCRAPPED], true)) {
                throw new \InvalidArgumentException("Batch {$parent->batch_number} is {$parent->status} and cannot be split.");
            }

            $opId = $operationId ?: ($parent->current_operation_id ?: $parent->source_operation_id);
            if ($opId && $parent->current_operation_id && (int) $parent->current_operation_id !== (int) $opId) {
                throw new \InvalidArgumentException("Batch {$parent->batch_number} does not belong to this operation scope.");
            }

            if (count($splits) < 2) {
                throw new \InvalidArgumentException('Split requires at least 2 child batches.');
            }

            $pBuckets = $this->computeBatchBuckets($tenantId, $parent, $opId ? (int) $opId : null);

            $sumPlanned = 0.0;
            $sumGood = 0.0;
            $sumScrap = 0.0;
            $sumRework = 0.0;
            $sumRejected = 0.0;

            foreach ($splits as $idx => $s) {
                $qty = round((float) ($s['planned_quantity'] ?? 0), 4);
                if ($qty <= 0) {
                    throw new \InvalidArgumentException('Child batch #' . ($idx + 1) . ' planned quantity must be greater than zero.');
                }
                $cGood = round((float) ($s['good_quantity'] ?? 0), 4);
                $cScrap = round((float) ($s['scrap_quantity'] ?? 0), 4);
                $cRework = round((float) ($s['rework_quantity'] ?? 0), 4);
                $cRejected = round((float) ($s['rejected_quantity'] ?? 0), 4);
                if ($cGood < 0 || $cScrap < 0 || $cRework < 0 || $cRejected < 0) {
                    throw new \InvalidArgumentException('Child batch quantities cannot be negative.');
                }
                if ($cGood + $cScrap + $cRejected > $qty + 0.0001) {
                    throw new \InvalidArgumentException('Child batch #' . ($idx + 1) . ' processed quantities exceed its planned quantity (' . number_format($qty, 2) . ').');
                }
                $sumPlanned = round($sumPlanned + $qty, 4);
                $sumGood = round($sumGood + $cGood, 4);
                $sumScrap = round($sumScrap + $cScrap, 4);
                $sumRework = round($sumRework + $cRework, 4);
                $sumRejected = round($sumRejected + $cRejected, 4);
            }

            if (abs($sumPlanned - $pBuckets['planned']) > 0.0001) {
                throw new \InvalidArgumentException("Sum of child planned quantities ({$sumPlanned}) must equal parent planned quantity ({$pBuckets['planned']}).");
            }
            if (abs($sumGood - $pBuckets['good']) > 0.0001) {
                throw new \InvalidArgumentException("Sum of child good/passed quantities ({$sumGood}) must equal parent good quantity ({$pBuckets['good']}).");
            }
            if (abs($sumScrap - $pBuckets['scrap']) > 0.0001) {
                throw new \InvalidArgumentException("Sum of child scrap quantities ({$sumScrap}) must equal parent scrap quantity ({$pBuckets['scrap']}).");
            }
            if (abs($sumRework - $pBuckets['rework']) > 0.0001) {
                throw new \InvalidArgumentException("Sum of child rework quantities ({$sumRework}) must equal parent rework quantity ({$pBuckets['rework']}).");
            }
            if (abs($sumRejected - $pBuckets['rejected']) > 0.0001) {
                throw new \InvalidArgumentException("Sum of child rejected quantities ({$sumRejected}) must equal parent rejected quantity ({$pBuckets['rejected']}).");
            }

            // Prepare serial pool for batch_and_serial orders
            $isBatchAndSerial = $parentOrder && ($parentOrder->production_mode ?? 'standard') === 'batch_and_serial';
            $parentSerials = $isBatchAndSerial
                ? \App\Domains\Production\Models\ProductionSerialNumber::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('batch_id', $parent->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                : collect();

            $serialBucket = fn (string $status): string => match (strtolower($status)) {
                'produced', 'qc_pending' => 'good',
                'scrapped'               => 'scrap',
                'rework', 'reworked'     => 'rework',
                default                  => 'rem',
            };

            // Validate explicit serial_ids overrides (no duplicates, must belong to parent, must not exceed child status buckets)
            $assignedSerialIds = [];
            if ($isBatchAndSerial) {
                foreach ($splits as $idx => $s) {
                    $explicit = array_values(array_unique(array_map('intval', array_filter((array) ($s['serial_ids'] ?? [])))));
                    if (empty($explicit)) {
                        continue;
                    }
                    foreach ($explicit as $sid) {
                        if (in_array($sid, $assignedSerialIds, true)) {
                            throw new \InvalidArgumentException('A serial number cannot be assigned to more than one child batch.');
                        }
                        if (!$parentSerials->contains('id', $sid)) {
                            throw new \InvalidArgumentException("Serial #{$sid} does not belong to parent batch {$parent->batch_number}.");
                        }
                        $assignedSerialIds[] = $sid;
                    }
                    $pinnedRows = $parentSerials->whereIn('id', $explicit);
                    $explicitQty = round((float) $pinnedRows->sum(fn ($sn) => (float) ($sn->quantity ?: 1.0)), 4);
                    $childPlanned = round((float) $s['planned_quantity'], 4);
                    if ($explicitQty > $childPlanned + 0.0001) {
                        throw new \InvalidArgumentException('Child batch #' . ($idx + 1) . " selected serials ({$explicitQty}) exceed its planned quantity ({$childPlanned}).");
                    }

                    $cGood = round((float) ($s['good_quantity'] ?? 0), 4);
                    $cScrap = round((float) ($s['scrap_quantity'] ?? 0), 4);
                    $cRework = round((float) ($s['rework_quantity'] ?? 0), 4);
                    $cRejected = round((float) ($s['rejected_quantity'] ?? 0), 4);
                    $cRem = max(0.0, round($childPlanned - $cGood - $cScrap - max($cRework, $cRejected), 4));

                    $pinnedByBucket = ['good' => 0.0, 'scrap' => 0.0, 'rework' => 0.0, 'rem' => 0.0];
                    foreach ($pinnedRows as $sn) {
                        $bKey = $serialBucket((string) $sn->status);
                        $pinnedByBucket[$bKey] = round($pinnedByBucket[$bKey] + (float) ($sn->quantity ?: 1.0), 4);
                    }

                    if ($pinnedByBucket['good'] > $cGood + 0.0001) {
                        throw new \InvalidArgumentException('Child batch #' . ($idx + 1) . " has {$pinnedByBucket['good']} produced/QC serial(s) pinned, which exceeds its Good qty ({$cGood}).");
                    }
                    if ($pinnedByBucket['scrap'] > $cScrap + 0.0001) {
                        throw new \InvalidArgumentException('Child batch #' . ($idx + 1) . " has {$pinnedByBucket['scrap']} scrapped serial(s) pinned, which exceeds its Scrap qty ({$cScrap}).");
                    }
                    if ($pinnedByBucket['rework'] > max($cRework, $cRejected) + 0.0001) {
                        throw new \InvalidArgumentException('Child batch #' . ($idx + 1) . " has {$pinnedByBucket['rework']} rework serial(s) pinned, which exceeds its Rework/Rejected qty (" . max($cRework, $cRejected) . ').');
                    }
                    if ($pinnedByBucket['rem'] > $cRem + 0.0001) {
                        throw new \InvalidArgumentException('Child batch #' . ($idx + 1) . " has {$pinnedByBucket['rem']} planned serial(s) pinned, which exceeds its remaining unprocessed qty ({$cRem}).");
                    }
                }
            }

            // Mark parent consumed (audit trail kept intact)
            $parent->update([
                'status'  => ProductionBatch::STATUS_CONSUMED,
                'remarks' => trim(($parent->remarks ?? '') . " | Split {$sumPlanned} into " . count($splits) . ' child WIP batches.'),
            ]);

            $serialSvc = app(SerialNumberService::class);
            $remainingSerials = $isBatchAndSerial
                ? $parentSerials->reject(fn ($sn) => in_array((int) $sn->id, $assignedSerialIds, true))->values()
                : collect();

            $children = [];
            foreach ($splits as $s) {
                $qty = round((float) $s['planned_quantity'], 4);
                $cGood = round((float) ($s['good_quantity'] ?? 0), 4);
                $cScrap = round((float) ($s['scrap_quantity'] ?? 0), 4);
                $cRework = round((float) ($s['rework_quantity'] ?? 0), 4);
                $cRejected = round((float) ($s['rejected_quantity'] ?? 0), 4);
                $childStatus = $this->deriveBatchStatus($qty, $cGood, $cScrap, $cRework, $cRejected);

                // Always auto-generate WIP- child name; no expiry date on WIP batches
                $child = $this->createBatch(
                    $tenantId,
                    $parent->production_order_id,
                    $parent->product_id,
                    $qty,
                    $childStatus,
                    null,
                    $s['remarks'] ?? "Split from parent batch #{$parent->batch_number}",
                    true,
                    null,
                    null,
                    $parent->batch_number
                );
                $child->current_operation_id = $opId;
                $child->source_operation_id = $parent->source_operation_id ?? $opId;
                $child->actual_quantity = $cGood;
                $child->carried_good_qty = $cGood;
                $child->carried_scrap_qty = $cScrap;
                $child->carried_rework_qty = $cRework;
                $child->carried_rejected_qty = $cRejected;
                $child->save();

                ProductionBatchGenealogy::create([
                    'tenant_id'       => $tenantId,
                    'parent_batch_id' => $parent->id,
                    'child_batch_id'  => $child->id,
                    'type'            => 'split',
                    'quantity'        => $qty,
                ]);

                ProductionLotTrace::create([
                    'tenant_id'   => $tenantId,
                    'source_type' => 'batch',
                    'source_id'   => $parent->id,
                    'target_type' => 'batch',
                    'target_id'   => $child->id,
                    'quantity'    => $qty,
                    'remarks'     => "Split trace from parent batch {$parent->batch_number}.",
                ]);

                if ($isBatchAndSerial && $parentSerials->isNotEmpty()) {
                    $explicit = array_values(array_unique(array_map('intval', array_filter((array) ($s['serial_ids'] ?? [])))));
                    $chosen = $parentSerials->whereIn('id', $explicit)->values();
                    $toMove = $chosen->all();

                    // Count what manual pins already satisfied per bucket
                    $pinnedByBucket = ['good' => 0.0, 'scrap' => 0.0, 'rework' => 0.0, 'rem' => 0.0];
                    foreach ($chosen as $sn) {
                        $bKey = $serialBucket((string) $sn->status);
                        $pinnedByBucket[$bKey] = round($pinnedByBucket[$bKey] + (float) ($sn->quantity ?: 1.0), 4);
                    }

                    $cRem = max(0.0, round($qty - $cGood - $cScrap - max($cRework, $cRejected), 4));
                    $needByBucket = [
                        'good'   => max(0.0, round($cGood - $pinnedByBucket['good'], 4)),
                        'scrap'  => max(0.0, round($cScrap - $pinnedByBucket['scrap'], 4)),
                        'rework' => max(0.0, round(max($cRework, $cRejected) - $pinnedByBucket['rework'], 4)),
                        'rem'    => max(0.0, round($cRem - $pinnedByBucket['rem'], 4)),
                    ];

                    // Status-matched FIFO fill per bucket first
                    foreach ($needByBucket as $bKey => $needQty) {
                        if ($needQty <= 0.0001) {
                            continue;
                        }
                        $stillLeft = collect();
                        foreach ($remainingSerials as $sn) {
                            $snQty = round((float) ($sn->quantity ?: 1.0), 4);
                            if ($needQty > 0.0001 && $serialBucket((string) $sn->status) === $bKey && $needQty >= $snQty - 0.0001) {
                                $toMove[] = $sn;
                                $needQty = round($needQty - $snQty, 4);
                            } else {
                                $stillLeft->push($sn);
                            }
                        }
                        $remainingSerials = $stillLeft;
                        $needByBucket[$bKey] = $needQty;
                    }

                    // Fallback FIFO for any tiny leftover (only if parent's historical serial statuses drifted)
                    $chosenQty = round(array_reduce($toMove, fn ($a, $sn) => $a + (float) ($sn->quantity ?: 1.0), 0.0), 4);
                    $needAny = round($qty - $chosenQty, 4);
                    if ($needAny > 0.0001) {
                        $stillLeft = collect();
                        foreach ($remainingSerials as $sn) {
                            $snQty = round((float) ($sn->quantity ?: 1.0), 4);
                            if ($needAny > 0.0001 && $needAny >= $snQty - 0.0001) {
                                $toMove[] = $sn;
                                $needAny = round($needAny - $snQty, 4);
                            } else {
                                $stillLeft->push($sn);
                            }
                        }
                        $remainingSerials = $stillLeft;
                    }

                    foreach ($toMove as $sn) {
                        $sn->update(['batch_id' => $child->id]);
                        $serialSvc->recordBatchHistory(
                            $tenantId,
                            (int) $parent->production_order_id,
                            $opId ? (int) $opId : null,
                            (int) $sn->id,
                            $parent->id,
                            $child->id,
                            (float) ($sn->quantity ?: 1.0),
                            \App\Domains\Production\Models\ProductionSerialBatchHistory::REASON_SPLIT,
                            auth()->id(),
                            "Split from {$parent->batch_number} into {$child->batch_number}."
                        );
                    }
                }

                $children[] = $child;
            }

            app(\App\Domains\Production\Services\ProductionEventService::class)->writeEvent($tenantId, [
                'production_order_id' => $parent->production_order_id,
                'production_batch_id' => $parent->id,
                'event_type'          => 'Batch Split',
                'title'               => 'Batch Split Completed',
                'description'         => "Batch {$parent->batch_number} split into " . count($children) . ' child WIP batches.',
                'severity'            => 'info',
                'event_source'        => 'BatchProductionService',
            ]);

            $masterWip = \App\Domains\Production\Models\ProductionWip::where('tenant_id', $tenantId)
                ->where('production_order_id', $parent->production_order_id)
                ->orderBy('id')
                ->first();
            if ($masterWip) {
                $opRoutingId = $opId ? \App\Domains\Production\Models\ProductionOrderOperation::where('id', $opId)->value('routing_operation_id') : null;
                \App\Domains\Production\Models\ProductionWipTransaction::create([
                    'tenant_id'           => $tenantId,
                    'wip_id'              => $masterWip->id,
                    'production_order_id' => $parent->production_order_id,
                    'production_batch_id' => $parent->id,
                    'from_operation_id'   => $opRoutingId,
                    'to_operation_id'     => $opRoutingId,
                    'transaction_type'    => 'batch_split',
                    'quantity'            => $sumPlanned,
                    'cost_added'          => 0,
                    'remarks'             => "Split {$parent->batch_number} → " . collect($children)->pluck('batch_number')->implode(', '),
                    'created_by'          => auth()->id() ?: 1,
                    'transaction_at'      => now(),
                ]);
            }

            return $children;
        });
    }

    /**
     * Merge 2+ active batches inside the SAME (order, operation) scope into one child batch.
     * Pure addition across planned, good, scrap, rework, and rejected buckets.
     * Moves all parent serials onto the merged child and writes immutable movement history.
     */
    public function mergeBatches(int $tenantId, array $parentBatchIds, float $targetPlannedQty = 0.0, ?string $remarks = null, ?int $operationId = null): ProductionBatch
    {
        return DB::transaction(function () use ($tenantId, $parentBatchIds, $remarks, $operationId) {
            $ids = array_values(array_unique(array_map('intval', array_filter($parentBatchIds))));
            if (count($ids) < 2) {
                throw new \InvalidArgumentException('Select at least 2 active batches to merge.');
            }

            $parents = ProductionBatch::where('tenant_id', $tenantId)
                ->whereIn('id', $ids)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($parents->count() !== count($ids)) {
                throw new \InvalidArgumentException('One or more selected batches could not be found.');
            }

            $first = $parents->first();
            $productId = (int) $first->product_id;
            $orderId = (int) $first->production_order_id;
            $opId = $operationId ?: ($first->current_operation_id ?: $first->source_operation_id);

            $mergeOrder = ProductionOrder::where('tenant_id', $tenantId)->find($orderId);
            if ($mergeOrder && ($mergeOrder->production_mode ?? 'standard') === 'standard') {
                throw new \InvalidArgumentException('Batch merging is disabled on standard-mode production orders.');
            }

            $totalPlanned = 0.0;
            $totalGood = 0.0;
            $totalScrap = 0.0;
            $totalRework = 0.0;
            $totalRejected = 0.0;

            foreach ($parents as $parent) {
                if ((int) $parent->production_order_id !== $orderId) {
                    throw new \InvalidArgumentException('Cannot merge batches from different production orders.');
                }
                if ((int) $parent->product_id !== $productId) {
                    throw new \LogicException('Cannot merge batches with different products.');
                }
                if ($opId && $parent->current_operation_id && (int) $parent->current_operation_id !== (int) $opId) {
                    throw new \InvalidArgumentException("Batch {$parent->batch_number} belongs to a different operation and cannot be merged here.");
                }
                if (in_array($parent->status, [ProductionBatch::STATUS_CONSUMED, ProductionBatch::STATUS_CANCELLED, ProductionBatch::STATUS_SCRAPPED], true)) {
                    throw new \InvalidArgumentException("Batch {$parent->batch_number} is {$parent->status} and cannot be merged.");
                }

                $b = $this->computeBatchBuckets($tenantId, $parent, $opId ? (int) $opId : null);
                $totalPlanned = round($totalPlanned + $b['planned'], 4);
                $totalGood = round($totalGood + $b['good'], 4);
                $totalScrap = round($totalScrap + $b['scrap'], 4);
                $totalRework = round($totalRework + $b['rework'], 4);
                $totalRejected = round($totalRejected + $b['rejected'], 4);
            }

            $childStatus = $this->deriveBatchStatus($totalPlanned, $totalGood, $totalScrap, $totalRework, $totalRejected);

            $child = $this->createBatch(
                $tenantId,
                $orderId,
                $productId,
                $totalPlanned,
                $childStatus,
                null,
                $remarks ?? ('Merged from batches: ' . $parents->pluck('batch_number')->implode(', ')),
                true
            );
            $child->current_operation_id = $opId;
            $child->source_operation_id = $opId;
            $child->actual_quantity = $totalGood;
            $child->carried_good_qty = $totalGood;
            $child->carried_scrap_qty = $totalScrap;
            $child->carried_rework_qty = $totalRework;
            $child->carried_rejected_qty = $totalRejected;
            $child->save();

            $serialSvc = app(SerialNumberService::class);

            foreach ($parents as $parent) {
                ProductionBatchGenealogy::create([
                    'tenant_id'       => $tenantId,
                    'parent_batch_id' => $parent->id,
                    'child_batch_id'  => $child->id,
                    'type'            => 'merge',
                    'quantity'        => $parent->planned_quantity,
                ]);

                ProductionLotTrace::create([
                    'tenant_id'   => $tenantId,
                    'source_type' => 'batch',
                    'source_id'   => $parent->id,
                    'target_type' => 'batch',
                    'target_id'   => $child->id,
                    'quantity'    => $parent->planned_quantity,
                    'remarks'     => "Merge trace into batch {$child->batch_number}.",
                ]);

                // Move all serials pointing at this parent to the merged child + log immutable history
                $parentSerials = \App\Domains\Production\Models\ProductionSerialNumber::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('batch_id', $parent->id)
                    ->lockForUpdate()
                    ->get();
                foreach ($parentSerials as $sn) {
                    $sn->update(['batch_id' => $child->id]);
                    $serialSvc->recordBatchHistory(
                        $tenantId,
                        $orderId,
                        $opId ? (int) $opId : null,
                        (int) $sn->id,
                        $parent->id,
                        $child->id,
                        (float) ($sn->quantity ?: 1.0),
                        \App\Domains\Production\Models\ProductionSerialBatchHistory::REASON_MERGE,
                        auth()->id(),
                        "Merged from {$parent->batch_number} into {$child->batch_number}."
                    );
                }

                $parent->update([
                    'status' => ProductionBatch::STATUS_CONSUMED,
                ]);
            }

            app(\App\Domains\Production\Services\ProductionEventService::class)->writeEvent($tenantId, [
                'production_order_id' => $orderId,
                'production_batch_id' => $child->id,
                'event_type'          => 'Batch Merge',
                'title'               => 'Batches Merged',
                'description'         => 'Merged ' . $parents->pluck('batch_number')->implode(', ') . " into {$child->batch_number} (Good: {$totalGood}, Planned: {$totalPlanned}).",
                'severity'            => 'info',
                'event_source'        => 'BatchProductionService',
            ]);

            $masterWip = \App\Domains\Production\Models\ProductionWip::where('tenant_id', $tenantId)
                ->where('production_order_id', $orderId)
                ->orderBy('id')
                ->first();
            if ($masterWip) {
                $opRoutingId = $opId ? \App\Domains\Production\Models\ProductionOrderOperation::where('id', $opId)->value('routing_operation_id') : null;
                \App\Domains\Production\Models\ProductionWipTransaction::create([
                    'tenant_id'           => $tenantId,
                    'wip_id'              => $masterWip->id,
                    'production_order_id' => $orderId,
                    'production_batch_id' => $child->id,
                    'from_operation_id'   => $opRoutingId,
                    'to_operation_id'     => $opRoutingId,
                    'transaction_type'    => 'batch_merge',
                    'quantity'            => $totalPlanned,
                    'cost_added'          => 0,
                    'remarks'             => 'Merged ' . $parents->pluck('batch_number')->implode(', ') . " → {$child->batch_number}",
                    'created_by'          => auth()->id() ?: 1,
                    'transaction_at'      => now(),
                ]);
            }

            return $child;
        });
    }

    /**
     * Cancel an unprocessed planned batch.
     */
    public function cancelBatch(int $tenantId, int $batchId, ?string $reason = null): ProductionBatch
    {
        return DB::transaction(function () use ($tenantId, $batchId, $reason) {
            $batch = ProductionBatch::where('tenant_id', $tenantId)->findOrFail($batchId);

            if ($batch->status === ProductionBatch::STATUS_CANCELLED) {
                return $batch;
            }

            // Verify batch has not started processing
            $hasProgress = \App\Domains\Production\Models\ProductionOrderProgressLog::where('tenant_id', $tenantId)
                ->where('production_batch_id', $batch->id)
                ->exists();

            $hasWipTx = \App\Domains\Production\Models\ProductionWipTransaction::where('tenant_id', $tenantId)
                ->where('production_batch_id', $batch->id)
                ->exists();

            if ($hasProgress || $hasWipTx || (float) $batch->actual_quantity > 0) {
                throw new \InvalidArgumentException("Batch #{$batch->batch_number} has already started production or has recorded progress and cannot be cancelled.");
            }

            $batch->update([
                'status' => ProductionBatch::STATUS_CANCELLED,
                'remarks' => trim(($batch->remarks ?? '') . ' | Cancelled: ' . ($reason ?? 'User cancelled unprocessed batch.')),
            ]);

            // Remove associated empty WIP records created for this batch
            \App\Domains\Production\Models\ProductionWip::where('tenant_id', $tenantId)
                ->where('production_batch_id', $batch->id)
                ->delete();

            app(\App\Domains\Production\Services\ProductionEventService::class)->writeEvent($tenantId, [
                'production_order_id' => $batch->production_order_id,
                'production_batch_id' => $batch->id,
                'event_type' => 'Batch Cancelled',
                'title' => 'Batch Cancelled',
                'description' => "Batch {$batch->batch_number} of planned qty {$batch->planned_quantity} was cancelled.",
                'severity' => 'warning',
                'event_source' => 'BatchProductionService',
            ]);

            return $batch;
        });
    }

    /**
     * Deterministically resolve or create a Production Batch for operation execution progress.
     */
    public function resolveBatchForProgress(
        \App\Domains\Production\Models\ProductionOrder $order,
        \App\Domains\Production\Models\ProductionOrderOperation $operation,
        ?int $selectedBatchId,
        float $quantityProduced
    ): ProductionBatch {
        return DB::transaction(function () use ($order, $operation, $selectedBatchId, $quantityProduced) {
            $tenantId = $order->tenant_id;

            // 1. Explicit selection provided by user/client request
            if ($selectedBatchId) {
                $batch = ProductionBatch::where('tenant_id', $tenantId)
                    ->where('production_order_id', $order->id)
                    ->lockForUpdate()
                    ->find($selectedBatchId);

                if (!$batch) {
                    throw new \InvalidArgumentException("Specified production batch #{$selectedBatchId} not found for this order.");
                }

                if ($batch->status === ProductionBatch::STATUS_CANCELLED) {
                    throw new \InvalidArgumentException("Cannot log progress against cancelled batch #{$batch->batch_number}.");
                }

                return $batch;
            }

            // 2. Operation-scoped WIP batch resolution (each OP owns its own batch; partial logs on the same OP share it)
            $isFirstOp = $operation->isEntryOperation();

            if ($isFirstOp) {
                $activeBatches = ProductionBatch::where('tenant_id', $tenantId)
                    ->where('production_order_id', $order->id)
                    ->where('source_operation_id', $operation->id)
                    ->whereNotIn('status', [ProductionBatch::STATUS_CANCELLED, ProductionBatch::STATUS_CONSUMED])
                    ->orderBy('id', 'asc')
                    ->lockForUpdate()
                    ->get();

                foreach ($activeBatches as $b) {
                    $loggedAtOp = \App\Domains\Production\Models\ProductionOrderProgressLog::where('tenant_id', $tenantId)
                        ->where('production_batch_id', $b->id)
                        ->where('operation_id', $operation->id)
                        ->sum('quantity_produced');

                    $remainingCapacity = max(0.0, (float) $b->planned_quantity - (float) $loggedAtOp);
                    if ($remainingCapacity > 0.0001) {
                        return $b;
                    }
                }

                // Fallback: reuse any unstarted batch created without source_operation_id
                $unassigned = ProductionBatch::where('tenant_id', $tenantId)
                    ->where('production_order_id', $order->id)
                    ->whereNull('source_operation_id')
                    ->whereNotIn('status', [ProductionBatch::STATUS_CANCELLED, ProductionBatch::STATUS_CONSUMED])
                    ->orderBy('id', 'asc')
                    ->lockForUpdate()
                    ->first();
                if ($unassigned) {
                    $unassigned->current_operation_id = $operation->id;
                    $unassigned->source_operation_id = $operation->id;
                    $unassigned->save();
                    return $unassigned;
                }

                $targetQty = (float) ($operation->target_produced_qty > 0 ? $operation->target_produced_qty : $order->quantity_ordered);
                $plannedForNewBatch = $activeBatches->isNotEmpty() && $quantityProduced > 0 ? $quantityProduced : max($quantityProduced, $targetQty);

                $batchProductId = $operation->source_product_id ?? $order->product_id;
                $newBatch = $this->createBatch(
                    $tenantId,
                    $order->id,
                    $batchProductId,
                    $plannedForNewBatch,
                    ProductionBatch::STATUS_IN_PROGRESS,
                    null,
                    "WIP batch for OP{$operation->sequence} ({$operation->name})",
                    true,
                    null,
                    'OP' . $operation->sequence
                );
                $newBatch->current_operation_id = $operation->id;
                $newBatch->source_operation_id = $operation->id;
                $newBatch->save();

                return $newBatch;
            }

            // 3. Successor Operation: reuse this OP's own active WIP batch (partial logs feed 1 batch), or create a NEW WIP batch linked to predecessor batch(es)
            $ownOpBatch = ProductionBatch::where('tenant_id', $tenantId)
                ->where('production_order_id', $order->id)
                ->where('source_operation_id', $operation->id)
                ->whereNotIn('status', [ProductionBatch::STATUS_CANCELLED, ProductionBatch::STATUS_CONSUMED])
                ->orderBy('id', 'asc')
                ->lockForUpdate()
                ->first();
            if ($ownOpBatch) {
                return $ownOpBatch;
            }

            $targetQty = (float) ($operation->target_produced_qty > 0 ? $operation->target_produced_qty : $order->quantity_ordered);
            $batchProductId = $operation->source_product_id ?? $order->product_id;
            $newOpBatch = $this->createBatch(
                $tenantId,
                $order->id,
                $batchProductId,
                max($quantityProduced, $targetQty),
                ProductionBatch::STATUS_IN_PROGRESS,
                null,
                "WIP batch for OP{$operation->sequence} ({$operation->name})",
                true,
                null,
                'OP' . $operation->sequence
            );
            $newOpBatch->current_operation_id = $operation->id;
            $newOpBatch->source_operation_id = $operation->id;
            $newOpBatch->save();

            // Link predecessor OP WIP batch(es) -> this new OP WIP batch (Option 2 batch-first genealogy)
            $prevOpIds = $operation->predecessorDependencies()->pluck('production_order_operations.id')->all();
            if ($operation->previous_operation_id) {
                $prevOpIds[] = (int) $operation->previous_operation_id;
            }
            $prevOpIds = array_values(array_unique(array_filter($prevOpIds)));
            if (!empty($prevOpIds)) {
                $predBatches = ProductionBatch::where('tenant_id', $tenantId)
                    ->where('production_order_id', $order->id)
                    ->whereIn('source_operation_id', $prevOpIds)
                    ->whereNotIn('status', [ProductionBatch::STATUS_CANCELLED])
                    ->get();
                foreach ($predBatches as $pb) {
                    ProductionBatchGenealogy::create([
                        'tenant_id' => $tenantId,
                        'parent_batch_id' => $pb->id,
                        'child_batch_id' => $newOpBatch->id,
                        'type' => 'operation_transfer',
                        'quantity' => $quantityProduced > 0 ? $quantityProduced : (float) $pb->planned_quantity,
                    ]);
                }
            }

            return $newOpBatch;
        });
    }

    /**
     * Create a linked overflow child batch for excess production beyond batch capacity.
     */
    public function createOverflowBatch(
        ProductionBatch $parentBatch,
        float $overflowQty,
        \App\Domains\Production\Models\ProductionOrderOperation $operation
    ): ProductionBatch {
        return DB::transaction(function () use ($parentBatch, $overflowQty, $operation) {
            $child = $this->createBatch(
                $parentBatch->tenant_id,
                $parentBatch->production_order_id,
                $parentBatch->product_id,
                $overflowQty,
                ProductionBatch::STATUS_IN_PROGRESS,
                $parentBatch->expiry_date ? $parentBatch->expiry_date->toDateString() : null,
                "Overflow batch created from parent batch #{$parentBatch->batch_number} at operation #{$operation->sequence}."
            );

            $child->current_operation_id = $operation->id;
            $child->source_operation_id = $operation->id;
            $child->save();

            // Record genealogy link
            ProductionBatchGenealogy::create([
                'tenant_id' => $parentBatch->tenant_id,
                'parent_batch_id' => $parentBatch->id,
                'child_batch_id' => $child->id,
                'type' => 'split',
                'quantity' => $overflowQty,
            ]);

            ProductionLotTrace::create([
                'tenant_id' => $parentBatch->tenant_id,
                'source_type' => 'batch',
                'source_id' => $parentBatch->id,
                'target_type' => 'batch',
                'target_id' => $child->id,
                'quantity' => $overflowQty,
                'remarks' => "Overflow batch trace from parent batch {$parentBatch->batch_number}.",
            ]);

            return $child;
        });
    }

    /**
     * Get operation-specific, routing-aware batch queue categorized into active, waiting transfer, blocked, completed, and waiting input.
     */
    public function getOperationBatchQueue(
        \App\Domains\Production\Models\ProductionOrderOperation $operation,
        ?int $operatorId = null
    ): array {
        $tenantId = $operation->tenant_id;
        $orderId = $operation->production_order_id;
        $opProductId = $operation->source_product_id ?? $operation->order?->product_id;

        // Resolve explicit predecessor and successor relationships first
        $prevOp = null;
        if ($operation->previous_operation_id) {
            $prevOp = \App\Domains\Production\Models\ProductionOrderOperation::where('tenant_id', $tenantId)
                ->where('production_order_id', $orderId)
                ->find($operation->previous_operation_id);
        }
        if (!$prevOp) {
            $prevOp = $operation->predecessorDependencies()
                ->where('production_order_operations.production_order_id', $orderId)
                ->first();
        }
        if (!$prevOp) {
            $prevOp = \App\Domains\Production\Models\ProductionOrderOperation::where('tenant_id', $tenantId)
                ->where('production_order_id', $orderId)
                ->where(function ($q) use ($operation) {
                    if ($operation->source_product_id) {
                        $q->where('source_product_id', $operation->source_product_id);
                    } else {
                        $q->whereNull('source_product_id');
                    }
                })
                ->where('sequence', '<', $operation->sequence)
                ->orderBy('sequence', 'desc')
                ->first();
        }

        // Prefer explicit wip_source_operation_ids consumer before falling back to previous_operation_id / sequence
        $nextOp = \App\Domains\Production\Models\ProductionOrderOperation::where('tenant_id', $tenantId)
            ->where('production_order_id', $orderId)
            ->where('id', '!=', $operation->id)
            ->whereNull('rework_order_id')
            ->orderBy('sequence', 'asc')
            ->get()
            ->first(fn ($candidate) => in_array((int) $operation->id, $candidate->resolvedWipSourceOpIds(), true));

        if (!$nextOp) {
            $nextOp = \App\Domains\Production\Models\ProductionOrderOperation::where('tenant_id', $tenantId)
                ->where('production_order_id', $orderId)
                ->where('previous_operation_id', $operation->id)
                ->first();
        }
        if (!$nextOp) {
            $nextOp = $operation->successorDependencies()
                ->where('production_order_operations.production_order_id', $orderId)
                ->first();
        }
        if (!$nextOp) {
            $nextOp = \App\Domains\Production\Models\ProductionOrderOperation::where('tenant_id', $tenantId)
                ->where('production_order_id', $orderId)
                ->where(function ($q) use ($operation) {
                    if ($operation->source_product_id) {
                        $q->where('source_product_id', $operation->source_product_id);
                    } else {
                        $q->whereNull('source_product_id');
                    }
                })
                ->where('sequence', '>', $operation->sequence)
                ->orderBy('sequence', 'asc')
                ->first();
        }

        // Determine if initial routing operation for this production order
        $isFirstOp = $operation->isEntryOperation() && $prevOp === null;

        // Scope strictly to batches belonging to THIS operation (never show OP20's batch on OP10 or vice versa)
        $batches = ProductionBatch::where('tenant_id', $tenantId)
            ->where('production_order_id', $orderId)
            ->where(function ($q) use ($opProductId) {
                if ($opProductId) {
                    $q->where('product_id', $opProductId);
                }
            })
            ->where(function ($q) use ($operation) {
                $q->where('source_operation_id', $operation->id)
                    ->orWhere(function ($q2) use ($operation) {
                        $q2->whereNull('source_operation_id')
                            ->where('current_operation_id', $operation->id);
                    });
            })
            ->whereNotIn('status', [ProductionBatch::STATUS_CANCELLED, ProductionBatch::STATUS_CONSUMED, ProductionBatch::STATUS_SCRAPPED])
            ->get();

        // Eager load grouped logs, WIP transactions, scraps, reworks to avoid N+1
        $logs = \App\Domains\Production\Models\ProductionOrderProgressLog::where('tenant_id', $tenantId)
            ->where('production_order_id', $orderId)
            ->get();

        $wipTxs = \App\Domains\Production\Models\ProductionWipTransaction::where('tenant_id', $tenantId)
            ->where('production_order_id', $orderId)
            ->get();

        $scraps = \App\Domains\Production\Models\ProductionOrderScrap::where('tenant_id', $tenantId)
            ->where('production_order_id', $orderId)
            ->get();

        $reworks = \App\Domains\Production\Models\ProductionOrderRework::where('tenant_id', $tenantId)
            ->where('production_order_id', $orderId)
            ->get();

        $queue = [
            'active' => [],
            'waiting_transfer' => [],
            'blocked' => [],
            'completed' => [],
            'waiting_input' => [],
            'meta' => [
                'is_first_op' => $isFirstOp,
                'previous_op' => $prevOp,
                'next_op' => $nextOp,
                'current_op' => $operation,
            ],
        ];

        foreach ($batches as $batch) {
            $batchLogs = $logs->where('production_batch_id', $batch->id);
            $batchWip = $wipTxs->where('production_batch_id', $batch->id);
            $batchScraps = $scraps->where('production_batch_id', $batch->id);
            $batchReworks = $reworks->where('production_batch_id', $batch->id);

            // Operation-level quantities
            $reworkCompletedAtOp = (float) $batchWip->where('from_operation_id', $operation->routing_operation_id)
                ->where('transaction_type', 'rework_completed')
                ->sum('quantity');
            $reworkFailedScrappedAtOp = (float) $batchWip->where('from_operation_id', $operation->routing_operation_id)
                ->where('transaction_type', 'rework_failed_scrapped')
                ->sum('quantity');
            $processedAtOp = (float) ($batch->carried_good_qty ?? 0) + (float) $batchLogs->where('operation_id', $operation->id)->sum('quantity_produced') + $reworkCompletedAtOp;

            $logScrapAtOp = (float) $batchLogs->where('operation_id', $operation->id)->sum('quantity_scrapped');
            $disposalScrapAtOp = (float) $batchScraps->where('production_order_operation_id', $operation->id)->sum('quantity');
            $scrapAtOp = (float) ($batch->carried_scrap_qty ?? 0) + max($disposalScrapAtOp, $logScrapAtOp);

            $reworkAtOp = (float) ($batch->carried_rework_qty ?? 0) + (float) $batchReworks->where('production_order_operation_id', $operation->id)->where('status', 'pending')->sum('quantity');
            $logRejectedAtOp = (float) $batchLogs->where('operation_id', $operation->id)->sum('quantity_rejected');
            $rejectedAtOp = (float) ($batch->carried_rejected_qty ?? 0) + max($reworkAtOp - (float) ($batch->carried_rework_qty ?? 0), $logRejectedAtOp);
            $pendingRejectedAtOp = max(0.0, $rejectedAtOp - $reworkCompletedAtOp - $reworkFailedScrappedAtOp);

            $opRoutingId = (int) ($operation->routing_operation_id ?? $operation->id);
            $transferredIn = (float) $batchWip
                ->filter(fn($w) => (int) $w->to_operation_id === $opRoutingId && $w->transaction_type === 'transferred')
                ->sum('quantity');

            $prevOverlap = (bool) ($prevOp?->queue_threshold_enabled ?? $prevOp?->overlap_enabled ?? false);
            if ($prevOp && $transferredIn <= 0 && $prevOverlap) {
                $prevRoutingId = (int) ($prevOp->routing_operation_id ?? $prevOp->id);
                $reworkCompletedAtPrev = (float) $batchWip
                    ->filter(fn($w) => (int) $w->from_operation_id === $prevRoutingId && $w->transaction_type === 'rework_completed')
                    ->sum('quantity');
                $goodAtPrevOp = (float) $batchLogs->where('operation_id', $prevOp->id)->sum('quantity_produced') + $reworkCompletedAtPrev;
                
                $transferThreshold = $prevOp->effectiveThresholdQty();
                if ($transferThreshold <= 0 || $goodAtPrevOp >= $transferThreshold || $prevOp->status === \App\Domains\Production\Models\ProductionOrderOperation::STATUS_COMPLETED) {
                    $transferredIn = max($transferredIn, $goodAtPrevOp);
                }
            }

            // Transferred OUT from current operation to successor OR converted to Finished Goods
            $transferredOut = (float) $batchWip
                ->filter(fn($w) => (int) $w->from_operation_id === $opRoutingId && in_array($w->transaction_type, ['transferred', 'converted_to_finished_goods'], true))
                ->sum('quantity');

            // If final operation, also sum finished goods conversion transactions for this batch
            if (!$nextOp) {
                $fgConvertedOut = (float) \App\Domains\Production\Models\ProductionWipTransaction::where('tenant_id', $batch->tenant_id)
                    ->where('production_order_id', $operation->production_order_id)
                    ->where(function ($q) use ($batch) {
                        $q->where('production_batch_id', $batch->id)
                            ->orWhereHas('wip', fn($w) => $w->where('production_batch_id', $batch->id));
                    })
                    ->where('transaction_type', 'converted_to_finished_goods')
                    ->sum('quantity');

                $transferredOut = max($transferredOut, $fgConvertedOut);
            }

            // Input available & remaining processable quantity
            // Keep schedule dependency ($prevOp / $isFirstOp) separate from WIP material consumption ($usesUpstreamWip)
            $usesUpstreamWip = !empty($operation->resolvedWipSourceOpIds());
            $totalInputConsumed = $processedAtOp + $pendingRejectedAtOp + $scrapAtOp;

            if (!$usesUpstreamWip) {
                $inputAvailable = max(0.0, (float) $batch->planned_quantity - $totalInputConsumed);
                $totalInputReceived = (float) $batch->planned_quantity;
            } else {
                $inputAvailable = max(0.0, $transferredIn - $totalInputConsumed);
                $totalInputReceived = $transferredIn;
            }

            $remainingToProcess = max(0.0, $inputAvailable);
            $goodAtOp = $processedAtOp;

            // Gate transferable good qty on approved QC when operation requires QC
            $isQcRequired = (bool) ($operation->quality_required || ($operation->routingOperation?->quality_required ?? false));
            $transferableGoodQty = $goodAtOp;
            $qcPendingAtOp = 0.0;
            if ($isQcRequired) {
                $approvedPassedQty = (float) \App\Domains\Production\Models\ProductionQualityInspection::where('tenant_id', $tenantId)
                    ->where('production_order_id', $orderId)
                    ->where(fn ($sub) => $sub->whereNull('batch_id')->orWhere('batch_id', $batch->id))
                    ->where('production_order_operation_id', $operation->id)
                    ->where('status', 'approved')
                    ->sum('passed_qty');
                $transferableGoodQty = min($goodAtOp, $approvedPassedQty);
                $qcPendingAtOp = max(0.0, round($goodAtOp - $approvedPassedQty - $pendingRejectedAtOp, 4));
            }

            // Ready to transfer forward
            $readyToTransfer = $nextOp ? max(0.0, $transferableGoodQty - $transferredOut) : 0.0;

            // Check holds / quality blocking
            $isBlocked = ($batch->status === ProductionBatch::STATUS_BLOCKED || $batch->status === 'quarantine');
            $hasPendingRework = ($batchReworks->whereIn('production_order_operation_id', [$operation->id, $operation->routing_operation_id])->where('status', 'pending')->isNotEmpty()) || ($pendingRejectedAtOp > 0);

            // Determine Display State
            if ($isBlocked) {
                $displayStatus = 'BLOCKED';
            } elseif ($hasPendingRework) {
                $displayStatus = 'REWORK';
            } elseif (!$usesUpstreamWip && $totalInputConsumed >= $batch->planned_quantity && $readyToTransfer <= 0 && $pendingRejectedAtOp <= 0 && $qcPendingAtOp <= 0) {
                $displayStatus = 'COMPLETED_AT_OPERATION';
            } elseif ($usesUpstreamWip && $transferredIn > 0 && $remainingToProcess <= 0 && $readyToTransfer <= 0 && $pendingRejectedAtOp <= 0 && $qcPendingAtOp <= 0) {
                $displayStatus = 'COMPLETED_AT_OPERATION';
            } elseif (($processedAtOp > 0 || $scrapAtOp > 0 || $rejectedAtOp > 0) && $remainingToProcess <= 0 && $readyToTransfer > 0 && $pendingRejectedAtOp <= 0) {
                $displayStatus = 'WAITING_FOR_TRANSFER';
            } elseif (($processedAtOp > 0 || $scrapAtOp > 0 || $rejectedAtOp > 0) && ($remainingToProcess > 0 || $pendingRejectedAtOp > 0)) {
                $displayStatus = 'PARTIALLY_PROCESSED';
            } elseif ($qcPendingAtOp > 0) {
                $displayStatus = 'AWAITING_QC';
            } elseif ($processedAtOp == 0 && $scrapAtOp == 0 && $rejectedAtOp == 0 && $totalInputReceived > 0 && $remainingToProcess > 0) {
                $displayStatus = 'READY';
            } else {
                $displayStatus = 'WAITING_FOR_INPUT';
            }

            $canLogProgress = ($remainingToProcess > 0 || $pendingRejectedAtOp > 0) && !$isBlocked;
            $canTransfer = ($nextOp !== null) && ($readyToTransfer > 0) && !$isBlocked;
            $canSplit = ((float) $batch->planned_quantity > 0) && !$isBlocked && !in_array($batch->status, [ProductionBatch::STATUS_CONSUMED, ProductionBatch::STATUS_CANCELLED, ProductionBatch::STATUS_SCRAPPED], true);
            $canPrintLabel = true;

            $item = [
                'batch' => $batch,
                'planned_quantity' => (float) $batch->planned_quantity,
                'input_received' => $totalInputReceived,
                'input_available' => $inputAvailable,
                'processed_at_operation' => $processedAtOp,
                'good_at_operation' => $goodAtOp,
                'scrap_at_operation' => $scrapAtOp,
                'rework_at_operation' => $reworkAtOp,
                'rejected_at_operation' => $rejectedAtOp,
                'rework_completed_at_operation' => $reworkCompletedAtOp,
                'rework_failed_scrapped_at_operation' => $reworkFailedScrappedAtOp,
                'pending_rejected_at_operation' => $pendingRejectedAtOp,
                'qc_pending_at_operation' => $qcPendingAtOp,
                'transferred_to_next' => $transferredOut,
                'remaining_to_process' => $remainingToProcess,
                'ready_to_transfer' => $readyToTransfer,
                'previous_operation' => $prevOp,
                'next_operation' => $nextOp,
                'display_status' => $displayStatus,
                'can_log_progress' => $canLogProgress,
                'can_transfer' => $canTransfer,
                'can_split' => $canSplit,
                'can_print_label' => $canPrintLabel,
            ];

            // Assign to queue categories
            if ($displayStatus === 'BLOCKED' || $displayStatus === 'AWAITING_QC') {
                $queue['blocked'][] = $item;
            } elseif ($displayStatus === 'COMPLETED_AT_OPERATION') {
                $queue['completed'][] = $item;
            } elseif ($displayStatus === 'WAITING_FOR_TRANSFER') {
                $queue['waiting_transfer'][] = $item;
            } elseif ($displayStatus === 'READY' || $displayStatus === 'PARTIALLY_PROCESSED' || $displayStatus === 'REWORK') {
                $queue['active'][] = $item;
            } else {
                $queue['waiting_input'][] = $item;
            }
        }

        return $queue;
    }

    /**
     * Reconcile a batch's actual_quantity to include both direct progress logs and completed rework output.
     */
    public function reconcileBatchActualQuantity(int $batchId): ProductionBatch
    {
        $batch = ProductionBatch::findOrFail($batchId);
        $tenantId = $batch->tenant_id;
        $orderId = $batch->production_order_id;

        $finalOp = \App\Domains\Production\Models\ProductionOrderOperation::where('tenant_id', $tenantId)
            ->where('production_order_id', $orderId)
            ->orderBy('sequence', 'desc')
            ->first();

        if (!$finalOp) {
            return $batch;
        }

        $directProduced = (float) \App\Domains\Production\Models\ProductionOrderProgressLog::where('tenant_id', $tenantId)
            ->where('production_order_id', $orderId)
            ->where('production_batch_id', $batchId)
            ->where('operation_id', $finalOp->id)
            ->sum('quantity_produced');

        $reworkCompleted = (float) \App\Domains\Production\Models\ProductionOrderRework::where('tenant_id', $tenantId)
            ->where('production_order_id', $orderId)
            ->where('production_batch_id', $batchId)
            ->where('status', 'completed')
            ->sum('quantity');

        $reconciledActual = $directProduced + $reworkCompleted;

        if ($reconciledActual > $batch->actual_quantity) {
            $batch->actual_quantity = $reconciledActual;
            if ($batch->actual_quantity >= $batch->planned_quantity && $batch->planned_quantity > 0) {
                $batch->status = ProductionBatch::STATUS_COMPLETED;
            }
            $batch->save();
        }

        return $batch;
    }

    /**
     * Record component consumption genealogy between parent and predecessor batch/operation. (F-03)
     */
    public function recordComponentConsumptionGenealogy(
        ProductionOrder $order,
        ProductionOrderOperation $parentOp,
        ProductionOrderOperation $predOp,
        float $quantity,
        ?int $userId = null,
        ?int $parentBatchId = null,
        ?int $childBatchId = null
    ): void {
        $parentBatch = $parentBatchId
            ? ProductionBatch::where('tenant_id', $order->tenant_id)->find($parentBatchId)
            : ProductionBatch::where('tenant_id', $order->tenant_id)
                ->where('production_order_id', $order->id)
                ->first();

        if (!$parentBatch) {
            $parentBatch = ProductionBatch::create([
                'tenant_id' => $order->tenant_id,
                'production_order_id' => $order->id,
                'batch_number' => 'BAT-' . $order->order_number . '-01',
                'product_id' => $order->product_id,
                'planned_quantity' => $order->quantity_ordered,
                'status' => 'released',
            ]);
        }

        $childBatch = $childBatchId
            ? ProductionBatch::where('tenant_id', $order->tenant_id)->find($childBatchId)
            : ProductionBatch::where('tenant_id', $order->tenant_id)
                ->where('production_order_id', $order->id)
                ->where('product_id', $predOp->source_product_id)
                ->first();

        if ($parentBatch) {
            $effectiveChildBatchId = $childBatch?->id ?? $parentBatch->id;

            // Bonus Bug #5 fix: never silently drop legitimate repeat events with the same quantity; record per consumption event
            ProductionBatchGenealogy::create([
                'tenant_id' => $order->tenant_id,
                'parent_batch_id' => $parentBatch->id,
                'child_batch_id' => $effectiveChildBatchId,
                'component_product_id' => $predOp->source_product_id,
                'quantity' => $quantity,
                'type' => 'component_consumption',
                'recorded_by' => $userId,
            ]);
        }
    }
}
