<?php

namespace App\Domains\Production\Services;

use App\Domains\Production\Models\ProductionMachineDowntime;
use App\Domains\Production\Models\ProductionOperationTimeLog;
use App\Domains\Production\Models\ProductionOrder;
use App\Domains\Production\Models\ProductionOrderOperation;
use App\Domains\Production\Models\ProductionOrderProgressLog;
use App\Domains\Production\Models\ProductionSchedule;
use App\Domains\Production\Models\ProductionScheduleOperation;
use App\Domains\Production\Models\ProductionWip;
use App\Domains\Production\Models\ProductionWipTransaction;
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
     * Adjust occurred_at (and optional quantity_produced on output logs) on an existing time log,
     * append an immutable revision tagged as manual_entry, sync progress/downtime/WIP, and recalculate totals.
     *
     * @return array<string, mixed>
     */
    public function adjustEventTimestamp(
        ProductionOperationTimeLog $log,
        Carbon $newOccurredAt,
        ?string $remarks,
        int $userId,
        ?float $newQuantityProduced = null
    ): array {
        $lifecycleTypes = [
            ProductionOperationTimeLog::EVENT_STARTED,
            ProductionOperationTimeLog::EVENT_PAUSED,
            ProductionOperationTimeLog::EVENT_AUTO_PAUSED,
            ProductionOperationTimeLog::EVENT_MANUAL_PAUSE,
            ProductionOperationTimeLog::EVENT_RESUMED,
            ProductionOperationTimeLog::EVENT_MANUAL_RESUME,
            ProductionOperationTimeLog::EVENT_COMPLETED,
        ];
        $adjustableTypes = array_merge($lifecycleTypes, [
            ProductionOperationTimeLog::EVENT_PROGRESS_LOGGED,
        ]);

        if (!in_array($log->event_type, $adjustableTypes, true)) {
            throw new InvalidArgumentException("Timestamps cannot be adjusted for event type [{$log->event_type}].");
        }

        if ($newOccurredAt->gt(now())) {
            throw new InvalidArgumentException('Adjusted timestamp cannot be in the future.');
        }

        $isOutputEvent = in_array($log->event_type, [
            ProductionOperationTimeLog::EVENT_PROGRESS_LOGGED,
            ProductionOperationTimeLog::EVENT_COMPLETED,
        ], true);

        if ($newQuantityProduced !== null && !$isOutputEvent) {
            throw new InvalidArgumentException('Output quantity can only be edited on Progress Logged or Completed entries.');
        }

        if ($newQuantityProduced !== null && $newQuantityProduced < 0) {
            throw new InvalidArgumentException('Produced quantity cannot be negative.');
        }

        return DB::transaction(function () use ($log, $newOccurredAt, $remarks, $userId, $lifecycleTypes, $isOutputEvent, $newQuantityProduced): array {
            $lockedLog = ProductionOperationTimeLog::withoutGlobalScopes()
                ->lockForUpdate()
                ->findOrFail($log->id);

            if (!$lockedLog->is_active) {
                throw new InvalidArgumentException('This time log entry has already been superseded by a newer revision.');
            }

            $orderOp = ProductionOrderOperation::withoutGlobalScopes()
                ->lockForUpdate()
                ->findOrFail($lockedLog->production_order_operation_id);

            $schedOp = ProductionScheduleOperation::withoutGlobalScopes()
                ->where('production_order_operation_id', $orderOp->id)
                ->lockForUpdate()
                ->first();

            $order = ProductionOrder::withoutGlobalScopes()->with('tenant')->findOrFail($orderOp->production_order_id);
            if (!$this->canAdjustOrder($order)) {
                throw new InvalidArgumentException('Cannot adjust time logs for a closed or cancelled production order.');
            }

            $prevLog = null;
            $nextLog = null;

            if ($lockedLog->event_type === ProductionOperationTimeLog::EVENT_PROGRESS_LOGGED) {
                $activeAll = ProductionOperationTimeLog::withoutGlobalScopes()
                    ->where('tenant_id', $lockedLog->tenant_id)
                    ->where('production_order_operation_id', $orderOp->id)
                    ->where('is_active', true)
                    ->orderBy('occurred_at')
                    ->orderBy('id')
                    ->get();

                [$opStart, $opEnd] = $this->resolveOperationBoundaries($orderOp, $schedOp, $activeAll);
                if ($opStart && $newOccurredAt->lt($opStart)) {
                    throw new InvalidArgumentException(
                        "Timestamp ({$newOccurredAt->format('d/m/Y H:i:s')}) cannot be earlier than operation start ({$opStart->format('d/m/Y H:i:s')})."
                    );
                }
                if (($orderOp->isCompleted() || ($schedOp?->isCompleted() ?? false)) && $newOccurredAt->gt($opEnd)) {
                    throw new InvalidArgumentException(
                        "Timestamp ({$newOccurredAt->format('d/m/Y H:i:s')}) cannot be later than operation completion ({$opEnd->format('d/m/Y H:i:s')})."
                    );
                }

                $progressTimeline = $activeAll
                    ->whereIn('event_type', [
                        ProductionOperationTimeLog::EVENT_PROGRESS_LOGGED,
                        ProductionOperationTimeLog::EVENT_COMPLETED,
                    ])
                    ->values();
                $pos = $progressTimeline->search(fn (ProductionOperationTimeLog $item) => (int) $item->id === (int) $lockedLog->id);
                $prevProgress = ($pos !== false && $pos > 0) ? $progressTimeline->get($pos - 1) : null;
                $nextProgress = ($pos !== false && $pos + 1 < $progressTimeline->count()) ? $progressTimeline->get($pos + 1) : null;

                if ($prevProgress && $newOccurredAt->lt($prevProgress->occurred_at)) {
                    throw new InvalidArgumentException(
                        "Timestamp ({$newOccurredAt->format('d/m/Y H:i:s')}) cannot be earlier than the preceding output entry ({$prevProgress->occurred_at->format('d/m/Y H:i:s')})."
                    );
                }
                if ($nextProgress && $newOccurredAt->gt($nextProgress->occurred_at)) {
                    throw new InvalidArgumentException(
                        "Timestamp ({$newOccurredAt->format('d/m/Y H:i:s')}) cannot be later than the following output entry ({$nextProgress->occurred_at->format('d/m/Y H:i:s')})."
                    );
                }
            } else {
                $timelineLogs = ProductionOperationTimeLog::withoutGlobalScopes()
                    ->where('tenant_id', $lockedLog->tenant_id)
                    ->where('production_order_operation_id', $orderOp->id)
                    ->where('is_active', true)
                    ->whereIn('event_type', $lifecycleTypes)
                    ->orderBy('occurred_at')
                    ->orderBy('id')
                    ->get()
                    ->values();

                $pos = $timelineLogs->search(fn (ProductionOperationTimeLog $item) => (int) $item->id === (int) $lockedLog->id);
                $prevLog = ($pos !== false && $pos > 0) ? $timelineLogs->get($pos - 1) : null;
                $nextLog = ($pos !== false && $pos + 1 < $timelineLogs->count()) ? $timelineLogs->get($pos + 1) : null;

                if ($prevLog && $newOccurredAt->lt($prevLog->occurred_at)) {
                    throw new InvalidArgumentException(
                        "Timestamp ({$newOccurredAt->format('d/m/Y H:i:s')}) cannot be earlier than the preceding {$prevLog->event_type} event ({$prevLog->occurred_at->format('d/m/Y H:i:s')})."
                    );
                }
                if ($nextLog && $newOccurredAt->gt($nextLog->occurred_at)) {
                    throw new InvalidArgumentException(
                        "Timestamp ({$newOccurredAt->format('d/m/Y H:i:s')}) cannot be later than the following {$nextLog->event_type} event ({$nextLog->occurred_at->format('d/m/Y H:i:s')})."
                    );
                }

                // Prevent cross-order machine overlap (pause windows remain usable by other orders)
                $machineId = $lockedLog->machine_id
                    ?? $schedOp?->machine_id
                    ?? $orderOp->machine_used_id
                    ?? $orderOp->machine_id;
                if ($machineId) {
                    $candidateEvents = $timelineLogs->map(function (ProductionOperationTimeLog $item) use ($lockedLog, $newOccurredAt) {
                        return [
                            'event_type'  => $item->event_type,
                            'occurred_at' => ((int) $item->id === (int) $lockedLog->id) ? $newOccurredAt->copy() : $item->occurred_at?->copy(),
                        ];
                    })->filter(fn ($e) => $e['occurred_at'] !== null)
                        ->sortBy(fn ($e) => $e['occurred_at']->timestamp)
                        ->values()
                        ->all();

                    $candidateIntervals = $this->collectActiveRunIntervals($candidateEvents, now());
                    $this->assertNoMachineRunOverlap(
                        (int) $lockedLog->tenant_id,
                        (int) $machineId,
                        (int) $orderOp->id,
                        $candidateIntervals,
                        $lifecycleTypes
                    );
                }
            }

            $now = now();
            $oldOccAt = $lockedLog->occurred_at;
            $oldQty = (float) $lockedLog->quantity_produced;
            $effectiveQty = ($isOutputEvent && $newQuantityProduced !== null) ? $newQuantityProduced : $oldQty;
            $qtyChanged = $isOutputEvent && abs($effectiveQty - $oldQty) > 0.0001;
            $timeChanged = !$oldOccAt || $oldOccAt->timestamp !== $newOccurredAt->timestamp;

            $auditParts = [];
            if ($timeChanged) {
                $oldStr = $oldOccAt ? $oldOccAt->format('d/m/Y H:i:s') : '—';
                $auditParts[] = "Updated from {$oldStr} → {$newOccurredAt->format('d/m/Y H:i:s')}";
            }
            if ($qtyChanged) {
                $fmt = fn (float $v): string => rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.') ?: '0';
                $auditParts[] = "Qty {$fmt($oldQty)} → {$fmt($effectiveQty)}";
            }
            if (empty($auditParts)) {
                $auditParts[] = "Verified at {$newOccurredAt->format('d/m/Y H:i:s')}";
            }

            $cleanRemarks = trim((string) $remarks);
            $auditSummary = implode('; ', $auditParts);
            $combinedRemarks = $cleanRemarks !== '' ? "{$cleanRemarks} ({$auditSummary})" : $auditSummary;

            // Compute new pause interval duration if this is a resume after a pause
            $newDurationSeconds = $lockedLog->duration_seconds;
            if (in_array($lockedLog->event_type, [ProductionOperationTimeLog::EVENT_RESUMED, ProductionOperationTimeLog::EVENT_MANUAL_RESUME], true)
                && $prevLog
                && in_array($prevLog->event_type, [ProductionOperationTimeLog::EVENT_PAUSED, ProductionOperationTimeLog::EVENT_AUTO_PAUSED, ProductionOperationTimeLog::EVENT_MANUAL_PAUSE], true)) {
                $newDurationSeconds = max(0, $newOccurredAt->timestamp - $prevLog->occurred_at->timestamp);
            }

            // Validate & apply linked ProductionOrderProgressLog changes when editing an output event
            if ($isOutputEvent) {
                $this->syncProgressLogFromAdjustment(
                    $order,
                    $orderOp,
                    $schedOp,
                    $oldOccAt,
                    $newOccurredAt,
                    $oldQty,
                    $effectiveQty,
                    $qtyChanged,
                    $userId
                );
            }

            $rootId = $lockedLog->root_log_id ?? $lockedLog->id;
            $resolvedShiftId = ($schedOp ? $this->shiftContextService->resolveActiveShift($schedOp, $newOccurredAt)?->id : null)
                ?? $lockedLog->shift_id;

            // Append immutable new revision record (original row stays completely intact)
            $newLog = ProductionOperationTimeLog::create([
                'root_log_id'                      => $rootId,
                'parent_log_id'                    => $lockedLog->id,
                'superseded_by_log_id'             => null,
                'tenant_id'                        => $lockedLog->tenant_id,
                'production_order_id'              => $lockedLog->production_order_id,
                'production_order_operation_id'    => $lockedLog->production_order_operation_id,
                'production_schedule_operation_id' => $lockedLog->production_schedule_operation_id,
                'production_wip_id'                => $lockedLog->production_wip_id,
                'machine_id'                       => $lockedLog->machine_id,
                'operator_id'                      => $lockedLog->operator_id,
                'shift_id'                         => $resolvedShiftId,
                'event_type'                       => $lockedLog->event_type,
                'source_category'                  => ProductionOperationTimeLog::SOURCE_MANUAL_ENTRY,
                'occurred_at'                      => $newOccurredAt,
                'previous_occurred_at'             => $oldOccAt,
                'logged_at'                        => $now,
                'duration_seconds'                 => $newDurationSeconds,
                'quantity_produced'                => $effectiveQty,
                'is_overtime'                      => $lockedLog->is_overtime,
                'remarks'                          => $combinedRemarks,
                'created_by'                       => $userId,
                'is_active'                        => true,
            ]);

            // Supersede old log without altering any of its historical values
            $lockedLog->is_active = false;
            $lockedLog->superseded_by_log_id = $newLog->id;
            $lockedLog->save();

            // Update next resume's cached duration_seconds if a pause timestamp changed
            if (in_array($newLog->event_type, [ProductionOperationTimeLog::EVENT_PAUSED, ProductionOperationTimeLog::EVENT_AUTO_PAUSED, ProductionOperationTimeLog::EVENT_MANUAL_PAUSE], true)
                && $nextLog
                && in_array($nextLog->event_type, [ProductionOperationTimeLog::EVENT_RESUMED, ProductionOperationTimeLog::EVENT_MANUAL_RESUME], true)) {
                $nextLog->duration_seconds = max(0, $nextLog->occurred_at->timestamp - $newOccurredAt->timestamp);
                $nextLog->save();
            }

            // Sync boundary timestamps on schedOp & orderOp if applicable
            if ($newLog->event_type === ProductionOperationTimeLog::EVENT_STARTED && (!$prevLog)) {
                if ($schedOp) {
                    $schedOp->actual_start = $newOccurredAt;
                    $schedOp->save();
                }
                $orderOp->actual_start_time = $newOccurredAt;
                $orderOp->save();
            } elseif ($newLog->event_type === ProductionOperationTimeLog::EVENT_COMPLETED && (!$nextLog)) {
                if ($schedOp) {
                    $schedOp->actual_finish = $newOccurredAt;
                    $schedOp->save();
                }
                $orderOp->actual_end_time = $newOccurredAt;
                $orderOp->save();
            } elseif ($schedOp && $schedOp->isPaused() && !$nextLog
                && in_array($newLog->event_type, [ProductionOperationTimeLog::EVENT_PAUSED, ProductionOperationTimeLog::EVENT_AUTO_PAUSED], true)) {
                $schedOp->last_paused_at = $newOccurredAt;
                $schedOp->save();
            }

            // Sync machine downtime start/end times when lifecycle pause/resume logs move
            if ($timeChanged && $oldOccAt) {
                $this->syncDowntimeTimestampsForAdjustment($orderOp, $newLog->event_type, $oldOccAt, $newOccurredAt);
            }

            // Auto-complete operation if edited quantity reaches target and no QC blocks it
            if ($isOutputEvent && $qtyChanged && !$orderOp->isCompleted()) {
                $this->autoCompleteIfTargetReached($order, $orderOp, $schedOp, $newLog, $userId);
            }

            $recalculation = $this->recalculateFromLogs($orderOp);

            return [
                'original_log'  => $lockedLog->fresh(),
                'log'           => $newLog->fresh(),
                'recalculation' => $recalculation,
            ];
        });
    }

    /**
     * Split an active output time log (progress_logged or completed) into 2+ chronological entries
     * within its exact [windowStart, occurred_at] span without changing total time or total quantity.
     *
     * @param  array<int, array{occurred_at: string|Carbon, quantity_produced: float|int|string}>  $splits
     * @return array<string, mixed>
     */
    public function splitOutputLog(
        ProductionOperationTimeLog $log,
        array $splits,
        ?string $remarks,
        int $userId
    ): array {
        if (!in_array($log->event_type, [
            ProductionOperationTimeLog::EVENT_PROGRESS_LOGGED,
            ProductionOperationTimeLog::EVENT_COMPLETED,
        ], true)) {
            throw new InvalidArgumentException('Only Progress Logged or Completed entries can be split.');
        }

        if (count($splits) < 2) {
            throw new InvalidArgumentException('At least 2 split parts are required.');
        }

        return DB::transaction(function () use ($log, $splits, $remarks, $userId): array {
            $lockedLog = ProductionOperationTimeLog::withoutGlobalScopes()
                ->lockForUpdate()
                ->findOrFail($log->id);

            if (!$lockedLog->is_active) {
                throw new InvalidArgumentException('This time log entry has already been superseded.');
            }

            $orderOp = ProductionOrderOperation::withoutGlobalScopes()
                ->lockForUpdate()
                ->findOrFail($lockedLog->production_order_operation_id);

            $schedOp = ProductionScheduleOperation::withoutGlobalScopes()
                ->where('production_order_operation_id', $orderOp->id)
                ->lockForUpdate()
                ->first();

            $order = ProductionOrder::withoutGlobalScopes()->findOrFail($orderOp->production_order_id);
            if (!$this->canAdjustOrder($order)) {
                throw new InvalidArgumentException('Cannot split time logs for a closed or cancelled production order.');
            }

            $activeLogs = ProductionOperationTimeLog::withoutGlobalScopes()
                ->where('tenant_id', $lockedLog->tenant_id)
                ->where('production_order_operation_id', $orderOp->id)
                ->where('is_active', true)
                ->orderBy('occurred_at')
                ->orderBy('id')
                ->get();

            [$opStart] = $this->resolveOperationBoundaries($orderOp, $schedOp, $activeLogs);
            if ($opStart === null || !$lockedLog->occurred_at) {
                throw new InvalidArgumentException('Cannot determine operation window for splitting.');
            }

            $outputLogs = $activeLogs
                ->whereIn('event_type', [
                    ProductionOperationTimeLog::EVENT_PROGRESS_LOGGED,
                    ProductionOperationTimeLog::EVENT_COMPLETED,
                ])
                ->values();
            $pos = $outputLogs->search(fn (ProductionOperationTimeLog $item) => (int) $item->id === (int) $lockedLog->id);
            $prevOutput = ($pos !== false && $pos > 0) ? $outputLogs->get($pos - 1) : null;

            $windowStart = $prevOutput?->occurred_at ? Carbon::parse($prevOutput->occurred_at) : $opStart;
            $windowEnd = Carbon::parse($lockedLog->occurred_at);
            if ($windowEnd->lte($windowStart)) {
                throw new InvalidArgumentException('This entry has no positive time span to split.');
            }

            $normalized = [];
            $prevTs = $windowStart;
            $qtySum = 0.0;
            $lastIndex = count($splits) - 1;

            foreach (array_values($splits) as $idx => $part) {
                $ts = Carbon::parse($part['occurred_at']);
                $qty = (float) ($part['quantity_produced'] ?? 0);

                if ($qty < 0) {
                    throw new InvalidArgumentException('Split quantities cannot be negative.');
                }
                if ($ts->lte($prevTs)) {
                    throw new InvalidArgumentException(
                        "Split #" . ($idx + 1) . " timestamp ({$ts->format('d/m/Y H:i:s')}) must be strictly after {$prevTs->format('d/m/Y H:i:s')}."
                    );
                }
                if ($idx < $lastIndex && $ts->gte($windowEnd)) {
                    throw new InvalidArgumentException(
                        "Split #" . ($idx + 1) . " timestamp must be earlier than {$windowEnd->format('d/m/Y H:i:s')}."
                    );
                }
                if ($idx === $lastIndex && $ts->timestamp !== $windowEnd->timestamp) {
                    $ts = $windowEnd->copy();
                }

                $normalized[] = ['ts' => $ts, 'qty' => $qty];
                $prevTs = $ts;
                $qtySum += $qty;
            }

            $origQty = (float) $lockedLog->quantity_produced;
            if (abs($qtySum - $origQty) > 0.0001) {
                throw new InvalidArgumentException(
                    "Split quantities ({$qtySum}) must equal the original entry quantity ({$origQty})."
                );
            }

            // Locate linked ProductionOrderProgressLog and split it in place (part 0 keeps original ID)
            $progressLogs = ProductionOrderProgressLog::withoutGlobalScopes()
                ->where('operation_id', $orderOp->id)
                ->orderBy('recorded_at')
                ->orderBy('id')
                ->get();

            $matchedPLog = $progressLogs
                ->sortBy(function (ProductionOrderProgressLog $pLog) use ($windowEnd, $origQty): array {
                    $dtDiff = abs(($pLog->recorded_at ? Carbon::parse($pLog->recorded_at)->timestamp : $windowEnd->timestamp) - $windowEnd->timestamp);
                    $qtyPenalty = abs((float) $pLog->quantity_produced - $origQty) < 0.0001 ? 0 : 1;
                    return [$dtDiff, $qtyPenalty, (int) $pLog->id];
                })
                ->first();

            $cleanRemarks = trim((string) $remarks);
            $splitCount = count($normalized);

            if ($matchedPLog) {
                $firstPart = $normalized[0];
                $matchedPLog->quantity_produced = $firstPart['qty'];
                $matchedPLog->recorded_at = $firstPart['ts'];
                $matchedPLog->stop_time = $firstPart['ts'];
                if ($cleanRemarks !== '') {
                    $matchedPLog->remarks = $cleanRemarks;
                }
                $matchedPLog->save();

                for ($i = 1; $i < $splitCount; $i++) {
                    $p = $normalized[$i];
                    ProductionOrderProgressLog::create([
                        'tenant_id'            => $matchedPLog->tenant_id,
                        'company_id'           => $matchedPLog->company_id,
                        'branch_id'            => $matchedPLog->branch_id,
                        'production_order_id'  => $matchedPLog->production_order_id,
                        'production_batch_id'  => $matchedPLog->production_batch_id,
                        'operation_id'         => $matchedPLog->operation_id,
                        'quantity_produced'    => $p['qty'],
                        'quantity_rejected'    => 0,
                        'quantity_scrapped'    => 0,
                        'setup_minutes_logged' => 0,
                        'run_minutes_logged'   => 0,
                        'recorded_by'          => $matchedPLog->recorded_by,
                        'recorded_at'          => $p['ts'],
                        'machine_id'           => $matchedPLog->machine_id,
                        'start_time'           => $matchedPLog->start_time,
                        'stop_time'            => $p['ts'],
                        'remarks'              => $cleanRemarks !== '' ? $cleanRemarks : $matchedPLog->remarks,
                    ]);
                }
            }

            $this->assertChronologicalQcConsistency($orderOp);

            $now = now();
            $rootId = $lockedLog->root_log_id ?? $lockedLog->id;
            $createdLogs = [];

            foreach ($normalized as $i => $p) {
                $isLast = ($i === $lastIndex);
                $partEventType = $isLast ? $lockedLog->event_type : ProductionOperationTimeLog::EVENT_PROGRESS_LOGGED;
                $resolvedShiftId = ($schedOp ? $this->shiftContextService->resolveActiveShift($schedOp, $p['ts'])?->id : null)
                    ?? $lockedLog->shift_id;

                $partNote = "Split " . ($i + 1) . "/{$splitCount} from {$windowEnd->format('d/m/Y H:i:s')}";
                $partRemarks = $cleanRemarks !== '' ? "{$cleanRemarks} ({$partNote})" : $partNote;

                $createdLogs[] = ProductionOperationTimeLog::create([
                    'root_log_id'                      => $rootId,
                    'parent_log_id'                    => $lockedLog->id,
                    'superseded_by_log_id'             => null,
                    'tenant_id'                        => $lockedLog->tenant_id,
                    'production_order_id'              => $lockedLog->production_order_id,
                    'production_order_operation_id'    => $lockedLog->production_order_operation_id,
                    'production_schedule_operation_id' => $lockedLog->production_schedule_operation_id,
                    'production_wip_id'                => $lockedLog->production_wip_id,
                    'machine_id'                       => $lockedLog->machine_id,
                    'operator_id'                      => $lockedLog->operator_id,
                    'shift_id'                         => $resolvedShiftId,
                    'event_type'                       => $partEventType,
                    'source_category'                  => ProductionOperationTimeLog::SOURCE_MANUAL_ENTRY,
                    'occurred_at'                      => $p['ts'],
                    'previous_occurred_at'             => $lockedLog->occurred_at,
                    'logged_at'                        => $now,
                    'duration_seconds'                 => null,
                    'quantity_produced'                => $p['qty'],
                    'is_overtime'                      => $lockedLog->is_overtime,
                    'remarks'                          => $partRemarks,
                    'created_by'                       => $userId,
                    'is_active'                        => true,
                ]);
            }

            $lockedLog->is_active = false;
            $lockedLog->superseded_by_log_id = $createdLogs[0]->id;
            $lockedLog->save();

            $recalculation = $this->recalculateFromLogs($orderOp);

            return [
                'original_log'  => $lockedLog->fresh(),
                'split_logs'    => $createdLogs,
                'recalculation' => $recalculation,
            ];
        });
    }

    /**
     * Build a map of full revision history chains keyed by active log ID.
     *
     * @param  Collection<int, ProductionOperationTimeLog>  $activeLogs
     * @return array<int, array<int, array<string, mixed>>>
     */
    public function getRevisionHistoryMap(Collection $activeLogs): array
    {
        $rootIds = $activeLogs
            ->map(fn (ProductionOperationTimeLog $l) => (int) ($l->root_log_id ?? $l->id))
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        if (empty($rootIds)) {
            return [];
        }

        $chainRows = ProductionOperationTimeLog::withoutGlobalScopes()
            ->with(['creator', 'operator'])
            ->where(function ($q) use ($rootIds) {
                $q->whereIn('id', $rootIds)->orWhereIn('root_log_id', $rootIds);
            })
            ->orderBy('id')
            ->get();

        $byRoot = [];
        foreach ($chainRows as $row) {
            $rootId = (int) ($row->root_log_id ?? $row->id);
            $byRoot[$rootId][] = [
                'id'                   => (int) $row->id,
                'is_original'          => $row->parent_log_id === null,
                'is_active'            => (bool) $row->is_active,
                'event_type'           => $row->event_type,
                'source_category'      => $row->source_category,
                'occurred_at'          => $row->occurred_at?->format('d/m/Y H:i:s'),
                'previous_occurred_at' => $row->previous_occurred_at?->format('d/m/Y H:i:s'),
                'logged_at'            => ($row->logged_at ?? $row->created_at)?->format('d/m/Y H:i:s'),
                'duration_seconds'     => $row->duration_seconds,
                'quantity_produced'    => (float) $row->quantity_produced,
                'by_name'              => $row->creator?->name ?? $row->operator?->name ?? 'System',
                'remarks'              => $row->remarks,
            ];
        }

        $result = [];
        foreach ($activeLogs as $active) {
            $rootId = (int) ($active->root_log_id ?? $active->id);
            $chain = $byRoot[$rootId] ?? [];
            if (count($chain) > 1) {
                $result[(int) $active->id] = $chain;
            }
        }

        return $result;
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
            $hasStartedTimeLog = $logs->contains('event_type', ProductionOperationTimeLog::EVENT_STARTED);

            $progressLogs = ProductionOrderProgressLog::withoutGlobalScopes()
                ->where('operation_id', $lockedOrderOp->id)
                ->orderBy('recorded_at')
                ->orderBy('id')
                ->get();

            if ($progressLogs->isNotEmpty() && ($hasStartedTimeLog || $schedOp?->actual_start)) {
                // Recompute exact active minutes per progress log window directly from timeline intervals
                $outputLogs = $logs
                    ->whereIn('event_type', [
                        ProductionOperationTimeLog::EVENT_PROGRESS_LOGGED,
                        ProductionOperationTimeLog::EVENT_COMPLETED,
                    ])
                    ->sortBy('occurred_at')
                    ->values();

                $prevCheckpoint = $opStart;
                $newTotalMinutes = 0.0;
                $pCount = $progressLogs->count();
                $usedOutputLogIds = [];

                foreach ($progressLogs as $idx => $pLog) {
                    $logEnd = Carbon::parse($pLog->recorded_at);
                    if ($isCompleted && $idx === $pCount - 1 && $opEnd->gt($logEnd)) {
                        $logEnd = $opEnd;
                    }

                    $activeInWin = 0;
                    if ($logEnd->gt($prevCheckpoint)) {
                        $pausedInWin = $this->sumIntervalsSeconds($allIntervals, $prevCheckpoint, $logEnd);
                        $activeInWin = max(0, $logEnd->timestamp - $prevCheckpoint->timestamp - $pausedInWin);
                        $prevCheckpoint = $logEnd;
                    }

                    $exactMinutes = round($activeInWin / 60, 2);
                    $newTotalMinutes += $exactMinutes;

                    if (abs((float) $pLog->run_minutes_logged - $exactMinutes) >= 0.005) {
                        $pLog->run_minutes_logged = $exactMinutes;
                        $pLog->save();
                    }

                    // Sync duration_seconds on matching active output time log row
                    $matchedOut = $outputLogs
                        ->reject(fn (ProductionOperationTimeLog $ol) => in_array((int) $ol->id, $usedOutputLogIds, true))
                        ->sortBy(fn (ProductionOperationTimeLog $ol) => abs($ol->occurred_at->timestamp - Carbon::parse($pLog->recorded_at)->timestamp))
                        ->first();
                    if ($matchedOut) {
                        $usedOutputLogIds[] = (int) $matchedOut->id;
                        if ((int) ($matchedOut->duration_seconds ?? -1) !== $activeInWin) {
                            $matchedOut->duration_seconds = $activeInWin;
                            $matchedOut->save();
                        }
                    }
                }

                $newTotalMinutes = round($newTotalMinutes, 2);
                if (abs($oldProcessingMinutes - $newTotalMinutes) >= 0.005) {
                    $lockedOrderOp->processing_time_actual = $newTotalMinutes;
                    $lockedOrderOp->save();
                    $this->syncWipCostsForOperationDelta($lockedOrderOp, $oldProcessingMinutes, $newTotalMinutes, $schedOp);
                }
            } elseif ($oldProcessingMinutes > 0) {
                $scaleRatio = null;

                if ($isCompleted) {
                    if ($closedPausedSeconds !== $oldAccumulatedPaused) {
                        $oldActiveSeconds = max(0, $totalSpanSeconds - $oldAccumulatedPaused);
                        $newActiveSeconds = max(0, $totalSpanSeconds - $closedPausedSeconds);

                        if ($oldActiveSeconds > 0) {
                            $scaleRatio = $newActiveSeconds / $oldActiveSeconds;
                        } else {
                            $newProcessingMinutes = round($newActiveSeconds / 60, 2);
                            $lockedOrderOp->processing_time_actual = $newProcessingMinutes;
                            $lockedOrderOp->save();
                            $this->syncWipCostsForOperationDelta($lockedOrderOp, $oldProcessingMinutes, $newProcessingMinutes, $schedOp);
                        }
                    }
                } else {
                    $lastRecordedAt = $progressLogs->max('recorded_at');

                    if ($lastRecordedAt) {
                        $refEnd = Carbon::parse($lastRecordedAt);
                        if ($refEnd->gt($opStart)) {
                            $spanToRef = max(0, $refEnd->timestamp - $opStart->timestamp);
                            $newPausedBeforeRef = $this->sumIntervalsSeconds($allIntervals, $opStart, $refEnd);
                            $oldPausedBeforeRef = $previousPausedBeforeProgressLog ?? min($oldAccumulatedPaused, $newPausedBeforeRef);

                            if ($newPausedBeforeRef !== $oldPausedBeforeRef) {
                                $oldActiveRef = max(0, $spanToRef - $oldPausedBeforeRef);
                                $newActiveRef = max(0, $spanToRef - $newPausedBeforeRef);

                                if ($oldActiveRef > 0) {
                                    $scaleRatio = $newActiveRef / $oldActiveRef;
                                } else {
                                    $newProcessingMinutes = round($newActiveRef / 60, 2);
                                    $lockedOrderOp->processing_time_actual = $newProcessingMinutes;
                                    $lockedOrderOp->save();
                                    $this->syncWipCostsForOperationDelta($lockedOrderOp, $oldProcessingMinutes, $newProcessingMinutes, $schedOp);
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
                    $this->syncWipCostsForOperationDelta($lockedOrderOp, $oldProcessingMinutes, $newProcessingMinutes, $schedOp);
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
        $autoPausedCount = $this->processExpiredAutoPauses($tenantId);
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
            $timers[(int) $schedOp->id] = [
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
            'server_time'       => $now->toIso8601String(),
            'auto_paused_count' => $autoPausedCount,
            'timers'            => $timers,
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
     * Turn a chronologically sorted list of lifecycle events into active [start, end] running slices.
     * Paused intervals are excluded so another order may use the same machine during a pause.
     *
     * @param  array<int, array{event_type: string, occurred_at: Carbon}>  $events
     * @return array<int, array{0: Carbon, 1: Carbon}>
     */
    private function collectActiveRunIntervals(array $events, Carbon $fallbackEnd): array
    {
        $startTypes = [
            ProductionOperationTimeLog::EVENT_STARTED,
            ProductionOperationTimeLog::EVENT_RESUMED,
            ProductionOperationTimeLog::EVENT_MANUAL_RESUME,
        ];
        $stopTypes = [
            ProductionOperationTimeLog::EVENT_PAUSED,
            ProductionOperationTimeLog::EVENT_AUTO_PAUSED,
            ProductionOperationTimeLog::EVENT_MANUAL_PAUSE,
            ProductionOperationTimeLog::EVENT_COMPLETED,
        ];

        $intervals = [];
        $openStart = null;

        foreach ($events as $event) {
            $type = $event['event_type'];
            $ts = $event['occurred_at'];
            if (in_array($type, $startTypes, true)) {
                if ($openStart === null) {
                    $openStart = $ts;
                }
            } elseif (in_array($type, $stopTypes, true)) {
                if ($openStart !== null && $ts->gt($openStart)) {
                    $intervals[] = [$openStart, $ts];
                }
                $openStart = null;
            }
        }

        if ($openStart !== null && $fallbackEnd->gt($openStart)) {
            $intervals[] = [$openStart, $fallbackEnd];
        }

        return $intervals;
    }

    /**
     * Ensure none of the candidate active run intervals overlap another operation's active run
     * on the same machine.
     *
     * @param  array<int, array{0: Carbon, 1: Carbon}>  $candidateIntervals
     * @param  array<int, string>  $lifecycleTypes
     */
    private function assertNoMachineRunOverlap(
        int $tenantId,
        int $machineId,
        int $excludeOrderOpId,
        array $candidateIntervals,
        array $lifecycleTypes
    ): void {
        if (empty($candidateIntervals)) {
            return;
        }

        $otherLogs = ProductionOperationTimeLog::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('machine_id', $machineId)
            ->where('production_order_operation_id', '!=', $excludeOrderOpId)
            ->where('is_active', true)
            ->whereIn('event_type', $lifecycleTypes)
            ->with(['order:id,order_number', 'orderOperation:id,operation_number,name'])
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->get()
            ->groupBy('production_order_operation_id');

        $now = now();

        foreach ($otherLogs as $logsForOp) {
            $events = $logsForOp->map(fn (ProductionOperationTimeLog $l) => [
                'event_type'  => $l->event_type,
                'occurred_at' => $l->occurred_at?->copy(),
            ])->filter(fn ($e) => $e['occurred_at'] !== null)->values()->all();

            $otherIntervals = $this->collectActiveRunIntervals($events, $now);
            if (empty($otherIntervals)) {
                continue;
            }

            $sample = $logsForOp->first();
            $orderNo = $sample?->order?->order_number ?? ('Order #' . $sample?->production_order_id);
            $opLabel = $sample?->orderOperation?->operation_number ?? $sample?->orderOperation?->name ?? ('OP #' . $sample?->production_order_operation_id);

            foreach ($candidateIntervals as [$cStart, $cEnd]) {
                foreach ($otherIntervals as [$oStart, $oEnd]) {
                    if ($cStart->lt($oEnd) && $cEnd->gt($oStart)) {
                        throw new InvalidArgumentException(
                            "Machine time conflict: overlaps {$orderNo} ({$opLabel}) running from {$oStart->format('d/m/Y H:i:s')} to {$oEnd->format('d/m/Y H:i:s')}."
                        );
                    }
                }
            }
        }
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

    private function syncProgressLogFromAdjustment(
        ProductionOrder $order,
        ProductionOrderOperation $orderOp,
        ?ProductionScheduleOperation $schedOp,
        ?Carbon $oldOccurredAt,
        Carbon $newOccurredAt,
        float $oldQty,
        float $newQty,
        bool $qtyChanged,
        int $userId
    ): void {
        $progressLogs = ProductionOrderProgressLog::withoutGlobalScopes()
            ->where('operation_id', $orderOp->id)
            ->orderBy('recorded_at')
            ->orderBy('id')
            ->get();

        if ($progressLogs->isEmpty()) {
            return;
        }

        // Match the progress log closest in time (tie-breaking on matching quantity)
        $targetTs = $oldOccurredAt?->timestamp ?? $newOccurredAt->timestamp;
        $matched = $progressLogs
            ->sortBy(function (ProductionOrderProgressLog $pLog) use ($targetTs, $oldQty): array {
                $dtDiff = abs(($pLog->recorded_at ? Carbon::parse($pLog->recorded_at)->timestamp : $targetTs) - $targetTs);
                $qtyExactPenalty = abs((float) $pLog->quantity_produced - $oldQty) < 0.0001 ? 0 : 1;
                return [$dtDiff, $qtyExactPenalty, (int) $pLog->id];
            })
            ->first();

        if (!$matched) {
            return;
        }

        $isQcRequired = (bool) ($orderOp->quality_required || ($orderOp->routingOperation?->quality_required ?? false));

        if ($qtyChanged) {
            $qtyDelta = $newQty - (float) $matched->quantity_produced;
            $totalLoggedAfter = (float) $progressLogs->sum('quantity_produced') + $qtyDelta;

            $this->assertQuantityEditableForOperation($order, $orderOp, $totalLoggedAfter);

            if ($qtyDelta > 0.0001) {
                $plannedQty = (float) ($orderOp->target_produced_qty > 0 ? $orderOp->target_produced_qty : ($order->quantity_ordered ?? 1.0));
                $limitPercent = (float) ($order->tenant?->settings['overproduction_limit_percentage'] ?? 20.0);
                $maxAllowed = $plannedQty * (1 + $limitPercent / 100);

                if ($totalLoggedAfter > ($maxAllowed + 0.0001)) {
                    throw new InvalidArgumentException("Updated quantity exceeds the allowed overproduction limit of {$limitPercent}% (Max allowed: {$maxAllowed} units).");
                }

                $availableWip = app(ProductionWipService::class)->getAvailableInputWip($orderOp, $matched->production_batch_id);
                if ($qtyDelta > ($availableWip + 0.0001)) {
                    throw new InvalidArgumentException("Cannot increase quantity by {$qtyDelta}: exceeds available input WIP of {$availableWip} units.");
                }
            }

            $matched->quantity_produced = $newQty;
            $matched->recorded_at = $newOccurredAt;
            $matched->stop_time = $newOccurredAt;
            $matched->save();

            $this->assertChronologicalQcConsistency($orderOp);

            $newSumLogged = (float) ProductionOrderProgressLog::withoutGlobalScopes()
                ->where('operation_id', $orderOp->id)
                ->sum('quantity_produced');

            if (!$isQcRequired) {
                $orderOp->quantity_produced = $newSumLogged;
                $orderOp->save();
                app(ProductionOrderService::class)->syncProducedQuantity($order->fresh());

                // Sync final FG WIP quantity if applicable
                $wipId = $this->resolveWipId($orderOp, $schedOp);
                if ($wipId) {
                    $wip = ProductionWip::withoutGlobalScopes()->lockForUpdate()->find($wipId);
                    $finalFgOp = ProductionOrderOperation::withoutGlobalScopes()
                        ->where('tenant_id', $orderOp->tenant_id)
                        ->where('production_order_id', $orderOp->production_order_id)
                        ->where(function ($q) use ($order) {
                            $q->where('source_product_id', $order->product_id)->orWhereNull('source_product_id');
                        })
                        ->where('is_intermediate', false)
                        ->orderBy('sequence', 'desc')
                        ->first();
                    if ($wip && $finalFgOp && (int) $finalFgOp->id === (int) $orderOp->id) {
                        $wip->completed_quantity = max(0.0, (float) $wip->completed_quantity + $qtyDelta);
                        $wip->available_quantity = $wip->completed_quantity;
                        $wip->updated_by = $userId;
                        $wip->save();
                    }
                }
            } else {
                // Pending QC ops track cumulative logged total on order header for final FG op
                app(ProductionOrderService::class)->syncProducedQuantity($order->fresh());
            }

            app(ProductionWipService::class)->evaluateAndExecuteWipTransfers($orderOp->id, $userId);
        } elseif ($oldOccurredAt && $oldOccurredAt->timestamp !== $newOccurredAt->timestamp) {
            $matched->recorded_at = $newOccurredAt;
            $matched->stop_time = $newOccurredAt;
            $matched->save();

            $this->assertChronologicalQcConsistency($orderOp);
        }
    }

    /**
     * Lock quantity edits once a dependent downstream operation has started or FG has been received below the new total.
     */
    private function assertQuantityEditableForOperation(
        ProductionOrder $order,
        ProductionOrderOperation $orderOp,
        float $newTotalLogged
    ): void {
        $orderOp->loadMissing('successorDependencies.scheduleOperation');
        $successorIds = $orderOp->successorDependencies->pluck('id')->map(fn ($id) => (int) $id)->all();

        $directSuccessors = ProductionOrderOperation::withoutGlobalScopes()
            ->with('scheduleOperation')
            ->where('tenant_id', $orderOp->tenant_id)
            ->where('production_order_id', $orderOp->production_order_id)
            ->where('id', '!=', $orderOp->id)
            ->where(function ($q) use ($orderOp, $successorIds) {
                $q->where('previous_operation_id', $orderOp->id);
                if (!empty($successorIds)) {
                    $q->orWhereIn('id', $successorIds);
                }
                if (!$orderOp->is_parallel) {
                    $q->orWhere(function ($seqQ) use ($orderOp) {
                        $seqQ->where('sequence', '>', $orderOp->sequence)
                            ->where('is_parallel', false);
                        if ($orderOp->source_product_id) {
                            $seqQ->where('source_product_id', $orderOp->source_product_id);
                        } else {
                            $seqQ->whereNull('source_product_id');
                        }
                    });
                }
            })
            ->get();

        $startedDependent = $directSuccessors->first(function (ProductionOrderOperation $dep): bool {
            $schedStatus = $dep->scheduleOperation?->status;
            return $dep->actual_start_time !== null
                || (float) $dep->quantity_produced > 0
                || in_array($dep->status, [
                    ProductionOrderOperation::STATUS_RUNNING,
                    ProductionOrderOperation::STATUS_PAUSED,
                    ProductionOrderOperation::STATUS_COMPLETED,
                ], true)
                || in_array($schedStatus, [
                    ProductionScheduleOperation::STATUS_RUNNING,
                    ProductionScheduleOperation::STATUS_PAUSED,
                    ProductionScheduleOperation::STATUS_COMPLETED,
                ], true);
        });

        if ($startedDependent) {
            throw new InvalidArgumentException(
                "Produced quantity cannot be modified after dependent operation [{$startedDependent->operation_number} · {$startedDependent->name}] has started. You may still split entries or adjust timestamps."
            );
        }

        if ($directSuccessors->isEmpty()) {
            $receivedQty = (float) \App\Domains\Production\Models\ProductionOrderReceipt::withoutGlobalScopes()
                ->where('tenant_id', $order->tenant_id)
                ->where('production_order_id', $order->id)
                ->sum('quantity_received');

            if ($receivedQty > 0.0001 && $newTotalLogged + 0.0001 < $receivedQty) {
                throw new InvalidArgumentException(
                    "Produced quantity ({$newTotalLogged}) cannot be less than already-received Finished Goods ({$receivedQty})."
                );
            }
        }
    }

    /**
     * Ensure at every QC inspection timestamp t_qc, cumulative produced output up to t_qc >= cumulative QC inspected up to t_qc.
     */
    private function assertChronologicalQcConsistency(ProductionOrderOperation $orderOp): void
    {
        $inspections = \App\Domains\Production\Models\ProductionQualityInspection::withoutGlobalScopes()
            ->where('tenant_id', $orderOp->tenant_id)
            ->where('production_order_operation_id', $orderOp->id)
            ->whereRaw('COALESCE(inspected_quantity, passed_qty + failed_qty, 0) > 0')
            ->get();

        if ($inspections->isEmpty()) {
            return;
        }

        $timelineInspections = $inspections
            ->map(function ($insp): array {
                $ts = $insp->inspected_at ?? $insp->audited_at ?? $insp->updated_at ?? $insp->created_at;
                $qty = (float) ($insp->inspected_quantity ?? ((float) $insp->passed_qty + (float) $insp->failed_qty));
                return ['ts' => Carbon::parse($ts), 'qty' => $qty];
            })
            ->sortBy(fn (array $item) => $item['ts']->timestamp)
            ->values();

        $progressLogs = ProductionOrderProgressLog::withoutGlobalScopes()
            ->where('operation_id', $orderOp->id)
            ->get(['quantity_produced', 'recorded_at']);

        $cumInspected = 0.0;
        foreach ($timelineInspections as $insp) {
            $cumInspected += $insp['qty'];
            $tQc = $insp['ts'];

            $cumProduced = (float) $progressLogs
                ->filter(fn ($pLog) => $pLog->recorded_at && Carbon::parse($pLog->recorded_at)->lte($tQc))
                ->sum('quantity_produced');

            if ($cumProduced + 0.0001 < $cumInspected) {
                $fmt = fn (float $v): string => rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.') ?: '0';
                throw new InvalidArgumentException(
                    "At {$tQc->format('d/m/Y H:i:s')}, {$fmt($cumInspected)} unit(s) were already QC-inspected, so cumulative produced output up to that time ({$fmt($cumProduced)}) cannot be less than {$fmt($cumInspected)}."
                );
            }
        }
    }

    private function syncDowntimeTimestampsForAdjustment(
        ProductionOrderOperation $orderOp,
        string $eventType,
        Carbon $oldOccurredAt,
        Carbon $newOccurredAt
    ): void {
        $isPauseEvent = in_array($eventType, [
            ProductionOperationTimeLog::EVENT_PAUSED,
            ProductionOperationTimeLog::EVENT_AUTO_PAUSED,
        ], true);
        $isResumeEvent = $eventType === ProductionOperationTimeLog::EVENT_RESUMED;

        if (!$isPauseEvent && !$isResumeEvent) {
            return;
        }

        $downtimes = ProductionMachineDowntime::withoutGlobalScopes()
            ->where('tenant_id', $orderOp->tenant_id)
            ->where('production_order_operation_id', $orderOp->id)
            ->where('category', 'Operator Pause')
            ->get();

        if ($downtimes->isEmpty()) {
            return;
        }

        $targetColumn = $isPauseEvent ? 'start_time' : 'end_time';
        $matched = $downtimes
            ->filter(fn (ProductionMachineDowntime $dt) => $dt->{$targetColumn} !== null)
            ->sortBy(fn (ProductionMachineDowntime $dt) => abs(Carbon::parse($dt->{$targetColumn})->timestamp - $oldOccurredAt->timestamp))
            ->first();

        if (!$matched) {
            return;
        }

        if (abs(Carbon::parse($matched->{$targetColumn})->timestamp - $oldOccurredAt->timestamp) > 300) {
            return;
        }

        $matched->{$targetColumn} = $newOccurredAt;
        if ($matched->start_time && $matched->end_time) {
            $matched->duration_minutes = max(0.0, round(
                Carbon::parse($matched->start_time)->diffInSeconds(Carbon::parse($matched->end_time)) / 60.0,
                2
            ));
        }
        $matched->save();
    }

    private function autoCompleteIfTargetReached(
        ProductionOrder $order,
        ProductionOrderOperation $orderOp,
        ?ProductionScheduleOperation $schedOp,
        ProductionOperationTimeLog $triggerLog,
        int $userId
    ): void {
        $targetQty = (float) ($orderOp->target_produced_qty > 0 ? $orderOp->target_produced_qty : ($order->quantity_ordered ?? 0));
        if ($targetQty <= 0) {
            return;
        }

        $isQcRequired = (bool) ($orderOp->quality_required || ($orderOp->routingOperation?->quality_required ?? false));
        $goodTotal = (float) $orderOp->quantity_produced;
        if ($goodTotal < ($targetQty - 0.0001)) {
            return;
        }

        if ($isQcRequired) {
            $pendingQc = app(MesExecutionService::class)->getPendingQcQuantity($orderOp->id);
            $passedInspections = \App\Domains\Production\Models\ProductionQualityInspection::withoutGlobalScopes()
                ->where('tenant_id', $orderOp->tenant_id)
                ->where('production_order_id', $orderOp->production_order_id)
                ->where('production_order_operation_id', $orderOp->id)
                ->where('status', 'approved')
                ->whereIn('result', ['passed', 'partially_passed'])
                ->exists();
            if ($pendingQc > 0.0001 || !$passedInspections) {
                return;
            }
        }

        $completeAt = $triggerLog->occurred_at ?? now();
        $orderOp->status = ProductionOrderOperation::STATUS_COMPLETED;
        $orderOp->actual_end_time = $completeAt;
        $orderOp->save();

        if ($schedOp) {
            $openPaused = ($schedOp->isPaused() && $schedOp->last_paused_at && $completeAt->gt($schedOp->last_paused_at))
                ? ($completeAt->timestamp - $schedOp->last_paused_at->timestamp)
                : 0;

            $schedOp->update([
                'status'                      => ProductionScheduleOperation::STATUS_COMPLETED,
                'actual_finish'               => $completeAt,
                'accumulated_paused_seconds'  => ($schedOp->accumulated_paused_seconds ?? 0) + $openPaused,
                'last_paused_at'              => null,
                'auto_pause_at'               => null,
                'shift_warning_snoozed_until' => null,
            ]);

            if ($triggerLog->event_type !== ProductionOperationTimeLog::EVENT_COMPLETED) {
                $this->recordEvent($orderOp, ProductionOperationTimeLog::EVENT_COMPLETED, [
                    'schedule_operation' => $schedOp,
                    'operator_id'        => $triggerLog->operator_id ?? $userId,
                    'shift_id'           => $triggerLog->shift_id,
                    'source_category'    => ProductionOperationTimeLog::SOURCE_MANUAL_ENTRY,
                    'occurred_at'        => $completeAt,
                    'logged_at'          => now(),
                    'duration_seconds'   => 0,
                    'quantity_produced'  => 0,
                    'remarks'            => 'Auto-completed after target quantity reached via log adjustment',
                    'created_by'         => $userId,
                ]);
            }

            $machineId = $schedOp->machine_id;
            if ($machineId) {
                $activeDowntime = ProductionMachineDowntime::withoutGlobalScopes()
                    ->where('tenant_id', $orderOp->tenant_id)
                    ->where('machine_id', $machineId)
                    ->where('production_order_operation_id', $orderOp->id)
                    ->where('status', ProductionMachineDowntime::STATUS_OPEN)
                    ->first();
                if ($activeDowntime) {
                    app(DowntimeService::class)->endDowntime(
                        (int) $orderOp->tenant_id,
                        $activeDowntime->id,
                        $userId,
                        'Operation Completed',
                        'Idle',
                        $completeAt
                    );
                } else {
                    app(MachineStateService::class)->transitionState(
                        (int) $orderOp->tenant_id,
                        $machineId,
                        'Idle',
                        'Operation Completed',
                        $userId
                    );
                }
            }

            $allDone = !ProductionScheduleOperation::withoutGlobalScopes()
                ->where('production_schedule_id', $schedOp->production_schedule_id)
                ->whereNotIn('status', [
                    ProductionScheduleOperation::STATUS_COMPLETED,
                    ProductionScheduleOperation::STATUS_SKIPPED,
                    ProductionScheduleOperation::STATUS_CANCELLED,
                ])
                ->exists();
            if ($allDone && $schedOp->schedule) {
                $schedOp->schedule->update([
                    'status'       => ProductionSchedule::STATUS_COMPLETED,
                    'completed_at' => $completeAt,
                    'completed_by' => $userId,
                ]);
                if ($order->isInProgress()) {
                    $order->status = ProductionOrder::STATUS_COMPLETED;
                    $order->actual_end_date = $completeAt;
                    $order->completed_by = $userId;
                    $order->completed_at = $completeAt;
                    $order->save();
                }
            }
        }

        app(ProductionOrderService::class)->reconcileOperationReadiness($orderOp->production_order_id);
    }

    private function syncWipCostsForOperationDelta(
        ProductionOrderOperation $orderOp,
        float $oldMinutes,
        float $newMinutes,
        ?ProductionScheduleOperation $schedOp
    ): void {
        $minuteDelta = $newMinutes - $oldMinutes;
        if (abs($minuteDelta) < 0.005) {
            return;
        }

        $wipId = $this->resolveWipId($orderOp, $schedOp);
        if (!$wipId) {
            return;
        }

        $wip = ProductionWip::withoutGlobalScopes()->lockForUpdate()->find($wipId);
        if (!$wip || ($wip->order && ($wip->order->isClosed() || $wip->order->isCancelled()))) {
            return;
        }

        $isReworkOp = $orderOp->isRework();
        $orderOp->loadMissing(['workCenter', 'routingOperation']);

        if ($isReworkOp) {
            // Rework ops always use the resource's saved section-snapshot rates captured at rework creation
            $laborRate = (float) ($orderOp->labor_rate_per_minute ?? 0.0);
            $machineRate = (float) ($orderOp->machine_rate_per_minute ?? 0.0);
            $overheadRate = (float) ($orderOp->overhead_rate_per_hour ?? 0.0);
        } else {
            $routingLaborRate = (float) ($orderOp->routingOperation?->labor_cost_rate ?? 0.0);
            if ($routingLaborRate > 0.0) {
                $laborRate = $routingLaborRate;
            } else {
                $resolvedRates = app(ReworkService::class)->resolveLiveResourceRates(
                    (int) $orderOp->tenant_id,
                    $orderOp->work_center_id,
                    $orderOp->machine_id,
                    $orderOp->section_manual_production_id,
                    $orderOp->section_id
                );
                $laborRate = (float) $resolvedRates['labor_rate_per_minute'];
            }
            $machineRate = (float) ($orderOp->routingOperation?->machine_cost_rate ?? 0.0);
            $overheadRate = (float) ($orderOp->workCenter?->calculatedOverheadCostPerHour() ?? 0.0);
        }

        $laborDelta = round($minuteDelta * $laborRate, 4);
        $machineDelta = round($minuteDelta * $machineRate, 4);
        $overheadDelta = round($minuteDelta * ($overheadRate / 60.0), 4);
        $totalDelta = round($laborDelta + $machineDelta + $overheadDelta, 4);

        $wip->labor_cost = max(0.0, round((float) $wip->labor_cost + $laborDelta, 4));
        $wip->machine_cost = max(0.0, round((float) $wip->machine_cost + $machineDelta, 4));
        $wip->overhead_cost = max(0.0, round((float) $wip->overhead_cost + $overheadDelta, 4));
        $wip->total_value = round((float) $wip->labor_cost + (float) $wip->machine_cost + (float) $wip->overhead_cost + (float) $wip->material_cost, 4);
        $wip->save();

        // Sync rework order totals and record delta rework expense adjustment for audit
        if ($isReworkOp && $orderOp->rework_order_id) {
            $rework = \App\Domains\Production\Models\ProductionReworkOrder::lockForUpdate()->find($orderOp->rework_order_id);
            if ($rework) {
                $hourDelta = $minuteDelta / 60.0;
                $rework->actual_cost = max(0.0, round((float) $rework->actual_cost + $totalDelta, 4));
                $rework->labor_hours_actual = max(0.0, round((float) $rework->labor_hours_actual + $hourDelta, 4));
                if ($orderOp->machine_id) {
                    $rework->machine_hours_actual = max(0.0, round((float) $rework->machine_hours_actual + $hourDelta, 4));
                }
                $rework->save();

                $actorId = auth()->id() ?? $rework->created_by;
                $components = [
                    \App\Domains\Production\Models\ProductionCostAdjustment::COMPONENT_LABOR => ['amount' => $laborDelta, 'label' => 'Labor'],
                    \App\Domains\Production\Models\ProductionCostAdjustment::COMPONENT_MACHINE => ['amount' => $machineDelta, 'label' => 'Machine'],
                    \App\Domains\Production\Models\ProductionCostAdjustment::COMPONENT_OVERHEAD => ['amount' => $overheadDelta, 'label' => 'Overhead'],
                ];
                foreach ($components as $component => $cfg) {
                    if (abs($cfg['amount']) > 0.0001) {
                        \App\Domains\Production\Models\ProductionCostAdjustment::create([
                            'tenant_id' => $rework->tenant_id,
                            'production_order_id' => $rework->original_production_order_id,
                            'adjustment_date' => now()->toDateString(),
                            'cost_component' => $component,
                            'category' => \App\Domains\Production\Models\ProductionCostAdjustment::CATEGORY_REWORK_EXPENSE,
                            'description' => "Rework {$cfg['label']} Time-Log Adjustment ({$rework->rework_number})",
                            'amount' => $cfg['amount'],
                            'status' => 'recorded',
                            'notes' => "Minute delta: {$minuteDelta} min on rework op {$orderOp->operation_number} (saved section snapshot rates).",
                            'created_by' => $actorId,
                            'updated_by' => $actorId,
                        ]);
                    }
                }
            }
        }

        // Update latest WIP progress transaction cost_added / cost_after for consistency
        $latestTx = ProductionWipTransaction::withoutGlobalScopes()
            ->where('wip_id', $wip->id)
            ->where('from_operation_id', $orderOp->routing_operation_id)
            ->whereIn('transaction_type', ['progress_logged', 'operation_completed'])
            ->orderByDesc('id')
            ->first();
        if ($latestTx) {
            $txDelta = $laborDelta + $machineDelta + $overheadDelta;
            $latestTx->cost_added = max(0.0, round((float) $latestTx->cost_added + $txDelta, 4));
            $latestTx->cost_after = max(0.0, round((float) $latestTx->cost_before + (float) $latestTx->cost_added, 4));
            $latestTx->save();
        }
    }
}
