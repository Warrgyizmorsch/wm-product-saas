<?php

namespace App\Domains\Production\Services;

use App\Domains\Production\Models\ProductionQualityInspection;
use App\Domains\Production\Models\ProductionQualityInspectionResult;
use App\Domains\Production\Models\ProductionQualityPlan;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class QualityInspectionService
{
    public function __construct(
        private readonly NcrService $ncrService,
        private readonly ProductionEventService $eventService
    ) {}

    /**
     * Create a Quality Inspection.
     */
    public function createInspection(int $tenantId, array $data): ProductionQualityInspection
    {
        return DB::transaction(function () use ($tenantId, $data) {
            $plan = ProductionQualityPlan::where('tenant_id', $tenantId)->findOrFail($data['quality_plan_id']);
            if (!$plan->isApproved()) {
                // QR-14: draft / pending / historical versions are never used for a new inspection
                throw new \InvalidArgumentException("Quality plan '{$plan->name}' v{$plan->version} is not approved and cannot be used for a new inspection.");
            }

            $order = !empty($data['production_order_id'])
                ? \App\Domains\Production\Models\ProductionOrder::where('tenant_id', $tenantId)->findOrFail($data['production_order_id'])
                : null;

            $inspection = ProductionQualityInspection::create([
                'tenant_id' => $tenantId,
                'company_id' => $data['company_id'] ?? $order?->company_id ?? company_id(),
                'branch_id' => $data['branch_id'] ?? $order?->branch_id ?? branch_id(),
                'quality_plan_id' => $plan->id,
                'stage' => $data['stage'],
                'status' => 'draft',
                'result' => 'passed',
                'production_order_id' => $data['production_order_id'] ?? null,
                'production_order_operation_id' => $data['production_order_operation_id'] ?? null,
                'machine_id' => $data['machine_id'] ?? null,
                'operator_id' => $data['operator_id'] ?? null,
                'batch_id' => $data['batch_id'] ?? null,
                'serial_number_id' => $data['serial_number_id'] ?? null,
            ]);

            // Copy plan parameters as blank result rows
            foreach ($plan->parameters as $param) {
                ProductionQualityInspectionResult::create([
                    'tenant_id' => $tenantId,
                    'quality_inspection_id' => $inspection->id,
                    'quality_plan_parameter_id' => $param->id,
                    'result' => 'passed',
                ]);
            }

            $this->eventService->writeEvent($tenantId, [
                'production_order_id'           => $inspection->production_order_id,
                'production_order_operation_id' => $inspection->production_order_operation_id,
                'machine_id'                    => $inspection->machine_id,
                'operator_id'                   => $inspection->operator_id,
                'event_type'                    => 'Inspection Created',
                'title'                         => 'Quality Inspection Created',
                'description'                   => "Quality inspection #{$inspection->id} created for stage [{$inspection->stage}].",
                'severity'                      => 'info',
                'event_source'                  => 'QualityInspectionService',
            ]);

            return $inspection;
        });
    }

    /**
     * Record results for inspection parameters and evaluate pass/fail criteria.
     */
    public function recordResults(int $inspectionId, array $resultsData, ?int $tenantId = null): void
    {
        DB::transaction(function () use ($inspectionId, $resultsData, $tenantId) {
            $inspection = ProductionQualityInspection::query()
                ->when($tenantId !== null, fn ($query) => $query->where('tenant_id', $tenantId))
                ->findOrFail($inspectionId);

            if (in_array($inspection->status, ['approved', 'closed'], true)) {
                throw new \InvalidArgumentException('Finalized inspections cannot be edited.');
            }

            $overallPassed = true;
            $seenParamIds = [];

            foreach ($resultsData as $res) {
                $resultRow = ProductionQualityInspectionResult::where('quality_inspection_id', $inspectionId)
                    ->when($tenantId !== null, fn ($query) => $query->where('tenant_id', $tenantId))
                    ->where('quality_plan_parameter_id', $res['parameter_id'])
                    ->firstOrFail();

                $seenParamIds[] = (int) $res['parameter_id'];
                $param = $resultRow->parameter;
                $passed = true;

                // Evaluate parameter specific rules (never default missing numeric to 0 or missing pass_fail to true)
                if ($param->type === 'numeric') {
                    $raw = $res['value_numeric'] ?? $res['value'] ?? null;
                    if ($raw === null || $raw === '' || !is_numeric($raw)) {
                        throw new \InvalidArgumentException("Parameter '{$param->name}' requires a numeric value.");
                    }
                    $val = (float) $raw;
                    if (($param->min_value !== null && $val < $param->min_value) ||
                        ($param->max_value !== null && $val > $param->max_value)) {
                        $passed = false;
                    }
                    $resultRow->update([
                        'recorded_value_numeric' => $val,
                        'result' => $passed ? 'passed' : 'failed',
                    ]);
                } elseif ($param->type === 'pass_fail') {
                    $raw = $res['value_pass'] ?? $res['value'] ?? null;
                    if ($raw === null || $raw === '') {
                        throw new \InvalidArgumentException("Parameter '{$param->name}' requires a Pass/Fail result.");
                    }
                    $passed = filter_var($raw, FILTER_VALIDATE_BOOLEAN);
                    $resultRow->update([
                        'recorded_value_pass' => $passed,
                        'result' => $passed ? 'passed' : 'failed',
                    ]);
                } else {
                    $resultRow->update([
                        'recorded_value_text' => $res['value_text'] ?? ($res['value'] ?? null),
                        'result' => 'passed',
                    ]);
                }

                if (! $passed) {
                    $overallPassed = false;
                }
            }

            $missingMandatory = ProductionQualityInspectionResult::where('quality_inspection_id', $inspectionId)
                ->whereNotIn('quality_plan_parameter_id', $seenParamIds ?: [0])
                ->whereHas('parameter', fn ($q) => $q->where('is_mandatory', true))
                ->exists();
            if ($missingMandatory) {
                throw new \InvalidArgumentException('All mandatory inspection parameters must be recorded.');
            }

            $inspection->update([
                'result' => $overallPassed ? 'passed' : 'failed',
                'status' => 'submitted',
            ]);
        });
    }

    /**
     * Approve and finalize the inspection. Creates NCR automatically on failure.
     */
    public function approveInspection(int $inspectionId, int $userId, string $signature, ?int $tenantId = null): void
    {
        DB::transaction(function () use ($inspectionId, $userId, $tenantId) {
            $inspection = ProductionQualityInspection::query()
                ->when($tenantId !== null, fn ($query) => $query->where('tenant_id', $tenantId))
                ->lockForUpdate()
                ->findOrFail($inspectionId);

            if ($inspection->status === 'approved') {
                return;
            }

            if ($inspection->status !== 'submitted') {
                throw new \InvalidArgumentException('Only submitted inspections can be approved.');
            }

            $newResult = ($inspection->result === 'failed') ? 'failed' : 'passed';

            $inspection->update([
                'status' => 'approved',
                'result' => $newResult,
                'audited_by' => $userId,
                'audited_at' => Carbon::now(),
                'esignature' => hash('sha256', $userId.$inspectionId.'approved'.now()->timestamp),
            ]);

            // Timeline event integration
            $this->eventService->writeEvent($inspection->tenant_id, [
                'production_order_id' => $inspection->production_order_id,
                'machine_id' => $inspection->machine_id,
                'event_type' => 'Inspection Finalized',
                'title' => 'Quality Inspection Audited',
                'description' => "Inspection #{$inspection->id} finalized with result: ".strtoupper($newResult),
                'severity' => $newResult === 'passed' ? 'success' : 'warning',
                'event_source' => 'QualityInspectionService',
            ]);

            // Auto NCR creation if failed
            if ($newResult === 'failed') {
                $this->ncrService->createAutoNcr($inspection->id);
            }

            // QF-03: no quantities are booked here — an outsourced operation's units are booked only by its shop-floor QC
            // (performOperationInspection → SubcontractReceiptService::bookAfterQc); the old PO-path hook is removed
            if ($inspection->production_order_operation_id) {
                if ($newResult === 'passed') {
                    app(ProductionWipService::class)->evaluateAndExecuteWipTransfers(
                        $inspection->production_order_operation_id,
                        $userId,
                        $inspection->batch_id
                    );
                    if ($inspection->production_order_id) {
                        app(\App\Domains\Production\Services\ProductionOrderService::class)->reconcileOperationReadiness($inspection->production_order_id);
                        app(\App\Domains\Production\Services\ProductionOrderService::class)->evaluateAndAutoCompleteOrder($inspection->production_order_id, $userId);
                    }
                }
            }
        });
    }

    /** QD: does this order operation need QC (order snapshot first, the routing for older orders)? */
    public function operationNeedsQc(\App\Domains\Production\Models\ProductionOrderOperation $op): bool
    {
        return (bool) ($op->quality_required || ($op->routingOperation?->quality_required ?? false));
    }

    /**
     * QD-02 / QD-03: the open (not yet performed) inspection record of a QC operation, created with the operation's
     * plans (order snapshot). A QC operation keeps one open record while it can still give units for QC: it is made
     * when the operation starts, when a subcontract receipt waits for QC, after each performed record and when the
     * operation's QC page is opened. $extra = true adds another open record by hand (QD-03).
     */
    public function openOperationInspection(\App\Domains\Production\Models\ProductionOrderOperation $op, ?int $userId = null, bool $extra = false): ?ProductionQualityInspection
    {
        if (!$this->operationNeedsQc($op)) {
            return null;
        }

        if (!$extra) {
            $open = ProductionQualityInspection::where('tenant_id', $op->tenant_id)
                ->where('production_order_operation_id', $op->id)
                ->where('status', 'draft')
                ->orderBy('id')
                ->first();
            if ($open) {
                return $open;
            }
            $waiting = app(\App\Domains\Production\Services\MesExecutionService::class)->getPendingQcQuantity($op->id);
            if ($op->status === \App\Domains\Production\Models\ProductionOrderOperation::STATUS_COMPLETED || $waiting <= 0.0001) {
                return null; // nothing waiting for QC — avoid creating a phantom draft record
            }
        }

        return DB::transaction(function () use ($op, $userId) {
            $checklist = app(OrderOperationQualityService::class)->checklistFor($op);

            $inspection = ProductionQualityInspection::create([
                'tenant_id' => $op->tenant_id,
                'company_id' => $op->company_id ?? $op->order?->company_id ?? company_id(),
                'branch_id' => $op->branch_id ?? $op->order?->branch_id ?? branch_id(),
                'quality_plan_id' => $checklist->first()?->quality_plan_id,
                'inspection_number' => $this->nextInspectionNumber((int) $op->tenant_id),
                'stage' => 'in_process',
                'status' => 'draft',
                'result' => 'pending',
                'inspected_quantity' => 0,
                'passed_qty' => 0,
                'failed_qty' => 0,
                'production_order_id' => $op->production_order_id,
                'production_order_operation_id' => $op->id,
                'machine_id' => $op->machine_used_id ?? $op->machine_id,
                'operator_id' => $userId ?? auth()->id(),
            ]);

            foreach ($checklist as $link) {
                if (!$link->plan) {
                    continue;
                }
                \App\Domains\Production\Models\ProductionQualityInspectionPlan::firstOrCreate(
                    ['quality_inspection_id' => $inspection->id, 'quality_plan_id' => $link->plan->id],
                    ['tenant_id' => $inspection->tenant_id, 'is_mandatory' => (bool) $link->is_mandatory]
                );
            }

            return $inspection;
        });
    }

    /** INSP-YYYYMMDD-0001: next number of the day, per tenant (soft-deleted rows included, so numbers never repeat) */
    private function nextInspectionNumber(int $tenantId): string
    {
        $prefix = 'INSP-' . now()->format('Ymd') . '-';
        $last = ProductionQualityInspection::withoutGlobalScopes()->withTrashed()
            ->where('tenant_id', $tenantId)
            ->where('inspection_number', 'like', $prefix . '%')
            ->orderByDesc('inspection_number')
            ->value('inspection_number');
        $next = $last && preg_match('/-(\d+)$/', $last, $m) ? ((int) $m[1]) + 1 : 1;

        return $prefix . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    /**
     * QD-04 (user 2026-11-28): perform an operation's open inspection record. One record = one fixed quantity with one
     * result: every check of the operation's plans is taken for that quantity; when every recorded check passes the
     * whole quantity passes, when any check fails the whole quantity fails. Units of another result go in another record
     * of the same operation. Passed units move on at once (output, WIP, next operation; on an outsourced operation the
     * waiting receipts are booked and get their GRN). Failed units: counted as rejected, NCR + Rework / Scrap as before
     * (the failed-quantity flow is to be discussed — QD open point).
     *
     * @param  array{quantity: float|int|string, parameter_values?: array, inspected_plans?: array, remarks?: ?string, batch_id?: ?int}  $data
     */
    public function performOperationInspection(ProductionQualityInspection $inspection, array $data, int $userId): ProductionQualityInspection
    {
        return DB::transaction(function () use ($inspection, $data, $userId) {
            $inspection = ProductionQualityInspection::whereKey($inspection->id)->lockForUpdate()->firstOrFail();
            if ($inspection->status !== 'draft' || !$inspection->production_order_operation_id) {
                throw new \InvalidArgumentException("Inspection {$inspection->inspection_number} is already performed.");
            }

            $orderOp = \App\Domains\Production\Models\ProductionOrderOperation::where('tenant_id', $inspection->tenant_id)
                ->findOrFail($inspection->production_order_operation_id);
            $orderId = $orderOp->production_order_id;
            $tenantId = (int) $inspection->tenant_id;
            $batchIds = array_values(array_unique(array_filter(array_map('intval', (array) ($data['batch_ids'] ?? [])))));
            $batchId = !empty($data['batch_id']) ? (int) $data['batch_id'] : (count($batchIds) === 1 ? $batchIds[0] : null);
            if (empty($batchIds) && $batchId) {
                $batchIds = [$batchId];
            }
            if (empty($batchIds)) {
                $singleOpBatch = \App\Domains\Production\Models\ProductionBatch::where('tenant_id', $tenantId)
                    ->where('production_order_id', $orderId)
                    ->where('source_operation_id', $orderOp->id)
                    ->orderBy('id')
                    ->value('id');
                if ($singleOpBatch) {
                    $batchId = (int) $singleOpBatch;
                    $batchIds = [$batchId];
                }
            }
            if (count($batchIds) === 1) {
                $batchId = $batchIds[0];
            }
            $serialIds = array_values(array_unique(array_filter(array_map('intval', (array) ($data['serial_number_ids'] ?? [])))));
            $serialAutoFifo = false;
            $prodOrderMode = (string) ($orderOp->order?->production_mode ?? 'standard');
            if (empty($serialIds) && in_array($prodOrderMode, ['serial', 'batch_and_serial'], true) && !empty($batchIds)) {
                $serialIds = \App\Domains\Production\Models\ProductionSerialNumber::where('tenant_id', $tenantId)
                    ->where('production_order_id', $orderId)
                    ->whereIn('batch_id', $batchIds)
                    ->whereNotIn('status', [\App\Domains\Production\Models\ProductionSerialNumber::STATUS_SCRAPPED])
                    ->orderBy('id')
                    ->limit((int) ceil((float) ($data['quantity'] ?? 1)))
                    ->pluck('id')
                    ->map(fn ($v) => (int) $v)
                    ->all();
                $serialAutoFifo = !empty($serialIds);
            }
            $singleSerialId = count($serialIds) === 1 ? $serialIds[0] : null;

            if (!$this->operationNeedsQc($orderOp)) {
                throw new \InvalidArgumentException("Operation {$orderOp->operation_number} does not need QC.");
            }

            $qty = round((float) ($data['quantity'] ?? 0), 4);
            if ($qty <= 0) {
                throw new \InvalidArgumentException('Enter the quantity this inspection covers.');
            }
            $waiting = app(\App\Domains\Production\Services\MesExecutionService::class)->getPendingQcQuantity($orderOp->id, $batchId);
            if ($waiting <= 0.0001) {
                throw new \InvalidArgumentException("No units of operation {$orderOp->operation_number} are waiting for QC. Output must be logged (or received from the vendor) first.");
            }
            if ($qty > $waiting + 0.0001) {
                throw new \InvalidArgumentException('The quantity (' . $this->qtyLabel($qty) . ') is more than the units waiting for QC (' . $this->qtyLabel($waiting) . ').');
            }

            // every check of the operation's plans, judged by the plan rules; mandatory checks must be filled
            $checklist = app(OrderOperationQualityService::class)->checklistForInspection($orderOp, $inspection)
                ->map(fn ($link) => ['plan' => $link->plan, 'is_mandatory' => (bool) $link->is_mandatory])
                ->values();
            $evaluation = $this->evaluateChecklist(
                $checklist,
                (array) ($data['parameter_values'] ?? []),
                (array) ($data['inspected_plans'] ?? []),
                true
            );
            $failedChecks = collect($evaluation['results'])->filter(fn ($row) => !$row['passed']);
            if (empty($evaluation['plans'])) {
                // a QC operation with no plan attached: the inspector states the result for the quantity
                $stated = $data['result'] ?? null;
                if (!in_array($stated, ['passed', 'failed'], true)) {
                    throw new \InvalidArgumentException('This operation has no quality plan: choose whether the quantity passed or failed.');
                }
                $passed = $stated === 'passed';
            } else {
                $passed = $failedChecks->isEmpty();
            }

            $inspection->fill([
                'quality_plan_id' => $evaluation['plans'][0]['plan']->id ?? $inspection->quality_plan_id,
                'status' => 'approved',
                'result' => $passed ? 'passed' : 'failed',
                'inspected_quantity' => $qty,
                'passed_qty' => $passed ? $qty : 0,
                'failed_qty' => $passed ? 0 : $qty,
                'batch_id' => $batchId ?? $inspection->batch_id,
                'serial_number_id' => $singleSerialId ?? $inspection->serial_number_id,
                'machine_id' => $inspection->machine_id ?? $orderOp->machine_used_id ?? $orderOp->machine_id,
                'remarks' => trim(($data['remarks'] ?? '') . ($serialAutoFifo ? ' [Serials auto-selected FIFO]' : '')) ?: null,
                'inspected_at' => now(),
                'audited_by' => $userId,
                'audited_at' => now(),
            ])->save();

            // D5 pivot rows for multi-batch & multi-serial QC
            \Illuminate\Support\Facades\DB::table('production_quality_inspection_batches')->where('inspection_id', $inspection->id)->delete();
            foreach ($batchIds as $bid) {
                \Illuminate\Support\Facades\DB::table('production_quality_inspection_batches')->insert([
                    'tenant_id' => $tenantId,
                    'inspection_id' => $inspection->id,
                    'batch_id' => $bid,
                    'quantity' => count($batchIds) === 1 ? $qty : 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            \Illuminate\Support\Facades\DB::table('production_quality_inspection_serials')->where('inspection_id', $inspection->id)->delete();
            foreach ($serialIds as $sid) {
                \Illuminate\Support\Facades\DB::table('production_quality_inspection_serials')->insert([
                    'tenant_id' => $tenantId,
                    'inspection_id' => $inspection->id,
                    'production_serial_number_id' => $sid,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            // the results of this performance replace any earlier rows (none for an open record)
            ProductionQualityInspectionResult::where('quality_inspection_id', $inspection->id)->delete();
            $this->storeChecklistResults($inspection, $evaluation);

            if ($passed) {
                $orderOp->quantity_produced += $qty;
            } else {
                $orderOp->quantity_rejected += $qty;
            }

            // the operation completes when the passed quantity reaches its target; if qc_pending has no units left waiting
            // and target is not met (due to failed units), reopen the operation to ready so the shortfall can be produced
            $targetQty = (float) ($orderOp->target_produced_qty > 0 ? $orderOp->target_produced_qty : ($orderOp->order->quantity_ordered ?? 0));
            if ($targetQty > 0 && (float) $orderOp->quantity_produced >= ($targetQty - 0.0001)) {
                $orderOp->status = \App\Domains\Production\Models\ProductionOrderOperation::STATUS_COMPLETED;
                $orderOp->actual_end_time = now();

                \App\Domains\Production\Models\ProductionScheduleOperation::where('production_order_operation_id', $orderOp->id)
                    ->update([
                        'status' => \App\Domains\Production\Models\ProductionScheduleOperation::STATUS_COMPLETED,
                        'actual_finish' => now(),
                    ]);
            } elseif ($orderOp->status === \App\Domains\Production\Models\ProductionOrderOperation::STATUS_QC_PENDING) {
                $remainingWaiting = app(\App\Domains\Production\Services\MesExecutionService::class)->getPendingQcQuantity($orderOp->id);
                if ($remainingWaiting <= 0.0001) {
                    $orderOp->status = \App\Domains\Production\Models\ProductionOrderOperation::STATUS_READY;
                    \App\Domains\Production\Models\ProductionScheduleOperation::where('production_order_operation_id', $orderOp->id)
                        ->where('status', \App\Domains\Production\Models\ProductionScheduleOperation::STATUS_QC_PENDING)
                        ->update(['status' => \App\Domains\Production\Models\ProductionScheduleOperation::STATUS_READY]);
                }
            }
            $orderOp->save();

            // TF-10: QC of outsourced work — the waiting subcontract receipts are booked now and get their GRN
            if ($orderOp->is_external) {
                app(SubcontractReceiptService::class)->bookAfterQc($orderOp, $passed ? $qty : 0.0, $passed ? 0.0 : $qty, $userId);
            }

            // passed units move to the next operation
            if ($passed) {
                $effectiveBatchId = $batchId ?? $inspection->batch_id;
                $wip = ($effectiveBatchId && $orderOp->routing_operation_id) ? app(ProductionWipService::class)->getOrCreateWipForBatchOperation(
                    $orderId,
                    $effectiveBatchId,
                    $orderOp->routing_operation_id,
                    $userId
                ) : \App\Domains\Production\Models\ProductionWip::where('production_order_id', $orderId)->first();

                if ($wip) {
                    $wip->available_quantity += $qty;
                    $wip->completed_quantity += $qty;
                    $wip->save();
                }

                app(ProductionWipService::class)->evaluateAndExecuteWipTransfers($orderOp->id, $userId, $effectiveBatchId);
                app(\App\Domains\Production\Services\ProductionOrderService::class)->reconcileOperationReadiness($orderId);
                app(\App\Domains\Production\Services\ProductionOrderService::class)->evaluateAndAutoCompleteOrder($orderId, $userId);
            }

            // failed units (flow to be discussed): NCR + Rework / Scrap as before
            $ncr = null;
            if (!$passed) {
                $ncr = \App\Domains\Production\Models\ProductionNcr::create([
                    'tenant_id' => $tenantId,
                    'ncr_number' => 'NCR-SF-' . strtoupper(uniqid()),
                    'category' => 'process',
                    'source' => \App\Domains\Production\Models\ProductionNcr::SOURCE_OPERATION_QC, // QU-03
                    'quantity' => $qty,
                    'status' => 'open',
                    'disposition_type' => 'pending',
                    'production_order_id' => $orderId,
                    'production_order_operation_id' => $orderOp->id,
                    'quality_inspection_id' => $inspection->id,
                    'batch_id' => $batchId,
                    'serial_number_id' => $singleSerialId,
                    'machine_id' => $orderOp->machine_used_id ?? $orderOp->machine_id,
                    'operator_id' => $userId,
                    'description' => "Inspection {$inspection->inspection_number} failed for " . $this->qtyLabel($qty) . " unit(s) on operation {$orderOp->operation_number}: " . $failedChecks->map(fn ($row) => $row['parameter']->name)->unique()->implode(', ') . ($serialAutoFifo ? ' (serials auto-selected FIFO).' : '.'),
                ]);

                // Carry all batch & serial pivots into auto-raised NCR
                foreach ($batchIds as $bid) {
                    \Illuminate\Support\Facades\DB::table('production_ncr_batches')->insert([
                        'tenant_id' => $tenantId,
                        'ncr_id' => $ncr->id,
                        'batch_id' => $bid,
                        'quantity' => count($batchIds) === 1 ? $qty : 0,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
                foreach ($serialIds as $sid) {
                    \Illuminate\Support\Facades\DB::table('production_ncr_serials')->insert([
                        'tenant_id' => $tenantId,
                        'ncr_id' => $ncr->id,
                        'production_serial_number_id' => $sid,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                app(ProductionNotificationService::class)->notifyNcrCreated($ncr);
                app(ProductionNotificationService::class)->notifyQualityHold($orderOp, $data['remarks'] ?? "Inspection {$inspection->inspection_number} failed.", $ncr->id);
            }

            $this->eventService->writeEvent($tenantId, [
                'production_order_id' => $orderId,
                'production_order_operation_id' => $orderOp->id,
                'operator_id' => $userId,
                'event_type' => 'Operation QC Inspection',
                'title' => 'Operation QC inspection performed',
                'description' => "Inspection {$inspection->inspection_number}: " . $this->qtyLabel($qty) . ' unit(s) ' . ($passed ? 'passed' : 'failed') . " on operation {$orderOp->operation_number}.",
                'severity' => $passed ? 'success' : 'warning',
                'event_source' => 'QualityInspectionService',
            ]);

            // QD-02: keep one open record while units can still come for QC
            $this->openOperationInspection($orderOp->fresh(), $userId);

            return $inspection;
        });
    }

    /**
     * QU-06 W-4: units of an NCR used as is (with a valid deviation waiver) are accepted as a passed QC would accept them:
     * added to the operation's output and WIP, then on to the next operation; the operation completes at its target.
     * (The QC record itself keeps its failed result.)
     */
    public function acceptUnits(\App\Domains\Production\Models\ProductionOrderOperation $orderOp, float $qty, ?int $batchId, int $userId): void
    {
        if ($qty <= 0) {
            return;
        }
        $orderId = $orderOp->production_order_id;

        $orderOp->quantity_produced = round((float) $orderOp->quantity_produced + $qty, 4);
        $targetQty = (float) ($orderOp->target_produced_qty > 0 ? $orderOp->target_produced_qty : ($orderOp->order->quantity_ordered ?? 0));
        if ($targetQty > 0 && (float) $orderOp->quantity_produced >= ($targetQty - 0.0001)) {
            $orderOp->status = \App\Domains\Production\Models\ProductionOrderOperation::STATUS_COMPLETED;
            $orderOp->actual_end_time = now();

            \App\Domains\Production\Models\ProductionScheduleOperation::where('production_order_operation_id', $orderOp->id)
                ->update([
                    'status' => \App\Domains\Production\Models\ProductionScheduleOperation::STATUS_COMPLETED,
                    'actual_finish' => now(),
                ]);
        }
        $orderOp->save();

        $wip = ($batchId && $orderOp->routing_operation_id)
            ? app(ProductionWipService::class)->getOrCreateWipForBatchOperation($orderId, $batchId, $orderOp->routing_operation_id, $userId)
            : \App\Domains\Production\Models\ProductionWip::where('production_order_id', $orderId)->first();
        if ($wip) {
            $wip->available_quantity += $qty;
            $wip->completed_quantity += $qty;
            $wip->save();
        }

        app(ProductionWipService::class)->evaluateAndExecuteWipTransfers($orderOp->id, $userId, $batchId);
        app(\App\Domains\Production\Services\ProductionOrderService::class)->reconcileOperationReadiness($orderId);
        app(\App\Domains\Production\Services\ProductionOrderService::class)->evaluateAndAutoCompleteOrder($orderId, $userId);
    }

    private function qtyLabel(float $qty): string
    {
        return rtrim(rtrim(number_format($qty, 4, '.', ''), '0'), '.');
    }

    /**
     * QR-16 / QP-04 / QP-05: evaluate the submitted checklist against the plans.
     *  - mandatory plans are always inspected; optional plans only when ticked (inspected_plans[])
     *  - when $enforce is true, mandatory parameters of an inspected plan must have a value
     *  - numeric: outside min/max = failed; pass/fail: "fail" = failed; text: always passed
     *
     * @param  \Illuminate\Support\Collection  $checklist  items ['plan' => ProductionQualityPlan, 'is_mandatory' => bool]
     * @return array{plans: array, results: array, mandatory_failed: bool, failed_names: array<int, string>}
     */
    public function evaluateChecklist(\Illuminate\Support\Collection $checklist, array $values, array $inspectedPlanIds, bool $enforce): array
    {
        $inspectedPlanIds = array_map('intval', $inspectedPlanIds);
        $plans = [];
        $results = [];
        $mandatoryFailed = false;
        $failedNames = [];
        $missing = [];

        foreach ($checklist as $entry) {
            $plan = $entry['plan'];
            if (!$plan) {
                continue;
            }
            $planMandatory = (bool) $entry['is_mandatory'];
            if (!$planMandatory && !in_array((int) $plan->id, $inspectedPlanIds, true)) {
                continue; // optional plan not inspected this time
            }
            $plans[] = ['plan' => $plan, 'is_mandatory' => $planMandatory];
            $planValues = (array) ($values[$plan->id] ?? []);

            foreach ($plan->parameters as $param) {
                $raw = $planValues[$param->id] ?? null;
                $hasValue = $raw !== null && $raw !== '';

                if (!$hasValue) {
                    if ($param->is_mandatory) {
                        $missing[] = "{$plan->name}: {$param->name}";
                    }
                    continue;
                }

                $row = ['parameter' => $param, 'numeric' => null, 'pass' => null, 'text' => null, 'passed' => true];
                if ($param->type === \App\Domains\Production\Models\ProductionQualityPlanParameter::TYPE_NUMERIC) {
                    if (!is_numeric($raw)) {
                        $missing[] = "{$plan->name}: {$param->name} (not a number)";
                        continue;
                    }
                    $val = (float) $raw;
                    $row['numeric'] = $val;
                    $row['passed'] = !(($param->min_value !== null && $val < (float) $param->min_value) || ($param->max_value !== null && $val > (float) $param->max_value));
                } elseif ($param->type === \App\Domains\Production\Models\ProductionQualityPlanParameter::TYPE_PASS_FAIL) {
                    $row['pass'] = in_array(strtolower((string) $raw), ['pass', '1', 'true', 'yes'], true);
                    $row['passed'] = $row['pass'];
                } else {
                    $row['text'] = (string) $raw;
                }

                if (!$row['passed'] && $param->is_mandatory) {
                    $mandatoryFailed = true;
                    $failedNames[] = $param->name;
                }
                $results[] = $row;
            }
        }

        if ($enforce && !empty($missing)) {
            throw new \InvalidArgumentException('Enter every mandatory check before submitting: ' . implode('; ', array_slice($missing, 0, 6)) . (count($missing) > 6 ? '…' : '') . '.');
        }

        return [
            'plans'            => $plans,
            'results'          => $results,
            'mandatory_failed' => $mandatoryFailed,
            'failed_names'     => array_values(array_unique($failedNames)),
        ];
    }

    /** Persist the evaluated checklist on an inspection: covered plans + one result row per recorded parameter. */
    public function storeChecklistResults(ProductionQualityInspection $inspection, array $evaluation): void
    {
        foreach ($evaluation['plans'] as $entry) {
            \App\Domains\Production\Models\ProductionQualityInspectionPlan::firstOrCreate(
                ['quality_inspection_id' => $inspection->id, 'quality_plan_id' => $entry['plan']->id],
                ['tenant_id' => $inspection->tenant_id, 'is_mandatory' => (bool) $entry['is_mandatory']]
            );
        }

        foreach ($evaluation['results'] as $row) {
            ProductionQualityInspectionResult::create([
                'tenant_id'                 => $inspection->tenant_id,
                'quality_inspection_id'     => $inspection->id,
                'quality_plan_parameter_id' => $row['parameter']->id,
                'recorded_value_numeric'    => $row['numeric'],
                'recorded_value_pass'       => $row['pass'],
                'recorded_value_text'       => $row['text'],
                'result'                    => $row['passed'] ? 'passed' : 'failed',
            ]);
        }
    }

    /**
     * QR-18: final QC of the order's finished product, done in the WIP section. Runs every approved product plan of
     * the product (A4, all mandatory). Only the accepted quantity can then be received into a warehouse.
     */
    public function recordFinalInspection(\App\Domains\Production\Models\ProductionOrder $order, array $data, ?int $userId = null): ProductionQualityInspection
    {
        return DB::transaction(function () use ($order, $data, $userId) {
            $order = \App\Domains\Production\Models\ProductionOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $gate = app(FinalQualityGateService::class);
            $plans = $gate->plans($order);
            if ($plans->isEmpty()) {
                throw new \InvalidArgumentException('This product has no approved quality plan, so no final QC is needed.');
            }

            $acceptedQty = max(0.0, (float) ($data['accepted_qty'] ?? 0));
            $rejectedQty = max(0.0, (float) ($data['rejected_qty'] ?? 0));
            $inspectedQty = $acceptedQty + $rejectedQty;
            if ($inspectedQty <= 0) {
                throw new \InvalidArgumentException('Inspected quantity (accepted + rejected) must be greater than zero.');
            }

            $pending = (float) $gate->summary($order)['pending'];
            if ($inspectedQty > $pending + 0.0001) {
                $fmt = rtrim(rtrim(number_format($pending, 4, '.', ''), '0'), '.');
                throw new \InvalidArgumentException("Only {$fmt} unit(s) are waiting for final QC.");
            }

            $checklist = $plans->map(fn ($plan) => ['plan' => $plan, 'is_mandatory' => true])->values();
            $evaluation = $this->evaluateChecklist(
                $checklist,
                (array) ($data['parameter_values'] ?? []),
                $plans->pluck('id')->all(),
                true
            );
            if ($evaluation['mandatory_failed'] && $rejectedQty <= 0) {
                throw new \InvalidArgumentException(
                    'A mandatory check failed (' . implode(', ', $evaluation['failed_names']) . '). Reject the affected units so they go through NCR (Rework / Scrap / Waiver).'
                );
            }

            $result = ($rejectedQty > 0 || $evaluation['mandatory_failed'])
                ? ($acceptedQty > 0 ? 'partially_passed' : 'failed')
                : 'passed';

            $inspection = ProductionQualityInspection::create([
                'tenant_id' => $order->tenant_id,
                'company_id' => $order->company_id ?? company_id(),
                'branch_id' => $order->branch_id ?? branch_id(),
                'quality_plan_id' => $plans->first()->id,
                'inspection_number' => 'INSP-FQ-' . date('Ymd') . '-' . rand(1000, 9999),
                'stage' => 'final',
                'status' => 'approved',
                'result' => $result,
                'inspected_quantity' => $inspectedQty,
                'passed_qty' => $acceptedQty,
                'failed_qty' => $rejectedQty,
                'production_order_id' => $order->id,
                'production_order_operation_id' => null,
                'operator_id' => $userId ?? auth()->id(),
                'remarks' => $data['remarks'] ?? "Final QC in WIP: {$acceptedQty} accepted, {$rejectedQty} rejected.",
                'inspected_at' => now(),
                'audited_by' => $data['audited_by'] ?? $userId ?? auth()->id(),
                'audited_at' => now(),
            ]);

            $this->storeChecklistResults($inspection, $evaluation);

            if ($rejectedQty > 0) {
                $ncr = \App\Domains\Production\Models\ProductionNcr::create([
                    'tenant_id' => $order->tenant_id,
                    'ncr_number' => 'NCR-FQ-' . strtoupper(uniqid()),
                    'category' => 'process',
                    // QU-03: final QC rejects raise an NCR against the whole order, linked to this final QC record
                    'source' => \App\Domains\Production\Models\ProductionNcr::SOURCE_FINAL_QC,
                    'quantity' => $rejectedQty,
                    'quality_inspection_id' => $inspection->id,
                    'status' => 'open',
                    'disposition_type' => 'pending',
                    'production_order_id' => $order->id,
                    'operator_id' => $userId ?? auth()->id(),
                    'description' => "Final QC rejected {$rejectedQty} finished unit(s) of order {$order->order_number}." . (!empty($data['defect_reason']) ? ' Reason: ' . $data['defect_reason'] : ''),
                ]);
                app(ProductionNotificationService::class)->notifyNcrCreated($ncr);
            }

            $this->eventService->writeEvent($order->tenant_id, [
                'production_order_id' => $order->id,
                'operator_id' => $userId ?? auth()->id(),
                'event_type' => 'Final QC Inspection',
                'title' => 'Final QC Recorded in WIP',
                'description' => "Final QC: {$acceptedQty} accepted, {$rejectedQty} rejected.",
                'severity' => $result === 'passed' ? 'success' : 'warning',
                'event_source' => 'QualityInspectionService',
            ]);

            return $inspection;
        });
    }
}
