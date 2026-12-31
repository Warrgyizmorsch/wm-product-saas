<?php

namespace App\Domains\Production\Services;

use App\Domains\Inventory\Models\Product;
use App\Domains\Production\Models\ProductionBatch;
use App\Domains\Production\Models\ProductionLotTrace;
use App\Domains\Production\Models\ProductionOrder;
use App\Domains\Production\Models\ProductionOrderOperation;
use App\Domains\Production\Models\ProductionSerialBatchHistory;
use App\Domains\Production\Models\ProductionSerialNumber;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class SerialNumberService
{
    /**
     * Build the standard WIP serial prefix for an order operation: WIP-{ORDER}-OP{SEQ}-
     */
    public function wipPrefix(ProductionOrder $order, ProductionOrderOperation $op): string
    {
        return 'WIP-' . preg_replace('/[^A-Za-z0-9]/', '', (string) $order->order_number) . '-OP' . $op->sequence . '-';
    }

    /**
     * Write an immutable serial-to-batch movement history record.
     */
    public function recordBatchHistory(
        int $tenantId,
        int $orderId,
        ?int $opId,
        int $serialId,
        ?int $fromBatchId,
        ?int $toBatchId,
        float $quantity,
        string $reason,
        ?int $userId = null,
        ?string $remarks = null
    ): ProductionSerialBatchHistory {
        return ProductionSerialBatchHistory::create([
            'tenant_id'                     => $tenantId,
            'production_order_id'           => $orderId,
            'production_order_operation_id' => $opId,
            'production_serial_number_id'   => $serialId,
            'from_batch_id'                 => $fromBatchId,
            'to_batch_id'                   => $toBatchId,
            'quantity'                      => round($quantity, 4),
            'reason'                        => $reason,
            'moved_by'                      => $userId ?? auth()->id(),
            'moved_at'                      => now(),
            'remarks'                       => $remarks,
        ]);
    }

    /**
     * Automatically create planned WIP serials when an operation starts.
     * Skips flexible continuous items so the operator can define the size breakdown first.
     *
     * @return array<int, ProductionSerialNumber>
     */
    public function ensurePlannedSerialsForOperation(
        ProductionOrder $order,
        ProductionOrderOperation $op,
        ?ProductionBatch $batch = null
    ): array {
        $mode = (string) ($order->production_mode ?? 'standard');
        if (!in_array($mode, ['serial', 'batch_and_serial'], true) || $op->isRework()) {
            return [];
        }

        // Idempotent: if this operation already has serials, return them
        $existing = ProductionSerialNumber::withoutGlobalScopes()
            ->where('tenant_id', $order->tenant_id)
            ->where('production_order_id', $order->id)
            ->where('current_operation_id', $op->id)
            ->orderBy('id')
            ->get();
        if ($existing->isNotEmpty()) {
            return $existing->all();
        }

        $productId = (int) ($op->source_product_id ?? $order->product_id);
        $product = Product::withoutGlobalScopes()->find($productId);

        // Flexible continuous items require the operator to define each serial's size before creating them
        if ($product && $product->serial_sizing_mode === 'flexible') {
            return [];
        }

        $targetQty = (float) ($op->target_produced_qty > 0 ? $op->target_produced_qty : $order->quantity_ordered);
        if ($targetQty <= 0) {
            return [];
        }

        // Determine per-serial quantities (fixed continuous vs discrete)
        $sizes = [];
        if ($product && $product->serial_sizing_mode === 'fixed' && (float) ($product->serial_base_qty ?? 0) > 0) {
            $base = (float) $product->serial_base_qty;
            $rem = round($targetQty, 4);
            while ($rem > 0.0001) {
                $chunk = min($base, $rem);
                $sizes[] = round($chunk, 4);
                $rem = round($rem - $chunk, 4);
            }
        } else {
            $count = (int) ceil($targetQty);
            for ($i = 0; $i < $count; $i++) {
                $sizes[] = 1.0;
            }
        }

        return $this->createWipSerialsWithSizes($order, $op, $sizes, $batch?->id, auth()->id());
    }

    /**
     * Operator-defined size breakdown for flexible continuous items.
     * Enforces strict sum(sizes) == op target qty.
     *
     * @param  array<int, float|int|string>  $sizes
     * @return array<int, ProductionSerialNumber>
     */
    public function defineFlexibleSerialSizes(
        int $tenantId,
        int $orderId,
        int $opId,
        array $sizes,
        ?int $batchId = null,
        ?int $userId = null
    ): array {
        return DB::transaction(function () use ($tenantId, $orderId, $opId, $sizes, $batchId, $userId) {
            $order = ProductionOrder::withoutGlobalScopes()->where('tenant_id', $tenantId)->findOrFail($orderId);
            $op = ProductionOrderOperation::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('production_order_id', $orderId)->findOrFail($opId);

            if (!in_array((string) ($order->production_mode ?? 'standard'), ['serial', 'batch_and_serial'], true)) {
                throw new InvalidArgumentException('Serial sizing is only available on serial or batch & serial production orders.');
            }

            $existingCount = ProductionSerialNumber::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('production_order_id', $orderId)
                ->where('current_operation_id', $opId)
                ->count();
            if ($existingCount > 0) {
                throw new InvalidArgumentException('WIP serial numbers are already generated for this operation.');
            }

            $cleanSizes = [];
            foreach ($sizes as $raw) {
                $val = round((float) $raw, 4);
                if ($val <= 0) {
                    throw new InvalidArgumentException('Every serial quantity must be greater than zero.');
                }
                $cleanSizes[] = $val;
            }
            if (empty($cleanSizes)) {
                throw new InvalidArgumentException('Please enter at least one serial quantity.');
            }

            $targetQty = round((float) ($op->target_produced_qty > 0 ? $op->target_produced_qty : $order->quantity_ordered), 4);
            $sum = round(array_sum($cleanSizes), 4);
            if (abs($sum - $targetQty) > 0.0001) {
                throw new InvalidArgumentException("Total serial quantity ({$sum}) must exactly match operation target ({$targetQty}).");
            }

            $resolvedBatchId = $batchId;
            if (!$resolvedBatchId && ($order->production_mode ?? 'standard') === 'batch_and_serial') {
                $resolvedBatchId = ProductionBatch::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('production_order_id', $orderId)
                    ->where('current_operation_id', $opId)
                    ->whereNotIn('status', [ProductionBatch::STATUS_CANCELLED, ProductionBatch::STATUS_CONSUMED, ProductionBatch::STATUS_SCRAPPED])
                    ->orderBy('id')
                    ->value('id');
                if (!$resolvedBatchId) {
                    throw new InvalidArgumentException('An active WIP batch is required for Batch & Serial tracking.');
                }
            }

            return $this->createWipSerialsWithSizes($order, $op, $cleanSizes, $resolvedBatchId ? (int) $resolvedBatchId : null, $userId);
        });
    }

    /**
     * Create planned WIP serial numbers following WIP-{ORDER}-OP{SEQ}-XXXXXX.
     *
     * @param  array<int, float>  $sizes
     * @return array<int, ProductionSerialNumber>
     */
    private function createWipSerialsWithSizes(
        ProductionOrder $order,
        ProductionOrderOperation $op,
        array $sizes,
        ?int $batchId,
        ?int $userId
    ): array {
        return DB::transaction(function () use ($order, $op, $sizes, $batchId, $userId) {
            $tenantId = (int) $order->tenant_id;
            $productId = (int) ($op->source_product_id ?? $order->product_id);
            $prefix = $this->wipPrefix($order, $op);

            $currentNum = ProductionSerialNumber::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('serial_number', 'like', $prefix . '%')
                ->count() + 1;

            $created = [];
            foreach ($sizes as $qty) {
                $numStr = $prefix . str_pad((string) $currentNum, 6, '0', STR_PAD_LEFT);
                while (ProductionSerialNumber::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('serial_number', $numStr)
                    ->exists()
                ) {
                    $currentNum++;
                    $numStr = $prefix . str_pad((string) $currentNum, 6, '0', STR_PAD_LEFT);
                }

                $serial = ProductionSerialNumber::create([
                    'tenant_id'            => $tenantId,
                    'production_order_id'  => $order->id,
                    'batch_id'             => $batchId,
                    'current_operation_id' => $op->id,
                    'product_id'           => $productId,
                    'serial_number'        => $numStr,
                    'quantity'             => round((float) $qty, 4),
                    'status'               => ProductionSerialNumber::STATUS_PLANNED,
                ]);

                ProductionLotTrace::create([
                    'tenant_id'   => $tenantId,
                    'source_type' => 'order',
                    'source_id'   => $order->id,
                    'target_type' => 'serial',
                    'target_id'   => $serial->id,
                    'quantity'    => round((float) $qty, 4),
                    'remarks'     => "Auto-planned WIP serial for OP{$op->sequence}.",
                ]);

                if ($batchId) {
                    $this->recordBatchHistory(
                        $tenantId,
                        (int) $order->id,
                        (int) $op->id,
                        (int) $serial->id,
                        null,
                        $batchId,
                        (float) $qty,
                        ProductionSerialBatchHistory::REASON_AUTO_CREATE,
                        $userId,
                        "Auto-assigned to WIP batch on OP{$op->sequence} start."
                    );
                }

                $created[] = $serial;
                $currentNum++;
            }

            app(ProductionEventService::class)->writeEvent($tenantId, [
                'production_order_id' => $order->id,
                'event_type'          => 'Serial Generated',
                'title'               => 'WIP Serials Auto-Planned',
                'description'         => 'Auto-generated ' . count($created) . " WIP serial(s) ({$prefix}*) for OP{$op->sequence}.",
                'severity'            => 'info',
                'event_source'        => 'SerialNumberService',
            ]);

            return $created;
        });
    }

    /**
     * Advance existing planned/in-progress WIP serials when progress, scrap, or rejection is logged.
     * Avoids stamping duplicate planned serials over already-created slots.
     */
    public function advanceSerialStatusesForOutput(
        ProductionOrder $order,
        ProductionOrderOperation $op,
        ?ProductionBatch $batch,
        float $produced,
        float $scrapped = 0.0,
        float $rejected = 0.0
    ): void {
        $mode = (string) ($order->production_mode ?? 'standard');
        if (!in_array($mode, ['serial', 'batch_and_serial'], true) || $op->isRework()) {
            return;
        }

        // Ensure planned serials exist first (idempotent; skips flexible items without sizing)
        $this->ensurePlannedSerialsForOperation($order, $op, $batch);

        $isQcRequired = (bool) ($op->quality_required || ($op->routingOperation?->quality_required ?? false));
        $goodTargetStatus = $isQcRequired ? ProductionSerialNumber::STATUS_QC_PENDING : ProductionSerialNumber::STATUS_PRODUCED;

        $applyStatus = function (float $qty, string $newStatus) use ($order, $op, $batch): void {
            if ($qty <= 0) {
                return;
            }
            $candidates = ProductionSerialNumber::withoutGlobalScopes()
                ->where('tenant_id', $order->tenant_id)
                ->where('production_order_id', $order->id)
                ->where('current_operation_id', $op->id)
                ->when($batch && ($order->production_mode ?? 'standard') === 'batch_and_serial', fn ($q) => $q->where('batch_id', $batch->id))
                ->whereIn('status', [ProductionSerialNumber::STATUS_PLANNED, ProductionSerialNumber::STATUS_IN_PROGRESS])
                ->orderBy('id')
                ->get();

            $remaining = round($qty, 4);
            foreach ($candidates as $sn) {
                if ($remaining <= 0.0001) {
                    break;
                }
                $snQty = max(0.0001, (float) ($sn->quantity ?: 1.0));
                $updates = ['status' => $newStatus];
                if ($newStatus === ProductionSerialNumber::STATUS_PRODUCED || $newStatus === ProductionSerialNumber::STATUS_QC_PENDING) {
                    $updates['manufactured_at'] = $sn->manufactured_at ?? now();
                }
                $sn->update($updates);
                $remaining = round($remaining - $snQty, 4);
            }
        };

        $applyStatus($produced, $goodTargetStatus);
        $applyStatus($scrapped, ProductionSerialNumber::STATUS_SCRAPPED);
        $applyStatus($rejected, ProductionSerialNumber::STATUS_REWORK);
    }

    /**
     * Swap whole serial records between two active batches of the SAME order & operation.
     * Unified invariant handles both discrete (N <-> N pcs) and continuous (e.g. 250 m <-> 100 m + 150 m):
     *   sum(fromA.qty) == sum(fromB.qty) AND per-status qty sums match exactly.
     *
     * @param  array<int, int>  $serialIdsFromA
     * @param  array<int, int>  $serialIdsFromB
     */
    public function swapSerialsBetweenBatches(
        int $tenantId,
        int $orderId,
        int $opId,
        int $batchAId,
        int $batchBId,
        array $serialIdsFromA,
        array $serialIdsFromB,
        ?int $userId = null,
        ?string $remarks = null
    ): void {
        if ($batchAId === $batchBId) {
            throw new InvalidArgumentException('Choose two different batches to swap serials between.');
        }

        $idsA = array_values(array_unique(array_map('intval', array_filter($serialIdsFromA))));
        $idsB = array_values(array_unique(array_map('intval', array_filter($serialIdsFromB))));
        if (empty($idsA) || empty($idsB)) {
            throw new InvalidArgumentException('Select at least one serial number from each batch to swap.');
        }

        DB::transaction(function () use ($tenantId, $orderId, $opId, $batchAId, $batchBId, $idsA, $idsB, $userId, $remarks) {
            $batchA = ProductionBatch::withoutGlobalScopes()->where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($batchAId);
            $batchB = ProductionBatch::withoutGlobalScopes()->where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($batchBId);

            foreach ([$batchA, $batchB] as $b) {
                if ((int) $b->production_order_id !== $orderId) {
                    throw new InvalidArgumentException("Batch {$b->batch_number} does not belong to this production order.");
                }
                if ((int) ($b->current_operation_id ?? 0) !== $opId && (int) ($b->source_operation_id ?? 0) !== $opId) {
                    throw new InvalidArgumentException("Batch {$b->batch_number} does not belong to this operation scope.");
                }
                if (in_array($b->status, [ProductionBatch::STATUS_CONSUMED, ProductionBatch::STATUS_CANCELLED, ProductionBatch::STATUS_SCRAPPED], true)) {
                    throw new InvalidArgumentException("Batch {$b->batch_number} is {$b->status} and cannot swap serials.");
                }
            }

            $serialsA = ProductionSerialNumber::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('production_order_id', $orderId)
                ->where('batch_id', $batchAId)
                ->whereIn('id', $idsA)
                ->lockForUpdate()
                ->get();
            $serialsB = ProductionSerialNumber::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('production_order_id', $orderId)
                ->where('batch_id', $batchBId)
                ->whereIn('id', $idsB)
                ->lockForUpdate()
                ->get();

            if ($serialsA->count() !== count($idsA) || $serialsB->count() !== count($idsB)) {
                throw new InvalidArgumentException('One or more selected serial numbers do not belong to the specified batch.');
            }

            $sumA = round((float) $serialsA->sum(fn ($s) => (float) ($s->quantity ?: 1.0)), 4);
            $sumB = round((float) $serialsB->sum(fn ($s) => (float) ($s->quantity ?: 1.0)), 4);
            if (abs($sumA - $sumB) > 0.0001) {
                throw new InvalidArgumentException("Swap quantities must match exactly ({$batchA->batch_number}: {$sumA} vs {$batchB->batch_number}: {$sumB}).");
            }

            $serialBucket = fn (string $status): string => match (strtolower($status)) {
                'produced', 'qc_pending' => 'good',
                'scrapped'               => 'scrap',
                'rework', 'reworked'     => 'rework',
                default                  => 'rem',
            };
            $bucketTotals = function ($collection) use ($serialBucket): array {
                $totals = ['good' => 0.0, 'scrap' => 0.0, 'rework' => 0.0, 'rem' => 0.0];
                foreach ($collection as $s) {
                    $bKey = $serialBucket((string) $s->status);
                    $totals[$bKey] = round($totals[$bKey] + (float) ($s->quantity ?: 1.0), 4);
                }
                return $totals;
            };

            $totA = $bucketTotals($serialsA);
            $totB = $bucketTotals($serialsB);

            // Auto-adjust batch bucket counts so swapped statuses stay reflected on both batches
            $applyDelta = function (ProductionBatch $batch, array $gain, array $lose): void {
                $dGood   = round($gain['good'] - $lose['good'], 4);
                $dScrap  = round($gain['scrap'] - $lose['scrap'], 4);
                $dRework = round($gain['rework'] - $lose['rework'], 4);

                if (abs($dGood) <= 0.0001 && abs($dScrap) <= 0.0001 && abs($dRework) <= 0.0001) {
                    return;
                }

                $newActual = max(0.0, round((float) $batch->actual_quantity + $dGood, 4));
                $newCarriedGood   = round((float) ($batch->carried_good_qty ?? 0) + $dGood, 4);
                $newCarriedScrap  = round((float) ($batch->carried_scrap_qty ?? 0) + $dScrap, 4);
                $newCarriedRework = round((float) ($batch->carried_rework_qty ?? 0) + $dRework, 4);

                $planned = (float) $batch->planned_quantity;
                if ($newActual <= 0.0001 && $newCarriedScrap <= 0.0001 && $newCarriedRework <= 0.0001) {
                    $newStatus = ProductionBatch::STATUS_PLANNED;
                } elseif ($newActual + max(0.0, $newCarriedScrap) >= $planned - 0.0001 && max(0.0, $newCarriedRework) <= 0.0001) {
                    $newStatus = ProductionBatch::STATUS_COMPLETED;
                } else {
                    $newStatus = ProductionBatch::STATUS_IN_PROGRESS;
                }

                $batch->update([
                    'actual_quantity'    => $newActual,
                    'carried_good_qty'   => $newCarriedGood,
                    'carried_scrap_qty'  => $newCarriedScrap,
                    'carried_rework_qty' => $newCarriedRework,
                    'status'             => $newStatus,
                ]);
            };

            $cleanRemarks = $remarks ?: "Swapped between {$batchA->batch_number} and {$batchB->batch_number}";
            foreach ($serialsA as $s) {
                $s->update(['batch_id' => $batchB->id]);
                $this->recordBatchHistory($tenantId, $orderId, $opId, (int) $s->id, $batchA->id, $batchB->id, (float) ($s->quantity ?: 1.0), ProductionSerialBatchHistory::REASON_SWAP, $userId, $cleanRemarks);
            }
            foreach ($serialsB as $s) {
                $s->update(['batch_id' => $batchA->id]);
                $this->recordBatchHistory($tenantId, $orderId, $opId, (int) $s->id, $batchB->id, $batchA->id, (float) ($s->quantity ?: 1.0), ProductionSerialBatchHistory::REASON_SWAP, $userId, $cleanRemarks);
            }

            $applyDelta($batchA, $totB, $totA);
            $applyDelta($batchB, $totA, $totB);

            app(ProductionEventService::class)->writeEvent($tenantId, [
                'production_order_id' => $orderId,
                'event_type'          => 'Serial Batch Swap',
                'title'               => 'Serial Numbers Swapped Between Batches',
                'description'         => "Swapped {$sumA} unit(s) between {$batchA->batch_number} and {$batchB->batch_number}.",
                'severity'            => 'info',
                'event_source'        => 'SerialNumberService',
            ]);
        });
    }

    /**
     * Kept for internal/seeder compatibility only; manual UI creation is removed.
     */
    public function generateSerials(
        int $tenantId,
        int $orderId,
        int $productId,
        int $quantity,
        string $prefix = 'SN',
        int $startNum = 1,
        ?int $batchId = null
    ): array {
        return DB::transaction(function () use ($tenantId, $orderId, $productId, $quantity, $prefix, $startNum, $batchId) {
            $serials = [];
            $currentNum = $startNum;

            for ($i = 0; $i < $quantity; $i++) {
                $numStr = $prefix . str_pad((string) $currentNum, 6, '0', STR_PAD_LEFT);

                while (ProductionSerialNumber::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('serial_number', $numStr)
                    ->exists()
                ) {
                    $currentNum++;
                    $numStr = $prefix . str_pad((string) $currentNum, 6, '0', STR_PAD_LEFT);
                }

                $serial = ProductionSerialNumber::create([
                    'tenant_id'           => $tenantId,
                    'production_order_id' => $orderId,
                    'batch_id'            => $batchId,
                    'product_id'          => $productId,
                    'serial_number'       => $numStr,
                    'quantity'            => 1.0000,
                    'status'              => ProductionSerialNumber::STATUS_PLANNED,
                ]);

                ProductionLotTrace::create([
                    'tenant_id'   => $tenantId,
                    'source_type' => 'order',
                    'source_id'   => $orderId,
                    'target_type' => 'serial',
                    'target_id'   => $serial->id,
                    'quantity'    => 1.0000,
                    'remarks'     => 'Serial number registered.',
                ]);

                $serials[] = $serial;
                $currentNum++;
            }

            return $serials;
        });
    }

    public function validateUniqueness(string $serialNumber, int $tenantId): bool
    {
        return !ProductionSerialNumber::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('serial_number', $serialNumber)
            ->exists();
    }

    public function manualAssign(int $tenantId, int $orderId, int $productId, string $serialNumber, ?int $batchId = null): ProductionSerialNumber
    {
        throw new InvalidArgumentException('Manual serial creation is disabled. WIP serial numbers are auto-generated when the operation starts.');
    }
}
