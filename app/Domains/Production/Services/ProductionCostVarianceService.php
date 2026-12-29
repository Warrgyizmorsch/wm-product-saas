<?php

namespace App\Domains\Production\Services;

use App\Domains\Inventory\Models\InventoryRemnant;
use App\Domains\Inventory\Models\ScrapStock;
use App\Domains\Production\Models\ProductionOrder;
use App\Domains\Production\Models\ProductionOrderOperation;
use App\Domains\Production\Models\ProductionScheduleOperation;

class ProductionCostVarianceService
{
    private array $sectionCostsCache = [];

    private array $wcLaborRateCache = [];

    public function __construct(
        private readonly ?ProductionCostService $costService = null,
        private readonly ?SectionCalculationService $sectionCalculationService = null
    ) {}

    /**
     * Compute cost analysis comparing Planned vs. Actual manufacturing costs for the order.
     */
    public function getCostAnalysis(ProductionOrder $order): array
    {
        $order->loadMissing([
            'reservations.product',
            'issues.product',
            'operations.routingOperation',
            'operations.workCenter',
            'operations.section',
            'operations.machine',
            'operations.machineUsed',
            'operations.manualProduction',
            'operations.scheduleOperation',
        ]);

        // 1. Material Costs (unit_cost primary, cost_price fallback)
        $plannedMaterialCost = 0.0;
        foreach ($order->reservations as $res) {
            $plannedMaterialCost += ((float) $res->quantity_planned * $this->resolveProductUnitCost($res->product));
        }

        $grossIssuedMaterialCost = 0.0;
        $returnedMaterialCost = 0.0;
        foreach ($order->issues as $iss) {
            $lineCost = (float) $iss->quantity_issued * $this->resolveProductUnitCost($iss->product);
            if ($lineCost < 0) {
                $returnedMaterialCost += abs($lineCost);
            } else {
                $grossIssuedMaterialCost += $lineCost;
            }
        }

        $deductions = $this->getMaterialDeductions($order);
        $remnantCredit = (float) $deductions['remnants']->sum('value');
        $abnormalScrapCredit = (float) $deductions['abnormal_scraps']->sum('value');
        $actualMaterialCost = $grossIssuedMaterialCost - $returnedMaterialCost - $remnantCredit - $abnormalScrapCredit;

        // 2. Routing Operations Costs (Labor & Machine; Overhead ON HOLD = 0.0 per RT-17; Subcontract L/M = 0.0 per SF-1)
        $plannedLaborCost = 0.0;
        $plannedMachineCost = 0.0;
        $plannedOverheadCost = 0.0;
        $plannedSubcontractCost = 0.0;

        $actualLaborCost = 0.0;
        $actualMachineCost = 0.0;
        $actualOverheadCost = 0.0;

        foreach ($order->operations as $op) {
            if ($op->is_external) {
                // SF-1: outsourced ops never charge in-house labor, machine, or planned subcontract rate
                continue;
            }

            ['labor' => $laborRate, 'machine' => $machineRate] = $this->resolveOperationPerMinuteRates($op);

            $plannedTime = (float) ($op->total_time_planned > 0
                ? $op->total_time_planned
                : ((float) $op->setup_time_planned + (float) $op->processing_time_planned));
            $plannedLaborCost += ($plannedTime * $laborRate);
            $plannedMachineCost += ($plannedTime * $machineRate);

            $actualTime = $this->resolveActualOperationMinutes($op);
            $actualLaborCost += ($actualTime * $laborRate);
            $actualMachineCost += ($actualTime * $machineRate);
        }

        // SF-5: Actual job-work subcontracting cost comes exclusively from non-cancelled vendor bills linked to GRNs
        $costSvc = $this->costService ?? app(ProductionCostService::class);
        $actualSubcontractCost = (float) ($costSvc->calculateSubcontractCost($order)['actual'] ?? 0.0);

        // 3. Sum totals
        $plannedTotal = $plannedMaterialCost + $plannedLaborCost + $plannedMachineCost + $plannedOverheadCost + $plannedSubcontractCost;
        $actualTotal = $actualMaterialCost + $actualLaborCost + $actualMachineCost + $actualOverheadCost + $actualSubcontractCost;
        $totalVariance = $actualTotal - $plannedTotal;

        return [
            'material' => [
                'planned'  => $plannedMaterialCost,
                'actual'   => $actualMaterialCost,
                'variance' => $actualMaterialCost - $plannedMaterialCost,
            ],
            'material_breakdown' => [
                'gross_issued' => round($grossIssuedMaterialCost, 4),
                'returned' => round($returnedMaterialCost, 4),
                'remnant_credit' => round($remnantCredit, 4),
                'abnormal_scrap_credit' => round($abnormalScrapCredit, 4),
                'net_material' => round($actualMaterialCost, 4),
                'remnants' => $deductions['remnants'],
                'abnormal_scraps' => $deductions['abnormal_scraps'],
            ],
            'labor' => [
                'planned'  => $plannedLaborCost,
                'actual'   => $actualLaborCost,
                'variance' => $actualLaborCost - $plannedLaborCost,
            ],
            'machine' => [
                'planned'  => $plannedMachineCost,
                'actual'   => $actualMachineCost,
                'variance' => $actualMachineCost - $plannedMachineCost,
            ],
            'overhead' => [
                'planned'  => $plannedOverheadCost,
                'actual'   => $actualOverheadCost,
                'variance' => 0.0,
            ],
            'subcontract' => [
                'planned'  => $plannedSubcontractCost,
                'actual'   => $actualSubcontractCost,
                'variance' => $actualSubcontractCost - $plannedSubcontractCost,
            ],
            'totals' => [
                'planned'  => $plannedTotal,
                'actual'   => $actualTotal,
                'variance' => $totalVariance,
                'variance_percentage' => $plannedTotal > 0 ? round(($totalVariance / $plannedTotal) * 100, 1) : 0.0,
            ],
        ];
    }

    /**
     * Compute day-wise production output and costing history for the order.
     */
    public function getDailyCostHistory(ProductionOrder $order, array $dailyManualAdjustments = []): array
    {
        $order->loadMissing([
            'issues.product',
            'progressLogs.operation.routingOperation',
            'progressLogs.operation.workCenter',
            'progressLogs.operation.section',
            'progressLogs.operation.machine',
            'progressLogs.operation.machineUsed',
            'progressLogs.operation.manualProduction',
            'progressLogs.user',
            'progressLogs.machine',
        ]);

        // 1. Group material issues + WIP deductions (offcuts/remnants & abnormal MES scrap) by date Y-m-d
        $dailyMaterialCost = [];
        foreach ($order->issues as $iss) {
            $date = $iss->issued_at ? $iss->issued_at->format('Y-m-d') : ($iss->created_at ? $iss->created_at->format('Y-m-d') : now()->format('Y-m-d'));
            $cost = (float) $iss->quantity_issued * $this->resolveProductUnitCost($iss->product);
            $dailyMaterialCost[$date] = ($dailyMaterialCost[$date] ?? 0.0) + $cost;
        }
        $deductions = $this->getMaterialDeductions($order);
        foreach ($deductions['remnants'] as $rem) {
            $date = $rem['date'];
            $dailyMaterialCost[$date] = ($dailyMaterialCost[$date] ?? 0.0) - (float) $rem['value'];
        }
        foreach ($deductions['abnormal_scraps'] as $scr) {
            $date = $scr['date'];
            $dailyMaterialCost[$date] = ($dailyMaterialCost[$date] ?? 0.0) - (float) $scr['value'];
        }

        // 2. Group progress logs by date Y-m-d
        $logsByDate = [];
        foreach ($order->progressLogs as $log) {
            $date = $log->recorded_at ? $log->recorded_at->format('Y-m-d') : ($log->created_at ? $log->created_at->format('Y-m-d') : now()->format('Y-m-d'));
            $logsByDate[$date][] = $log;
        }

        // 3. Merge all dates including manual adjustment dates
        $allDates = array_unique(array_merge(
            array_keys($dailyMaterialCost),
            array_keys($logsByDate),
            array_keys($dailyManualAdjustments)
        ));
        sort($allDates); // Ascending for cumulative calculation

        $history = [];
        $cumulativeQty = 0.0;
        $cumulativeAutoCost = 0.0;
        $cumulativeManualAdjustment = 0.0;
        $cumulativeFinalCost = 0.0;

        foreach ($allDates as $date) {
            $dayLogs = $logsByDate[$date] ?? [];
            $matCost = $dailyMaterialCost[$date] ?? 0.0;

            $producedQty = 0.0;
            $rejectedQty = 0.0;
            $scrappedQty = 0.0;
            $setupMinutes = 0.0;
            $runMinutes = 0.0;
            $laborCost = 0.0;
            $machineCost = 0.0;
            $overheadCost = 0.0; // RT-17: Overhead ON HOLD = 0.0
            $operators = [];
            $machines = [];
            $operationsWorked = [];

            foreach ($dayLogs as $log) {
                $producedQty += (float) $log->quantity_produced;
                $rejectedQty += (float) $log->quantity_rejected;
                $scrappedQty += (float) $log->quantity_scrapped;

                $setup = (float) $log->setup_minutes_logged;
                $run = (float) $log->run_minutes_logged;
                $setupMinutes += $setup;
                $runMinutes += $run;
                $actualTime = $setup + $run;

                $op = $log->operation;
                if ($op) {
                    $operationsWorked[$op->operation_number] = $op->name;
                    if (!$op->is_external) {
                        ['labor' => $laborRate, 'machine' => $machineRate] = $this->resolveOperationPerMinuteRates($op, $log->machine);
                        $laborCost += ($actualTime * $laborRate);
                        $machineCost += ($actualTime * $machineRate);
                    }
                    if ($op->section_manual_production_id && $op->manualProduction && !in_array($op->manualProduction->name, $machines, true)) {
                        $machines[] = $op->manualProduction->name . ' (Manual)';
                    }
                }

                if ($log->user && !in_array($log->user->name, $operators, true)) {
                    $operators[] = $log->user->name;
                }

                if ($log->machine && !in_array($log->machine->name, $machines, true)) {
                    $machines[] = $log->machine->name;
                }
            }

            $totalDailyMinutes = $setupMinutes + $runMinutes;
            $autoDailyCost     = $matCost + $laborCost + $machineCost + $overheadCost;
            $manualAdjustment  = (float) ($dailyManualAdjustments[$date] ?? 0.0);
            $finalDailyCost    = $autoDailyCost + $manualAdjustment;

            $cumulativeQty                += $producedQty;
            $cumulativeAutoCost           += $autoDailyCost;
            $cumulativeManualAdjustment   += $manualAdjustment;
            $cumulativeFinalCost          += $finalDailyCost;

            $history[] = [
                'date'                          => $date,
                'operations_worked'             => implode(', ', array_keys($operationsWorked)),
                'quantity_produced'             => $producedQty,
                'quantity_rejected'             => $rejectedQty,
                'quantity_scrapped'             => $scrappedQty,
                'setup_minutes'                 => $setupMinutes,
                'run_minutes'                   => $runMinutes,
                'total_minutes'                 => $totalDailyMinutes,
                'operators'                     => implode(', ', $operators),
                'machines'                      => implode(', ', $machines),
                'material_cost'                 => $matCost,
                'labor_cost'                    => $laborCost,
                'machine_cost'                  => $machineCost,
                'overhead_cost'                 => $overheadCost,
                'total_daily_cost'              => $autoDailyCost,
                'automatic_daily_cost'          => $autoDailyCost,
                'manual_daily_adjustment'       => $manualAdjustment,
                'final_daily_cost'              => $finalDailyCost,
                'cumulative_qty'                => $cumulativeQty,
                'cumulative_cost'               => $cumulativeAutoCost,
                'cumulative_automatic_cost'     => $cumulativeAutoCost,
                'cumulative_manual_adjustment'  => $cumulativeManualAdjustment,
                'cumulative_final_cost'         => $cumulativeFinalCost,
            ];
        }

        // Return newest date first
        usort($history, fn($a, $b) => strcmp($b['date'], $a['date']));

        return $history;
    }

    /**
     * Collect WIP material deductions not represented in production_order_issues:
     * saved remnants/offcuts and abnormal MES process scrap moved to Scrap Inventory.
     *
     * Note: normal scrap stays inside WIP cost (no GL credit), and remnant_scrap /
     * production_ncr are excluded to prevent double-deduction against saved remnants or FG/WIP NCRs.
     */
    public function getMaterialDeductions(ProductionOrder $order): array
    {
        $remnants = InventoryRemnant::where('tenant_id', $order->tenant_id)
            ->where('source_production_order_id', $order->id)
            ->with(['product:id,name,sku,unit_cost,cost_price', 'warehouse:id,name'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->map(function (InventoryRemnant $rem) {
                $unitCost = (float) ($rem->unit_cost ?? 0) > 0
                    ? (float) $rem->unit_cost
                    : $this->resolveProductUnitCost($rem->product);
                $qty = (float) ($rem->initial_quantity ?? 0);
                return [
                    'id' => $rem->id,
                    'code' => $rem->remnant_code,
                    'product_name' => $rem->product?->name ?? ("Product #{$rem->product_id}"),
                    'sku' => $rem->product?->sku ?? '',
                    'warehouse_name' => $rem->warehouse?->name ?? '—',
                    'source_mode' => $rem->source_mode ?? 'from_pool',
                    'qty' => $qty,
                    'unit_cost' => round($unitCost, 4),
                    'value' => round($qty * $unitCost, 4),
                    'at' => $rem->created_at,
                    'date' => $rem->created_at ? $rem->created_at->format('Y-m-d') : now()->format('Y-m-d'),
                    'notes' => $rem->notes,
                ];
            });

        $abnormalScraps = ScrapStock::where('tenant_id', $order->tenant_id)
            ->where('source_production_order_id', $order->id)
            ->where('origin_type', ScrapStock::ORIGIN_MES_PROCESS)
            ->where('cost_classification', '!=', ScrapStock::CLASS_NORMAL)
            ->with(['product:id,name,sku,unit_cost,cost_price'])
            ->orderBy('recorded_at')
            ->orderBy('id')
            ->get()
            ->map(function (ScrapStock $scr) {
                $unitCost = (float) ($scr->unit_cost ?? 0) > 0
                    ? (float) $scr->unit_cost
                    : $this->resolveProductUnitCost($scr->product);
                $qty = (float) ($scr->initial_qty ?? 0);
                $at = $scr->recorded_at ?? $scr->created_at;
                return [
                    'id' => $scr->id,
                    'code' => $scr->scrap_code,
                    'product_name' => $scr->product?->name ?? ("Product #{$scr->product_id}"),
                    'sku' => $scr->product?->sku ?? '',
                    'qty' => $qty,
                    'unit_cost' => round($unitCost, 4),
                    'value' => round($qty * $unitCost, 4),
                    'at' => $at,
                    'date' => $at ? $at->format('Y-m-d') : now()->format('Y-m-d'),
                    'reason' => $scr->reason,
                ];
            });

        return [
            'remnants' => $remnants,
            'abnormal_scraps' => $abnormalScraps,
        ];
    }

    private function resolveProductUnitCost(?object $product): float
    {
        if (!$product) {
            return 0.0;
        }
        $unitCost = (float) ($product->unit_cost ?? 0.0);
        return $unitCost > 0.0 ? $unitCost : (float) ($product->cost_price ?? 0.0);
    }

    /**
     * Resolve effective per-minute labor & machine cost rates matching RT-06/RT-14/SF-1 rules.
     *
     * @return array{labor: float, machine: float}
     */
    private function resolveOperationPerMinuteRates(ProductionOrderOperation $op, ?object $logMachine = null): array
    {
        if ($op->is_external) {
            return ['labor' => 0.0, 'machine' => 0.0];
        }

        $ro = $op->routingOperation;
        $laborRate = $ro ? (float) $ro->labor_cost_rate : 0.0;

        if ($laborRate <= 0.0) {
            if ($op->section_manual_production_id && $op->section) {
                $sectionCosts = $this->getCachedSectionCosts($op->section);
                foreach ($sectionCosts['manual_batches'] ?? [] as $mb) {
                    if ((int) ($mb['id'] ?? 0) === (int) $op->section_manual_production_id) {
                        $laborRate = ((float) ($mb['labor_cost_per_hour'] ?? 0.0)) / 60.0;
                        break;
                    }
                }
            } elseif ($op->machine_id && $op->section) {
                $sectionCosts = $this->getCachedSectionCosts($op->section);
                $laborRate = ((float) ($sectionCosts['operator_labor_cost_per_machine_per_hour'] ?? 0.0)) / 60.0;
            }
        }

        if ($laborRate <= 0.0 && $ro && $ro->labor_cost_per_unit !== null && (float) $ro->labor_cost_per_unit > 0.0) {
            $cycleMins = max(0.0, $ro->cycleTimePerPieceMinutes() + (float) $ro->setup_time_minutes);
            if ($cycleMins > 0.0) {
                $laborRate = (float) $ro->labor_cost_per_unit / $cycleMins;
            }
        }

        if ($laborRate <= 0.0 && $op->work_center_id && $op->workCenter) {
            if (!array_key_exists($op->work_center_id, $this->wcLaborRateCache)) {
                $this->wcLaborRateCache[$op->work_center_id] = $op->workCenter->calculatedLaborCostPerHour() / 60.0;
            }
            $laborRate = $this->wcLaborRateCache[$op->work_center_id];
        }

        // RT-06: manual batches have no machine cost
        $machineRate = 0.0;
        if (!$op->section_manual_production_id) {
            $machineRate = $ro ? (float) $ro->machine_cost_rate : 0.0;
            if ($machineRate <= 0.0 && $ro && $ro->machine_cost_per_unit !== null && (float) $ro->machine_cost_per_unit > 0.0) {
                $cycleMins = max(0.0, $ro->cycleTimePerPieceMinutes() + (float) $ro->setup_time_minutes);
                if ($cycleMins > 0.0) {
                    $machineRate = (float) $ro->machine_cost_per_unit / $cycleMins;
                }
            }
            if ($machineRate <= 0.0) {
                $activeMachine = $logMachine ?? $op->machineUsed ?? $op->machine;
                if ($activeMachine) {
                    $machineRate = ((float) ($activeMachine->operating_cost_per_hour ?? 0.0)) / 60.0;
                }
            }
        }

        return [
            'labor' => max(0.0, $laborRate),
            'machine' => max(0.0, $machineRate),
        ];
    }

    private function getCachedSectionCosts(object $section): array
    {
        $id = (int) $section->id;
        if (!isset($this->sectionCostsCache[$id])) {
            $svc = $this->sectionCalculationService ?? app(SectionCalculationService::class);
            $this->sectionCostsCache[$id] = $svc->getSectionResourceCosts($section);
        }
        return $this->sectionCostsCache[$id];
    }

    private function resolveActualOperationMinutes(ProductionOrderOperation $op): float
    {
        $actualTime = (float) $op->setup_time_actual + (float) $op->processing_time_actual;
        if ($actualTime > 0.0) {
            return $actualTime;
        }

        if ($op->actual_start_time && $op->actual_end_time) {
            $rawMinutes = max(0.0, (float) $op->actual_start_time->diffInMinutes($op->actual_end_time, false));
            $pausedSeconds = 0;
            $schedOp = $op->scheduleOperation;
            if ($schedOp) {
                $pausedSeconds = (int) ($schedOp->accumulated_paused_seconds ?? 0);
                if ($schedOp->status === ProductionScheduleOperation::STATUS_PAUSED && $schedOp->last_paused_at) {
                    $pausedSeconds += max(0, (int) $schedOp->last_paused_at->diffInSeconds($op->actual_end_time, false));
                }
            }
            return max(0.0, $rawMinutes - ($pausedSeconds / 60.0));
        }

        return 0.0;
    }
}
