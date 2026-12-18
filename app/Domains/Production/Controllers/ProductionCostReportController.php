<?php

namespace App\Domains\Production\Controllers;

use App\Domains\HRMS\Models\Branch;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\StockTransaction;
use App\Domains\Production\Models\Machine;
use App\Domains\Production\Models\PlantProductionEntry;
use App\Domains\Production\Models\PlantProductionLog;
use App\Domains\Production\Models\ProductionShift;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProductionCostReportController extends Controller
{
    public function index(Request $request): View|StreamedResponse
    {
        $user = auth()->user();
        abort_unless(
            $user && (
                $user->hasProductionPermission('production.intelligence.view')
                || $user->hasProductionPermission('production.order.create')
                || $user->hasProductionPermission('production.order.update')
                || $user->hasProductionPermission('production.mes.execute')
                || $user->hasProductionPermission('production.machine.manage')
            ),
            403
        );

        $tenantId = require_tenant_id();
        $electricityRate = (float) config('production.electricity_rate_per_unit', 10.0);

        $query = PlantProductionEntry::query()
            ->where('tenant_id', $tenantId)
            ->with([
                'log.company',
                'log.branch',
                'log.plant',
                'log.shift',
                'log.warehouse',
                'product.uom',
                'product.parent',
                'bagProduct',
                'salesOrder:id,sales_order_number',
                'rawMaterials.product.uom',
            ])
            ->when($request->filled('log_id'), fn ($q) => $q->where('plant_production_log_id', (int) $request->log_id))
            ->when($request->filled('batch_number'), function ($q) use ($request) {
                $batch = trim((string) $request->batch_number);
                $q->where('batch_number', 'like', "%{$batch}%");
            })
            ->when($request->filled('product_id'), function ($q) use ($request) {
                $pid = (int) $request->product_id;
                $q->where(function ($sub) use ($pid) {
                    $sub->where('product_id', $pid)
                        ->orWhereHas('product', fn ($p) => $p->where('parent_id', $pid));
                });
            })
            ->when($request->filled('branch_id'), fn ($q) => $q->whereHas('log', fn ($l) => $l->where('branch_id', (int) $request->branch_id)))
            ->when($request->filled('plant_id'), fn ($q) => $q->whereHas('log', fn ($l) => $l->where('plant_id', (int) $request->plant_id)))
            ->when($request->filled('log_mode'), fn ($q) => $q->whereHas('log', fn ($l) => $l->where('log_mode', $request->log_mode)))
            ->when($request->filled('shift_id'), fn ($q) => $q->whereHas('log', fn ($l) => $l->where('shift_id', (int) $request->shift_id)))
            ->when($request->filled('from_date'), fn ($q) => $q->whereHas('log', fn ($l) => $l->whereDate('log_date', '>=', $request->from_date)))
            ->when($request->filled('to_date'), fn ($q) => $q->whereHas('log', fn ($l) => $l->whereDate('log_date', '<=', $request->to_date)))
            ->orderByDesc(
                PlantProductionLog::select('log_date')
                    ->whereColumn('plant_production_logs.id', 'plant_production_entries.plant_production_log_id')
                    ->limit(1)
            )
            ->orderByDesc('id');

        $entries = $query->get();

        // Preload PlantProductionLog stock outflows once for legacy entries without snapshotted cost columns
        $logIds = $entries->pluck('plant_production_log_id')->unique()->values();
        $outTxnsByLogProduct = StockTransaction::query()
            ->where('tenant_id', $tenantId)
            ->where('reference_type', 'PlantProductionLog')
            ->where('type', 'OUT')
            ->whereIn('reference_id', $logIds)
            ->get()
            ->groupBy(fn ($tx) => $tx->reference_id . '_' . $tx->product_id);

        $rows = $entries->map(function (PlantProductionEntry $entry) use ($electricityRate, $outTxnsByLogProduct): array {
            $log = $entry->log;

            $rmItems = $entry->rawMaterials->map(function ($rm) use ($entry, $outTxnsByLogProduct): array {
                $qtyMt = (float) ($rm->quantity_mt ?? 0);
                if ($rm->total_cost !== null && $rm->unit_cost !== null) {
                    $unitCost = (float) $rm->unit_cost;
                    $totalCost = (float) $rm->total_cost;
                } else {
                    $key = $entry->plant_production_log_id . '_' . $rm->product_id;
                    $tx = $outTxnsByLogProduct->get($key)?->first();
                    $stockOutQty = ($rm->product && $rm->product->isKgUom()) ? ($qtyMt * 1000.0) : $qtyMt;
                    if ($tx) {
                        $unitCost = (float) $tx->unit_cost;
                        $totalCost = (float) ($stockOutQty > 0 && (float) $tx->quantity > 0
                            ? round($unitCost * $stockOutQty, 4)
                            : $tx->total_value);
                    } else {
                        $unitCost = (float) ($rm->product?->cost_price ?? 0);
                        $totalCost = round($stockOutQty * $unitCost, 4);
                    }
                }

                return [
                    'product_name' => $rm->product?->name ?? 'Unknown',
                    'sku' => $rm->product?->sku ?? '',
                    'quantity_mt' => $qtyMt,
                    'unit_cost' => $unitCost,
                    'total_cost' => round($totalCost, 2),
                ];
            });

            $materialsCost = round((float) $rmItems->sum('total_cost'), 2);

            $bagQty = (float) ($entry->bag_qty_consumed ?? 0);
            if ($entry->bag_total_cost !== null) {
                $bagUnitCost = (float) ($entry->bag_unit_cost ?? 0);
                $bagCost = round((float) $entry->bag_total_cost, 2);
            } elseif ($entry->bag_product_id && $bagQty > 0) {
                $key = $entry->plant_production_log_id . '_' . $entry->bag_product_id;
                $bagTx = $outTxnsByLogProduct->get($key)?->first();
                $bagUnitCost = $bagTx ? (float) $bagTx->unit_cost : (float) ($entry->bagProduct?->cost_price ?? 0);
                $bagCost = round($bagQty * $bagUnitCost, 2);
            } else {
                $bagUnitCost = 0.0;
                $bagCost = 0.0;
            }

            $unitsConsumed = (float) ($entry->units_consumed ?? 0);
            $electricityCost = round($unitsConsumed * $electricityRate, 2);

            $laborCost = $entry->labor_type === PlantProductionEntry::LABOR_COST
                ? round((float) ($entry->labor_value ?? 0), 2)
                : 0.0;

            $totalCost = round($materialsCost + $bagCost + $electricityCost + $laborCost, 2);
            $producedMt = (float) ($entry->produced_qty_mt ?? 0);
            $costPerMt = $producedMt > 0 ? round($totalCost / $producedMt, 2) : 0.0;
            $costPerKg = $producedMt > 0 ? round($totalCost / ($producedMt * 1000.0), 4) : 0.0;
            $bagsCount = (float) ($entry->bags_count ?? 0);
            $costPerBag = $bagsCount > 0 ? round($totalCost / $bagsCount, 2) : null;

            return [
                'entry' => $entry,
                'log' => $log,
                'batch_number' => $entry->batch_number ?: ('LOG-' . $entry->plant_production_log_id . '-#' . $entry->id),
                'rm_items' => $rmItems,
                'materials_cost' => $materialsCost,
                'bag_unit_cost' => $bagUnitCost,
                'bag_cost' => $bagCost,
                'units_consumed' => $unitsConsumed,
                'electricity_rate' => $electricityRate,
                'electricity_cost' => $electricityCost,
                'labor_cost' => $laborCost,
                'total_cost' => $totalCost,
                'produced_mt' => $producedMt,
                'cost_per_mt' => $costPerMt,
                'cost_per_kg' => $costPerKg,
                'cost_per_bag' => $costPerBag,
            ];
        });

        if ($request->query('export') === 'csv') {
            $filename = 'production-cost-report-' . now()->format('Ymd-His') . '.csv';

            return response()->streamDownload(function () use ($rows): void {
                $out = fopen('php://output', 'w');
                fputcsv($out, [
                    'Date',
                    'Log ID',
                    'Batch Number',
                    'Plant',
                    'Mode / Shift',
                    'Product',
                    'Output (MT)',
                    'Output (kg)',
                    'Bags',
                    'Materials Cost',
                    'Empty Bags Cost',
                    'Electricity (kWh)',
                    'Electricity Rate',
                    'Electricity Cost',
                    'Labor Mode',
                    'Labor Value',
                    'Labor Cost',
                    'Total Production Cost',
                    'Cost per MT',
                    'Cost per kg',
                ]);

                foreach ($rows as $r) {
                    $entry = $r['entry'];
                    $log = $r['log'];
                    $modeLabel = $log?->log_mode === 'shift'
                        ? ('Shift: ' . ($log->shift?->name ?? $log->shift_name ?? 'Shift'))
                        : 'Whole Day';

                    fputcsv($out, [
                        $log?->log_date?->format('Y-m-d') ?? '',
                        $log?->id ?? '',
                        $r['batch_number'],
                        $log?->plant?->name ?? '',
                        $modeLabel,
                        $entry->product?->name ?? '',
                        $r['produced_mt'],
                        round($r['produced_mt'] * 1000, 2),
                        $entry->bags_count ?? 0,
                        $r['materials_cost'],
                        $r['bag_cost'],
                        $r['units_consumed'],
                        $r['electricity_rate'],
                        $r['electricity_cost'],
                        $entry->labor_type,
                        $entry->labor_value,
                        $r['labor_cost'],
                        $r['total_cost'],
                        $r['cost_per_mt'],
                        $r['cost_per_kg'],
                    ]);
                }

                fclose($out);
            }, $filename, ['Content-Type' => 'text/csv']);
        }

        $totalOutputMt = round((float) $rows->sum('produced_mt'), 4);
        $totalMaterialsCost = round((float) $rows->sum('materials_cost'), 2);
        $totalBagCost = round((float) $rows->sum('bag_cost'), 2);
        $totalUnitsConsumed = round((float) $rows->sum('units_consumed'), 2);
        $totalElectricityCost = round((float) $rows->sum('electricity_cost'), 2);
        $totalLaborCost = round((float) $rows->sum('labor_cost'), 2);
        $grandTotalCost = round((float) $rows->sum('total_cost'), 2);
        $avgCostPerMt = $totalOutputMt > 0 ? round($grandTotalCost / $totalOutputMt, 2) : 0.0;

        $summary = [
            'entries_count' => $rows->count(),
            'total_output_mt' => $totalOutputMt,
            'total_materials_cost' => $totalMaterialsCost,
            'total_bag_cost' => $totalBagCost,
            'total_units_consumed' => $totalUnitsConsumed,
            'electricity_rate' => $electricityRate,
            'total_electricity_cost' => $totalElectricityCost,
            'total_labor_cost' => $totalLaborCost,
            'grand_total_cost' => $grandTotalCost,
            'avg_cost_per_mt' => $avgCostPerMt,
        ];

        $plants = Machine::where('tenant_id', $tenantId)->orderBy('name')->get(['id', 'name', 'code']);
        $shifts = ProductionShift::where('tenant_id', $tenantId)->orderBy('name')->get(['id', 'name']);
        $branches = Branch::where('tenant_id', $tenantId)->with('company:id,company_name')->orderBy('company_id')->orderBy('name')->get();
        $finishedProducts = Product::where('tenant_id', $tenantId)
            ->whereNull('parent_id')
            ->whereIn('type', ['finished_good', 'semi_finished'])
            ->orderBy('name')
            ->get(['id', 'name', 'sku']);
        $batches = PlantProductionEntry::where('tenant_id', $tenantId)
            ->whereNotNull('batch_number')
            ->where('batch_number', '!=', '')
            ->orderByDesc('id')
            ->distinct()
            ->limit(200)
            ->pluck('batch_number');

        return view('modules.production.reports.cost', compact(
            'rows',
            'summary',
            'electricityRate',
            'plants',
            'shifts',
            'branches',
            'finishedProducts',
            'batches'
        ));
    }
}
