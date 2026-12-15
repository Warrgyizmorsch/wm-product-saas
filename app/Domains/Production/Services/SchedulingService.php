<?php

namespace App\Domains\Production\Services;

use App\Domains\Production\Models\Machine;
use App\Domains\Production\Models\ProductionCalendar;
use App\Domains\Production\Models\ProductionCalendarHoliday;
use App\Domains\Production\Models\ProductionMachineDowntime;
use App\Domains\Production\Models\ProductionOrder;
use App\Domains\Production\Models\ProductionOrderOperation;
use App\Domains\Production\Models\ProductionSchedule;
use App\Domains\Production\Models\ProductionScheduleOperation;
use App\Domains\Production\Models\RoutingOperation;
use App\Domains\Production\Models\ProductionShift;
use App\Domains\Production\Models\SectionManualProduction;
use App\Domains\Production\Models\WorkCenter;
use App\Domains\Production\Models\WorkCenterSection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class SchedulingService
{
    private array $workCentersCache = [];
    private array $calendarsCache = [];
    private array $shiftsCache = [];
    private array $calendarHolidaysCache = [];

    public function clearCache(): void
    {
        $this->workCentersCache = [];
        $this->calendarsCache = [];
        $this->shiftsCache = [];
        $this->resourcesCache = [];
        $this->calendarHolidaysCache = [];
    }

    /**
     * Preload work-center capacity, shift, calendar, holiday, and resource caches in bulk
     * to avoid N+1 queries when evaluating many work centers in a single request.
     *
     * @param  \Illuminate\Support\Collection<int, WorkCenter>  $workCenters
     */
    public function preloadWorkCenters(int $tenantId, \Illuminate\Support\Collection $workCenters): void
    {
        if ($workCenters->isEmpty()) {
            return;
        }

        $wcIds = [];
        $calIds = [];
        foreach ($workCenters as $wc) {
            $wcIds[] = (int) $wc->id;
            $this->workCentersCache[$wc->id] = $wc;
            if ($wc->production_calendar_id) {
                $calIds[(int) $wc->production_calendar_id] = (int) $wc->production_calendar_id;
            }
        }

        $calendarsById = !empty($calIds)
            ? ProductionCalendar::withoutGlobalScopes()->whereIn('id', array_values($calIds))->get()->keyBy('id')
            : collect();

        $defaultCalendar = ProductionCalendar::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('is_default', true)
            ->first() ?? new ProductionCalendar([
                'name' => 'Mon-Fri Fallback Calendar',
                'working_days' => [1, 2, 3, 4, 5],
            ]);

        $resolvedCalIds = [];
        foreach ($workCenters as $wc) {
            $cal = ($wc->production_calendar_id && $calendarsById->has($wc->production_calendar_id))
                ? $calendarsById->get($wc->production_calendar_id)
                : $defaultCalendar;
            $this->calendarsCache[$wc->id] = $cal;
            if ($cal->id) {
                $resolvedCalIds[(int) $cal->id] = (int) $cal->id;
            }
        }

        if (!empty($resolvedCalIds)) {
            foreach ($resolvedCalIds as $cid) {
                $this->calendarHolidaysCache[$cid] = [];
            }
            $holidays = ProductionCalendarHoliday::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereIn('production_calendar_id', array_values($resolvedCalIds))
                ->where('active', true)
                ->get(['production_calendar_id', 'holiday_date']);

            foreach ($holidays as $holiday) {
                if ($holiday->holiday_date) {
                    $dateStr = Carbon::parse($holiday->holiday_date)->toDateString();
                    $this->calendarHolidaysCache[(int) $holiday->production_calendar_id][$dateStr] = true;
                }
            }
        }

        $sections = WorkCenterSection::withoutGlobalScopes()
            ->whereIn('work_center_id', $wcIds)
            ->whereNull('deleted_at')
            ->get();

        $sectionsByWc = $sections->groupBy('work_center_id');
        $sectionsById = $sections->keyBy('id');
        $allSectionIds = $sections->pluck('id')->all();

        $machines = !empty($allSectionIds)
            ? Machine::withoutGlobalScopes()
                ->whereIn('section_id', $allSectionIds)
                ->where('status', Machine::STATUS_ACTIVE)
                ->get(['id', 'section_id'])
            : collect();

        $batches = !empty($allSectionIds)
            ? SectionManualProduction::withoutGlobalScopes()
                ->whereIn('section_id', $allSectionIds)
                ->where('active', true)
                ->whereNull('deleted_at')
                ->get(['id', 'section_id', 'shift_id'])
            : collect();

        $allShiftIds = [];
        foreach ($sections as $sec) {
            foreach ($sec->getAssignedShiftIds() as $sid) {
                $allShiftIds[$sid] = $sid;
            }
        }
        foreach ($batches as $batch) {
            if ($batch->shift_id) {
                $allShiftIds[(int) $batch->shift_id] = (int) $batch->shift_id;
            }
        }

        $shiftsById = !empty($allShiftIds)
            ? ProductionShift::withoutGlobalScopes()->whereIn('id', array_values($allShiftIds))->get()->keyBy('id')
            : collect();

        $machinesByWc = [];
        foreach ($machines as $machine) {
            $sec = $sectionsById->get($machine->section_id);
            if ($sec) {
                $machinesByWc[(int) $sec->work_center_id][] = $machine;
            }
        }

        $batchesByWc = [];
        foreach ($batches as $batch) {
            $sec = $sectionsById->get($batch->section_id);
            if ($sec) {
                $batchesByWc[(int) $sec->work_center_id][] = $batch;
            }
        }

        $isActive = fn($shift) => (bool) ($shift->active ?? true);

        foreach ($workCenters as $wc) {
            $wcId = (int) $wc->id;
            $wcSections = $sectionsByWc->get($wcId, collect())->values();

            foreach ($wcSections as $sec) {
                $secShifts = new \Illuminate\Database\Eloquent\Collection(
                    collect($sec->getAssignedShiftIds())
                        ->map(fn($sid) => $shiftsById->get($sid))
                        ->filter()
                        ->values()
                        ->all()
                );
                $sec->setRelation('shifts', $secShifts);
                $this->shiftsCache["{$wcId}:{$sec->id}:0"] = $secShifts->filter($isActive)->values();
            }

            $wc->setRelation('sections', new \Illuminate\Database\Eloquent\Collection($wcSections->all()));
            $wcEffectiveShifts = $wc->getEffectiveShifts(true);
            $this->shiftsCache[$wcId] = $wcEffectiveShifts;

            $resources = [];
            foreach ($machinesByWc[$wcId] ?? [] as $machine) {
                $resources[] = [
                    'type' => 'machine',
                    'id' => (int) $machine->id,
                    'section_id' => $machine->section_id ? (int) $machine->section_id : null,
                    'manual_production_id' => null,
                ];
            }

            foreach ($batchesByWc[$wcId] ?? [] as $batch) {
                $secId = $batch->section_id ? (int) $batch->section_id : null;
                $batchId = (int) $batch->id;
                $resources[] = [
                    'type' => 'batch',
                    'id' => $batchId,
                    'section_id' => $secId,
                    'manual_production_id' => $batchId,
                ];

                $batchShift = $batch->shift_id ? $shiftsById->get($batch->shift_id) : null;
                $resolved = ($batchShift && $isActive($batchShift))
                    ? collect([$batchShift])
                    : ($secId ? ($this->shiftsCache["{$wcId}:{$secId}:0"] ?? $wcEffectiveShifts) : $wcEffectiveShifts);
                $this->shiftsCache[$wcId . ':' . ($secId ?: 0) . ':' . $batchId] = $resolved;
                $this->shiftsCache[$wcId . ':0:' . $batchId] = $resolved;
            }

            $this->resourcesCache[$wcId] = $resources;
        }
    }

    public function __construct(
        private readonly ProductionScheduleNumberService $numberService
    ) {
    }

    private function getCachedWorkCenter(?int $wcId): ?WorkCenter
    {
        if (!$wcId) {
            return null;
        }
        if (!isset($this->workCentersCache[$wcId])) {
            $this->workCentersCache[$wcId] = WorkCenter::withoutGlobalScopes()->find($wcId);
        }
        return $this->workCentersCache[$wcId];
    }

    private function getCachedCalendar(WorkCenter $wc, int $tenantId): ProductionCalendar
    {
        if (!isset($this->calendarsCache[$wc->id])) {
            $this->calendarsCache[$wc->id] = $this->resolveCalendar($wc, $tenantId);
        }
        return $this->calendarsCache[$wc->id];
    }

    public function getCachedShifts(WorkCenter $wc): \Illuminate\Support\Collection
    {
        if (!isset($this->shiftsCache[$wc->id])) {
            $this->shiftsCache[$wc->id] = $wc->getEffectiveShifts(true);
        }
        return $this->shiftsCache[$wc->id];
    }

    // ─── Section architecture: resource resolution ───────────────────────────

    /**
     * The resource an order operation runs on: a Machine OR a Manual Batch, inside a Section of its
     * Work Center. Reads the order operation's own snapshot first and falls back to its routing
     * operation (orders created before the snapshot columns existed).
     *
     * There is nothing to choose here: an alternative operation, when wanted, is picked at
     * Production Order creation, so the order operation already points at the chosen one.
     *
     * @return array{section_id: int|null, machine: Machine|null, batch: SectionManualProduction|null}
     */
    public function resolveOperationResource(ProductionOrderOperation $op): array
    {
        $routingOp = $op->routingOperation;

        $machineId = $op->machine_id;
        $batchId = $op->section_manual_production_id;
        if (!$machineId && !$batchId) {
            $machineId = $routingOp?->machine_id;
            $batchId = $machineId ? null : $routingOp?->section_manual_production_id;
        }

        $machine = $machineId ? Machine::withoutGlobalScopes()->find($machineId) : null;
        $batch = (!$machine && $batchId) ? SectionManualProduction::withoutGlobalScopes()->find($batchId) : null;

        $sectionId = $op->section_id ?: ($routingOp?->section_id ?: ($machine?->section_id ?: $batch?->section_id));

        return [
            'section_id' => $sectionId ? (int) $sectionId : null,
            'machine' => $machine,
            'batch' => $batch,
        ];
    }

    /**
     * Public gateway to the shifts of a resource (used by capacity planning, planner moves and the screens):
     * a manual batch works its own shift, a machine works its section's shifts.
     *
     * @param array{section_id?: int|null, manual_production_id?: int|null} $resource
     */
    public function getResourceShifts(WorkCenter $wc, array $resource): \Illuminate\Support\Collection
    {
        return $this->resolveResourceShifts($wc, $resource);
    }

    /** Resource context ({section_id, manual_production_id}) of a scheduled operation. */
    public function resourceContext(ProductionScheduleOperation|\App\Domains\Production\Models\ProductionScheduleScenarioOperation $op): array
    {
        return [
            'section_id' => $op->section_id ?: null,
            'manual_production_id' => $op->machine_id ? null : ($op->section_manual_production_id ?: null),
        ];
    }

    /**
     * Minutes a resource can work inside one calendar day (00:00–24:00): its own shifts (a manual batch → its shift,
     * a machine → its section's shifts). Used for capacity so a batch on the evening shift is not credited with the
     * day shift.
     *
     * SW-08: counted per calendar day, the same way as the operations' minutes — a Mon 22:00–06:00 night shift gives
     * Monday 2 h and Tuesday 6 h (Tuesday gets it even when Tuesday itself is a holiday, because the shift belongs to
     * Monday). Overlapping shifts of one machine count once, a 24 h shift counts in full (SW-05/06); a manual batch
     * has only its own shift, so two batches with the same timing each get their full shift.
     *
     * @param array{section_id?: int|null, manual_production_id?: int|null} $resource
     */
    public function resourceDailyMinutes(WorkCenter $wc, array $resource, Carbon $date): float
    {
        $workingDays = [];

        return $this->resourceMinutesInDay($wc, $resource, $date, $workingDays);
    }

    /** resourceDailyMinutes() with the caller's working-day lookups shared (one walk / one work center). */
    private function resourceMinutesInDay(WorkCenter $wc, array $resource, Carbon $date, array &$workingDays): float
    {
        $calendar = $this->getCachedCalendar($wc, $wc->tenant_id);

        $minutes = 0.0;
        foreach ($this->resourceWindowsInDay($this->resolveResourceShifts($wc, $resource), $calendar, $date, $wc->tenant_id, $workingDays) as $window) {
            $minutes += $window['start']->diffInMinutes($window['finish']);
        }

        return $minutes;
    }

    /**
     * Shifts a resource works in: a manual batch works its own shift, a machine works its section's
     * shifts, and anything without a section falls back to every shift of the work center.
     *
     * @param array{section_id?: int|null, manual_production_id?: int|null} $resource
     */
    private function resolveResourceShifts(WorkCenter $wc, array $resource): \Illuminate\Support\Collection
    {
        $sectionId = $resource['section_id'] ?? null;
        $batchId = $resource['manual_production_id'] ?? null;

        if (!$sectionId && !$batchId) {
            return $this->getCachedShifts($wc);
        }

        $key = $wc->id . ':' . ($sectionId ?: 0) . ':' . ($batchId ?: 0);
        if (isset($this->shiftsCache[$key])) {
            return $this->shiftsCache[$key];
        }

        $isActive = fn($shift) => (bool) ($shift->active ?? true);
        $shifts = null;

        if ($batchId) {
            $batch = SectionManualProduction::withoutGlobalScopes()->find($batchId);
            $sectionId = $sectionId ?: $batch?->section_id;
            $batchShift = $batch?->shift_id ? ProductionShift::withoutGlobalScopes()->find($batch->shift_id) : null;
            if ($batchShift && $isActive($batchShift)) {
                $shifts = collect([$batchShift]);
            }
        }

        if ($shifts === null && $sectionId) {
            $section = WorkCenterSection::withoutGlobalScopes()->find($sectionId);
            if ($section) {
                $ids = $section->getAssignedShiftIds();
                $shifts = empty($ids)
                    ? collect()
                    : ProductionShift::withoutGlobalScopes()->whereIn('id', $ids)->get()->filter($isActive)->values();
            }
        }

        return $this->shiftsCache[$key] = $shifts ?? $this->getCachedShifts($wc);
    }

    /**
     * Find the slot for an order operation on its own machine / manual batch.
     *
     * Problems with the resource (inactive machine, inactive batch, nothing assigned) are returned as
     * warnings on the operation — the schedule is still generated; pre-release validation is the gate.
     *
     * @return array{machine_id: int|null, manual_production_id: int|null, section_id: int|null, start: Carbon|null, finish: Carbon|null, warnings: array, priority: int}
     */
    public function allocateOperationSlot(
        ProductionOrderOperation $op,
        Carbon $from,
        float $durationMinutes,
        int $tenantId,
        bool $forward = true,
        array $excludeScheduleOpIds = [],
        array $inMemoryBookings = []
    ): array {
        $resource = $this->resolveOperationResource($op);
        $machine = $resource['machine'];
        $batch = $resource['batch'];
        $warnings = [];

        if ($machine) {
            $check = $this->validateMachineForScheduling($machine, (int) $op->work_center_id, $tenantId);
            if (!$check['valid'] && !empty($check['warning'])) {
                $warnings[] = $check['warning'];
            }
        } elseif ($batch) {
            if (!$batch->active || $batch->trashed()) {
                $warnings[] = [
                    'code' => 'MANUAL_BATCH_INACTIVE',
                    'message' => "Manual batch [{$batch->batch_name}] is inactive.",
                    'severity' => 'warning',
                ];
            }
        } else {
            $warnings[] = [
                'code' => 'NO_RESOURCE_ASSIGNED',
                'message' => "Operation [{$op->name}] has no machine or manual batch assigned.",
                'severity' => 'warning',
            ];
        }

        $slot = $this->calculateAvailableSlot(
            $op->work_center_id,
            $machine?->id,
            $from,
            $durationMinutes,
            $forward,
            $excludeScheduleOpIds,
            $inMemoryBookings,
            ['section_id' => $resource['section_id'], 'manual_production_id' => $batch?->id]
        );

        return [
            'machine_id' => $machine?->id,
            'manual_production_id' => $batch?->id,
            'section_id' => $resource['section_id'],
            'start' => $slot['start'],
            'finish' => $slot['finish'],
            'warnings' => ProductionScheduleOperation::aggregateWarnings(array_merge($warnings, $slot['warnings'] ?? [])),
            'priority' => 1,
        ];
    }

    /** Dispatch lane / resource key of a scheduled operation. */
    private function resourceKey(?int $machineId, ?int $batchId, string $lane): string
    {
        if ($machineId) {
            return 'Machine_' . $machineId;
        }

        return $batchId ? 'Batch_' . $batchId : $lane;
    }

    /**
     * Public gateway for generating a production schedule.
     *
     * Dispatches to the forward or backward scheduling engine based on $type.
     * Throws InvalidArgumentException for unsupported scheduling strategies.
     *
     * @param  ProductionOrder $order  The production order to schedule.
     * @param  Carbon          $date   Start date (forward) or due date (backward).
     * @param  string          $type   Scheduling strategy: 'forward' or 'backward'.
     * @return ProductionSchedule
     *
     * @throws \InvalidArgumentException When $type is not supported.
     */
    public function generateSchedule(
        ProductionOrder $order,
        Carbon $date,
        string $type = ProductionSchedule::TYPE_FORWARD
    ): ProductionSchedule {
        return DB::transaction(function () use ($order, $date, $type) {
            // Lock order for update
            $order = ProductionOrder::lockForUpdate()->findOrFail($order->id);

            // Reconcile operation readiness before generating schedule
            app(ProductionOrderService::class)->reconcileOperationReadiness($order);

            // Fetch existing draft/scheduled schedules for the order
            $existingSchedules = ProductionSchedule::withoutGlobalScopes()
                ->where('production_order_id', $order->id)
                ->whereIn('status', [
                    ProductionSchedule::STATUS_DRAFT,
                    ProductionSchedule::STATUS_SCHEDULED,
                    ProductionSchedule::STATUS_RELEASED,
                    ProductionSchedule::STATUS_IN_PROGRESS
                ])
                ->lockForUpdate()
                ->get();

            $hasExecution = false;
            $execSchedule = null;
            foreach ($existingSchedules as $s) {
                if ($this->hasExecutionHistory($s)) {
                    $hasExecution = true;
                    $execSchedule = $s;
                    break;
                }
            }

            if ($hasExecution && $execSchedule) {
                // Safely perform partial reschedule in-place
                return $this->partialReschedule($execSchedule, $date, $type);
            }

            // Otherwise, explicitly delete old schedules (checked)
            foreach ($existingSchedules as $s) {
                ProductionScheduleOperation::where('production_schedule_id', $s->id)->delete();
                $s->delete();
            }

            if ($type === ProductionSchedule::TYPE_FORWARD) {
                return $this->generateForwardSchedule($order, $date);
            }

            if ($type === ProductionSchedule::TYPE_BACKWARD) {
                return $this->generateBackwardSchedule($order, $date);
            }

            throw new \InvalidArgumentException(
                "Scheduling strategy [{$type}] is not supported in this release. Supported: forward, backward."
            );
        });
    }

    /**
     * Generate Forward Schedule.
     *
     * Allocates routing operations sequentially from the given start date.
     * Respects: shift windows, holiday calendars, parallel operations, alternate machines.
     * Deletes any existing draft/scheduled plans for the same order before generating.
     *
     * @param  ProductionOrder $order      The order whose routing operations will be scheduled.
     * @param  Carbon          $startDate  Scheduling starts no earlier than this date.
     * @return ProductionSchedule          The persisted schedule with all operations attached.
     */
    public function clearCaches(): void
    {
        $this->workCentersCache = [];
        $this->calendarsCache = [];
        $this->shiftsCache = [];
        $this->resourcesCache = [];
    }

    public function generateForwardSchedule(ProductionOrder $order, Carbon $startDate): ProductionSchedule
    {
        return DB::transaction(function () use ($order, $startDate) {
            $this->clearCaches();
            // UR-07 / SD-02: the operations that make a sub-assembly are predecessors of the operation that needs it (all of them)
            app(SubAssemblyDependencyService::class)->ensure($order);
            $rawOperations = $order->operations()->with(['workCenter', 'routingOperation', 'predecessorDependencies'])->get();
            if ($rawOperations->isEmpty()) {
                throw new \LogicException("Cannot generate schedule: Production Order has no operations configured.");
            }

            $operations = $this->sortOperationsTopologically($rawOperations);

            foreach ($operations as $op) {
                if (!$op->is_external) {
                    if (!$op->workCenter && !config('production.temp_flow')) {
                        throw new \LogicException("Cannot generate schedule: Work Center is missing for operation sequence [{$op->sequence}].");
                    }
                    if ($op->workCenter && !$op->workCenter->isActive()) {
                        throw new \LogicException("Cannot generate schedule: Work Center [{$op->workCenter->name}] for operation sequence [{$op->sequence}] is inactive.");
                    }
                }
            }

            // Safe checked deletion instead of cascading delete
            $existing = ProductionSchedule::withoutGlobalScopes()
                ->where('production_order_id', $order->id)
                ->whereIn('status', [
                    ProductionSchedule::STATUS_DRAFT,
                    ProductionSchedule::STATUS_SCHEDULED,
                    ProductionSchedule::STATUS_RELEASED,
                    ProductionSchedule::STATUS_IN_PROGRESS
                ])
                ->lockForUpdate()
                ->get();

            foreach ($existing as $s) {
                if ($this->hasExecutionHistory($s)) {
                    throw new \LogicException("Cannot replace schedule: Schedule [{$s->schedule_number}] has active MES execution or WIP records.");
                }
                ProductionScheduleOperation::where('production_schedule_id', $s->id)->delete();
                $s->delete();
            }

            $tenantId = $order->tenant_id;
            $branchId = $order->branch_id ?? branch_id() ?? app(\App\Core\Branch\BranchContext::class)->id();
            $companyId = $order->company_id ?? company_id() ?? app(\App\Core\Company\CompanyContext::class)->id();

            $schedule = ProductionSchedule::create([
                'tenant_id' => $tenantId,
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'schedule_number' => $this->numberService->generateNextNumber($tenantId, $branchId),
                'production_order_id' => $order->id,
                'scheduling_type' => ProductionSchedule::TYPE_FORWARD,
                'generated_by' => 'forward',
                'status' => ProductionSchedule::STATUS_SCHEDULED,
                'scheduled_at' => now(),
                'created_by' => auth()->id() ?: 1,
            ]);
            $scheduledData = [];
            // Track created schedule-op IDs per parallel_group for sibling exclusion
            $parallelGroupOpIds = []; // ['GROUP-A' => [scheduleOpId1, ...]]

            foreach ($operations as $op) {
                if ($op->is_external || $op->isOutsourced()) {
                    $duration = $op->vendorTotalHours() * 60.0; // SF-1: dispatch + processing + receipt, calendar hours

                    $earliestStart = $this->calculateEarliestStartFromPredecessors(
                        $scheduledData,
                        $op->sequence,
                        $op->parallel_group,
                        (bool) $op->is_parallel,
                        $startDate,
                        (float) $order->quantity_ordered,
                        $op
                    );

                    $plannedStart = $earliestStart->copy();
                    $plannedFinish = $plannedStart->copy()->addMinutes((int) ceil($duration));
                    $warnings = [];
                    $machineId = null;
                    $batchId = null;
                    $sectionId = null;
                    $priority = 1;
                } else {
                    $opQty = (float) ($op->target_produced_qty > 0 ? $op->target_produced_qty : ($order->quantity_ordered ?? 1.0));
                    $times = $this->calculateOperationTimes($op, $opQty);
                    $duration = $times['total_minutes'];

                    // Calculate earliest start based on predecessors
                    $earliestStart = $this->calculateEarliestStartFromPredecessors(
                        $scheduledData,
                        $op->sequence,
                        $op->parallel_group,
                        (bool) $op->is_parallel,
                        $startDate,
                        (float) $order->quantity_ordered,
                        $op
                    );

                    // Collect parallel-group sibling schedule-op IDs to exclude from bookings
                    $excludeScheduleOpIds = [];
                    if ($op->is_parallel && $op->parallel_group !== null) {
                        $excludeScheduleOpIds = $parallelGroupOpIds[$op->parallel_group] ?? [];
                    }

                    // Slot on the operation's own machine / manual batch (section shifts)
                    $alloc = $this->allocateOperationSlot($op, $earliestStart, $duration, $tenantId, true, $excludeScheduleOpIds);

                    $plannedStart = $alloc['start'] ?? $earliestStart->copy();
                    $plannedFinish = $alloc['finish'] ?? $earliestStart->copy()->addMinutes((int) ceil($duration));
                    $warnings = $alloc['warnings'] ?? [];
                    $machineId = $alloc['machine_id'] ?? null;
                    $batchId = $alloc['manual_production_id'] ?? null;
                    $sectionId = $alloc['section_id'] ?? null;
                    $priority = $alloc['priority'] ?? 1;
                }

                $lane = $op->work_center_id ? 'WorkCenter_' . $op->work_center_id : 'Vendor_' . ($op->vendor_id ?? 'External');
                $resourceId = $this->resourceKey($machineId, $batchId, $lane);

                $schedOp = ProductionScheduleOperation::create([
                    'tenant_id' => $tenantId,
                    'production_schedule_id' => $schedule->id,
                    'production_order_id' => $order->id,
                    'production_order_operation_id' => $op->id,
                    'work_center_id' => $op->work_center_id,
                    'section_id' => $sectionId,
                    'machine_id' => $machineId,
                    'section_manual_production_id' => $batchId,
                    'sequence' => $op->sequence,
                    'priority' => $priority,
                    'planned_start' => $plannedStart,
                    'planned_finish' => $plannedFinish,
                    'baseline_start' => $plannedStart,
                    'baseline_finish' => $plannedFinish,
                    'planned_duration_minutes' => $duration,
                    'status' => ($op->status === ProductionOrderOperation::STATUS_READY)
                        ? ProductionScheduleOperation::STATUS_READY
                        : ProductionScheduleOperation::STATUS_WAITING,
                    'warnings' => $warnings,
                    'locked' => false,
                    'lane' => $lane,
                    'resource_id' => $resourceId,
                ]);

                // Track parallel group schedule-op IDs for sibling exclusion
                if ($op->is_parallel && $op->parallel_group !== null) {
                    $parallelGroupOpIds[$op->parallel_group][] = $schedOp->id;
                }

                $scheduledData[] = [
                    'sequence' => $op->sequence,
                    'parallel_group' => $op->parallel_group,
                    'is_parallel' => $op->is_parallel,
                    'planned_start' => $plannedStart,
                    'planned_finish' => $plannedFinish,
                    'work_center_id' => $op->work_center_id,
                    'machine_id' => $machineId,
                    'order_op' => $op,
                ];
            }

            // Stash Overall Capacity Utilization
            $schedule->update([
                'capacity_utilization' => $this->calculateOverallUtilization($schedule),
            ]);

            app(\App\Domains\Production\Services\ProductionEventService::class)->writeEvent($order->tenant_id, [
                'production_order_id' => $order->id,
                'event_type' => 'Schedule Created',
                'title' => 'Production Schedule Created',
                'description' => "Schedule {$schedule->schedule_number} created via forward scheduling.",
                'severity' => 'info',
                'event_source' => 'SchedulingService',
                'triggered_by' => auth()->id(),
            ]);

            return $schedule;
        });
    }

    /**
     * Generate Backward Schedule.
     *
     * Allocates routing operations in reverse-sequence from the given due date, ensuring
     * the last operation finishes on or before $dueDate. Predecessor/successor logic is
     * inverted compared to forward scheduling.
     *
     * @param  ProductionOrder $order    The order whose routing operations will be scheduled.
     * @param  Carbon          $dueDate  All operations must complete by this date.
     * @return ProductionSchedule        The persisted schedule with operations in correct sequence.
     */
    public function generateBackwardSchedule(ProductionOrder $order, Carbon $dueDate): ProductionSchedule
    {
        return DB::transaction(function () use ($order, $dueDate) {
            $this->clearCaches();
            // UR-07 / SD-02: the operations that make a sub-assembly are predecessors of the operation that needs it (all of them)
            app(SubAssemblyDependencyService::class)->ensure($order);
            $rawOperations = $order->operations()->with(['workCenter', 'routingOperation', 'predecessorDependencies', 'successorDependencies'])->get();
            if ($rawOperations->isEmpty()) {
                throw new \LogicException("Cannot generate schedule: Production Order has no operations configured.");
            }

            $sortedOps = $this->sortOperationsTopologically($rawOperations);

            foreach ($sortedOps as $op) {
                if (!$op->is_external) {
                    if (!$op->workCenter && !config('production.temp_flow')) {
                        throw new \LogicException("Cannot generate schedule: Work Center is missing for operation sequence [{$op->sequence}].");
                    }
                    if ($op->workCenter && !$op->workCenter->isActive()) {
                        throw new \LogicException("Cannot generate schedule: Work Center [{$op->workCenter->name}] for operation sequence [{$op->sequence}] is inactive.");
                    }
                }
            }

            // Safe checked deletion instead of cascading delete
            $existing = ProductionSchedule::withoutGlobalScopes()
                ->where('production_order_id', $order->id)
                ->whereIn('status', [
                    ProductionSchedule::STATUS_DRAFT,
                    ProductionSchedule::STATUS_SCHEDULED,
                    ProductionSchedule::STATUS_RELEASED,
                    ProductionSchedule::STATUS_IN_PROGRESS
                ])
                ->lockForUpdate()
                ->get();

            foreach ($existing as $s) {
                if ($this->hasExecutionHistory($s)) {
                    throw new \LogicException("Cannot replace schedule: Schedule [{$s->schedule_number}] has active MES execution or WIP records.");
                }
                ProductionScheduleOperation::where('production_schedule_id', $s->id)->delete();
                $s->delete();
            }

            $tenantId = $order->tenant_id;
            $branchId = $order->branch_id ?? branch_id() ?? app(\App\Core\Branch\BranchContext::class)->id();
            $companyId = $order->company_id ?? company_id() ?? app(\App\Core\Company\CompanyContext::class)->id();

            $schedule = ProductionSchedule::create([
                'tenant_id' => $tenantId,
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'schedule_number' => $this->numberService->generateNextNumber($tenantId, $branchId),
                'production_order_id' => $order->id,
                'scheduling_type' => ProductionSchedule::TYPE_BACKWARD,
                'generated_by' => 'backward',
                'status' => ProductionSchedule::STATUS_SCHEDULED,
                'scheduled_at' => now(),
                'created_by' => auth()->id() ?: 1,
            ]);

            // For backward scheduling, schedule operations in reverse topological order (successors first)
            $reversedOps = $sortedOps->reverse();
            $records = [];
            $scheduledData = [];
            // Track created schedule-op IDs per parallel_group for sibling exclusion
            $parallelGroupOpIds = []; // ['GROUP-A' => [scheduleOpId1, ...]]
            $inMemoryBookings = [];

            foreach ($reversedOps as $op) {
                if ($op->is_external || $op->isOutsourced()) { // H-01: same test as the forward schedule
                    $duration = $op->vendorTotalHours() * 60.0; // SF-1: dispatch + processing + receipt, calendar hours

                    $latestFinish = $this->calculateLatestFinishFromSuccessors(
                        $scheduledData,
                        $op->sequence,
                        $op->parallel_group,
                        (bool) $op->is_parallel,
                        $dueDate,
                        (float) $order->quantity_ordered,
                        $op
                    );

                    $plannedFinish = $latestFinish->copy();
                    $plannedStart = $plannedFinish->copy()->subMinutes((int) ceil($duration));
                    $warnings = [];
                    $machineId = null;
                    $batchId = null;
                    $sectionId = null;
                    $priority = 1;
                } else {
                    $opQty = (float) ($op->target_produced_qty > 0 ? $op->target_produced_qty : ($order->quantity_ordered ?? 1.0));
                    $times = $this->calculateOperationTimes($op, $opQty);
                    $duration = $times['total_minutes'];

                    // Calculate latest finish cursor based on successors
                    $latestFinish = $this->calculateLatestFinishFromSuccessors(
                        $scheduledData,
                        $op->sequence,
                        $op->parallel_group,
                        (bool) $op->is_parallel,
                        $dueDate,
                        (float) $order->quantity_ordered,
                        $op
                    );

                    // Collect parallel-group sibling schedule-op IDs to exclude from bookings
                    $excludeScheduleOpIds = [];
                    if ($op->is_parallel && $op->parallel_group !== null) {
                        $excludeScheduleOpIds = $parallelGroupOpIds[$op->parallel_group] ?? [];
                    }

                    // Find slot searching backwards respecting DB bookings and in-memory reservations
                    $alloc = $this->allocateOperationSlot($op, $latestFinish, $duration, $tenantId, false, $excludeScheduleOpIds, $inMemoryBookings);

                    $plannedStart = $alloc['start'] ?? $latestFinish->copy()->subMinutes((int) ceil($duration));
                    $plannedFinish = $alloc['finish'] ?? $latestFinish->copy();
                    $warnings = $alloc['warnings'] ?? [];
                    $machineId = $alloc['machine_id'] ?? null;
                    $batchId = $alloc['manual_production_id'] ?? null;
                    $sectionId = $alloc['section_id'] ?? null;
                    $priority = $alloc['priority'] ?? 1;

                    // Immediately register in-memory reservation for this operation so subsequent operations see it
                    $tempOpId = -(count($inMemoryBookings) + 1);
                    $inMemoryBookings[] = [
                        'id' => $tempOpId,
                        'machine_id' => $machineId,
                        'manual_production_id' => $batchId,
                        'section_id' => $sectionId,
                        'work_center_id' => $op->work_center_id,
                        'planned_start' => $plannedStart->copy(),
                        'planned_finish' => $plannedFinish->copy(),
                        'parallel_group' => $op->parallel_group,
                    ];
                    if ($op->is_parallel && $op->parallel_group !== null) {
                        $parallelGroupOpIds[$op->parallel_group][] = $tempOpId;
                    }
                }

                $lane = $op->work_center_id ? 'WorkCenter_' . $op->work_center_id : 'Vendor_' . ($op->vendor_id ?? 'External');
                $resourceId = $this->resourceKey($machineId, $batchId, $lane);

                $records[] = [
                    'tenant_id' => $tenantId,
                    'production_schedule_id' => $schedule->id,
                    'production_order_id' => $order->id,
                    'production_order_operation_id' => $op->id,
                    'work_center_id' => $op->work_center_id,
                    'section_id' => $sectionId,
                    'machine_id' => $machineId,
                    'section_manual_production_id' => $batchId,
                    'sequence' => $op->sequence,
                    'priority' => $priority,
                    'planned_start' => $plannedStart,
                    'planned_finish' => $plannedFinish,
                    'baseline_start' => $plannedStart,
                    'baseline_finish' => $plannedFinish,
                    'planned_duration_minutes' => $duration,
                    'status' => ProductionScheduleOperation::STATUS_WAITING,
                    'warnings' => $warnings,
                    'locked' => false,
                    'lane' => $lane,
                    'resource_id' => $resourceId,
                    '_parallel_group' => $op->parallel_group,
                    '_is_parallel' => $op->is_parallel,
                    'order_op' => $op,
                ];

                $scheduledData[] = [
                    'sequence' => $op->sequence,
                    'parallel_group' => $op->parallel_group,
                    'is_parallel' => $op->is_parallel,
                    'planned_start' => $plannedStart,
                    'planned_finish' => $plannedFinish,
                    'work_center_id' => $op->work_center_id,
                    'machine_id' => $machineId,
                    'order_op' => $op,
                ];
            }

            // Write in correct sequence and derive status from order operation readiness
            usort($records, fn($a, $b) => $a['sequence'] <=> $b['sequence']);
            foreach ($records as &$record) {
                $orderOp = $record['order_op'] ?? null;
                if ($orderOp && $orderOp->status === \App\Domains\Production\Models\ProductionOrderOperation::STATUS_READY) {
                    $record['status'] = ProductionScheduleOperation::STATUS_READY;
                } else {
                    $record['status'] = ProductionScheduleOperation::STATUS_WAITING;
                }
            }
            unset($record);

            foreach ($records as $record) {
                $parallelGroup = $record['_parallel_group'] ?? null;
                $isParallel = $record['_is_parallel'] ?? false;
                unset($record['_parallel_group'], $record['_is_parallel'], $record['order_op']);
                $schedOp = ProductionScheduleOperation::create($record);
                if ($isParallel && $parallelGroup !== null) {
                    $parallelGroupOpIds[$parallelGroup][] = $schedOp->id;
                }
            }

            $schedule->update([
                'capacity_utilization' => $this->calculateOverallUtilization($schedule),
            ]);


            app(\App\Domains\Production\Services\ProductionEventService::class)->writeEvent($order->tenant_id, [
                'production_order_id' => $order->id,
                'event_type' => 'Schedule Created',
                'title' => 'Production Schedule Created',
                'description' => "Schedule {$schedule->schedule_number} created via backward scheduling.",
                'severity' => 'info',
                'event_source' => 'SchedulingService',
                'triggered_by' => auth()->id(),
            ]);

            return $schedule;
        });
    }

    /**
     * Reschedule an existing ProductionSchedule.
     *
     * Repositions all unlocked operations from $newStartDate forward, preserving the
     * start times of any operations where `locked = true`. Only 'forward' reschedule
     * is supported in this release.
     *
     * @param  int    $scheduleId   ID of the ProductionSchedule to reschedule.
     * @param  Carbon $newStartDate New earliest start date for unlocked operations.
     * @param  string $type         Reschedule direction; only 'forward' is supported.
     * @return ProductionSchedule   The updated schedule with recalculated operation times.
     *
     * @throws \InvalidArgumentException When $type is not 'forward'.
     */
    public function reschedule(int $scheduleId, Carbon $newStartDate, string $type = 'forward'): ProductionSchedule
    {
        if ($type !== 'forward') {
            throw new \InvalidArgumentException("Rescheduling only supports 'forward' adjustment currently.");
        }

        return DB::transaction(function () use ($scheduleId, $newStartDate) {
            $schedule = ProductionSchedule::findOrFail($scheduleId);

            // SW-09: plan along the order's real links, not the sequence number (it repeats on every BOM level): the operations
            // that make a sub-assembly come before the operation that needs it, and that operation waits for ALL of them
            if ($schedule->order) {
                app(SubAssemblyDependencyService::class)->ensure($schedule->order);
            }
            $ops = $this->sortScheduleOperationsTopologically($schedule->operations()->orderBy('sequence')->get());
            $scheduledData = [];

            foreach ($ops as $op) {
                // Find order operation to check parallel group info
                $orderOp = ProductionOrderOperation::find($op->production_order_operation_id);
                $isParallel = $orderOp ? $orderOp->is_parallel : false;
                $parallelGroup = $orderOp ? $orderOp->parallel_group : null;

                $isFrozen = $op->locked || $op->isTerminal() || $op->isRunning() || $op->isPaused();

                if ($isFrozen) {
                    $scheduledData[] = [
                        'sequence' => $op->sequence,
                        'parallel_group' => $parallelGroup,
                        'is_parallel' => $isParallel,
                        'planned_start' => $op->planned_start->copy(),
                        'planned_finish' => $op->planned_finish->copy(),
                        'work_center_id' => $op->work_center_id,
                        'machine_id' => $op->machine_id,
                        'order_op' => $orderOp, // SW-09: so the links to a frozen operation are found
                    ];
                    continue;
                }

                // Calculate earliest start based on predecessors in scheduledData (SW-09: the operation's own links)
                $earliestStart = $this->calculateEarliestStartFromPredecessors(
                    $scheduledData,
                    $op->sequence,
                    $parallelGroup,
                    (bool) $isParallel,
                    $newStartDate,
                    (float) ($schedule->order?->quantity_ordered ?? 1),
                    $orderOp
                );

                if ($orderOp && $orderOp->is_external) {
                    // H-01: an outsourced operation has no machine / batch here — its vendor lead time runs on the calendar
                    $duration = (float) (app(SubcontractDates::class)->totalHours($orderOp) * 60) ?: (float) $op->planned_duration_minutes;
                    $alloc = [
                        'start' => $earliestStart->copy(),
                        'finish' => $this->addWorkingMinutes(null, $earliestStart->copy(), $duration), // no work centre = calendar time
                        'warnings' => [],
                        'machine_id' => null,
                    ];
                } elseif ($orderOp) {
                    $alloc = $this->allocateOperationSlot($orderOp, $earliestStart, (float) $op->planned_duration_minutes, $schedule->tenant_id, true);
                } else {
                    $alloc = $this->calculateAvailableSlot(
                        $op->work_center_id,
                        $op->machine_id,
                        $earliestStart,
                        (float) $op->planned_duration_minutes,
                        true,
                        [],
                        [],
                        ['section_id' => $op->section_id, 'manual_production_id' => $op->section_manual_production_id]
                    );
                }

                $plannedStart = $alloc['start'] ?? $earliestStart->copy();
                $plannedFinish = $alloc['finish'] ?? $earliestStart->copy()->addMinutes((int) ceil($op->planned_duration_minutes));

                $targetMachine = $alloc['machine_id'] ?? $op->machine_id;
                if ($targetMachine) {
                    app(CapacityPlanningService::class)->validateMachineAvailability(
                        $schedule->tenant_id,
                        (int) $targetMachine,
                        $plannedStart,
                        $plannedFinish,
                        $op->id
                    );
                }

                $op->update([
                    'machine_id' => $targetMachine,
                    'planned_start' => $plannedStart,
                    'planned_finish' => $plannedFinish,
                    'warnings' => $alloc['warnings'] ?? [],
                    'priority' => $alloc['priority'] ?? 1,
                    'resource_id' => $targetMachine ? 'Machine_' . $targetMachine : $op->resource_id,
                ]);

                $scheduledData[] = [
                    'sequence' => $op->sequence,
                    'parallel_group' => $parallelGroup,
                    'is_parallel' => $isParallel,
                    'planned_start' => $plannedStart,
                    'planned_finish' => $plannedFinish,
                    'work_center_id' => $op->work_center_id,
                    'machine_id' => $targetMachine,
                    'order_op' => $orderOp,
                ];
            }

            $schedule->update([
                'generated_by' => 'reschedule',
                'capacity_utilization' => $this->calculateOverallUtilization($schedule),
            ]);

            app(\App\Domains\Production\Services\ProductionEventService::class)->writeEvent($schedule->tenant_id, [
                'production_order_id' => $schedule->production_order_id,
                'event_type' => 'Schedule Rescheduled',
                'title' => 'Production Schedule Rescheduled',
                'description' => "Schedule {$schedule->schedule_number} has been rescheduled.",
                'severity' => 'info',
                'event_source' => 'SchedulingService',
                'triggered_by' => auth()->id(),
            ]);

            return $schedule;
        });
    }

    /**
     * Find the next available time slot for a resource.
     *
     * Searches shift windows, respects holiday calendars, and avoids overlapping
     * with existing bookings on the same machine or work center. Falls back to
     * unlimited capacity scheduling if no finite slot is found within 365 days.
     *
     * @param  int   $workCenterId     Work center to schedule against.
     * @param  int|null $machineId     Specific machine to book; null means work-center-level.
     * @param  Carbon   $from          Earliest acceptable start.
     * @param  float    $durationMinutes Operation duration in minutes.
     * @param  bool     $forward       True = search forward from $from; false = search backward.
     * @return array{start: Carbon, finish: Carbon, warnings: array}
     */
    public function calculateAvailableSlot(
        ?int $workCenterId,
        ?int $machineId,
        Carbon $from,
        float $durationMinutes,
        bool $forward = true,
        array $excludeScheduleOpIds = [],
        array $inMemoryBookings = [],
        array $resource = []
    ): array {
        // Section architecture: the op runs on a machine OR a manual batch inside a section.
        $sectionId = !empty($resource['section_id']) ? (int) $resource['section_id'] : null;
        $batchId = (!$machineId && !empty($resource['manual_production_id'])) ? (int) $resource['manual_production_id'] : null;

        if (!$workCenterId) {
            return [
                'start' => $forward ? $from->copy() : $from->copy()->subMinutes((int) $durationMinutes),
                'finish' => $forward ? $from->copy()->addMinutes((int) $durationMinutes) : $from->copy(),
                'warnings' => [],
            ];
        }

        $wc = $this->getCachedWorkCenter($workCenterId);
        if (!$wc) {
            return ['start' => $from->copy(), 'finish' => $from->copy()->addMinutes((int) $durationMinutes), 'warnings' => []];
        }

        $tenantId = $wc->tenant_id;
        $warnings = [];

        // 1. Resolve Calendar Fallback Hierarchy
        $calendar = $this->getCachedCalendar($wc, $tenantId);

        // Shifts of the resource: manual batch → its own shift; section → the section's shifts;
        // no section → every shift of the work center.
        $shifts = $this->resolveResourceShifts($wc, ['section_id' => $sectionId, 'manual_production_id' => $batchId]);
        if ($shifts->isEmpty()) {
            return [
                'start' => null,
                'finish' => null,
                'warnings' => array_merge($warnings, [[
                    'code' => 'NO_SHIFTS_CONFIGURED',
                    'message' => $sectionId
                        ? "The section used at Work Center '{$wc->name}' has no active shifts assigned."
                        : "Work Center '{$wc->name}' has no active shifts configured across its sections.",
                    'severity' => 'error',
                ]]),
            ];
        }

        // Fetch other active operations on this resource to avoid overlap
        $bookingsQuery = ProductionScheduleOperation::withoutGlobalScopes()
            ->whereNotIn('status', [
                ProductionScheduleOperation::STATUS_COMPLETED,
                ProductionScheduleOperation::STATUS_CANCELLED,
                ProductionScheduleOperation::STATUS_SKIPPED,
            ]);

        if ($machineId) {
            $bookingsQuery->where('machine_id', $machineId);
        } elseif ($batchId) {
            $bookingsQuery->where('section_manual_production_id', $batchId);
        } elseif ($sectionId) {
            $bookingsQuery->where('section_id', $sectionId)->whereNull('machine_id')->whereNull('section_manual_production_id');
        } else {
            $bookingsQuery->where('work_center_id', $workCenterId)->whereNull('machine_id')->whereNull('section_manual_production_id');
        }

        $bookings = $bookingsQuery->get();

        if ($machineId) {
            $downtimes = ProductionMachineDowntime::withoutGlobalScopes()
                ->where('machine_id', $machineId)
                ->whereNotIn('status', [ProductionMachineDowntime::STATUS_CLOSED, 'resolved', 'cancelled'])
                ->blockingMachine()
                ->get();

            foreach ($downtimes as $dt) {
                if (!$dt->end_time) {
                    // PX-07 / B-16: an OPEN downtime with no end is not "until now". The machine stays unavailable until
                    // someone closes it, so the slot is flagged (and the schedule cannot be released) instead of looking free.
                    $warnings[] = [
                        'code' => 'MACHINE_DOWNTIME_OPEN',
                        'message' => 'Machine has an open downtime' . ($dt->start_time ? ' since ' . Carbon::parse($dt->start_time)->format('d M H:i') : '') . ($dt->reason ? " ({$dt->reason})" : '') . '. Close it before this operation can run.',
                        'severity' => 'error',
                    ];
                    continue;
                }

                $bookings->push((object) [
                    'id' => null,
                    'planned_start' => Carbon::parse($dt->start_time),
                    'planned_finish' => Carbon::parse($dt->end_time),
                ]);
            }
        }

        // Merge in-memory reservations for the current scheduling run
        foreach ($inMemoryBookings as $mem) {
            $matchesResource = false;
            if ($machineId) {
                $matchesResource = isset($mem['machine_id']) && (int) $mem['machine_id'] === (int) $machineId;
            } elseif ($batchId) {
                $matchesResource = !empty($mem['manual_production_id']) && (int) $mem['manual_production_id'] === $batchId;
            } elseif ($sectionId) {
                $matchesResource = !empty($mem['section_id'])
                    && (int) $mem['section_id'] === $sectionId
                    && empty($mem['machine_id'])
                    && empty($mem['manual_production_id']);
            } else {
                $matchesResource = isset($mem['work_center_id'])
                    && (int) $mem['work_center_id'] === (int) $workCenterId
                    && empty($mem['machine_id'])
                    && empty($mem['manual_production_id']);
            }

            if ($matchesResource && !empty($mem['planned_start']) && !empty($mem['planned_finish'])) {
                $bookings->push((object) [
                    'id' => $mem['id'] ?? null,
                    'planned_start' => $mem['planned_start'] instanceof Carbon ? $mem['planned_start']->copy() : Carbon::parse($mem['planned_start']),
                    'planned_finish' => $mem['planned_finish'] instanceof Carbon ? $mem['planned_finish']->copy() : Carbon::parse($mem['planned_finish']),
                ]);
            }
        }

        // Exclude parallel-group siblings so they may share the same slot
        if (!empty($excludeScheduleOpIds)) {
            $bookings = $bookings->whereNotIn('id', $excludeScheduleOpIds)->values();
        }

        // SW-01: a shift belongs to the day it starts on. Forward, start one day early so an overnight
        // shift that began the evening before $from (e.g. 19:00–04:00 when $from is 01:00) still offers
        // its remaining hours; that day's other shifts end before $from and drop out below.
        // Backward needs no look-back: windows are capped at $from, so the day before is reached anyway.
        $searchDate = $forward ? $from->copy()->subDay()->startOfDay() : $from->copy();
        $limitDays = $forward ? 366 : 365;

        $remainingMinutes = $durationMinutes;
        $plannedStart = null;
        $plannedFinish = null;
        $workingDays = [];

        for ($day = 0; $day < $limitDays; $day++) {
            // Check calendar working days & holidays
            if (!$this->isWorkingDayCached($calendar, $searchDate, $tenantId, $workingDays)) {
                // the forward look-back day is not a date the operation is scheduled on — no warning for it
                if (!($forward && $day === 0)) {
                    $warnings[] = [
                        'code' => 'HOLIDAY_SKIPPED',
                        'message' => "Scheduled date {$searchDate->toDateString()} skipped due to holiday/weekend configuration.",
                        'severity' => 'info',
                    ];
                }
                if ($forward) {
                    $searchDate->addDay()->startOfDay();
                } else {
                    $searchDate->subDay()->endOfDay();
                }
                continue;
            }

            // This resource's windows for the day (overnight → next day, 24 h shifts, break off the end,
            // overlapping shifts merged, night-shift time of the day before left to that day — SW-05/06),
            // earliest first; backward walks them latest first
            $windows = $this->resourceWindowsOn($shifts, $calendar, $searchDate, $tenantId, $workingDays);
            if (!$forward) {
                $windows = array_reverse($windows);
            }

            // Allocate duration into windows
            foreach ($windows as $window) {
                $searchStart = $forward ? $window['start']->max($from) : $window['start'];
                $searchFinish = $forward ? $window['finish'] : $window['finish']->min($from);

                if ($searchStart->gte($searchFinish)) {
                    continue;
                }

                // Get free slots inside this window
                $freeSlots = $this->getFreeSlots($searchStart, $searchFinish, $bookings);

                if (!$forward) {
                    // If backward, evaluate slots in reverse chronological order
                    $freeSlots = array_reverse($freeSlots);
                }

                $efficiency = $wc->efficiency_percentage ?? 100.0;
                if ($efficiency <= 0) {
                    $efficiency = 100.0;
                }
                $efficiencyFactor = $efficiency / 100.0;

                foreach ($freeSlots as $slot) {
                    $freeStart = $slot['start'];
                    $freeEnd = $slot['finish'];
                    if ($freeStart->gte($freeEnd)) {
                        continue;
                    }

                    $freeDuration = $freeStart->diffInMinutes($freeEnd);
                    $maxPlannedDuration = $freeDuration * $efficiencyFactor;

                    if ($forward) {
                        if (($slot['bounded_at_finish'] ?? false) && $remainingMinutes > $maxPlannedDuration && $durationMinutes > $maxPlannedDuration) {
                            continue;
                        }

                        if ($plannedStart === null) {
                            $plannedStart = $freeStart->copy();
                        }

                        if ($remainingMinutes <= $maxPlannedDuration) {
                            $calendarMinutesNeeded = $remainingMinutes / $efficiencyFactor;
                            $plannedFinish = $freeStart->copy()->addMinutes((int) ceil($calendarMinutesNeeded));
                            $remainingMinutes = 0;
                            break 3; // Finished allocating!
                        } else {
                            $remainingMinutes -= $maxPlannedDuration;
                            $plannedFinish = $freeEnd->copy();
                        }
                    } else {
                        // Backward scheduling
                        if (($slot['bounded_at_start'] ?? false) && $remainingMinutes > $maxPlannedDuration && $durationMinutes > $maxPlannedDuration) {
                            continue;
                        }

                        if ($plannedFinish === null) {
                            $plannedFinish = $freeEnd->copy();
                        }

                        if ($remainingMinutes <= $maxPlannedDuration) {
                            $calendarMinutesNeeded = $remainingMinutes / $efficiencyFactor;
                            $plannedStart = $freeEnd->copy()->subMinutes((int) ceil($calendarMinutesNeeded));
                            $remainingMinutes = 0;
                            break 3; // Finished allocating!
                        } else {
                            $remainingMinutes -= $maxPlannedDuration;
                            $plannedStart = $freeStart->copy();
                        }
                    }
                }
            }

            if ($forward) {
                $searchDate->addDay()->startOfDay();
            } else {
                $searchDate->subDay()->endOfDay();
            }
        }

        if ($remainingMinutes <= 0 && $plannedStart && $plannedFinish) {
            return [
                'start' => $plannedStart,
                'finish' => $plannedFinish,
                'warnings' => $warnings,
            ];
        }

        // Full fallback: Unlimited capacity schedule at start if no slot resolved in 365 days
        return [
            'start' => $forward ? $from->copy() : $from->copy()->subMinutes((int) $durationMinutes),
            'finish' => $forward ? $from->copy()->addMinutes((int) $durationMinutes) : $from->copy(),
            'warnings' => array_merge($warnings, [
                [
                    'code' => 'CAPACITY_OVERLOAD',
                    'message' => 'No finite slot found. Scheduled with standard unlimited capacity.',
                    'severity' => 'warning',
                ]
            ]),
        ];
    }

    private function getFreeSlots(Carbon $wStart, Carbon $wEnd, $bookings): array
    {
        $overlapping = $bookings->filter(
            fn($b) =>
            $b->planned_start->lt($wEnd) && $b->planned_finish->gt($wStart)
        )->sortBy('planned_start');

        $freeSlots = [];
        $currentStart = $wStart->copy();

        foreach ($overlapping as $b) {
            $bStart = $b->planned_start->max($wStart);
            $bEnd = $b->planned_finish->min($wEnd);

            if ($bStart->gt($currentStart)) {
                $freeSlots[] = [
                    'start' => $currentStart->copy(),
                    'finish' => $bStart->copy(),
                    'bounded_at_finish' => true,
                    'bounded_at_start' => ($currentStart->gt($wStart)),
                ];
            }
            $currentStart = $currentStart->max($bEnd);
        }

        if ($currentStart->lt($wEnd)) {
            $freeSlots[] = [
                'start' => $currentStart->copy(),
                'finish' => $wEnd->copy(),
                'bounded_at_finish' => false,
                'bounded_at_start' => ($currentStart->gt($wStart)),
            ];
        }

        return $freeSlots;
    }

    /**
     * Find the optimal machine for a routing operation.
     *
     * Evaluates the primary machine and all configured alternate machines.
     * Returns the candidate with the earliest available slot. If an alternate
     * machine is selected, a ALTERNATE_MACHINE_USED warning is appended.
     *
     * @param  int   $routingOpId     ID of the RoutingOperation that defines the machine constraints.
     * @param  Carbon $from           Earliest acceptable start time.
     * @param  float  $durationMinutes Duration in minutes.
     * @param  int    $tenantId        Tenant scope for machine validation.
     * @param  bool   $forward         Scheduling direction.
     * @return array{machine_id: int|null, start: Carbon, finish: Carbon, warnings: array, priority: int}
     */
    public function findNextAvailableMachine(
        int $routingOpId,
        Carbon $from,
        float $durationMinutes,
        int $tenantId,
        bool $forward = true,
        array $excludeScheduleOpIds = [],
        array $inMemoryBookings = []
    ): array {
        $warnings = [];
        $routingOp = RoutingOperation::withoutGlobalScopes()->find($routingOpId);

        if (!$routingOp) {
            return [
                'machine_id' => null,
                'start' => $from->copy(),
                'finish' => $from->copy()->addMinutes((int) $durationMinutes),
                'warnings' => [],
                'priority' => 1,
            ];
        }

        $candidates = [];

        // 1. Evaluate Primary Machine
        if ($routingOp->machine_id) {
            $machine = Machine::withoutGlobalScopes()->find($routingOp->machine_id);
            if ($machine) {
                $validation = $this->validateMachineForScheduling($machine, $routingOp->work_center_id, $tenantId);
                if ($validation['valid']) {
                    $candidates[] = [
                        'machine' => $machine,
                        'priority' => 0, // Priority 0 is primary
                    ];
                } else {
                    $warnings[] = $validation['warning'];
                }
            }
        }

        // Alternate machines are not used for now: an alternative OPERATION is chosen at Production
        // Order creation instead, so only the operation's own machine is a candidate.

        if (empty($candidates)) {
            $warnings[] = [
                'code' => 'NO_AVAILABLE_MACHINE',
                'message' => 'No valid active machines configured for this routing operation.',
                'severity' => 'warning',
            ];

            return [
                'machine_id' => $routingOp->machine_id,
                'start' => $from->copy(),
                'finish' => $from->copy()->addMinutes((int) $durationMinutes),
                'warnings' => $warnings,
                'priority' => 1,
            ];
        }

        // Calculate slot for each valid candidate
        $evaluated = [];
        foreach ($candidates as $cand) {
            $slot = $this->calculateAvailableSlot(
                $routingOp->work_center_id,
                $cand['machine']->id,
                $from,
                $durationMinutes,
                $forward,
                $excludeScheduleOpIds,
                $inMemoryBookings
            );
            $evaluated[] = [
                'machine' => $cand['machine'],
                'priority' => $cand['priority'],
                'slot' => $slot,
            ];
        }

        // Sort candidates: if forward: earliest start slot first. If backward: latest start slot first. Priority as tie-breaker.
        usort($evaluated, function ($a, $b) use ($forward) {
            $startA = $a['slot']['start'];
            $startB = $b['slot']['start'];
            if ($startA === null && $startB === null) {
                return $a['priority'] <=> $b['priority'];
            }
            if ($startA === null) {
                return 1;
            }
            if ($startB === null) {
                return -1;
            }
            if ($startA->eq($startB)) {
                return $a['priority'] <=> $b['priority'];
            }
            return $forward ? ($startA <=> $startB) : ($startB <=> $startA);
        });

        $winner = $evaluated[0];
        $allWarnings = array_merge($warnings, $winner['slot']['warnings']);
        $allWarnings = ProductionScheduleOperation::aggregateWarnings($allWarnings);

        // Warn if an alternate machine was selected over the primary
        if ($winner['priority'] > 0) {
            $allWarnings[] = [
                'code' => 'ALTERNATE_MACHINE_USED',
                'message' => "Primary machine was bypassed. Alternate machine [{$winner['machine']->name}] assigned.",
                'severity' => 'info',
            ];
        }

        $allWarnings = ProductionScheduleOperation::aggregateWarnings($allWarnings);

        return [
            'machine_id' => $winner['machine']->id,
            'start' => $winner['slot']['start'],
            'finish' => $winner['slot']['finish'],
            'warnings' => $allWarnings,
            'priority' => $winner['priority'] === 0 ? 1 : $winner['priority'] + 1,
        ];
    }

    /**
     * Resolve working hours of Work Center in minutes.
     */
    public function calculateCapacity(?int $workCenterId, Carbon $date): float
    {
        if (!$workCenterId) {
            return 0.0;
        }

        $wc = $this->getCachedWorkCenter($workCenterId);
        if (!$wc || !$wc->isActive()) {
            return 0.0;
        }

        $calendar = $this->getCachedCalendar($wc, $wc->tenant_id);

        $shifts = $this->getCachedShifts($wc);
        if ($shifts->isEmpty()) {
            return 0.0;
        }

        // SW-08: capacity per calendar day (00:00–24:00), the same split as the operations' minutes — no early
        // "non-working day = 0": the after-midnight part of the day before's night shift still runs on this date.
        // Each shift is worked only when the day it STARTS on is a working day (resourceWindowsOn()).
        $workingDays = [];

        // Capacity = sum over the work center's resources (active machines + active manual batches) of the minutes
        // THAT resource works: a machine works its section's shifts, a manual batch works its own shift.
        $resources = $this->workCenterResources($wc);
        if ($resources === []) {
            // no machine / batch: the work center's shift windows, overlaps once, 24 h shifts in full (SW-05/06)
            $totalMinutes = 0.0;
            foreach ($this->resourceWindowsInDay($shifts, $calendar, $date, $wc->tenant_id, $workingDays) as $window) {
                $totalMinutes += $window['start']->diffInMinutes($window['finish']);
            }

            return $totalMinutes * (($wc->efficiency_percentage ?? 100.0) / 100.0);
        }

        $totalMinutes = 0.0;
        foreach ($resources as $resource) {
            $totalMinutes += $this->resourceMinutesInDay($wc, $resource, $date, $workingDays);
        }

        return $totalMinutes * (($wc->efficiency_percentage ?? 100.0) / 100.0);
    }

    /** @var array<int, array<int, array{type: string, id: int, section_id: int|null, manual_production_id: int|null}>> */
    private array $resourcesCache = [];

    /**
     * Active resources of a work center: machines (through their section) and manual batches of its sections.
     *
     * @return array<int, array{type: string, id: int, section_id: int|null, manual_production_id: int|null}>
     */
    public function workCenterResources(WorkCenter $wc): array
    {
        if (isset($this->resourcesCache[$wc->id])) {
            return $this->resourcesCache[$wc->id];
        }

        $resources = [];
        foreach ($wc->machines()->where('production_machines.status', Machine::STATUS_ACTIVE)->get(['production_machines.id', 'production_machines.section_id']) as $machine) {
            $resources[] = ['type' => 'machine', 'id' => (int) $machine->id, 'section_id' => $machine->section_id ? (int) $machine->section_id : null, 'manual_production_id' => null];
        }
        $batches = SectionManualProduction::withoutGlobalScopes()
            ->where('active', true)
            ->whereNull('deleted_at')
            ->whereIn('section_id', WorkCenterSection::withoutGlobalScopes()->where('work_center_id', $wc->id)->whereNull('deleted_at')->select('id'))
            ->get(['id', 'section_id']);
        foreach ($batches as $batch) {
            $resources[] = ['type' => 'batch', 'id' => (int) $batch->id, 'section_id' => $batch->section_id ? (int) $batch->section_id : null, 'manual_production_id' => (int) $batch->id];
        }

        return $this->resourcesCache[$wc->id] = $resources;
    }

    /**
     * Detect scheduling conflicts for a tenant.
     *
     * Identifies machine-level time overlaps: two operations assigned to the same
     * machine where the earlier operation's planned_finish exceeds the next
     * operation's planned_start.
     *
     * @param  int   $tenantId
     * @return string[]  Human-readable conflict descriptions.
     */
    /**
     * Detect scheduling conflicts for a tenant (detailed array of conflict data).
     *
     * Identifies machine-level time overlaps: two operations assigned to the same
     * machine where the earlier operation's planned_finish exceeds the next
     * operation's planned_start.
     *
     * @param  int   $tenantId
     * @return array<int, array{machine_id: int, curr_op_id: int, next_op_id: int, curr_schedule_id: int, next_schedule_id: int, curr_order_id: int|null, next_order_id: int|null, message: string}>
     */
    public function detectConflictsDetailed(int $tenantId): array
    {
        $conflicts = [];
        $ops = ProductionScheduleOperation::withoutGlobalScopes()
            ->whereHas('schedule', fn($q) => $q->where('tenant_id', $tenantId)->whereIn('status', ['scheduled', 'released', 'in_progress']))
            ->whereNotIn('status', ['completed', 'cancelled', 'skipped'])
            ->where(fn($q) => $q->whereNotNull('machine_id')->orWhereNotNull('section_manual_production_id'))
            ->with(['machine', 'manualProduction', 'order', 'orderOperation'])
            ->orderBy('planned_start')
            ->get();

        // One resource = one machine or one manual batch
        $grouped = $ops->groupBy(fn($op) => $op->machine_id ? 'm' . $op->machine_id : 'b' . $op->section_manual_production_id);
        foreach ($grouped as $machineOps) {
            $machineOps = $machineOps->values();
            $machineId = $machineOps[0]->machine_id;
            for ($i = 0; $i < $machineOps->count() - 1; $i++) {
                $curr = $machineOps[$i];
                $next = $machineOps[$i + 1];

                if ($curr->planned_finish->gt($next->planned_start)) {
                    if ($machineId) {
                        $mName = 'machine ' . ($curr->machine ? "{$curr->machine->name} ({$curr->machine->code})" : "Machine #{$machineId}");
                    } else {
                        $mName = 'manual batch ' . ($curr->manualProduction?->batch_name ?? "#{$curr->section_manual_production_id}");
                    }
                    $currOpName = $curr->orderOperation ? $curr->orderOperation->name : "Op #{$curr->sequence}";
                    $currOrder = $curr->order ? "Order #{$curr->order->order_number}" : "Schedule Op #{$curr->id}";
                    $nextOpName = $next->orderOperation ? $next->orderOperation->name : "Op #{$next->sequence}";
                    $nextOrder = $next->order ? "Order #{$next->order->order_number}" : "Schedule Op #{$next->id}";

                    $msg = "Overlap on {$mName}: {$currOrder} (Op #{$curr->sequence} - {$currOpName}) overlaps with {$nextOrder} (Op #{$next->sequence} - {$nextOpName}).";

                    $conflicts[] = [
                        'machine_id' => $machineId ? (int) $machineId : null,
                        'manual_production_id' => $machineId ? null : (int) $curr->section_manual_production_id,
                        'curr_op_id' => (int) $curr->id,
                        'next_op_id' => (int) $next->id,
                        'curr_schedule_id' => (int) $curr->production_schedule_id,
                        'next_schedule_id' => (int) $next->production_schedule_id,
                        'curr_order_id' => $curr->production_order_id ? (int) $curr->production_order_id : null,
                        'next_order_id' => $next->production_order_id ? (int) $next->production_order_id : null,
                        'message' => $msg,
                    ];
                }
            }
        }

        return $conflicts;
    }

    /**
     * Detect scheduling conflicts for a tenant (string messages).
     *
     * @param  int   $tenantId
     * @return string[]  Human-readable conflict descriptions.
     */
    public function detectConflicts(int $tenantId): array
    {
        $detailed = $this->detectConflictsDetailed($tenantId);
        return array_values(array_unique(array_column($detailed, 'message')));
    }

    /**
     * Detect conflicts directly relevant to a specific schedule.
     *
     * Returns conflict messages where either operation belongs to this schedule.
     *
     * @param  ProductionSchedule|int  $schedule
     * @return string[]
     */
    public function detectConflictsForSchedule(ProductionSchedule|int $schedule): array
    {
        $scheduleId = $schedule instanceof ProductionSchedule ? $schedule->id : (int) $schedule;
        $tenantId = $schedule instanceof ProductionSchedule ? (int) $schedule->tenant_id : (int) ProductionSchedule::withoutGlobalScopes()->where('id', $scheduleId)->value('tenant_id');

        if (!$tenantId) {
            return [];
        }

        $detailed = $this->detectConflictsDetailed($tenantId);
        $filtered = array_filter($detailed, fn($item) => (int) $item['curr_schedule_id'] === $scheduleId || (int) $item['next_schedule_id'] === $scheduleId);

        return array_values(array_unique(array_column($filtered, 'message')));
    }

    /**
     * Detect conflicts across other factory schedules that do NOT involve this schedule.
     *
     * @param  ProductionSchedule|int  $schedule
     * @return string[]
     */
    public function detectUnrelatedConflictsForSchedule(ProductionSchedule|int $schedule): array
    {
        $scheduleId = $schedule instanceof ProductionSchedule ? $schedule->id : (int) $schedule;
        $tenantId = $schedule instanceof ProductionSchedule ? (int) $schedule->tenant_id : (int) ProductionSchedule::withoutGlobalScopes()->where('id', $scheduleId)->value('tenant_id');

        if (!$tenantId) {
            return [];
        }

        $detailed = $this->detectConflictsDetailed($tenantId);
        $unrelated = array_filter($detailed, fn($item) => (int) $item['curr_schedule_id'] !== $scheduleId && (int) $item['next_schedule_id'] !== $scheduleId);

        return array_values(array_unique(array_column($unrelated, 'message')));
    }

    /**
     * Detect capacity overloads for a tenant (detailed records).
     *
     * @param  int   $tenantId
     * @return array<int, array{work_center_id: int, work_center_name: string, date: string, scheduled_minutes: float, capacity_minutes: float, message: string}>
     */
    public function detectOverloadsDetailed(int $tenantId): array
    {
        $overloads = [];
        $ops = ProductionScheduleOperation::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->with(['workCenter'])
            ->whereHas('schedule', fn($q) => $q->where('tenant_id', $tenantId)->whereIn('status', ['scheduled', 'released', 'in_progress']))
            ->whereNotIn('status', ['completed', 'cancelled', 'skipped'])
            ->get();

        if ($ops->isEmpty()) {
            return [];
        }

        $groupedByWc = $ops->groupBy('work_center_id');

        foreach ($groupedByWc as $wcId => $wcOps) {
            $firstOp = $wcOps->first();
            $wc = $firstOp ? $firstOp->workCenter : null;
            if (!$wc) {
                continue;
            }

            $minDate = $wcOps->min('planned_start');
            $maxDate = $wcOps->max('planned_finish');
            if (!$minDate || !$maxDate) {
                continue;
            }

            $date = $minDate->copy()->startOfDay();
            $wcMaxDate = $maxDate->copy()->endOfDay();

            while ($date->lte($wcMaxDate)) {
                $dateStr = $date->toDateString();
                $capacity = $this->calculateCapacity((int) $wcId, $date);

                $scheduledMinutes = 0.0;
                foreach ($wcOps as $op) {
                    if ($op->orderOperation && (bool) $op->orderOperation->is_external) {
                        continue;
                    }
                    $scheduledMinutes += $this->calculateOperationScheduledMinutesOnDate($op, $date);
                }

                if ($scheduledMinutes > $capacity) {
                    $overloads[] = [
                        'work_center_id' => (int) $wcId,
                        'work_center_name' => $wc->name,
                        'date' => $dateStr,
                        'scheduled_minutes' => round($scheduledMinutes, 1),
                        'capacity_minutes' => round($capacity, 1),
                        'message' => "Work Center [{$wc->name}] overloaded on {$dateStr}: Scheduled " . round($scheduledMinutes, 1) . " minutes, Capacity is " . round($capacity, 1) . " minutes.",
                    ];
                }

                $date->addDay();
            }
        }

        return $overloads;
    }

    /**
     * Detect capacity overloads for a tenant (string messages).
     *
     * Groups active scheduled operations by (work_center_id, date) and compares
     * the total planned minutes against the work center's calculated capacity.
     * Returns a list of human-readable overload messages for affected work centers.
     *
     * @param  int   $tenantId
     * @return string[]  Human-readable overload descriptions.
     */
    public function detectOverloads(int $tenantId): array
    {
        $detailed = $this->detectOverloadsDetailed($tenantId);
        return array_values(array_unique(array_column($detailed, 'message')));
    }

    /**
     * Detect capacity overloads specifically affecting work centers and dates of a given schedule.
     *
     * @param  ProductionSchedule|int  $schedule
     * @return string[]
     */
    public function detectOverloadsForSchedule(ProductionSchedule|int $schedule): array
    {
        if (is_numeric($schedule)) {
            $schedule = ProductionSchedule::withoutGlobalScopes()->with('operations')->find($schedule);
        }
        if (!$schedule) {
            return [];
        }
        $tenantId = (int) $schedule->tenant_id;
        $detailed = $this->detectOverloadsDetailed($tenantId);
        if (empty($detailed)) {
            return [];
        }

        $scheduleOps = $schedule->operations ?? ProductionScheduleOperation::withoutGlobalScopes()
            ->where('production_schedule_id', $schedule->id)
            ->whereNotIn('status', ['completed', 'cancelled', 'skipped'])
            ->get();

        $scheduleWcDates = [];
        foreach ($scheduleOps as $op) {
            if (!$op->work_center_id || !$op->planned_start || !$op->planned_finish) {
                continue;
            }
            $curr = Carbon::parse($op->planned_start)->startOfDay();
            $end = Carbon::parse($op->planned_finish)->startOfDay();
            while ($curr->lte($end)) {
                $scheduleWcDates[$op->work_center_id . '_' . $curr->toDateString()] = true;
                $curr->addDay();
            }
        }

        $relevant = [];
        foreach ($detailed as $item) {
            $key = $item['work_center_id'] . '_' . $item['date'];
            if (isset($scheduleWcDates[$key])) {
                $relevant[] = $item['message'];
            }
        }

        return array_values(array_unique($relevant));
    }

    // ─── Private Helpers ─────────────────────────────────────────────────────

    public function calculateOperationTimes(ProductionOrderOperation $op, float $quantity = 1.0): array
    {
        $setup = (float) ($op->setup_time_planned ?? 0.0);
        $targetQty = (float) ($op->target_produced_qty > 0 ? $op->target_produced_qty : ($op->order?->quantity_ordered ?? 1.0));
        if ($targetQty <= 0) {
            $targetQty = 1.0;
        }

        $totalTimePlanned = (float) ($op->total_time_planned ?? 0.0);
        $procTimePlanned = (float) ($op->processing_time_planned ?? 0.0);
        $unitProcFromRouting = (float) ($op->routingOperation?->processing_time_minutes ?? 0.0);

        if ($totalTimePlanned > 0 && $totalTimePlanned >= $setup && $targetQty > 0) {
            $unitProc = ($totalTimePlanned - $setup) / $targetQty;
            $proc = $unitProc * $quantity;
        } elseif ($procTimePlanned > 0) {
            if ($unitProcFromRouting > 0) {
                $unitProc = $unitProcFromRouting;
            } elseif ($procTimePlanned > 10.0 && $targetQty > 1.0 && ($procTimePlanned / $targetQty) > 0.0001) {
                // Total processing time stored in processing_time_planned
                $unitProc = $procTimePlanned / $targetQty;
            } else {
                // Per-unit processing time stored in processing_time_planned
                $unitProc = $procTimePlanned;
            }
            $proc = $unitProc * $quantity;
        } else {
            $proc = $unitProcFromRouting * $quantity;
        }

        return [
            'setup_minutes' => $setup,
            'processing_minutes' => $proc,
            'total_minutes' => $setup + $proc,
        ];
    }

    /**
     * Add working minutes to a timestamp respecting work center shifts, working days, and holidays.
     */
    public function addWorkingMinutes(?int $workCenterId, Carbon $from, float $minutes, array $resource = []): Carbon
    {
        if ($minutes <= 0) {
            return $from->copy();
        }

        if (!$workCenterId) {
            return $from->copy()->addMinutes((int) ceil($minutes));
        }

        $wc = $this->getCachedWorkCenter($workCenterId);
        if (!$wc) {
            return $from->copy()->addMinutes((int) ceil($minutes));
        }

        $tenantId = $wc->tenant_id;
        $calendar = $this->getCachedCalendar($wc, $tenantId);
        // a resource (machine → its section's shifts, manual batch → its own shift) works only its own shifts
        $shifts = array_filter($resource) !== [] ? $this->resolveResourceShifts($wc, $resource) : $this->getCachedShifts($wc);
        if ($shifts->isEmpty()) {
            return $from->copy()->addMinutes((int) ceil($minutes));
        }

        // SW-02/03/05: walk the resource's own windows day by day (sorted, overlaps merged, never database
        // order). Start one day early: a night shift of the day before may still be running at $from.
        // The cursor only moves forward and never changes which day is read.
        $cursor = $from->copy();
        $date = $from->copy()->subDay()->startOfDay();
        $remaining = $minutes;
        $workingDays = [];

        for ($day = 0; $day < 366; $day++, $date->addDay()) {
            foreach ($this->resourceWindowsOn($shifts, $calendar, $date, $tenantId, $workingDays) as $window) {
                $start = $window['start']->max($cursor)->copy();
                if ($start->gte($window['finish'])) {
                    continue;
                }

                $avail = $start->diffInMinutes($window['finish']);
                if ($remaining <= $avail) {
                    return $start->addMinutes((int) ceil($remaining));
                }

                $remaining -= $avail;
                $cursor = $window['finish']->copy();
            }
        }

        return $from->copy()->addMinutes((int) ceil($minutes));
    }

    /**
     * Subtract working minutes from a timestamp respecting work center shifts, working days, and holidays.
     */
    public function subtractWorkingMinutes(?int $workCenterId, Carbon $from, float $minutes, array $resource = []): Carbon
    {
        if ($minutes <= 0) {
            return $from->copy();
        }

        if (!$workCenterId) {
            return $from->copy()->subMinutes((int) ceil($minutes));
        }

        $wc = $this->getCachedWorkCenter($workCenterId);
        if (!$wc) {
            return $from->copy()->subMinutes((int) ceil($minutes));
        }

        $tenantId = $wc->tenant_id;
        $calendar = $this->getCachedCalendar($wc, $tenantId);
        $shifts = array_filter($resource) !== [] ? $this->resolveResourceShifts($wc, $resource) : $this->getCachedShifts($wc);
        if ($shifts->isEmpty()) {
            return $from->copy()->subMinutes((int) ceil($minutes));
        }

        // SW-04/05: same walk as addWorkingMinutes, backwards (latest window first). A night shift is one
        // window (22:00 → 06:00 next day), so its after-midnight part is no longer lost. Windows of days after
        // $from's date start after $from and are never needed. The cursor only moves back.
        $cursor = $from->copy();
        $date = $from->copy()->startOfDay();
        $remaining = $minutes;
        $workingDays = [];

        for ($day = 0; $day < 365; $day++, $date->subDay()) {
            foreach (array_reverse($this->resourceWindowsOn($shifts, $calendar, $date, $tenantId, $workingDays)) as $window) {
                $finish = $window['finish']->min($cursor)->copy();
                if ($finish->lte($window['start'])) {
                    continue;
                }

                $avail = $window['start']->diffInMinutes($finish);
                if ($remaining <= $avail) {
                    return $finish->subMinutes((int) ceil($remaining));
                }

                $remaining -= $avail;
                $cursor = $window['start']->copy();
            }
        }

        return $from->copy()->subMinutes((int) ceil($minutes));
    }

    // ─── Shift windows (one overnight-safe rule for the slot finder and the working-minute walks) ───

    /**
     * Working windows of the shifts that START on $day. A shift belongs to the day it starts on: an
     * overnight shift (end earlier than start, e.g. 22:00–06:00 or 14:00–00:00) runs into the next day,
     * and start = end is a 24-hour shift (SW-06, WC-03). The break comes off the end; a window left empty
     * is dropped. Sorted earliest start first — never database order. The caller decides whether $day is
     * a working day. Raw shift windows: they may overlap — resourceWindowsOn() is what time is counted on.
     *
     * @return array<int, array{start: Carbon, finish: Carbon}>
     */
    private function shiftWindowsOn(\Illuminate\Support\Collection $shifts, Carbon $day): array
    {
        $date = $day->toDateString();
        $windows = [];

        foreach ($shifts as $shift) {
            $start = Carbon::parse($date . ' ' . $shift->start_time);
            $finish = Carbon::parse($date . ' ' . $shift->end_time);
            if ($finish->lte($start)) {
                $finish->addDay();
            }
            if ($shift->break_minutes > 0) {
                $finish->subMinutes($shift->break_minutes);
            }
            if ($finish->gt($start)) {
                $windows[] = ['start' => $start, 'finish' => $finish];
            }
        }

        usort($windows, fn($a, $b) => $a['start'] <=> $b['start']);

        return $windows;
    }

    /**
     * The windows ONE resource works that belong to $day — the time every scheduler path counts on (slot
     * finder, working-minute walks, daily capacity, overload minutes):
     *  1. the resource's shifts that start on $day (a machine: its section's shifts; a manual batch: its own
     *     shift), only when $day is a working day;
     *  2. overlapping windows merged into one (SW-05, WC-03: overlap counts once). Back-to-back shifts
     *     (06–14 + 14–22) stay two windows, so the slot finder's "don't split around a booking" check is unchanged;
     *  3. time already covered by a night shift of the day before is left to that day — the earlier shift owns
     *     the minute (e.g. a 22:00–06:30 shift and a 06:00 morning shift: 06:00–06:30 belongs to the night).
     * So every minute belongs to exactly one day and the windows never overlap, within a day or across midnight.
     * Sorted earliest first.
     *
     * Two manual batches are two resources (two crews): each is called with its own shift only, so batches with
     * the same or overlapping timing never merge, and each gets its own time and capacity.
     *
     * @param array<string, bool> $workingDays isWorkingDay() per date, kept by the caller for one walk
     * @return array<int, array{start: Carbon, finish: Carbon}>
     */
    private function resourceWindowsOn(\Illuminate\Support\Collection $shifts, ProductionCalendar $calendar, Carbon $day, int $tenantId, array &$workingDays): array
    {
        if (!$this->isWorkingDayCached($calendar, $day, $tenantId, $workingDays)) {
            return [];
        }

        // merge overlapping windows (they are sorted by start)
        $windows = [];
        foreach ($this->shiftWindowsOn($shifts, $day) as $window) {
            $last = count($windows) - 1;
            if ($last >= 0 && $window['start']->lt($windows[$last]['finish'])) {
                if ($window['finish']->gt($windows[$last]['finish'])) {
                    $windows[$last]['finish'] = $window['finish'];
                }
                continue;
            }
            $windows[] = $window;
        }

        // leave to the day before what its night shifts still cover after midnight
        $previousDay = $day->copy()->subDay();
        if ($windows !== [] && $this->isWorkingDayCached($calendar, $previousDay, $tenantId, $workingDays)) {
            $dayStart = $day->copy()->startOfDay();
            foreach ($this->shiftWindowsOn($shifts, $previousDay) as $earlier) {
                if (!$earlier['finish']->gt($dayStart)) {
                    continue;
                }

                $kept = [];
                foreach ($windows as $window) {
                    if (!$window['start']->lt($earlier['finish']) || !$window['finish']->gt($earlier['start'])) {
                        $kept[] = $window; // no overlap
                        continue;
                    }
                    if ($window['start']->lt($earlier['start'])) {
                        $kept[] = ['start' => $window['start'], 'finish' => $earlier['start']->copy()];
                    }
                    if ($window['finish']->gt($earlier['finish'])) {
                        $kept[] = ['start' => $earlier['finish']->copy(), 'finish' => $window['finish']];
                    }
                }
                $windows = $kept;
            }
        }

        return $windows;
    }

    /**
     * The part of a resource's windows that runs INSIDE one calendar day [00:00, next 00:00) — what is counted per
     * day for capacity and for an operation's minutes (SW-08): the after-midnight part of the day before's night
     * shift, then this day's shifts up to midnight. A Mon 22:00–06:00 shift gives Mon 22:00–24:00 on Monday and
     * Tue 00:00–06:00 on Tuesday — counted on both days, each only with its own part. The windows of
     * resourceWindowsOn() never overlap, so no minute is counted on two days. Sorted earliest first.
     *
     * @param array<string, bool> $workingDays isWorkingDay() per date, kept by the caller
     * @return array<int, array{start: Carbon, finish: Carbon}>
     */
    private function resourceWindowsInDay(\Illuminate\Support\Collection $shifts, ProductionCalendar $calendar, Carbon $date, int $tenantId, array &$workingDays): array
    {
        $dayStart = $date->copy()->startOfDay();
        $dayEnd = $dayStart->copy()->addDay();

        $inDay = [];
        foreach ([$dayStart->copy()->subDay(), $dayStart->copy()] as $shiftDay) {
            foreach ($this->resourceWindowsOn($shifts, $calendar, $shiftDay, $tenantId, $workingDays) as $window) {
                $start = $window['start']->max($dayStart)->copy();
                $finish = $window['finish']->min($dayEnd)->copy();
                if ($finish->gt($start)) {
                    $inDay[] = ['start' => $start, 'finish' => $finish];
                }
            }
        }

        return $inDay;
    }

    /** isWorkingDay() looked up once per date for one walk. */
    private function isWorkingDayCached(ProductionCalendar $calendar, Carbon $day, int $tenantId, array &$workingDays): bool
    {
        return $workingDays[$day->toDateString()] ??= $this->isWorkingDay($calendar, $day, $tenantId);
    }

    /**
     * Calculate transfer-ready timestamp for an operation given its planned start time.
     */
    public function calculateTransferReadyAt(
        ProductionOrderOperation $orderOp,
        Carbon $plannedStart,
        float $orderQuantity
    ): Carbon {
        if ((bool) ($orderOp->is_external || $orderOp->isOutsourced())) {
            $durationMinutes = $orderOp->vendorTotalHours() * 60.0; // SF-1: calendar hours
            return $plannedStart->copy()->addMinutes((int) ceil($durationMinutes));
        }

        $isOverlap = (bool) ($orderOp->queue_threshold_enabled ?? $orderOp->overlap_enabled ?? false);
        if (!$isOverlap) {
            $times = $this->calculateOperationTimes($orderOp, $orderQuantity);
            return $this->addWorkingMinutes($orderOp->work_center_id, $plannedStart, $times['total_minutes']);
        }

        $setupMinutes = (float) ($orderOp->setup_time_planned ?? 0);
        $batchQty = (float) ($orderOp->transfer_batch_quantity ?? 0);
        $lagMinutes = (float) ($orderOp->transfer_lag_minutes ?? 0);
        $opTarget = (float) ($orderOp->target_produced_qty > 0 ? $orderOp->target_produced_qty : $orderQuantity);
        $effectiveTransferQty = ($batchQty > 0) ? min($batchQty, $opTarget) : $opTarget;

        $firstBatchTimes = $this->calculateOperationTimes($orderOp, $effectiveTransferQty);
        $firstBatchRunDuration = (float) ($firstBatchTimes['processing_minutes'] ?? 0);
        $totalOffsetMinutes = $setupMinutes + $firstBatchRunDuration + $lagMinutes;

        return $this->addWorkingMinutes(
            $orderOp->work_center_id,
            $plannedStart,
            $totalOffsetMinutes
        );
    }

    /**
     * Calculate the latest allowable finish timestamp for an operation based on its scheduled successors.
     * Respects overlap_enabled, transfer_batch_quantity, and transfer_lag_minutes for backward overlapping scheduling.
     */
    public function calculateLatestFinishFromSuccessors(
        array $scheduledData,
        int $opSequence,
        ?string $parallelGroup,
        bool $isParallel,
        Carbon $defaultDueDate,
        float $orderQuantity,
        ?ProductionOrderOperation $currentOp = null
    ): Carbon {
        $successorOpIds = [];
        $strictSuccessorIds = []; // UR-07 / SD-01: successors that need THIS operation's sub-assembly — always finish-to-start
        if ($currentOp) {
            $allOps = ProductionOrderOperation::where('tenant_id', $currentOp->tenant_id)
                ->where('production_order_id', $currentOp->production_order_id)
                ->with('predecessorDependencies')
                ->get();
            foreach ($allOps as $aOp) {
                $predIds = $aOp->predecessorDependencies->pluck('id')->toArray();
                if ($aOp->previous_operation_id === $currentOp->id || in_array($currentOp->id, $predIds)) {
                    $successorOpIds[] = $aOp->id;
                }
                if (in_array((int) $currentOp->id, $aOp->subAssemblyPredecessorIds(), true)) {
                    $strictSuccessorIds[] = (int) $aOp->id;
                }
            }
        }

        $successors = collect($scheduledData)->filter(function ($succ) use ($opSequence, $parallelGroup, $isParallel, $successorOpIds, $currentOp) {
            if (!empty($successorOpIds)) {
                $succOpId = $succ['order_op']?->id ?? $succ['production_order_operation_id'] ?? null;
                if (!$succOpId || !in_array($succOpId, $successorOpIds)) {
                    return false;
                }
            } else {
                if ($currentOp && $currentOp->source_product_id) {
                    $succProduct = $succ['order_op']?->source_product_id ?? null;
                    if ($succProduct !== $currentOp->source_product_id) {
                        return false;
                    }
                }
                if ($succ['sequence'] <= $opSequence) {
                    return false;
                }
            }
            if ($isParallel && $parallelGroup !== null && ($succ['parallel_group'] ?? null) === $parallelGroup) {
                return false;
            }
            return true;
        });

        if ($successors->isEmpty()) {
            return $defaultDueDate->copy();
        }

        $latestFinishTimestamps = $successors->map(function ($succ) use ($orderQuantity, $currentOp, $strictSuccessorIds) {
            $succStart = $succ['planned_start']->copy();

            if ($currentOp && (bool) $currentOp->is_external) {
                return $succStart;
            }

            if (in_array((int) ($succ['order_op']?->id ?? $succ['production_order_operation_id'] ?? 0), $strictSuccessorIds, true)) {
                return $succStart; // sub-assembly maker: must be finished before the operation that needs it starts
            }

            if ($currentOp && (bool) $currentOp->overlap_enabled) {
                // Same machine cannot overlap with itself: enforce Finish-to-Start on same machine
                if ($currentOp->machine_id && ($succ['machine_id'] ?? null) === $currentOp->machine_id) {
                    return $succStart;
                }

                $setupMinutes = (float) ($currentOp->setup_time_planned ?? 0);
                $batchQty = (float) ($currentOp->transfer_batch_quantity ?? 0);
                $lagMinutes = (float) ($currentOp->transfer_lag_minutes ?? 0);
                // SW-10: the operation's OWN quantity (a sub-assembly maker runs the semi quantity, not the order quantity), and the
                // same first-batch rule as forward: min(batch, own quantity), the whole quantity when no batch size is set
                $opTarget = (float) ($currentOp->target_produced_qty > 0 ? $currentOp->target_produced_qty : $orderQuantity);
                $effectiveTransferQty = ($batchQty > 0) ? min($batchQty, $opTarget) : $opTarget;

                $firstBatchTimes = $this->calculateOperationTimes($currentOp, $effectiveTransferQty);
                $firstBatchRunDuration = (float) ($firstBatchTimes['processing_minutes'] ?? 0);
                $totalOffsetMinutes = $setupMinutes + $firstBatchRunDuration + $lagMinutes;

                if ($currentOp->work_center_id) {
                    // Latest allowable start time for currentOp to meet successor start
                    $maxStart = $this->subtractWorkingMinutes(
                        $currentOp->work_center_id,
                        $succStart,
                        $totalOffsetMinutes
                    );

                    // Latest allowable finish time for currentOp (SW-10: its own quantity)
                    $totalTimes = $this->calculateOperationTimes($currentOp, $opTarget);
                    return $this->addWorkingMinutes(
                        $currentOp->work_center_id,
                        $maxStart,
                        $totalTimes['total_minutes']
                    );
                }
            }

            // Non-overlapping: currentOp finish must be at or before successor start
            return $succStart;
        });

        return $latestFinishTimestamps->min();
    }

    /**
     * Calculate the earliest available start timestamp for an operation based on its scheduled predecessors.
     * Respects overlap_enabled, transfer_batch_quantity, and transfer_lag_minutes for forward overlapping scheduling.
     */
    public function calculateEarliestStartFromPredecessors(
        array $scheduledData,
        int $opSequence,
        ?string $parallelGroup,
        bool $isParallel,
        Carbon $defaultStart,
        float $orderQuantity,
        ?ProductionOrderOperation $currentOp = null
    ): Carbon {
        $predecessorOpIds = [];
        if ($currentOp) {
            if ($currentOp->previous_operation_id) {
                $predecessorOpIds[] = $currentOp->previous_operation_id;
            }
            if ($currentOp->relationLoaded('predecessorDependencies')) {
                foreach ($currentOp->predecessorDependencies as $pred) {
                    $predecessorOpIds[] = $pred->id;
                }
            } else {
                $predIds = \App\Domains\Production\Models\ProductionOrderOperationDependency::where('tenant_id', $currentOp->tenant_id)
                    ->where('operation_id', $currentOp->id)
                    ->pluck('predecessor_operation_id')
                    ->toArray();
                $predecessorOpIds = array_merge($predecessorOpIds, $predIds);
            }
        }
        $predecessorOpIds = array_values(array_unique(array_filter($predecessorOpIds)));

        $predecessors = collect($scheduledData)->filter(function ($prev) use ($opSequence, $parallelGroup, $isParallel, $predecessorOpIds, $currentOp) {
            if (!empty($predecessorOpIds)) {
                $prevOpId = $prev['order_op']?->id ?? $prev['production_order_operation_id'] ?? null;
                if (!$prevOpId || !in_array($prevOpId, $predecessorOpIds)) {
                    return false;
                }
            } else {
                if ($currentOp && $currentOp->source_product_id) {
                    $prevProduct = $prev['order_op']?->source_product_id ?? null;
                    if ($prevProduct !== $currentOp->source_product_id) {
                        return false;
                    }
                }
                if ($prev['sequence'] >= $opSequence) {
                    return false;
                }
            }
            if ($isParallel && $parallelGroup !== null && ($prev['parallel_group'] ?? null) === $parallelGroup) {
                return false;
            }
            return true;
        });

        if ($predecessors->isEmpty()) {
            return $defaultStart->copy();
        }

        // UR-07 / SD-01: an operation that makes a sub-assembly this one needs is ALWAYS finish-to-start (no transfer-batch early start)
        $strictPredIds = $currentOp ? $currentOp->subAssemblyPredecessorIds() : [];

        $earliestStartTimestamps = $predecessors->map(function ($prev) use ($orderQuantity, $strictPredIds) {
            $prevOrderOp = $prev['order_op'] ?? null;

            if ($prevOrderOp && in_array((int) $prevOrderOp->id, $strictPredIds, true)) {
                return $prev['planned_finish']->copy();
            }

            if ($prevOrderOp && (bool) ($prevOrderOp->is_external || $prevOrderOp->isOutsourced())) {
                return $prev['planned_finish']->copy();
            }

            // Check if overlap / queue threshold scheduling is enabled on the predecessor operation
            $isOverlap = (bool) ($prevOrderOp?->queue_threshold_enabled ?? $prevOrderOp?->overlap_enabled ?? false);
            if ($prevOrderOp && $isOverlap) {
                $setupMinutes = (float) ($prevOrderOp->setup_time_planned ?? 0);
                $batchQty = (float) ($prevOrderOp->transfer_batch_quantity ?? 0);
                $lagMinutes = (float) ($prevOrderOp->transfer_lag_minutes ?? 0);
                $prevOpTarget = (float) ($prevOrderOp->target_produced_qty > 0 ? $prevOrderOp->target_produced_qty : $orderQuantity);
                $effectiveTransferQty = ($batchQty > 0) ? min($batchQty, $prevOpTarget) : $prevOpTarget;

                $firstBatchTimes = $this->calculateOperationTimes($prevOrderOp, $effectiveTransferQty);
                $firstBatchRunDuration = (float) ($firstBatchTimes['processing_minutes'] ?? 0);
                $totalOffsetMinutes = $setupMinutes + $firstBatchRunDuration + $lagMinutes;

                if ($totalOffsetMinutes > 0 && isset($prev['work_center_id']) && isset($prev['planned_start'])) {
                    return $this->addWorkingMinutes(
                        $prev['work_center_id'],
                        $prev['planned_start'],
                        $totalOffsetMinutes
                    );
                }

                return isset($prev['planned_start']) ? $prev['planned_start']->copy() : $prev['planned_finish']->copy();
            }

            // Fallback to standard Finish-to-Start dependency
            return $prev['planned_finish']->copy();
        });

        // SW-11: never earlier than the start date asked for — in a reschedule, finished predecessors keep their old (possibly past)
        // planned finish, and the operation must still start from the new date. (Generation, planner moves and scenarios already
        // have every predecessor on or after this date, so for them nothing changes.)
        return $earliestStartTimestamps->max()->copy()->max($defaultStart)->copy();
    }

    /**
     * Schedule operations in dependency order (the order's operation graph, incl. sub-assembly makers before the operation that needs them).
     * Operations without an order operation keep their place at the end.
     */
    public function sortScheduleOperationsTopologically(\Illuminate\Support\Collection $scheduleOps): \Illuminate\Support\Collection
    {
        $orderOps = ProductionOrderOperation::withoutGlobalScopes()
            ->whereIn('id', $scheduleOps->pluck('production_order_operation_id')->filter()->unique()->all())
            ->with('predecessorDependencies')
            ->get();
        if ($orderOps->isEmpty()) {
            return $scheduleOps;
        }

        $position = $this->sortOperationsTopologically($orderOps)->pluck('id')->flip();

        return $scheduleOps->sortBy(fn ($s) => $position[$s->production_order_operation_id] ?? PHP_INT_MAX)->values();
    }

    /**
     * Sort operations topologically (predecessors before successors) considering both
     * intra-routing previous_operation_id and cross-assembly predecessorDependencies.
     */
    public function sortOperationsTopologically(\Illuminate\Support\Collection $operations): \Illuminate\Support\Collection
    {
        $opMap = $operations->keyBy('id');
        $inDegree = [];
        $graph = [];

        foreach ($operations as $op) {
            $id = $op->id;
            if (!isset($inDegree[$id])) {
                $inDegree[$id] = 0;
            }
            if (!isset($graph[$id])) {
                $graph[$id] = [];
            }

            // 1. Intra-routing predecessor
            if ($op->previous_operation_id && $opMap->has($op->previous_operation_id)) {
                $predId = $op->previous_operation_id;
                $graph[$predId][] = $id;
                $inDegree[$id]++;
            }

            // 2. Cross-assembly predecessors
            if ($op->relationLoaded('predecessorDependencies')) {
                foreach ($op->predecessorDependencies as $predOp) {
                    if ($opMap->has($predOp->id)) {
                        $graph[$predOp->id][] = $id;
                        $inDegree[$id]++;
                    }
                }
            }
        }

        $queue = [];
        foreach ($inDegree as $id => $deg) {
            if ($deg === 0) {
                $queue[] = $id;
            }
        }

        // UR-10 (M-23 / M-24): the BOM order of the sub-assemblies is only an INDICATION for the scheduler — of the operations that are ready,
        // the one that comes first in the execution order is planned first (so the semi listed first in the BOM gets the earlier slot).
        // It is never a link between the sub-assemblies: nothing waits for it.
        $prioritised = $operations->isNotEmpty() && $operations->every(fn ($o) => $o->execution_order !== null);

        $sorted = collect();
        while (!empty($queue)) {
            if ($prioritised) {
                usort($queue, fn ($a, $b) => [(int) $opMap->get($a)->execution_order, (int) $a] <=> [(int) $opMap->get($b)->execution_order, (int) $b]);
            }
            $currId = array_shift($queue);
            $sorted->push($opMap->get($currId));

            foreach ($graph[$currId] as $succId) {
                $inDegree[$succId]--;
                if ($inDegree[$succId] === 0) {
                    $queue[] = $succId;
                }
            }
        }

        if ($sorted->count() < $operations->count()) {
            throw new \LogicException("Circular dependency detected in Production Order operations graph.");
        }

        return $sorted;
    }

    private function resolveCalendar(WorkCenter $wc, int $tenantId): ProductionCalendar
    {
        if ($wc->production_calendar_id) {
            $cal = ProductionCalendar::withoutGlobalScopes()->find($wc->production_calendar_id);
            if ($cal)
                return $cal;
        }

        $default = ProductionCalendar::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('is_default', true)
            ->first();

        if ($default)
            return $default;

        // Mon-Fri virtual fallback
        return new ProductionCalendar([
            'name' => 'Mon-Fri Fallback Calendar',
            'working_days' => [1, 2, 3, 4, 5],
        ]);
    }

    private function isWorkingDay(ProductionCalendar $calendar, Carbon $date, int $tenantId): bool
    {
        $dayOfWeek = $date->dayOfWeek;
        $workingDays = $calendar->working_days ?? [1, 2, 3, 4, 5];

        $dayNamesMap = [
            'sunday' => 0,
            'monday' => 1,
            'tuesday' => 2,
            'wednesday' => 3,
            'thursday' => 4,
            'friday' => 5,
            'saturday' => 6
        ];
        $workingDaysNormalized = array_map(function ($day) use ($dayNamesMap) {
            if (is_numeric($day)) {
                return (int) $day;
            }
            return $dayNamesMap[strtolower($day)] ?? $day;
        }, $workingDays);

        if (!in_array($dayOfWeek, $workingDaysNormalized)) {
            return false;
        }

        if ($calendar->id) {
            if (array_key_exists($calendar->id, $this->calendarHolidaysCache)) {
                if (isset($this->calendarHolidaysCache[$calendar->id][$date->toDateString()])) {
                    return false;
                }
            } else {
                $isHoliday = ProductionCalendarHoliday::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('production_calendar_id', $calendar->id)
                    ->whereDate('holiday_date', $date)
                    ->where('active', true)
                    ->exists();

                if ($isHoliday) {
                    return false;
                }
            }
        }

        return true;
    }

    public function validateMachineForScheduling(Machine $machine, int $workCenterId, ?int $tenantId = null): array
    {
        $tenantId = $tenantId ?? $machine->tenant_id;
        if ($machine->tenant_id !== $tenantId) {
            return [
                'valid' => false,
                'warning' => [
                    'code' => 'MACHINE_UNAVAILABLE',
                    'message' => "Machine [{$machine->name}] does not belong to this tenant.",
                    'severity' => 'warning',
                ],
            ];
        }

        if ($machine->section?->work_center_id !== $workCenterId) {
            return [
                'valid' => false,
                'warning' => [
                    'code' => 'MACHINE_UNAVAILABLE',
                    'message' => "Machine [{$machine->name}] does not belong to Work Center #{$workCenterId}.",
                    'severity' => 'warning',
                ],
            ];
        }

        if (!$machine->isActive()) {
            return [
                'valid' => false,
                'warning' => [
                    'code' => 'MACHINE_UNAVAILABLE',
                    'message' => "Machine [{$machine->name}] is not active (status: {$machine->status}).",
                    'severity' => 'warning',
                ],
            ];
        }

        if ($machine->isUnderMaintenance()) {
            return [
                'valid' => false,
                'warning' => [
                    'code' => 'MACHINE_UNDER_MAINTENANCE',
                    'message' => "Machine [{$machine->name}] is under maintenance.",
                    'severity' => 'warning',
                ],
            ];
        }

        if ($machine->isDecommissioned() || $machine->isInactive()) {
            return [
                'valid' => false,
                'warning' => [
                    'code' => 'MACHINE_UNAVAILABLE',
                    'message' => "Machine [{$machine->name}] is decommissioned or inactive.",
                    'severity' => 'warning',
                ],
            ];
        }

        return ['valid' => true];
    }

    private function calculateOverallUtilization(ProductionSchedule $schedule): float
    {
        $ops = $schedule->operations;
        if ($ops->isEmpty())
            return 0.00;

        $totalScheduled = $ops->sum('planned_duration_minutes');

        // Sum total daily capacities for the scheduled dates
        $workCenterIds = $ops->pluck('work_center_id')->filter()->unique();
        $minDate = $ops->min('planned_start');
        $maxDate = $ops->max('planned_finish');

        if (!$minDate || !$maxDate)
            return 0.00;

        $totalCapacity = 0.0;
        $date = $minDate->copy()->startOfDay();

        while ($date->lte($maxDate)) {
            foreach ($workCenterIds as $wcId) {
                if ($wcId) {
                    $totalCapacity += $this->calculateCapacity((int) $wcId, $date);
                }
            }
            $date->addDay();
        }

        if ($totalCapacity <= 0.0)
            return 100.00;

        return (float) round(min(100.00, ($totalScheduled / $totalCapacity) * 100.00), 2);
    }

    /**
     * Validate a generated schedule.
     *
     * @throws \LogicException on the first validation failure found.
     */
    public function validateSchedule(ProductionSchedule $schedule): void
    {
        $tenantId = $schedule->order->tenant_id;

        foreach ($schedule->operations()->with(['workCenter', 'machine'])->get() as $op) {
            if (!$op->work_center_id) {
                continue;
            }

            if (!$op->workCenter || !$op->workCenter->isActive()) {
                throw new \LogicException(
                    "Work Center for operation [{$op->sequence}] is inactive or missing."
                );
            }

            if ($op->machine_id && $op->machine) {
                if ($op->machine->tenant_id !== $tenantId) {
                    throw new \LogicException(
                        "Machine [{$op->machine->name}] does not belong to this tenant."
                    );
                }
                if ($op->machine->section?->work_center_id !== $op->work_center_id) {
                    throw new \LogicException(
                        "Machine [{$op->machine->name}] does not belong to Work Center [{$op->workCenter->name}]."
                    );
                }
                if (!$op->machine->isActive()) {
                    throw new \LogicException(
                        "Machine [{$op->machine->name}] is not active (status: {$op->machine->status})."
                    );
                }
            }
        }
    }

    /**
     * Get capacity utilization details for each work center in the schedule.
     *
     * @param  ProductionSchedule $schedule
     * @return array
     */
    public function getWorkCenterCapacityDetails(ProductionSchedule $schedule, ?string $groupBy = null): array
    {
        $ops = $schedule->operations;
        if ($ops->isEmpty())
            return [];

        $minDate = $ops->min('planned_start');
        $maxDate = $ops->max('planned_finish');
        if (!$minDate || !$maxDate)
            return [];

        $details = [];
        $groupedOps = $ops->groupBy('work_center_id');

        foreach ($groupedOps as $wcId => $wcOps) {
            if (!$wcId) {
                continue;
            }
            $wc = WorkCenter::withoutGlobalScopes()->find($wcId);
            if (!$wc)
                continue;

            $totalScheduled = $wcOps->sum('planned_duration_minutes');
            $totalCapacity = 0.0;

            $date = $minDate->copy()->startOfDay();
            while ($date->lte($maxDate)) {
                $totalCapacity += $this->calculateCapacity($wcId, $date);
                $date->addDay();
            }

            $utilization = $totalCapacity > 0 ? ($totalScheduled / $totalCapacity) * 100 : 100;

            $shiftsList = $wc->getEffectiveShifts(true)->pluck('name')->toArray();
            $calendarName = $wc->calendar ? $wc->calendar->name : 'Mon-Fri Fallback';
            $workingDays = $wc->calendar ? $wc->calendar->working_days : [1, 2, 3, 4, 5];

            $daysMap = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 0 => 'Sun'];
            $workingDaysStr = implode(', ', array_map(fn($d) => $daysMap[$d] ?? $d, $workingDays));

            $activeMachinesCount = $wc->activeMachines()->count();
            $activeBatchesCount = collect($this->workCenterResources($wc))->where('type', 'batch')->count();

            $dailyBreakdown = [];
            $date = $minDate->copy()->startOfDay();
            while ($date->lte($maxDate)) {
                $dateStr = $date->toDateString();
                $dayCapacity = $this->calculateCapacity($wcId, $date);

                $dayScheduled = 0.0;
                foreach ($wcOps as $op) {
                    $dayScheduled += $this->calculateOperationScheduledMinutesOnDate($op, $date);
                }

                $dailyBreakdown[] = [
                    'date' => $dateStr,
                    'carbon' => $date->copy(),
                    'day_name' => $date->format('l'),
                    'capacity_minutes' => $dayCapacity,
                    'scheduled_minutes' => $dayScheduled,
                ];
                $date->addDay();
            }

            // Determine grouping type
            $daysCount = $minDate->diffInDays($maxDate);
            $groupType = $groupBy ?: ($daysCount <= 14 ? 'day' : ($daysCount <= 90 ? 'week' : 'month'));

            $finalBreakdown = [];
            if ($groupType === 'week') {
                $weeks = [];
                foreach ($dailyBreakdown as $day) {
                    $monday = $day['carbon']->copy()->startOfWeek()->toDateString();
                    $weeks[$monday][] = $day;
                }

                foreach ($weeks as $monDate => $daysInWeek) {
                    $mon = Carbon::parse($monDate);
                    $sun = $mon->copy()->endOfWeek();

                    $scheduled = array_sum(array_column($daysInWeek, 'scheduled_minutes'));
                    $capacity = array_sum(array_column($daysInWeek, 'capacity_minutes'));

                    $finalBreakdown[] = [
                        'date' => $mon->format('d/m/Y') . ' - ' . $sun->format('d/m/Y'),
                        'day_name' => 'Week ' . $mon->format('W'),
                        'capacity_minutes' => $capacity,
                        'scheduled_minutes' => $scheduled,
                        'utilization' => $capacity > 0 ? min(100.00, ($scheduled / $capacity) * 100) : ($scheduled > 0 ? 100.00 : 0.00),
                    ];
                }
            } elseif ($groupType === 'month') {
                $months = [];
                foreach ($dailyBreakdown as $day) {
                    $monthKey = $day['carbon']->format('Y-m');
                    $months[$monthKey][] = $day;
                }

                foreach ($months as $monthKey => $daysInMonth) {
                    $mStart = Carbon::parse($monthKey . '-01');

                    $scheduled = array_sum(array_column($daysInMonth, 'scheduled_minutes'));
                    $capacity = array_sum(array_column($daysInMonth, 'capacity_minutes'));

                    $finalBreakdown[] = [
                        'date' => $mStart->format('F Y'),
                        'day_name' => 'Month',
                        'capacity_minutes' => $capacity,
                        'scheduled_minutes' => $scheduled,
                        'utilization' => $capacity > 0 ? min(100.00, ($scheduled / $capacity) * 100) : ($scheduled > 0 ? 100.00 : 0.00),
                    ];
                }
            } else {
                // Day breakdown
                foreach ($dailyBreakdown as $day) {
                    $finalBreakdown[] = [
                        'date' => $day['date'],
                        'day_name' => $day['day_name'],
                        'capacity_minutes' => $day['capacity_minutes'],
                        'scheduled_minutes' => $day['scheduled_minutes'],
                        'utilization' => $day['capacity_minutes'] > 0 ? min(100.00, ($day['scheduled_minutes'] / $day['capacity_minutes']) * 100) : ($day['scheduled_minutes'] > 0 ? 100.00 : 0.00),
                    ];
                }
            }

            $details[] = [
                'work_center' => $wc,
                'calendar_name' => $calendarName,
                'working_days' => $workingDaysStr,
                'shifts' => empty($shiftsList) ? 'No Active Shifts' : implode(', ', $shiftsList),
                'active_machines' => $activeMachinesCount,
                'active_batches' => $activeBatchesCount,
                'scheduled_minutes' => $totalScheduled,
                'capacity_minutes' => $totalCapacity,
                'utilization' => min(100.00, $utilization),
                'daily_breakdown' => $finalBreakdown,
                'group_type' => $groupType,
            ];
        }

        return $details;
    }

    public function calculateOperationScheduledMinutesOnDate($op, Carbon $date): float
    {
        $wc = $this->getCachedWorkCenter($op->work_center_id);
        if (!$wc)
            return 0.0;

        $tenantId = $wc->tenant_id;
        $calendar = $this->getCachedCalendar($wc, $tenantId);

        // SW-08: no early "holiday = 0" — the after-midnight part of the day before's night shift runs on this date
        // even when this date is a holiday. Each shift is worked only when the day it STARTS on is a working day.

        // SW-05: measure the operation against ITS OWN resource's shifts (a machine: its section's shifts,
        // a manual batch: its own shift) — never every shift of the work center. Two batches with the same or
        // overlapping timing are two resources, so a job on one batch is not counted again inside the other
        // batch's shift. Overlaps once, 24 h shifts in full (SW-06).
        $resource = [
            'section_id' => ($op->section_id ?? null) ?: null,
            'manual_production_id' => !empty($op->machine_id) ? null : (($op->section_manual_production_id ?? null) ?: null),
        ];
        $shifts = $this->resolveResourceShifts($wc, $resource);
        if ($shifts->isEmpty()) {
            return 0.0;
        }

        // SW-08: only the part of the operation that runs inside THIS calendar day's working time is counted here.
        // A job Mon 23:00 → Tue 03:00 on a Mon 22:00–06:00 night shift counts 1 h on Monday and 3 h on Tuesday —
        // on both days, each only with its own part (before: 4 h on Monday + 3 h again on Tuesday).
        $workingDays = [];
        $windows = $this->resourceWindowsInDay($shifts, $calendar, $date, $tenantId, $workingDays);

        $totalOverlap = 0.0;
        $opStart = $op->planned_start;
        $opFinish = $op->planned_finish;

        foreach ($windows as $window) {
            $wStart = $window['start'];
            $wEnd = $window['finish'];

            $overlapStart = $opStart->max($wStart);
            $overlapEnd = $opFinish->min($wEnd);

            if ($overlapStart->lt($overlapEnd)) {
                $totalOverlap += $overlapStart->diffInMinutes($overlapEnd);
            }
        }

        // Fallback for standard unlimited capacity scheduling (outside shifts) — only on a working day, as before
        // (a job outside every shift on a holiday / weekend counts 0)
        if ($totalOverlap === 0.0) {
            if (!$this->isWorkingDayCached($calendar, $date, $tenantId, $workingDays)) {
                return 0.0;
            }

            $dayStart = $date->copy()->startOfDay();
            $dayEnd = $date->copy()->endOfDay();

            $overlapStart = $opStart->max($dayStart);
            $overlapEnd = $opFinish->min($dayEnd);

            if ($overlapStart->lt($overlapEnd)) {
                $totalOverlap = $overlapStart->diffInMinutes($overlapEnd);
                // Proportional scale to match planned_duration_minutes if it spans multiple days
                $totalOpDuration = max(1.0, $opStart->diffInMinutes($opFinish));
                $ratio = min(1.0, $op->planned_duration_minutes / $totalOpDuration);
                return $totalOverlap * $ratio;
            }
            return 0.0;
        }

        $efficiency = $wc->efficiency_percentage ?? 100.0;
        if ($efficiency <= 0) {
            $efficiency = 100.0;
        }
        $efficiencyFactor = $efficiency / 100.0;

        return $totalOverlap * $efficiencyFactor;
    }

    /**
     * Check if a schedule has any MES or WIP execution history.
     */
    public function hasExecutionHistory(ProductionSchedule $schedule): bool
    {
        // 1. Started, paused or completed operations
        $hasExecutionStatus = ProductionScheduleOperation::where('production_schedule_id', $schedule->id)
            ->whereIn('status', [
                ProductionScheduleOperation::STATUS_RUNNING,
                ProductionScheduleOperation::STATUS_PAUSED,
                ProductionScheduleOperation::STATUS_COMPLETED
            ])
            ->exists();
        if ($hasExecutionStatus) {
            return true;
        }

        // 2. Actual start/finish times on schedule operations
        $hasActualTimes = ProductionScheduleOperation::where('production_schedule_id', $schedule->id)
            ->where(fn($q) => $q->whereNotNull('actual_start')->orWhereNotNull('actual_finish'))
            ->exists();
        if ($hasActualTimes) {
            return true;
        }

        // 3. Lookups on related progress logs, WIP records and quantities
        $schedOpIds = ProductionScheduleOperation::where('production_schedule_id', $schedule->id)->pluck('id')->toArray();
        if (!empty($schedOpIds)) {
            if (\App\Domains\Production\Models\ProductionWip::where('tenant_id', $schedule->tenant_id)->whereIn('current_schedule_operation_id', $schedOpIds)->exists()) {
                return true;
            }
        }

        $opIds = ProductionScheduleOperation::where('production_schedule_id', $schedule->id)
            ->pluck('production_order_operation_id')
            ->filter()
            ->toArray();

        if (!empty($opIds)) {
            if (\App\Domains\Production\Models\ProductionOrderProgressLog::where('tenant_id', $schedule->tenant_id)->whereIn('operation_id', $opIds)->exists()) {
                return true;
            }
            $hasQuantity = ProductionOrderOperation::whereIn('id', $opIds)
                ->where(fn($q) => $q->where('quantity_produced', '>', 0)
                    ->orWhere('quantity_rejected', '>', 0)
                    ->orWhere('quantity_scrapped', '>', 0))
                ->exists();
            if ($hasQuantity) {
                return true;
            }
        }

        return false;
    }

    /**
     * Perform an in-place reschedule of waiting/ready operations on a schedule.
     */
    public function partialReschedule(ProductionSchedule $schedule, Carbon $startDate, string $type = ProductionSchedule::TYPE_FORWARD): ProductionSchedule
    {
        return DB::transaction(function () use ($schedule, $startDate, $type) {
            // Lock schedule for update
            $schedule = ProductionSchedule::lockForUpdate()->findOrFail($schedule->id);
            $order = $schedule->order;
            if (!$order) {
                throw new \LogicException("Cannot reschedule: Production Order is missing for Schedule [{$schedule->schedule_number}].");
            }

            // UR-07 / SD-02 / SD-03: every operation that makes a sub-assembly is a predecessor of the operation that needs it
            app(SubAssemblyDependencyService::class)->ensure($order);

            $operations = $schedule->operations()->orderBy('sequence')->get();
            if ($operations->isEmpty()) {
                return $schedule;
            }
            // predecessors first (sub-assembly operations before the operation that needs them) — plain sequence order is not enough across BOM levels
            $operations = $this->sortScheduleOperationsTopologically($operations);

            $tenantId = $schedule->tenant_id;
            $scheduledData = [];

            // 1. Identify which operations are frozen
            $frozenOpIds = [];
            foreach ($operations as $op) {
                $isFrozen = in_array($op->status, [
                    ProductionScheduleOperation::STATUS_RUNNING,
                    ProductionScheduleOperation::STATUS_PAUSED,
                    ProductionScheduleOperation::STATUS_COMPLETED
                ]) || !is_null($op->actual_start) || !is_null($op->actual_finish) || (bool) $op->locked;

                if ($isFrozen) {
                    $frozenOpIds[] = $op->id;
                    $scheduledData[$op->id] = [
                        'sequence' => $op->sequence,
                        'parallel_group' => $op->orderOperation?->parallel_group,
                        'is_parallel' => $op->orderOperation?->is_parallel,
                        'planned_start' => $op->planned_start,
                        'planned_finish' => $op->planned_finish,
                        'order_op' => $op->orderOperation,
                    ];
                }
            }

            // 2. Reschedule only non-frozen (eligible pending) operations
            if ($type === ProductionSchedule::TYPE_FORWARD) {
                $isFirstPending = true;
                foreach ($operations as $op) {
                    if (in_array($op->id, $frozenOpIds)) {
                        continue;
                    }

                    // Calculate earliest start based on predecessors
                    $earliestStart = $this->calculateEarliestStartFromPredecessors(
                        $scheduledData,
                        $op->sequence,
                        $op->orderOperation?->parallel_group,
                        (bool) $op->orderOperation?->is_parallel,
                        $startDate,
                        (float) ($order->quantity_ordered ?? 1),
                        $op->orderOperation
                    );

                    $opTarget = (float) ($op->orderOperation?->target_produced_qty > 0 ? $op->orderOperation->target_produced_qty : ($order->quantity_ordered ?? 1.0));
                    $times = $this->calculateOperationTimes($op->orderOperation, $opTarget);
                    $duration = $times['total_minutes'];

                    // Find slot (H-01: an outsourced operation keeps its vendor lead time, calendar days, no resource)
                    if ($op->orderOperation?->is_external) {
                        $duration = (float) (app(SubcontractDates::class)->totalHours($op->orderOperation) * 60) ?: (float) $op->planned_duration_minutes;
                        $alloc = ['start' => $earliestStart->copy(), 'finish' => $this->addWorkingMinutes(null, $earliestStart->copy(), $duration), 'warnings' => []];
                    } else {
                        $alloc = $this->allocateOperationSlot($op->orderOperation, $earliestStart, $duration, $tenantId, true, [$op->id]);
                    }

                    $plannedStart = $alloc['start'] ?? $earliestStart->copy();
                    $plannedFinish = $alloc['finish'] ?? $earliestStart->copy()->addMinutes((int) ceil($duration));
                    $warnings = $alloc['warnings'] ?? [];
                    $machineId = $alloc['machine_id'] ?? null;
                    $batchId = $alloc['manual_production_id'] ?? null;
                    $priority = $alloc['priority'] ?? 1;

                    // Capture old values for audit logging
                    $oldStart = $op->planned_start;
                    $oldFinish = $op->planned_finish;
                    $oldMachineId = $op->machine_id;

                    $op->update([
                        'planned_start' => $plannedStart,
                        'planned_finish' => $plannedFinish,
                        'section_id' => $alloc['section_id'] ?? null,
                        'machine_id' => $machineId,
                        'section_manual_production_id' => $batchId,
                        'priority' => $priority,
                        'warnings' => $warnings,
                        'resource_id' => $this->resourceKey($machineId, $batchId, ($op->orderOperation?->is_external && !$op->work_center_id ? 'Vendor_' . ($op->orderOperation?->vendor_id ?? 'External') : 'WorkCenter_' . $op->work_center_id)),
                        'status' => $isFirstPending
                            ? ProductionScheduleOperation::STATUS_READY
                            : ProductionScheduleOperation::STATUS_WAITING,
                    ]);

                    $isFirstPending = false;

                    $scheduledData[$op->id] = [
                        'sequence' => $op->sequence,
                        'parallel_group' => $op->orderOperation?->parallel_group,
                        'is_parallel' => $op->orderOperation?->is_parallel,
                        'planned_start' => $plannedStart,
                        'planned_finish' => $plannedFinish,
                        'work_center_id' => $op->work_center_id,
                        'machine_id' => $machineId,
                        'order_op' => $op->orderOperation,
                    ];

                    // Write Event timeline entry
                    app(\App\Domains\Production\Services\ProductionEventService::class)->writeEvent($tenantId, [
                        'production_order_id' => $order->id,
                        'production_order_operation_id' => $op->production_order_operation_id,
                        'machine_id' => $machineId,
                        'event_type' => 'Schedule Rescheduled',
                        'title' => 'Operation Rescheduled',
                        'description' => "Operation Seq #{$op->sequence} Rescheduled: Start changed from {$oldStart?->format('Y-m-d H:i')} to {$plannedStart->format('Y-m-d H:i')}.",
                        'severity' => 'warning',
                        'event_source' => 'SchedulingService',
                        'metadata' => [
                            'old_start' => $oldStart?->toDateTimeString(),
                            'new_start' => $plannedStart->toDateTimeString(),
                            'old_finish' => $oldFinish?->toDateTimeString(),
                            'new_finish' => $plannedFinish->toDateTimeString(),
                            'old_machine_id' => $oldMachineId,
                            'new_machine_id' => $machineId,
                        ],
                    ]);
                }
            } else {
                // BACKWARD scheduling
                $reversedOps = $operations->reverse();
                foreach ($reversedOps as $op) {
                    if (in_array($op->id, $frozenOpIds)) {
                        continue;
                    }

                    $latestFinish = $this->calculateLatestFinishFromSuccessors(
                        $scheduledData,
                        $op->sequence,
                        $op->orderOperation?->parallel_group,
                        (bool) $op->orderOperation?->is_parallel,
                        $startDate,
                        (float) ($order->quantity_ordered ?? 1),
                        $op->orderOperation
                    );

                    $opTarget = (float) ($op->orderOperation?->target_produced_qty > 0 ? $op->orderOperation->target_produced_qty : ($order->quantity_ordered ?? 1.0));
                    $times = $this->calculateOperationTimes($op->orderOperation, $opTarget);
                    $duration = $times['total_minutes'];

                    if ($op->orderOperation?->is_external) {
                        // H-01: vendor lead time backwards from the latest finish, calendar days, no resource
                        $duration = (float) (app(SubcontractDates::class)->totalHours($op->orderOperation) * 60) ?: (float) $op->planned_duration_minutes;
                        $alloc = ['start' => $latestFinish->copy()->subMinutes((int) ceil($duration)), 'finish' => $latestFinish->copy(), 'warnings' => []];
                    } else {
                        $alloc = $this->allocateOperationSlot($op->orderOperation, $latestFinish, $duration, $tenantId, false, [$op->id]);
                    }

                    $plannedStart = $alloc['start'] ?? $latestFinish->copy()->subMinutes((int) ceil($duration));
                    $plannedFinish = $alloc['finish'] ?? $latestFinish->copy();
                    $warnings = $alloc['warnings'] ?? [];
                    $machineId = $alloc['machine_id'] ?? null;
                    $batchId = $alloc['manual_production_id'] ?? null;
                    $priority = $alloc['priority'] ?? 1;

                    $oldStart = $op->planned_start;
                    $oldFinish = $op->planned_finish;
                    $oldMachineId = $op->machine_id;

                    $op->update([
                        'planned_start' => $plannedStart,
                        'planned_finish' => $plannedFinish,
                        'section_id' => $alloc['section_id'] ?? null,
                        'machine_id' => $machineId,
                        'section_manual_production_id' => $batchId,
                        'priority' => $priority,
                        'warnings' => $warnings,
                        'resource_id' => $this->resourceKey($machineId, $batchId, ($op->orderOperation?->is_external && !$op->work_center_id ? 'Vendor_' . ($op->orderOperation?->vendor_id ?? 'External') : 'WorkCenter_' . $op->work_center_id)),
                        'status' => ProductionScheduleOperation::STATUS_WAITING,
                    ]);

                    $scheduledData[$op->id] = [
                        'sequence' => $op->sequence,
                        'parallel_group' => $op->orderOperation?->parallel_group,
                        'is_parallel' => $op->orderOperation?->is_parallel,
                        'planned_start' => $plannedStart,
                        'planned_finish' => $plannedFinish,
                        'work_center_id' => $op->work_center_id,
                        'machine_id' => $machineId,
                        'order_op' => $op->orderOperation,
                    ];

                    app(\App\Domains\Production\Services\ProductionEventService::class)->writeEvent($tenantId, [
                        'production_order_id' => $order->id,
                        'production_order_operation_id' => $op->production_order_operation_id,
                        'machine_id' => $machineId,
                        'event_type' => 'Schedule Rescheduled',
                        'title' => 'Operation Rescheduled',
                        'description' => "Operation Seq #{$op->sequence} Rescheduled: Start changed from {$oldStart?->format('Y-m-d H:i')} to {$plannedStart->format('Y-m-d H:i')}.",
                        'severity' => 'warning',
                        'event_source' => 'SchedulingService',
                        'metadata' => [
                            'old_start' => $oldStart?->toDateTimeString(),
                            'new_start' => $plannedStart->toDateTimeString(),
                            'old_finish' => $oldFinish?->toDateTimeString(),
                            'new_finish' => $plannedFinish->toDateTimeString(),
                            'old_machine_id' => $oldMachineId,
                            'new_machine_id' => $machineId,
                        ],
                    ]);
                }
            }

            // Update Capacity Utilization
            $schedule->update([
                'capacity_utilization' => $this->calculateOverallUtilization($schedule),
            ]);

            return $schedule;
        });
    }
}
