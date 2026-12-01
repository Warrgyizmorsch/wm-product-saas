<?php

namespace App\Domains\Production\Services;

use App\Domains\Production\Models\ProductionMachineDowntime;
use App\Domains\Production\Models\ProductionOrderProgressLog;
use App\Domains\Production\Models\ProductionScheduleOperation;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\DB;

class TrendAnalysisService
{
    public function __construct(
        private readonly OeeCalculationService $oeeService,
        private readonly KpiCalculationService $kpiService
    ) {}

    /**
     * Resolve start/end and interval buckets for daily vs weekly trends.
     *
     * @return array{start: Carbon, end: Carbon, buckets: list<array{label: string, start: Carbon, end: Carbon}>}
     */
    private function resolveBuckets(string $period, array $filters): array
    {
        $isWeekly = $period === 'weekly';
        $end = empty($filters['date_end'])
            ? Carbon::today()->endOfDay()
            : Carbon::parse($filters['date_end'])->endOfDay();

        $start = empty($filters['date_start'])
            ? ($isWeekly ? Carbon::today()->subWeeks(7)->startOfWeek() : Carbon::today()->subDays(6)->startOfDay())
            : Carbon::parse($filters['date_start'])->startOfDay();

        if ($start->gt($end)) {
            $start = $isWeekly ? $end->copy()->subWeeks(7)->startOfWeek() : $end->copy()->subDays(6)->startOfDay();
        }

        $buckets = [];
        $step = $isWeekly ? '1 week' : '1 day';
        foreach (CarbonPeriod::create($start, $step, $end) as $cursor) {
            $bStart = $cursor->copy()->startOfDay();
            $bEnd   = $isWeekly
                ? $cursor->copy()->addDays(6)->endOfDay()
                : $cursor->copy()->endOfDay();
            if ($bEnd->gt($end)) {
                $bEnd = $end->copy();
            }

            $buckets[] = [
                'label' => $isWeekly ? ('Wk ' . $cursor->format('W (d M)')) : $cursor->format('d M'),
                'start' => $bStart,
                'end'   => $bEnd,
            ];
        }

        return ['start' => $start, 'end' => $end, 'buckets' => $buckets];
    }

    /**
     * Get daily/weekly OEE trend for a machine, work center, or tenant.
     */
    public function getOeeTrend(int $tenantId, string $period = 'daily', array $filters = []): array
    {
        $resolved = $this->resolveBuckets($period, $filters);

        $labels = [];
        $oeeData = [];
        $availData = [];
        $perfData = [];
        $qualData = [];

        $machineIds = null;
        if (empty($filters['machine_id']) && empty($filters['work_center_id'])) {
            $machineIds = DB::table('production_machines')
                ->where('tenant_id', $tenantId)
                ->whereNull('deleted_at')
                ->pluck('id');
        }

        foreach ($resolved['buckets'] as $bucket) {
            $labels[] = $bucket['label'];

            if (!empty($filters['machine_id'])) {
                $metrics = $this->oeeService->calculateForMachine($tenantId, (int) $filters['machine_id'], $bucket['start'], $bucket['end']);
            } elseif (!empty($filters['work_center_id'])) {
                $metrics = $this->oeeService->calculateForWorkCenter($tenantId, (int) $filters['work_center_id'], $bucket['start'], $bucket['end']);
            } elseif ($machineIds && $machineIds->isNotEmpty()) {
                $oeeSum = 0.0; $availSum = 0.0; $perfSum = 0.0; $qualSum = 0.0;
                foreach ($machineIds as $mId) {
                    $mOee = $this->oeeService->calculateForMachine($tenantId, (int) $mId, $bucket['start'], $bucket['end']);
                    $oeeSum   += $mOee['oee'];
                    $availSum += $mOee['availability'];
                    $perfSum  += $mOee['performance'];
                    $qualSum  += $mOee['quality'];
                }
                $cnt = $machineIds->count();
                $metrics = [
                    'oee'          => round($oeeSum / $cnt, 2),
                    'availability' => round($availSum / $cnt, 2),
                    'performance'  => round($perfSum / $cnt, 2),
                    'quality'      => round($qualSum / $cnt, 2),
                ];
            } else {
                $metrics = ['oee' => 0.0, 'availability' => 0.0, 'performance' => 0.0, 'quality' => 0.0];
            }

            $oeeData[]   = $metrics['oee'];
            $availData[] = $metrics['availability'] ?? 0.0;
            $perfData[]  = $metrics['performance'] ?? 0.0;
            $qualData[]  = $metrics['quality'] ?? 0.0;
        }

        return [
            'labels' => $labels,
            'datasets' => [
                ['label' => 'OEE %', 'data' => $oeeData],
                ['label' => 'Availability %', 'data' => $availData],
                ['label' => 'Performance %', 'data' => $perfData],
                ['label' => 'Quality %', 'data' => $qualData],
            ],
        ];
    }

    /**
     * Get scheduled planned vs logged actual production trend (by execution/schedule window, not created_at).
     */
    public function getProductionTrend(int $tenantId, string $period = 'daily', array $filters = []): array
    {
        $resolved = $this->resolveBuckets($period, $filters);

        $labels = [];
        $planned = [];
        $actual = [];

        foreach ($resolved['buckets'] as $bucket) {
            $labels[] = $bucket['label'];

            $actualQty = (float) ProductionOrderProgressLog::where('tenant_id', $tenantId)
                ->whereBetween('recorded_at', [$bucket['start'], $bucket['end']])
                ->when(!empty($filters['machine_id']), fn ($q) => $q->where('machine_id', (int) $filters['machine_id']))
                ->when(!empty($filters['work_center_id']), function ($q) use ($filters): void {
                    $q->whereHas('operation', fn ($oq) => $oq->where('work_center_id', (int) $filters['work_center_id']));
                })
                ->sum('quantity_produced');

            $schedQuery = ProductionScheduleOperation::where('tenant_id', $tenantId)
                ->whereNotIn('status', [ProductionScheduleOperation::STATUS_CANCELLED, ProductionScheduleOperation::STATUS_SKIPPED])
                ->whereBetween('planned_finish', [$bucket['start'], $bucket['end']])
                ->when(!empty($filters['machine_id']), fn ($q) => $q->where('machine_id', (int) $filters['machine_id']))
                ->when(!empty($filters['work_center_id']), fn ($q) => $q->where('work_center_id', (int) $filters['work_center_id']))
                ->with('orderOperation');

            $plannedQty = 0.0;
            foreach ($schedQuery->get() as $s) {
                $plannedQty += (float) ($s->orderOperation?->target_produced_qty ?? 0.0);
            }

            $planned[] = round($plannedQty, 4);
            $actual[]  = round($actualQty, 4);
        }

        return [
            'labels' => $labels,
            'datasets' => [
                ['label' => 'Planned Quantity', 'data' => $planned],
                ['label' => 'Actual Quantity', 'data' => $actual],
            ],
        ];
    }

    /**
     * Get downtime trend (clipped overlapping + open downtimes divided by real planned shift minutes).
     */
    public function getDowntimeTrend(int $tenantId, string $period = 'daily', array $filters = []): array
    {
        $resolved = $this->resolveBuckets($period, $filters);

        $labels = [];
        $downtimes = [];

        $machineIds = DB::table('production_machines')
            ->where('production_machines.tenant_id', $tenantId)
            ->whereNull('production_machines.deleted_at')
            ->when(!empty($filters['work_center_id']), function ($q) use ($filters): void {
                $q->join('production_work_center_sections', 'production_work_center_sections.id', '=', 'production_machines.section_id')
                    ->where('production_work_center_sections.work_center_id', (int) $filters['work_center_id'])
                    ->whereNull('production_work_center_sections.deleted_at');
            })
            ->when(!empty($filters['machine_id']), fn ($q) => $q->where('production_machines.id', (int) $filters['machine_id']))
            ->pluck('production_machines.id');

        foreach ($resolved['buckets'] as $bucket) {
            $labels[] = $bucket['label'];

            if ($machineIds->isEmpty()) {
                $downtimes[] = 0.0;
                continue;
            }

            $dtRows = ProductionMachineDowntime::where('tenant_id', $tenantId)
                ->whereIn('machine_id', $machineIds)
                ->where('start_time', '<', $bucket['end'])
                ->where(function ($q) use ($bucket): void {
                    $q->whereNull('end_time')
                        ->orWhere('end_time', '>', $bucket['start']);
                })
                ->get();

            $downMins = $this->oeeService->calculateClippedDowntimeMinutes($dtRows, $bucket['start'], $bucket['end']);

            $plannedMins = 0.0;
            foreach ($machineIds as $mId) {
                $plannedMins += $this->oeeService->calculateMachinePlannedMinutes($tenantId, (int) $mId, $bucket['start'], $bucket['end']);
            }

            $downtimes[] = $plannedMins > 0 ? round(($downMins / $plannedMins) * 100.0, 2) : 0.0;
        }

        return [
            'labels' => $labels,
            'datasets' => [
                ['label' => 'Downtime %', 'data' => $downtimes],
            ],
        ];
    }
}
