<?php

namespace App\Domains\Production\Services;

use App\Domains\Production\Models\Machine;
use App\Domains\Production\Models\ProductionMachineDowntime;
use App\Domains\Production\Models\ProductionOrderOperation;
use App\Domains\Production\Models\ProductionScheduleOperation;
use App\Domains\Production\Models\SectionManualProduction;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class DashboardRefreshService
{
    public function __construct(
        private readonly OeeCalculationService $oeeService,
        private readonly KpiCalculationService $kpiService
    ) {}

    /**
     * Refresh data for the executive dashboard.
     */
    public function refreshExecutiveDashboard(int $tenantId, array $filters = []): array
    {
        $start = empty($filters['date_start']) ? Carbon::today()->startOfDay() : Carbon::parse($filters['date_start'])->startOfDay();
        $end   = empty($filters['date_end']) ? Carbon::today()->endOfDay() : Carbon::parse($filters['date_end'])->endOfDay();

        $filters['date_start'] = $start->toDateTimeString();
        $filters['date_end']   = $end->toDateTimeString();

        $summary      = $this->kpiService->getProductionSummary($tenantId, $filters);
        $utilizations = $this->kpiService->getUtilizations($tenantId, $filters);
        $scrapStats   = $this->kpiService->getScrapAndRejects($tenantId, $filters);
        $cycleTimes   = $this->kpiService->getCycleTimes($tenantId, $filters);

        // Machines via sections (production_machines.work_center_id was removed)
        $machinesQuery = DB::table('production_machines')
            ->leftJoin('production_work_center_sections', 'production_work_center_sections.id', '=', 'production_machines.section_id')
            ->where('production_machines.tenant_id', $tenantId)
            ->whereNull('production_machines.deleted_at')
            ->select('production_machines.*');

        if (!empty($filters['work_center_id'])) {
            $machinesQuery->where('production_work_center_sections.work_center_id', (int) $filters['work_center_id']);
        }
        if (!empty($filters['machine_id'])) {
            $machinesQuery->where('production_machines.id', (int) $filters['machine_id']);
        }

        $machines = $machinesQuery->get();

        $oeeSum = 0.0;
        $availSum = 0.0;
        $perfSum = 0.0;
        $qualSum = 0.0;
        $totalPlannedMins = 0.0;
        $totalDowntimeMins = 0.0;
        $totalRunMinutes = 0.0;
        $totalGoodUnits = 0.0;

        $machineOees = [];
        $lossesAgg = [
            'equipment_failure_minutes' => 0.0,
            'setup_adjustment_minutes'  => 0.0,
            'minor_stops_minutes'       => 0.0,
            'reduced_speed_minutes'     => 0.0,
            'startup_rejects_count'     => 0.0,
            'production_rejects_count'  => 0.0,
        ];

        $andonCounts = [
            'Running'     => 0,
            'Idle'        => 0,
            'Setup'       => 0,
            'Breakdown'   => 0,
            'Maintenance' => 0,
            'Offline'     => 0,
        ];

        foreach ($machines as $m) {
            $mOee    = $this->oeeService->calculateForMachine($tenantId, (int) $m->id, $start, $end);
            $mLosses = $this->oeeService->calculateSixBigLosses($tenantId, (int) $m->id, $start, $end);

            $oeeSum   += $mOee['oee'];
            $availSum += $mOee['availability'];
            $perfSum  += $mOee['performance'];
            $qualSum  += $mOee['quality'];
            $totalPlannedMins  += $mOee['planned_run_time_minutes'];
            $totalDowntimeMins += $mOee['downtime_minutes'];
            $totalRunMinutes   += $mOee['run_time_minutes'];
            $totalGoodUnits    += $mOee['good_quantity'];

            $machineOees[] = [
                'machine_id'   => $m->id,
                'code'         => $m->code,
                'name'         => $m->name,
                'oee'          => $mOee['oee'],
                'availability' => $mOee['availability'],
                'performance'  => $mOee['performance'],
                'quality'      => $mOee['quality'],
            ];

            $lossesAgg['equipment_failure_minutes'] += $mLosses['equipment_failure_minutes'];
            $lossesAgg['setup_adjustment_minutes']  += $mLosses['setup_adjustment_minutes'];
            $lossesAgg['minor_stops_minutes']       += $mLosses['minor_stops_minutes'];
            $lossesAgg['reduced_speed_minutes']     += $mLosses['reduced_speed_minutes'];
            $lossesAgg['startup_rejects_count']     += $mLosses['startup_rejects_count'];
            $lossesAgg['production_rejects_count']  += $mLosses['production_rejects_count'];

            $rawState = strtolower((string) ($m->current_state ?? 'Offline'));
            $stateKey = match ($rawState) {
                'running'                          => 'Running',
                'setup'                            => 'Setup',
                'breakdown'                        => 'Breakdown',
                'maintenance'                      => 'Maintenance',
                'idle', 'waiting', 'waiting material', 'waiting operator' => 'Idle',
                default                            => 'Offline',
            };
            $andonCounts[$stateKey]++;
        }

        $machineCount = $machines->count();
        $avgOee   = $machineCount > 0 ? ($oeeSum / $machineCount) : 0.0;
        $avgAvail = $machineCount > 0 ? ($availSum / $machineCount) : 0.0;
        $avgPerf  = $machineCount > 0 ? ($perfSum / $machineCount) : 0.0;
        $avgQual  = $machineCount > 0 ? ($qualSum / $machineCount) : 0.0;

        $downtimeRate = $totalPlannedMins > 0 ? round(($totalDowntimeMins / $totalPlannedMins) * 100.0, 2) : 0.0;
        $runHours = $totalRunMinutes > 0 ? ($totalRunMinutes / 60.0) : 0.0;
        $throughputRate = $runHours > 0 ? round($totalGoodUnits / $runHours, 2) : 0.0;

        return [
            'today_oee'          => $this->kpiService->getKpiWithTargetsAndVariance($tenantId, 'oee', $avgOee),
            'availability_kpi'   => $this->kpiService->getKpiWithTargetsAndVariance($tenantId, 'availability', $avgAvail),
            'performance_kpi'    => $this->kpiService->getKpiWithTargetsAndVariance($tenantId, 'performance', $avgPerf),
            'quality_kpi'        => $this->kpiService->getKpiWithTargetsAndVariance($tenantId, 'quality', $avgQual),
            'throughput_kpi'     => $this->kpiService->getKpiWithTargetsAndVariance($tenantId, 'throughput', $throughputRate),
            'utilization_kpi'    => $this->kpiService->getKpiWithTargetsAndVariance($tenantId, 'utilization', $utilizations['machine_utilization'] ?? 0.0),
            'production_summary' => $summary,
            'utilizations'       => $utilizations,
            'cycle_times'        => $cycleTimes,
            'scrap_stats'        => $scrapStats,
            'six_big_losses'     => $lossesAgg,
            'andon_counts'       => $andonCounts,
            'machine_oees'       => $machineOees,
            'downtime_rate'      => $downtimeRate,
            'throughput_rate'    => $throughputRate,
            'timestamp'          => now()->toIso8601String(),
        ];
    }

    /**
     * Refresh individual machine OEE, run hours, status.
     */
    public function refreshMachineDashboard(int $tenantId, int $machineId): array
    {
        $start = Carbon::today()->startOfDay();
        $end   = Carbon::today()->endOfDay();

        $machine = DB::table('production_machines')
            ->where('id', $machineId)
            ->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->first();

        if (!$machine) {
            throw new \InvalidArgumentException('Machine not found or access denied.');
        }

        $metrics = $this->oeeService->calculateForMachine($tenantId, $machineId, $start, $end);
        $losses  = $this->oeeService->calculateSixBigLosses($tenantId, $machineId, $start, $end);

        return [
            'machine_id'    => $machineId,
            'name'          => $machine->name ?? 'Unknown',
            'current_state' => $machine->current_state ?? 'Unknown',
            'metrics'       => $metrics,
            'losses'        => $losses,
            'timestamp'     => now()->toIso8601String(),
        ];
    }

    /**
     * Refresh work center load, efficiency, running machines.
     */
    public function refreshWorkCenterDashboard(int $tenantId, int $wcId): array
    {
        $start = Carbon::today()->startOfDay();
        $end   = Carbon::today()->endOfDay();

        $wc = DB::table('production_work_centers')
            ->where('id', $wcId)
            ->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->first();

        if (!$wc) {
            throw new \InvalidArgumentException('Work Center not found or access denied.');
        }

        $metrics = $this->oeeService->calculateForWorkCenter($tenantId, $wcId, $start, $end);

        $machineStates = DB::table('production_machines')
            ->join('production_work_center_sections', 'production_work_center_sections.id', '=', 'production_machines.section_id')
            ->where('production_machines.tenant_id', $tenantId)
            ->where('production_work_center_sections.work_center_id', $wcId)
            ->whereNull('production_work_center_sections.deleted_at')
            ->whereNull('production_machines.deleted_at')
            ->select('production_machines.current_state', 'production_machines.status')
            ->get();

        $total   = $machineStates->count();
        $running = $machineStates->filter(fn ($m) => strtolower((string) ($m->current_state ?? '')) === 'running')->count();

        // Real planned schedule load vs WC shift capacity for today
        $scheduledOps = ProductionScheduleOperation::where('tenant_id', $tenantId)
            ->where('work_center_id', $wcId)
            ->whereNotIn('status', [
                ProductionScheduleOperation::STATUS_CANCELLED,
                ProductionScheduleOperation::STATUS_SKIPPED,
            ])
            ->where('planned_start', '<', $end)
            ->where('planned_finish', '>', $start)
            ->get(['planned_start', 'planned_finish', 'planned_duration_minutes']);

        $scheduledMinutes = 0.0;
        foreach ($scheduledOps as $op) {
            if ($op->planned_start && $op->planned_finish) {
                $s = $op->planned_start->gt($start) ? $op->planned_start : $start;
                $e = $op->planned_finish->lt($end) ? $op->planned_finish : $end;
                if ($e->gt($s)) {
                    $scheduledMinutes += $s->diffInSeconds($e) / 60.0;
                }
            } else {
                $scheduledMinutes += (float) ($op->planned_duration_minutes ?? 0.0);
            }
        }

        $wcHours = (float) DB::table('production_work_center_calculations')
            ->where('tenant_id', $tenantId)
            ->where('work_center_id', $wcId)
            ->orderByDesc('id')
            ->value('unique_operating_hours');

        $activeSlotCount = max(1, $machineStates->where('status', Machine::STATUS_ACTIVE)->count());
        $dailyCapMins = ($wcHours > 0 ? ($wcHours * 60.0) : 480.0) * $activeSlotCount;
        $capacityLoadPct = $dailyCapMins > 0 ? min(100.0, round(($scheduledMinutes / $dailyCapMins) * 100.0, 2)) : 0.0;

        return [
            'work_center_id'    => $wcId,
            'work_center_name'  => $wc->name,
            'work_center_code'  => $wc->code,
            'metrics'           => $metrics,
            'running_machines'  => $running,
            'total_machines'    => $total,
            'capacity_load_pct' => $capacityLoadPct,
            'timestamp'         => now()->toIso8601String(),
        ];
    }

    /**
     * Refresh Live Andon status board (Machines + Manual Batches; active ops only).
     */
    public function refreshAndonBoard(int $tenantId): array
    {
        $start = Carbon::today()->startOfDay();
        $end   = Carbon::today()->endOfDay();

        $machines = DB::table('production_machines')
            ->leftJoin('production_work_center_sections', 'production_work_center_sections.id', '=', 'production_machines.section_id')
            ->where('production_machines.tenant_id', $tenantId)
            ->whereNull('production_machines.deleted_at')
            ->select('production_machines.*', 'production_work_center_sections.work_center_id')
            ->get();

        $workCenters = DB::table('production_work_centers')
            ->where('tenant_id', $tenantId)
            ->pluck('name', 'id');

        $states = [];
        $runningCount = 0;
        $idleCount = 0;
        $setupCount = 0;
        $breakdownCount = 0;
        $maintenanceCount = 0;
        $offlineCount = 0;
        $totalOeeSum = 0.0;

        // Preload currently active operations only (never COMPLETED)
        $machineIds = $machines->pluck('id')->all();
        $activeOpsByMachine = empty($machineIds)
            ? collect()
            : ProductionOrderOperation::with(['order', 'operator'])
                ->where('tenant_id', $tenantId)
                ->whereIn('status', [
                    ProductionOrderOperation::STATUS_RUNNING,
                    ProductionOrderOperation::STATUS_PAUSED,
                    ProductionOrderOperation::STATUS_READY,
                ])
                ->where(function ($q) use ($machineIds): void {
                    $q->whereIn('machine_used_id', $machineIds)
                        ->orWhereIn('machine_id', $machineIds);
                })
                ->orderByRaw("CASE WHEN status = 'running' THEN 1 WHEN status = 'paused' THEN 2 ELSE 3 END")
                ->orderByDesc('updated_at')
                ->get();

        foreach ($machines as $m) {
            $mOee = $this->oeeService->calculateForMachine($tenantId, (int) $m->id, $start, $end);
            $totalOeeSum += $mOee['oee'];

            $activeOp = $activeOpsByMachine->first(function ($op) use ($m): bool {
                return (int) $op->machine_used_id === (int) $m->id
                    || (int) $op->machine_id === (int) $m->id;
            });

            $operatorName = '—';
            $activeOrder  = '—';
            $activeOpName = '—';
            $qtyProduced  = 0.0;

            if ($activeOp) {
                $operatorName = $activeOp->operator?->name ?? '—';
                $activeOrder  = $activeOp->order?->order_number ?? '—';
                $activeOpName = $activeOp->name;
                $qtyProduced  = (float) $activeOp->quantity_produced;
            }

            $state = $m->current_state ?? 'Offline';
            match (strtolower($state)) {
                'running'                                                  => $runningCount++,
                'idle', 'waiting', 'waiting material', 'waiting operator'  => $idleCount++,
                'setup'                                                    => $setupCount++,
                'breakdown'                                                => $breakdownCount++,
                'maintenance'                                              => $maintenanceCount++,
                default                                                    => $offlineCount++,
            };

            $states[] = [
                'machine_id'           => $m->id,
                'code'                 => $m->code,
                'name'                 => $m->name,
                'work_center_name'     => $workCenters[$m->work_center_id] ?? '—',
                'current_state'        => $state,
                'current_state_reason' => $m->current_state_reason ?? '—',
                'operator_name'        => $operatorName,
                'active_order'         => $activeOrder,
                'active_op_name'       => $activeOpName,
                'qty_produced'         => $qtyProduced,
                'today_oee'            => round($mOee['oee'], 2),
                'availability'         => round($mOee['availability'], 2),
                'performance'          => round($mOee['performance'], 2),
                'quality'              => round($mOee['quality'], 2),
            ];
        }

        // Also surface active Manual Production Batches (WC-12)
        $manualBatches = SectionManualProduction::where('tenant_id', $tenantId)
            ->where('active', true)
            ->with(['section.workCenter', 'shift'])
            ->get();

        $batchIds = $manualBatches->pluck('id')->all();
        $activeOpsByBatch = empty($batchIds)
            ? collect()
            : ProductionOrderOperation::with(['order', 'operator'])
                ->where('tenant_id', $tenantId)
                ->whereIn('section_manual_production_id', $batchIds)
                ->whereIn('status', [
                    ProductionOrderOperation::STATUS_RUNNING,
                    ProductionOrderOperation::STATUS_PAUSED,
                    ProductionOrderOperation::STATUS_READY,
                ])
                ->orderByRaw("CASE WHEN status = 'running' THEN 1 WHEN status = 'paused' THEN 2 ELSE 3 END")
                ->orderByDesc('updated_at')
                ->get()
                ->groupBy('section_manual_production_id');

        $manualBatchStates = [];
        foreach ($manualBatches as $batch) {
            $activeOp = $activeOpsByBatch->get($batch->id)?->first();
            $batchState = $activeOp
                ? match ($activeOp->status) {
                    ProductionOrderOperation::STATUS_RUNNING => 'Running',
                    ProductionOrderOperation::STATUS_PAUSED  => 'Idle',
                    default                                  => 'Waiting',
                }
                : 'Idle';

            $manualBatchStates[] = [
                'batch_id'          => $batch->id,
                'batch_name'        => $batch->batch_name,
                'work_center_name'  => $batch->section?->workCenter?->name ?? '—',
                'section_name'      => $batch->section?->name ?? '—',
                'shift_name'        => $batch->shift?->name ?? '—',
                'capacity_per_hour' => (float) $batch->capacity_per_hour,
                'current_state'     => $batchState,
                'operator_name'     => $activeOp?->operator?->name ?? '—',
                'active_order'      => $activeOp?->order?->order_number ?? '—',
                'active_op_name'    => $activeOp?->name ?? '—',
                'qty_produced'      => (float) ($activeOp?->quantity_produced ?? 0.0),
            ];
        }

        $avgOee = $machines->isNotEmpty() ? round($totalOeeSum / $machines->count(), 2) : 0.00;

        return [
            'total_machines'       => $machines->count(),
            'running_count'        => $runningCount,
            'idle_count'           => $idleCount,
            'setup_count'          => $setupCount,
            'breakdown_count'      => $breakdownCount,
            'maintenance_count'    => $maintenanceCount,
            'offline_count'        => $offlineCount,
            'avg_oee'              => $avgOee,
            'machines'             => $states,
            'total_manual_batches' => count($manualBatchStates),
            'manual_batches'       => $manualBatchStates,
            'timestamp'            => now()->toIso8601String(),
        ];
    }

    /**
     * Refresh KPIs datasets.
     */
    public function refreshKpis(int $tenantId, array $filters = []): array
    {
        return [
            'production'   => $this->kpiService->getProductionSummary($tenantId, $filters),
            'utilizations' => $this->kpiService->getUtilizations($tenantId, $filters),
            'cycle_times'  => $this->kpiService->getCycleTimes($tenantId, $filters),
            'quality'      => $this->kpiService->getScrapAndRejects($tenantId, $filters),
            'timestamp'    => now()->toIso8601String(),
        ];
    }
}
