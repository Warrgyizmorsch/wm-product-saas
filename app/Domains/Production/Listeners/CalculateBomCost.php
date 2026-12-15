<?php

namespace App\Domains\Production\Listeners;

use App\Domains\Production\Events\BomApproved;
use App\Domains\Production\Services\ProductionCostService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class CalculateBomCost
{
    public function __construct(
        private readonly ProductionCostService $costService
    ) {}

    public function handle(BomApproved $event): void
    {
        $bom = $event->bom;

        try {
            $costSummary = $this->costService->calculateCost($bom);
            $rollup = $this->costService->calculateMultiLevelRollupCost($bom);

            $baseQty = (float) $bom->base_quantity > 0 ? (float) $bom->base_quantity : 1.0;
            $materialCost = round((float) ($rollup['rolled_raw_material_cost'] ?? $costSummary['material_cost'] ?? 0.0), 4);
            $routingCost = round((float) ($rollup['rolled_routing_cost'] ?? $costSummary['routing_cost'] ?? 0.0), 4);
            $overheadCost = round((float) ($costSummary['overhead_cost'] ?? 0.0), 4);
            $totalCost = round($materialCost + $routingCost + $overheadCost, 4);
            $unitCost = round($totalCost / $baseQty, 4);

            $costColumns = [
                'calculated_material_cost',
                'calculated_routing_cost',
                'calculated_overhead_cost',
                'calculated_total_cost',
                'calculated_unit_cost',
                'cost_calculated_at',
            ];

            if (Schema::hasColumns($bom->getTable(), $costColumns)) {
                $bom->forceFill([
                    'calculated_material_cost' => $materialCost,
                    'calculated_routing_cost' => $routingCost,
                    'calculated_overhead_cost' => $overheadCost,
                    'calculated_total_cost' => $totalCost,
                    'calculated_unit_cost' => $unitCost,
                    'cost_calculated_at' => now(),
                ])->saveQuietly();
            }

            Log::info("Calculated BOM cost for BOM ID: {$bom->id} (Number: {$bom->bom_number})", [
                'bom_id' => $bom->id,
                'material_cost' => $materialCost,
                'routing_cost' => $routingCost,
                'overhead_cost' => $overheadCost,
                'total_cost' => $totalCost,
                'unit_cost' => $unitCost,
            ]);
        } catch (\Throwable $e) {
            Log::warning("Failed to compute BOM cost on approval for BOM ID: {$bom->id}", [
                'bom_id' => $bom->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
