<?php

namespace App\Domains\Production\Services;

use App\Core\Branch\BranchContext;
use App\Core\Company\CompanyContext;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\ProductWarehouseStock;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Inventory\Services\StockService;
use App\Domains\Production\Models\Machine;
use App\Domains\Production\Models\PlantProductionEntry;
use App\Domains\Production\Models\PlantProductionLog;
use App\Domains\Production\Models\PlantProductionRawMaterial;
use App\Domains\Production\Models\ProductionShift;
use App\Domains\Sales\Models\SalesOrder;
use App\Domains\Sales\Models\SalesOrderItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PlantProductionLogService
{
    public function createLog(array $data, int $tenantId, ?int $userId = null): PlantProductionLog
    {
        return DB::transaction(function () use ($data, $tenantId, $userId): PlantProductionLog {
            $plant = Machine::where('tenant_id', $tenantId)->findOrFail((int) $data['plant_id']);
            $logMode = ($data['log_mode'] ?? PlantProductionLog::MODE_DAILY) === PlantProductionLog::MODE_SHIFT
                ? PlantProductionLog::MODE_SHIFT
                : PlantProductionLog::MODE_DAILY;

            $shiftId = null;
            $shiftName = null;
            if ($logMode === PlantProductionLog::MODE_SHIFT) {
                if (! empty($data['shift_id'])) {
                    $shift = ProductionShift::where('tenant_id', $tenantId)->findOrFail((int) $data['shift_id']);
                    $shiftId = $shift->id;
                    $shiftName = $shift->name;
                } else {
                    $shiftName = trim((string) ($data['shift_name'] ?? 'Shift')) ?: 'Shift';
                }
            }

            $defaultWarehouseId = ! empty($data['warehouse_id'])
                ? (int) $data['warehouse_id']
                : ($plant->default_warehouse_id ?: Warehouse::ensureDefaultWarehouse($tenantId)->id);
            $warehouseModel = Warehouse::withoutGlobalScopes()->find($defaultWarehouseId);

            $companyId = $data['company_id'] ?? $plant->company_id ?? $warehouseModel?->company_id ?? company_id();
            $branchId = $data['branch_id'] ?? $plant->branch_id ?? $warehouseModel?->branch_id ?? branch_id();

            $companyCtx = app(CompanyContext::class);
            $branchCtx = app(BranchContext::class);
            $prevCompany = $companyCtx->company();
            $prevBranch = $branchCtx->branch();

            if ($companyId) {
                $companyCtx->set(\App\Domains\HRMS\Models\Company::withoutGlobalScopes()->find((int) $companyId));
            }
            if ($branchId) {
                $branchCtx->set(\App\Domains\HRMS\Models\Branch::withoutGlobalScopes()->find((int) $branchId));
            }

            try {
                $log = PlantProductionLog::create([
                    'tenant_id' => $tenantId,
                    'company_id' => $companyId,
                    'branch_id' => $branchId,
                    'plant_id' => $plant->id,
                    'log_date' => $data['log_date'],
                    'log_mode' => $logMode,
                    'shift_id' => $shiftId,
                    'shift_name' => $shiftName,
                    'warehouse_id' => $defaultWarehouseId,
                    'notes' => $data['notes'] ?? null,
                    'created_by' => $userId,
                ]);

                foreach ($data['entries'] as $index => $entryData) {
                    $this->persistEntry($log, $entryData, $tenantId, $defaultWarehouseId, (int) $index);
                }

                return $log->fresh(['plant', 'company', 'branch', 'shift', 'warehouse', 'entries.product', 'entries.bagProduct', 'entries.rawMaterials.product', 'entries.salesOrder']);
            } finally {
                $companyCtx->set($prevCompany);
                $branchCtx->set($prevBranch);
            }
        });
    }

    private function persistEntry(PlantProductionLog $log, array $entryData, int $tenantId, int $defaultWarehouseId, int $index): PlantProductionEntry
    {
        $product = Product::where('tenant_id', $tenantId)->with(['uom', 'bagProduct', 'variants.uom', 'variants.bagProduct'])->findOrFail((int) $entryData['product_id']);
        $explicitBagSize = isset($entryData['bag_size_kg']) && $entryData['bag_size_kg'] !== '' ? (float) $entryData['bag_size_kg'] : null;

        if ($product->isHeadProduct()) {
            $variants = $product->variants ?? collect();
            $matchedVariant = null;
            if ($explicitBagSize !== null && $explicitBagSize > 0) {
                $matchedVariant = $variants->first(function (Product $v) use ($explicitBagSize): bool {
                    $vSize = $v->effectiveBagSizeKg();

                    return $vSize !== null && abs($vSize - $explicitBagSize) < 0.01;
                });
            }

            if (! $matchedVariant) {
                $availableSizes = $variants
                    ->map(fn (Product $v) => $v->effectiveBagSizeKg())
                    ->filter(fn ($s) => $s !== null && $s > 0)
                    ->unique()
                    ->sort()
                    ->map(fn ($s) => (fmod((float) $s, 1.0) === 0.0 ? (int) $s : $s) . ' kg')
                    ->implode(', ');

                $hint = $availableSizes !== '' ? " Available pack sizes: {$availableSizes}." : '';
                throw ValidationException::withMessages([
                    "entries.{$index}.bag_size_kg" => "Please enter a valid Bag Size (kg) matching a pack variant of '{$product->name}'.{$hint}",
                ]);
            }

            $product = $matchedVariant;
        }

        $salesOrderId = ! empty($entryData['sales_order_id']) ? (int) $entryData['sales_order_id'] : null;
        $salesOrderItem = null;
        if ($salesOrderId && ! empty($entryData['sales_order_item_id'])) {
            $salesOrderItem = SalesOrderItem::query()
                ->where('sales_order_id', $salesOrderId)
                ->whereHas('salesOrder', fn ($q) => $q->where('tenant_id', $tenantId))
                ->find($entryData['sales_order_item_id']);
        } elseif ($salesOrderId) {
            SalesOrder::where('tenant_id', $tenantId)->findOrFail($salesOrderId);
        }

        $warehouseId = ! empty($entryData['warehouse_id']) ? (int) $entryData['warehouse_id'] : $defaultWarehouseId;
        Warehouse::where('tenant_id', $tenantId)->findOrFail($warehouseId);

        $producedQtyMt = round((float) $entryData['produced_qty_mt'], 4);
        $packingType = trim((string) ($entryData['packing_type'] ?? 'Manual')) ?: 'Manual';

        $bagSizeKg = $explicitBagSize ?? $product->effectiveBagSizeKg();
        $isLoose = strcasecmp($packingType, 'Loose') === 0;
        $bagsCount = (! $isLoose && $bagSizeKg && $bagSizeKg > 0)
            ? round(($producedQtyMt * 1000.0) / $bagSizeKg, 4)
            : 0.0;

        $bagProductId = ! empty($entryData['bag_product_id'])
            ? (int) $entryData['bag_product_id']
            : $product->resolveEmptyBagProduct()?->id;

        $batchNumber = trim((string) ($entryData['batch_number'] ?? ''));
        if ($batchNumber === '') {
            $batchNumber = $this->generateBatchNumber($tenantId);
        }

        $entry = PlantProductionEntry::create([
            'tenant_id' => $tenantId,
            'plant_production_log_id' => $log->id,
            'sales_order_id' => $salesOrderId,
            'sales_order_item_id' => $salesOrderItem?->id,
            'product_id' => $product->id,
            'batch_number' => $batchNumber,
            'warehouse_id' => $warehouseId,
            'supervisor_name' => trim((string) $entryData['supervisor_name']),
            'running_hours' => round((float) ($entryData['running_hours'] ?? 0), 2),
            'units_consumed' => round((float) ($entryData['units_consumed'] ?? 0), 2),
            'labor_type' => ($entryData['labor_type'] ?? PlantProductionEntry::LABOR_COST) === PlantProductionEntry::LABOR_COUNT
                ? PlantProductionEntry::LABOR_COUNT
                : PlantProductionEntry::LABOR_COST,
            'labor_value' => round((float) ($entryData['labor_value'] ?? 0), 2),
            'produced_qty_mt' => $producedQtyMt,
            'packing_type' => $packingType,
            'bag_size_kg' => $bagSizeKg,
            'bags_count' => $bagsCount > 0 ? $bagsCount : null,
            'bag_product_id' => $bagProductId,
            'bag_qty_consumed' => ($bagsCount > 0 && $bagProductId) ? $bagsCount : 0.0,
            'remarks' => $entryData['remarks'] ?? null,
        ]);

        // 1. Resolve & deduct input materials used (at least 1 required; supports percentage = 100%, fixed_kg, or legacy quantity_mt)
        $rmInputMode = $entryData['rm_input_mode'] ?? null;
        $rawRows = collect($entryData['raw_materials'] ?? [])
            ->filter(fn ($row) => ! empty($row['product_id']) || (float) ($row['input_value'] ?? 0) > 0 || (float) ($row['quantity_mt'] ?? 0) > 0)
            ->values();

        if ($rawRows->isEmpty()) {
            throw ValidationException::withMessages([
                "entries.{$index}.raw_materials" => 'Product Entry #' . ($index + 1) . ' requires at least one raw material or input finished good.',
            ]);
        }

        $pctSum = 0.0;
        foreach ($rawRows as $rmRow) {
            $val = $rmInputMode === 'percentage' || $rmInputMode === 'fixed_kg'
                ? (float) ($rmRow['input_value'] ?? 0)
                : (float) ($rmRow['quantity_mt'] ?? ($rmRow['input_value'] ?? 0));

            if (empty($rmRow['product_id']) || $val <= 0) {
                throw ValidationException::withMessages([
                    "entries.{$index}.raw_materials" => 'Product Entry #' . ($index + 1) . ': Select a raw material / input finished good and enter a value greater than 0 for every row.',
                ]);
            }
            $pctSum += $val;
        }

        if ($rmInputMode === 'percentage' && abs($pctSum - 100.0) > 0.01) {
            $formattedSum = rtrim(rtrim(number_format($pctSum, 2, '.', ''), '0'), '.');
            throw ValidationException::withMessages([
                "entries.{$index}.raw_materials" => "Raw material percentages for Product Entry #" . ($index + 1) . " must total 100% (currently {$formattedSum}%).",
            ]);
        }

        foreach ($rawRows as $rmRow) {
            if ($rmInputMode === 'percentage') {
                $qtyMt = round($producedQtyMt * ((float) $rmRow['input_value'] / 100.0), 4);
            } elseif ($rmInputMode === 'fixed_kg') {
                $qtyMt = round((float) $rmRow['input_value'] / 1000.0, 4);
            } else {
                $qtyMt = round((float) ($rmRow['quantity_mt'] ?? 0), 4);
            }

            if ($qtyMt <= 0) {
                continue;
            }

            $rmProduct = Product::where('tenant_id', $tenantId)
                ->with(['uom', 'variants.uom'])
                ->findOrFail((int) $rmRow['product_id']);
            $rmWarehouseId = ! empty($rmRow['warehouse_id']) ? (int) $rmRow['warehouse_id'] : $warehouseId;

            if ($rmProduct->isHeadProduct()) {
                $this->deductHeadFinishedGoodInput(
                    $log,
                    $entry,
                    $rmProduct,
                    $rmWarehouseId,
                    $qtyMt,
                    ! empty($rmRow['consume_variant_id']) ? (int) $rmRow['consume_variant_id'] : null,
                    $tenantId,
                    $index
                );
                continue;
            }

            $stockOutQty = $rmProduct->isKgUom() ? round($qtyMt * 1000.0, 4) : $qtyMt;

            $outTxn = StockService::recordOutflow(
                $tenantId,
                $rmProduct->id,
                $rmWarehouseId,
                $stockOutQty,
                'PlantProductionLog',
                $log->id,
                [],
                null,
                $entry->id
            );

            PlantProductionRawMaterial::create([
                'tenant_id' => $tenantId,
                'plant_production_entry_id' => $entry->id,
                'product_id' => $rmProduct->id,
                'warehouse_id' => $rmWarehouseId,
                'quantity_mt' => $qtyMt,
                'unit_cost' => round((float) ($outTxn->unit_cost ?? 0), 4),
                'total_cost' => round((float) ($outTxn->total_value ?? 0), 4),
            ]);
        }

        // 2. Auto-deduct empty bags from raw materials based on calculated bags_count
        if ($bagsCount > 0 && $bagProductId) {
            Product::where('tenant_id', $tenantId)->findOrFail($bagProductId);
            $bagOutTxn = StockService::recordOutflow(
                $tenantId,
                $bagProductId,
                $warehouseId,
                $bagsCount,
                'PlantProductionLog',
                $log->id,
                [],
                null,
                $entry->id
            );
            $entry->update([
                'bag_unit_cost' => round((float) ($bagOutTxn->unit_cost ?? 0), 4),
                'bag_total_cost' => round((float) ($bagOutTxn->total_value ?? 0), 4),
            ]);
        }

        // 3. Add finished goods stock to the child/packed product in inventory (rolls up dynamically to Head Product)
        $fgInQty = $product->isKgUom() ? round($producedQtyMt * 1000.0, 4) : $producedQtyMt;
        StockService::recordInflow(
            $tenantId,
            $product->id,
            $warehouseId,
            $fgInQty,
            (float) ($product->cost_price ?? 0),
            'PlantProductionLog',
            $log->id,
            $batchNumber
        );

        // 4. Track produced MT on linked Sales Order item (if any)
        if ($salesOrderItem) {
            $soIncr = $salesOrderItem->product && $salesOrderItem->product->isKgUom()
                ? round($producedQtyMt * 1000.0, 4)
                : $producedQtyMt;
            $salesOrderItem->increment('produced_qty', $soIncr);
        }

        return $entry;
    }

    private function deductHeadFinishedGoodInput(
        PlantProductionLog $log,
        PlantProductionEntry $entry,
        Product $headProduct,
        int $warehouseId,
        float $qtyMt,
        ?int $consumeVariantId,
        int $tenantId,
        int $index
    ): void {
        $variants = $headProduct->variants ?? collect();
        if ($variants->isEmpty()) {
            throw ValidationException::withMessages([
                "entries.{$index}.raw_materials" => "Finished good '{$headProduct->name}' has no pack variations to deduct stock from.",
            ]);
        }

        if ($consumeVariantId !== null) {
            $variant = $variants->firstWhere('id', $consumeVariantId);
            if (! $variant) {
                throw ValidationException::withMessages([
                    "entries.{$index}.raw_materials" => "Selected pack variation does not belong to '{$headProduct->name}'.",
                ]);
            }

            $stockOutQty = $variant->isKgUom() ? round($qtyMt * 1000.0, 4) : $qtyMt;
            $outTxn = StockService::recordOutflow(
                $tenantId,
                $variant->id,
                $warehouseId,
                $stockOutQty,
                'PlantProductionLog',
                $log->id,
                [],
                null,
                $entry->id
            );

            PlantProductionRawMaterial::create([
                'tenant_id' => $tenantId,
                'plant_production_entry_id' => $entry->id,
                'product_id' => $variant->id,
                'warehouse_id' => $warehouseId,
                'quantity_mt' => $qtyMt,
                'unit_cost' => round((float) ($outTxn->unit_cost ?? 0), 4),
                'total_cost' => round((float) ($outTxn->total_value ?? 0), 4),
            ]);

            return;
        }

        // Auto-select child variation(s) based on consumed quantity and available warehouse stock
        $stocksByVariant = ProductWarehouseStock::query()
            ->where('tenant_id', $tenantId)
            ->where('warehouse_id', $warehouseId)
            ->whereIn('product_id', $variants->pluck('id'))
            ->pluck('quantity', 'product_id');

        $consumedKg = $qtyMt * 1000.0;
        $candidates = $variants->map(function (Product $v) use ($stocksByVariant, $consumedKg) {
            $rawQty = max(0.0, (float) ($stocksByVariant[$v->id] ?? 0.0));
            $availMt = $v->isKgUom() ? round($rawQty / 1000.0, 4) : round($rawQty, 4);
            $bagKg = (float) ($v->effectiveBagSizeKg() ?? 0.0);
            $isExactBagFit = $bagKg > 0
                && $consumedKg > 0
                && (abs(fmod($consumedKg, $bagKg)) < 0.01 || abs($bagKg - fmod($consumedKg, $bagKg)) < 0.01);

            return [
                'variant' => $v,
                'avail_mt' => $availMt,
                'bag_kg' => $bagKg,
                'exact_fit' => $isExactBagFit,
            ];
        });

        $singleCandidates = $candidates
            ->filter(fn ($c) => $c['avail_mt'] + 0.0001 >= $qtyMt)
            ->sort(function ($a, $b) {
                if ($a['exact_fit'] !== $b['exact_fit']) {
                    return $b['exact_fit'] <=> $a['exact_fit'];
                }
                if ($a['exact_fit'] && $a['bag_kg'] !== $b['bag_kg']) {
                    return $b['bag_kg'] <=> $a['bag_kg'];
                }

                return $b['avail_mt'] <=> $a['avail_mt'];
            })
            ->values();

        if ($singleCandidates->isNotEmpty()) {
            $chosen = $singleCandidates->first()['variant'];
            $stockOutQty = $chosen->isKgUom() ? round($qtyMt * 1000.0, 4) : $qtyMt;

            $outTxn = StockService::recordOutflow(
                $tenantId,
                $chosen->id,
                $warehouseId,
                $stockOutQty,
                'PlantProductionLog',
                $log->id,
                [],
                null,
                $entry->id
            );

            PlantProductionRawMaterial::create([
                'tenant_id' => $tenantId,
                'plant_production_entry_id' => $entry->id,
                'product_id' => $chosen->id,
                'warehouse_id' => $warehouseId,
                'quantity_mt' => $qtyMt,
                'unit_cost' => round((float) ($outTxn->unit_cost ?? 0), 4),
                'total_cost' => round((float) ($outTxn->total_value ?? 0), 4),
            ]);

            return;
        }

        $totalAvailMt = round((float) $candidates->sum('avail_mt'), 4);
        if ($totalAvailMt + 0.0001 < $qtyMt) {
            throw ValidationException::withMessages([
                "entries.{$index}.raw_materials" => "Insufficient stock across pack variations of '{$headProduct->name}'. Requested: {$qtyMt} MT, Available total: {$totalAvailMt} MT.",
            ]);
        }

        // Split across multiple pack variations when no single pack holds the full consumed quantity
        $remainingMt = $qtyMt;
        $ordered = $candidates->filter(fn ($c) => $c['avail_mt'] > 0.0001)->sortByDesc('avail_mt');
        foreach ($ordered as $cand) {
            if ($remainingMt <= 0.0001) {
                break;
            }
            $takeMt = round(min($remainingMt, $cand['avail_mt']), 4);
            $variant = $cand['variant'];
            $stockOutQty = $variant->isKgUom() ? round($takeMt * 1000.0, 4) : $takeMt;

            $outTxn = StockService::recordOutflow(
                $tenantId,
                $variant->id,
                $warehouseId,
                $stockOutQty,
                'PlantProductionLog',
                $log->id,
                [],
                null,
                $entry->id
            );

            PlantProductionRawMaterial::create([
                'tenant_id' => $tenantId,
                'plant_production_entry_id' => $entry->id,
                'product_id' => $variant->id,
                'warehouse_id' => $warehouseId,
                'quantity_mt' => $takeMt,
                'unit_cost' => round((float) ($outTxn->unit_cost ?? 0), 4),
                'total_cost' => round((float) ($outTxn->total_value ?? 0), 4),
            ]);

            $remainingMt = round($remainingMt - $takeMt, 4);
        }
    }

    private function generateBatchNumber(int $tenantId): string
    {
        $prefix = 'B-' . now()->format('ymd') . '-';
        do {
            $candidate = $prefix . strtoupper(Str::random(6));
        } while (
            PlantProductionEntry::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('batch_number', $candidate)
                ->exists()
        );

        return $candidate;
    }

    public function deleteLog(PlantProductionLog $log): void
    {
        DB::transaction(function () use ($log): void {
            $log->loadMissing(['entries.product.uom', 'entries.rawMaterials.product.uom', 'entries.salesOrderItem.product.uom']);
            $tenantId = (int) $log->tenant_id;

            $companyCtx = app(CompanyContext::class);
            $branchCtx = app(BranchContext::class);
            $prevCompany = $companyCtx->company();
            $prevBranch = $branchCtx->branch();

            if ($log->company_id) {
                $companyCtx->set(\App\Domains\HRMS\Models\Company::withoutGlobalScopes()->find((int) $log->company_id));
            }
            if ($log->branch_id) {
                $branchCtx->set(\App\Domains\HRMS\Models\Branch::withoutGlobalScopes()->find((int) $log->branch_id));
            }

            try {
                foreach ($log->entries as $entry) {
                    $warehouseId = (int) ($entry->warehouse_id ?: $log->warehouse_id);

                    // Reverse produced finished product inflow
                    if ($entry->product && $entry->produced_qty_mt > 0) {
                        $fgQty = $entry->product->isKgUom()
                            ? round((float) $entry->produced_qty_mt * 1000.0, 4)
                            : round((float) $entry->produced_qty_mt, 4);

                        StockService::recordOutflow(
                            $tenantId,
                            $entry->product_id,
                            $warehouseId,
                            $fgQty,
                            'PlantProductionLogReversal',
                            $log->id
                        );
                    }

                    // Restore auto-consumed empty bags
                    if ($entry->bag_product_id && (float) ($entry->bag_qty_consumed ?? 0) > 0) {
                        $bagProd = Product::where('tenant_id', $tenantId)->find($entry->bag_product_id);
                        StockService::recordInflow(
                            $tenantId,
                            (int) $entry->bag_product_id,
                            $warehouseId,
                            (float) $entry->bag_qty_consumed,
                            (float) ($bagProd?->cost_price ?? 0),
                            'PlantProductionLogReversal',
                            $log->id
                        );
                    }

                    // Restore manually consumed raw materials
                    foreach ($entry->rawMaterials as $rm) {
                        $rmProd = $rm->product;
                        $rmQty = ($rmProd && $rmProd->isKgUom())
                            ? round((float) $rm->quantity_mt * 1000.0, 4)
                            : round((float) $rm->quantity_mt, 4);
                        $rmWh = (int) ($rm->warehouse_id ?: $warehouseId);

                        StockService::recordInflow(
                            $tenantId,
                            (int) $rm->product_id,
                            $rmWh,
                            $rmQty,
                            (float) ($rmProd?->cost_price ?? 0),
                            'PlantProductionLogReversal',
                            $log->id
                        );
                    }

                    // Revert SO item produced qty
                    if ($entry->salesOrderItem) {
                        $soDecr = ($entry->salesOrderItem->product && $entry->salesOrderItem->product->isKgUom())
                            ? round((float) $entry->produced_qty_mt * 1000.0, 4)
                            : round((float) $entry->produced_qty_mt, 4);
                        $newProduced = max(0.0, round((float) $entry->salesOrderItem->produced_qty - $soDecr, 4));
                        $entry->salesOrderItem->update(['produced_qty' => $newProduced]);
                    }

                    $entry->delete();
                }

                $log->delete();
            } finally {
                $companyCtx->set($prevCompany);
                $branchCtx->set($prevBranch);
            }
        });
    }
}
