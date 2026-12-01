<?php

namespace App\Domains\Production\Services;

use App\Domains\Production\Models\ProductionMachineDowntime;
use App\Domains\Production\Models\ProductionMachineStateHistory;
use App\Domains\Production\Models\ProductionOrderOperation;
use App\Domains\Production\Models\ProductionOrderProgressLog;
use App\Domains\Production\Models\ProductionScheduleOperation;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class OeeCalculationService
{
    private const DEFAULT_CYCLE_MINUTES = 2.5;
    private const DEFAULT_SHIFT_MINUTES = 480.0;

    /**
     * Calculate OEE for a single machine across [$start, $end].
     */
    public function calculateForMachine(int $tenantId, int $machineId, Carbon $start, Carbon $end): array
    {
        $plannedRunTime = $this->calculateMachinePlannedMinutes($tenantId, $machineId, $start, $end);

        $downtimes = ProductionMachineDowntime::where('tenant_id', $tenantId)
            ->where('machine_id', $machineId)
            ->where('start_time', '<', $end)
            ->where(function ($q) use ($start): void {
                $q->whereNull('end_time')
                    ->orWhere('end_time', '>', $start);
            })
            ->get();

        $downtimeMinutes = $this->calculateClippedDowntimeMinutes($downtimes, $start, $end);

        $logs = ProductionOrderProgressLog::with('operation.routingOperation')
            ->where('tenant_id', $tenantId)
            ->where('machine_id', $machineId)
            ->whereBetween('recorded_at', [$start, $end])
            ->get();

        return $this->computeOeeMetrics($logs, $plannedRunTime, $downtimeMinutes);
    }

    /**
     * Resolve planned run minutes for a machine in [$start, $end]:
     * 1) Clipped scheduled operations overlapping the window, ignoring cancelled/skipped.
     * 2) Fallback: machine section's snapshot unique_operating_hours (or 8h default) * spanned days.
     */
    public function calculateMachinePlannedMinutes(int $tenantId, int $machineId, Carbon $start, Carbon $end): float
    {
        $scheduledOps = ProductionScheduleOperation::where('tenant_id', $tenantId)
            ->where('machine_id', $machineId)
            ->whereNotIn('status', [
                ProductionScheduleOperation::STATUS_CANCELLED,
                ProductionScheduleOperation::STATUS_SKIPPED,
            ])
            ->where('planned_start', '<', $end)
            ->where('planned_finish', '>', $start)
            ->get(['planned_start', 'planned_finish', 'planned_duration_minutes']);

        $plannedRunTime = 0.0;
        foreach ($scheduledOps as $op) {
            if ($op->planned_start && $op->planned_finish) {
                $overlapStart = $op->planned_start->gt($start) ? $op->planned_start : $start;
                $overlapEnd   = $op->planned_finish->lt($end) ? $op->planned_finish : $end;
                if ($overlapEnd->gt($overlapStart)) {
                    $plannedRunTime += $overlapStart->diffInSeconds($overlapEnd) / 60.0;
                }
            } else {
                $plannedRunTime += (float) ($op->planned_duration_minutes ?? 0.0);
            }
        }

        if ($plannedRunTime > 0.0) {
            return round($plannedRunTime, 4);
        }

        $sectionHours = (float) DB::table('production_machines')
            ->join('production_work_center_section_calculations as calc', 'calc.section_id', '=', 'production_machines.section_id')
            ->where('production_machines.tenant_id', $tenantId)
            ->where('production_machines.id', $machineId)
            ->orderByDesc('calc.id')
            ->value('calc.unique_operating_hours');

        $dailyShiftMinutes = $sectionHours > 0 ? ($sectionHours * 60.0) : self::DEFAULT_SHIFT_MINUTES;
        $days = max(1, (int) $start->copy()->startOfDay()->diffInDays($end->copy()->startOfDay()) + 1);

        return round($dailyShiftMinutes * $days, 4);
    }

    /**
     * Sum downtime duration (in minutes) clipped to [$start, $end], including open downtimes up to min(now(), $end).
     */
    public function calculateClippedDowntimeMinutes(Collection $downtimes, Carbon $start, Carbon $end): float
    {
        $now = Carbon::now();
        $openCap = $end->lt($now) ? $end : $now;
        $minutes = 0.0;

        foreach ($downtimes as $dt) {
            if ($dt->start_time) {
                $dtStart = Carbon::parse($dt->start_time);
                $dtEnd   = $dt->end_time ? Carbon::parse($dt->end_time) : $openCap;
                $clipStart = $dtStart->gt($start) ? $dtStart : $start;
                $clipEnd   = $dtEnd->lt($end) ? $dtEnd : $end;
                if ($clipEnd->gt($clipStart)) {
                    $minutes += $clipStart->diffInSeconds($clipEnd) / 60.0;
                }
            } else {
                $minutes += max(0.0, (float) ($dt->duration_minutes ?? 0.0));
            }
        }

        return round($minutes, 4);
    }

    /**
     * Calculate Six Big Losses for a machine across [$start, $end].
     */
    public function calculateSixBigLosses(int $tenantId, int $machineId, Carbon $start, Carbon $end): array
    {
        $oeeMetrics = $this->calculateForMachine($tenantId, $machineId, $start, $end);

        $overlappingDowntimes = ProductionMachineDowntime::where('tenant_id', $tenantId)
            ->where('machine_id', $machineId)
            ->where('start_time', '<', $end)
            ->where(function ($q) use ($start): void {
                $q->whereNull('end_time')
                    ->orWhere('end_time', '>', $start);
            })
            ->get();

        // 1. Equipment Failure (Breakdowns)
        $equipmentFailure = $this->calculateClippedDowntimeMinutes(
            $overlappingDowntimes->whereIn('category', ['Breakdown', 'Corrective Maintenance']),
            $start,
            $end
        );

        // 2. Setup & Adjustment
        $setupAdjustment = $this->calculateClippedDowntimeMinutes(
            $overlappingDowntimes->whereIn('category', ['Setup', 'Tool Change', 'Calibration']),
            $start,
            $end
        );

        // 3. Minor Stops (< 5 minutes idle states)
        $minorStops = (float) ProductionMachineStateHistory::where('tenant_id', $tenantId)
            ->where('machine_id', $machineId)
            ->where('state', 'Idle')
            ->where('duration_seconds', '<', 300)
            ->whereBetween('started_at', [$start, $end])
            ->sum('duration_seconds') / 60.0;

        // 4. Reduced Speed (Net run time exceeding ideal cycle time from real op standards)
        $netRunTime = (float) ($oeeMetrics['run_time_minutes'] ?? 0.0);
        $expectedProcessTime = (float) ($oeeMetrics['expected_production_time_minutes'] ?? 0.0);
        $reducedSpeed = $expectedProcessTime > 0
            ? max(0.0, $netRunTime - $expectedProcessTime - $minorStops)
            : 0.0;

        // 5. Startup Rejects (First execution operation or lowest sequence per order)
        $periodLogs = ProductionOrderProgressLog::with('operation')
            ->where('tenant_id', $tenantId)
            ->where('machine_id', $machineId)
            ->whereBetween('recorded_at', [$start, $end])
            ->get();

        $orderIds = $periodLogs->pluck('production_order_id')->filter()->unique()->values();
        $minSeqByOrder = $orderIds->isEmpty()
            ? collect()
            : ProductionOrderOperation::where('tenant_id', $tenantId)
                ->whereIn('production_order_id', $orderIds)
                ->selectRaw('production_order_id, MIN(sequence) as min_seq')
                ->groupBy('production_order_id')
                ->pluck('min_seq', 'production_order_id');

        $startupRejects = 0.0;
        foreach ($periodLogs as $log) {
            $op = $log->operation;
            if (!$op) {
                continue;
            }
            $isFirstExec = ($op->execution_order !== null && (int) $op->execution_order === 1)
                || ((int) $op->sequence === (int) ($minSeqByOrder[$log->production_order_id] ?? -1));

            if ($isFirstExec) {
                $startupRejects += (float) $log->quantity_scrapped + (float) $log->quantity_rejected;
            }
        }

        // 6. Production Rejects (In-process defects after startup)
        $totalScrap = (float) $oeeMetrics['scrapped_quantity'] + (float) $oeeMetrics['rejected_quantity'];
        $productionRejects = max(0.0, $totalScrap - $startupRejects);

        return [
            'equipment_failure_minutes' => round($equipmentFailure, 2),
            'setup_adjustment_minutes'  => round($setupAdjustment, 2),
            'minor_stops_minutes'       => round($minorStops, 2),
            'reduced_speed_minutes'     => round($reducedSpeed, 2),
            'startup_rejects_count'     => round($startupRejects, 4),
            'production_rejects_count'  => round($productionRejects, 4),
        ];
    }

    /**
     * Calculate OEE for a work center by traversing sections -> machines.
     */
    public function calculateForWorkCenter(int $tenantId, int $wcId, Carbon $start, Carbon $end): array
    {
        $machines = DB::table('production_machines')
            ->join('production_work_center_sections', 'production_work_center_sections.id', '=', 'production_machines.section_id')
            ->where('production_machines.tenant_id', $tenantId)
            ->where('production_work_center_sections.work_center_id', $wcId)
            ->whereNull('production_work_center_sections.deleted_at')
            ->whereNull('production_machines.deleted_at')
            ->select('production_machines.id')
            ->get();

        if ($machines->isEmpty()) {
            return [
                'availability'  => 0.00,
                'performance'   => 0.00,
                'quality'       => 0.00,
                'oee'           => 0.00,
                'machine_count' => 0,
            ];
        }

        $availSum = 0.0;
        $perfSum  = 0.0;
        $qualSum  = 0.0;
        $oeeSum   = 0.0;

        foreach ($machines as $machine) {
            $metrics = $this->calculateForMachine($tenantId, (int) $machine->id, $start, $end);
            $availSum += $metrics['availability'];
            $perfSum  += $metrics['performance'];
            $qualSum  += $metrics['quality'];
            $oeeSum   += $metrics['oee'];
        }

        $count = $machines->count();

        return [
            'availability'  => round($availSum / $count, 2),
            'performance'   => round($perfSum / $count, 2),
            'quality'       => round($qualSum / $count, 2),
            'oee'           => round($oeeSum / $count, 2),
            'machine_count' => $count,
        ];
    }

    /**
     * Calculate OEE for a production order.
     */
    public function calculateForOrder(int $tenantId, int $orderId): array
    {
        $start = Carbon::now()->subMonths(6);
        $end   = Carbon::now();

        $plannedRunTime = (float) ProductionScheduleOperation::where('tenant_id', $tenantId)
            ->where('production_order_id', $orderId)
            ->whereNotIn('status', [
                ProductionScheduleOperation::STATUS_CANCELLED,
                ProductionScheduleOperation::STATUS_SKIPPED,
            ])
            ->sum('planned_duration_minutes');

        if ($plannedRunTime <= 0.0) {
            $plannedRunTime = (float) ProductionOrderOperation::where('tenant_id', $tenantId)
                ->where('production_order_id', $orderId)
                ->sum('total_time_planned');
        }
        if ($plannedRunTime <= 0.0) {
            $plannedRunTime = self::DEFAULT_SHIFT_MINUTES;
        }

        $downtimes = ProductionMachineDowntime::where('tenant_id', $tenantId)
            ->where('production_order_id', $orderId)
            ->get();
        $downtimeMinutes = $this->calculateClippedDowntimeMinutes($downtimes, $start, $end);

        $logs = ProductionOrderProgressLog::with('operation.routingOperation')
            ->where('tenant_id', $tenantId)
            ->where('production_order_id', $orderId)
            ->get();

        $metrics = $this->computeOeeMetrics($logs, $plannedRunTime, $downtimeMinutes);

        return [
            'availability' => $metrics['availability'],
            'performance'  => $metrics['performance'],
            'quality'      => $metrics['quality'],
            'oee'          => $metrics['oee'],
        ];
    }

    /**
     * Shared OEE math engine:
     * - quantity_produced is already good output (PX-14)
     * - processing_time_planned stores batch total (divide by target_produced_qty for per-unit standard)
     * - 0 attempted production yields 0 performance (never false 100%); 0 good with scrap yields 0 quality
     */
    private function computeOeeMetrics(Collection $logs, float $plannedRunTime, float $downtimeMinutes): array
    {
        $runTime = max(0.0, $plannedRunTime - $downtimeMinutes);

        $goodQty   = (float) $logs->sum('quantity_produced');
        $rejected  = (float) $logs->sum('quantity_rejected');
        $scrapped  = (float) $logs->sum('quantity_scrapped');
        $attempted = $goodQty + $rejected + $scrapped;

        $expectedProductionTime = 0.0;
        foreach ($logs as $log) {
            $logUnits = (float) $log->quantity_produced + (float) $log->quantity_rejected + (float) $log->quantity_scrapped;
            if ($logUnits <= 0.0) {
                continue;
            }

            $op = $log->operation;
            $routingOp = $op?->routingOperation;
            $unitCycle = 0.0;

            if ($op && (float) $op->processing_time_planned > 0) {
                $target = (float) ($op->target_produced_qty ?? 0.0);
                $unitCycle = $target > 0
                    ? ((float) $op->processing_time_planned / $target)
                    : (float) ($routingOp?->processing_time_minutes ?? $op->processing_time_planned);
            } elseif ($routingOp && (float) $routingOp->processing_time_minutes > 0) {
                $unitCycle = (float) $routingOp->processing_time_minutes;
            }

            if ($routingOp && (float) $routingOp->setup_time_per_piece_minutes > 0) {
                $unitCycle += (float) $routingOp->setup_time_per_piece_minutes;
            }

            if ($unitCycle <= 0.0) {
                $unitCycle = self::DEFAULT_CYCLE_MINUTES;
            }

            $expectedProductionTime += ($logUnits * $unitCycle);
        }

        $availability = $plannedRunTime > 0.0 ? ($runTime / $plannedRunTime) : 0.0;
        $performance  = ($runTime > 0.0 && $attempted > 0.0)
            ? min(1.0, $expectedProductionTime / $runTime)
            : 0.0;
        $quality      = $attempted > 0.0
            ? ($goodQty / $attempted)
            : 1.0;

        $oee = $availability * $performance * $quality * 100.0;

        return [
            'planned_run_time_minutes'         => round($plannedRunTime, 2),
            'run_time_minutes'                 => round($runTime, 2),
            'downtime_minutes'                 => round($downtimeMinutes, 2),
            'expected_production_time_minutes' => round($expectedProductionTime, 2),
            'total_produced'                   => round($goodQty, 4),
            'good_quantity'                    => round($goodQty, 4),
            'rejected_quantity'                => round($rejected, 4),
            'scrapped_quantity'                => round($scrapped, 4),
            'attempted_quantity'               => round($attempted, 4),
            'availability'                     => round($availability * 100.0, 2),
            'performance'                      => round($performance * 100.0, 2),
            'quality'                          => round($quality * 100.0, 2),
            'oee'                              => round($oee, 2),
        ];
    }
}
