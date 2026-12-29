<?php

namespace App\Domains\Production\Services;

use App\Domains\Production\Models\Machine;
use App\Domains\Production\Models\ProductionCostAdjustment;
use App\Domains\Production\Models\ProductionNcr;
use App\Domains\Production\Models\ProductionOrder;
use App\Domains\Production\Models\ProductionOrderOperation;
use App\Domains\Production\Models\ProductionReworkOperation;
use App\Domains\Production\Models\ProductionReworkOrder;
use App\Domains\Production\Models\ProductionScheduleOperation;
use App\Domains\Production\Models\SectionManualProduction;
use App\Domains\Production\Models\WorkCenter;
use App\Domains\Production\Models\WorkCenterSection;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class ReworkService
{
    public function __construct(
        private readonly ProductionEventService $eventService
    ) {
    }

    /**
     * Resolve live hourly/per-minute rates from the selected resource's LATEST section snapshot.
     * Falls back to Work Center calculation rates only when the section has not been calculated yet.
     *
     * @return array{section_id: ?int, labor_rate_per_minute: float, machine_rate_per_minute: float, overhead_rate_per_hour: float, labor_rate_per_hour: float, machine_rate_per_hour: float, source: string}
     */
    public function resolveLiveResourceRates(
        int $tenantId,
        ?int $workCenterId,
        ?int $machineId = null,
        ?int $manualBatchId = null,
        ?int $sectionId = null
    ): array {
        $machine = $machineId ? Machine::where('tenant_id', $tenantId)->with('section.workCenter')->find($machineId) : null;
        $batch = (!$machine && $manualBatchId) ? SectionManualProduction::where('tenant_id', $tenantId)->with('section.workCenter')->find($manualBatchId) : null;
        $section = $machine?->section
            ?? $batch?->section
            ?? ($sectionId ? WorkCenterSection::where('tenant_id', $tenantId)->with('workCenter')->find($sectionId) : null);

        $wc = $section?->workCenter
            ?? ($workCenterId ? WorkCenter::where('tenant_id', $tenantId)->find($workCenterId) : null);

        $overheadPerHour = round((float) ($wc?->calculatedOverheadCostPerHour() ?? 0.0), 4);
        $laborPerHour = 0.0;
        $machinePerHour = 0.0;
        $source = 'work_center_fallback';

        if ($section) {
            $snap = app(SectionCalculationService::class)->getSnapshotResourceCosts($section);
            if (empty($snap['not_calculated'])) {
                if ($machine) {
                    $mRow = collect($snap['machines'] ?? [])->firstWhere('id', (int) $machine->id);
                    $laborPerHour = (float) ($mRow['operator_labor_cost_per_machine_per_hour']
                        ?? $snap['operator_labor_cost_per_machine_per_hour']
                        ?? $snap['labor_cost_per_hour']
                        ?? 0.0);
                    $machinePerHour = (float) ($mRow['operating_cost_per_hour'] ?? 0.0);
                    $source = 'section_snapshot_machine';
                } elseif ($batch) {
                    $bRow = collect($snap['manual_batches'] ?? [])->firstWhere('id', (int) $batch->id);
                    $laborPerHour = (float) ($bRow['labor_cost_per_hour'] ?? $snap['labor_cost_per_hour'] ?? 0.0);
                    $machinePerHour = 0.0;
                    $source = 'section_snapshot_manual_batch';
                } else {
                    $laborPerHour = (float) ($snap['operator_labor_cost_per_machine_per_hour'] ?? $snap['labor_cost_per_hour'] ?? 0.0);
                    $machinePerHour = 0.0;
                    $source = 'section_snapshot';
                }
            }
        }

        if ($source === 'work_center_fallback') {
            $laborPerHour = (float) ($wc?->calculatedLaborCostPerHour() ?? 0.0);
            $machinePerHour = $machine ? (float) ($machine->operating_cost_per_hour ?? 0.0) : 0.0;
        }

        return [
            'section_id' => $section?->id,
            'labor_rate_per_hour' => round($laborPerHour, 4),
            'machine_rate_per_hour' => round($machinePerHour, 4),
            'overhead_rate_per_hour' => $overheadPerHour,
            'labor_rate_per_minute' => round($laborPerHour / 60.0, 4),
            'machine_rate_per_minute' => round($machinePerHour / 60.0, 4),
            'source' => $source,
        ];
    }

    /**
     * Create a Rework Order.
     * For in-house rework, also creates an unscheduled ProductionOrderOperation + ProductionScheduleOperation
     * linked via rework_order_id so rework reuses the exact MES execution engine (timer, pause/resume,
     * shift warnings, machine/manual-batch locking, operator dashboard) without cluttering the main MES board.
     */
    public function createReworkOrder(int $tenantId, int $ncrId, array $data): ProductionReworkOrder
    {
        return DB::transaction(function () use ($tenantId, $ncrId, $data) {
            $isVendorRework = ($data['rework_location'] ?? null) === ProductionReworkOrder::LOCATION_VENDOR;
            $wcId = $isVendorRework ? null : ($data['work_center_id'] ?? WorkCenter::where('tenant_id', $tenantId)->value('id'));

            $ncr = ProductionNcr::with('operation')->find($ncrId);
            $manualBatchId = (!$isVendorRework && !empty($data['manual_batch_id'])) ? (int) $data['manual_batch_id'] : null;
            $isManualResource = $manualBatchId !== null || !empty($data['is_manual_resource']);
            $defaultMachineId = ($isVendorRework || $isManualResource)
                ? null
                : ($data['machine_id'] ?? $ncr?->machine_id ?? $ncr?->operation?->machine_id);

            if (!$isVendorRework && !$isManualResource && !$defaultMachineId && $wcId) {
                $defaultMachineId = Machine::where('tenant_id', $tenantId)
                    ->whereHas('section', fn ($q) => $q->where('work_center_id', $wcId))
                    ->value('id');
            }

            $liveRates = $isVendorRework
                ? [
                    'section_id' => null,
                    'labor_rate_per_hour' => 0.0,
                    'machine_rate_per_hour' => 0.0,
                    'overhead_rate_per_hour' => 0.0,
                    'labor_rate_per_minute' => 0.0,
                    'machine_rate_per_minute' => 0.0,
                    'source' => 'vendor',
                ]
                : $this->resolveLiveResourceRates($tenantId, $wcId, $defaultMachineId, $manualBatchId);

            // Default single direct rework operation (skipped for vendor rework, which runs on a subcontract dispatch slip)
            $defaultOpName = !empty($data['operation_name'])
                ? $data['operation_name']
                : ($ncr?->operation ? "Rework: {$ncr->operation->name}" : 'Rework Execution');

            $reworkNumber = 'RWK-' . strtoupper(uniqid());
            $defaultOpMinutes = 30.0;
            $costEstimate = isset($data['cost_estimate']) && $data['cost_estimate'] !== null
                ? (float) $data['cost_estimate']
                : ($isVendorRework
                    ? 0.0
                    : round($defaultOpMinutes * ($liveRates['labor_rate_per_minute'] + $liveRates['machine_rate_per_minute'] + ($liveRates['overhead_rate_per_hour'] / 60.0)), 4));

            $rework = ProductionReworkOrder::create([
                'tenant_id' => $tenantId,
                'rework_number' => $reworkNumber,
                'ncr_id' => $ncrId,
                'original_production_order_id' => $data['original_production_order_id'],
                // QU-05: the rework order's own quantity, operation, batch, type, place and instructions (QA-03 / QA-37)
                'production_order_operation_id' => $data['production_order_operation_id'] ?? $ncr?->production_order_operation_id,
                'batch_id' => $data['batch_id'] ?? $ncr?->batch_id,
                'quantity' => $data['quantity'] ?? null,
                'rework_type' => $data['rework_type'] ?? null,
                'rework_location' => $data['rework_location'] ?? null,
                'instructions' => $data['instructions'] ?? null,
                'status' => 'draft',
                'cost_estimate' => $costEstimate,
            ]);

            if (!$isVendorRework && $wcId) {
                $parentOrderId = (int) $data['original_production_order_id'];
                $nextSeq = ((int) ProductionOrderOperation::where('production_order_id', $parentOrderId)->max('sequence')) + 10;
                $targetQty = (float) ($data['quantity'] ?? 0);

                // Create unscheduled ProductionOrderOperation linked to this rework order (reuses MES execution engine)
                $mesOrderOp = ProductionOrderOperation::create([
                    'tenant_id' => $tenantId,
                    'production_order_id' => $parentOrderId,
                    'rework_order_id' => $rework->id,
                    'routing_operation_id' => null,
                    'previous_operation_id' => null,
                    'source_product_id' => $ncr?->operation?->source_product_id,
                    'sequence' => $nextSeq,
                    'operation_number' => $reworkNumber,
                    'name' => $defaultOpName,
                    'work_center_id' => $wcId,
                    'section_id' => $liveRates['section_id'],
                    'machine_id' => $defaultMachineId,
                    'section_manual_production_id' => $manualBatchId,
                    'labor_rate_per_minute' => $liveRates['labor_rate_per_minute'],
                    'machine_rate_per_minute' => $liveRates['machine_rate_per_minute'],
                    'overhead_rate_per_hour' => $liveRates['overhead_rate_per_hour'],
                    'status' => ProductionOrderOperation::STATUS_READY,
                    'target_produced_qty' => $targetQty > 0 ? $targetQty : 0,
                    'is_intermediate' => false,
                    'is_external' => false,
                    'quality_required' => false, // Rework completion re-routes units to original op's QC if required
                ]);

                // Create unscheduled ProductionScheduleOperation (no schedule, no planned start/finish)
                ProductionScheduleOperation::create([
                    'tenant_id' => $tenantId,
                    'production_schedule_id' => null,
                    'production_order_id' => $parentOrderId,
                    'production_order_operation_id' => $mesOrderOp->id,
                    'rework_order_id' => $rework->id,
                    'work_center_id' => $wcId,
                    'section_id' => $liveRates['section_id'],
                    'machine_id' => $defaultMachineId,
                    'section_manual_production_id' => $manualBatchId,
                    'sequence' => $nextSeq,
                    'priority' => 1,
                    'planned_start' => null,
                    'planned_finish' => null,
                    'planned_duration_minutes' => 0,
                    'status' => ProductionScheduleOperation::STATUS_READY,
                ]);
            }

            $this->eventService->writeEvent($tenantId, [
                'production_order_id' => $rework->original_production_order_id,
                'event_type' => 'REWORK_CREATED',
                'title' => 'Rework Order Created',
                'description' => "Rework Order {$rework->rework_number} created for NCR #{$ncrId}.",
                'severity' => 'warning',
                'event_source' => 'ReworkService',
            ]);

            return $rework;
        });
    }

    /**
     * Resolve weighted-average unit cost for a material issued to a production order.
     */
    public function resolveIssuedUnitCost(int $tenantId, int $orderId, int $productId): float
    {
        // Bonus Bug #4 fix: average unit cost from POSITIVE issue rows only (returns must not shrink qty without value)
        $issues = \App\Domains\Production\Models\ProductionOrderIssue::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('production_order_id', $orderId)
            ->where('product_id', $productId)
            ->where('quantity_issued', '>', 0)
            ->with(['batches.stockTransaction', 'remnant'])
            ->get();

        $totalQty = 0.0;
        $totalVal = 0.0;
        $seenTxns = [];
        foreach ($issues as $issue) {
            $issueQty = (float) $issue->quantity_issued;
            $totalQty += $issueQty;
            $issueVal = 0.0;
            foreach ($issue->batches as $b) {
                $tx = $b->stockTransaction;
                if ($tx && !isset($seenTxns[$tx->id])) {
                    $seenTxns[$tx->id] = true;
                    $issueVal += (float) ($tx->total_value ?? 0.0);
                }
            }
            if ($issueVal <= 0.0 && $issue->remnant_id && $issue->remnant) {
                $issueVal = $issueQty * (float) ($issue->remnant->unit_cost ?? 0.0);
            }
            $totalVal += $issueVal;
        }

        if ($totalQty > 0 && $totalVal > 0) {
            return round($totalVal / $totalQty, 4);
        }

        $product = \App\Domains\Inventory\Models\Product::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->find($productId);

        return (float) ($product?->unit_cost ?? $product?->cost_price ?? 0.0);
    }

    /**
     * Record actual material consumed by a rework order (deducts global order remaining_qty and adds ONLY consumed cost to rework).
     */
    public function recordMaterialConsumption(
        ProductionReworkOrder $rework,
        ProductionOrderOperation $mesOp,
        int $productId,
        float $quantity,
        ?string $reason = null,
        ?int $userId = null
    ): \App\Domains\Production\Models\ProductionOrderMaterialExtra {
        if ($quantity <= 0) {
            throw new \InvalidArgumentException('Consumed material quantity must be greater than zero.');
        }

        $balance = $mesOp->getMaterialBalance($productId);
        if ($balance['has_reservation'] && $balance['issued_qty'] > 0 && $quantity > ($balance['remaining_qty'] + 0.0001)) {
            throw new \InvalidArgumentException(
                'Cannot consume ' . rtrim(rtrim(number_format($quantity, 4, '.', ''), '0'), '.') . ': exceeds remaining unused issued quantity of ' . rtrim(rtrim(number_format($balance['remaining_qty'], 4, '.', ''), '0'), '.') . '.'
            );
        }

        $actorId = $userId ?? auth()->id();
        $unitCost = $this->resolveIssuedUnitCost((int) $rework->tenant_id, (int) $rework->original_production_order_id, $productId);
        $totalCost = round($quantity * $unitCost, 4);

        $row = \App\Domains\Production\Models\ProductionOrderMaterialExtra::create([
            'tenant_id' => $rework->tenant_id,
            'production_order_id' => $rework->original_production_order_id,
            'production_order_operation_id' => $mesOp->id,
            'rework_order_id' => $rework->id,
            'production_batch_id' => $rework->batch_id,
            'product_id' => $productId,
            'quantity' => round($quantity, 4),
            'unit_cost' => $unitCost,
            'total_cost' => $totalCost,
            'reason' => trim($reason ?: "Consumed in rework {$rework->rework_number}"),
            'recorded_by' => $actorId,
            'recorded_at' => now(),
        ]);

        $rework->material_consumed_cost = round((float) ($rework->material_consumed_cost ?? 0.0) + $totalCost, 4);
        $rework->actual_cost = round((float) ($rework->actual_cost ?? 0.0) + $totalCost, 4);
        $rework->material_consumption_logged = true;
        $rework->save();

        if ($rework->original_production_order_id && $totalCost > 0) {
            ProductionCostAdjustment::create([
                'tenant_id' => $rework->tenant_id,
                'production_order_id' => $rework->original_production_order_id,
                'adjustment_date' => now()->toDateString(),
                'cost_component' => ProductionCostAdjustment::COMPONENT_MATERIAL,
                'category' => ProductionCostAdjustment::CATEGORY_REWORK_EXPENSE,
                'description' => "Rework Material Consumed for Rework Order {$rework->rework_number}",
                'amount' => $totalCost,
                'status' => 'recorded',
                'notes' => "Logged {$quantity} unit(s) @ {$unitCost} on rework op {$mesOp->operation_number} (#{$mesOp->id})",
                'created_by' => $actorId,
                'updated_by' => $actorId,
            ]);
        }

        app(ProductionWipService::class)->logMaterialTransaction(
            (int) $rework->original_production_order_id,
            'material_extra_consumed',
            $quantity,
            0.0,
            $mesOp->id,
            "Rework {$rework->rework_number} consumed {$quantity} of product #{$productId}" . ($reason ? ": {$reason}" : ''),
            $actorId
        );

        app(ProductionReadinessRefresher::class)->forOrder((int) $rework->original_production_order_id);

        return $row;
    }

    /**
     * Sync a rework order after its linked unscheduled MES operation logs progress or completes.
     * Reuses the live resource snapshot rates saved on the MES rework operation.
     */
    public function syncFromMesOperation(
        ProductionOrderOperation $mesOp,
        float $produced,
        float $setupMinutes,
        float $runMinutes,
        bool $isTargetReached,
        ?int $userId = null,
        array $consumedMaterials = [],
        bool $consumptionLogged = false
    ): void {
        if (!$mesOp->rework_order_id) {
            return;
        }

        $rework = ProductionReworkOrder::lockForUpdate()->find($mesOp->rework_order_id);
        if (!$rework) {
            return;
        }

        if ($consumptionLogged || $consumedMaterials !== []) {
            $rework->material_consumption_logged = true;
        }
        if ($consumedMaterials !== []) {
            foreach ($consumedMaterials as $row) {
                $pid = (int) ($row['product_id'] ?? 0);
                $qty = (float) ($row['quantity'] ?? 0);
                if ($pid > 0 && $qty > 0) {
                    $this->recordMaterialConsumption(
                        $rework,
                        $mesOp,
                        $pid,
                        $qty,
                        "Consumed during rework execution ({$rework->rework_number})",
                        $userId
                    );
                    $rework->refresh();
                }
            }
        }

        $laborRatePerMin = (float) ($mesOp->labor_rate_per_minute ?? 0.0);
        $machineRatePerMin = (float) ($mesOp->machine_rate_per_minute ?? 0.0);
        $overheadRatePerHr = (float) ($mesOp->overhead_rate_per_hour ?? 0.0);

        $totalMinutes = max(0.0, $setupMinutes + $runMinutes);
        $hours = $totalMinutes / 60.0;

        $laborCost = round($totalMinutes * $laborRatePerMin, 4);
        $machineCost = round($totalMinutes * $machineRatePerMin, 4);
        $overheadCost = round($totalMinutes * ($overheadRatePerHr / 60.0), 4);
        $addedCost = round($laborCost + $machineCost + $overheadCost, 4);

        $rework->actual_cost = round((float) $rework->actual_cost + $addedCost, 4);
        $rework->labor_hours_actual = round((float) $rework->labor_hours_actual + $hours, 4);
        $rework->machine_hours_actual = round((float) $rework->machine_hours_actual + ($mesOp->machine_id ? $hours : 0.0), 4);
        if ($rework->status === 'draft') {
            $rework->status = 'running';
        }
        $rework->save();

        // Record rework cost adjustment on parent production order for COGM / costing audit.
        // WARNING: Do NOT sum ProductionCostAdjustment(CATEGORY_REWORK_EXPENSE) with wip.total_value in future reports —
        // wip.total_value already includes rework material (from issue) and rework labor/machine/OH (added below).
        if ($rework->original_production_order_id && $addedCost > 0) {
            $actorId = $userId ?? auth()->id() ?? $rework->created_by;
            $components = [
                ProductionCostAdjustment::COMPONENT_LABOR => ['amount' => $laborCost, 'label' => 'Labor'],
                ProductionCostAdjustment::COMPONENT_MACHINE => ['amount' => $machineCost, 'label' => 'Machine'],
                ProductionCostAdjustment::COMPONENT_OVERHEAD => ['amount' => $overheadCost, 'label' => 'Overhead'],
            ];
            foreach ($components as $component => $cfg) {
                if ($cfg['amount'] > 0) {
                    ProductionCostAdjustment::create([
                        'tenant_id' => $rework->tenant_id,
                        'production_order_id' => $rework->original_production_order_id,
                        'adjustment_date' => now()->toDateString(),
                        'cost_component' => $component,
                        'category' => ProductionCostAdjustment::CATEGORY_REWORK_EXPENSE,
                        'description' => "Rework {$cfg['label']} Expense for Rework Order {$rework->rework_number}",
                        'amount' => $cfg['amount'],
                        'status' => 'recorded',
                        'notes' => "Logged from MES rework operation {$mesOp->operation_number} (#{$mesOp->id})",
                        'created_by' => $actorId,
                        'updated_by' => $actorId,
                    ]);
                }
            }
        }

        // Update WIP cost and restore/re-QC produced units
        $targetBatchId = $rework->batch_id;
        $wip = ($targetBatchId && \App\Domains\Production\Models\ProductionBatch::where('tenant_id', $rework->tenant_id)->where('id', $targetBatchId)->exists())
            ? \App\Domains\Production\Models\ProductionWip::where('production_order_id', $rework->original_production_order_id)->where('production_batch_id', $targetBatchId)->first()
            : null;
        if (!$wip) {
            $wip = \App\Domains\Production\Models\ProductionWip::where('production_order_id', $rework->original_production_order_id)->first();
        }

        $originalOp = $rework->production_order_operation_id
            ? ProductionOrderOperation::with('routingOperation')->find($rework->production_order_operation_id)
            : null;

        if ($wip && $addedCost > 0) {
            $wip->labor_cost = round((float) $wip->labor_cost + $laborCost, 4);
            $wip->machine_cost = round((float) $wip->machine_cost + $machineCost, 4);
            $wip->overhead_cost = round((float) $wip->overhead_cost + $overheadCost, 4);
            $wip->total_value = round((float) $wip->total_value + $addedCost, 4);
            $wip->save();
        }

        if ($produced > 0 && $originalOp && $wip) {
            $isQcRequired = (bool) ($originalOp->quality_required || ($originalOp->routingOperation?->quality_required ?? false) || ($originalOp->routingOperation?->operation_type === 'inspection'));
            $batchIdCandidate = $rework->batch_id ?? $wip->production_batch_id;
            $validBatchId = ($batchIdCandidate && \App\Domains\Production\Models\ProductionBatch::where('tenant_id', $wip->tenant_id)->where('id', $batchIdCandidate)->exists())
                ? (int) $batchIdCandidate
                : null;

            $wip->rejected_quantity = max(0.0, round((float) $wip->rejected_quantity - $produced, 4));
            if ($isQcRequired) {
                $wip->save();
                \App\Domains\Production\Models\ProductionOrderProgressLog::create([
                    'tenant_id' => $rework->tenant_id,
                    'production_order_id' => $rework->original_production_order_id,
                    'operation_id' => $originalOp->id,
                    'production_batch_id' => $validBatchId,
                    'quantity_produced' => $produced,
                    'quantity_rejected' => 0,
                    'remarks' => "Rework Order {$rework->rework_number} output sent for Quality Re-Inspection.",
                    'recorded_by' => $userId ?? auth()->id() ?? 1,
                    'recorded_at' => now(),
                ]);
                \App\Domains\Production\Models\ProductionWipTransaction::create([
                    'tenant_id' => $wip->tenant_id,
                    'wip_id' => $wip->id,
                    'production_order_id' => $wip->production_order_id,
                    'production_batch_id' => $validBatchId,
                    'from_operation_id' => $originalOp->routing_operation_id,
                    'to_operation_id' => $originalOp->routing_operation_id,
                    'from_work_center_id' => $mesOp->work_center_id,
                    'to_work_center_id' => $originalOp->work_center_id,
                    'transaction_type' => 'rework_pending_qc',
                    'quantity' => $produced,
                    'good_quantity' => 0,
                    'rework_quantity' => -$produced,
                    'remarks' => "Rework logged {$produced} units. Routed to Quality Re-Inspection (Pending QC).",
                    'transaction_at' => now(),
                ]);
            } else {
                $originalOp->quantity_produced = round((float) $originalOp->quantity_produced + $produced, 4);
                $originalOp->save();
                $nextOpExists = ProductionOrderOperation::where('production_order_id', $wip->production_order_id)
                    ->whereNull('rework_order_id')
                    ->where(function ($q) use ($originalOp) {
                        $q->where('previous_operation_id', $originalOp->id)
                            ->orWhereHas('predecessorDependencies', fn ($d) => $d->where('predecessor_operation_id', $originalOp->id))
                            ->orWhere(function ($sub) use ($originalOp) {
                                $originalOp->source_product_id
                                    ? $sub->where('source_product_id', $originalOp->source_product_id)
                                    : $sub->whereNull('source_product_id');
                                $sub->where('sequence', '>', $originalOp->sequence);
                            });
                    })
                    ->exists();
                if (!$nextOpExists) {
                    $wip->completed_quantity = round((float) $wip->completed_quantity + $produced, 4);
                }
                $wip->available_quantity = round((float) $wip->available_quantity + $produced, 4);
                $wip->save();

                if ($validBatchId) {
                    app(BatchProductionService::class)->reconcileBatchActualQuantity($validBatchId);
                }
                \App\Domains\Production\Models\ProductionWipTransaction::create([
                    'tenant_id' => $wip->tenant_id,
                    'wip_id' => $wip->id,
                    'production_order_id' => $wip->production_order_id,
                    'production_batch_id' => $validBatchId,
                    'from_operation_id' => $originalOp->routing_operation_id,
                    'to_operation_id' => $originalOp->routing_operation_id,
                    'from_work_center_id' => $mesOp->work_center_id,
                    'to_work_center_id' => $originalOp->work_center_id,
                    'transaction_type' => 'rework_completed',
                    'quantity' => $produced,
                    'good_quantity' => $produced,
                    'rework_quantity' => -$produced,
                    'remarks' => "Rework completed: {$produced} units restored to available WIP.",
                    'transaction_at' => now(),
                ]);
                app(ProductionWipService::class)->evaluateAndExecuteWipTransfers($originalOp->id, $userId ?? $wip->created_by);
            }
        } elseif ($produced > 0 && !$originalOp && $wip) {
            // Final QC rework (no specific operation): decrement rejected qty & log rework_pending_qc for audit
            $batchIdCandidate = $rework->batch_id ?? $wip->production_batch_id;
            $validBatchId = ($batchIdCandidate && \App\Domains\Production\Models\ProductionBatch::where('tenant_id', $wip->tenant_id)->where('id', $batchIdCandidate)->exists())
                ? (int) $batchIdCandidate
                : null;
            $wip->rejected_quantity = max(0.0, round((float) $wip->rejected_quantity - $produced, 4));
            $wip->save();
            \App\Domains\Production\Models\ProductionWipTransaction::create([
                'tenant_id' => $wip->tenant_id,
                'wip_id' => $wip->id,
                'production_order_id' => $wip->production_order_id,
                'production_batch_id' => $validBatchId,
                'from_operation_id' => null,
                'to_operation_id' => null,
                'from_work_center_id' => $mesOp->work_center_id,
                'to_work_center_id' => $wip->current_work_center_id,
                'transaction_type' => 'rework_pending_qc',
                'quantity' => $produced,
                'good_quantity' => 0,
                'rework_quantity' => -$produced,
                'remarks' => "Final QC rework ({$rework->rework_number}) logged {$produced} units. Returned to Final QC queue.",
                'transaction_at' => now(),
            ]);
        }

        if ($isTargetReached) {
            $rework->update(['status' => 'completed']);
            app(NcrDecisionService::class)->reworkCompleted($rework);

            $this->eventService->writeEvent($mesOp->tenant_id, [
                'production_order_id' => $rework->original_production_order_id,
                'event_type' => 'Rework Completed',
                'title' => 'Rework Order Finalized',
                'description' => "Rework order {$rework->rework_number} completed. Actual Rework Cost: " . format_currency((float) $rework->actual_cost) . '.',
                'severity' => 'success',
                'event_source' => 'ReworkService',
                'triggered_by' => $userId,
            ]);
        }
    }

    /**
     * Calculate dynamic cost estimate based on planned operations and Work Center / Machine rates.
     */
    public function calculateDynamicCostEstimate(int $tenantId, array $data, array $operations): float
    {
        $totalEstimate = 0.0;
        $defaultOpMinutes = 30.0; // standard default estimated duration per planned rework stage

        foreach ($operations as $op) {
            $wcId = $op['work_center_id'] ?? ($data['work_center_id'] ?? null);
            $wc = $wcId ? WorkCenter::where('tenant_id', $tenantId)->find($wcId) : null;

            $laborRatePerMinute = $wc ? ($wc->calculatedLaborCostPerHour() / 60.0) : 0.0;
            $overheadRatePerMinute = $wc ? ($wc->calculatedOverheadCostPerHour() / 60.0) : 0.0;

            $machineRatePerMinute = 0.0;
            if (!empty($op['machine_id'])) {
                $prodOrderId = $data['original_production_order_id'] ?? null;
                if ($prodOrderId) {
                    $orderOp = \App\Domains\Production\Models\ProductionOrderOperation::where('tenant_id', $tenantId)
                        ->where('production_order_id', $prodOrderId)
                        ->where(function ($q) use ($wcId, $op) {
                            if ($wcId) {
                                $q->where('work_center_id', $wcId);
                            }
                            $q->orWhere('machine_id', $op['machine_id']);
                        })
                        ->with('routingOperation')
                        ->first();
                    $machineRatePerMinute = (float) ($orderOp?->routingOperation?->machine_cost_rate ?? 0.0);
                }
            }

            $opMinutes = (float) ($op['planned_minutes'] ?? $defaultOpMinutes);
            $totalEstimate += $opMinutes * ($laborRatePerMinute + $overheadRatePerMinute + $machineRatePerMinute);
        }

        return round($totalEstimate, 2);
    }

    /**
     * Start rework operation.
     */
    public function startOperation(int $reworkOpId, ?int $tenantId = null, ?int $machineId = null): void
    {
        $op = ProductionReworkOperation::query()
            ->when($tenantId !== null, fn($query) => $query->where('tenant_id', $tenantId))
            ->findOrFail($reworkOpId);

        if ($op->status === 'completed') {
            throw new \InvalidArgumentException('Completed rework operations cannot be restarted.');
        }

        if ($op->status === 'running') {
            return;
        }

        $updateData = [
            'status' => 'running',
            'actual_start' => Carbon::now(),
        ];
        if ($machineId) {
            $updateData['machine_id'] = $machineId;
        }

        $op->update($updateData);

        $rework = $op->reworkOrder;
        if ($rework->status === 'draft') {
            $rework->update(['status' => 'running']);
        }

        $this->eventService->writeEvent($op->tenant_id, [
            'production_order_id' => $rework->original_production_order_id,
            'machine_id' => $op->machine_id,
            'event_type' => 'Rework Started',
            'title' => 'Rework Execution Triggered',
            'description' => "Rework operation {$op->name} has started on order #{$rework->original_production_order_id}.",
            'severity' => 'info',
            'event_source' => 'ReworkService',
        ]);
    }

    /**
     * Complete rework operation and update actual accumulated cost.
     */
    public function completeOperation(int $reworkOpId, array $data, ?int $tenantId = null): void
    {
        DB::transaction(function () use ($reworkOpId, $data, $tenantId) {
            $op = ProductionReworkOperation::query()
                ->when($tenantId !== null, fn($query) => $query->where('tenant_id', $tenantId))
                ->findOrFail($reworkOpId);

            if ($op->status === 'completed') {
                return;
            }

            if ($op->status !== 'running') {
                throw new \InvalidArgumentException('Only running rework operations can be completed.');
            }

            $start = $op->actual_start ?? Carbon::now()->subMinutes(30);
            $end = Carbon::now();

            $actualElapsedMinutes = (float) $start->diffInMinutes($end);
            $runMinutes = isset($data['processing_time_actual']) && (float) $data['processing_time_actual'] > 0
                ? (float) $data['processing_time_actual']
                : $actualElapsedMinutes;

            $setupMinutes = isset($data['setup_time_actual']) ? (float) $data['setup_time_actual'] : (float) ($op->setup_time_actual ?? 0.0);
            $totalMinutes = $setupMinutes + $runMinutes;
            $hours = $totalMinutes / 60.0;

            $op->loadMissing(['workCenter', 'machine', 'reworkOrder.ncr.operation.routingOperation']);

            $wc = $op->workCenter;
            $wcLaborRate = $wc ? ($wc->calculatedLaborCostPerHour() / 60.0) : 0.0;
            $wcOverheadRate = $wc ? ($wc->calculatedOverheadCostPerHour() / 60.0) : 0.0;

            // Resolve machine rate dynamically if machine assigned
            $machineRatePerMinute = 0.0;
            if ($op->machine_id) {
                $routingMachineRate = (float) ($op->reworkOrder?->ncr?->operation?->routingOperation?->machine_cost_rate ?? 0.0);
                $machineRatePerMinute = $routingMachineRate;
            }

            $laborCost = round($totalMinutes * $wcLaborRate, 2);
            $machineCost = round($totalMinutes * $machineRatePerMinute, 2);
            $overheadCost = round($totalMinutes * $wcOverheadRate, 2);
            $addedNonMaterialCost = round($laborCost + $machineCost + $overheadCost, 2);

            $op->update([
                'status' => 'completed',
                'actual_end' => $end,
                'setup_time_actual' => $setupMinutes,
                'processing_time_actual' => $runMinutes / 60.0,
            ]);

            $rework = $op->reworkOrder;
            $rework->update([
                'actual_cost' => $rework->actual_cost + $addedNonMaterialCost,
                'labor_hours_actual' => $rework->labor_hours_actual + $hours,
                'machine_hours_actual' => $rework->machine_hours_actual + ($op->machine_id ? $hours : 0.00),
            ]);

            // If all operations are complete, mark rework order as completed
            $incomplete = ProductionReworkOperation::where('rework_order_id', $rework->id)
                ->where('status', '!=', 'completed')
                ->exists();

            if (!$incomplete) {
                $rework->update(['status' => 'completed']);

                // Record non-material Rework Expense in ProductionCostAdjustment on parent production order.
                // CRITICAL ERP RULE: Material cost is explicitly excluded here to prevent double-counting,
                // as rework material was already captured via ProductionOrderIssue and StockService outflow.
                $totalReworkLabor = 0.0;
                $totalReworkMachine = 0.0;
                $totalReworkOverhead = 0.0;

                if ($rework->original_production_order_id) {
                    $parentOrder = ProductionOrder::find($rework->original_production_order_id);
                    if ($parentOrder) {
                        $rework->loadMissing(['operations.workCenter', 'ncr.operation.routingOperation']);

                        foreach ($rework->operations as $cOp) {
                            $cMins = round((float) ($cOp->setup_time_actual ?? 0.0) + ((float) ($cOp->processing_time_actual ?? 0.0) * 60.0), 2);
                            $cWc = $cOp->workCenter;
                            $cLaborRate = $cWc ? ($cWc->calculatedLaborCostPerHour() / 60.0) : 0.0;
                            $cOverheadRate = $cWc ? ($cWc->calculatedOverheadCostPerHour() / 60.0) : 0.0;
                            $cMachineRate = 0.0;
                            if ($cOp->machine_id) {
                                $cMachineRate = (float) ($rework->ncr?->operation?->routingOperation?->machine_cost_rate ?? 0.0);
                            }

                            $totalReworkLabor += $cMins * $cLaborRate;
                            $totalReworkMachine += $cMins * $cMachineRate;
                            $totalReworkOverhead += $cMins * $cOverheadRate;
                        }

                        $totalReworkLabor = round($totalReworkLabor, 2);
                        $totalReworkMachine = round($totalReworkMachine, 2);
                        $totalReworkOverhead = round($totalReworkOverhead, 2);

                        if ($totalReworkLabor > 0.0) {
                            ProductionCostAdjustment::create([
                                'tenant_id'           => $parentOrder->tenant_id,
                                'production_order_id' => $parentOrder->id,
                                'adjustment_date'     => now()->toDateString(),
                                'cost_component'      => ProductionCostAdjustment::COMPONENT_LABOR,
                                'category'            => ProductionCostAdjustment::CATEGORY_REWORK_EXPENSE,
                                'description'         => "Rework Labor Expense for Rework Order {$rework->rework_number}",
                                'amount'              => $totalReworkLabor,
                                'status'              => 'recorded',
                                'notes'               => "Generated upon completion of Rework #{$rework->id}",
                                'created_by'          => auth()->id() ?? $rework->created_by,
                                'updated_by'          => auth()->id() ?? $rework->created_by,
                            ]);
                        }

                        if ($totalReworkMachine > 0.0) {
                            ProductionCostAdjustment::create([
                                'tenant_id'           => $parentOrder->tenant_id,
                                'production_order_id' => $parentOrder->id,
                                'adjustment_date'     => now()->toDateString(),
                                'cost_component'      => ProductionCostAdjustment::COMPONENT_MACHINE,
                                'category'            => ProductionCostAdjustment::CATEGORY_REWORK_EXPENSE,
                                'description'         => "Rework Machine Expense for Rework Order {$rework->rework_number}",
                                'amount'              => $totalReworkMachine,
                                'status'              => 'recorded',
                                'notes'               => "Generated upon completion of Rework #{$rework->id}",
                                'created_by'          => auth()->id() ?? $rework->created_by,
                                'updated_by'          => auth()->id() ?? $rework->created_by,
                            ]);
                        }

                        if ($totalReworkOverhead > 0.0) {
                            ProductionCostAdjustment::create([
                                'tenant_id'           => $parentOrder->tenant_id,
                                'production_order_id' => $parentOrder->id,
                                'adjustment_date'     => now()->toDateString(),
                                'cost_component'      => ProductionCostAdjustment::COMPONENT_OVERHEAD,
                                'category'            => ProductionCostAdjustment::CATEGORY_REWORK_EXPENSE,
                                'description'         => "Rework Overhead Expense for Rework Order {$rework->rework_number}",
                                'amount'              => $totalReworkOverhead,
                                'status'              => 'recorded',
                                'notes'               => "Generated upon completion of Rework #{$rework->id}",
                                'created_by'          => auth()->id() ?? $rework->created_by,
                                'updated_by'          => auth()->id() ?? $rework->created_by,
                            ]);
                        }
                    }
                }

                // QU-05: no automatic NCR closing any more — the NCR is closed by hand (e-signature) once every unit is
                // decided and no rework is open. The rework order carries its own quantity and operation (QA-03, no
                // loose matching); the operation's rejected count already dropped when the rework was decided (QA-02).
                // A final QC rework (no operation) returns its units to "waiting for final QC" (FinalQualityGateService).
                app(NcrDecisionService::class)->reworkCompleted($rework);
                $reworkQty = round((float) ($rework->quantity ?? 0), 4);
                $originalOp = $rework->production_order_operation_id
                    ? \App\Domains\Production\Models\ProductionOrderOperation::find($rework->production_order_operation_id)
                    : null;

                if ($reworkQty > 0 && $originalOp) {
                    $isQcRequired = (bool) ($originalOp->quality_required || ($originalOp->routingOperation?->quality_required ?? false) || ($originalOp->routingOperation?->operation_type === 'inspection'));

                    if (!$isQcRequired) {
                        $originalOp->quantity_produced += $reworkQty;
                        $originalOp->save();
                    }

                    // Update WIP counts
                    $targetBatchId = $rework->batch_id;
                    $wip = ($targetBatchId && \App\Domains\Production\Models\ProductionBatch::where('tenant_id', $rework->tenant_id)->where('id', $targetBatchId)->exists())
                        ? \App\Domains\Production\Models\ProductionWip::where('production_order_id', $rework->original_production_order_id)->where('production_batch_id', $targetBatchId)->first()
                        : null;

                    if (!$wip) {
                        $wip = \App\Domains\Production\Models\ProductionWip::where('production_order_id', $rework->original_production_order_id)->first();
                    }

                    if ($wip) {
                        $nextOpExists = \App\Domains\Production\Models\ProductionOrderOperation::where('production_order_id', $wip->production_order_id)
                            ->where(function ($q) use ($originalOp) {
                                $q->where('previous_operation_id', $originalOp->id)
                                  ->orWhereHas('predecessorDependencies', fn($d) => $d->where('predecessor_operation_id', $originalOp->id))
                                  ->orWhere(function ($sub) use ($originalOp) {
                                      if ($originalOp->source_product_id) {
                                          $sub->where('source_product_id', $originalOp->source_product_id);
                                      } else {
                                          $sub->whereNull('source_product_id');
                                      }
                                      $sub->where('sequence', '>', $originalOp->sequence);
                                  });
                            })
                            ->exists();

                        $wip->rejected_quantity = max(0.0000, $wip->rejected_quantity - $reworkQty);
                        if (isset($totalReworkLabor) && ($totalReworkLabor > 0 || $totalReworkMachine > 0 || $totalReworkOverhead > 0)) {
                            $wip->labor_cost += $totalReworkLabor;
                            $wip->machine_cost += $totalReworkMachine;
                            $wip->overhead_cost += $totalReworkOverhead;
                            $wip->total_value += ($totalReworkLabor + $totalReworkMachine + $totalReworkOverhead);
                        }
                        $wip->save();

                        $batchIdCandidate = $rework->batch_id ?? $wip->production_batch_id;
                        $validBatchId = ($batchIdCandidate && \App\Domains\Production\Models\ProductionBatch::where('tenant_id', $wip->tenant_id)->where('id', $batchIdCandidate)->exists())
                            ? (int) $batchIdCandidate
                            : null;

                        if ($isQcRequired) {
                            // Operation requires QC -> Log progress log so getPendingQcQuantity() routes reworked units to Pending QC
                            \App\Domains\Production\Models\ProductionOrderProgressLog::create([
                                'tenant_id' => $rework->tenant_id,
                                'production_order_id' => $rework->original_production_order_id,
                                'operation_id' => $originalOp->id,
                                'production_batch_id' => $validBatchId,
                                'quantity_produced' => $reworkQty,
                                'quantity_rejected' => 0,
                                'remarks' => "Rework Order {$rework->rework_number} completed. Sent for Quality Re-Inspection.",
                                'recorded_by' => auth()->id() ?? $rework->created_by ?? 1,
                                'recorded_at' => now(),
                            ]);

                            \App\Domains\Production\Models\ProductionWipTransaction::create([
                                'tenant_id' => $wip->tenant_id,
                                'wip_id' => $wip->id,
                                'production_order_id' => $wip->production_order_id,
                                'production_batch_id' => $validBatchId,
                                'from_operation_id' => $originalOp ? $originalOp->routing_operation_id : null,
                                'to_operation_id' => $originalOp ? $originalOp->routing_operation_id : null,
                                'from_work_center_id' => $originalOp ? $originalOp->work_center_id : null,
                                'to_work_center_id' => $originalOp ? $originalOp->work_center_id : null,
                                'transaction_type' => 'rework_pending_qc',
                                'quantity' => $reworkQty,
                                'good_quantity' => 0,
                                'rework_quantity' => -$reworkQty,
                                'remarks' => "Rework completed for {$reworkQty} units. Routed to Quality Re-Inspection (Pending QC).",
                                'transaction_at' => now(),
                            ]);
                        } else {
                            // Operation does NOT require QC -> Directly accept into WIP and unlock successor operations
                            if (!$nextOpExists) {
                                $wip->completed_quantity += $reworkQty;
                            }
                            $wip->available_quantity += $reworkQty;
                            $wip->save();

                            if ($validBatchId) {
                                app(\App\Domains\Production\Services\BatchProductionService::class)->reconcileBatchActualQuantity($validBatchId);
                            }

                            \App\Domains\Production\Models\ProductionWipTransaction::create([
                                'tenant_id' => $wip->tenant_id,
                                'wip_id' => $wip->id,
                                'production_order_id' => $wip->production_order_id,
                                'production_batch_id' => $validBatchId,
                                'from_operation_id' => $originalOp ? $originalOp->routing_operation_id : null,
                                'to_operation_id' => $originalOp ? $originalOp->routing_operation_id : null,
                                'from_work_center_id' => $originalOp ? $originalOp->work_center_id : null,
                                'to_work_center_id' => $originalOp ? $originalOp->work_center_id : null,
                                'transaction_type' => 'rework_completed',
                                'quantity' => $reworkQty,
                                'good_quantity' => $reworkQty,
                                'rework_quantity' => -$reworkQty,
                                'remarks' => "Rework completed: {$reworkQty} units restored to available WIP.",
                                'transaction_at' => now(),
                            ]);

                            app(\App\Domains\Production\Services\ProductionWipService::class)->evaluateAndExecuteWipTransfers($originalOp->id, auth()->id() ?? $wip->created_by);
                        }
                    }
                }

                $this->eventService->writeEvent($op->tenant_id, [
                    'production_order_id' => $rework->original_production_order_id,
                    'event_type' => 'Rework Completed',
                    'title' => 'Rework Order Finalized',
                    'description' => "Rework order {$rework->rework_number} completed. Actual Rework Cost: " . format_currency((float) $rework->actual_cost) . ".",
                    'severity' => 'success',
                    'event_source' => 'ReworkService',
                ]);
            }
        });
    }

    /**
     * S-7 (QU-05, docs/quality_rework_scrap_map_2026-12-01.md §8): a failed rework sends its units back to their NCR, to
     * be decided again there (scrap, another rework, or use as is with a waiver). Nothing is scrapped automatically any more.
     */
    public function failRework(int $reworkId, array $data = [], ?int $tenantId = null): ProductionReworkOrder
    {
        return DB::transaction(function () use ($reworkId, $data, $tenantId) {
            /** @var ProductionReworkOrder $rework */
            $rework = ProductionReworkOrder::query()
                ->when($tenantId !== null, fn($q) => $q->where('tenant_id', $tenantId))
                ->lockForUpdate()
                ->findOrFail($reworkId);

            if ($rework->status === 'failed') {
                return $rework;
            }

            if (in_array($rework->status, ['completed', 'cancelled'], true)) {
                throw new \InvalidArgumentException("Rework order {$rework->rework_number} is already {$rework->status} and cannot be marked as failed.");
            }

            $userId = auth()->id() ?? $data['user_id'] ?? null;
            $failureReason = $data['reason'] ?? $data['remarks'] ?? 'Rework attempt failed.';
            $now = Carbon::now();

            $mesOp = ProductionOrderOperation::where('rework_order_id', $rework->id)->lockForUpdate()->first();
            $mesSched = ProductionScheduleOperation::where('rework_order_id', $rework->id)->lockForUpdate()->first();
            $alreadyReturned = (float) ($mesOp?->quantity_produced ?? 0.0);

            // Capture any unlogged running time cost (even when 0 units completed) and close dangling time log
            if ($mesOp && $mesSched && in_array($mesSched->status, [ProductionScheduleOperation::STATUS_RUNNING, ProductionScheduleOperation::STATUS_PAUSED], true)) {
                $wasRunning = $mesSched->status === ProductionScheduleOperation::STATUS_RUNNING;
                if ($mesSched->actual_start) {
                    $calcEnd = ($wasRunning || !$mesSched->last_paused_at) ? $now : $mesSched->last_paused_at;
                    $pausedSec = (int) ($mesSched->accumulated_paused_seconds ?? 0);
                    $elapsedSec = max(0, $calcEnd->timestamp - $mesSched->actual_start->timestamp - $pausedSec);
                    $totalElapsedMin = max(0.0, round($elapsedSec / 60.0, 2));
                    $prevLoggedMin = (float) \App\Domains\Production\Models\ProductionOrderProgressLog::where('operation_id', $mesOp->id)->sum('run_minutes_logged');
                    $unloggedRunMin = max(0.0, round($totalElapsedMin - $prevLoggedMin, 2));

                    if ($unloggedRunMin > 0.0) {
                        $this->syncFromMesOperation($mesOp, 0.0, 0.0, $unloggedRunMin, false, $userId);
                    }
                }

                // Close dangling open time log segment
                if ($wasRunning) {
                    app(OperationTimeLogService::class)->recordEvent(
                        $mesOp,
                        \App\Domains\Production\Models\ProductionOperationTimeLog::EVENT_PAUSED,
                        [
                            'schedule_operation' => $mesSched,
                            'machine_id' => $mesSched->machine_id,
                            'operator_id' => $userId,
                            'shift_id' => $mesSched->active_shift_id,
                            'source_category' => \App\Domains\Production\Models\ProductionOperationTimeLog::SOURCE_USER_ACTION,
                            'occurred_at' => $now,
                            'logged_at' => $now,
                            'remarks' => "Rework failed: {$failureReason}",
                            'created_by' => $userId,
                        ]
                    );
                }

                // Release machine state and close any open pause downtime
                if ($mesSched->machine_id) {
                    $activeDowntime = \App\Domains\Production\Models\ProductionMachineDowntime::where('tenant_id', $rework->tenant_id)
                        ->where('machine_id', $mesSched->machine_id)
                        ->where('production_order_operation_id', $mesOp->id)
                        ->where('status', \App\Domains\Production\Models\ProductionMachineDowntime::STATUS_OPEN)
                        ->first();
                    if ($activeDowntime) {
                        app(DowntimeService::class)->endDowntime(
                            (int) $rework->tenant_id,
                            $activeDowntime->id,
                            $userId ?? 0,
                            'Rework Failed'
                        );
                    } else {
                        app(MachineStateService::class)->transitionState(
                            (int) $rework->tenant_id,
                            (int) $mesSched->machine_id,
                            'Idle',
                            'Rework Failed',
                            $userId
                        );
                    }
                }
            }

            // Close any active operator assignments on the rework MES op (completed if they logged time, else rejected)
            if ($mesOp) {
                $activeAssignments = \App\Domains\Production\Models\ProductionOperatorAssignment::where('tenant_id', $rework->tenant_id)
                    ->where('production_order_operation_id', $mesOp->id)
                    ->whereIn('status', [
                        \App\Domains\Production\Models\ProductionOperatorAssignment::STATUS_ASSIGNED,
                        \App\Domains\Production\Models\ProductionOperatorAssignment::STATUS_ACCEPTED,
                    ])
                    ->get();
                foreach ($activeAssignments as $asgn) {
                    app(OperatorAssignmentService::class)->remove(
                        (int) $rework->tenant_id,
                        $asgn->id,
                        $userId ?? $asgn->user_id,
                        "Rework order {$rework->rework_number} failed"
                    );
                }
            }

            // Cancel any pending/partial Store MR slips linked to this failed rework order
            \App\Domains\Production\Models\ProductionRequisitionSlip::withoutGlobalScopes()
                ->where('tenant_id', $rework->tenant_id)
                ->where('rework_order_id', $rework->id)
                ->whereIn('status', ['pending', 'partial', 'Pending', 'Partially Issued'])
                ->update(['status' => 'cancelled']);

            $rework->update(['status' => 'failed']);

            ProductionReworkOperation::where('rework_order_id', $rework->id)
                ->where('status', '!=', 'completed')
                ->update(['status' => 'cancelled']);

            ProductionOrderOperation::where('rework_order_id', $rework->id)
                ->whereNotIn('status', [ProductionOrderOperation::STATUS_COMPLETED, ProductionOrderOperation::STATUS_CANCELLED])
                ->update(['status' => ProductionOrderOperation::STATUS_CANCELLED, 'actual_end_time' => $now]);

            ProductionScheduleOperation::where('rework_order_id', $rework->id)
                ->whereNotIn('status', [ProductionScheduleOperation::STATUS_COMPLETED, ProductionScheduleOperation::STATUS_CANCELLED])
                ->update([
                    'status' => ProductionScheduleOperation::STATUS_CANCELLED,
                    'actual_finish' => $now,
                    'last_paused_at' => null,
                    'auto_pause_at' => null,
                    'shift_warning_snoozed_until' => null,
                ]);

            // Return ONLY unreturned units back to the NCR (already-returned units stay active)
            app(NcrDecisionService::class)->reworkFailed($rework, $alreadyReturned);

            $ncrNumber = $rework->ncr?->ncr_number;
            $this->eventService->writeEvent($rework->tenant_id, [
                'production_order_id' => $rework->original_production_order_id,
                'event_type' => 'Rework Failed',
                'title' => 'Rework failed — units back on the NCR',
                'description' => "Rework order {$rework->rework_number} failed ({$failureReason}). Its units are back on NCR {$ncrNumber}, to be decided again.",
                'severity' => 'danger',
                'event_source' => 'ReworkService',
                'triggered_by' => $userId,
            ]);

            return $rework;
        });
    }

    /**
     * Request additional raw material from store for a Rework Order.
     * Generates or appends to a Store Requisition Slip (MR-YYYY-XXXXXX).
     * Warehouse selection is deferred to the Storekeeper in the Store.
     */
    public function requestMaterial(
        int $reworkId,
        int $tenantId,
        int $productId,
        float $quantity,
        ?int $reworkOpId = null,
        ?string $reason = null,
        ?int $userId = null
    ): \App\Domains\Production\Models\ProductionRequisitionSlip {
        if ($quantity <= 0) {
            throw new \InvalidArgumentException('Requested quantity must be greater than zero.');
        }

        return DB::transaction(function () use ($reworkId, $tenantId, $productId, $quantity, $reworkOpId, $reason, $userId) {
            $rework = ProductionReworkOrder::with('originalOrder')->findOrFail($reworkId);
            $parentOrder = $rework->originalOrder;

            $branchId = $parentOrder?->branch_id ?? branch_id() ?? app(\App\Core\Branch\BranchContext::class)->id();
            $companyId = $parentOrder?->company_id ?? company_id() ?? app(\App\Core\Company\CompanyContext::class)->id();

            // 1. Find existing pending slip for this rework order, or create new one
            $slip = \App\Domains\Production\Models\ProductionRequisitionSlip::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('rework_order_id', $reworkId)
                ->whereIn('status', ['pending', 'partial', 'Pending', 'Partially Issued'])
                ->latest('id')
                ->first();

            if (!$slip) {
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

                $slipNotes = "Material requisition for Rework Order {$rework->rework_number}";
                if ($reason) {
                    $slipNotes .= " — {$reason}";
                }

                $slip = \App\Domains\Production\Models\ProductionRequisitionSlip::create([
                    'tenant_id'                 => $tenantId,
                    'company_id'                => $companyId,
                    'branch_id'                 => $branchId,
                    'production_order_id'       => $rework->original_production_order_id,
                    'maintenance_work_order_id' => null,
                    'rework_order_id'           => $rework->id,
                    'source_type'               => \App\Domains\Production\Models\ProductionRequisitionSlip::SOURCE_TYPE_REWORK_ORDER,
                    'requisition_number'        => $reqNumber,
                    'status'                    => 'pending',
                    'requested_by'              => $userId ?? auth()->id(),
                    'requisition_date'          => now()->toDateString(),
                    'notes'                     => $slipNotes,
                ]);
            }

            $product = \App\Domains\Inventory\Models\Product::findOrFail($productId);
            $uomId = $product->uom_id ?? 1;

            \App\Domains\Production\Models\ProductionRequisitionSlipItem::create([
                'tenant_id'                      => $tenantId,
                'production_requisition_slip_id' => $slip->id,
                'product_id'                     => $productId,
                'warehouse_id'                   => null, // Storekeeper determines warehouse upon fulfillment!
                'rework_operation_id'            => $reworkOpId,
                'quantity_planned'               => $quantity,
                'quantity_reserved'              => 0.0,
                'quantity_issued'                => 0.0,
                'uom_id'                         => $uomId,
            ]);

            // Sync reservation on parent order so Material Status reflects it
            if ($parentOrder) {
                $res = \App\Domains\Production\Models\ProductionOrderReservation::where('tenant_id', $tenantId)
                    ->where('production_order_id', $parentOrder->id)
                    ->where('product_id', $productId)
                    ->first();

                if (!$res) {
                    \App\Domains\Production\Models\ProductionOrderReservation::create([
                        'tenant_id'                     => $tenantId,
                        'production_order_id'           => $parentOrder->id,
                        'product_id'                    => $productId,
                        'uom_id'                        => $uomId,
                        'quantity_planned'              => 0.0,
                        'quantity_additional_requested' => $quantity,
                        'quantity_reserved'             => 0.0,
                        'quantity_issued'               => 0.0,
                    ]);
                } else {
                    $res->quantity_additional_requested += $quantity;
                    $res->save();
                }
            }

            $this->eventService->writeEvent($tenantId, [
                'production_order_id' => $rework->original_production_order_id,
                'event_type'          => 'REWORK_MATERIAL_REQUESTED',
                'title'               => 'Rework Material Requested from Store',
                'description'         => "Requested {$quantity} of {$product->name} for Rework #{$rework->rework_number} on MR #{$slip->requisition_number}.",
                'severity'            => 'info',
                'event_source'        => 'ReworkService',
            ]);

            return $slip;
        });
    }
}
