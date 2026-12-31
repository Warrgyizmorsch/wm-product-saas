<?php

namespace App\Domains\Production\Services;

use App\Domains\Production\Models\Machine;
use App\Domains\Production\Models\ProductionMachineDowntime;
use App\Domains\Production\Models\ProductionOperationTimeLog;
use App\Domains\Production\Models\ProductionOrder;
use App\Domains\Production\Models\ProductionOrderOperation;
use App\Domains\Production\Models\ProductionOrderProgressLog;
use App\Domains\Production\Models\ProductionQualityInspection;
use App\Domains\Production\Models\ProductionSchedule;
use App\Domains\Production\Models\ProductionScheduleOperation;
use App\Domains\Production\Models\ProductionWip;
use App\Domains\Production\Models\ProductionWipTransaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class MesExecutionService
{
    /**
     * Start a scheduled operation.
     *
     * Validates:
     * - Operation must be in 'ready' status.
     * - All predecessor operations (lower sequence) must be completed or skipped.
     * - Machine (if specified) must be active, in same tenant, and not currently running another operation.
     *
     * Side effects:
     * - Sets actual_start on ProductionScheduleOperation.
     * - Updates ProductionOrderOperation status to running.
     * - Transitions machine state to 'Running' and logs a production event.
     *
     * @param  int  $scheduleOpId  ID of the ProductionScheduleOperation to start.
     * @param  int|null  $machineId  Override machine (must match tenant & work center).
     * @param  int|null  $operatorId  Operator who started the operation.
     *
     * @throws InvalidArgumentException When state transition is not allowed.
     */
    public function startOperation(int $scheduleOpId, ?int $machineId, ?int $operatorId): void
    {
        DB::transaction(function () use ($scheduleOpId, $machineId, $operatorId) {
            $schedOp = ProductionScheduleOperation::with(['schedule', 'order'])
                ->lockForUpdate()
                ->findOrFail($scheduleOpId);

            $orderOp = ProductionOrderOperation::find($schedOp->production_order_operation_id);

            if ($orderOp && $orderOp->is_external) {
                throw new InvalidArgumentException("Operation {$orderOp->operation_number} is an external subcontract operation. Internal machine execution is disabled.");
            }

            // Auto-heal schedule operation status if underlying order operation is ready or has transferred WIP
            if ($schedOp->isWaiting() && $orderOp) {
                if ($orderOp->status === ProductionOrderOperation::STATUS_READY || (float) $orderOp->quantity_transferred_in > 0) {
                    $schedOp->status = ProductionScheduleOperation::STATUS_READY;
                    $schedOp->save();
                }
            }

            if (!$schedOp->canStart()) {
                throw new InvalidArgumentException(
                    "Operation cannot be started. Current status: [{$schedOp->status}]. Only 'ready' operations can be started."
                );
            }

            // UR-07: an operation that needs a sub-assembly made inside this order never starts before ALL the operations that make it are completed
            $isReworkOp = (bool) ($orderOp?->isRework());
            $opTenantId = (int) ($schedOp->tenant_id ?: $schedOp->order?->tenant_id ?: $schedOp->schedule?->order?->tenant_id);

            if ($orderOp && !$isReworkOp) {
                app(ProductionReadinessService::class)->assertSubAssembliesComplete($orderOp);
                // TT-04: the material issued for this operation must still cover the next unit to make
                app(ProductionReadinessService::class)->assertMaterialToStart($orderOp);
            }

            // Execution access rule: assigned operators + Super Admin only; unassigned ops = Super Admin only.
            if ($operatorId && $orderOp) {
                try {
                    app(OperatorAssignmentService::class)
                        ->assertCanOperate($operatorId, $orderOp, $opTenantId);
                } catch (\LogicException $e) {
                    throw new InvalidArgumentException($e->getMessage());
                }
            }

            // Validate predecessor operations are complete or have transferred WIP via overlap
            $predOrderOpIds = [];
            if ($orderOp && !$isReworkOp) {
                if ($orderOp->previous_operation_id) {
                    $predOrderOpIds[] = (int) $orderOp->previous_operation_id;
                }
                $orderOp->loadMissing('predecessorDependencies');
                foreach ($orderOp->predecessorDependencies as $predDep) {
                    $predOrderOpIds[] = (int) $predDep->id;
                }
            }

            // Single-routing or fallback sequence check if no explicit dependencies exist
            $isExplicitlyIndependentOrParallel = $orderOp && (
                $orderOp->is_parallel
                || ($orderOp->routing_operation_id && $orderOp->previous_operation_id === null)
                || ($orderOp->relationLoaded('routingOperation') && $orderOp->routingOperation?->previous_operation_id === null)
            );

            if (empty($predOrderOpIds) && !$isExplicitlyIndependentOrParallel && $orderOp && !$orderOp->isEntryOperation()) {
                // Scope fallback to preceding operation within the same product/routing chain
                $prevOrderOp = ProductionOrderOperation::where('tenant_id', $orderOp->tenant_id)
                    ->where('production_order_id', $orderOp->production_order_id)
                    ->where(function ($q) use ($orderOp) {
                        if ($orderOp->source_product_id) {
                            $q->where('source_product_id', $orderOp->source_product_id);
                        } else {
                            $q->whereNull('source_product_id');
                        }
                    })
                    ->where('sequence', '<', $orderOp->sequence)
                    ->orderBy('sequence', 'desc')
                    ->first();

                if ($prevOrderOp) {
                    $predOrderOpIds[] = (int) $prevOrderOp->id;
                }
            }

            if (!empty($predOrderOpIds)) {
                $incompletePredecessors = ProductionScheduleOperation::where('production_schedule_id', $schedOp->production_schedule_id)
                    ->whereIn('production_order_operation_id', $predOrderOpIds)
                    ->whereNotIn('status', [
                        ProductionScheduleOperation::STATUS_COMPLETED,
                        ProductionScheduleOperation::STATUS_SKIPPED,
                        ProductionScheduleOperation::STATUS_CANCELLED,
                    ])
                    ->get();

                $blockingPredecessors = $incompletePredecessors->filter(function (ProductionScheduleOperation $predOp) use ($orderOp, $schedOp): bool {
                    $predOrderOp = $predOp->orderOperation;
                    if ($predOrderOp) {
                        // If underlying order operation is completed or target quantity is produced, not blocking!
                        if (
                            $predOrderOp->status === ProductionOrderOperation::STATUS_COMPLETED ||
                            ($predOrderOp->target_produced_qty > 0 && (float) $predOrderOp->quantity_produced >= (float) $predOrderOp->target_produced_qty)
                        ) {
                            // Auto-heal schedule operation status
                            $predOp->update([
                                'status' => ProductionScheduleOperation::STATUS_COMPLETED,
                                'actual_finish' => $predOp->actual_finish ?? now(),
                            ]);
                            return false;
                        }

                        if ($predOrderOp->queue_threshold_enabled ?? $predOrderOp->overlap_enabled) {
                            $transferBatch = $predOrderOp->effectiveThresholdQty();
                            $predQcRequired = (bool) ($predOrderOp->quality_required || ($predOrderOp->routingOperation?->quality_required ?? false));
                            $passedOrClaimed = $predQcRequired
                                ? (float) ($predOrderOp->quantity_produced ?? 0)
                                : max((float) ($predOrderOp->quantity_claimed ?? 0), (float) ($predOrderOp->quantity_produced ?? 0));
                            if (
                                ($transferBatch > 0 && $passedOrClaimed >= $transferBatch)
                                || ($transferBatch <= 0 && !$predQcRequired && ($orderOp && (float) $orderOp->quantity_transferred_in > 0 || (float) $predOrderOp->quantity_transferred_out > 0))
                            ) {
                                return false;
                            }
                        }
                    }
                    return true;
                });

                if ($blockingPredecessors->isNotEmpty()) {
                    throw new InvalidArgumentException(
                        "Cannot start operation #{$schedOp->sequence}. All predecessor operations must be completed or skipped first."
                    );
                }
            }

            $blockedByQuality = false;
            if (!empty($predOrderOpIds)) {
                $blockedByQuality = ProductionScheduleOperation::where('production_schedule_id', $schedOp->production_schedule_id)
                    ->whereIn('production_order_operation_id', $predOrderOpIds)
                    ->whereIn('status', [
                        ProductionScheduleOperation::STATUS_COMPLETED,
                        ProductionScheduleOperation::STATUS_QC_PENDING,
                    ])
                    ->get()
                    ->contains(function (ProductionScheduleOperation $predecessor): bool {
                        $predOrderOp = $predecessor->orderOperation;
                        if (!$predOrderOp instanceof ProductionOrderOperation) {
                            return false;
                        }
                        if (($predOrderOp->queue_threshold_enabled ?? $predOrderOp->overlap_enabled) && (float) $predOrderOp->quantity_produced > 0) {
                            $transferBatch = $predOrderOp->effectiveThresholdQty();
                            if ($transferBatch <= 0 || (float) $predOrderOp->quantity_produced >= $transferBatch) {
                                return false;
                            }
                        }

                        return $this->qualityGateIsPendingOrFailed($predOrderOp);
                    });
            }

            if ($blockedByQuality) {
                throw new InvalidArgumentException('Cannot start next operation until predecessor quality gates have passed.');
            }

            // Validate machine if provided
            $resolvedMachineId = $machineId ?? $schedOp->machine_id;

            // RT-06 / RT-07: an operation has ONE resource — a machine OR a manual batch. A manual-batch operation runs on its batch:
            // no machine is assigned at start, the batch must be active, and one batch (crew) runs one operation at a time.
            if (!$schedOp->machine_id && $schedOp->section_manual_production_id) {
                if ($machineId) {
                    throw new InvalidArgumentException("Operation #{$schedOp->sequence} runs on a manual batch; a machine cannot be assigned to it.");
                }

                $batch = \App\Domains\Production\Models\SectionManualProduction::withoutGlobalScopes()
                    ->where('tenant_id', $opTenantId)
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->find($schedOp->section_manual_production_id);
                if (!$batch || !$batch->active) {
                    throw new InvalidArgumentException('The manual batch of this operation is inactive. Cannot start the operation.');
                }

                $batchBusy = ProductionScheduleOperation::withoutGlobalScopes()
                    ->where('tenant_id', $opTenantId)
                    ->where('section_manual_production_id', $batch->id)
                    ->whereNull('machine_id')
                    ->where('status', ProductionScheduleOperation::STATUS_RUNNING)
                    ->where('id', '!=', $scheduleOpId)
                    ->exists();
                if ($batchBusy) {
                    throw new InvalidArgumentException("Manual batch [{$batch->batch_name}] is already running another operation. Cannot start a second operation on the same batch simultaneously.");
                }
            }

            if ($resolvedMachineId) {
                // Lock machine row to prevent concurrent assignment
                Machine::withoutGlobalScopes()
                    ->where('tenant_id', $opTenantId)
                    ->lockForUpdate()
                    ->findOrFail($resolvedMachineId);

                $this->validateMachineForExecution($resolvedMachineId, $opTenantId);

                // Check machine is not double-booked (another running op on same machine)
                $conflict = ProductionScheduleOperation::withoutGlobalScopes()
                    ->where('tenant_id', $opTenantId)
                    ->where('machine_id', $resolvedMachineId)
                    ->where('status', ProductionScheduleOperation::STATUS_RUNNING)
                    ->where('id', '!=', $scheduleOpId)
                    ->exists();

                if ($conflict) {
                    throw new InvalidArgumentException(
                        'Machine is already running another operation. Cannot start a second operation on the same machine simultaneously.'
                    );
                }
            }

            $now = now();
            $activeShift = app(OperationShiftContextService::class)->resolveActiveShift($schedOp, $now);

            // Update schedule operation
            $schedOp->update([
                'status'                      => ProductionScheduleOperation::STATUS_RUNNING,
                'actual_start'                => $now,
                'machine_id'                  => $resolvedMachineId ?? $schedOp->machine_id,
                'actual_machine_id'           => $resolvedMachineId ?? $schedOp->machine_id,
                'active_shift_id'             => $activeShift?->id,
                'shift_warning_snoozed_until' => null,
                'auto_pause_at'               => null,
                'is_overtime'                 => false,
                'overtime_started_at'         => null,
                'exact_close_warned_at'       => null,
            ]);

            // Sync the underlying ProductionOrderOperation
            $orderOp = ProductionOrderOperation::find($schedOp->production_order_operation_id);
            if ($orderOp) {
                $orderOp->status = ProductionOrderOperation::STATUS_RUNNING;
                $orderOp->actual_start_time = $orderOp->actual_start_time ?? $now;
                $orderOp->executed_by = $operatorId ?? $orderOp->executed_by;
                $orderOp->machine_used_id = $resolvedMachineId ?? $orderOp->machine_id;
                $orderOp->save();
            }

            // Sync with WIP tracking (skip for unscheduled rework ops so they never overwrite WIP's current stage)
            $wip = \App\Domains\Production\Models\ProductionWip::where('production_order_id', $schedOp->production_order_id)->first();
            if ($wip && !$isReworkOp) {
                app(ProductionWipService::class)->startWipOperation($wip->id, $schedOp->id, $operatorId);
            }

            // Auto-create 1 WIP batch and planned WIP serials for this operation on start (no manual creation)
            $orderForTracking = $schedOp->order;
            if ($orderOp && $orderForTracking && !$isReworkOp) {
                $mode = (string) ($orderForTracking->production_mode ?? 'standard');
                $autoBatch = null;
                if (in_array($mode, ['batch', 'batch_and_serial'], true)) {
                    $autoBatch = app(BatchProductionService::class)->resolveBatchForProgress($orderForTracking, $orderOp, null, 0.0);
                    if ($autoBatch && $autoBatch->status === \App\Domains\Production\Models\ProductionBatch::STATUS_IN_PROGRESS && (float) $autoBatch->actual_quantity <= 0) {
                        $autoBatch->update(['status' => \App\Domains\Production\Models\ProductionBatch::STATUS_PLANNED]);
                    }
                }
                if (in_array($mode, ['serial', 'batch_and_serial'], true)) {
                    app(SerialNumberService::class)->ensurePlannedSerialsForOperation($orderForTracking, $orderOp, $autoBatch);
                }
            }

            if ($orderOp) {
                app(OperationTimeLogService::class)->recordEvent($orderOp, ProductionOperationTimeLog::EVENT_STARTED, [
                    'schedule_operation' => $schedOp,
                    'production_wip_id'  => $wip?->id,
                    'machine_id'         => $resolvedMachineId,
                    'operator_id'        => $operatorId,
                    'shift_id'           => $schedOp->active_shift_id,
                    'source_category'    => ProductionOperationTimeLog::SOURCE_USER_ACTION,
                    'occurred_at'        => $now,
                    'logged_at'          => $now,
                    'is_overtime'        => false,
                    'created_by'         => $operatorId ?? auth()->id(),
                ]);
            }

            // Transition ProductionSchedule to in_progress if needed
            $schedule = $schedOp->schedule;
            if ($schedule && in_array($schedule->status, [ProductionSchedule::STATUS_SCHEDULED, ProductionSchedule::STATUS_RELEASED])) {
                $schedule->update([
                    'status' => ProductionSchedule::STATUS_IN_PROGRESS,
                ]);
            }

            // Transition parent order to in_progress if needed
            $order = $schedOp->order;
            if ($order && $order->isReleased()) {
                $order->status = ProductionOrder::STATUS_IN_PROGRESS;
                $order->actual_start_date = now();
                $order->save();
            }

            // Transition machine state if machine is used (closing any open operation-scoped pause on this machine)
            $resolvedMachineId = $machineId ?? $schedOp->machine_id;
            if ($resolvedMachineId) {
                $tenantIdForMachine = $opTenantId;
                $openPauseDowntimes = ProductionMachineDowntime::where('tenant_id', $tenantIdForMachine)
                    ->where('machine_id', $resolvedMachineId)
                    ->where('status', ProductionMachineDowntime::STATUS_OPEN)
                    ->operationPauses()
                    ->get();

                foreach ($openPauseDowntimes as $openPause) {
                    app(DowntimeService::class)->endDowntime(
                        $tenantIdForMachine,
                        $openPause->id,
                        $operatorId,
                        'Another operation started on machine',
                        'Running'
                    );
                }

                if ($openPauseDowntimes->isEmpty()) {
                    app(MachineStateService::class)->transitionState(
                        $tenantIdForMachine,
                        $resolvedMachineId,
                        'Running',
                        'Production Started',
                        $operatorId
                    );
                }
            }

            app(ProductionEventService::class)->writeEvent($opTenantId, [
                'production_order_id' => $schedOp->production_order_id,
                'production_order_operation_id' => $schedOp->production_order_operation_id,
                'machine_id' => $resolvedMachineId,
                'operator_id' => $operatorId,
                'event_type' => 'Operation Started',
                'title' => 'Operation Started',
                'description' => "Operation {$schedOp->orderOperation->name} has started on the shop floor.",
                'severity' => 'info',
                'event_source' => 'MesExecutionService',
                'triggered_by' => $operatorId,
            ]);

            // QD-02: a QC operation gets its open inspection record (with its plans) when it starts
            if ($schedOp->orderOperation instanceof ProductionOrderOperation) {
                app(QualityInspectionService::class)->openOperationInspection($schedOp->orderOperation, $operatorId);
            }
        });
    }

    /**
     * Pause a running operation.
     *
     * Intelligently transitions the assigned machine to a contextual 'waiting' state
     * based on pause remarks (e.g., 'material' → Waiting Material, 'breakdown' → Breakdown).
     *
     * @param  int  $scheduleOpId  ID of the running ProductionScheduleOperation.
     * @param  string|null  $remarks  Optional reason for pause (used to determine machine state).
     *
     * @throws InvalidArgumentException When operation is not in 'running' status.
     */
    public function pauseOperation(
        int $scheduleOpId,
        ?string $remarks = null,
        ?int $operatorId = null,
        string $sourceCategory = ProductionOperationTimeLog::SOURCE_USER_ACTION,
        ?string $eventType = null,
        ?Carbon $occurredAt = null
    ): void {
        DB::transaction(function () use ($scheduleOpId, $remarks, $operatorId, $sourceCategory, $eventType, $occurredAt) {
            $schedOp = ProductionScheduleOperation::withoutGlobalScopes()
                ->with(['schedule.order'])
                ->lockForUpdate()
                ->findOrFail($scheduleOpId);

            if (!$schedOp->isRunning()) {
                throw new InvalidArgumentException(
                    "Only running operations can be paused. Current status: [{$schedOp->status}]."
                );
            }

            $pauseAt = $occurredAt ?? now();
            $resolvedEventType = $eventType ?? ($sourceCategory === ProductionOperationTimeLog::SOURCE_SYSTEM_AUTO
                ? ProductionOperationTimeLog::EVENT_AUTO_PAUSED
                : ProductionOperationTimeLog::EVENT_PAUSED);

            $schedOp->update([
                'status'                      => ProductionScheduleOperation::STATUS_PAUSED,
                'last_paused_at'              => $pauseAt,
                'auto_pause_at'               => null,
                'shift_warning_snoozed_until' => null,
            ]);

            // Sync ProductionOrderOperation
            $orderOp = ProductionOrderOperation::withoutGlobalScopes()->find($schedOp->production_order_operation_id);
            if ($orderOp) {
                $orderOp->status = ProductionOrderOperation::STATUS_PAUSED;
                $orderOp->save();
            }

            $tenantId = (int) ($schedOp->tenant_id ?: $schedOp->schedule?->order?->tenant_id);
            $machineId = $schedOp->machine_id;
            $userId = $operatorId ?? auth()->id() ?? null;
            if ($machineId) {
                $hasBlockingDowntime = ProductionMachineDowntime::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('machine_id', $machineId)
                    ->where('status', ProductionMachineDowntime::STATUS_OPEN)
                    ->blockingMachine()
                    ->exists();

                if (!$hasBlockingDowntime) {
                    $reason = $remarks ?? 'Operation Paused';
                    $category = 'Operator Pause';
                    if (str_contains(strtolower($reason), 'material')) {
                        $category = 'Material Shortage';
                    } elseif (str_contains(strtolower($reason), 'breakdown') || str_contains(strtolower($reason), 'failure')) {
                        $category = 'Breakdown';
                    } elseif (str_contains(strtolower($reason), 'shortage')) {
                        $category = 'Operator Shortage';
                    }

                    // startDowntime will automatically transition machine state and write events
                    app(DowntimeService::class)->startDowntime(
                        $tenantId,
                        $machineId,
                        $category,
                        $reason,
                        $userId,
                        [
                            'production_order_id' => $schedOp->production_order_id,
                            'production_order_operation_id' => $schedOp->production_order_operation_id,
                            'start_time' => $pauseAt,
                            'remarks' => $remarks,
                        ]
                    );
                }
            }

            if ($orderOp) {
                app(OperationTimeLogService::class)->recordEvent($orderOp, $resolvedEventType, [
                    'schedule_operation' => $schedOp,
                    'machine_id'         => $machineId,
                    'operator_id'        => $userId,
                    'shift_id'           => $schedOp->active_shift_id,
                    'source_category'    => $sourceCategory,
                    'occurred_at'        => $pauseAt,
                    'logged_at'          => now(),
                    'remarks'            => $remarks,
                    'is_overtime'        => (bool) $schedOp->is_overtime,
                    'created_by'         => $userId,
                ]);
            }

            $isAuto = $resolvedEventType === ProductionOperationTimeLog::EVENT_AUTO_PAUSED;
            app(ProductionEventService::class)->writeEvent($tenantId, [
                'production_order_id' => $schedOp->production_order_id,
                'production_order_operation_id' => $schedOp->production_order_operation_id,
                'machine_id' => $machineId,
                'operator_id' => $userId,
                'event_type' => $isAuto ? 'Operation Auto-Paused' : 'Operation Paused',
                'title' => $isAuto ? 'Operation Auto-Paused' : 'Operation Paused',
                'description' => ($isAuto ? 'Operation auto-paused. ' : 'Operation paused. ') . "Reason: {$remarks}",
                'severity' => 'warning',
                'event_source' => $isAuto ? 'OperationTimeLogService' : 'MesExecutionService',
                'triggered_by' => $userId,
            ]);
        });
    }

    /**
     * Resume a paused operation.
     *
     * Restores the operation to 'running' status and transitions
     * the assigned machine back to 'Running' state.
     *
     * @param  int  $scheduleOpId  ID of the paused ProductionScheduleOperation.
     * @param  int|null  $operatorId  Operator who resumed the operation.
     *
     * @throws InvalidArgumentException When operation is not in 'paused' status.
     */
    public function resumeOperation(int $scheduleOpId, ?int $operatorId = null): void
    {
        DB::transaction(function () use ($scheduleOpId, $operatorId) {
            $schedOp = ProductionScheduleOperation::lockForUpdate()->findOrFail($scheduleOpId);

            if (!$schedOp->isPaused()) {
                throw new InvalidArgumentException(
                    "Only paused operations can be resumed. Current status: [{$schedOp->status}]."
                );
            }

            // TT-04: resuming is starting work again — the material issued for the operation must still cover the next unit
            if ($resumeOrderOp = ProductionOrderOperation::find($schedOp->production_order_operation_id)) {
                if (!$resumeOrderOp->isRework()) {
                    app(ProductionReadinessService::class)->assertMaterialToStart($resumeOrderOp);
                }
                if ($operatorId) {
                    try {
                        app(OperatorAssignmentService::class)->assertCanOperate($operatorId, $resumeOrderOp, (int) ($schedOp->tenant_id ?: $schedOp->order?->tenant_id ?: $schedOp->schedule?->order?->tenant_id));
                    } catch (\LogicException $e) {
                        throw new InvalidArgumentException($e->getMessage());
                    }
                }
            }

            $tenantId = (int) ($schedOp->tenant_id ?: $schedOp->order?->tenant_id ?: $schedOp->schedule?->order?->tenant_id);
            $machineId = $schedOp->machine_id;
            if (!$machineId && $schedOp->section_manual_production_id) {
                $batchBusy = ProductionScheduleOperation::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('section_manual_production_id', $schedOp->section_manual_production_id)
                    ->whereNull('machine_id')
                    ->where('status', ProductionScheduleOperation::STATUS_RUNNING)
                    ->where('id', '!=', $scheduleOpId)
                    ->exists();
                if ($batchBusy) {
                    throw new InvalidArgumentException('Manual batch is already running another operation. Cannot resume simultaneously.');
                }
            }

            if ($machineId) {
                Machine::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->lockForUpdate()
                    ->findOrFail($machineId);

                $this->validateMachineForExecution($machineId, $tenantId);

                $conflict = ProductionScheduleOperation::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('machine_id', $machineId)
                    ->where('status', ProductionScheduleOperation::STATUS_RUNNING)
                    ->where('id', '!=', $scheduleOpId)
                    ->exists();

                if ($conflict) {
                    throw new InvalidArgumentException(
                        'Machine is already running another operation. Cannot resume simultaneously.'
                    );
                }
            }

            $now = now();
            $pausedSeconds = 0;
            if ($schedOp->last_paused_at) {
                $pausedSeconds = max(0, $now->timestamp - $schedOp->last_paused_at->timestamp);
            }

            $shiftContextService = app(OperationShiftContextService::class);
            $currentShift = $shiftContextService->resolveActiveShift($schedOp, $now);
            $shiftUpdates = [
                'auto_pause_at'               => null,
                'shift_warning_snoozed_until' => null,
            ];
            if ($currentShift) {
                $shiftChanged = (int) ($schedOp->active_shift_id ?? 0) !== (int) $currentShift->id;
                $ctx = $shiftContextService->getShiftContext($schedOp, 15, $now);
                if ($shiftChanged || $ctx['is_in_shift']) {
                    $shiftUpdates['active_shift_id'] = $currentShift->id;
                    $shiftUpdates['is_overtime'] = false;
                    $shiftUpdates['overtime_started_at'] = null;
                    $shiftUpdates['exact_close_warned_at'] = null;
                } elseif (!$schedOp->active_shift_id) {
                    $shiftUpdates['active_shift_id'] = $currentShift->id;
                }
            }

            $schedOp->update(array_merge([
                'status' => ProductionScheduleOperation::STATUS_RUNNING,
                'accumulated_paused_seconds' => ($schedOp->accumulated_paused_seconds ?? 0) + $pausedSeconds,
                'last_paused_at' => null,
            ], $shiftUpdates));

            $orderOp = ProductionOrderOperation::find($schedOp->production_order_operation_id);
            if ($orderOp) {
                $orderOp->status = ProductionOrderOperation::STATUS_RUNNING;
                $orderOp->save();
            }

            $userId = $operatorId ?? auth()->id() ?? null;
            if ($orderOp) {
                app(OperationTimeLogService::class)->recordEvent($orderOp, ProductionOperationTimeLog::EVENT_RESUMED, [
                    'schedule_operation' => $schedOp,
                    'machine_id'         => $machineId,
                    'operator_id'        => $userId,
                    'shift_id'           => $schedOp->active_shift_id,
                    'source_category'    => ProductionOperationTimeLog::SOURCE_USER_ACTION,
                    'occurred_at'        => $now,
                    'logged_at'          => $now,
                    'duration_seconds'   => $pausedSeconds,
                    'is_overtime'        => (bool) $schedOp->is_overtime,
                    'created_by'         => $userId,
                ]);
            }
            if ($machineId) {
                // Find and close open downtime for this op (and any superseded operation-pause on this machine)
                $activeDowntime = ProductionMachineDowntime::where('tenant_id', $tenantId)
                    ->where('machine_id', $machineId)
                    ->where('production_order_operation_id', $schedOp->production_order_operation_id)
                    ->where('status', ProductionMachineDowntime::STATUS_OPEN)
                    ->first();

                $otherPauseDowntimes = ProductionMachineDowntime::where('tenant_id', $tenantId)
                    ->where('machine_id', $machineId)
                    ->where('status', ProductionMachineDowntime::STATUS_OPEN)
                    ->operationPauses()
                    ->when($activeDowntime, fn ($q) => $q->where('id', '!=', $activeDowntime->id))
                    ->get();

                foreach ($otherPauseDowntimes as $otherPause) {
                    app(DowntimeService::class)->endDowntime(
                        $tenantId,
                        $otherPause->id,
                        $userId,
                        'Superseded by operation resume',
                        'Running'
                    );
                }

                if ($activeDowntime) {
                    app(DowntimeService::class)->endDowntime(
                        $tenantId,
                        $activeDowntime->id,
                        $userId,
                        'Operation Resumed',
                        'Running'
                    );
                } elseif ($otherPauseDowntimes->isEmpty()) {
                    app(MachineStateService::class)->transitionState(
                        $tenantId,
                        $machineId,
                        'Running',
                        'Operation Resumed',
                        $userId
                    );
                }
            }

            app(ProductionEventService::class)->writeEvent($tenantId, [
                'production_order_id' => $schedOp->production_order_id,
                'production_order_operation_id' => $schedOp->production_order_operation_id,
                'machine_id' => $machineId,
                'operator_id' => $userId,
                'event_type' => 'Operation Resumed',
                'title' => 'Operation Resumed',
                'description' => 'Operation has been resumed.',
                'severity' => 'info',
                'event_source' => 'MesExecutionService',
                'triggered_by' => $userId,
            ]);
        });
    }

    /**
     * Complete an operation, log progress, and advance the routing sequence.
     *
     * Side effects:
     * - Populates actual_finish on ProductionScheduleOperation.
     * - Creates ProductionOrderProgressLog entry with qty_good, qty_scrap, qty_rework.
     * - Marks the next sequential operation as 'ready' (if exists and not yet ready).
     * - Auto-completes the ProductionSchedule if this was the last operation.
     * - Auto-completes the ProductionOrder if all operations are done.
     *
     * @param  int  $scheduleOpId  ID of the running/paused operation to complete.
     * @param  array  $data  Completion data: qty_good, qty_scrap, qty_rework, remarks.
     * @param  int|null  $operatorId  Operator who completed the operation.
     *
     * @throws InvalidArgumentException When operation is not in 'running' or 'paused' status.
     */
    public function completeOperation(int $scheduleOpId, array $data, ?int $operatorId): bool
    {
        return DB::transaction(function () use ($scheduleOpId, $data, $operatorId): bool {
            $schedOp = ProductionScheduleOperation::with(['schedule.order.tenant', 'order'])
                ->lockForUpdate()
                ->findOrFail($scheduleOpId);

            // N-10 / SC-02: outsourced work is never "completed" here — it is received (SubcontractReceiptService), which
            // checks the slip at the vendor, the approved PO and creates the system GRN
            if ((bool) ($schedOp->orderOperation?->is_external ?? false)) {
                throw new InvalidArgumentException('This is an outsourced operation: record the vendor\'s work with "Record subcontract receipt" (shop floor) or on the dispatch slip (Subcontracting menu).');
            }
            if (!$schedOp->isRunning() && !$schedOp->isPaused()) {
                throw new InvalidArgumentException(
                    "Only running or paused operations can be completed. Current status: [{$schedOp->status}]."
                );
            }

            $now = now();
            $wasPaused = $schedOp->isPaused();

            // Sync ProductionOrderOperation
            $orderOp = ProductionOrderOperation::lockForUpdate()->find($schedOp->production_order_operation_id);
            $isTargetReached = false;
            $activeShiftId = app(OperationShiftContextService::class)->resolveActiveShift($schedOp, $now)?->id
                ?? $schedOp->active_shift_id;

            $opOrder = $schedOp->order ?? $schedOp->schedule?->order;
            $opTenantId = (int) ($schedOp->tenant_id ?: $opOrder?->tenant_id);
            $isReworkOp = (bool) ($orderOp?->isRework());

            if ($orderOp) {
                if ($operatorId) {
                    try {
                        app(OperatorAssignmentService::class)->assertCanOperate($operatorId, $orderOp, $opTenantId);
                    } catch (\LogicException $e) {
                        throw new InvalidArgumentException($e->getMessage());
                    }
                }
                // UR-07: no completing while the operations that make its sub-assembly are still open (the transaction rolls back)
                if (!$isReworkOp) {
                    app(ProductionReadinessService::class)->assertSubAssembliesComplete($orderOp);
                }

                $produced = (float) ($data['quantity_produced'] ?? 0);
                $rejected = (float) ($data['quantity_rejected'] ?? 0);
                $scrapped = (float) ($data['quantity_scrapped'] ?? 0);
                $setupMinutes = (float) ($data['setup_minutes'] ?? 0);
                $runMinutes = (float) ($data['run_minutes'] ?? 0);

                if ($runMinutes === 0.0 && $schedOp->actual_start) {
                    // While paused, active run time ends at last_paused_at so open pause is never double-subtracted
                    $calcEnd = ($wasPaused && $schedOp->last_paused_at) ? $schedOp->last_paused_at : $now;
                    $pausedSec = (int) ($schedOp->accumulated_paused_seconds ?? 0);
                    $diffSeconds = max(0, $calcEnd->timestamp - $schedOp->actual_start->timestamp - $pausedSec);
                    $totalElapsedMinutes = max(0.0, round($diffSeconds / 60, 2));

                    // Subtract previously logged minutes to get the increment
                    $previouslyLogged = \App\Domains\Production\Models\ProductionOrderProgressLog::where('operation_id', $orderOp->id)
                        ->sum('run_minutes_logged');
                    $runMinutes = max(0.0, $totalElapsedMinutes - $previouslyLogged);
                }

                if ($produced < 0 || $rejected < 0 || $scrapped < 0) {
                    throw new InvalidArgumentException('Quantities cannot be negative.');
                }

                $batchId = !empty($data['production_batch_id']) ? (int) $data['production_batch_id'] : (!empty($data['batch_id']) ? (int) $data['batch_id'] : null);
                $pendingQc = $this->getPendingQcQuantity($orderOp->id, $batchId);

                // Overproduction Limit Check
                // Scrapped quantities represent discarded material and should not count toward the overproduction limit.
                $plannedQty = $orderOp->effectiveTargetQuantity();
                $totalProcessedSoFar = (float) $orderOp->quantity_produced + $pendingQc;
                $currentProcessed = $produced;
                $totalProcessed = $totalProcessedSoFar + $currentProcessed;

                $tenant = $opOrder?->tenant ?? $schedOp->schedule?->order?->tenant;
                $limitPercent = $isReworkOp ? 0.0 : (float) ($tenant->settings['overproduction_limit_percentage'] ?? 20.0);
                $maxAllowed = $plannedQty * (1 + $limitPercent / 100);

                if ($totalProcessed > ($maxAllowed + 0.0001)) {
                    throw new InvalidArgumentException(
                        $isReworkOp
                            ? "Rework quantity exceeds target rework units (Max allowed: {$maxAllowed} units)."
                            : "Quantity exceeds the allowed overproduction limit of {$limitPercent}% (Max allowed: {$maxAllowed} units)."
                    );
                }

                // Block output logging on flexible continuous serial-tracked operations until sizing is defined
                if (!$isReworkOp && $opOrder && in_array((string) ($opOrder->production_mode ?? 'standard'), ['serial', 'batch_and_serial'], true)) {
                    $sizingProduct = \App\Domains\Inventory\Models\Product::withoutGlobalScopes()->find($orderOp->source_product_id ?? $opOrder->product_id);
                    if ($sizingProduct && $sizingProduct->serial_sizing_mode === 'flexible') {
                        $hasSerials = \App\Domains\Production\Models\ProductionSerialNumber::withoutGlobalScopes()
                            ->where('tenant_id', $opOrder->tenant_id)
                            ->where('production_order_id', $opOrder->id)
                            ->where('current_operation_id', $orderOp->id)
                            ->exists();
                        if (!$hasSerials) {
                            throw new InvalidArgumentException('Define the flexible serial size breakdown in the Serial Numbers tab before logging output.');
                        }
                    }
                }

                // Prevent processing beyond available transferred input WIP (skipped for rework ops whose units are already isolated)
                if (!$isReworkOp) {
                    $isFirstOp = $orderOp->isEntryOperation();

                    $availableWip = app(ProductionWipService::class)->getAvailableInputWip($orderOp, $batchId);
                    $newConsumed = $isFirstOp ? (float) ($produced + $rejected) : (float) ($produced + $rejected + $scrapped);

                    if ($newConsumed > ($availableWip + 0.0001)) {
                        throw new InvalidArgumentException("Cannot process {$newConsumed} units: Exceeds available transferred input WIP of {$availableWip} units.");
                    }
                }

                $isQcRequired = !$isReworkOp && (bool) ($orderOp->quality_required || ($orderOp->routingOperation?->quality_required ?? false));

                // QU-05: rejected units come only from a failed QC record and are decided on its NCR; output scrap of faulty
                // units is decided there too (material scrap goes through the MES material box) — a log carries good output only
                if ($rejected > 0 || $scrapped > 0) {
                    throw new InvalidArgumentException('Log good output only: rejected units come from a failed QC and are reworked or scrapped on their NCR.');
                }

                // PX-09: output may not exceed what the material issued to the order covers (manager override is logged)
                if (!$isReworkOp) {
                    app(ProductionReadinessService::class)->assertWithinReadyQty(
                        $orderOp,
                        (float) ($produced + $rejected + $scrapped),
                        $operatorId ? \App\Models\User::find($operatorId) : auth()->user()
                    );
                }

                // Determine if required target GOOD quantity has been reached
                $targetQty = $orderOp->effectiveTargetQuantity();
                $newGoodTotalOutput = (float) $orderOp->quantity_produced + ($isQcRequired ? 0.0 : $produced);
                $isTargetReached = ($targetQty <= 0) || ($newGoodTotalOutput >= ($targetQty - 0.0001)) || !empty($data['force_complete']);

                // Create progress log
                $progressLog = ProductionOrderProgressLog::create([
                    'tenant_id' => $schedOp->order->tenant_id,
                    'company_id' => $schedOp->order->company_id,
                    'branch_id' => $schedOp->order->branch_id,
                    'production_order_id' => $schedOp->production_order_id,
                    'production_batch_id' => $batchId,
                    'operation_id' => $orderOp->id,
                    'quantity_produced' => $produced,
                    'quantity_rejected' => $rejected,
                    'quantity_scrapped' => $scrapped,
                    'setup_minutes_logged' => $setupMinutes,
                    'run_minutes_logged' => $runMinutes,
                    'recorded_by' => $operatorId,
                    'recorded_at' => $now,
                    'machine_id' => $schedOp->machine_id,
                    'start_time' => $schedOp->actual_start,
                    'stop_time' => $now,
                    'remarks' => $data['remarks'] ?? null,
                ]);

                // Wire consumption_overrides & output_splits cleanly on completeOperation() too (Gap 4)
                if ($produced > 0 && $schedOp->order && !$isReworkOp) {
                    $splits = (array) ($data['output_splits'] ?? []);
                    if (!empty($splits)) {
                        if (($schedOp->order->production_mode ?? 'standard') === 'standard') {
                            throw new InvalidArgumentException('Batch splitting is disabled on standard-mode production orders.');
                        }
                        $splitSum = array_sum(array_map(fn ($sp) => max(0.0, (float) ($sp['quantity'] ?? 0)), $splits));
                        if ($splitSum > ($produced + 0.0001)) {
                            throw new InvalidArgumentException("Total split batch quantity ({$splitSum}) cannot exceed logged output ({$produced}).");
                        }
                    }
                    $resolvedBatch = $batchId
                        ? \App\Domains\Production\Models\ProductionBatch::find($batchId)
                        : app(BatchProductionService::class)->resolveBatchForProgress($schedOp->order, $orderOp, null, $produced);
                    if ($resolvedBatch) {
                        if (!$progressLog->production_batch_id) {
                            $progressLog->update(['production_batch_id' => $resolvedBatch->id]);
                        }
                        $batchId = $resolvedBatch->id;
                        $execSvc = app(ProductionExecutionService::class);
                        $execSvc->recordOperationMaterialConsumptions(
                            $schedOp->order,
                            $orderOp,
                            $progressLog,
                            $resolvedBatch,
                            $produced,
                            (array) ($data['consumption_overrides'] ?? [])
                        );
                        app(SerialNumberService::class)->advanceSerialStatusesForOutput(
                            $schedOp->order,
                            $orderOp,
                            $resolvedBatch,
                            $produced,
                            $scrapped,
                            $rejected
                        );
                        app(BatchProductionService::class)->syncBatchProgressFromLogs($resolvedBatch, (int) $orderOp->id);
                    }
                }

                // QF-02: units still waiting for QC (this log's output included) keep the operation open too
                $waitingForQc = $isQcRequired ? $this->getPendingQcQuantity($orderOp->id) : 0.0;
                if ($isTargetReached && $isQcRequired && $waitingForQc > 0.0001 && !empty($data['force_complete'])) {
                    $waitingLabel = rtrim(rtrim(number_format($waitingForQc, 4, '.', ''), '0'), '.');
                    throw new InvalidArgumentException("{$waitingLabel} unit(s) of this operation are waiting for QC. Inspect them before completing the operation.");
                }
                if ($isTargetReached && $isQcRequired && ($waitingForQc > 0.0001 || $this->qualityGateIsPendingOrFailed($orderOp))) {
                    if (!empty($data['force_complete'])) {
                        throw new InvalidArgumentException(
                            app(OrderOperationQualityService::class)->isSubAssemblyQc($orderOp)
                                ? 'This operation makes a semi used later in this order. Perform its quality check before completing it.'
                                : 'This operation requires an approved passed quality inspection before completion.'
                        );
                    }
                    $isTargetReached = false;
                }

                $isQcPendingRelease = false;
                if (!$isTargetReached && $isQcRequired && $waitingForQc > 0.0001) {
                    $producedIncludingQc = (float) $orderOp->quantity_produced + $waitingForQc;
                    if ($targetQty <= 0 || $producedIncludingQc >= ($targetQty - 0.0001)) {
                        $isQcPendingRelease = true;
                    }
                }

                $pausedSeconds = 0;
                if (($isTargetReached || $isQcPendingRelease) && $wasPaused && $schedOp->last_paused_at) {
                    $pausedSeconds = max(0, $now->timestamp - $schedOp->last_paused_at->timestamp);
                }

                // Update order operation & parent production order metrics
                if ($isTargetReached) {
                    $orderOp->status = ProductionOrderOperation::STATUS_COMPLETED;
                    $orderOp->actual_end_time = $now;
                } elseif ($isQcPendingRelease) {
                    // Production is done and waiting on QC: enter qc_pending to free the machine for other jobs
                    $orderOp->status = ProductionOrderOperation::STATUS_QC_PENDING;
                } else {
                    $orderOp->status = $wasPaused
                        ? ProductionOrderOperation::STATUS_PAUSED
                        : ProductionOrderOperation::STATUS_RUNNING;
                }
                $orderOp->setup_time_actual += $setupMinutes;
                $orderOp->processing_time_actual += $runMinutes;
                if (!$isQcRequired) {
                    $orderOp->quantity_produced += $produced;
                    $orderOp->quantity_rejected += $rejected;
                }
                $orderOp->executed_by = $operatorId ?? $orderOp->executed_by;
                $orderOp->quantity_scrapped += $scrapped;
                $orderOp->save();

                $order = $opOrder;
                if ($order && !$isReworkOp) {
                    $isFinalFgOp = (!$orderOp->is_intermediate && ($orderOp->source_product_id === null || (int) $orderOp->source_product_id === (int) $order->product_id))
                        && !ProductionOrderOperation::where('tenant_id', $orderOp->tenant_id)
                            ->where('production_order_id', $orderOp->production_order_id)
                            ->where(function ($q) use ($order) {
                                $q->whereNull('source_product_id')
                                  ->orWhere('source_product_id', $order->product_id);
                            })
                            ->where('is_intermediate', false)
                            ->where('sequence', '>', $orderOp->sequence)
                            ->exists();

                    // PX-18: the order's produced quantity is the cumulative good output of the final FG operation
                    // (partial logs included), not just the last "complete" quantity.
                    if ($isFinalFgOp) {
                        $order->quantity_produced = max(
                            (float) $order->quantity_produced,
                            (float) $orderOp->quantity_produced + ($isQcRequired ? $produced : 0.0)
                        );
                    }
                    $order->quantity_rejected += $rejected;
                    $order->quantity_scrapped += $scrapped;
                    $order->save();
                }

                // QU-05: a log carries good output only (guard above) — rejected / scrapped units are decided on their NCR

                // Update schedule operation status without double-counting pauses or leaking actual_finish
                if ($isTargetReached) {
                    $schedOp->update([
                        'status'                      => ProductionScheduleOperation::STATUS_COMPLETED,
                        'actual_finish'               => $now,
                        'accumulated_paused_seconds'  => ($schedOp->accumulated_paused_seconds ?? 0) + $pausedSeconds,
                        'last_paused_at'              => null,
                        'auto_pause_at'               => null,
                        'shift_warning_snoozed_until' => null,
                        'active_shift_id'             => $activeShiftId,
                    ]);
                } elseif ($isQcPendingRelease) {
                    $schedOp->update([
                        'status'                      => ProductionScheduleOperation::STATUS_QC_PENDING,
                        'actual_finish'               => $now,
                        'accumulated_paused_seconds'  => ($schedOp->accumulated_paused_seconds ?? 0) + $pausedSeconds,
                        'last_paused_at'              => null,
                        'auto_pause_at'               => null,
                        'shift_warning_snoozed_until' => null,
                        'active_shift_id'             => $activeShiftId,
                    ]);
                    app(QualityInspectionService::class)->openOperationInspection($orderOp->fresh(), $operatorId);
                } else {
                    $schedOp->update([
                        'status'          => $wasPaused ? ProductionScheduleOperation::STATUS_PAUSED : ProductionScheduleOperation::STATUS_RUNNING,
                        'actual_finish'   => null,
                        'active_shift_id' => $activeShiftId,
                    ]);
                }

                // Sync WIP tracking on operation progress (rework ops route through ReworkService using live resource snapshot rates)
                $wip = null;
                if ($isReworkOp) {
                    $noMaterial = !empty($data['rework_no_material']);
                    $matRows = [];
                    if (!$noMaterial) {
                        foreach ((array) ($data['rework_consumed_materials'] ?? []) as $row) {
                            $pid = !empty($row['product_id']) ? (int) $row['product_id'] : null;
                            $qty = isset($row['quantity']) && $row['quantity'] !== '' ? (float) $row['quantity'] : 0.0;
                            if ($qty < 0) {
                                throw new InvalidArgumentException('Consumed material quantity cannot be negative.');
                            }
                            if ($pid && $qty > 0) {
                                $matRows[] = ['product_id' => $pid, 'quantity' => $qty];
                            } elseif ($qty > 0 && !$pid) {
                                throw new InvalidArgumentException('Select which material was consumed for each row with quantity > 0.');
                            }
                        }
                        if ($matRows === []) {
                            throw new InvalidArgumentException('Log at least one consumed material or check "No material consumed (0)".');
                        }
                        // Validate combined qty per product against global unused issued balance before mutating anything
                        $totalsByProduct = [];
                        foreach ($matRows as $mr) {
                            $totalsByProduct[$mr['product_id']] = ($totalsByProduct[$mr['product_id']] ?? 0.0) + $mr['quantity'];
                        }
                        foreach ($totalsByProduct as $pid => $totalQty) {
                            $bal = $orderOp->getMaterialBalance($pid);
                            if (!$bal['has_reservation'] || $bal['issued_qty'] <= 0) {
                                $pName = \App\Domains\Inventory\Models\Product::where('id', $pid)->value('name') ?? ('#' . $pid);
                                throw new InvalidArgumentException("Material {$pName} has not been issued to this order.");
                            }
                            if ($totalQty > $bal['remaining_qty'] + 0.0001) {
                                $pName = \App\Domains\Inventory\Models\Product::where('id', $pid)->value('name') ?? ('#' . $pid);
                                throw new InvalidArgumentException(
                                    "Not enough {$pName}: requested " . rtrim(rtrim(number_format($totalQty, 4, '.', ''), '0'), '.')
                                    . ', only ' . rtrim(rtrim(number_format($bal['remaining_qty'], 4, '.', ''), '0'), '.') . ' unused.'
                                );
                            }
                        }
                    }

                    app(ReworkService::class)->syncFromMesOperation(
                        $orderOp->fresh(),
                        $produced,
                        $setupMinutes,
                        $runMinutes,
                        $isTargetReached,
                        $operatorId,
                        $noMaterial ? [] : $matRows,
                        true
                    );
                } else {
                    $wip = app(ProductionWipService::class)->initializeWipForOrder(
                        $schedOp->production_order_id,
                        $operatorId,
                        null
                    );
                    if ($wip) {
                        app(ProductionWipService::class)->completeWipOperation(
                            $wip->id,
                            $orderOp->id,
                            $produced,
                            $rejected,
                            $scrapped,
                            $setupMinutes,
                            $runMinutes,
                            $data['remarks'] ?? null,
                            $operatorId,
                            $isTargetReached,
                            $batchId
                        );
                    }

                    // Trigger sub-batch WIP transfers to downstream operation if applicable
                    app(ProductionWipService::class)->evaluateAndExecuteWipTransfers($orderOp->id, $operatorId);
                }

                $timeLogService = app(OperationTimeLogService::class);
                $timeLogAttrs = [
                    'schedule_operation' => $schedOp,
                    'production_wip_id'  => $wip?->id,
                    'machine_id'         => $schedOp->machine_id,
                    'operator_id'        => $operatorId,
                    'shift_id'           => $activeShiftId,
                    'source_category'    => ProductionOperationTimeLog::SOURCE_USER_ACTION,
                    'occurred_at'        => $now,
                    'logged_at'          => $now,
                    'duration_seconds'   => (int) round($runMinutes * 60),
                    'quantity_produced'  => $produced,
                    'is_overtime'        => (bool) $schedOp->is_overtime,
                    'remarks'            => $data['remarks'] ?? null,
                    'created_by'         => auth()->id() ?? $operatorId,
                ];

                if ($isTargetReached) {
                    $timeLogService->recordEvent($orderOp, ProductionOperationTimeLog::EVENT_COMPLETED, $timeLogAttrs);
                    app(OperatorAssignmentService::class)->completeAllForOperation($opTenantId, $orderOp->id, $operatorId);
                } else {
                    $timeLogService->recordEvent($orderOp, ProductionOperationTimeLog::EVENT_PROGRESS_LOGGED, $timeLogAttrs);
                }
            } else {
                // Edge fallback when orderOp is absent
                $isTargetReached = true;
                $pausedSeconds = ($wasPaused && $schedOp->last_paused_at) ? max(0, $now->timestamp - $schedOp->last_paused_at->timestamp) : 0;
                $schedOp->update([
                    'status'                      => ProductionScheduleOperation::STATUS_COMPLETED,
                    'actual_finish'               => $now,
                    'accumulated_paused_seconds'  => ($schedOp->accumulated_paused_seconds ?? 0) + $pausedSeconds,
                    'last_paused_at'              => null,
                    'auto_pause_at'               => null,
                    'shift_warning_snoozed_until' => null,
                ]);
            }

            // Advance successor operations to READY immediately via readiness reconciliation
            if ($schedOp->production_order_id) {
                app(\App\Domains\Production\Services\ProductionOrderService::class)->reconcileOperationReadiness($schedOp->production_order_id);
            }

            if ($isTargetReached) {
                // Check if all schedule operations are terminal — if so, auto-complete schedule (skipped for unscheduled rework ops)
                if ($schedOp->production_schedule_id && $schedOp->schedule) {
                    $allDone = !ProductionScheduleOperation::where('production_schedule_id', $schedOp->production_schedule_id)
                        ->whereNotIn('status', [
                            ProductionScheduleOperation::STATUS_COMPLETED,
                            ProductionScheduleOperation::STATUS_SKIPPED,
                            ProductionScheduleOperation::STATUS_CANCELLED,
                        ])
                        ->exists();

                    if ($allDone) {
                        $this->completeSchedule($schedOp->schedule, $operatorId);
                    }
                }

                $machineId = $schedOp->machine_id;
                if ($machineId) {
                    // If operation was paused, close open downtime first
                    $activeDowntime = ProductionMachineDowntime::where('tenant_id', $opTenantId)
                        ->where('machine_id', $machineId)
                        ->where('production_order_operation_id', $schedOp->production_order_operation_id)
                        ->where('status', ProductionMachineDowntime::STATUS_OPEN)
                        ->first();
                    if ($activeDowntime) {
                        app(DowntimeService::class)->endDowntime(
                            $opTenantId,
                            $activeDowntime->id,
                            $operatorId ?? 0,
                            'Operation Completed'
                        );
                    } else {
                        // Transition machine state back to Idle
                        app(MachineStateService::class)->transitionState(
                            $opTenantId,
                            $machineId,
                            'Idle',
                            'Operation Completed',
                            $operatorId
                        );
                    }
                }

                app(ProductionEventService::class)->writeEvent($opTenantId, [
                    'production_order_id' => $schedOp->production_order_id,
                    'production_order_operation_id' => $schedOp->production_order_operation_id,
                    'machine_id' => $machineId,
                    'operator_id' => $operatorId,
                    'event_type' => 'Operation Completed',
                    'title' => 'Operation Completed',
                    'description' => 'Operation has been completed successfully.',
                    'severity' => 'success',
                    'event_source' => 'MesExecutionService',
                    'triggered_by' => $operatorId,
                ]);
            } else {
                app(ProductionEventService::class)->writeEvent($opTenantId, [
                    'production_order_id' => $schedOp->production_order_id,
                    'production_order_operation_id' => $schedOp->production_order_operation_id,
                    'machine_id' => $schedOp->machine_id,
                    'operator_id' => $operatorId,
                    'event_type' => 'Progress Logged',
                    'title' => 'Production Progress Logged',
                    'description' => sprintf('Logged %.4f unit(s) on %s.', (float) ($data['quantity_produced'] ?? 0), $orderOp?->name ?? 'operation'),
                    'severity' => 'info',
                    'event_source' => 'MesExecutionService',
                    'triggered_by' => $operatorId,
                ]);
            }

            return $isTargetReached;
        });
    }

    /**
     * Log partial progress on a running or paused operation from the shopfloor.
     */
    public function logPartialProgress(int $scheduleOpId, array $data, ?int $operatorId): void
    {
        DB::transaction(function () use ($scheduleOpId, $data, $operatorId) {
            $schedOp = ProductionScheduleOperation::with(['schedule.order.tenant', 'order'])
                ->lockForUpdate()
                ->findOrFail($scheduleOpId);

            if (!$schedOp->isRunning() && !$schedOp->isPaused()) {
                throw new InvalidArgumentException(
                    "Only running or paused operations can log progress. Current status: [{$schedOp->status}]."
                );
            }

            $now = now();

            // Sync with underlying ProductionOrderOperation
            $orderOp = ProductionOrderOperation::findOrFail($schedOp->production_order_operation_id);

            // Calculate setup/run minutes automatically from elapsed time if not provided
            $setupMinutes = (float) ($data['setup_minutes'] ?? 0);
            $runMinutes = (float) ($data['run_minutes'] ?? 0);

            if ($runMinutes === 0.0 && $schedOp->actual_start) {
                $endDt = $schedOp->isPaused() && $schedOp->last_paused_at ? $schedOp->last_paused_at : $now;
                $pausedSec = $schedOp->accumulated_paused_seconds ?? 0;
                $diffSeconds = $endDt->timestamp - $schedOp->actual_start->timestamp - $pausedSec;
                $totalElapsedMinutes = max(0.0, round($diffSeconds / 60, 2));

                // Subtract previously logged minutes to get the increment
                $previouslyLogged = \App\Domains\Production\Models\ProductionOrderProgressLog::where('operation_id', $orderOp->id)
                    ->sum('run_minutes_logged');
                $runMinutes = max(0.0, $totalElapsedMinutes - $previouslyLogged);
            }

            $produced = (float) ($data['quantity_produced'] ?? 0);
            $rejected = (float) ($data['quantity_rejected'] ?? 0);
            $scrapped = (float) ($data['quantity_scrapped'] ?? 0);

            if ($produced < 0 || $rejected < 0 || $scrapped < 0) {
                throw new InvalidArgumentException('Quantities cannot be negative.');
            }

            // QU-05: a log carries good output only — rejected units come from a failed QC and are decided on their NCR
            if ($rejected > 0 || $scrapped > 0) {
                throw new InvalidArgumentException('Log good output only: rejected units come from a failed QC and are reworked or scrapped on their NCR.');
            }

            $batchId = !empty($data['production_batch_id']) ? (int) $data['production_batch_id'] : (!empty($data['batch_id']) ? (int) $data['batch_id'] : null);

            // Log progress via main ProductionExecutionService (skip duplicate time log here; recorded below with schedOp context)
            $progressLog = app(ProductionExecutionService::class)->logProgress(
                $orderOp->id,
                $produced,
                $rejected,
                $scrapped,
                $setupMinutes,
                $runMinutes,
                $data['remarks'] ?? null,
                $schedOp->machine_id,
                $operatorId,
                false, // Do NOT complete operation
                $data['idempotency_key'] ?? null,
                $batchId,
                false,
                (array) ($data['consumption_overrides'] ?? []),
                (array) ($data['output_splits'] ?? [])
            );

            $orderOp->executed_by = $operatorId ?? $orderOp->executed_by;
            $orderOp->save();

            $syncedBatchId = (int) ($progressLog->production_batch_id ?: $batchId);
            if ($syncedBatchId > 0) {
                $syncedBatch = \App\Domains\Production\Models\ProductionBatch::where('tenant_id', $orderOp->tenant_id)
                    ->find($syncedBatchId);
                if ($syncedBatch) {
                    app(BatchProductionService::class)->syncBatchProgressFromLogs($syncedBatch, (int) $orderOp->id);
                }
            }

            if ($progressLog->wasRecentlyCreated) {
                $activeShiftId = app(OperationShiftContextService::class)->resolveActiveShift($schedOp, $now)?->id
                    ?? $schedOp->active_shift_id;
                app(OperationTimeLogService::class)->recordEvent($orderOp, ProductionOperationTimeLog::EVENT_PROGRESS_LOGGED, [
                    'schedule_operation' => $schedOp,
                    'machine_id'         => $schedOp->machine_id,
                    'operator_id'        => $operatorId,
                    'shift_id'           => $activeShiftId,
                    'source_category'    => ProductionOperationTimeLog::SOURCE_USER_ACTION,
                    'occurred_at'        => $now,
                    'logged_at'          => $now,
                    'duration_seconds'   => (int) round($runMinutes * 60),
                    'quantity_produced'  => $produced,
                    'is_overtime'        => (bool) $schedOp->is_overtime,
                    'remarks'            => $data['remarks'] ?? null,
                    'created_by'         => auth()->id() ?? $operatorId,
                ]);
            }

            app(ProductionEventService::class)->writeEvent((int) ($schedOp->tenant_id ?: $schedOp->order?->tenant_id ?: $schedOp->schedule?->order?->tenant_id), [
                'production_order_id' => $schedOp->production_order_id,
                'production_order_operation_id' => $schedOp->production_order_operation_id,
                'machine_id' => $schedOp->machine_id,
                'operator_id' => $operatorId,
                'event_type' => 'Progress Logged',
                'title' => 'Shift/Daily Progress Logged',
                'description' => "Logged partial progress: {$produced} produced, {$rejected} rejected, {$scrapped} scrapped.",
                'severity' => 'info',
                'event_source' => 'MesExecutionService',
                'triggered_by' => $operatorId,
            ]);
        });
    }

    /**
     * Place an operation on hold.
     */
    public function holdOperation(int $scheduleOpId, ?string $remarks = null): void
    {
        DB::transaction(function () use ($scheduleOpId) {
            $schedOp = ProductionScheduleOperation::lockForUpdate()->findOrFail($scheduleOpId);

            $schedOp->update(['status' => ProductionScheduleOperation::STATUS_PAUSED]);

            $orderOp = ProductionOrderOperation::find($schedOp->production_order_operation_id);
            if ($orderOp) {
                $orderOp->status = ProductionOrderOperation::STATUS_PAUSED;
                $orderOp->save();
            }
        });
    }

    /**
     * Cancel an operation.
     */
    public function cancelOperation(int $scheduleOpId): void
    {
        DB::transaction(function () use ($scheduleOpId) {
            $schedOp = ProductionScheduleOperation::lockForUpdate()->findOrFail($scheduleOpId);

            if ($schedOp->isCompleted()) {
                throw new InvalidArgumentException('Completed operations cannot be cancelled.');
            }

            $machineId = $schedOp->machine_id;
            $cancelTenantId = (int) ($schedOp->tenant_id ?: $schedOp->order?->tenant_id ?: $schedOp->schedule?->order?->tenant_id);
            if ($machineId && ($schedOp->isRunning() || $schedOp->isPaused())) {
                // If operation was paused, close open downtime first
                $activeDowntime = ProductionMachineDowntime::where('tenant_id', $cancelTenantId)
                    ->where('machine_id', $machineId)
                    ->where('production_order_operation_id', $schedOp->production_order_operation_id)
                    ->where('status', ProductionMachineDowntime::STATUS_OPEN)
                    ->first();
                if ($activeDowntime) {
                    app(DowntimeService::class)->endDowntime(
                        $cancelTenantId,
                        $activeDowntime->id,
                        auth()->id() ?? $schedOp->tenant_id,
                        'Operation Cancelled'
                    );
                } else {
                    // Transition machine state back to Idle
                    app(MachineStateService::class)->transitionState(
                        $cancelTenantId,
                        $machineId,
                        'Idle',
                        'Operation Cancelled'
                    );
                }
            }

            $schedOp->update(['status' => ProductionScheduleOperation::STATUS_CANCELLED]);

            $orderOp = ProductionOrderOperation::find($schedOp->production_order_operation_id);
            if ($orderOp && !$orderOp->isCompleted()) {
                $orderOp->status = ProductionOrderOperation::STATUS_CANCELLED;
                $orderOp->save();
            }
        });
    }

    /**
     * Report an MES Operator Andon Alert / Machine Breakdown.
     */
    public function reportAndonAlert(
        int $schedOpId,
        string $category,
        string $severity,
        string $reason,
        ?string $remarks = null,
        ?int $userId = null
    ): array {
        return DB::transaction(function () use ($schedOpId, $category, $severity, $reason, $remarks, $userId) {
            $schedOp = ProductionScheduleOperation::with(['schedule.order', 'order', 'workCenter', 'machine'])->findOrFail($schedOpId);
            $tenantId = (int) ($schedOp->tenant_id ?: $schedOp->schedule?->tenant_id);

            if ($schedOp->status === ProductionScheduleOperation::STATUS_COMPLETED || $schedOp->status === ProductionScheduleOperation::STATUS_CANCELLED) {
                throw new InvalidArgumentException("Cannot report Andon alert: Operation is completed or cancelled.");
            }

            $order = $schedOp->order ?? $schedOp->schedule?->order;
            $machineId = $schedOp->machine_id;

            $downtime = null;
            if ($machineId && in_array($category, ['Breakdown', 'Maintenance', 'Equipment Failure', 'Machine Breakdown'], true)) {
                $downtimeCategory = match ($category) {
                    'Maintenance' => 'Preventive Maintenance',
                    default => 'Breakdown',
                };

                $downtimeService = app(DowntimeService::class);
                $downtime = $downtimeService->startDowntime($tenantId, $machineId, $downtimeCategory, $reason, $userId, [
                    'production_order_id' => $order->id,
                    'production_order_operation_id' => $schedOp->production_order_operation_id,
                    'remarks' => $remarks,
                ]);

                if ($schedOp->status === ProductionScheduleOperation::STATUS_RUNNING) {
                    $pauseNow = now();
                    $schedOp->update([
                        'status'                      => ProductionScheduleOperation::STATUS_PAUSED,
                        'last_paused_at'              => $pauseNow,
                        'auto_pause_at'               => null,
                        'shift_warning_snoozed_until' => null,
                    ]);

                    $orderOp = ProductionOrderOperation::find($schedOp->production_order_operation_id);
                    if ($orderOp) {
                        $orderOp->status = ProductionOrderOperation::STATUS_PAUSED;
                        $orderOp->save();

                        app(OperationTimeLogService::class)->recordEvent($orderOp, ProductionOperationTimeLog::EVENT_PAUSED, [
                            'schedule_operation' => $schedOp,
                            'machine_id'         => $machineId,
                            'operator_id'        => $userId,
                            'shift_id'           => $schedOp->active_shift_id,
                            'source_category'    => ProductionOperationTimeLog::SOURCE_USER_ACTION,
                            'occurred_at'        => $pauseNow,
                            'logged_at'          => $pauseNow,
                            'remarks'            => "Andon Alert ({$category}): {$reason}",
                            'is_overtime'        => (bool) $schedOp->is_overtime,
                            'created_by'         => $userId ?? auth()->id(),
                        ]);
                    }
                }
            } else {
                app(ProductionEventService::class)->writeEvent($tenantId, [
                    'production_order_id' => $order->id,
                    'machine_id' => $machineId,
                    'event_type' => 'Andon Alert Fired',
                    'title' => "Operator Andon Alert: {$category}",
                    'description' => "Alert raised by operator for sequence #{$schedOp->sequence}: {$reason}. Remarks: {$remarks}",
                    'severity' => $severity,
                    'event_source' => 'MES Execution',
                ]);

                if ($schedOp->status === ProductionScheduleOperation::STATUS_RUNNING && in_array($severity, ['critical', 'warning'], true)) {
                    $this->pauseOperation($schedOpId, "Andon Alert ({$category}): {$reason}", $userId);
                }
            }

            app(ProductionNotificationService::class)->notifyAndonAlert($schedOp, $category, $severity, $reason);

            return [
                'operation_id' => $schedOp->id,
                'category' => $category,
                'severity' => $severity,
                'downtime_id' => $downtime?->id,
            ];
        });
    }

    // ─── Private Helpers ─────────────────────────────────────────────────────

    /**
     * Complete a schedule and sync with the parent Production Order.
     */
    private function completeSchedule(ProductionSchedule $schedule, ?int $operatorId): void
    {
        $schedule->update([
            'status' => ProductionSchedule::STATUS_COMPLETED,
            'completed_at' => now(),
            'completed_by' => $operatorId,
        ]);

        // Auto-complete parent Production Order if in_progress
        $order = $schedule->order;
        if ($order && $order->isInProgress()) {
            $order->status = ProductionOrder::STATUS_COMPLETED;
            $order->actual_end_date = now();
            $order->completed_by = $operatorId;
            $order->completed_at = now();
            $order->save();
        }
    }

    /**
     * Validate machine is available for MES execution.
     *
     * @throws InvalidArgumentException on any validation failure.
     */
    private function validateMachineForExecution(int $machineId, int $tenantId): void
    {
        $machine = Machine::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->find($machineId);

        if (!$machine) {
            throw new InvalidArgumentException("Machine #{$machineId} not found.");
        }

        if (!$machine->isActive()) {
            throw new InvalidArgumentException(
                "Machine [{$machine->name}] is not available for production (status: {$machine->status})."
            );
        }
    }

    /**
     * QR-05 / QR-17: after work is logged on the last maker operation of a semi made inside the order, the operator is
     * reminded that the semi needs its quality check before the next operation can use it. Null when not applicable.
     */
    public function pendingSemiQcMessage(int $scheduleOpId): ?string
    {
        $schedOp = ProductionScheduleOperation::find($scheduleOpId);
        $orderOp = $schedOp?->orderOperation;
        if (!$orderOp instanceof ProductionOrderOperation) {
            return null;
        }
        if (!app(OrderOperationQualityService::class)->isSubAssemblyQc($orderOp)) {
            return null;
        }

        $pending = $this->getPendingQcQuantity($orderOp->id);
        if ($pending <= 0.0001 && $orderOp->status === ProductionOrderOperation::STATUS_COMPLETED) {
            return null;
        }

        $product = $orderOp->source_product_id ? \App\Domains\Inventory\Models\Product::find($orderOp->source_product_id) : null;
        $label = $product ? trim(($product->sku ? $product->sku . ' - ' : '') . $product->name) : 'this semi';
        $qty = rtrim(rtrim(number_format($pending, 4, '.', ''), '0'), '.');

        return "Semi {$label} has been produced ({$qty} unit(s) waiting for QC). Perform its quality check — it can't be used by the next operation until the check passes.";
    }

    private function qualityGateIsPendingOrFailed(ProductionOrderOperation $operation): bool
    {
        $isQcRequired = (bool) ($operation->quality_required || ($operation->routingOperation?->quality_required ?? false));
        if (!$isQcRequired) {
            return false;
        }

        return !ProductionQualityInspection::where('tenant_id', $operation->tenant_id)
            ->where('production_order_id', $operation->production_order_id)
            ->where('production_order_operation_id', $operation->id) // QF-01: the operation's own inspections only
            ->where('status', 'approved')
            ->whereIn('result', ['passed', 'partially_passed'])
            ->exists();
    }

    /**
     * Calculate operation readiness and executable parent quantity. (Rule 5 & Rule 11)
     *
     * @return array{is_ready: bool, executable_qty: float, remaining_executable_qty: float, claimed_qty: float, blockers: array}
     */
    public function calculateOperationReadiness(ProductionOrderOperation $op): array
    {
        $readinessService = app(ProductionReadinessService::class);
        $eval = $readinessService->evaluateOperationReadiness($op);

        $blockerMsgs = [];
        foreach ($eval['blocking_reasons'] as $b) {
            $blockerMsgs[] = is_array($b) ? ($b['message'] ?? $b['code']) : (string)$b;
        }

        $warningMsgs = [];
        foreach ($eval['warnings'] as $w) {
            $warningMsgs[] = is_array($w) ? ($w['message'] ?? $w['code']) : (string)$w;
        }

        $executableQty = (float) $eval['ready_qty'];
        $claimedQty = (float) $eval['claimed_qty'];
        $remainingExecutableQty = (float) $eval['remaining_executable_qty'];
        $isReady = !in_array($eval['overall_status'], [ProductionReadinessService::STATUS_BLOCKED, ProductionReadinessService::STATUS_WAITING_PREDECESSOR], true) && $remainingExecutableQty > 0;

        return [
            'is_ready' => $isReady,
            'executable_qty' => $executableQty,
            'remaining_executable_qty' => $remainingExecutableQty,
            'claimed_qty' => $claimedQty,
            'blockers' => $blockerMsgs,
            'warnings' => $warningMsgs,
            'readiness_evaluation' => $eval,
        ];
    }

    /**
     * Atomically claim a batch quantity to execute on an operation with lockForUpdate and idempotency key check. (F-02)
     */
    public function claimBatchToExecute(
        int $operationId,
        float $requestedQty,
        ?string $idempotencyKey = null
    ): float {
        return DB::transaction(function () use ($operationId, $requestedQty, $idempotencyKey) {
            $op = ProductionOrderOperation::lockForUpdate()->findOrFail($operationId);

            // Idempotency check using ProductionWipTransaction batch_claimed audit record (F-02)
            if (!empty($idempotencyKey)) {
                $existingClaimTx = ProductionWipTransaction::where('tenant_id', $op->tenant_id)
                    ->where('production_order_id', $op->production_order_id)
                    ->where('transaction_type', 'batch_claimed')
                    ->where('remarks', 'LIKE', "%IDEMPOTENCY_KEY:{$idempotencyKey}%")
                    ->first();
                if ($existingClaimTx) {
                    return (float) $op->quantity_claimed;
                }
            }

            $readiness = $this->calculateOperationReadiness($op);
            if ($requestedQty > $readiness['remaining_executable_qty']) {
                throw new InvalidArgumentException(
                    "Cannot claim {$requestedQty} units for operation {$op->operation_number}. Remaining executable quantity is {$readiness['remaining_executable_qty']} (Max Executable: {$readiness['executable_qty']}, Already Claimed: {$readiness['claimed_qty']})."
                );
            }

            $op->increment('quantity_claimed', $requestedQty);

            // Record claim audit transaction for idempotency tracking (F-02)
            $opWip = ProductionWip::where('tenant_id', $op->tenant_id)
                ->where('production_order_id', $op->production_order_id)
                ->first();
            if (!$opWip) {
                $opWip = app(ProductionWipService::class)->initializeWip($op->production_order_id, null, null);
            }

            ProductionWipTransaction::create([
                'tenant_id' => $op->tenant_id,
                'wip_id' => $opWip->id,
                'production_order_id' => $op->production_order_id,
                'from_operation_id' => $op->routing_operation_id,
                'to_operation_id' => $op->routing_operation_id,
                'from_work_center_id' => $op->work_center_id,
                'to_work_center_id' => $op->work_center_id,
                'transaction_type' => 'batch_claimed',
                'quantity' => $requestedQty,
                'cost_before' => 0.0000,
                'cost_added' => 0.0000,
                'cost_after' => 0.0000,
                'remarks' => "Batch claimed: {$requestedQty} units for Op {$op->operation_number}." . (!empty($idempotencyKey) ? " IDEMPOTENCY_KEY:{$idempotencyKey}" : ""),
                'transaction_at' => now(),
            ]);

            return (float) $op->fresh()->quantity_claimed;
        });
    }

    /**
     * Dynamically derive pending QC quantity without adding database columns.
     * Pending QC = Cumulative Logged Output - Cumulative QC Inspected Output.
     */
    public function getPendingQcQuantity(int $operationId, ?int $batchId = null): float
    {
        $op = ProductionOrderOperation::with('routingOperation')->find($operationId);
        if (!$op) {
            return 0.0;
        }
        $isQcRequired = (bool) ($op->quality_required || ($op->routingOperation?->quality_required ?? false));
        if (!$isQcRequired) {
            return 0.0;
        }

        $totalLogged = ProductionOrderProgressLog::where('operation_id', $operationId)
            ->when($batchId, fn($q) => $q->where('production_batch_id', $batchId))
            ->sum('quantity_produced');

        $totalInspected = (float) ProductionQualityInspection::where('production_order_operation_id', $operationId)
            ->when($batchId, fn($q) => $q->where('batch_id', $batchId))
            ->selectRaw('COALESCE(SUM(COALESCE(inspected_quantity, passed_qty + failed_qty)), 0) as total')
            ->value('total');

        return max(0.0, (float) $totalLogged - (float) $totalInspected);
    }
}
