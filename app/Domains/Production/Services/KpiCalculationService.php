<?php

namespace App\Domains\Production\Services;

use App\Domains\Production\Models\Machine;
use App\Domains\Production\Models\ProductionKpiTarget;
use App\Domains\Production\Models\ProductionOrder;
use App\Domains\Production\Models\ProductionOrderOperation;
use App\Domains\Production\Models\ProductionOrderProgressLog;
use App\Domains\Production\Models\ProductionScheduleOperation;
use App\Domains\Production\Models\WorkCenter;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class KpiCalculationService
{
    private readonly OeeCalculationService $oeeService;

    public function __construct(?OeeCalculationService $oeeService = null)
    {
        $this->oeeService = $oeeService ?? app(OeeCalculationService::class);
    }

    /**
     * Get target, calculate variance and status for a KPI.
     */
    public function getKpiWithTargetsAndVariance(int $tenantId, string $kpiName, float $currentValue): array
    {
        $targetRecord = ProductionKpiTarget::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('kpi_name', $kpiName)
            ->first();

        $defaultTarget = match ($kpiName) {
            'oee'          => 85.00,
            'availability' => 90.00,
            'performance'  => 95.00,
            'quality'      => 99.00,
            'throughput'   => 100.00,
            'utilization'  => 80.00,
            'scrap_rate'   => 2.00,
            'downtime'     => 10.00,
            default        => 0.00,
        };

        $targetValue = $targetRecord ? (float) $targetRecord->target_value : $defaultTarget;
        $variance = $currentValue - $targetValue;

        // For scrap and downtime, lower than target is favorable ("Above Target" / within limit).
        $lowerIsBetter = in_array($kpiName, ['scrap_rate', 'downtime'], true);

        if (abs($variance) < 0.0001) {
            $status = 'On Target';
        } elseif ($lowerIsBetter) {
            $status = $variance < 0 ? 'Above Target' : 'Below Target';
        } else {
            $status = $variance > 0 ? 'Above Target' : 'Below Target';
        }

        return [
            'kpi_name'      => $kpiName,
            'current_value' => round($currentValue, 2),
            'target_value'  => round($targetValue, 2),
            'variance'      => round($variance, 2),
            'status'        => $status,
            'lower_is_better' => $lowerIsBetter,
        ];
    }

    /**
     * Get production order counts, planned vs actual volume, and schedule adherence.
     */
    public function getProductionSummary(int $tenantId, array $filters = []): array
    {
        $start = empty($filters['date_start']) ? Carbon::today()->startOfDay() : Carbon::parse($filters['date_start']);
        $end   = empty($filters['date_end']) ? Carbon::today()->endOfDay() : Carbon::parse($filters['date_end']);

        $query = ProductionOrder::where('tenant_id', $tenantId)
            ->where(function ($q) use ($start, $end): void {
                $q->whereBetween('created_at', [$start, $end])
                    ->orWhere(function ($dateQ) use ($start, $end): void {
                        $dateQ->whereDate('start_date', '<=', $end->toDateString())
                            ->whereDate('end_date', '>=', $start->toDateString());
                    })
                    ->orWhereHas('progressLogs', fn ($lq) => $lq->whereBetween('recorded_at', [$start, $end]));
            });

        if (!empty($filters['work_center_id'])) {
            $wcId = (int) $filters['work_center_id'];
            $query->whereHas('operations', fn ($oq) => $oq->where('work_center_id', $wcId));
        }
        if (!empty($filters['machine_id'])) {
            $mId = (int) $filters['machine_id'];
            $query->whereHas('operations', fn ($oq) => $oq->where(function ($mq) use ($mId): void {
                $mq->where('machine_id', $mId)->orWhere('machine_used_id', $mId);
            }));
        }

        $orders = $query->get();

        $created   = $orders->whereBetween('created_at', [$start, $end])->count() ?: $orders->count();
        $released  = $orders->where('status', ProductionOrder::STATUS_RELEASED)->count();
        $completed = $orders->whereIn('status', [ProductionOrder::STATUS_COMPLETED, ProductionOrder::STATUS_CLOSED])->count();
        $delayed   = $orders->where('status', ProductionOrder::STATUS_IN_PROGRESS)
            ->filter(fn ($o) => $o->end_date && $o->end_date->isPast())
            ->count();
        $cancelled = $orders->where('status', ProductionOrder::STATUS_CANCELLED)->count();

        $plannedQty = (float) $orders->sum('quantity_ordered');
        $actualQty  = (float) $orders->sum('quantity_produced');

        // Schedule adherence across due/completed operations in [$start, $end]
        $schedQuery = ProductionScheduleOperation::where('tenant_id', $tenantId)
            ->whereNotIn('status', [ProductionScheduleOperation::STATUS_CANCELLED, ProductionScheduleOperation::STATUS_SKIPPED])
            ->whereBetween('planned_finish', [$start, $end])
            ->where(function ($q): void {
                $q->where('status', ProductionScheduleOperation::STATUS_COMPLETED)
                    ->orWhere('planned_finish', '<=', now());
            });

        if (!empty($filters['work_center_id'])) {
            $schedQuery->where('work_center_id', (int) $filters['work_center_id']);
        }
        if (!empty($filters['machine_id'])) {
            $schedQuery->where('machine_id', (int) $filters['machine_id']);
        }

        $totalSched = (clone $schedQuery)->count();
        $scheduleAdherence = 100.00;
        if ($totalSched > 0) {
            $onTimeSched = (clone $schedQuery)
                ->whereNotNull('actual_finish')
                ->whereColumn('actual_finish', '<=', 'planned_finish')
                ->count();
            $scheduleAdherence = ($onTimeSched / $totalSched) * 100.0;
        }

        return [
            'orders_created'     => $created,
            'orders_released'    => $released,
            'orders_completed'   => $completed,
            'orders_delayed'     => $delayed,
            'orders_cancelled'   => $cancelled,
            'planned_quantity'   => round($plannedQty, 4),
            'actual_quantity'    => round($actualQty, 4),
            'schedule_adherence' => round($scheduleAdherence, 2),
        ];
    }

    /**
     * Get time- and capacity-based asset utilizations (machines, operators, work centers).
     */
    public function getUtilizations(int $tenantId, array $filters = []): array
    {
        $start = empty($filters['date_start']) ? Carbon::today()->startOfDay() : Carbon::parse($filters['date_start']);
        $end   = empty($filters['date_end']) ? Carbon::today()->endOfDay() : Carbon::parse($filters['date_end']);
        $wcId  = !empty($filters['work_center_id']) ? (int) $filters['work_center_id'] : null;
        $mId   = !empty($filters['machine_id']) ? (int) $filters['machine_id'] : null;

        // 1. Machine Utilization: logged run + setup time vs planned machine time
        $machinesQuery = DB::table('production_machines')
            ->join('production_work_center_sections', 'production_work_center_sections.id', '=', 'production_machines.section_id')
            ->where('production_machines.tenant_id', $tenantId)
            ->where('production_machines.status', Machine::STATUS_ACTIVE)
            ->whereNull('production_machines.deleted_at')
            ->whereNull('production_work_center_sections.deleted_at');

        if ($wcId) {
            $machinesQuery->where('production_work_center_sections.work_center_id', $wcId);
        }
        if ($mId) {
            $machinesQuery->where('production_machines.id', $mId);
        }

        $machineIds = $machinesQuery->pluck('production_machines.id');

        $totalPlannedMachineMins = 0.0;
        foreach ($machineIds as $machineId) {
            $totalPlannedMachineMins += $this->oeeService->calculateMachinePlannedMinutes($tenantId, (int) $machineId, $start, $end);
        }

        $loggedMachineMins = $machineIds->isEmpty()
            ? 0.0
            : (float) DB::table('production_order_progress_logs')
                ->where('tenant_id', $tenantId)
                ->whereIn('machine_id', $machineIds)
                ->whereBetween('recorded_at', [$start, $end])
                ->selectRaw('COALESCE(SUM(setup_minutes_logged + run_minutes_logged), 0) as total_mins')
                ->value('total_mins');

        $machineUtilization = $totalPlannedMachineMins > 0
            ? min(100.0, ($loggedMachineMins / $totalPlannedMachineMins) * 100.0)
            : 0.0;

        // 2. Operator Utilization: production workers active in window vs assigned production workforce
        $wcEmployeeQuery = DB::table('production_work_center_employees')
            ->where('tenant_id', $tenantId)
            ->where('active', true);
        if ($wcId) {
            $wcEmployeeQuery->where('work_center_id', $wcId);
        }
        $assignedEmployeeIds = $wcEmployeeQuery->pluck('employee_id')->filter()->unique();
        $totalOperators = $assignedEmployeeIds->count();

        $activeOperatorUserIds = DB::table('production_operator_assignments')
            ->where('tenant_id', $tenantId)
            ->whereIn('status', ['accepted', 'completed'])
            ->whereBetween('created_at', [$start, $end])
            ->pluck('user_id')
            ->merge(
                DB::table('production_order_progress_logs')
                    ->where('tenant_id', $tenantId)
                    ->whereBetween('recorded_at', [$start, $end])
                    ->when($wcId, function ($q) use ($wcId): void {
                        $q->whereIn('operation_id', DB::table('production_order_operations')->where('work_center_id', $wcId)->pluck('id'));
                    })
                    ->when($mId, fn ($q) => $q->where('machine_id', $mId))
                    ->pluck('recorded_by')
            )
            ->filter()
            ->unique();

        if ($totalOperators <= 0) {
            $totalOperators = DB::table('production_operator_assignments')
                ->where('tenant_id', $tenantId)
                ->distinct('user_id')
                ->count('user_id');
            $activeCount = $activeOperatorUserIds->count();
            $totalOperators = max($totalOperators, $activeCount);
        } else {
            $activeCount = $activeOperatorUserIds->count();
        }

        $operatorUtilization = $totalOperators > 0
            ? min(100.0, ($activeCount / $totalOperators) * 100.0)
            : 0.0;

        // 3. Work Center Utilization: logged op execution minutes vs available WC planned shift minutes
        $wcQuery = WorkCenter::where('tenant_id', $tenantId)
            ->where('status', WorkCenter::STATUS_ACTIVE)
            ->with('latestCalculation');
        if ($wcId) {
            $wcQuery->where('id', $wcId);
        }
        $workCenters = $wcQuery->get();

        $days = max(1, (int) $start->copy()->startOfDay()->diffInDays($end->copy()->startOfDay()) + 1);
        $totalWcPlannedMins = 0.0;
        $wcIds = [];
        foreach ($workCenters as $wc) {
            $wcIds[] = $wc->id;
            $hours = (float) ($wc->latestCalculation?->unique_operating_hours ?? 0.0);
            $totalWcPlannedMins += ($hours > 0 ? $hours * 60.0 : 480.0) * $days;
        }

        $wcLoggedMins = empty($wcIds)
            ? 0.0
            : (float) DB::table('production_order_progress_logs as l')
                ->join('production_order_operations as op', 'op.id', '=', 'l.operation_id')
                ->where('l.tenant_id', $tenantId)
                ->whereIn('op.work_center_id', $wcIds)
                ->whereBetween('l.recorded_at', [$start, $end])
                ->selectRaw('COALESCE(SUM(l.setup_minutes_logged + l.run_minutes_logged), 0) as mins')
                ->value('mins');

        $wcUtilization = $totalWcPlannedMins > 0
            ? min(100.0, ($wcLoggedMins / $totalWcPlannedMins) * 100.0)
            : 0.0;

        return [
            'machine_utilization'     => round($machineUtilization, 2),
            'operator_utilization'    => round($operatorUtilization, 2),
            'work_center_utilization' => round($wcUtilization, 2),
        ];
    }

    /**
     * Get per-unit cycle, setup, processing, and queue waiting times respecting filters.
     */
    public function getCycleTimes(int $tenantId, array $filters = []): array
    {
        $opsQuery = ProductionOrderOperation::where('tenant_id', $tenantId)
            ->where('status', ProductionOrderOperation::STATUS_COMPLETED);

        if (!empty($filters['date_start']) && !empty($filters['date_end'])) {
            $start = Carbon::parse($filters['date_start']);
            $end   = Carbon::parse($filters['date_end']);
            $opsQuery->where(function ($q) use ($start, $end): void {
                $q->whereBetween('actual_end_time', [$start, $end])
                    ->orWhere(function ($sub) use ($start, $end): void {
                        $sub->whereNull('actual_end_time')
                            ->whereBetween('updated_at', [$start, $end]);
                    });
            });
        }
        if (!empty($filters['work_center_id'])) {
            $opsQuery->where('work_center_id', (int) $filters['work_center_id']);
        }
        if (!empty($filters['machine_id'])) {
            $mId = (int) $filters['machine_id'];
            $opsQuery->where(function ($q) use ($mId): void {
                $q->where('machine_id', $mId)->orWhere('machine_used_id', $mId);
            });
        }

        $completedOps = $opsQuery->get(['setup_time_actual', 'processing_time_actual', 'quantity_produced']);
        $opCount = $completedOps->count();

        $avgSetup = $opCount > 0 ? ((float) $completedOps->sum('setup_time_actual') / $opCount) : 0.0;

        // Per-unit processing time (avoid summing full batch hours as a single unit's cycle time)
        $totalUnits = (float) $completedOps->sum('quantity_produced');
        $totalProc  = (float) $completedOps->sum('processing_time_actual');
        $avgProcessPerUnit = $totalUnits > 0
            ? ($totalProc / $totalUnits)
            : ($opCount > 0 ? ($totalProc / $opCount) : 0.0);

        $avgCycle = $avgSetup + $avgProcessPerUnit;

        // Average Waiting Time: delay between planned_start and actual_start (Carbon 3 signed diff)
        $schedQuery = ProductionScheduleOperation::where('tenant_id', $tenantId)
            ->whereNotNull('actual_start')
            ->whereNotNull('planned_start');

        if (!empty($filters['date_start']) && !empty($filters['date_end'])) {
            $schedQuery->whereBetween('actual_start', [$filters['date_start'], $filters['date_end']]);
        }
        if (!empty($filters['work_center_id'])) {
            $schedQuery->where('work_center_id', (int) $filters['work_center_id']);
        }
        if (!empty($filters['machine_id'])) {
            $schedQuery->where('machine_id', (int) $filters['machine_id']);
        }

        $schedules = $schedQuery->get(['planned_start', 'actual_start']);

        $waitSum = 0.0;
        $waitCount = 0;
        foreach ($schedules as $s) {
            if ($s->actual_start && $s->planned_start) {
                $delayMinutes = $s->planned_start->diffInMinutes($s->actual_start, false);
                $waitSum += max(0.0, (float) $delayMinutes);
                $waitCount++;
            }
        }
        $avgWait = $waitCount > 0 ? ($waitSum / $waitCount) : 0.00;

        return [
            'avg_setup_time'      => round($avgSetup, 4),
            'avg_processing_time' => round($avgProcessPerUnit, 4),
            'avg_cycle_time'      => round($avgCycle, 4),
            'avg_waiting_time'    => round($avgWait, 2),
        ];
    }

    /**
     * Get quality, yield, scrap, and rejects statistics respecting date/WC/machine filters.
     */
    public function getScrapAndRejects(int $tenantId, array $filters = []): array
    {
        $logs = ProductionOrderProgressLog::where('tenant_id', $tenantId);

        if (!empty($filters['date_start']) && !empty($filters['date_end'])) {
            $logs->whereBetween('recorded_at', [$filters['date_start'], $filters['date_end']]);
        }
        if (!empty($filters['machine_id'])) {
            $mId = (int) $filters['machine_id'];
            $logs->where(function ($q) use ($mId): void {
                $q->where('machine_id', $mId)
                    ->orWhereHas('operation', fn ($oq) => $oq->where('machine_id', $mId)->orWhere('machine_used_id', $mId));
            });
        }
        if (!empty($filters['work_center_id'])) {
            $wcId = (int) $filters['work_center_id'];
            $logs->where(function ($q) use ($wcId): void {
                $q->whereHas('operation', fn ($oq) => $oq->where('work_center_id', $wcId))
                    ->orWhereHas('machine.section', fn ($sq) => $sq->where('work_center_id', $wcId));
            });
        }

        $allLogs = $logs->get();

        $produced = (float) $allLogs->sum('quantity_produced');
        $rejected = (float) $allLogs->sum('quantity_rejected');
        $scrapped = (float) $allLogs->sum('quantity_scrapped');
        $totalInput = $produced + $rejected + $scrapped;

        $scrapRate  = $totalInput > 0 ? ($scrapped / $totalInput) * 100.0 : 0.00;
        $rejectRate = $totalInput > 0 ? ($rejected / $totalInput) * 100.0 : 0.00;
        $yield      = $totalInput > 0 ? ($produced / $totalInput) * 100.0 : 100.00;

        return [
            'scrap_rate'  => round($scrapRate, 2),
            'reject_rate' => round($rejectRate, 2),
            'yield'       => round($yield, 2),
            'produced'    => round($produced, 4),
        ];
    }
}
