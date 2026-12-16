<?php

namespace App\Domains\Production\Services;

use App\Domains\Production\Models\ProductionOperationTimeLog;
use App\Domains\Production\Models\ProductionOrder;
use App\Domains\Production\Models\ProductionOrderOperation;
use App\Domains\Production\Models\ProductionOrderProgressLog;
use App\Domains\Production\Models\ProductionSchedule;
use App\Domains\Production\Models\ProductionScheduleOperation;
use App\Domains\Production\Models\ProductionWip;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

class OperationTimeLogService
{
    public function __construct(
        private readonly OperationShiftContextService $shiftContextService,
        private readonly ProductionEventService $eventService
    ) {
    }

    /**
     * Record an immutable stopwatch/operation time-log event inside a DB transaction.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function recordEvent(
        ProductionOrderOperation $orderOp,
        string $eventType,
        array $attributes = []
    ): ProductionOperationTimeLog {
        if (!in_array($eventType, ProductionOperationTimeLog::EVENT_TYPES, true)) {
            throw new InvalidArgumentException("Invalid time log event type [{$eventType}].");
        }

        $sourceCategory = (string) ($attributes['source_category'] ?? ProductionOperationTimeLog::SOURCE_USER_ACTION);
        if (!in_array($sourceCategory, ProductionOperationTimeLog::SOURCE_CATEGORIES, true)) {
            throw new InvalidArgumentException("Invalid time log source category [{$sourceCategory}].");
        }

        return DB::transaction(function () use ($orderOp, $eventType, $sourceCategory, $attributes): ProductionOperationTimeLog {
            $tenantId = (int) ($attributes['tenant_id'] ?? $orderOp->tenant_id);

            $schedOp = $attributes['schedule_operation'] ?? null;
            if (!$schedOp instanceof ProductionScheduleOperation) {
                $schedOpId = $attributes['production_schedule_operation_id'] ?? null;
                $schedOp = $schedOpId
                    ? ProductionScheduleOperation::withoutGlobalScopes()->find($schedOpId)
                    : ProductionScheduleOperation::withoutGlobalScopes()
                        ->where('production_order_operation_id', $orderOp->id)
                        ->first();
            }

            $occurredAt = isset($attributes['occurred_at'])
                ? Carbon::parse($attributes['occurred_at'])
                : now();
            $loggedAt = isset($attributes['logged_at'])
                ? Carbon::parse($attributes['logged_at'])
                : now();

            $wipId = $attributes['production_wip_id'] ?? null;
            if (!$wipId) {
                $wipId = $this->resolveWipId($orderOp, $schedOp);
            }

            $shiftId = $attributes['shift_id'] ?? $schedOp?->active_shift_id;
            if (!$shiftId && $schedOp instanceof ProductionScheduleOperation) {
                $shiftId = $this->shiftContextService->resolveActiveShift($schedOp, $occurredAt)?->id;
            }

            $machineId = $attributes['machine_id']
                ?? $schedOp?->machine_id
                ?? $orderOp->machine_used_id
                ?? $orderOp->machine_id;

            $operatorId = $attributes['operator_id']
                ?? $orderOp->executed_by
                ?? $orderOp->operator_id
                ?? auth()->id();

            $isOvertime = (bool) ($attributes['is_overtime'] ?? $schedOp?->is_overtime ?? false);
            $createdBy = $attributes['created_by'] ?? auth()->id() ?? $operatorId;

            return ProductionOperationTimeLog::create([
                'tenant_id'                        => $tenantId,
                'production_order_id'              => $orderOp->production_order_id,
                'production_order_operation_id'    => $orderOp->id,
                'production_schedule_operation_id' => $schedOp?->id,
                'production_wip_id'                => $wipId,
                'machine_id'                       => $machineId,
                'operator_id'                      => $operatorId,
                'shift_id'                         => $shiftId,
                'event_type'                       => $eventType,
                'source_category'                  => $sourceCategory,
                'occurred_at'                      => $occurredAt,
                'logged_at'                        => $loggedAt,
                'duration_seconds'                 => isset($attributes['duration_seconds']) ? (int) $attributes['duration_seconds'] : null,
                'quantity_produced'                => (float) ($attributes['quantity_produced'] ?? 0),
                'is_overtime'                      => $isOvertime,
                'remarks'                          => $attributes['remarks'] ?? null,
                'created_by'                       => $createdBy,
                'is_active'                        => (bool) ($attributes['is_active'] ?? true),
            ]);
        });
    }

    /**
     * Single isolated gate deciding whether an order's time logs may be manually adjusted.
     */
    public function canAdjustOrder(ProductionOrder $order): bool
    {
        return !$order->isClosed() && !$order->isCancelled();
    }

    /**
     * Add a manual pause/resume time gap on an operation, validate bounds & non-overlap,
     * and recalculate accumulated pause seconds & actual processing minutes.
     *
     * @return array<string, mixed>
     */
    public function addManualTimeGap(
        ProductionOrderOperation $orderOp,
        Carbon $pauseAt,
        Carbon $resumeAt,
        ?string $remarks,
        int $userId
    ): array {
        return DB::transaction(function () use ($orderOp, $pauseAt, $resumeAt, $remarks, $userId): array {
            $lockedOrderOp = ProductionOrderOperation::withoutGlobalScopes()
                ->lockForUpdate()
                ->findOrFail($orderOp->id);

            $schedOp = ProductionScheduleOperation::withoutGlobalScopes()
                ->where('production_order_operation_id', $lockedOrderOp->id)
                ->lockForUpdate()
                ->first();

            $order = ProductionOrder::withoutGlobalScopes()->findOrFail($lockedOrderOp->production_order_id);
            if (!$this->canAdjustOrder($order)) {
                throw new InvalidArgumentException('Cannot adjust time logs for a closed or cancelled production order.');
            }

            if ($lockedOrderOp->is_external) {
                throw new InvalidArgumentException('Manual time gaps cannot be logged on external subcontract operations.');
            }

            if ($resumeAt->lte($pauseAt)) {
                throw new InvalidArgumentException('Resume time must be strictly after pause time.');
            }

            $existingLogs = ProductionOperationTimeLog::withoutGlobalScopes()
                ->where('tenant_id', $lockedOrderOp->tenant_id)
                ->where('production_order_operation_id', $lockedOrderOp->id)
                ->where('is_active', true)
                ->orderBy('occurred_at')
                ->orderBy('id')
                ->get();

            [$opStart, $opEnd] = $this->resolveOperationBoundaries($lockedOrderOp, $schedOp, $existingLogs);
            if ($opStart === null) {
                throw new InvalidArgumentException('Cannot add a manual time gap to an operation that has not started yet.');
            }

            if ($pauseAt->lt($opStart)) {
                throw new InvalidArgumentException(
                    "Pause time ({$pauseAt->format('Y-m-d H:i:s')}) cannot be earlier than operation start ({$opStart->format('Y-m-d H:i:s')})."
                );
            }

            if ($resumeAt->gt($opEnd)) {
                throw new InvalidArgumentException(
                    "Resume time ({$resumeAt->format('Y-m-d H:i:s')}) cannot exceed operation end boundary ({$opEnd->format('Y-m-d H:i:s')})."
                );
            }

            // Validate non-overlap against all existing paused intervals (closed + currently open pause).
            $existingIntervals = $this->collectAllPausedIntervals($existingLogs, $opStart, $opEnd, $schedOp, includeOpenPause: true);
            foreach ($existingIntervals as [$existingStart, $existingEnd]) {
                if ($pauseAt->lt($existingEnd) && $resumeAt->gt($existingStart)) {
                    throw new InvalidArgumentException(
                        "Manual time gap overlaps an existing paused interval ({$existingStart->format('Y-m-d H:i:s')} - {$existingEnd->format('Y-m-d H:i:s')})."
                    );
                }
            }

            // Capture pre-gap paused seconds inside the already-logged progress window (if still running/paused).
            $previousPausedBeforeProgressLog = null;
            $isCompleted = $lockedOrderOp->isCompleted() || ($schedOp?->isCompleted() ?? false);
            if (!$isCompleted && (float) $lockedOrderOp->processing_time_actual > 0) {
                $lastRecordedAt = ProductionOrderProgressLog::withoutGlobalScopes()
                    ->where('operation_id', $lockedOrderOp->id)
                    ->max('recorded_at');

                if ($lastRecordedAt) {
                    $refEnd = Carbon::parse($lastRecordedAt);
                    $closedBefore = $this->mergeIntervals(
                        $this->collectAllPausedIntervals($existingLogs, $opStart, $opEnd, $schedOp, includeOpenPause: false)
                    );
                    $previousPausedBeforeProgressLog = $this->sumIntervalsSeconds($closedBefore, $opStart, $refEnd);
                }
            }

            $gapSeconds = max(1, $resumeAt->timestamp - $pauseAt->timestamp);
            $now = now();
            $operatorId = $lockedOrderOp->executed_by ?? $lockedOrderOp->operator_id ?? $userId;
            $pauseShiftId = $schedOp ? $this->shiftContextService->resolveActiveShift($schedOp, $pauseAt)?->id : null;
            $resumeShiftId = $schedOp ? $this->shiftContextService->resolveActiveShift($schedOp, $resumeAt)?->id : null;

            $pauseLog = $this->recordEvent($lockedOrderOp, ProductionOperationTimeLog::EVENT_MANUAL_PAUSE, [
                'schedule_operation' => $schedOp,
                'operator_id'        => $operatorId,
                'shift_id'           => $pauseShiftId ?? $schedOp?->active_shift_id,
                'source_category'    => ProductionOperationTimeLog::SOURCE_MANUAL_ENTRY,
                'occurred_at'        => $pauseAt,
                'logged_at'          => $now,
                'remarks'            => $remarks,
                'created_by'         => $userId,
            ]);

            $resumeLog = $this->recordEvent($lockedOrderOp, ProductionOperationTimeLog::EVENT_MANUAL_RESUME, [
                'schedule_operation' => $schedOp,
                'operator_id'        => $operatorId,
                'shift_id'           => $resumeShiftId ?? $schedOp?->active_shift_id,
                'source_category'    => ProductionOperationTimeLog::SOURCE_MANUAL_ENTRY,
                'occurred_at'        => $resumeAt,
                'logged_at'          => $now,
                'duration_seconds'   => $gapSeconds,
                'remarks'            => $remarks,
                'created_by'         => $userId,
            ]);

            $recalculation = $this->recalculateFromLogs($lockedOrderOp, $previousPausedBeforeProgressLog);

            $this->eventService->writeEvent((int) $lockedOrderOp->tenant_id, [
                'production_order_id'           => $lockedOrderOp->production_order_id,
                'production_order_operation_id' => $lockedOrderOp->id,
                'machine_id'                    => $schedOp?->machine_id ?? $lockedOrderOp->machine_used_id ?? $lockedOrderOp->machine_id,
                'operator_id'                   => $operatorId,
                'event_type'                    => 'Manual Time Gap Added',
                'title'                         => 'Manual Time Gap Added',
                'description'                   => sprintf(
                    'Manual pause gap (%s to %s, %ds) recorded on %s.%s',
                    $pauseAt->format('Y-m-d H:i:s'),
                    $resumeAt->format('Y-m-d H:i:s'),
                    $gapSeconds,
                    $lockedOrderOp->operation_number ?? $lockedOrderOp->name,
                    $remarks ? " Remarks: {$remarks}" : ''
                ),
                'severity'                      => 'info',
                'event_source'                  => 'OperationTimeLogService',
                'triggered_by'                  => $userId,
            ]);

            return [
                'pause_log'     => $pauseLog,
                'resume_log'    => $resumeLog,
                'recalculation' => $recalculation,
            ];
        });
    }

    /**
     * Recompute paused/active seconds from chronological logs, update accumulated_paused_seconds,
     * and proportionally update processing_time_actual (and progress logs) so costing updates automatically.
     *
     * @return array<string, mixed>
     */
    public function recalculateFromLogs(
        ProductionOrderOperation $orderOp,
        ?int $previousPausedBeforeProgressLog = null
    ): array {
        return DB::transaction(function () use ($orderOp, $previousPausedBeforeProgressLog): array {
            $lockedOrderOp = ProductionOrderOperation::withoutGlobalScopes()
                ->lockForUpdate()
                ->findOrFail($orderOp->id);

            $schedOp = ProductionScheduleOperation::withoutGlobalScopes()
                ->where('production_order_operation_id', $lockedOrderOp->id)
                ->lockForUpdate()
                ->first();

            $logs = ProductionOperationTimeLog::withoutGlobalScopes()
                ->where('tenant_id', $lockedOrderOp->tenant_id)
                ->where('production_order_operation_id', $lockedOrderOp->id)
                ->where('is_active', true)
                ->orderBy('occurred_at')
                ->orderBy('id')
                ->get();

            [$opStart, $opEnd] = $this->resolveOperationBoundaries($lockedOrderOp, $schedOp, $logs);
            if ($opStart === null) {
                return [
                    'active_seconds'             => 0,
                    'paused_seconds'             => 0,
                    'open_paused_seconds'        => 0,
                    'accumulated_paused_seconds' => (int) ($schedOp?->accumulated_paused_seconds ?? 0),
                    'processing_time_actual'     => (float) $lockedOrderOp->processing_time_actual,
                ];
            }

            $closedIntervals = $this->mergeIntervals(
                $this->collectAllPausedIntervals($logs, $opStart, $opEnd, $schedOp, includeOpenPause: false)
            );
            $allIntervals = $this->mergeIntervals(
                $this->collectAllPausedIntervals($logs, $opStart, $opEnd, $schedOp, includeOpenPause: true)
            );

            $closedPausedSeconds = $this->sumIntervalsSeconds($closedIntervals, $opStart, $opEnd);
            $totalPausedIncludingOpen = $this->sumIntervalsSeconds($allIntervals, $opStart, $opEnd);
            $openPausedSeconds = max(0, $totalPausedIncludingOpen - $closedPausedSeconds);
            $totalSpanSeconds = max(0, $opEnd->timestamp - $opStart->timestamp);
            $activeSeconds = max(0, $totalSpanSeconds - $totalPausedIncludingOpen);

            $oldAccumulatedPaused = (int) ($schedOp?->accumulated_paused_seconds ?? 0);
            if ($schedOp) {
                $schedOp->accumulated_paused_seconds = $closedPausedSeconds;
                $schedOp->save();
            }

            $isCompleted = $lockedOrderOp->isCompleted() || ($schedOp?->isCompleted() ?? false);
            $oldProcessingMinutes = (float) $lockedOrderOp->processing_time_actual;

            if ($oldProcessingMinutes > 0) {
                $scaleRatio = null;

                if ($isCompleted) {
                    if ($closedPausedSeconds !== $oldAccumulatedPaused) {
                        $oldActiveSeconds = max(0, $totalSpanSeconds - $oldAccumulatedPaused);
                        $newActiveSeconds = max(0, $totalSpanSeconds - $closedPausedSeconds);

                        if ($oldActiveSeconds > 0) {
                            $scaleRatio = $newActiveSeconds / $oldActiveSeconds;
                        } else {
                            $lockedOrderOp->processing_time_actual = round($newActiveSeconds / 60, 2);
                            $lockedOrderOp->save();
                        }
                    }
                } else {
                    $lastRecordedAt = ProductionOrderProgressLog::withoutGlobalScopes()
                        ->where('operation_id', $lockedOrderOp->id)
                        ->max('recorded_at');

                    if ($lastRecordedAt) {
                        $refEnd = Carbon::parse($lastRecordedAt);
                        if ($refEnd->gt($opStart)) {
                            $spanToRef = max(0, $refEnd->timestamp - $opStart->timestamp);
                            $newPausedBeforeRef = $this->sumIntervalsSeconds($closedIntervals, $opStart, $refEnd);
                            $oldPausedBeforeRef = $previousPausedBeforeProgressLog ?? min($oldAccumulatedPaused, $newPausedBeforeRef);

                            if ($newPausedBeforeRef !== $oldPausedBeforeRef) {
                                $oldActiveRef = max(0, $spanToRef - $oldPausedBeforeRef);
                                $newActiveRef = max(0, $spanToRef - $newPausedBeforeRef);

                                if ($oldActiveRef > 0) {
                                    $scaleRatio = $newActiveRef / $oldActiveRef;
                                } else {
                                    $lockedOrderOp->processing_time_actual = round($newActiveRef / 60, 2);
                                    $lockedOrderOp->save();
                                }
                            }
                        }
                    }
                }

                if ($scaleRatio !== null && abs($scaleRatio - 1.0) > 1e-6) {
                    $newProcessingMinutes = round(max(0.0, $oldProcessingMinutes * $scaleRatio), 2);
                    $lockedOrderOp->processing_time_actual = $newProcessingMinutes;
                    $lockedOrderOp->save();

                    $this->scaleProgressLogRunMinutes($lockedOrderOp->id, $scaleRatio, $newProcessingMinutes);
                }
            }

            return [
                'active_seconds'             => $activeSeconds,
                'paused_seconds'             => $closedPausedSeconds,
                'open_paused_seconds'        => $openPausedSeconds,
                'accumulated_paused_seconds' => $closedPausedSeconds,
                'processing_time_actual'     => (float) $lockedOrderOp->processing_time_actual,
            ];
        });
    }

    /**
     * Process expired auto_pause_at timers across running schedule operations.
     */
    public function processExpiredAutoPauses(?int $tenantId = null): int
    {
        $now = now();

        $expired = ProductionScheduleOperation::withoutGlobalScopes()
            ->where('status', ProductionScheduleOperation::STATUS_RUNNING)
            ->whereNotNull('auto_pause_at')
            ->where('auto_pause_at', '<=', $now)
            ->when($tenantId !== null, fn ($q) => $q->where('tenant_id', $tenantId))
            ->orderBy('auto_pause_at')
            ->get(['id', 'tenant_id', 'actual_start', 'auto_pause_at']);

        if ($expired->isEmpty()) {
            return 0;
        }

        $mesService = app(MesExecutionService::class);
        $processed = 0;

        foreach ($expired as $op) {
            try {
                $effectivePauseAt = $now;
                if ($op->auto_pause_at instanceof Carbon) {
                    $floor = $op->actual_start instanceof Carbon ? $op->actual_start : $op->auto_pause_at;
                    if ($op->auto_pause_at->gte($floor) && $op->auto_pause_at->lte($now)) {
                        $effectivePauseAt = $op->auto_pause_at;
                    }
                }

                $mesService->pauseOperation(
                    (int) $op->id,
                    'Auto-paused at scheduled shift timer',
                    null,
                    ProductionOperationTimeLog::SOURCE_SYSTEM_AUTO,
                    ProductionOperationTimeLog::EVENT_AUTO_PAUSED,
                    $effectivePauseAt
                );
                $processed++;
            } catch (Throwable $e) {
                Log::warning('Failed to process expired operation auto-pause', [
                    'schedule_operation_id' => $op->id,
                    'tenant_id'             => $op->tenant_id,
                    'error'                 => $e->getMessage(),
                ]);
            }
        }

        return $processed;
    }

    /**
     * Snooze shift-end warning popup for N minutes.
     */
    public function snoozeShiftWarning(ProductionScheduleOperation $schedOp, int $minutes = 10): ProductionScheduleOperation
    {
        return DB::transaction(function () use ($schedOp, $minutes): ProductionScheduleOperation {
            $locked = ProductionScheduleOperation::withoutGlobalScopes()
                ->lockForUpdate()
                ->findOrFail($schedOp->id);

            if (!$locked->isRunning() && !$locked->isPaused()) {
                throw new InvalidArgumentException("Cannot snooze shift warning for operation in [{$locked->status}] status.");
            }

            $snoozedUntil = now()->addMinutes(max(1, $minutes));
            $locked->update([
                'shift_warning_snoozed_until' => $snoozedUntil,
            ]);

            return $locked->fresh();
        });
    }

    /**
     * Schedule automatic pause at a future timestamp (e.g. shift end or custom countdown).
     */
    public function scheduleAutoPause(ProductionScheduleOperation $schedOp, Carbon $autoPauseAt): ProductionScheduleOperation
    {
        if ($autoPauseAt->lte(now())) {
            throw new InvalidArgumentException('Auto-pause timestamp must be in the future.');
        }

        return DB::transaction(function () use ($schedOp, $autoPauseAt): ProductionScheduleOperation {
            $locked = ProductionScheduleOperation::withoutGlobalScopes()
                ->lockForUpdate()
                ->findOrFail($schedOp->id);

            if (!$locked->isRunning()) {
                throw new InvalidArgumentException("Auto-pause can only be scheduled on running operations. Current status: [{$locked->status}].");
            }

            $locked->update([
                'auto_pause_at'               => $autoPauseAt,
                'shift_warning_snoozed_until' => $autoPauseAt,
            ]);

            return $locked->fresh();
        });
    }

    /**
     * Cancel a previously scheduled auto-pause.
     */
    public function cancelAutoPause(ProductionScheduleOperation $schedOp): ProductionScheduleOperation
    {
        return DB::transaction(function () use ($schedOp): ProductionScheduleOperation {
            $locked = ProductionScheduleOperation::withoutGlobalScopes()
                ->lockForUpdate()
                ->findOrFail($schedOp->id);

            $locked->update([
                'auto_pause_at' => null,
            ]);

            return $locked->fresh();
        });
    }

    /**
     * Mark a running/paused operation as continuing into overtime and log the event.
     */
    public function continueOvertime(
        ProductionScheduleOperation $schedOp,
        ?int $userId = null,
        ?string $remarks = null
    ): ProductionScheduleOperation {
        return DB::transaction(function () use ($schedOp, $userId, $remarks): ProductionScheduleOperation {
            $locked = ProductionScheduleOperation::withoutGlobalScopes()
                ->with('orderOperation')
                ->lockForUpdate()
                ->findOrFail($schedOp->id);

            if (!$locked->isRunning() && !$locked->isPaused()) {
                throw new InvalidArgumentException("Overtime can only be enabled on running or paused operations. Current status: [{$locked->status}].");
            }

            $alreadyOvertime = (bool) $locked->is_overtime;
            $now = now();

            $shiftId = $locked->active_shift_id
                ?? $this->shiftContextService->resolveActiveShift($locked, $now)?->id;

            $locked->update([
                'active_shift_id'             => $shiftId,
                'is_overtime'                 => true,
                'overtime_started_at'         => $locked->overtime_started_at ?? $now,
                'auto_pause_at'               => null,
                'shift_warning_snoozed_until' => null,
            ]);

            if (!$alreadyOvertime && $locked->orderOperation) {
                $this->recordEvent($locked->orderOperation, ProductionOperationTimeLog::EVENT_OVERTIME_ENABLED, [
                    'schedule_operation' => $locked,
                    'operator_id'        => $userId ?? auth()->id(),
                    'shift_id'           => $shiftId,
                    'source_category'    => ProductionOperationTimeLog::SOURCE_USER_ACTION,
                    'occurred_at'        => $now,
                    'logged_at'          => $now,
                    'is_overtime'        => true,
                    'remarks'            => $remarks ?: 'Continued work into shift overtime',
                    'created_by'         => $userId ?? auth()->id(),
                ]);
            }

            return $locked->fresh();
        });
    }

    /**
     * Return live stopwatch + shift context status payload for active operations in a tenant.
     *
     * @param  array<int, int>  $scheduleOperationIds
     * @return array<string, mixed>
     */
    public function getShiftTimersStatus(int $tenantId, array $scheduleOperationIds = []): array
    {
        $now = now();

        $query = ProductionScheduleOperation::withoutGlobalScopes()
            ->with(['machine', 'manualProduction', 'orderOperation.machine', 'schedule'])
            ->where('tenant_id', $tenantId)
            ->whereHas('schedule', fn ($q) => $q->whereIn('status', [
                ProductionSchedule::STATUS_RELEASED,
                ProductionSchedule::STATUS_IN_PROGRESS,
            ]));

        if (!empty($scheduleOperationIds)) {
            $query->whereIn('id', $scheduleOperationIds);
        } else {
            $query->whereIn('status', [
                ProductionScheduleOperation::STATUS_RUNNING,
                ProductionScheduleOperation::STATUS_PAUSED,
            ]);
        }

        $operations = $query->orderBy('id')->get();
        $timers = [];

        foreach ($operations as $schedOp) {
            $timers[] = [
                'schedule_operation_id'      => (int) $schedOp->id,
                'order_operation_id'         => (int) $schedOp->production_order_operation_id,
                'production_order_id'        => (int) $schedOp->production_order_id,
                'status'                     => $schedOp->status,
                'actual_start'               => $schedOp->actual_start?->toIso8601String(),
                'actual_finish'              => $schedOp->actual_finish?->toIso8601String(),
                'last_paused_at'             => $schedOp->last_paused_at?->toIso8601String(),
                'accumulated_paused_seconds' => (int) ($schedOp->accumulated_paused_seconds ?? 0),
                'shift_context'              => $this->shiftContextService->getShiftContext($schedOp, 15, $now),
            ];
        }

        return [
            'server_time' => $now->toIso8601String(),
            'timers'      => $timers,
        ];
    }

    // ─── Internal Helpers ─────────────────────────────────────────────────────

    private function resolveWipId(ProductionOrderOperation $orderOp, ?ProductionScheduleOperation $schedOp): ?int
    {
        $baseQuery = ProductionWip::withoutGlobalScopes()
            ->where('tenant_id', $orderOp->tenant_id)
            ->where('production_order_id', $orderOp->production_order_id);

        if ($schedOp) {
            $bySched = (clone $baseQuery)->where('current_schedule_operation_id', $schedOp->id)->value('id');
            if ($bySched) {
                return (int) $bySched;
            }
        }

        if ($orderOp->routing_operation_id) {
            $byRouting = (clone $baseQuery)->where('current_routing_operation_id', $orderOp->routing_operation_id)->value('id');
            if ($byRouting) {
                return (int) $byRouting;
            }
        }

        $fallback = $baseQuery->orderBy('id')->value('id');

        return $fallback ? (int) $fallback : null;
    }

    /**
     * @return array{0: ?Carbon, 1: Carbon}
     */
    private function resolveOperationBoundaries(
        ProductionOrderOperation $orderOp,
        ?ProductionScheduleOperation $schedOp,
        Collection $logs
    ): array {
        $startedLog = $logs->firstWhere('event_type', ProductionOperationTimeLog::EVENT_STARTED);
        $opStart = $startedLog?->occurred_at
            ?? $schedOp?->actual_start
            ?? $orderOp->actual_start_time;

        $isCompleted = $orderOp->isCompleted() || ($schedOp?->isCompleted() ?? false);
        if ($isCompleted) {
            $completedLog = $logs->where('event_type', ProductionOperationTimeLog::EVENT_COMPLETED)->last();
            $opEnd = $completedLog?->occurred_at
                ?? $schedOp?->actual_finish
                ?? $orderOp->actual_end_time
                ?? now();
        } else {
            $opEnd = now();
        }

        return [$opStart ? Carbon::parse($opStart) : null, Carbon::parse($opEnd)];
    }

    /**
     * Extract both lifecycle (non-manual) and manual paused intervals without cross-mismatching at equal timestamps.
     *
     * @return array<int, array{0: Carbon, 1: Carbon}>
     */
    private function collectAllPausedIntervals(
        Collection $logs,
        Carbon $opStart,
        Carbon $opEnd,
        ?ProductionScheduleOperation $schedOp,
        bool $includeOpenPause
    ): array {
        $intervals = [];

        // 1. Real shop-floor lifecycle pause/resume pairs
        $openPauseAt = null;
        $hasLifecyclePauseLogs = false;

        foreach ($logs as $log) {
            if ($log->source_category === ProductionOperationTimeLog::SOURCE_MANUAL_ENTRY) {
                continue;
            }

            if (in_array($log->event_type, [
                ProductionOperationTimeLog::EVENT_PAUSED,
                ProductionOperationTimeLog::EVENT_AUTO_PAUSED,
            ], true)) {
                $hasLifecyclePauseLogs = true;
                if ($openPauseAt === null) {
                    $openPauseAt = Carbon::parse($log->occurred_at);
                }
            } elseif (in_array($log->event_type, [
                ProductionOperationTimeLog::EVENT_RESUMED,
                ProductionOperationTimeLog::EVENT_COMPLETED,
            ], true)) {
                if ($openPauseAt !== null) {
                    $end = Carbon::parse($log->occurred_at);
                    if ($end->gt($openPauseAt)) {
                        $intervals[] = [$openPauseAt, $end];
                    }
                    $openPauseAt = null;
                }
            }
        }

        // Handle an active open pause (either from logs or pre-migration paused state)
        if ($includeOpenPause) {
            if ($openPauseAt !== null && $opEnd->gt($openPauseAt)) {
                $intervals[] = [$openPauseAt, $opEnd];
            } elseif (!$hasLifecyclePauseLogs && $schedOp && $schedOp->isPaused() && $schedOp->last_paused_at) {
                $fallbackStart = Carbon::parse($schedOp->last_paused_at);
                if ($opEnd->gt($fallbackStart)) {
                    $intervals[] = [$fallbackStart, $opEnd];
                }
            }
        }

        // 2. Manual entry pause/resume pairs
        $openManualAt = null;
        foreach ($logs as $log) {
            if ($log->event_type === ProductionOperationTimeLog::EVENT_MANUAL_PAUSE) {
                if ($openManualAt === null) {
                    $openManualAt = Carbon::parse($log->occurred_at);
                }
            } elseif ($log->event_type === ProductionOperationTimeLog::EVENT_MANUAL_RESUME) {
                if ($openManualAt !== null) {
                    $end = Carbon::parse($log->occurred_at);
                    if ($end->gt($openManualAt)) {
                        $intervals[] = [$openManualAt, $end];
                    }
                    $openManualAt = null;
                }
            }
        }

        // Filter out intervals completely outside [opStart, opEnd]
        return array_values(array_filter($intervals, function (array $pair) use ($opStart, $opEnd): bool {
            [$s, $e] = $pair;
            return $e->gt($opStart) && $s->lt($opEnd);
        }));
    }

    /**
     * Merge overlapping/touching [start, end] Carbon intervals.
     *
     * @param  array<int, array{0: Carbon, 1: Carbon}>  $intervals
     * @return array<int, array{0: Carbon, 1: Carbon}>
     */
    private function mergeIntervals(array $intervals): array
    {
        if (empty($intervals)) {
            return [];
        }

        usort($intervals, fn (array $a, array $b): int => $a[0]->timestamp <=> $b[0]->timestamp);

        $merged = [$intervals[0]];
        $count = count($intervals);

        for ($i = 1; $i < $count; $i++) {
            $lastIndex = count($merged) - 1;
            [$curStart, $curEnd] = $intervals[$i];

            if ($curStart->lte($merged[$lastIndex][1])) {
                if ($curEnd->gt($merged[$lastIndex][1])) {
                    $merged[$lastIndex][1] = $curEnd;
                }
            } else {
                $merged[] = [$curStart, $curEnd];
            }
        }

        return $merged;
    }

    /**
     * Sum seconds covered by merged intervals within an optional [clipStart, clipEnd] window.
     *
     * @param  array<int, array{0: Carbon, 1: Carbon}>  $mergedIntervals
     */
    private function sumIntervalsSeconds(
        array $mergedIntervals,
        ?Carbon $clipStart = null,
        ?Carbon $clipEnd = null
    ): int {
        $total = 0;

        foreach ($mergedIntervals as [$start, $end]) {
            $s = ($clipStart && $start->lt($clipStart)) ? $clipStart : $start;
            $e = ($clipEnd && $end->gt($clipEnd)) ? $clipEnd : $end;

            if ($e->gt($s)) {
                $total += ($e->timestamp - $s->timestamp);
            }
        }

        return $total;
    }

    private function scaleProgressLogRunMinutes(int $orderOperationId, float $ratio, float $targetTotal): void
    {
        $progressLogs = ProductionOrderProgressLog::withoutGlobalScopes()
            ->where('operation_id', $orderOperationId)
            ->orderBy('id')
            ->get();

        if ($progressLogs->isEmpty()) {
            return;
        }

        $runningSum = 0.0;
        $count = $progressLogs->count();

        foreach ($progressLogs as $idx => $pLog) {
            if ($idx === $count - 1) {
                $scaled = round(max(0.0, $targetTotal - $runningSum), 2);
            } else {
                $scaled = round(max(0.0, (float) $pLog->run_minutes_logged * $ratio), 2);
                $runningSum += $scaled;
            }

            if (abs((float) $pLog->run_minutes_logged - $scaled) >= 0.005) {
                $pLog->run_minutes_logged = $scaled;
                $pLog->save();
            }
        }
    }
}
