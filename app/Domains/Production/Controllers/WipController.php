<?php

namespace App\Domains\Production\Controllers;

use App\Http\Controllers\Controller;
use App\Domains\Production\Models\ProductionWip;
use App\Domains\Production\Models\ProductionWipTransaction;
use App\Domains\Production\Models\ProductionOperationTimeLog;
use App\Domains\Production\Models\ProductionOrderOperation;
use App\Domains\Production\Repositories\ProductionWipRepositoryInterface;
use App\Domains\Production\Services\OperationTimeLogService;
use App\Domains\Production\Services\ProductionWipService;
use App\Domains\Inventory\Models\Warehouse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class WipController extends Controller
{
    public function __construct(
        private readonly ProductionWipService $wipService,
        private readonly ProductionWipRepositoryInterface $wipRepository
    ) {
    }

    public function index(Request $request)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.mes.execute'), 403);
        $tenantId = require_tenant_id();

        // Self-heal: initialize WIP for any existing released or in-progress orders that do not have a WIP card yet
        $uninitializedOrders = $this->wipRepository->getUninitializedOrders($tenantId);

        foreach ($uninitializedOrders as $order) {
            try {
                $this->wipService->initializeWip($order->id);
            } catch (\Exception $e) {
                // Fail-safe to avoid blocking page load
            }
        }

        $viewMode = $request->input('view', 'order');
        $search = $request->input('search');
        $status = $request->input('status');
        $workCenterIdFilter = $request->filled('work_center_id') ? (int) $request->input('work_center_id') : null;

        // Validate work center filter ownership if provided
        if ($workCenterIdFilter) {
            \App\Domains\Production\Models\WorkCenter::where('tenant_id', $tenantId)->findOrFail($workCenterIdFilter);
        }

        // Server-side paginated orders query
        $perPage = min(max((int) $request->input('per_page', 10), 1), 50);
        $ordersPaginator = $this->wipService->getConsolidatedOrderWipSummaries($tenantId, $search, $status, $perPage);

        // Pre-aggregate Work-Center summaries & Batch Pipeline data for orders on the current page
        $orderSummariesMap = [];
        $orderBatchPipelinesMap = [];
        $finalQcMap = []; // QR-18: final QC status per order whose product has approved plans
        $finalGate = app(\App\Domains\Production\Services\FinalQualityGateService::class);
        foreach ($ordersPaginator->items() as $order) {
            $summaries = $this->wipService->getWorkCenterWipSummaries($tenantId, $order->id, $workCenterIdFilter);
            $orderSummariesMap[$order->id] = $summaries;
            $orderBatchPipelinesMap[$order->id] = $this->wipService->getBatchPipelineData($order->id);

            $orderModel = $order instanceof \App\Domains\Production\Models\ProductionOrder ? $order : \App\Domains\Production\Models\ProductionOrder::find($order->id);
            $finalPlans = $orderModel ? $finalGate->plans($orderModel) : collect();
            if ($finalPlans->isNotEmpty()) {
                $finalQcMap[$order->id] = [
                    'summary' => $finalGate->summary($orderModel),
                    'checklist' => $finalPlans->map(fn ($plan) => ['plan' => $plan, 'is_mandatory' => true, 'source' => 'final'])->values(),
                ];
            }
        }

        // Flat card fallback view query
        $filters = array_filter([
            'search' => $search,
            'status' => $status,
            'work_center_id' => $workCenterIdFilter,
        ]);
        $wips = $this->wipRepository->paginateWip($filters, $perPage)->withQueryString();

        // Calculate tenant-scoped summary KPI metrics using aggregate DB selectRaw
        $wipSummary = $this->wipRepository->getWipKpiSummary($tenantId);

        $workCenters = \App\Domains\Production\Models\WorkCenter::where('tenant_id', $tenantId)->orderBy('name')->get();
        $warehouses = \App\Domains\Inventory\Models\Warehouse::where('tenant_id', $tenantId)->orderByDesc('is_default')->get();

        $orderIdsOnPage = collect($ordersPaginator->items())->pluck('id')->all();
        $wipTransferredMap = !empty($orderIdsOnPage)
            ? ProductionWipTransaction::where('tenant_id', $tenantId)
                ->whereIn('production_order_id', $orderIdsOnPage)
                ->where('transaction_type', 'converted_to_finished_goods')
                ->get(['production_order_id', 'cost_added'])
                ->groupBy('production_order_id')
                ->map(fn ($rows) => round((float) $rows->sum(fn ($r) => abs((float) $r->cost_added)), 2))
                ->all()
            : [];

        return view('modules.production.wip.index', compact(
            'wips',
            'wipSummary',
            'viewMode',
            'ordersPaginator',
            'orderSummariesMap',
            'orderBatchPipelinesMap',
            'finalQcMap',
            'workCenters',
            'workCenterIdFilter',
            'warehouses',
            'wipTransferredMap'
        ));
    }

    /**
     * QR-18: final QC of the finished product, recorded from the WIP section. Only the accepted quantity can then be
     * received into a warehouse.
     */
    public function finalQc(Request $request, int $orderId)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.mes.execute'), 403);

        $request->validate([
            'accepted_qty' => 'required|numeric|min:0',
            'rejected_qty' => 'required|numeric|min:0',
            'defect_reason' => 'nullable|string|max:255',
            'remarks' => 'nullable|string|max:500',
            'parameter_values' => 'nullable|array',
            'parameter_values.*' => 'nullable|array',
            'parameter_values.*.*' => 'nullable|string|max:1000',
        ]);

        $order = \App\Domains\Production\Models\ProductionOrder::where('tenant_id', require_tenant_id())->findOrFail($orderId);

        try {
            $inspection = app(\App\Domains\Production\Services\QualityInspectionService::class)->recordFinalInspection($order, [
                'accepted_qty' => $request->input('accepted_qty'),
                'rejected_qty' => $request->input('rejected_qty'),
                'defect_reason' => $request->input('defect_reason'),
                'remarks' => $request->input('remarks'),
                'parameter_values' => (array) $request->input('parameter_values', []),
            ], auth()->id());

            $fmt = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.');

            return redirect()->back()->with('success', "Final QC recorded: {$fmt($inspection->passed_qty)} accepted, {$fmt($inspection->failed_qty)} rejected. Accepted units can now be received.");
        } catch (InvalidArgumentException $e) {
            return redirect()->back()->withInput()->with('error', $e->getMessage());
        }
    }

    /**
     * AJAX endpoint for server-side paginated Work Center batch rows.
     */
    public function getWorkCenterBatches(Request $request, int $orderId, int $workCenterId)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.mes.execute'), 403);
        $tenantId = require_tenant_id();

        $order = \App\Domains\Production\Models\ProductionOrder::where('tenant_id', $tenantId)->findOrFail($orderId);
        $workCenter = \App\Domains\Production\Models\WorkCenter::where('tenant_id', $tenantId)->findOrFail($workCenterId);

        $perPage = min(max((int) $request->input('per_page', 5), 1), 50);
        $status = $request->input('status');
        $search = $request->input('search');

        $paginatedWips = $this->wipService->getPaginatedWorkCenterWips(
            $tenantId,
            $order->id,
            $workCenter->id,
            $status,
            $search,
            $perPage
        );

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json([
                'success' => true,
                'order_id' => $order->id,
                'work_center_id' => $workCenter->id,
                'current_page' => $paginatedWips->currentPage(),
                'last_page' => $paginatedWips->lastPage(),
                'per_page' => $paginatedWips->perPage(),
                'total' => $paginatedWips->total(),
                'has_more' => $paginatedWips->hasMorePages(),
                'html' => view('modules.production.wip.partials.work-center-batch-rows', [
                    'wips' => $paginatedWips->items(),
                ])->render(),
            ]);
        }

        return redirect()->route('production.wip.index', ['view' => 'order']);
    }

    public function show(int $id)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.mes.execute'), 403);
        $tenantId = require_tenant_id();

        $timeLogService = app(OperationTimeLogService::class);
        $timeLogService->processExpiredAutoPauses($tenantId);

        $wip = ProductionWip::where('tenant_id', $tenantId)
            ->with(['order.operations.workCenter', 'order.operations.scheduleOperation', 'product', 'currentRoutingOperation', 'currentWorkCenter', 'currentMachine', 'transactions.fromOperation', 'transactions.toOperation', 'transactions.operator', 'transactions.batch'])
            ->findOrFail($id);

        $warehouses = Warehouse::where('tenant_id', $tenantId)->orderByDesc('is_default')->get();

        $timeLogs = ProductionOperationTimeLog::where('tenant_id', $tenantId)
            ->where(function ($q) use ($wip) {
                $q->where('production_wip_id', $wip->id)
                    ->orWhere('production_order_id', $wip->production_order_id);
            })
            ->where('is_active', true)
            ->with(['orderOperation', 'shift', 'machine', 'operator', 'creator'])
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->get();

        $revisionHistories = $timeLogService->getRevisionHistoryMap($timeLogs);

        $canAdjustTime = auth()->user()->hasProductionPermission('production.mes.adjust_time')
            && $wip->order
            && $timeLogService->canAdjustOrder($wip->order);

        $orderId = (int) $wip->production_order_id;

        // Per-issue material ledger shown inside the single order WIP
        $issueStockTxns = \Illuminate\Support\Facades\DB::table('stock_transactions')
            ->where('tenant_id', $tenantId)
            ->where('reference_type', 'Production Material Issue')
            ->where('reference_id', $orderId)
            ->get(['id', 'product_id', 'quantity', 'total_value', 'unit_cost']);
        $usedFallbackTxnIds = [];

        $issuedMaterials = \App\Domains\Production\Models\ProductionOrderIssue::where('tenant_id', $tenantId)
            ->where('production_order_id', $orderId)
            ->with(['product:id,name,sku,unit_cost,cost_price', 'inventoryBatch:id,batch_number', 'remnant:id,remnant_code,unit_cost', 'batches.stockTransaction:id,total_value'])
            ->orderBy('issued_at')
            ->orderBy('id')
            ->get()
            ->map(function ($iss) use ($issueStockTxns, &$usedFallbackTxnIds) {
                $seen = [];
                $val = 0.0;
                foreach ($iss->batches as $b) {
                    $tx = $b->stockTransaction;
                    if ($tx && !isset($seen[$tx->id])) {
                        $seen[$tx->id] = true;
                        $usedFallbackTxnIds[$tx->id] = true;
                        $val += (float) ($tx->total_value ?? 0.0);
                    }
                }
                if ($val <= 0 && $iss->remnant_id && $iss->remnant) {
                    $val = (float) $iss->quantity_issued * (float) ($iss->remnant->unit_cost ?? 0);
                }
                if ($val <= 0) {
                    $match = $issueStockTxns->first(function ($st) use ($iss, $usedFallbackTxnIds) {
                        return !isset($usedFallbackTxnIds[$st->id])
                            && (int) $st->product_id === (int) $iss->product_id
                            && abs((float) $st->quantity - (float) $iss->quantity_issued) < 0.0001;
                    });
                    if ($match) {
                        $usedFallbackTxnIds[$match->id] = true;
                        $val = (float) ($match->total_value ?? 0.0);
                    }
                }
                if ($val <= 0) {
                    $uCost = (float) ($iss->product?->unit_cost ?? $iss->product?->cost_price ?? 0.0);
                    $val = (float) $iss->quantity_issued * $uCost;
                }
                return [
                    'id' => $iss->id,
                    'issued_at' => $iss->issued_at,
                    'product_name' => $iss->product?->name ?? ("Product #{$iss->product_id}"),
                    'sku' => $iss->product?->sku ?? '',
                    'quantity' => (float) $iss->quantity_issued,
                    'value' => round($val, 4),
                    'issue_type' => $iss->issue_type ?? 'production',
                    'batch_number' => $iss->inventoryBatch?->batch_number,
                    'remnant_code' => $iss->remnant?->remnant_code,
                    'serials' => is_array($iss->serial_numbers) ? $iss->serial_numbers : [],
                    'rework_order_id' => $iss->rework_order_id,
                ];
            });

        $materialDeductions = $wip->order
            ? app(\App\Domains\Production\Services\ProductionCostVarianceService::class)->getMaterialDeductions($wip->order)
            : ['remnants' => collect(), 'abnormal_scraps' => collect()];
        $grossIssuedVal = round((float) $issuedMaterials->where('value', '>', 0)->sum('value'), 4);
        $returnedVal = round(abs((float) $issuedMaterials->where('value', '<', 0)->sum('value')), 4);
        $remnantCreditVal = round((float) $materialDeductions['remnants']->sum('value'), 4);
        $abnormalScrapCreditVal = round((float) $materialDeductions['abnormal_scraps']->sum('value'), 4);
        $materialSummary = [
            'gross_issued' => $grossIssuedVal,
            'returned' => $returnedVal,
            'remnant_credit' => $remnantCreditVal,
            'abnormal_scrap_credit' => $abnormalScrapCreditVal,
            'net_material' => round($grossIssuedVal - $returnedVal - $remnantCreditVal - $abnormalScrapCreditVal, 4),
        ];

        // Per-operation & rework cost breakdown inside the single order WIP
        $txByRoutingOp = $wip->transactions
            ->whereIn('transaction_type', ['progress_logged', 'operation_completed'])
            ->groupBy('from_operation_id');
        $consByOp = \Illuminate\Support\Facades\DB::table('production_operation_material_consumptions')
            ->where('tenant_id', $tenantId)
            ->where('production_order_id', $orderId)
            ->selectRaw('operation_id, sum(quantity) as qty')
            ->groupBy('operation_id')
            ->pluck('qty', 'operation_id');
        $reworksById = \App\Domains\Production\Models\ProductionReworkOrder::where('tenant_id', $tenantId)
            ->where('original_production_order_id', $orderId)
            ->get()
            ->keyBy('id');

        $operationBreakdown = ($wip->order?->operations ?? collect())->sortBy('sequence')->values()->map(function ($op) use ($txByRoutingOp, $consByOp, $reworksById) {
            $rw = $op->rework_order_id ? $reworksById->get($op->rework_order_id) : null;
            $txs = $rw ? collect() : ($txByRoutingOp->get($op->routing_operation_id) ?? collect());
            $cost = $rw ? (float) $rw->actual_cost : (float) $txs->sum('cost_added');
            $batchLabels = $txs->map(fn ($t) => $t->batch?->batch_number)->filter()->unique()->values()->all();
            return [
                'id' => $op->id,
                'operation_number' => $op->operation_number,
                'name' => $op->name,
                'is_rework' => (bool) $op->rework_order_id,
                'rework_number' => $rw?->rework_number,
                'work_center' => $op->workCenter?->name ?? '—',
                'status' => $op->status,
                'quantity_produced' => (float) ($op->quantity_produced ?? 0),
                'time_minutes' => round((float) ($op->setup_time_actual ?? 0) + (float) ($op->processing_time_actual ?? 0), 2),
                'material_consumed_qty' => round((float) ($consByOp->get($op->id) ?? 0), 4),
                'cost' => round($cost, 4),
                'batches' => $batchLabels,
            ];
        });

        $totalOrderWipCost = (float) $wip->total_value;
        $transferredToFgCost = round((float) $wip->transactions
            ->where('transaction_type', 'converted_to_finished_goods')
            ->sum(fn ($t) => abs((float) $t->cost_added)), 4);
        $remainingWipCost = max(0.0, round($totalOrderWipCost - $transferredToFgCost, 4));
        $wipCostSummary = [
            'total_incurred' => round($totalOrderWipCost, 4),
            'transferred_to_fg' => $transferredToFgCost,
            'remaining_wip' => $remainingWipCost,
        ];

        // WIP Batch roll-forward cost hierarchy (outer = OP-level WIP batches; split children nested inside modal)
        $reworkSvc = app(\App\Domains\Production\Services\ReworkService::class);
        $convTotal = (float) $wip->labor_cost + (float) $wip->machine_cost + (float) $wip->overhead_cost;
        $rLab = $convTotal > 0 ? ((float) $wip->labor_cost / $convTotal) : 0.0;
        $rMach = $convTotal > 0 ? ((float) $wip->machine_cost / $convTotal) : 0.0;

        $opsById = ($wip->order?->operations ?? collect())->keyBy('id');
        $orderBatches = \App\Domains\Production\Models\ProductionBatch::where('tenant_id', $tenantId)
            ->where('production_order_id', $orderId)
            ->orderBy('id')
            ->get()
            ->keyBy('id');
        $batchIds = $orderBatches->keys()->all();

        $genealogy = !empty($batchIds)
            ? \App\Domains\Production\Models\ProductionBatchGenealogy::where('tenant_id', $tenantId)
                ->where(fn ($q) => $q->whereIn('parent_batch_id', $batchIds)->orWhereIn('child_batch_id', $batchIds))
                ->get()
            : collect();
        $splitChildIds = $genealogy->where('type', 'split')->pluck('child_batch_id')->map(fn ($v) => (int) $v)->unique()->all();
        $splitChildrenByParent = $genealogy->where('type', 'split')->groupBy('parent_batch_id');
        $transferParentsByChild = $genealogy->where('type', 'operation_transfer')->groupBy('child_batch_id');
        $mergeParentsByChild = $genealogy->where('type', 'merge')->groupBy('child_batch_id');

        $consRows = \App\Domains\Production\Models\ProductionOperationMaterialConsumption::where('tenant_id', $tenantId)
            ->where('production_order_id', $orderId)
            ->with(['product:id,name,sku', 'operation:id,operation_number,name'])
            ->get()
            ->groupBy('production_batch_id');

        $fgReceiptBatches = \App\Domains\Production\Models\ProductionOrderReceipt::where('tenant_id', $tenantId)
            ->where('production_order_id', $orderId)
            ->whereNotNull('inventory_batch_id')
            ->pluck('inventory_batch_id')
            ->unique()
            ->all();
        $fgBatchNames = !empty($fgReceiptBatches)
            ? \App\Domains\Inventory\Models\Batch::whereIn('id', $fgReceiptBatches)->pluck('batch_number')->all()
            : [];

        $unitCostCache = [];
        $computeOwnStats = function ($batch) use ($consRows, $wip, $reworkSvc, $tenantId, $orderId, &$unitCostCache, $rLab, $rMach) {
            $bCons = $consRows->get($batch->id) ?? collect();
            $materials = [];
            $bMatCost = 0.0;
            foreach ($bCons as $c) {
                $pid = (int) $c->product_id;
                if (!isset($unitCostCache[$pid])) {
                    $unitCostCache[$pid] = $reworkSvc->resolveIssuedUnitCost($tenantId, $orderId, $pid);
                }
                $lineVal = round((float) $c->quantity * $unitCostCache[$pid], 4);
                $bMatCost += $lineVal;
                $materials[] = [
                    'product_name' => $c->product?->name ?? ("Product #{$pid}"),
                    'sku' => $c->product?->sku ?? '',
                    'operation' => $c->operation?->operation_number ?? '—',
                    'quantity' => (float) $c->quantity,
                    'unit_cost' => $unitCostCache[$pid],
                    'total_cost' => $lineVal,
                ];
            }

            $bTxs = $wip->transactions
                ->where('production_batch_id', $batch->id)
                ->whereIn('transaction_type', ['progress_logged', 'operation_completed']);
            $bConvCost = (float) $bTxs->sum('cost_added');
            $bLab = round($bConvCost * $rLab, 4);
            $bMach = round($bConvCost * $rMach, 4);
            $bOh = round(max(0.0, $bConvCost - $bLab - $bMach), 4);
            $operations = $bTxs->map(fn ($t) => [
                'at' => $t->transaction_at?->format('d/m/Y H:i') ?? '—',
                'operation' => $t->fromOperation?->name ?? 'Operation',
                'qty' => (float) $t->quantity,
                'cost' => round((float) $t->cost_added, 4),
                'remarks' => $t->remarks,
            ])->values()->all();

            $bLogQty = (float) $bTxs->sum('quantity');
            $effectiveQty = round((float) ($batch->carried_good_qty ?? 0) + $bLogQty, 4);
            if ($effectiveQty <= 0.0001) {
                $effectiveQty = (float) ($batch->actual_quantity > 0 ? $batch->actual_quantity : $batch->planned_quantity);
            }

            return [
                'qty' => $effectiveQty,
                'material_cost' => round($bMatCost, 4),
                'labor_cost' => $bLab,
                'machine_cost' => $bMach,
                'overhead_cost' => $bOh,
                'conversion_cost' => round($bConvCost, 4),
                'own_total' => round($bMatCost + $bConvCost, 4),
                'materials' => $materials,
                'operations' => $operations,
            ];
        };

        $ownByBatch = [];
        foreach ($orderBatches as $bid => $b) {
            $ownByBatch[$bid] = $computeOwnStats($b);
        }

        // Compute top-level batches for cost propagation in topological (seq, id) order
        $allNonSplitChildren = $orderBatches
            ->reject(fn ($b) => in_array((int) $b->id, $splitChildIds, true))
            ->sortBy(function ($b) use ($opsById) {
                $op = $b->source_operation_id ? $opsById->get($b->source_operation_id) : null;
                return sprintf('%06d-%010d', (int) ($op?->sequence ?? 999999), (int) $b->id);
            })
            ->values();

        $cumulativeByBatch = [];
        $finalOpSeq = $allNonSplitChildren->map(fn ($b) => (int) ($opsById->get($b->source_operation_id)?->sequence ?? -1))->max();
        $splitChildrenByParentAll = $splitChildrenByParent;
        $mergeParentsByChildAll = $mergeParentsByChild;

        $fullBreakdown = $allNonSplitChildren->map(function ($batch) use ($opsById, $ownByBatch, $transferParentsByChild, $mergeParentsByChild, $splitChildrenByParent, $genealogy, $orderBatches, &$cumulativeByBatch, $finalOpSeq, $fgBatchNames) {
            $own = $ownByBatch[$batch->id];
            $srcOp = $batch->source_operation_id ? $opsById->get($batch->source_operation_id) : null;
            $stageLabel = $srcOp ? ($srcOp->operation_number . ' · ' . $srcOp->name) : 'Order WIP';

            // Collect same-operation split/merge ancestors so merged batches display combined stage costs instead of fake "carried forward"
            $mergeAncestorIds = [];
            $mLinksDirect = $mergeParentsByChild->get($batch->id) ?? collect();
            if ($mLinksDirect->isNotEmpty()) {
                $queue = $mLinksDirect->pluck('parent_batch_id')->map(fn ($v) => (int) $v)->all();
                $visited = [(int) $batch->id => true];
                while (!empty($queue)) {
                    $pid = array_shift($queue);
                    if (isset($visited[$pid])) {
                        continue;
                    }
                    $visited[$pid] = true;
                    $pb = $orderBatches->get($pid);
                    if (!$pb) {
                        continue;
                    }
                    // Stay strictly within the same operation (cross-op parents belong in carried_forward)
                    if ((int) ($pb->source_operation_id ?? 0) !== (int) ($batch->source_operation_id ?? 0)) {
                        continue;
                    }
                    $mergeAncestorIds[] = $pid;
                    $upLinks = $genealogy->whereIn('type', ['split', 'merge'])->where('child_batch_id', $pid);
                    foreach ($upLinks as $ul) {
                        $uid = (int) $ul->parent_batch_id;
                        if (!isset($visited[$uid])) {
                            $queue[] = $uid;
                        }
                    }
                }
            }

            $dispMatCost = $own['material_cost'];
            $dispLabCost = $own['labor_cost'];
            $dispMachCost = $own['machine_cost'];
            $dispOhCost = $own['overhead_cost'];
            $dispConvCost = $own['conversion_cost'];
            $dispOwnTotal = $own['own_total'];
            $dispMaterials = $own['materials'];
            $dispOperations = $own['operations'];

            if (!empty($mergeAncestorIds)) {
                foreach ($mergeAncestorIds as $aid) {
                    $aOwn = $ownByBatch[$aid] ?? null;
                    if (!$aOwn) {
                        continue;
                    }
                    $dispMatCost += $aOwn['material_cost'];
                    $dispLabCost += $aOwn['labor_cost'];
                    $dispMachCost += $aOwn['machine_cost'];
                    $dispOhCost += $aOwn['overhead_cost'];
                    $dispConvCost += $aOwn['conversion_cost'];
                    $dispOwnTotal += $aOwn['own_total'];
                    $dispMaterials = array_merge($aOwn['materials'], $dispMaterials);
                    $dispOperations = array_merge($aOwn['operations'], $dispOperations);
                }

                // Combine duplicate material lines (same product + sku + op + unit_cost) cleanly
                $groupedMats = [];
                foreach ($dispMaterials as $m) {
                    $key = ($m['product_name'] ?? '') . '|' . ($m['sku'] ?? '') . '|' . ($m['operation'] ?? '') . '|' . number_format((float) ($m['unit_cost'] ?? 0), 4, '.', '');
                    if (!isset($groupedMats[$key])) {
                        $groupedMats[$key] = $m;
                    } else {
                        $groupedMats[$key]['quantity'] = round((float) $groupedMats[$key]['quantity'] + (float) $m['quantity'], 4);
                        $groupedMats[$key]['total_cost'] = round((float) $groupedMats[$key]['total_cost'] + (float) $m['total_cost'], 4);
                    }
                }
                $dispMaterials = array_values($groupedMats);
            }

            // Sum carried-forward cost strictly from cross-operation predecessor WIP batch(es) via operation_transfer
            $carriedForward = 0.0;
            $carriedFrom = [];
            $transferTargetIds = array_values(array_unique(array_merge([(int) $batch->id], $mergeAncestorIds)));
            $seenPred = [];
            foreach ($transferTargetIds as $tid) {
                $predLinks = $transferParentsByChild->get($tid) ?? collect();
                foreach ($predLinks as $link) {
                    $pid = (int) $link->parent_batch_id;
                    if (isset($seenPred[$pid]) || !isset($cumulativeByBatch[$pid])) {
                        continue;
                    }
                    $seenPred[$pid] = true;
                    $prevAmt = (float) $cumulativeByBatch[$pid];
                    $carriedForward += $prevAmt;
                    $carriedFrom[] = [
                        'batch_number' => $orderBatches->get($pid)?->batch_number ?? ("WIP Batch #{$pid}"),
                        'amount' => round($prevAmt, 4),
                        'type' => (string) ($link->type ?? 'transfer'),
                    ];
                }
            }

            // Include split children nested inside this parent's modal (proportional cost distribution)
            $childLinks = $splitChildrenByParent->get($batch->id) ?? collect();
            $childrenQtySum = (float) $childLinks->sum(fn ($l) => (float) ($ownByBatch[$l->child_batch_id]['qty'] ?? $l->quantity));
            $isConsumedParent = $batch->status === \App\Domains\Production\Models\ProductionBatch::STATUS_CONSUMED && $childrenQtySum > 0.0001;
            $parentOriginalQty = $isConsumedParent
                ? max(0.0001, $childrenQtySum)
                : max(0.0001, $own['qty'] + $childrenQtySum);
            $cumulative = round($carriedForward + $dispOwnTotal, 4);
            $cumulativeByBatch[$batch->id] = $cumulative;

            $children = $childLinks->map(function ($link) use ($orderBatches, $ownByBatch, $cumulative, $parentOriginalQty, &$cumulativeByBatch) {
                $cid = (int) $link->child_batch_id;
                $cb = $orderBatches->get($cid);
                $cOwn = $ownByBatch[$cid] ?? ['qty' => (float) $link->quantity, 'material_cost' => 0, 'labor_cost' => 0, 'machine_cost' => 0, 'overhead_cost' => 0, 'own_total' => 0];
                $share = min(1.0, (float) $cOwn['qty'] / $parentOriginalQty);
                $allocBase = round($cumulative * $share, 4);
                $childTotal = round($allocBase + $cOwn['own_total'], 4);
                $cumulativeByBatch[$cid] = $childTotal;
                return [
                    'batch_number' => $cb?->batch_number ?? ("WIP Child #{$cid}"),
                    'status' => $cb?->status ?? 'planned',
                    'qty' => (float) $cOwn['qty'],
                    'allocated_cost' => $allocBase,
                    'own_total' => $cOwn['own_total'],
                    'total_cost' => $childTotal,
                ];
            })->values()->all();

            $isFinal = $srcOp && (int) $srcOp->sequence === (int) $finalOpSeq;
            $tooltipParts = array_map(fn ($cf) => format_currency($cf['amount']) . ' from ' . $cf['batch_number'], $carriedFrom);

            return [
                'id' => $batch->id,
                'batch_number' => $batch->batch_number,
                'stage_label' => $stageLabel,
                'status' => $batch->status,
                'qty' => $own['qty'],
                'carried_forward' => round($carriedForward, 4),
                'carried_from' => $carriedFrom,
                'carried_tooltip' => !empty($tooltipParts) ? ('Includes ' . implode(' + ', $tooltipParts) . ' carried forward from previous WIP stage.') : '',
                'material_cost' => round($dispMatCost, 4),
                'labor_cost' => round($dispLabCost, 4),
                'machine_cost' => round($dispMachCost, 4),
                'overhead_cost' => round($dispOhCost, 4),
                'conversion_cost' => round($dispConvCost, 4),
                'own_total' => round($dispOwnTotal, 4),
                'total_cost' => $cumulative,
                'materials' => $dispMaterials,
                'operations' => $dispOperations,
                'children' => $children,
                'fg_batches' => $isFinal ? $fgBatchNames : [],
            ];
        });

        // Exclude consumed batches that were already superseded by a split/merge child (so OP qty never double-counts 3 + 10 = 13)
        $supersededParentIds = $genealogy->whereIn('type', ['split', 'merge'])
            ->pluck('parent_batch_id')
            ->map(fn ($v) => (int) $v)
            ->unique()
            ->all();

        $supersededBatchNames = $orderBatches
            ->filter(fn ($b) => $b->status === \App\Domains\Production\Models\ProductionBatch::STATUS_CONSUMED && in_array((int) $b->id, $supersededParentIds, true))
            ->pluck('batch_number')
            ->all();
        if (!empty($supersededBatchNames)) {
            $operationBreakdown = $operationBreakdown->map(function ($opRow) use ($supersededBatchNames) {
                $opRow['batches'] = array_values(array_diff($opRow['batches'], $supersededBatchNames));
                return $opRow;
            });
        }

        // Build clean lineage summary for any merged batch's modal
        $batchBreakdown = $fullBreakdown
            ->reject(fn ($row) => $row['status'] === \App\Domains\Production\Models\ProductionBatch::STATUS_CONSUMED && in_array((int) $row['id'], $supersededParentIds, true))
            ->map(function ($row) use ($mergeParentsByChildAll, $splitChildrenByParentAll, $orderBatches, $genealogy, $cumulativeByBatch) {
                $lineage = [];
                $mLinks = $mergeParentsByChildAll->get($row['id']) ?? collect();
                foreach ($mLinks as $ml) {
                    $pid = (int) $ml->parent_batch_id;
                    $pb = $orderBatches->get($pid);
                    $rootSplits = $genealogy->where('type', 'split')->where('child_batch_id', $pid)->pluck('parent_batch_id')->map(fn ($v) => (int) $v)->unique();
                    $rootNames = $rootSplits->map(fn ($rid) => $orderBatches->get($rid)?->batch_number)->filter()->implode(', ');
                    $lineage[] = [
                        'batch_number' => $pb?->batch_number ?? ("WIP Batch #{$pid}"),
                        'origin' => $rootNames !== '' ? "split from {$rootNames}" : 'direct',
                        'qty' => (float) $ml->quantity,
                        'amount' => round((float) ($cumulativeByBatch[$pid] ?? 0), 4),
                    ];
                }
                $row['lineage'] = $lineage;
                return $row;
            })
            ->values();

        $totalOrderReworkCost = (float) $reworksById->sum('actual_cost');
        $reworkOrderNumbers = $reworksById->pluck('rework_number')->all();
        $wipAuditCosts = [
            'original_total' => max(0.0, round($totalOrderWipCost - $totalOrderReworkCost, 4)),
            'rework_total' => round($totalOrderReworkCost, 4),
            'combined_total' => round($totalOrderWipCost, 4),
            'rework_numbers' => $reworkOrderNumbers,
        ];

        return view('modules.production.wip.show', compact('wip', 'warehouses', 'timeLogs', 'revisionHistories', 'canAdjustTime', 'wipAuditCosts', 'wipCostSummary', 'issuedMaterials', 'materialDeductions', 'materialSummary', 'operationBreakdown', 'batchBreakdown'));
    }

    public function transfer(Request $request, int $id)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.mes.execute'), 403);
        $tenantId = require_tenant_id();

        $wip = ProductionWip::where('tenant_id', $tenantId)->findOrFail($id);

        $request->validate([
            'from_operation_id' => 'required|integer',
            'to_operation_id' => 'required|integer',
            'quantity' => 'required|numeric|min:0.0001',
            'remarks' => 'nullable|string|max:255',
        ]);

        $fromOpId = (int) $request->input('from_operation_id');
        $toOpId = (int) $request->input('to_operation_id');

        // Context & Tenant validation: Ensure operations belong to this WIP's production order
        $orderOpExists = ProductionOrderOperation::where('tenant_id', $tenantId)
            ->where('production_order_id', $wip->production_order_id)
            ->where(function ($q) use ($toOpId) {
                $q->where('id', $toOpId)->orWhere('routing_operation_id', $toOpId);
            })
            ->exists();

        if (!$orderOpExists) {
            return redirect()->back()->with('error', 'Destination operation does not belong to this Production Order.');
        }

        try {
            $this->wipService->transferWip(
                $id,
                $fromOpId,
                $toOpId,
                (float) $request->input('quantity'),
                $request->input('remarks'),
                auth()->id()
            );

            return redirect()->back()->with('success', 'WIP quantity transferred to next stage successfully.');
        } catch (InvalidArgumentException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function adjust(Request $request, int $id)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.mes.execute'), 403);

        $request->validate([
            'quantity' => 'required|numeric|min:0',
            'scrap_quantity' => 'nullable|numeric|min:0',
            'rejected_quantity' => 'nullable|numeric|min:0',
            'reason' => 'required|string|max:255',
        ]);

        try {
            $this->wipService->adjustWip(
                $id,
                (float) $request->input('quantity'),
                $request->input('reason'),
                auth()->id(),
                $request->filled('scrap_quantity') ? (float) $request->input('scrap_quantity') : null,
                $request->filled('rejected_quantity') ? (float) $request->input('rejected_quantity') : null
            );

            return redirect()->back()->with('success', 'WIP quantity adjusted successfully.');
        } catch (InvalidArgumentException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function convertToFg(Request $request, int $id)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.mes.execute'), 403);

        $request->validate([
            'warehouse_id' => 'required|exists:warehouses,id',
            'quality_status' => 'nullable|string|in:passed,quarantine,failed',
            'remarks' => 'nullable|string|max:255',
        ]);

        try {
            $this->wipService->convertWipToFinishedGoods(
                $id,
                (int) $request->input('warehouse_id'),
                $request->input('remarks'),
                auth()->id(),
                $request->input('quality_status', 'passed')
            );

            return redirect()->route('production.wip.show', $id)->with('success', 'WIP converted and Finished Goods stock received.');
        } catch (InvalidArgumentException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function convertOrderToFg(Request $request, int $orderId)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.mes.execute'), 403);

        $request->validate([
            'warehouse_id' => 'required|exists:warehouses,id',
            'quality_status' => 'nullable|string|in:passed,quarantine,failed',
            'remarks' => 'nullable|string|max:255',
        ]);

        try {
            $totalConverted = $this->wipService->convertOrderWipToFinishedGoods(
                $orderId,
                (int) $request->input('warehouse_id'),
                $request->input('remarks'),
                auth()->id(),
                $request->input('quality_status', 'passed')
            );

            return redirect()->back()
                ->with('success', "Successfully received {$totalConverted} units into Finished Goods stock across all order WIP cards.");
        } catch (InvalidArgumentException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }
}
