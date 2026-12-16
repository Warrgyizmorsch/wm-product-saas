<?php

namespace App\Domains\Production\Services;

use App\Domains\Production\Models\ProductionScheduleOperation;
use App\Domains\Production\Models\ProductionShift;
use App\Domains\Production\Models\SectionManualProduction;
use App\Domains\Production\Models\WorkCenterSection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class OperationShiftContextService
{
    /**
     * Resolve the active or most applicable shift for an operation at the given moment.
     * Priority: manual batch shift -> section assigned shifts -> work center shifts -> tenant active fallback.
     */
    public function resolveActiveShift(ProductionScheduleOperation $schedOp, ?Carbon $at = null): ?ProductionShift
    {
        $now = $at?->copy() ?? now();
        ['shifts' => $pool] = $this->resolveShiftPool($schedOp);

        if ($pool->isEmpty()) {
            return null;
        }

        $activeMatches = $pool->filter(
            fn (ProductionShift $shift): bool => $this->findActiveWindow($shift, $now) !== null
        )->values();

        if ($activeMatches->isNotEmpty()) {
            if ($schedOp->active_shift_id) {
                $pinned = $activeMatches->firstWhere('id', (int) $schedOp->active_shift_id);
                if ($pinned instanceof ProductionShift) {
                    return $pinned;
                }
            }

            if (!empty($schedOp->shift_code)) {
                $byCode = $activeMatches->firstWhere('code', $schedOp->shift_code);
                if ($byCode instanceof ProductionShift) {
                    return $byCode;
                }
            }

            return $activeMatches->first();
        }

        if (!empty($schedOp->shift_code)) {
            $byCode = $pool->firstWhere('code', $schedOp->shift_code);
            if ($byCode instanceof ProductionShift) {
                return $byCode;
            }
        }

        // Between shifts: pick the shift whose window boundary (start or end) is closest to $now.
        $opStart = $schedOp->actual_start ?? $schedOp->orderOperation?->actual_start_time;

        return $pool->sortBy(function (ProductionShift $shift) use ($now, $opStart): int {
            $window = $this->findApplicableWindow($shift, $now, $opStart);

            return min(
                abs($now->timestamp - $window['start']->timestamp),
                abs($now->timestamp - $window['end']->timestamp)
            );
        })->first();
    }

    /**
     * Return full shift timer context for a scheduled operation.
     *
     * @return array<string, mixed>
     */
    public function getShiftContext(
        ProductionScheduleOperation $schedOp,
        int $warningMinutes = 15,
        ?Carbon $now = null
    ): array {
        $now = $now?->copy() ?? now();
        $tenantId = $this->resolveTenantId($schedOp);
        $opStart = $schedOp->actual_start ?? $schedOp->orderOperation?->actual_start_time;

        $shift = null;
        $source = 'none';

        if ($schedOp->active_shift_id) {
            $pinned = ProductionShift::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->find($schedOp->active_shift_id);

            if ($pinned instanceof ProductionShift) {
                $shift = $pinned;
                $source = 'pinned';
            }
        }

        if (!$shift) {
            ['shifts' => $pool, 'source' => $poolSource] = $this->resolveShiftPool($schedOp);
            if ($pool->isNotEmpty()) {
                $shift = $this->resolveActiveShiftFromPool($pool, $schedOp, $now, $opStart);
                $source = $poolSource;
            }
        }

        $isSnoozed = $schedOp->shift_warning_snoozed_until !== null
            && $schedOp->shift_warning_snoozed_until->gt($now);

        $hasAutoPauseScheduled = $schedOp->auto_pause_at !== null
            && $schedOp->auto_pause_at->gt($now);

        $autoPausePending = $schedOp->auto_pause_at !== null
            && $schedOp->auto_pause_at->lte($now);

        $isOvertime = (bool) $schedOp->is_overtime;

        if (!$shift) {
            return [
                'has_shift'                     => false,
                'shift_id'                      => null,
                'shift_name'                    => null,
                'shift_code'                    => null,
                'start_time'                    => null,
                'end_time'                      => null,
                'is_overnight'                  => false,
                'overtime_allowed'              => false,
                'shift_start_at'                => null,
                'shift_end_at'                  => null,
                'seconds_remaining'             => null,
                'seconds_until_end'             => null,
                'minutes_remaining'             => null,
                'is_in_shift'                   => false,
                'is_nearing_end'                => false,
                'has_ended'                     => false,
                'is_snoozed'                    => $isSnoozed,
                'shift_warning_snoozed_until'   => $schedOp->shift_warning_snoozed_until?->toIso8601String(),
                'auto_pause_at'                 => $schedOp->auto_pause_at?->toIso8601String(),
                'has_auto_pause_scheduled'      => $hasAutoPauseScheduled,
                'auto_pause_pending'            => $autoPausePending,
                'is_overtime'                   => $isOvertime,
                'overtime_started_at'           => $schedOp->overtime_started_at?->toIso8601String(),
                'exact_close_warned_at'         => $schedOp->exact_close_warned_at?->toIso8601String(),
                'should_show_nearing_warning'   => false,
                'should_show_exact_close_prompt'=> false,
                'source'                        => 'none',
            ];
        }

        $window = $this->findApplicableWindow($shift, $now, $opStart);
        $shiftStart = $window['start'];
        $shiftEnd = $window['end'];
        $isInShift = (bool) $window['is_active'];
        $hasEnded = (bool) $window['has_ended'];

        $secondsUntilEnd = $shiftEnd->timestamp - $now->timestamp;
        $secondsRemaining = max(0, $secondsUntilEnd);
        $minutesRemaining = round($secondsRemaining / 60, 2);
        $isNearingEnd = $isInShift
            && $secondsRemaining > 0
            && $secondsRemaining <= ($warningMinutes * 60);

        $isRunning = $schedOp->isRunning();

        return [
            'has_shift'                     => true,
            'shift_id'                      => (int) $shift->id,
            'shift_name'                    => $shift->name,
            'shift_code'                    => $shift->code,
            'start_time'                    => substr((string) $shift->start_time, 0, 5),
            'end_time'                      => substr((string) $shift->end_time, 0, 5),
            'is_overnight'                  => (bool) $window['is_overnight'],
            'overtime_allowed'              => (bool) $shift->overtime_allowed,
            'shift_start_at'                => $shiftStart->toIso8601String(),
            'shift_end_at'                  => $shiftEnd->toIso8601String(),
            'seconds_remaining'             => $secondsRemaining,
            'seconds_until_end'             => $secondsUntilEnd,
            'minutes_remaining'             => $minutesRemaining,
            'is_in_shift'                   => $isInShift,
            'is_nearing_end'                => $isNearingEnd,
            'has_ended'                     => $hasEnded,
            'is_snoozed'                    => $isSnoozed,
            'shift_warning_snoozed_until'   => $schedOp->shift_warning_snoozed_until?->toIso8601String(),
            'auto_pause_at'                 => $schedOp->auto_pause_at?->toIso8601String(),
            'has_auto_pause_scheduled'      => $hasAutoPauseScheduled,
            'auto_pause_pending'            => $autoPausePending,
            'is_overtime'                   => $isOvertime,
            'overtime_started_at'           => $schedOp->overtime_started_at?->toIso8601String(),
            'exact_close_warned_at'         => $schedOp->exact_close_warned_at?->toIso8601String(),
            'should_show_nearing_warning'   => $isRunning && $isNearingEnd && !$isSnoozed && !$isOvertime && !$hasAutoPauseScheduled,
            'should_show_exact_close_prompt'=> $isRunning && $hasEnded && !$isOvertime && !$hasAutoPauseScheduled,
            'source'                        => $source,
        ];
    }

    /**
     * Resolve candidate active shifts following the resource hierarchy:
     * manual batch shift -> section assigned shifts -> work center shifts -> tenant active fallback.
     *
     * @return array{shifts: Collection<int, ProductionShift>, source: string}
     */
    public function resolveShiftPool(ProductionScheduleOperation $schedOp): array
    {
        $tenantId = $this->resolveTenantId($schedOp);
        if ($tenantId <= 0) {
            return ['shifts' => collect(), 'source' => 'none'];
        }

        $orderOp = $schedOp->orderOperation;

        // 1. Manual batch shift
        $manualBatchId = $schedOp->section_manual_production_id ?? $orderOp?->section_manual_production_id;
        if ($manualBatchId) {
            $batch = SectionManualProduction::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereNull('deleted_at')
                ->find($manualBatchId);

            if ($batch && $batch->shift_id) {
                $shift = ProductionShift::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('active', true)
                    ->find($batch->shift_id);

                if ($shift instanceof ProductionShift) {
                    return ['shifts' => collect([$shift]), 'source' => 'manual_batch'];
                }
            }
        }

        // 2. Section assigned shifts
        $sectionId = $schedOp->section_id
            ?? $schedOp->machine?->section_id
            ?? $orderOp?->section_id
            ?? $orderOp?->machine?->section_id;

        if ($sectionId) {
            $section = WorkCenterSection::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereNull('deleted_at')
                ->find($sectionId);

            if ($section) {
                $shiftIds = $section->getAssignedShiftIds();
                if (!empty($shiftIds)) {
                    $shifts = ProductionShift::withoutGlobalScopes()
                        ->where('tenant_id', $tenantId)
                        ->whereIn('id', $shiftIds)
                        ->where('active', true)
                        ->orderBy('id')
                        ->get();

                    if ($shifts->isNotEmpty()) {
                        return ['shifts' => $shifts, 'source' => 'section'];
                    }
                }
            }
        }

        // 3. Work center shifts (union of active sections' assigned shifts)
        $workCenterId = $schedOp->work_center_id ?? $orderOp?->work_center_id;
        if ($workCenterId) {
            $sections = WorkCenterSection::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('work_center_id', $workCenterId)
                ->where('status', WorkCenterSection::STATUS_ACTIVE)
                ->whereNull('deleted_at')
                ->get();

            $wcShiftIds = [];
            foreach ($sections as $sec) {
                foreach ($sec->getAssignedShiftIds() as $sid) {
                    $wcShiftIds[$sid] = $sid;
                }
            }

            if (!empty($wcShiftIds)) {
                $shifts = ProductionShift::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->whereIn('id', array_values($wcShiftIds))
                    ->where('active', true)
                    ->orderBy('id')
                    ->get();

                if ($shifts->isNotEmpty()) {
                    return ['shifts' => $shifts, 'source' => 'work_center'];
                }
            }
        }

        // 4. Tenant active shift fallback
        $fallbackShifts = ProductionShift::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('active', true)
            ->orderBy('id')
            ->get();

        if ($fallbackShifts->isNotEmpty()) {
            return ['shifts' => $fallbackShifts, 'source' => 'tenant_fallback'];
        }

        return ['shifts' => collect(), 'source' => 'none'];
    }

    /**
     * Find the currently active window of a shift at $at, or null if $at is outside the shift.
     *
     * @return array{start: Carbon, end: Carbon, is_overnight: bool}|null
     */
    private function findActiveWindow(ProductionShift $shift, Carbon $at): ?array
    {
        foreach ($this->buildCandidateWindows($shift, $at) as $window) {
            if ($at->gte($window['start']) && $at->lt($window['end'])) {
                return $window;
            }
        }

        return null;
    }

    /**
     * Find the applicable shift window (active now, most recently ended after operation start, or next upcoming).
     *
     * @return array{start: Carbon, end: Carbon, is_active: bool, has_ended: bool, is_overnight: bool}
     */
    private function findApplicableWindow(
        ProductionShift $shift,
        Carbon $at,
        ?Carbon $operationStart = null
    ): array {
        $candidates = $this->buildCandidateWindows($shift, $at);

        foreach ($candidates as $window) {
            if ($at->gte($window['start']) && $at->lt($window['end'])) {
                return $window + ['is_active' => true, 'has_ended' => false];
            }
        }

        // Look for the most recent ended shift window relevant to this operation run.
        $ended = collect($candidates)
            ->filter(function (array $window) use ($at, $operationStart): bool {
                if ($window['end']->gt($at)) {
                    return false;
                }

                // If operation started early before today's shift began, do not treat yesterday's shift as ended.
                if ($operationStart !== null) {
                    return $window['end']->gt($operationStart);
                }

                return true;
            })
            ->sortByDesc(fn (array $window): int => $window['end']->timestamp)
            ->first();

        if ($ended !== null) {
            return $ended + ['is_active' => false, 'has_ended' => true];
        }

        $upcoming = collect($candidates)
            ->filter(fn (array $window): bool => $window['start']->gt($at))
            ->sortBy(fn (array $window): int => $window['start']->timestamp)
            ->first();

        if ($upcoming !== null) {
            return $upcoming + ['is_active' => false, 'has_ended' => false];
        }

        return $candidates[1] + ['is_active' => false, 'has_ended' => false];
    }

    /**
     * Build shift occurrence windows for yesterday, today, and tomorrow relative to $referenceTime.
     *
     * @return array<int, array{start: Carbon, end: Carbon, is_overnight: bool}>
     */
    private function buildCandidateWindows(ProductionShift $shift, Carbon $referenceTime): array
    {
        $startStr = !empty($shift->start_time) ? (string) $shift->start_time : '00:00:00';
        $endStr = !empty($shift->end_time) ? (string) $shift->end_time : '00:00:00';
        $baseDay = $referenceTime->copy()->startOfDay();

        $windows = [];
        foreach ([-1, 0, 1] as $dayOffset) {
            $day = $baseDay->copy()->addDays($dayOffset);
            $wStart = $day->copy()->setTimeFromTimeString($startStr);
            $wEnd = $day->copy()->setTimeFromTimeString($endStr);
            $isOvernight = $wEnd->lte($wStart);

            if ($isOvernight) {
                $wEnd->addDay();
            }

            $windows[] = [
                'start'        => $wStart,
                'end'          => $wEnd,
                'is_overnight' => $isOvernight,
            ];
        }

        return $windows;
    }

    private function resolveActiveShiftFromPool(
        Collection $pool,
        ProductionScheduleOperation $schedOp,
        Carbon $now,
        ?Carbon $opStart
    ): ProductionShift {
        $activeMatches = $pool->filter(
            fn (ProductionShift $shift): bool => $this->findActiveWindow($shift, $now) !== null
        )->values();

        if ($activeMatches->isNotEmpty()) {
            if (!empty($schedOp->shift_code)) {
                $byCode = $activeMatches->firstWhere('code', $schedOp->shift_code);
                if ($byCode instanceof ProductionShift) {
                    return $byCode;
                }
            }

            return $activeMatches->first();
        }

        if (!empty($schedOp->shift_code)) {
            $byCode = $pool->firstWhere('code', $schedOp->shift_code);
            if ($byCode instanceof ProductionShift) {
                return $byCode;
            }
        }

        return $pool->sortBy(function (ProductionShift $shift) use ($now, $opStart): int {
            $window = $this->findApplicableWindow($shift, $now, $opStart);

            return min(
                abs($now->timestamp - $window['start']->timestamp),
                abs($now->timestamp - $window['end']->timestamp)
            );
        })->first();
    }

    private function resolveTenantId(ProductionScheduleOperation $schedOp): int
    {
        return (int) (
            $schedOp->tenant_id
            ?: $schedOp->schedule?->tenant_id
            ?: $schedOp->order?->tenant_id
            ?: 0
        );
    }
}
