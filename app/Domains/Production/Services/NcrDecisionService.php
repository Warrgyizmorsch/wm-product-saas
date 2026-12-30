<?php

namespace App\Domains\Production\Services;

use App\Domains\Production\Models\ProductionDeviation;
use App\Domains\Production\Models\ProductionNcr;
use App\Domains\Production\Models\ProductionNcrDecision;
use App\Domains\Production\Models\ProductionOrder;
use App\Domains\Production\Models\ProductionOrderOperation;
use App\Domains\Production\Models\ProductionOrderRework;
use App\Domains\Production\Models\ProductionOrderScrap;
use App\Domains\Production\Models\ProductionQualityInspectionPlan;
use App\Domains\Production\Models\ProductionReworkOrder;
use App\Domains\Production\Models\ProductionWip;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * QU-05 / QU-06 (docs/quality_rework_scrap_map_2026-12-01.md §8): faulty units are decided only on the NCR page.
 *
 *  - An NCR covers a quantity. It can be decided in parts (10 → 6 rework + 4 scrap); it stays open until every unit is
 *    decided. The rejected count of the operation drops once, when a part is decided (QA-01 / QA-02).
 *  - Rework: a rework order with its own quantity, operation, type, place (in-house / back to the vendor for an
 *    outsourced operation) and instructions. A failed rework sends its units back to the NCR, to be decided again.
 *  - Scrap: one scrap row, the operation's scrapped count; final QC rejects leave the WIP. No approval step (Q-3).
 *  - Use as is: only with a valid deviation waiver for a QC plan of the NCR's QC record (W-1); the units are accepted.
 *  - A manual NCR (completed order) is a record only (QU-03 P-2): nothing is decided on it.
 */
class NcrDecisionService
{
    public function __construct(private readonly ProductionEventService $eventService)
    {
    }

    /** The units the NCR covers (older NCRs without a quantity: the failed quantity of their QC record) */
    public function totalQuantity(ProductionNcr $ncr): float
    {
        if ($ncr->quantity !== null && (float) $ncr->quantity > 0) {
            return round((float) $ncr->quantity, 4);
        }

        return round((float) ($ncr->inspection?->failed_qty ?? 0), 4);
    }

    public function decidedQuantity(ProductionNcr $ncr): float
    {
        return round((float) DB::table('production_ncr_decisions')
            ->where('ncr_id', $ncr->id)
            ->where('status', ProductionNcrDecision::STATUS_ACTIVE)
            ->sum('quantity'), 4);
    }

    public function undecidedQuantity(ProductionNcr $ncr): float
    {
        return max(0.0, round($this->totalQuantity($ncr) - $this->decidedQuantity($ncr), 4));
    }

    public function canDecide(ProductionNcr $ncr): bool
    {
        return $ncr->source !== ProductionNcr::SOURCE_MANUAL
            && $ncr->status !== 'closed'
            && $this->undecidedQuantity($ncr) > 0.0001;
    }

    public function isOutsourced(?ProductionOrderOperation $op): bool
    {
        return $op !== null && ((bool) $op->is_external || $op->isOutsourced());
    }

    public function hasOpenRework(ProductionNcr $ncr): bool
    {
        return ProductionReworkOrder::where('tenant_id', $ncr->tenant_id)
            ->where('ncr_id', $ncr->id)
            ->whereNotIn('status', ['completed', 'failed', 'cancelled'])
            ->exists();
    }

    /**
     * W-1: waivers that make "use as is" possible on this NCR — finalized, today within start … expiry, not deleted, and
     * for one of the QC plans used by the NCR's QC record. A manual NCR or one without a QC record has none (W-6).
     */
    public function validWaivers(ProductionNcr $ncr): Collection
    {
        if ($ncr->source === ProductionNcr::SOURCE_MANUAL || !$ncr->quality_inspection_id) {
            return collect();
        }

        $planIds = ProductionQualityInspectionPlan::where('quality_inspection_id', $ncr->quality_inspection_id)
            ->pluck('quality_plan_id')
            ->push($ncr->inspection?->quality_plan_id)
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
        if ($planIds->isEmpty()) {
            return collect();
        }

        $today = now()->toDateString();

        return ProductionDeviation::where('tenant_id', $ncr->tenant_id)
            ->where('status', ProductionDeviation::STATUS_FINALIZED)
            ->whereIn('quality_plan_id', $planIds->all())
            ->whereDate('start_date', '<=', $today)
            ->whereDate('expiration_date', '>=', $today)
            ->with('plan:id,name,version')
            ->orderBy('expiration_date')
            ->get();
    }

    /**
     * Decide part (or all) of the NCR's units.
     *
     * @param array{decision:string, quantity:float|int|string, rework_type?:?string, rework_location?:?string,
     *              work_center_id?:?int, machine_id?:?int, instructions?:?string, reason?:?string, deviation_id?:?int} $data
     */
    public function decide(ProductionNcr $ncr, array $data, int $userId): ProductionNcrDecision
    {
        return DB::transaction(function () use ($ncr, $data, $userId) {
            $ncr = ProductionNcr::whereKey($ncr->id)->lockForUpdate()->firstOrFail();
            $ncr->loadMissing('inspection');

            if ($ncr->source === ProductionNcr::SOURCE_MANUAL) {
                throw new InvalidArgumentException("NCR {$ncr->ncr_number} is a manual NCR on a completed order — a record only, nothing is decided on it.");
            }
            if ($ncr->status === 'closed') {
                throw new InvalidArgumentException("NCR {$ncr->ncr_number} is closed.");
            }

            $decision = (string) ($data['decision'] ?? '');
            if (!array_key_exists($decision, ProductionNcrDecision::LABELS)) {
                throw new InvalidArgumentException('Choose rework, scrap or use as is.');
            }

            $qty = round((float) ($data['quantity'] ?? 0), 4);
            if ($qty <= 0) {
                throw new InvalidArgumentException('Enter how many units this decision covers.');
            }
            $undecided = $this->undecidedQuantity($ncr);
            if ($undecided <= 0.0001) {
                throw new InvalidArgumentException("Every unit of NCR {$ncr->ncr_number} is already decided.");
            }
            if ($qty > $undecided + 0.0001) {
                throw new InvalidArgumentException('Only ' . $this->fmt($undecided) . " unit(s) of NCR {$ncr->ncr_number} are still to be decided.");
            }

            $tenantId = (int) $ncr->tenant_id;
            $op = $ncr->production_order_operation_id
                ? ProductionOrderOperation::where('tenant_id', $tenantId)->lockForUpdate()->find($ncr->production_order_operation_id)
                : null;
            $order = ProductionOrder::where('tenant_id', $tenantId)->find($ncr->production_order_id);
            if (!$order) {
                throw new InvalidArgumentException("NCR {$ncr->ncr_number} has no production order.");
            }

            $row = [
                'tenant_id' => $tenantId,
                'ncr_id' => $ncr->id,
                'decision' => $decision,
                'quantity' => $qty,
                'status' => ProductionNcrDecision::STATUS_ACTIVE,
                'reason' => isset($data['reason']) && trim((string) $data['reason']) !== '' ? trim((string) $data['reason']) : null,
                'decided_by' => $userId,
                'decided_at' => now(),
            ];

            if ($decision === ProductionNcrDecision::REWORK) {
                $row['rework_order_id'] = $this->startRework($ncr, $order, $op, $qty, $data, $userId)->id;
            } elseif ($decision === ProductionNcrDecision::SCRAP) {
                if ($row['reason'] === null) {
                    throw new InvalidArgumentException('Give the scrap reason.');
                }
                $scrapAction = (string) ($data['scrap_action'] ?? 'reduce_qty');
                if (!in_array($scrapAction, ['reduce_qty', 'replenish'], true)) {
                    $scrapAction = 'reduce_qty';
                }
                $row['order_scrap_id'] = $this->scrapUnits($ncr, $order, $op, $qty, $row['reason'], $userId, $scrapAction)->id;
            } else {
                $waiver = $this->validWaivers($ncr)->firstWhere('id', (int) ($data['deviation_id'] ?? 0));
                if (!$waiver) {
                    throw new InvalidArgumentException("\"Use as is\" needs a valid deviation waiver for a QC plan of this NCR's QC record (finalized and within its dates).");
                }
                $row['deviation_id'] = $waiver->id;
                $this->useAsIs($op, $qty, $ncr->batch_id, $userId);
            }

            $decisionRow = ProductionNcrDecision::create($row);
            $this->refreshState($ncr);

            $this->eventService->writeEvent($tenantId, [
                'production_order_id' => $ncr->production_order_id,
                'production_order_operation_id' => $ncr->production_order_operation_id,
                'event_type' => 'NCR Decision',
                'title' => 'NCR units decided',
                'description' => "NCR {$ncr->ncr_number}: " . $this->fmt($qty) . ' unit(s) → ' . $decisionRow->label() . '.',
                'severity' => $decision === ProductionNcrDecision::SCRAP ? 'warning' : 'info',
                'event_source' => 'NcrDecisionService',
                'triggered_by' => $userId,
            ]);

            return $decisionRow;
        });
    }

    private function startRework(ProductionNcr $ncr, ProductionOrder $order, ?ProductionOrderOperation $op, float $qty, array $data, int $userId): ProductionReworkOrder
    {
        $type = (string) ($data['rework_type'] ?? 'minor');
        if (!array_key_exists($type, ProductionReworkOrder::TYPES)) {
            throw new InvalidArgumentException('Choose the rework type.');
        }
        $toVendor = $this->isOutsourced($op) && ($data['rework_location'] ?? ProductionReworkOrder::LOCATION_VENDOR) === ProductionReworkOrder::LOCATION_VENDOR;
        $instructions = isset($data['instructions']) && trim((string) $data['instructions']) !== '' ? trim((string) $data['instructions']) : null;

        // Parse base_resource ("machine:12" or "manual:5"); fallback to legacy machine_id
        $machineId = !empty($data['machine_id']) ? (int) $data['machine_id'] : null;
        $manualBatchId = null;
        $baseResource = isset($data['base_resource']) ? trim((string) $data['base_resource']) : '';
        if (str_starts_with($baseResource, 'machine:')) {
            $machineId = (int) substr($baseResource, 8) ?: null;
        } elseif (str_starts_with($baseResource, 'manual:')) {
            $manualBatchId = (int) substr($baseResource, 7) ?: null;
            $machineId = null;
        }

        $rework = app(ReworkService::class)->createReworkOrder((int) $ncr->tenant_id, $ncr->id, [
            'original_production_order_id' => $order->id,
            'production_order_operation_id' => $op?->id,
            'batch_id' => $ncr->batch_id,
            'quantity' => $qty,
            'rework_type' => $type,
            'rework_location' => $toVendor ? ProductionReworkOrder::LOCATION_VENDOR : ProductionReworkOrder::LOCATION_IN_HOUSE,
            'instructions' => $instructions,
            'work_center_id' => $toVendor ? null : (!empty($data['work_center_id']) ? (int) $data['work_center_id'] : $op?->work_center_id),
            'machine_id' => $toVendor ? null : $machineId,
            'manual_batch_id' => $toVendor ? null : $manualBatchId,
            'is_manual_resource' => !$toVendor && $manualBatchId !== null,
        ]);

        // the shop-floor rework row (order page history), linked to its rework order
        ProductionOrderRework::create([
            'tenant_id' => $ncr->tenant_id,
            'company_id' => $order->company_id ?? company_id(),
            'branch_id' => $order->branch_id ?? branch_id(),
            'production_order_id' => $order->id,
            'production_order_operation_id' => $op?->id,
            'production_batch_id' => $ncr->batch_id,
            'rework_order_id' => $rework->id,
            'quantity' => $qty,
            'reason' => mb_substr("NCR {$ncr->ncr_number}: " . ProductionReworkOrder::TYPES[$type], 0, 190),
            'status' => 'in_progress',
            'recorded_by' => $userId,
            'recorded_at' => now(),
        ]);

        if ($toVendor) {
            app(SubcontractMaterialBalanceService::class)->createReworkChallan((int) $ncr->tenant_id, $op, $qty, [
                'reason' => "NCR {$ncr->ncr_number}",
                'instructions' => $instructions,
                'batch_id' => $ncr->batch_id,
            ], $userId);
        }

        if ($op) {
            $op->quantity_rejected = max(0.0, round((float) $op->quantity_rejected - $qty, 4));
            $op->save();
        }

        return $rework;
    }

    private function scrapUnits(ProductionNcr $ncr, ProductionOrder $order, ?ProductionOrderOperation $op, float $qty, string $reason, int $userId, string $scrapAction = 'reduce_qty'): ProductionOrderScrap
    {
        $scrap = ProductionOrderScrap::create([
            'tenant_id' => $ncr->tenant_id,
            'company_id' => $op?->company_id ?? $order->company_id ?? company_id(),
            'branch_id' => $op?->branch_id ?? $order->branch_id ?? branch_id(),
            'production_order_id' => $order->id,
            'production_order_operation_id' => $op?->id,
            'ncr_id' => $ncr->id,
            'production_batch_id' => $ncr->batch_id,
            'product_id' => $op ? ($op->product_id ?? $op->source_product_id ?? $order->product_id) : $order->product_id,
            'quantity' => $qty,
            'reason' => mb_substr($reason, 0, 190),
            'scrap_type' => 'quality_reject',
            'recorded_by' => $userId,
            'recorded_at' => now(),
        ]);

        // Resolve unit cost: prefer product cost, else order active WIP per-unit cost so manufactured NCR scrap isn't ₹0.
        $scrapProduct = \App\Domains\Inventory\Models\Product::withoutGlobalScopes()
            ->where('tenant_id', $ncr->tenant_id)
            ->find($scrap->product_id);
        $resolvedUnitCost = (float) ($scrapProduct?->unit_cost ?? 0) > 0
            ? (float) $scrapProduct->unit_cost
            : (float) ($scrapProduct?->cost_price ?? 0);
        if ($resolvedUnitCost <= 0.0) {
            $orderWip = ProductionWip::where('tenant_id', $ncr->tenant_id)
                ->where('production_order_id', $order->id)
                ->orderByRaw('CASE WHEN production_batch_id IS NULL THEN 0 ELSE 1 END')
                ->orderBy('id')
                ->first();
            if ($orderWip && (float) $orderWip->total_value > 0) {
                $denom = max((float) ($order->quantity_ordered ?? 0), $qty, 1.0);
                $resolvedUnitCost = round((float) $orderWip->total_value / $denom, 4);
            }
        }

        // Register pending scrap batch into dedicated Scrap Inventory pool
        $scrapStock = app(\App\Domains\Inventory\Services\ScrapStockService::class)->register((int) $ncr->tenant_id, [
            'company_id' => $scrap->company_id,
            'branch_id' => $scrap->branch_id,
            'product_id' => (int) $scrap->product_id,
            'origin_type' => \App\Domains\Inventory\Models\ScrapStock::ORIGIN_PRODUCTION_NCR,
            'origin_id' => $scrap->id,
            'origin_reference' => $ncr->ncr_number . ' / ' . ($order->order_number ?? ('ORD-' . $order->id)),
            'source_production_order_id' => $order->id,
            'quantity' => $qty,
            'unit_cost' => $resolvedUnitCost > 0 ? $resolvedUnitCost : null,
            'reason' => mb_substr($reason, 0, 255),
            'recorded_by' => $userId,
            'recorded_at' => now(),
        ]);

        // Abnormal production scrap moves cost from WIP (1204) to Scrap Inventory (1205); normal scrap is ₹0.
        $scrapJournal = app(\App\Domains\Accounting\Services\ScrapAccountingService::class)->postProductionScrapFromWip($scrapStock);
        if ($scrapJournal && $scrapStock->cost_classification !== \App\Domains\Inventory\Models\ScrapStock::CLASS_NORMAL) {
            $scrapCost = round((float) $scrapStock->initial_qty * (float) $scrapStock->unit_cost, 4);
            if ($scrapCost > 0) {
                $wipSvc = app(\App\Domains\Production\Services\ProductionWipService::class);
                $wipSvc->deductMaterialCost((int) $order->id, $scrapCost);
                $wipSvc->logMaterialTransaction(
                    (int) $order->id,
                    'material_scrapped',
                    $qty,
                    -$scrapCost,
                    $op?->id,
                    "NCR scrap ({$ncr->ncr_number}, {$scrapStock->scrap_code}): {$reason}",
                    $userId,
                    $ncr->batch_id ? (int) $ncr->batch_id : null
                );
            }
        }

        if ($op) {
            $op->quantity_scrapped = round((float) $op->quantity_scrapped + $qty, 4);
            $op->quantity_rejected = max(0.0, round((float) $op->quantity_rejected - $qty, 4));
            $op->save();
        } else {
            // final QC rejects: the finished units leave the WIP
            $left = $qty;
            $wips = ProductionWip::where('tenant_id', $ncr->tenant_id)
                ->where('production_order_id', $order->id)
                ->whereNotIn('status', ['quality_hold', 'rework'])
                ->where('completed_quantity', '>', 0)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->get();
            foreach ($wips as $wip) {
                if ($left <= 0.0001) {
                    break;
                }
                $take = min($left, (float) $wip->completed_quantity);
                $wip->completed_quantity = round((float) $wip->completed_quantity - $take, 4);
                $wip->available_quantity = max(0.0, round((float) $wip->available_quantity - $take, 4));
                $wip->scrap_quantity = round((float) ($wip->scrap_quantity ?? 0) + $take, 4);
                $wip->save();
                $left = round($left - $take, 4);
            }
            $order->quantity_scrapped = round((float) $order->quantity_scrapped + $qty, 4);
            $order->save();
        }

        if ($scrapAction === 'reduce_qty') {
            $order->reduced_qty = round((float) ($order->reduced_qty ?? 0) + $qty, 4);
            $order->save();

            if ($op) {
                $affectedDownstream = $this->collectDownstreamOps($order, $op);
                foreach ($affectedDownstream as $downOp) {
                    $downOp->reduced_qty = round((float) ($downOp->reduced_qty ?? 0) + $qty, 4);
                    $downTarget = $downOp->effectiveTargetQuantity();
                    if ((float) $downOp->quantity_produced >= ($downTarget - 0.0001) && $downOp->status !== ProductionOrderOperation::STATUS_COMPLETED) {
                        $downOp->status = ProductionOrderOperation::STATUS_COMPLETED;
                        $downOp->actual_end_time = $downOp->actual_end_time ?: now();
                        \App\Domains\Production\Models\ProductionScheduleOperation::where('production_order_operation_id', $downOp->id)
                            ->where('status', '!=', \App\Domains\Production\Models\ProductionScheduleOperation::STATUS_COMPLETED)
                            ->update([
                                'status' => \App\Domains\Production\Models\ProductionScheduleOperation::STATUS_COMPLETED,
                                'actual_finish' => now(),
                            ]);
                    }
                    $downOp->save();
                }

                // Prevent deadlocking downstream op(s) now that $op has delivered its reduced maximum
                app(ProductionWipService::class)->evaluateAndExecuteWipTransfers($op->id, $userId);
                app(ProductionOrderService::class)->reconcileOperationReadiness($order->id);
                app(ProductionOrderService::class)->evaluateAndAutoCompleteOrder($order->id, $userId);
            }
        } elseif ($scrapAction === 'replenish' && $op) {
            // Trace backward strictly along WIP-consumption links (NOT plain ordering dependencies)
            $reopenOps = $this->collectUpstreamWipOps($order, $op);
            foreach ($reopenOps as $rOp) {
                $rOp->replenish_qty = round((float) ($rOp->replenish_qty ?? 0) + $qty, 4);
                if ($rOp->status === ProductionOrderOperation::STATUS_COMPLETED || $rOp->status === ProductionOrderOperation::STATUS_QC_PENDING) {
                    $rOp->status = ProductionOrderOperation::STATUS_READY;
                    $rOp->actual_end_time = null;
                    \App\Domains\Production\Models\ProductionScheduleOperation::where('production_order_operation_id', $rOp->id)
                        ->whereIn('status', [
                            \App\Domains\Production\Models\ProductionScheduleOperation::STATUS_COMPLETED,
                            \App\Domains\Production\Models\ProductionScheduleOperation::STATUS_QC_PENDING,
                        ])
                        ->update([
                            'status' => \App\Domains\Production\Models\ProductionScheduleOperation::STATUS_READY,
                            'actual_finish' => null,
                        ]);
                }
                $rOp->save();
            }
            app(ProductionOrderService::class)->reconcileOperationReadiness($order->id);
        }

        return $scrap;
    }

    /** BFS forward from $startOp (inclusive) along WIP links or linear sequence in the same order branch. */
    private function collectDownstreamOps(ProductionOrder $order, ProductionOrderOperation $startOp): array
    {
        $allOps = ProductionOrderOperation::where('tenant_id', $order->tenant_id)
            ->where('production_order_id', $order->id)
            ->whereNull('rework_order_id')
            ->get()
            ->keyBy('id');

        $visited = [$startOp->id => $startOp];
        $queue = [$startOp];
        while ($queue !== []) {
            $cur = array_shift($queue);
            foreach ($allOps as $cand) {
                if (isset($visited[$cand->id])) {
                    continue;
                }
                $isWipConsumer = in_array((int) $cur->id, $cand->resolvedWipSourceOpIds(), true);
                $isSeqNext = empty($cand->wip_source_operation_ids) && (int) $cand->previous_operation_id === (int) $cur->id;
                if ($isWipConsumer || $isSeqNext) {
                    $visited[$cand->id] = $cand;
                    $queue[] = $cand;
                }
            }
        }
        return array_values($visited);
    }

    /** BFS backward from $startOp (inclusive) strictly along WIP-consumption links. */
    private function collectUpstreamWipOps(ProductionOrder $order, ProductionOrderOperation $startOp): array
    {
        $allOps = ProductionOrderOperation::where('tenant_id', $order->tenant_id)
            ->where('production_order_id', $order->id)
            ->whereNull('rework_order_id')
            ->get()
            ->keyBy('id');

        $visited = [$startOp->id => $startOp];
        $queue = [$startOp];
        while ($queue !== []) {
            $cur = array_shift($queue);
            foreach ($cur->resolvedWipSourceOpIds() as $srcId) {
                if (!isset($visited[$srcId]) && $allOps->has($srcId)) {
                    $visited[$srcId] = $allOps->get($srcId);
                    $queue[] = $allOps->get($srcId);
                }
            }
        }
        return array_values($visited);
    }

    /** W-4: the units are accepted — on an operation they count as good output and move on; final QC units become receivable */
    private function useAsIs(?ProductionOrderOperation $op, float $qty, ?int $batchId, int $userId): void
    {
        if (!$op) {
            return; // final QC: FinalQualityGateService counts the waived units as receivable
        }

        $op->quantity_rejected = max(0.0, round((float) $op->quantity_rejected - $qty, 4));
        $op->save();

        app(QualityInspectionService::class)->acceptUnits($op->fresh(), $qty, $batchId, $userId);
    }

    /** A completed rework order: its shop-floor row is done (the units themselves are returned by ReworkService) */
    public function reworkCompleted(ProductionReworkOrder $rework): void
    {
        ProductionOrderRework::where('tenant_id', $rework->tenant_id)
            ->where('rework_order_id', $rework->id)
            ->update(['status' => 'completed']);
    }

    /**
     * S-7: a failed rework sends ONLY its unreturned units back to the NCR, to be decided again.
     * If some units were already reworked and returned (e.g., 5 of 10), keep the returned part active
     * and record a separate failed decision row for the remaining units so nothing is double-counted.
     */
    public function reworkFailed(ProductionReworkOrder $rework, float $alreadyReturned = 0.0): void
    {
        $decision = ProductionNcrDecision::where('tenant_id', $rework->tenant_id)
            ->where('rework_order_id', $rework->id)
            ->where('status', ProductionNcrDecision::STATUS_ACTIVE)
            ->first();
        $totalQty = round((float) ($rework->quantity ?? $decision?->quantity ?? 0), 4);
        $returnedQty = min($totalQty, max(0.0, round($alreadyReturned, 4)));
        $remainingQty = max(0.0, round($totalQty - $returnedQty, 4));

        if ($returnedQty > 0.0001 && $decision) {
            // Preserve the completed portion as active and split the unreturned portion as failed
            $decision->update(['quantity' => $returnedQty]);
            if ($remainingQty > 0.0001) {
                ProductionNcrDecision::create([
                    'tenant_id' => $decision->tenant_id,
                    'ncr_id' => $decision->ncr_id,
                    'decision' => $decision->decision,
                    'quantity' => $remainingQty,
                    'status' => ProductionNcrDecision::STATUS_FAILED,
                    'rework_order_id' => $rework->id,
                    'reason' => "Rework {$rework->rework_number} failed after {$this->fmt($returnedQty)} of {$this->fmt($totalQty)} unit(s) returned.",
                    'decided_by' => $decision->decided_by,
                    'decided_at' => now(),
                ]);
            }
        } else {
            $decision?->update(['status' => ProductionNcrDecision::STATUS_FAILED]);
        }

        if ($remainingQty > 0.0001 && $rework->production_order_operation_id) {
            $op = ProductionOrderOperation::where('tenant_id', $rework->tenant_id)->lockForUpdate()->find($rework->production_order_operation_id);
            if ($op) {
                $op->quantity_rejected = round((float) $op->quantity_rejected + $remainingQty, 4);
                $op->save();
            }
        }

        ProductionOrderRework::where('tenant_id', $rework->tenant_id)
            ->where('rework_order_id', $rework->id)
            ->update(['status' => 'failed']);

        if ($ncr = ProductionNcr::where('tenant_id', $rework->tenant_id)->find($rework->ncr_id)) {
            $this->refreshState($ncr);
        }
    }

    /**
     * Final QC adjustments of an order (FinalQualityGateService):
     *  scrapped = final rejects scrapped (they left the WIP), waived = final rejects used as is (receivable),
     *  rework_returned = final rejects back from a completed rework (waiting for final QC again).
     */
    public function finalQcAdjustments(ProductionOrder $order): array
    {
        $rows = DB::table('production_ncr_decisions as d')
            ->join('production_ncrs as n', 'n.id', '=', 'd.ncr_id')
            ->leftJoin('production_rework_orders as r', 'r.id', '=', 'd.rework_order_id')
            ->where('d.tenant_id', $order->tenant_id)
            ->where('n.production_order_id', $order->id)
            ->where('n.source', ProductionNcr::SOURCE_FINAL_QC)
            ->whereNull('n.deleted_at')
            ->where('d.status', ProductionNcrDecision::STATUS_ACTIVE)
            ->get(['d.decision', 'd.quantity', 'r.status as rework_status']);

        return [
            'scrapped' => round((float) $rows->where('decision', ProductionNcrDecision::SCRAP)->sum('quantity'), 4),
            'waived' => round((float) $rows->where('decision', ProductionNcrDecision::USE_AS_IS)->sum('quantity'), 4),
            'rework_returned' => round((float) $rows->where('decision', ProductionNcrDecision::REWORK)->where('rework_status', 'completed')->sum('quantity'), 4),
        ];
    }

    /**
     * MES board / operator screen (QU-05): per order operation, its NCRs with units still to decide and its open rework
     * orders — the row shows buttons to those pages instead of the old Rework / Scrap popup.
     *
     * @param  array<int>  $opIds
     * @return array<int, array{ncrs: array<int, array{id:int, number:string, undecided:float}>, reworks: array<int, array{id:int, number:string, quantity:float, status:string}>}>
     */
    public function forOperations(int $tenantId, array $opIds): array
    {
        $opIds = array_values(array_unique(array_filter(array_map('intval', $opIds))));
        if ($opIds === []) {
            return [];
        }

        $out = [];
        $ncrs = ProductionNcr::where('tenant_id', $tenantId)
            ->whereIn('production_order_operation_id', $opIds)
            ->where('status', '!=', 'closed')
            ->where(fn ($q) => $q->whereNull('source')->orWhere('source', '!=', ProductionNcr::SOURCE_MANUAL))
            ->with('inspection:id,failed_qty')
            ->orderBy('id')
            ->get();
        $decided = DB::table('production_ncr_decisions')
            ->whereIn('ncr_id', $ncrs->pluck('id')->all() ?: [0])
            ->where('status', ProductionNcrDecision::STATUS_ACTIVE)
            ->groupBy('ncr_id')
            ->selectRaw('ncr_id, SUM(quantity) as qty')
            ->pluck('qty', 'ncr_id');
        foreach ($ncrs as $ncr) {
            $undecided = max(0.0, round($this->totalQuantity($ncr) - (float) ($decided[$ncr->id] ?? 0), 4));
            if ($undecided > 0.0001) {
                $out[(int) $ncr->production_order_operation_id]['ncrs'][] = ['id' => $ncr->id, 'number' => $ncr->ncr_number, 'undecided' => $undecided];
            }
        }

        $reworks = ProductionReworkOrder::where('tenant_id', $tenantId)
            ->whereIn('production_order_operation_id', $opIds)
            ->whereNotIn('status', ['completed', 'failed', 'cancelled'])
            ->orderBy('id')
            ->get(['id', 'rework_number', 'quantity', 'status', 'production_order_operation_id']);
        foreach ($reworks as $rw) {
            $out[(int) $rw->production_order_operation_id]['reworks'][] = ['id' => $rw->id, 'number' => $rw->rework_number, 'quantity' => (float) $rw->quantity, 'status' => (string) $rw->status];
        }

        return $out;
    }

    /** NCR state after a decision: open while units are undecided, "disposition" once all are; its decision type */
    public function refreshState(ProductionNcr $ncr): void
    {
        $ncr->refresh();
        $types = ProductionNcrDecision::where('ncr_id', $ncr->id)
            ->where('status', ProductionNcrDecision::STATUS_ACTIVE)
            ->distinct()
            ->pluck('decision');

        $ncr->disposition_type = $types->isEmpty() ? 'pending' : ($types->count() === 1 ? $types->first() : 'mixed');
        if ($ncr->status !== 'closed') {
            $ncr->status = $this->undecidedQuantity($ncr) > 0.0001 ? 'open' : 'disposition';
        }
        $ncr->save();
    }

    private function fmt(float $v): string
    {
        return rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.');
    }
}
