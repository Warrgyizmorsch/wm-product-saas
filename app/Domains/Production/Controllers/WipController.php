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
            'warehouses'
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
        $totalOrderReworkCost = (float) $reworksById->sum('actual_cost');
        $reworkOrderNumbers = $reworksById->pluck('rework_number')->all();
        $wipAuditCosts = [
            'original_total' => max(0.0, round($totalOrderWipCost - $totalOrderReworkCost, 4)),
            'rework_total' => round($totalOrderReworkCost, 4),
            'combined_total' => round($totalOrderWipCost, 4),
            'rework_numbers' => $reworkOrderNumbers,
        ];

        return view('modules.production.wip.show', compact('wip', 'warehouses', 'timeLogs', 'revisionHistories', 'canAdjustTime', 'wipAuditCosts', 'issuedMaterials', 'operationBreakdown'));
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
