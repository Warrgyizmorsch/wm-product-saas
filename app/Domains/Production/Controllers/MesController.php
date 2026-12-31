<?php

namespace App\Domains\Production\Controllers;

use App\Http\Controllers\Controller;
use App\Domains\Production\Models\ProductionSchedule;
use App\Domains\Production\Models\ProductionScheduleOperation;
use App\Domains\Production\Services\MesExecutionService;
use App\Domains\Production\Services\OperationShiftContextService;
use App\Domains\Production\Services\OperationTimeLogService;
use Illuminate\Http\Request;
use App\Domains\Production\Requests\MesCompleteOperationRequest;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use App\Domains\Production\Models\ProductionOperationTimeLog;
use App\Domains\Production\Models\ProductionOperatorAssignment;
use App\Domains\Production\Models\ProductionOrderOperation;
use App\Domains\Production\Models\ProductionBatch;
use App\Domains\Production\Models\ProductionSerialNumber;
use App\Domains\Production\Models\ProductionShift;

use App\Domains\Production\Models\ProductionBomItem;
use App\Domains\Production\Models\ProductionOrderScrap;
use App\Domains\Production\Models\ProductionOrderProgressLog;
use App\Domains\Production\Models\ProductionQualityInspection;
use App\Domains\Production\Models\ProductionNcr;
use App\Domains\Production\Models\ProductionReworkOrder;
use App\Domains\Production\Models\ProductionOrderReservation;
use Illuminate\Support\Facades\DB;

class MesController extends Controller
{
    public function __construct(
        private readonly MesExecutionService $mesService,
        private readonly ?OperationTimeLogService $timeLogService = null,
        private readonly ?OperationShiftContextService $shiftContextService = null
    ) {
    }

    /**
     * Operator Dashboard — shows all operations assigned to or relevant for the current user.
     */
    public function dashboard(Request $request)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.mes.execute'), 403);
        $tenantId = require_tenant_id();
        $userId = auth()->id();
        $search = $request->input('search');
        $orderId = $request->input('order_id');
        $productId = $request->input('product_id');
        $workCenterId = $request->input('work_center_id');
        $status = $request->input('status');

        $this->resolveTimeLogService()->processExpiredAutoPauses($tenantId);

        // Retrieve active schedules in this tenant with operations
        $activeSchedulesQuery = ProductionSchedule::with([
            'order.product',
            'order.operations.predecessorDependencies',
            'order.operations.scheduleOperation',
            'order.operations.routingOperation',
            'order.operations.machine',
            'order.operations.workCenter',
            'order.reservations.product.uom',
            'order.reservations.uom',
            'order.reservations.warehouse',
            'operations.workCenter',
            'operations.machine',
            'operations.orderOperation.vendor',
            'operations.orderOperation.sourceProduct',
            'operations.orderOperation.routingOperation',
            'operations.orderOperation.predecessorDependencies',
            'operations.orderOperation.latestDeliveryChallan',
            'operations.orderOperation.deliveryChallans',
            'operations.orderOperation.operatorAssignments.user',
            'operations.orderOperation.operator',
            'operations.orderOperation.executedBy',
            'operations.orderOperation.progressLogs.user',
        ])
            ->where('tenant_id', $tenantId);

        if ($status) {
            $activeSchedulesQuery->where('status', $status);
        } else {
            $activeSchedulesQuery->whereIn('status', [ProductionSchedule::STATUS_RELEASED, ProductionSchedule::STATUS_IN_PROGRESS]);
        }

        if ($orderId) {
            $activeSchedulesQuery->where('production_order_id', $orderId);
        }

        if ($productId) {
            $activeSchedulesQuery->whereHas('order', function ($q) use ($productId) {
                $q->where('product_id', $productId);
            });
        }

        if ($workCenterId) {
            $activeSchedulesQuery->whereHas('operations', function ($q) use ($workCenterId) {
                $q->where('work_center_id', $workCenterId);
            });
        }

        if ($search) {
            $activeSchedulesQuery->where(function ($q) use ($search) {
                $q->where('schedule_number', 'like', "%{$search}%")
                  ->orWhereHas('order', function ($oq) use ($search) {
                      $oq->where('order_number', 'like', "%{$search}%")
                        ->orWhereHas('product', function ($pq) use ($search) {
                            $pq->where('name', 'like', "%{$search}%")
                              ->orWhere('sku', 'like', "%{$search}%");
                        });
                  });
            });
        }

        $activeSchedules = $activeSchedulesQuery
            ->orderBy('scheduled_at', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        // Auto-evaluate readiness & completion for active schedules so next operations show ready instantly
        $poService = app(\App\Domains\Production\Services\ProductionOrderService::class);
        foreach ($activeSchedules as $sched) {
            if ($sched->order) {
                $poService->reconcileOperationReadiness($sched->order);
                $poService->evaluateAndAutoCompleteOrder($sched->order, $userId);
            }
        }

        // TT-04: material issued / used / left per in-house operation (the readiness Material column, as the floor needs it)
        $readinessService = app(\App\Domains\Production\Services\ProductionReadinessService::class);
        $materialBalances = [];
        foreach ($activeSchedules as $sched) {
            $order = $sched->order;
            if (!$order) {
                continue;
            }
            $readinessService->beginOrderContext($order);
            try {
                foreach ($sched->operations as $schedOp) {
                    $orderOp = $schedOp->orderOperation;
                    if (!$orderOp || in_array($orderOp->status, ['completed', 'cancelled', 'skipped'], true)) {
                        continue;
                    }
                    $balance = $readinessService->operationMaterialBalance($orderOp->setRelation('order', $order));
                    if ($balance !== null) {
                        $materialBalances[$orderOp->id] = $balance;
                    }
                }
            } finally {
                $readinessService->endOrderContext($order);
            }
        }

        // QU-05: per operation, its NCRs with units still to decide and its open rework orders — the row links to those
        // pages (the old Rework / Scrap popup is gone)
        $ncrActions = app(\App\Domains\Production\Services\NcrDecisionService::class)->forOperations(
            $tenantId,
            $activeSchedules->flatMap(fn ($s) => $s->operations->pluck('production_order_operation_id'))->all()
        );

        // Running operations (for stopwatch timer block countdowns — excludes unscheduled rework ops)
        $running = ProductionScheduleOperation::where('tenant_id', $tenantId)
            ->whereNull('rework_order_id')
            ->with([
                'schedule.order.product',
                'workCenter',
                'machine',
                'manualProduction',
                'orderOperation.routingOperation',
                'orderOperation.operatorAssignments.user',
                'orderOperation.vendor',
                'orderOperation.sourceProduct',
            ])
            ->whereHas('schedule', fn($q) => $q->whereIn('status', [ProductionSchedule::STATUS_RELEASED, ProductionSchedule::STATUS_IN_PROGRESS]))
            ->where('status', ProductionScheduleOperation::STATUS_RUNNING)
            ->orderBy('planned_start')
            ->get();

        // Paused operations (for completion modals — excludes unscheduled rework ops)
        $paused = ProductionScheduleOperation::where('tenant_id', $tenantId)
            ->whereNull('rework_order_id')
            ->with([
                'schedule.order.product',
                'workCenter',
                'machine',
                'manualProduction',
                'orderOperation.routingOperation',
                'orderOperation.operatorAssignments.user',
                'orderOperation.vendor',
                'orderOperation.sourceProduct',
            ])
            ->whereHas('schedule', fn($q) => $q->whereIn('status', [ProductionSchedule::STATUS_RELEASED, ProductionSchedule::STATUS_IN_PROGRESS]))
            ->where('status', ProductionScheduleOperation::STATUS_PAUSED)
            ->orderBy('planned_start')
            ->get();

        // Completed today count
        $completedToday = ProductionScheduleOperation::where('tenant_id', $tenantId)
            ->whereNull('rework_order_id')
            ->where('status', ProductionScheduleOperation::STATUS_COMPLETED)
            ->whereDate('actual_finish', today())
            ->count();

        // Active ready count (for performance sidebar tracker badge)
        $readyCount = ProductionScheduleOperation::where('tenant_id', $tenantId)
            ->whereNull('rework_order_id')
            ->whereHas('schedule', fn($q) => $q->whereIn('status', [ProductionSchedule::STATUS_RELEASED, ProductionSchedule::STATUS_IN_PROGRESS]))
            ->where('status', ProductionScheduleOperation::STATUS_READY)
            ->count();

        // Recently completed schedules
        $recentlyCompletedSchedules = ProductionSchedule::with([
            'order.product',
            'operations.workCenter',
            'operations.machine',
            'operations.orderOperation.vendor',
            'operations.orderOperation.routingOperation',
            'operations.orderOperation.predecessorDependencies',
            'operations.orderOperation.latestDeliveryChallan',
            'operations.orderOperation.deliveryChallans',
            'operations.orderOperation.operatorAssignments.user',
            'operations.orderOperation.operator',
            'operations.orderOperation.executedBy',
            'operations.orderOperation.progressLogs.user',
        ])
            ->where('tenant_id', $tenantId)
            ->where('status', ProductionSchedule::STATUS_COMPLETED)
            ->orderBy('completed_at', 'desc')
            ->limit(5)
            ->get();

        // Batch-preload per-operation metrics used repeatedly across schedule rows and modals
        $allSchedOps = $activeSchedules->flatMap->operations
            ->concat($recentlyCompletedSchedules->flatMap->operations)
            ->concat($running)
            ->concat($paused);

        $allOrderOps = $allSchedOps->map->orderOperation->filter();
        $allOrderOpIds = $allOrderOps->pluck('id')->unique()->values()->all();
        $qcOrderOpIds = $allOrderOps
            ->filter(fn ($orderOp) => (bool) ($orderOp->quality_required || ($orderOp->routingOperation?->quality_required ?? false)))
            ->pluck('id')
            ->unique()
            ->values()
            ->all();

        $allBomIds = $activeSchedules->pluck('order.bom_id')
            ->concat($recentlyCompletedSchedules->pluck('order.bom_id'))
            ->concat($running->pluck('schedule.order.bom_id'))
            ->concat($paused->pluck('schedule.order.bom_id'))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $mesBomItemsByKey = [];
        if (!empty($allBomIds)) {
            $bomItems = ProductionBomItem::where('tenant_id', $tenantId)
                ->whereIn('bom_id', $allBomIds)
                ->get(['bom_id', 'material_id', 'quantity']);
            foreach ($bomItems as $bi) {
                $mesBomItemsByKey[$bi->bom_id . ':' . $bi->material_id] = $bi;
            }
        }

        $mesLoggedQtyByOp = !empty($qcOrderOpIds)
            ? ProductionOrderProgressLog::whereIn('operation_id', $qcOrderOpIds)
                ->selectRaw('operation_id, COALESCE(SUM(quantity_produced), 0) as total')
                ->groupBy('operation_id')
                ->pluck('total', 'operation_id')
            : collect();

        $mesQcAggByOp = !empty($qcOrderOpIds)
            ? ProductionQualityInspection::whereIn('production_order_operation_id', $qcOrderOpIds)
                ->selectRaw("production_order_operation_id, COALESCE(SUM(COALESCE(inspected_quantity, passed_qty + failed_qty)), 0) as inspected_total, SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END) as approved_records, COALESCE(SUM(CASE WHEN status = 'approved' AND result = 'passed' THEN inspected_quantity ELSE 0 END), 0) as approved_passed, COALESCE(SUM(CASE WHEN status = 'approved' AND result = 'failed' THEN inspected_quantity ELSE 0 END), 0) as approved_failed")
                ->groupBy('production_order_operation_id')
                ->get()
                ->keyBy('production_order_operation_id')
            : collect();

        $mesScrapsByOp = !empty($allOrderOpIds)
            ? ProductionOrderScrap::where('tenant_id', $tenantId)
                ->whereIn('production_order_operation_id', $allOrderOpIds)
                ->selectRaw('production_order_operation_id, product_id, COALESCE(SUM(quantity), 0) as total')
                ->groupBy('production_order_operation_id', 'product_id')
                ->get()
                ->groupBy('production_order_operation_id')
            : collect();

        // Orders list for filtering active shopfloor orders
        $orders = \App\Domains\Production\Models\ProductionOrder::where('tenant_id', $tenantId)
            ->whereIn('status', [
                \App\Domains\Production\Models\ProductionOrder::STATUS_RELEASED,
                \App\Domains\Production\Models\ProductionOrder::STATUS_IN_PROGRESS
            ])
            ->with('product')
            ->orderBy('order_number')
            ->get();

        // Products list for filtering
        $products = \App\Domains\Inventory\Models\Product::where('tenant_id', $tenantId)
            ->orderBy('name')
            ->get();

        // Shifts assigned/active
        $shifts = ProductionShift::where('tenant_id', $tenantId)->where('active', true)->get();

        // Smart Shift Timer Context per schedule operation (real shift windows + snooze/auto-pause/overtime)
        $shiftCtxSvc = $this->resolveShiftContextService();
        $shiftContextsBySchedOp = [];
        foreach ($activeSchedules as $sched) {
            foreach ($sched->operations as $sOp) {
                $shiftContextsBySchedOp[$sOp->id] = $shiftCtxSvc->getShiftContext($sOp);
            }
        }

        // Operators list for shopfloor operator assignment, Work Centers, & Machines (QF-05: no plan picker any more)
        $operators = \App\Models\User::where('tenant_id', $tenantId)->get();
        $workCenters = \App\Domains\Production\Models\WorkCenter::where('tenant_id', $tenantId)->where(function($q) { $q->where('status', 'active')->orWhereNull('status'); })->get();
        $machines = \App\Domains\Production\Models\Machine::where('tenant_id', $tenantId)->get();
        $warehouses = \App\Domains\Inventory\Models\Warehouse::where('tenant_id', $tenantId)->where('status', 'active')->orderBy('name')->get();

        return view('modules.production.mes.dashboard', compact(
            'activeSchedules',
            'recentlyCompletedSchedules',
            'running',
            'paused',
            'completedToday',
            'readyCount',
            'shifts',
            'operators',
            'workCenters',
            'machines',
            'warehouses',
            'orders',
            'products',
            'materialBalances',
            'ncrActions',
            'mesBomItemsByKey',
            'mesLoggedQtyByOp',
            'mesQcAggByOp',
            'mesScrapsByOp',
            'shiftContextsBySchedOp'
        ));
    }


    public function start(Request $request, mixed $op)
    {
        abort_unless(auth()->user()->hasProductionPermission('production.mes.execute'), 403);

        if ($op === 'downtime') {
            return app(DowntimeController::class)->start($request);
        }

        $operationId = (int) $op;

        try {
            $machineId = $request->input('machine_id') ? (int) $request->input('machine_id') : null;
            $this->mesService->startOperation($operationId, $machineId, auth()->id());
            return redirect()->back()->with('success', 'Operation started successfully.');
        } catch (InvalidArgumentException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function pause(Request $request, int $op)
    {
        abort_unless(auth()->user()->hasProductionPermission('production.mes.execute'), 403);

        try {
            $this->mesService->pauseOperation($op, $request->input('remarks'), auth()->id());
            return redirect()->back()->with('success', 'Operation paused.');
        } catch (InvalidArgumentException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function resume(int $op)
    {
        abort_unless(auth()->user()->hasProductionPermission('production.mes.execute'), 403);

        try {
            $this->mesService->resumeOperation($op, auth()->id());
            return redirect()->back()->with('success', 'Operation resumed.');
        } catch (InvalidArgumentException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function complete(MesCompleteOperationRequest $request, int $op)
    {
        abort_unless(auth()->user()->hasProductionPermission('production.mes.execute'), 403);

        $data = $request->validated();
        $tenantId = require_tenant_id();
        $operatorId = auth()->id();
        if (!empty($data['operator_id'])) {
            $validOperator = \App\Models\User::where('tenant_id', $tenantId)
                ->where('id', (int) $data['operator_id'])
                ->value('id');
            if ($validOperator) {
                $operatorId = (int) $validOperator;
            }
        }

        try {
            $completed = $this->mesService->completeOperation($op, $data, $operatorId);
            $redirect = redirect()->back()->with(
                'success',
                $completed ? 'Operation completed and progress logged.' : 'Production progress logged successfully.'
            );
            // QR-05: a semi made inside the order must pass its QC before the next operation can use it
            if ($semiQc = $this->mesService->pendingSemiQcMessage($op)) {
                $redirect->with('warning', $semiQc);
            }
            return $redirect;
        } catch (InvalidArgumentException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    /** SF-6: "Raise PR / PO" for an outsourced operation from the MES floor (same action as the order screen). */
    public function raiseSubcontractPurchasing(int $orderOp)
    {
        abort_unless(auth()->user()->hasProductionPermission('production.mes.execute'), 403);
        $tenantId = require_tenant_id();
        $op = ProductionOrderOperation::where('tenant_id', $tenantId)->findOrFail($orderOp);
        abort_unless($op->order, 404);
        \Illuminate\Support\Facades\Gate::authorize('procureSubcontract', $op->order);

        return app(ProductionOrderController::class)->raiseSubcontractPurchasing($op, $tenantId);
    }

    public function logProgress(MesCompleteOperationRequest $request, int $op)
    {
        abort_unless(auth()->user()->hasProductionPermission('production.mes.execute'), 403);

        $data = $request->validated();

        try {
            $this->mesService->logPartialProgress($op, $data, auth()->id());
            $redirect = redirect()->back()->with('success', 'Daily progress logged successfully.');
            if ($semiQc = $this->mesService->pendingSemiQcMessage($op)) {
                $redirect->with('warning', $semiQc);
            }
            return $redirect;
        } catch (InvalidArgumentException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function hold(Request $request, int $op)
    {
        abort_unless(auth()->user()->hasProductionPermission('production.mes.execute'), 403);

        try {
            $this->mesService->holdOperation($op, $request->input('remarks'));
            return redirect()->back()->with('success', 'Operation placed on hold.');
        } catch (InvalidArgumentException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function cancel(Request $request, int $op)
    {
        abort_unless(auth()->user()->hasProductionPermission('production.mes.execute'), 403);

        try {
            $this->mesService->cancelOperation($op);
            return redirect()->back()->with('success', 'Operation cancelled.');
        } catch (InvalidArgumentException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function reportAndonAlert(Request $request, int $op)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.mes.execute'), 403);

        $request->validate([
            'category' => 'required|string|max:100',
            'severity' => 'nullable|string|in:info,warning,critical',
            'reason' => 'required|string|max:255',
            'remarks' => 'nullable|string|max:1000',
        ]);

        try {
            $this->mesService->reportAndonAlert(
                $op,
                $request->input('category'),
                $request->input('severity', 'warning'),
                $request->input('reason'),
                $request->input('remarks'),
                auth()->id()
            );

            return redirect()->back()->with('success', 'Andon alert reported to supervisors successfully.');
        } catch (InvalidArgumentException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function recordOperationalScrap(Request $request, int $op)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.mes.execute'), 403);

        if (is_array($request->input('scrap_rows')) && count($request->input('scrap_rows')) > 0) {
            $request->validate([
                'source_mode' => 'nullable|string|in:from_consumed,from_pool',
                'scrap_rows' => 'required|array|min:1',
                'scrap_rows.*.product_id' => 'required|integer',
                'scrap_rows.*.quantity' => 'required|numeric|min:0.0001',
                'reason' => 'nullable|string|max:255',
                'batch_id' => 'nullable|integer',
            ]);

            try {
                $tenantId = require_tenant_id();
                $userId = auth()->id();
                $orderOp = ProductionOrderOperation::where('tenant_id', $tenantId)->findOrFail($op);
                $sourceMode = $request->input('source_mode', 'from_consumed') === 'from_pool' ? 'from_pool' : 'from_consumed';
                $batchId = $request->input('batch_id');
                $outputPid = $orderOp->product_id ?? $orderOp->source_product_id ?? $orderOp->order?->product_id;
                $reason = $request->input('reason') ?: 'Process scrap';
                $saveAsOffcut = ($sourceMode === 'from_pool' && $request->boolean('save_as_offcut'));

                $validRows = [];
                $totalsByProduct = [];
                foreach ($request->input('scrap_rows') as $row) {
                    $pid = (int) ($row['product_id'] ?? 0);
                    $qty = (float) ($row['quantity'] ?? 0);
                    if ($pid > 0 && $qty > 0) {
                        $validRows[] = ['product_id' => $pid, 'quantity' => round($qty, 4)];
                        $totalsByProduct[$pid] = ($totalsByProduct[$pid] ?? 0.0) + $qty;
                    }
                }
                if ($validRows === []) {
                    throw new InvalidArgumentException('Add at least one scrap row with quantity > 0.');
                }

                // Pre-check combined totals per product
                $offcutCanonicalQty = 0.0;
                $offcutType = null;
                $splitProdId = $validRows[0]['product_id'];
                if ($saveAsOffcut) {
                    $splitProd = \App\Domains\Inventory\Models\Product::withoutGlobalScopes()->where('tenant_id', $tenantId)->findOrFail($splitProdId);
                    $measService = app(\App\Domains\Inventory\Services\MaterialMeasurementService::class);
                    $offcutType = $request->input('offcut_measurement_type') ?: $measService->inferMeasurementType($splitProd);
                    $offcutCanonicalQty = $measService->calculateCanonicalQuantity($splitProd, $offcutType, [
                        'length' => $request->input('offcut_length'),
                        'width' => $request->input('offcut_width'),
                        'weight' => $request->input('offcut_weight'),
                        'weight_unit' => $request->input('offcut_weight_unit', 'kg'),
                        'pieces' => (int) ($request->input('offcut_pieces') ?: 1),
                    ]);
                }

                foreach ($totalsByProduct as $pid => $sumQty) {
                    $prod = \App\Domains\Inventory\Models\Product::withoutGlobalScopes()->where('tenant_id', $tenantId)->find($pid);
                    if (!$prod) {
                        throw new InvalidArgumentException("Product #{$pid} does not exist.");
                    }
                    $bal = $orderOp->getMaterialBalance($pid);
                    if ($bal['has_reservation'] && $bal['issued_qty'] > 0) {
                        if ($sourceMode === 'from_pool') {
                            $need = $sumQty + (($saveAsOffcut && $pid === $splitProdId) ? $offcutCanonicalQty : 0.0);
                            if ($need > $bal['remaining_qty'] + 0.0001) {
                                throw new InvalidArgumentException("Cannot log " . number_format($need, 4) . " of {$prod->name} from pool: exceeds remaining unused qty of " . number_format($bal['remaining_qty'], 4) . ".");
                            }
                        } else {
                            $fcScrap = (float) ProductionOrderScrap::where('tenant_id', $tenantId)->where('production_order_id', $orderOp->production_order_id)->where('product_id', $pid)->where('source_mode', 'from_consumed')->sum('quantity');
                            $fcRem = (float) \App\Domains\Inventory\Models\InventoryRemnant::where('tenant_id', $tenantId)->where('source_production_order_id', $orderOp->production_order_id)->where('product_id', $pid)->where('source_mode', 'from_consumed')->sum('initial_quantity');
                            $consAvail = max(0.0, round(min($bal['issued_qty'], $bal['consumed_qty']) - $fcScrap - $fcRem, 4));
                            if ($sumQty > $consAvail + 0.0001) {
                                throw new InvalidArgumentException("Cannot log " . number_format($sumQty, 4) . " of {$prod->name}: exceeds consumed available qty of " . number_format($consAvail, 4) . ".");
                            }
                        }
                    }
                }

                $createdRemCode = null;
                DB::transaction(function () use ($tenantId, $orderOp, $validRows, $sourceMode, $batchId, $outputPid, $reason, $userId, $saveAsOffcut, $splitProdId, $offcutType, $request, &$createdRemCode) {
                    $wipSvc = app(\App\Domains\Production\Services\ProductionWipService::class);
                    foreach ($validRows as $row) {
                        $pid = $row['product_id'];
                        $qty = $row['quantity'];
                        $prodName = \App\Domains\Inventory\Models\Product::where('id', $pid)->value('name') ?? ('#' . $pid);
                        $scrapRow = ProductionOrderScrap::create([
                            'tenant_id' => $tenantId,
                            'company_id' => $orderOp->company_id ?? $orderOp->order?->company_id ?? company_id(),
                            'branch_id' => $orderOp->branch_id ?? $orderOp->order?->branch_id ?? branch_id(),
                            'production_order_id' => $orderOp->production_order_id,
                            'production_order_operation_id' => $orderOp->id,
                            'production_batch_id' => $batchId,
                            'inventory_batch_id' => $request->filled('inventory_batch_id') ? (int) $request->input('inventory_batch_id') : null,
                            'serial_number_id' => $request->filled('serial_number_id') ? (int) $request->input('serial_number_id') : null,
                            'remnant_id' => $request->filled('remnant_id') ? (int) $request->input('remnant_id') : null,
                            'product_id' => $pid,
                            'quantity' => $qty,
                            'reason' => $reason,
                            'scrap_type' => 'operational_loss',
                            'source_mode' => $sourceMode,
                            'recorded_by' => $userId,
                            'recorded_at' => now(),
                        ]);
                        // Register pending scrap batch into dedicated Scrap Inventory pool
                        $opOrderNum = $orderOp->order?->order_number ?? ('ORD-' . $orderOp->production_order_id);
                        $opLabel = $orderOp->name ?? ('Op #' . $orderOp->id);
                        $scrapStock = app(\App\Domains\Inventory\Services\ScrapStockService::class)->register((int) $tenantId, [
                            'company_id' => $scrapRow->company_id,
                            'branch_id' => $scrapRow->branch_id,
                            'product_id' => $pid,
                            'origin_type' => \App\Domains\Inventory\Models\ScrapStock::ORIGIN_MES_PROCESS,
                            'origin_id' => $scrapRow->id,
                            'origin_reference' => $opOrderNum . ' · ' . $opLabel . ' (' . $sourceMode . ')',
                            'source_production_order_id' => $orderOp->production_order_id,
                            'quantity' => $qty,
                            'reason' => $reason,
                            'recorded_by' => $userId,
                            'recorded_at' => now(),
                        ]);
                        $scrapJournal = app(\App\Domains\Accounting\Services\ScrapAccountingService::class)->postProductionScrapFromWip($scrapStock);
                        $scrapCostDelta = 0.0;
                        if ($scrapJournal && $scrapStock->cost_classification !== \App\Domains\Inventory\Models\ScrapStock::CLASS_NORMAL) {
                            $scrapCost = round((float) $scrapStock->initial_qty * (float) $scrapStock->unit_cost, 4);
                            if ($scrapCost > 0) {
                                $wipSvc->deductMaterialCost((int) $orderOp->production_order_id, $scrapCost);
                                $scrapCostDelta = -$scrapCost;
                            }
                        }
                        if ($pid === (int) $outputPid) {
                            $orderOp->quantity_scrapped += $qty;
                            $orderOp->save();
                        }
                        $wipSvc->logMaterialTransaction(
                            (int) $orderOp->production_order_id,
                            'material_scrapped',
                            $qty,
                            $scrapCostDelta,
                            $orderOp->id,
                            "Scrap logged ({$sourceMode}): {$qty} of {$prodName} — {$reason}",
                            $userId
                        );
                    }
                    if ($saveAsOffcut && $offcutType) {
                        $whId = \App\Domains\Production\Models\ProductionOrderIssue::where('tenant_id', $tenantId)
                            ->where('production_order_id', $orderOp->production_order_id)
                            ->where('product_id', $splitProdId)
                            ->whereNotNull('warehouse_id')->latest('id')->value('warehouse_id')
                            ?: \App\Domains\Inventory\Models\Warehouse::where('tenant_id', $tenantId)->where('is_default', true)->value('id');
                        $rem = app(\App\Domains\Inventory\Services\RemnantInventoryService::class)->registerRemnant($tenantId, [
                            'product_id' => $splitProdId,
                            'measurement_type' => $offcutType,
                            'source_mode' => 'from_pool',
                            'skip_balance_check' => true,
                            'length' => $request->filled('offcut_length') ? (float) $request->input('offcut_length') : null,
                            'width' => $request->filled('offcut_width') ? (float) $request->input('offcut_width') : null,
                            'weight' => $request->filled('offcut_weight') ? (float) $request->input('offcut_weight') : null,
                            'weight_unit' => $request->input('offcut_weight_unit', 'kg'),
                            'pieces' => (int) ($request->input('offcut_pieces') ?: 1),
                            'warehouse_id' => $whId,
                            'warehouse_location' => $request->input('offcut_warehouse_location'),
                            'parent_batch_id' => $batchId,
                            'source_production_order_id' => $orderOp->production_order_id,
                            'source_production_order_operation_id' => $orderOp->id,
                            'notes' => "Miscut split saved alongside scrap on {$orderOp->operation_number}",
                        ], $userId);
                        $createdRemCode = $rem->remnant_code;
                    }
                });

                if ($sourceMode === 'from_pool') {
                    app(\App\Domains\Production\Services\ProductionReadinessRefresher::class)->forOrder((int) $orderOp->production_order_id);
                }

                $cnt = count($validRows);
                $splitMsg = $createdRemCode ? " Reusable offcut [{$createdRemCode}] saved." : '';
                return redirect()->back()->with('success', "Recorded {$cnt} scrap row(s) successfully.{$splitMsg}");
            } catch (\Throwable $e) {
                return redirect()->back()->with('error', $e->getMessage());
            }
        }

        $request->validate([
            'quantity' => 'nullable|numeric|min:0.0001',
            'reason' => 'nullable|string|max:255', // QU-01: the MES box sends none — "Process scrap (within BOM %)"
            'product_id' => 'nullable|integer',
            'batch_id' => 'nullable|integer',
            'measurement_type' => 'nullable|string|in:linear,sheet,weight,count,direct',
            'length' => 'nullable|numeric|min:0.01',
            'width' => 'nullable|numeric|min:0.01',
            'thickness' => 'nullable|numeric|min:0.01',
            'pieces' => 'nullable|integer|min:1',
            'weight' => 'nullable|numeric|min:0.01',
            'weight_unit' => 'nullable|string|in:kg,g',
            'scrap_type' => 'nullable|string|max:40',
            'scrap_warehouse_id' => 'nullable|integer',
            'storage_location' => 'nullable|string|max:100',
            'remarks' => 'nullable|string|max:500',
        ]);

        try {
            $tenantId = require_tenant_id();
            $userId = auth()->id();
            $orderOp = ProductionOrderOperation::where('tenant_id', $tenantId)->findOrFail($op);
            $reason = $request->input('reason') ?: 'Process scrap (within BOM %)';
            $batchId = $request->input('batch_id');
            $outputPid = $orderOp->product_id ?? $orderOp->source_product_id ?? $orderOp->order?->product_id;
            $productId = $request->input('product_id') ?? $outputPid;
            $isOutputProduct = ((int) $productId === (int) $outputPid);

            $measurementType = $request->input('measurement_type');
            if ($measurementType === 'direct') {
                $measurementType = null;
            }

            $product = \App\Domains\Inventory\Models\Product::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->find($productId);

            if (!$product) {
                throw new InvalidArgumentException("Product does not belong to this tenant or does not exist.");
            }

            $scrapWarehouseId = $request->input('scrap_warehouse_id');
            if ($scrapWarehouseId) {
                $wh = \App\Domains\Inventory\Models\Warehouse::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->find($scrapWarehouseId);
                if (!$wh) {
                    throw new InvalidArgumentException("Warehouse does not belong to this tenant or does not exist.");
                }
            }

            if ($measurementType) {
                $measService = app(\App\Domains\Inventory\Services\MaterialMeasurementService::class);
                $qty = $measService->calculateCanonicalQuantity($product, $measurementType, $request->all());
            } else {
                $qty = (float) $request->input('quantity', 0);
            }

            if ($qty <= 0) {
                throw new InvalidArgumentException('Scrap quantity or measurement must be greater than zero.');
            }

            // Actual process scrap may be logged even when BOM scrap % is 0% (BOM % is an estimate, not a hard block).
            // For rework operations, check the parent routing operation's BOM estimate; scrap itself still logs against $orderOp->id.
            $opMaterials = app(\App\Domains\Production\Services\OperationMaterialService::class);
            $sourceOp = ($orderOp->isRework() && !$orderOp->routing_operation_id && $orderOp->reworkOrder?->operation)
                ? $orderOp->reworkOrder->operation
                : $orderOp;
            $allowance = $opMaterials->scrapAllowance($sourceOp)[(int) $productId] ?? null;
            if (!$request->filled('reason')) {
                $reason = $allowance !== null ? 'Process scrap (BOM est. ' . rtrim(rtrim(number_format($allowance['scrap_pct'], 4, '.', ''), '0'), '.') . '%)' : 'Process scrap';
            }

            $scrapType = $request->input('scrap_type', 'operational_loss');
            $sourceMode = $request->input('source_mode', 'from_consumed') === 'from_pool' ? 'from_pool' : 'from_consumed';
            $saveAsOffcut = ($sourceMode === 'from_pool' && $request->boolean('save_as_offcut'));
            $storageLocation = $request->input('storage_location');
            $remarks = $request->input('remarks');

            // Remaining Quantity Protection: only when taken from the unused pool / needs replacement
            $balance = $orderOp->getMaterialBalance((int) $productId);
            $offcutCanonicalQty = 0.0;
            $offcutType = null;
            if ($saveAsOffcut) {
                $measService = app(\App\Domains\Inventory\Services\MaterialMeasurementService::class);
                $offcutType = $request->input('offcut_measurement_type') ?: $measService->inferMeasurementType($product);
                $offcutCanonicalQty = $measService->calculateCanonicalQuantity($product, $offcutType, [
                    'length' => $request->input('offcut_length'),
                    'width' => $request->input('offcut_width'),
                    'weight' => $request->input('offcut_weight'),
                    'weight_unit' => $request->input('offcut_weight_unit', 'kg'),
                    'pieces' => (int) ($request->input('offcut_pieces') ?: 1),
                ]);
            }
            if ($balance['has_reservation'] && $balance['issued_qty'] > 0) {
                if ($sourceMode === 'from_pool') {
                    $totalPoolTaken = $qty + $offcutCanonicalQty;
                    if ($totalPoolTaken > ($balance['remaining_qty'] + 0.0001)) {
                        throw new InvalidArgumentException(
                            'Cannot log ' . number_format($totalPoolTaken, 4) . ' from pool: exceeds remaining unused issued quantity of ' . number_format($balance['remaining_qty'], 4) . '.'
                        );
                    }
                } else {
                    $alreadyFromConsumedScrap = (float) ProductionOrderScrap::where('tenant_id', $tenantId)
                        ->where('production_order_id', $orderOp->production_order_id)
                        ->where('product_id', (int) $productId)
                        ->where('source_mode', 'from_consumed')
                        ->sum('quantity');
                    $alreadyFromConsumedRemnant = (float) \App\Domains\Inventory\Models\InventoryRemnant::where('tenant_id', $tenantId)
                        ->where('source_production_order_id', $orderOp->production_order_id)
                        ->where('product_id', (int) $productId)
                        ->where('source_mode', 'from_consumed')
                        ->sum('initial_quantity');
                    $consumedAvail = max(0.0, round(min($balance['issued_qty'], $balance['consumed_qty']) - $alreadyFromConsumedScrap - $alreadyFromConsumedRemnant, 4));
                    if ($qty > ($consumedAvail + 0.0001)) {
                        throw new InvalidArgumentException(
                            'Cannot log scrap of ' . number_format($qty, 4) . ': exceeds available consumed quantity of ' . number_format($consumedAvail, 4) . ' (issued ' . number_format($balance['issued_qty'], 4) . ').'
                        );
                    }
                }
            }

            $createdRemnantCode = null;
            DB::transaction(function () use ($tenantId, $orderOp, $qty, $reason, $batchId, $productId, $product, $userId, $isOutputProduct, $scrapType, $sourceMode, $scrapWarehouseId, $storageLocation, $measurementType, $request, $saveAsOffcut, $offcutType, &$createdRemnantCode) {
                $scrapRow = ProductionOrderScrap::create([
                    'tenant_id' => $tenantId,
                    'company_id' => $orderOp->company_id ?? $orderOp->order?->company_id ?? company_id(),
                    'branch_id' => $orderOp->branch_id ?? $orderOp->order?->branch_id ?? branch_id(),
                    'production_order_id' => $orderOp->production_order_id,
                    'production_order_operation_id' => $orderOp->id,
                    'production_batch_id' => $request->filled('production_batch_id') ? (int) $request->input('production_batch_id') : $batchId,
                    'inventory_batch_id' => $request->filled('inventory_batch_id') ? (int) $request->input('inventory_batch_id') : null,
                    'serial_number_id' => $request->filled('serial_number_id') ? (int) $request->input('serial_number_id') : null,
                    'remnant_id' => $request->filled('remnant_id') ? (int) $request->input('remnant_id') : null,
                    'production_serial_number_id' => $request->filled('production_serial_number_id') ? (int) $request->input('production_serial_number_id') : null,
                    'product_id' => $productId,
                    'quantity' => $qty,
                    'reason' => $reason,
                    'scrap_type' => $scrapType,
                    'source_mode' => $sourceMode,
                    'measurement_type' => $measurementType,
                    'length' => $request->filled('length') ? (float) $request->input('length') : null,
                    'width' => $request->filled('width') ? (float) $request->input('width') : null,
                    'thickness' => $request->filled('thickness') ? (float) $request->input('thickness') : null,
                    'pieces' => $request->filled('pieces') ? (int) $request->input('pieces') : ($measurementType === 'count' ? (int) $qty : 1),
                    'weight' => $request->filled('weight') ? (float) $request->input('weight') : null,
                    'weight_unit' => $request->input('weight_unit'),
                    'scrap_warehouse_id' => $scrapWarehouseId,
                    'storage_location' => $storageLocation,
                    'recorded_by' => $userId,
                    'recorded_at' => now(),
                ]);

                // Bonus Bug #1 fix: single-row path also registers scrap_stocks & posts WIP -> Scrap Inventory GL
                $opOrderNum = $orderOp->order?->order_number ?? ('ORD-' . $orderOp->production_order_id);
                $opLabel = $orderOp->name ?? ('Op #' . $orderOp->id);
                $scrapStock = app(\App\Domains\Inventory\Services\ScrapStockService::class)->register((int) $tenantId, [
                    'company_id' => $scrapRow->company_id,
                    'branch_id' => $scrapRow->branch_id,
                    'product_id' => (int) $productId,
                    'origin_type' => \App\Domains\Inventory\Models\ScrapStock::ORIGIN_MES_PROCESS,
                    'origin_id' => $scrapRow->id,
                    'origin_reference' => $opOrderNum . ' · ' . $opLabel . ' (' . $sourceMode . ')',
                    'source_production_order_id' => $orderOp->production_order_id,
                    'quantity' => $qty,
                    'reason' => $reason,
                    'recorded_by' => $userId,
                    'recorded_at' => now(),
                ]);
                $scrapJournal = app(\App\Domains\Accounting\Services\ScrapAccountingService::class)->postProductionScrapFromWip($scrapStock);
                $wipSvc = app(\App\Domains\Production\Services\ProductionWipService::class);
                $scrapCostDelta = 0.0;
                if ($scrapJournal && $scrapStock->cost_classification !== \App\Domains\Inventory\Models\ScrapStock::CLASS_NORMAL) {
                    $scrapCost = round((float) $scrapStock->initial_qty * (float) $scrapStock->unit_cost, 4);
                    if ($scrapCost > 0) {
                        $wipSvc->deductMaterialCost((int) $orderOp->production_order_id, $scrapCost);
                        $scrapCostDelta = -$scrapCost;
                    }
                }

                // ONLY increment operation output scrap when the scrapped item is the output component/product itself!
                if ($isOutputProduct) {
                    $orderOp->quantity_scrapped += $qty;
                    $orderOp->save();
                }

                $wipSvc->logMaterialTransaction(
                    (int) $orderOp->production_order_id,
                    'material_scrapped',
                    $qty,
                    $scrapCostDelta,
                    $orderOp->id,
                    "Scrap logged ({$sourceMode}): {$qty} of {$product->name} — {$reason}",
                    $userId
                );

                // Optional atomic miscut split: save the reusable portion as a remnant from the same pool
                if ($saveAsOffcut && $offcutType) {
                    $remnantWarehouseId = $scrapWarehouseId
                        ?: \App\Domains\Production\Models\ProductionOrderIssue::where('tenant_id', $tenantId)
                            ->where('production_order_id', $orderOp->production_order_id)
                            ->where('product_id', (int) $productId)
                            ->whereNotNull('warehouse_id')
                            ->latest('id')
                            ->value('warehouse_id')
                        ?: \App\Domains\Inventory\Models\Warehouse::where('tenant_id', $tenantId)->where('is_default', true)->value('id');

                    $rem = app(\App\Domains\Inventory\Services\RemnantInventoryService::class)->registerRemnant($tenantId, [
                        'product_id' => (int) $productId,
                        'measurement_type' => $offcutType,
                        'source_mode' => 'from_pool',
                        'skip_balance_check' => true, // already validated combined scrap + offcut above
                        'length' => $request->filled('offcut_length') ? (float) $request->input('offcut_length') : null,
                        'width' => $request->filled('offcut_width') ? (float) $request->input('offcut_width') : null,
                        'weight' => $request->filled('offcut_weight') ? (float) $request->input('offcut_weight') : null,
                        'weight_unit' => $request->input('offcut_weight_unit', 'kg'),
                        'pieces' => (int) ($request->input('offcut_pieces') ?: 1),
                        'warehouse_id' => $remnantWarehouseId,
                        'warehouse_location' => $request->input('offcut_warehouse_location'),
                        'parent_batch_id' => $batchId,
                        'source_production_order_id' => $orderOp->production_order_id,
                        'source_production_order_operation_id' => $orderOp->id,
                        'notes' => "Miscut split saved alongside scrap on {$orderOp->operation_number}",
                    ], $userId);
                    $createdRemnantCode = $rem->remnant_code;
                }
            });

            if ($sourceMode === 'from_pool') {
                app(\App\Domains\Production\Services\ProductionReadinessRefresher::class)->forOrder((int) $orderOp->production_order_id);
            }

            $uomCode = $product?->uom?->code ?? 'units';
            $dimInfo = '';
            if ($measurementType === 'linear' && $request->filled('length')) {
                $dimInfo = " ({$request->input('length')} mm)";
            } elseif ($measurementType === 'sheet' && $request->filled('length') && $request->filled('width')) {
                $dimInfo = " ({$request->input('length')}×{$request->input('width')} mm)";
            }
            $splitMsg = $createdRemnantCode ? " Reusable offcut [{$createdRemnantCode}] saved." : '';

            return redirect()->back()->with('success', "Operational scrap of {$qty} {$uomCode}{$dimInfo} recorded successfully.{$splitMsg}");
        } catch (InvalidArgumentException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    /**
     * Save an offcut / reusable remnant from the MES shopfloor.
     */
    public function recordExtraMaterial(Request $request, int $op)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.mes.execute'), 403);

        $data = $request->validate([
            'product_id' => 'required|integer|exists:products,id',
            'quantity' => 'required|numeric|min:0.0001',
            'reason' => 'required|string|max:500',
            'production_batch_id' => 'nullable|integer',
            'inventory_batch_id' => 'nullable|integer',
            'serial_number_id' => 'nullable|integer',
            'remnant_id' => 'nullable|integer',
            'extra_serial_scope' => 'nullable|string|in:all,specific',
            'production_serial_number_ids' => 'nullable|array',
            'production_serial_number_ids.*' => 'integer',
        ]);

        try {
            $tenantId = require_tenant_id();
            $orderOp = ProductionOrderOperation::where('tenant_id', $tenantId)->findOrFail($op);

            if ($orderOp->isRework() && $orderOp->reworkOrder) {
                app(\App\Domains\Production\Services\ReworkService::class)->recordMaterialConsumption(
                    $orderOp->reworkOrder,
                    $orderOp,
                    (int) $data['product_id'],
                    (float) $data['quantity'],
                    $data['reason'],
                    auth()->id()
                );
            } else {
                $balance = $orderOp->getMaterialBalance((int) $data['product_id']);
                if (!$balance['has_reservation'] || $balance['issued_qty'] <= 0) {
                    throw new InvalidArgumentException('This material has not been issued to this order.');
                }
                if ((float) $data['quantity'] > $balance['remaining_qty'] + 0.0001) {
                    throw new InvalidArgumentException(
                        'Cannot log ' . rtrim(rtrim(number_format((float) $data['quantity'], 4, '.', ''), '0'), '.')
                        . ': exceeds remaining unused issued quantity of ' . rtrim(rtrim(number_format($balance['remaining_qty'], 4, '.', ''), '0'), '.') . '.'
                    );
                }

                $prodBatchId = !empty($data['production_batch_id']) ? (int) $data['production_batch_id'] : null;
                $invBatchId = !empty($data['inventory_batch_id']) ? (int) $data['inventory_batch_id'] : null;
                $snId = !empty($data['serial_number_id']) ? (int) $data['serial_number_id'] : null;
                $remId = !empty($data['remnant_id']) ? (int) $data['remnant_id'] : null;
                $totalExtraQty = round((float) $data['quantity'], 4);
                $scope = $data['extra_serial_scope'] ?? 'all';
                $targetProdSnIds = array_values(array_filter(array_map('intval', (array) ($data['production_serial_number_ids'] ?? []))));

                if ($scope === 'specific' && !empty($targetProdSnIds)) {
                    $perSnQty = round($totalExtraQty / count($targetProdSnIds), 4);
                    foreach ($targetProdSnIds as $prodSnId) {
                        \App\Domains\Production\Models\ProductionOrderMaterialExtra::create([
                            'tenant_id' => $tenantId,
                            'production_order_id' => $orderOp->production_order_id,
                            'production_order_operation_id' => $orderOp->id,
                            'production_batch_id' => $prodBatchId,
                            'inventory_batch_id' => $invBatchId,
                            'serial_number_id' => $snId,
                            'remnant_id' => $remId,
                            'production_serial_number_id' => $prodSnId,
                            'product_id' => (int) $data['product_id'],
                            'quantity' => $perSnQty,
                            'reason' => trim($data['reason']),
                            'recorded_by' => auth()->id(),
                            'recorded_at' => now(),
                        ]);
                    }
                } else {
                    \App\Domains\Production\Models\ProductionOrderMaterialExtra::create([
                        'tenant_id' => $tenantId,
                        'production_order_id' => $orderOp->production_order_id,
                        'production_order_operation_id' => $orderOp->id,
                        'production_batch_id' => $prodBatchId,
                        'inventory_batch_id' => $invBatchId,
                        'serial_number_id' => $snId,
                        'remnant_id' => $remId,
                        'product_id' => (int) $data['product_id'],
                        'quantity' => $totalExtraQty,
                        'reason' => trim($data['reason']),
                        'recorded_by' => auth()->id(),
                        'recorded_at' => now(),
                    ]);
                }

                app(\App\Domains\Production\Services\ProductionWipService::class)->logMaterialTransaction(
                    (int) $orderOp->production_order_id,
                    'material_extra_consumed',
                    (float) $data['quantity'],
                    0.0,
                    $orderOp->id,
                    "Extra material used on {$orderOp->operation_number}: {$data['reason']}",
                    auth()->id()
                );
            }

            $productName = \App\Domains\Inventory\Models\Product::where('id', (int) $data['product_id'])->value('name') ?? ('#' . $data['product_id']);
            app(\App\Domains\Production\Services\ProductionEventService::class)->writeEvent($tenantId, [
                'production_order_id' => $orderOp->production_order_id,
                'production_order_operation_id' => $orderOp->id,
                'operator_id' => auth()->id(),
                'event_type' => 'Extra Material Consumed',
                'title' => 'Extra Raw Material Used',
                'description' => "Logged {$data['quantity']} extra unit(s) of {$productName} on {$orderOp->operation_number}: {$data['reason']}",
                'severity' => 'warning',
                'event_source' => 'MesController',
                'triggered_by' => auth()->id(),
            ]);

            app(\App\Domains\Production\Services\ProductionReadinessRefresher::class)->forOrder((int) $orderOp->production_order_id);

            return redirect()->back()->with('success', "Logged {$data['quantity']} extra unit(s) consumed for {$productName}.");
        } catch (\Exception $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function saveRemnant(Request $request, int $op)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.mes.execute'), 403);

        if (is_array($request->input('offcut_rows')) && count($request->input('offcut_rows')) > 0) {
            $request->validate([
                'source_mode' => 'nullable|string|in:from_consumed,from_pool',
                'offcut_rows' => 'required|array|min:1',
                'offcut_rows.*.product_id' => 'required|integer',
                'offcut_rows.*.measurement_type' => 'nullable|string|in:linear,sheet,weight,count',
                'offcut_rows.*.length' => 'nullable|numeric|min:0.01',
                'offcut_rows.*.width' => 'nullable|numeric|min:0.01',
                'offcut_rows.*.weight' => 'nullable|numeric|min:0.01',
                'offcut_rows.*.weight_unit' => 'nullable|string|in:kg,g',
                'offcut_rows.*.pieces' => 'nullable|integer|min:1',
                'warehouse_location' => 'nullable|string|max:100',
                'notes' => 'nullable|string|max:500',
            ]);

            try {
                $tenantId = require_tenant_id();
                $userId = auth()->id();
                $orderOp = ProductionOrderOperation::where('tenant_id', $tenantId)->findOrFail($op);
                $sourceMode = $request->input('source_mode', 'from_consumed') === 'from_pool' ? 'from_pool' : 'from_consumed';
                $remnantService = app(\App\Domains\Inventory\Services\RemnantInventoryService::class);
                $codes = [];

                DB::transaction(function () use ($request, $tenantId, $userId, $orderOp, $sourceMode, $remnantService, &$codes) {
                    foreach ($request->input('offcut_rows') as $row) {
                        $pid = (int) ($row['product_id'] ?? 0);
                        if (!$pid) {
                            continue;
                        }
                        $whId = \App\Domains\Production\Models\ProductionOrderIssue::where('tenant_id', $tenantId)
                            ->where('production_order_id', $orderOp->production_order_id)
                            ->where('product_id', $pid)
                            ->whereNotNull('warehouse_id')->latest('id')->value('warehouse_id')
                            ?: \App\Domains\Inventory\Models\Warehouse::where('tenant_id', $tenantId)->where('is_default', true)->value('id');

                        $rem = $remnantService->registerRemnant($tenantId, [
                            'product_id' => $pid,
                            'measurement_type' => $row['measurement_type'] ?? 'linear',
                            'source_mode' => $sourceMode,
                            'length' => !empty($row['length']) ? (float) $row['length'] : null,
                            'width' => !empty($row['width']) ? (float) $row['width'] : null,
                            'weight' => !empty($row['weight']) ? (float) $row['weight'] : null,
                            'weight_unit' => $row['weight_unit'] ?? 'kg',
                            'pieces' => (int) ($row['pieces'] ?? 1),
                            'warehouse_id' => $whId,
                            'warehouse_location' => $request->input('warehouse_location'),
                            'parent_batch_id' => $request->filled('inventory_batch_id') ? (int) $request->input('inventory_batch_id') : null,
                            'source_serial_number_id' => $request->filled('serial_number_id') ? (int) $request->input('serial_number_id') : null,
                            'source_production_order_id' => $orderOp->production_order_id,
                            'source_production_order_operation_id' => $orderOp->id,
                            'notes' => $request->input('notes'),
                        ], $userId);
                        $codes[] = $rem->remnant_code;
                    }
                });

                if ($codes === []) {
                    throw new InvalidArgumentException('Add at least one offcut row.');
                }

                return redirect()->back()->with('success', 'Saved ' . count($codes) . ' reusable offcut(s): ' . implode(', ', $codes) . '.');
            } catch (\Throwable $e) {
                return redirect()->back()->with('error', $e->getMessage());
            }
        }

        $request->validate([
            'product_id' => 'required|integer',
            'measurement_type' => 'required|string|in:linear,sheet,weight,count',
            'length' => 'nullable|numeric|min:0.01',
            'width' => 'nullable|numeric|min:0.01',
            'thickness' => 'nullable|numeric|min:0.01',
            'weight' => 'nullable|numeric|min:0.01',
            'weight_unit' => 'nullable|string|in:kg,g',
            'pieces' => 'nullable|integer|min:1',
            'warehouse_id' => 'nullable|integer',
            'warehouse_location' => 'nullable|string|max:100',
            'batch_id' => 'nullable|integer',
            'notes' => 'nullable|string|max:500',
        ]);

        try {
            $tenantId = require_tenant_id();
            $userId = auth()->id();
            $orderOp = ProductionOrderOperation::where('tenant_id', $tenantId)->findOrFail($op);

            // QU-01: the off-cut goes back to the warehouse the material was issued from (else the default warehouse)
            $remnantWarehouseId = $request->input('warehouse_id')
                ?: \App\Domains\Production\Models\ProductionOrderIssue::where('tenant_id', $tenantId)
                    ->where('production_order_id', $orderOp->production_order_id)
                    ->where('product_id', (int) $request->input('product_id'))
                    ->whereNotNull('warehouse_id')
                    ->latest('id')
                    ->value('warehouse_id')
                ?: \App\Domains\Inventory\Models\Warehouse::where('tenant_id', $tenantId)->where('is_default', true)->value('id');

            $remnantService = app(\App\Domains\Inventory\Services\RemnantInventoryService::class);
            $remnant = $remnantService->registerRemnant($tenantId, [
                'product_id' => (int) $request->input('product_id'),
                'measurement_type' => $request->input('measurement_type'),
                'source_mode' => $request->input('source_mode', 'from_consumed'),
                'length' => $request->filled('length') ? (float) $request->input('length') : null,
                'width' => $request->filled('width') ? (float) $request->input('width') : null,
                'thickness' => $request->filled('thickness') ? (float) $request->input('thickness') : null,
                'weight' => $request->filled('weight') ? (float) $request->input('weight') : null,
                'weight_unit' => $request->input('weight_unit'),
                'pieces' => (int) ($request->input('pieces') ?? 1),
                'warehouse_id' => $remnantWarehouseId,
                'warehouse_location' => $request->input('warehouse_location'),
                // Bonus Bug #2 fix: use explicit inventory_batch_id (not production_batch_id) for parent_batch_id
                'parent_batch_id' => $request->filled('inventory_batch_id') ? (int) $request->input('inventory_batch_id') : null,
                'source_serial_number_id' => $request->filled('serial_number_id') ? (int) $request->input('serial_number_id') : null,
                'source_production_order_id' => $orderOp->production_order_id,
                'source_production_order_operation_id' => $orderOp->id,
                'notes' => $request->input('notes'),
            ], $userId);

            return redirect()->back()->with('success', "Reusable remnant saved successfully: [{$remnant->remnant_code}].");
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    /**
     * Return unused intact raw material back to warehouse from MES.
     */
    public function returnUnusedMaterial(Request $request, int $op)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.mes.execute'), 403);

        $request->validate([
            'reservation_id' => 'required|integer',
            'quantity' => 'required|numeric|min:0.01',
            'warehouse_id' => 'nullable|integer',
            'remarks' => 'nullable|string|max:255',
        ]);

        try {
            $tenantId = require_tenant_id();
            $userId = auth()->id();
            $orderOp = ProductionOrderOperation::where('tenant_id', $tenantId)->findOrFail($op);

            $reservation = ProductionOrderReservation::where('tenant_id', $tenantId)
                ->where('production_order_id', $orderOp->production_order_id)
                ->findOrFail($request->input('reservation_id'));

            $returnQty = (float) $request->input('quantity');
            $balance = $orderOp->getMaterialBalance((int) $reservation->product_id);
            if ($balance['has_reservation'] && $balance['issued_qty'] > 0) {
                if ($returnQty > ($balance['remaining_qty'] + 0.0001)) {
                    throw new InvalidArgumentException(
                        "Cannot return " . number_format($returnQty, 4) . ": Exceeds remaining unconsumed material quantity of " . number_format($balance['remaining_qty'], 4) . "."
                    );
                }
            }

            $retSerials = $request->filled('serial_numbers')
                ? (is_array($request->input('serial_numbers')) ? $request->input('serial_numbers') : array_values(array_filter(array_map('trim', preg_split('/[\r\n,;]+/', (string) $request->input('serial_numbers'))))))
                : [];
            $materialService = app(\App\Domains\Production\Services\ProductionMaterialService::class);
            $materialService->returnMaterial(
                $reservation->id,
                $returnQty,
                $request->input('remarks'),
                $userId,
                $request->filled('warehouse_id') ? (int) $request->input('warehouse_id') : null,
                $request->filled('inventory_batch_id') ? (int) $request->input('inventory_batch_id') : null,
                $retSerials,
                $request->filled('remnant_id') ? (int) $request->input('remnant_id') : null
            );

            return redirect()->back()->with('success', "Unused material returned to store successfully.");
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    /**
     * Touch-Friendly Operator Dashboard.
     */
    public function operatorDashboard(Request $request)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.mes.execute'), 403);
        $tenantId = require_tenant_id();
        $userId = auth()->id();

        // Auto-reconcile operation readiness for active orders
        $poService = app(\App\Domains\Production\Services\ProductionOrderService::class);
        $activeOrderIds = ProductionScheduleOperation::where('tenant_id', $tenantId)
            ->whereHas('schedule', fn($q) => $q->whereIn('status', [ProductionSchedule::STATUS_RELEASED, ProductionSchedule::STATUS_IN_PROGRESS]))
            ->pluck('production_order_id')
            ->unique();
        foreach ($activeOrderIds as $orderId) {
            if ($orderId) {
                $poService->reconcileOperationReadiness($orderId);
            }
        }

        $isSuperAdmin = auth()->user()->hasRole('super_admin');

        // My operator assignments (super-admin sees all assignments in the tenant)
        $myAssignments = ProductionOperatorAssignment::with(['operation.order.product', 'operation.workCenter'])
            ->where('tenant_id', $tenantId)
            ->when(!$isSuperAdmin, fn ($q) => $q->where('user_id', $userId))
            ->orderBy('id', 'desc')
            ->get();

        // Running operations
        $running = ProductionScheduleOperation::with(['schedule.order.product', 'workCenter', 'machine'])
            ->whereHas('schedule', fn($q) => $q->whereIn('status', [ProductionSchedule::STATUS_RELEASED, ProductionSchedule::STATUS_IN_PROGRESS]))
            ->where('status', ProductionScheduleOperation::STATUS_RUNNING)
            ->get();

        // Ready queue
        $ready = ProductionScheduleOperation::with(['schedule.order.product', 'workCenter', 'machine'])
            ->whereHas('schedule', fn($q) => $q->whereIn('status', [ProductionSchedule::STATUS_RELEASED, ProductionSchedule::STATUS_IN_PROGRESS]))
            ->where('status', ProductionScheduleOperation::STATUS_READY)
            ->get();

        // Paused
        $paused = ProductionScheduleOperation::with(['schedule.order.product', 'workCenter', 'machine'])
            ->whereHas('schedule', fn($q) => $q->whereIn('status', [ProductionSchedule::STATUS_RELEASED, ProductionSchedule::STATUS_IN_PROGRESS]))
            ->where('status', ProductionScheduleOperation::STATUS_PAUSED)
            ->get();

        // In Progress (paused, awaiting QC, subcontract QC pending, vendor dispatched)
        $inProgress = ProductionScheduleOperation::with(['schedule.order.product', 'orderOperation', 'workCenter', 'machine'])
            ->whereHas('schedule', fn($q) => $q->whereIn('status', [ProductionSchedule::STATUS_RELEASED, ProductionSchedule::STATUS_IN_PROGRESS]))
            ->whereIn('status', [
                ProductionScheduleOperation::STATUS_PAUSED,
                ProductionScheduleOperation::STATUS_QC_PENDING,
                ProductionOrderOperation::STATUS_SUBCONTRACT_QC_PENDING,
                ProductionOrderOperation::STATUS_VENDOR_DISPATCHED,
            ])
            ->get();

        // Done today
        $completedToday = ProductionScheduleOperation::where('status', ProductionScheduleOperation::STATUS_COMPLETED)
            ->whereDate('actual_finish', today())
            ->count();

        return view('modules.production.mes.operator.dashboard', compact(
            'myAssignments',
            'running',
            'ready',
            'paused',
            'inProgress',
            'completedToday'
        ));
    }

    /**
     * My Assigned Operations list view.
     */
    public function myOperations(Request $request)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.mes.execute'), 403);
        $tenantId = require_tenant_id();
        $userId = auth()->id();

        $isSuperAdmin = auth()->user()->hasRole('super_admin');

        $query = ProductionOperatorAssignment::with([
            'operation.order.product',
            'operation.workCenter',
            'operation.machine',
            'operation.manualProduction',
        ])
            ->where('tenant_id', $tenantId)
            ->when(!$isSuperAdmin, fn ($q) => $q->where('user_id', $userId));

        // Filter by Assignment Status
        if ($request->filled('assignment_status')) {
            $query->where('status', $request->input('assignment_status'));
        }

        // Filter by Operation Status
        if ($request->filled('operation_status')) {
            $query->whereHas('operation', function ($q) use ($request) {
                $q->where('status', $request->input('operation_status'));
            });
        }

        // Filter by Production Order
        if ($request->filled('production_order_id')) {
            $query->whereHas('operation', function ($q) use ($request) {
                $q->where('production_order_id', $request->input('production_order_id'));
            });
        }

        // Search by Operation name, OP code, Order number, Work Center, or Machine
        if ($request->filled('search')) {
            $search = '%' . trim($request->input('search')) . '%';
            $query->where(function ($q) use ($search) {
                $q->whereHas('operation', function ($opQ) use ($search) {
                    $opQ->where('name', 'like', $search)
                        ->orWhere('operation_number', 'like', $search)
                        ->orWhereHas('order', function ($ordQ) use ($search) {
                            $ordQ->where('order_number', 'like', $search)
                                ->orWhereHas('product', function ($prodQ) use ($search) {
                                    $prodQ->where('name', 'like', $search);
                                });
                        })
                        ->orWhereHas('workCenter', function ($wcQ) use ($search) {
                            $wcQ->where('name', 'like', $search);
                        })
                        ->orWhereHas('machine', function ($mQ) use ($search) {
                            $mQ->where('name', 'like', $search);
                        })
                        ->orWhereHas('manualProduction', function ($bQ) use ($search) {
                            $bQ->where('batch_name', 'like', $search);
                        });
                });
            });
        }

        $assignments = $query->get();

        // Group by Production Order, and sort operations within each order by sequence (then operation_number)
        $allGrouped = $assignments
            ->groupBy(function ($assign) {
                return $assign->operation->production_order_id ?? 0;
            })
            ->map(function ($orderAssignments) {
                return $orderAssignments->sortBy(function ($assign) {
                    $seq = $assign->operation->sequence ?? 9999;
                    $opNum = $assign->operation->operation_number ?? 'OP9999';
                    return sprintf('%06d_%s', $seq, $opNum);
                })->values();
            })
            ->sortBy(function ($orderAssignments) {
                $first = $orderAssignments->first();
                return $first->operation->order->order_number ?? 'ZZZZZ';
            });

        $totalTasks = $assignments->count();
        $totalOrders = $allGrouped->count();
        $perPage = 10;
        $currentPage = \Illuminate\Pagination\LengthAwarePaginator::resolveCurrentPage();
        $groupedAssignments = (new \Illuminate\Pagination\LengthAwarePaginator(
            $allGrouped->forPage($currentPage, $perPage),
            $totalOrders,
            $perPage,
            $currentPage,
            ['path' => $request->url(), 'pageName' => 'page']
        ))->withQueryString();

        // Get distinct production orders for operator's assignments to populate filter dropdown
        $userOrderIds = ProductionOperatorAssignment::where('production_operator_assignments.tenant_id', $tenantId)
            ->where('production_operator_assignments.user_id', $userId)
            ->join('production_order_operations', 'production_operator_assignments.production_order_operation_id', '=', 'production_order_operations.id')
            ->pluck('production_order_operations.production_order_id')
            ->filter()
            ->unique();

        $orders = \App\Domains\Production\Models\ProductionOrder::where('tenant_id', $tenantId)
            ->whereIn('id', $userOrderIds)
            ->with('product')
            ->orderBy('order_number')
            ->get();

        return view('modules.production.mes.operator.my-operations', compact('assignments', 'groupedAssignments', 'orders', 'totalTasks', 'totalOrders'));
    }

    /**
     * Touch-Friendly Operation Execution details view.
     */
    public function operationExecution(Request $request, int $opId)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.mes.execute'), 403);
        $tenantId = require_tenant_id();
        $this->resolveTimeLogService()->processExpiredAutoPauses($tenantId);
        $op = ProductionOrderOperation::with(['order.product', 'workCenter', 'machine', 'manualProduction', 'scheduleOperation'])->findOrFail($opId);

        $order = $op->order;
        $batchService = app(\App\Domains\Production\Services\BatchProductionService::class);
        $batchQueue = $batchService->getOperationBatchQueue($op, auth()->id());
        $batches = ProductionBatch::where('tenant_id', $tenantId)
            ->where('production_order_id', $order->id)
            ->whereNotIn('status', [ProductionBatch::STATUS_CANCELLED, ProductionBatch::STATUS_CONSUMED, ProductionBatch::STATUS_SCRAPPED])
            ->where(function ($q) use ($op) {
                $q->where('current_operation_id', $op->id)
                    ->orWhere(function ($q2) use ($op) {
                        $q2->whereNull('current_operation_id')->where('source_operation_id', $op->id);
                    });
            })
            ->with(['serials:id,batch_id,serial_number,quantity,status'])
            ->orderBy('id')
            ->get();

        $serials = ProductionSerialNumber::where('tenant_id', $tenantId)
            ->where('production_order_id', $order->id)
            ->where(function ($q) use ($op) {
                $q->where('current_operation_id', $op->id)->orWhereNull('current_operation_id');
            })
            ->with([
                'batch:id,batch_number,status',
                'batchHistories.fromBatch:id,batch_number',
                'batchHistories.toBatch:id,batch_number',
                'batchHistories.mover:id,name',
            ])
            ->orderBy('id')
            ->get();

        // Determine list of active assignments
        $assignment = ProductionOperatorAssignment::where('tenant_id', $tenantId)
            ->where('production_order_operation_id', $opId)
            ->whereIn('status', ['assigned', 'accepted'])
            ->first();

        // Get list of all operators for quick reassignment list
        $operators = \App\Models\User::where('tenant_id', $tenantId)->get();

        // Try mapping the schedule operation if it exists
        $scheduleOp = ProductionScheduleOperation::where('production_order_operation_id', $opId)->first();

        // QD: the QC checklist lives on the operation inspection page (QC CHECK button)
        $workCenters = \App\Domains\Production\Models\WorkCenter::where('tenant_id', $tenantId)->where(function($q) { $q->where('status', 'active')->orWhereNull('status'); })->get();
        $machines = \App\Domains\Production\Models\Machine::where('tenant_id', $tenantId)->get();
        $warehouses = \App\Domains\Inventory\Models\Warehouse::where('tenant_id', $tenantId)->where('status', 'active')->orderBy('name')->get();
        $pendingQcQty = app(\App\Domains\Production\Services\MesExecutionService::class)->getPendingQcQuantity($opId);

        // Unified production execution progress metrics (identical to Shopfloor dashboard calculations)
        $targetQty = 0.0;
        if ((float) ($op->target_produced_qty ?? 0) > 0) {
            $targetQty = (float) $op->target_produced_qty;
        } elseif ($op->source_product_id && (int) $op->source_product_id !== (int) $order->product_id) {
            $bomItem = \App\Domains\Production\Models\ProductionBomItem::where('tenant_id', $tenantId)
                ->where('bom_id', $order->bom_id)
                ->where('material_id', $op->source_product_id)
                ->first();
            $ratio = ($bomItem && (float) $bomItem->quantity > 0) ? (float) $bomItem->quantity : 1.0;
            $targetQty = (float) $order->quantity_ordered * $ratio;
        } else {
            $targetQty = (float) ($order->quantity_ordered ?? 0.0);
        }

        $doneQty = (float) ($op->quantity_produced ?? 0.0);
        $outputPid = $op->product_id ?? $op->source_product_id ?? $order->product_id;
        $scrapQty = max(
            (float) ($op->quantity_scrapped ?? 0.0),
            (float) \App\Domains\Production\Models\ProductionOrderScrap::where('tenant_id', $tenantId)
                ->where('production_order_id', $op->production_order_id)
                ->where('production_order_operation_id', $op->id)
                ->where(function ($q) use ($outputPid) {
                    $q->where('product_id', $outputPid)
                        ->orWhereNull('product_id');
                })
                ->sum('quantity')
        );
        $rejectedQty = (float) ($op->quantity_rejected ?? 0.0);
        $remainingQty = max(0.0, $targetQty - ($doneQty + $pendingQcQty + $scrapQty + $rejectedQty));
        $progressPercent = $targetQty > 0 ? min(100.0, round(($doneQty / $targetQty) * 100, 1)) : ($op->status === 'completed' ? 100.0 : 0.0);

        // QU-05: this operation's NCRs with units still to decide and its open rework orders (buttons to those pages)
        $ncrActions = app(\App\Domains\Production\Services\NcrDecisionService::class)->forOperations($tenantId, [$op->id]);

        $shiftContext = $scheduleOp ? $this->resolveShiftContextService()->getShiftContext($scheduleOp) : null;
        $timeLogs = ProductionOperationTimeLog::where('tenant_id', $tenantId)
            ->where('production_order_operation_id', $op->id)
            ->where('is_active', true)
            ->with(['shift', 'machine', 'operator', 'creator'])
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->get();
        $revisionHistories = $this->resolveTimeLogService()->getRevisionHistoryMap($timeLogs);
        $canAdjustTime = auth()->user()->hasProductionPermission('production.mes.adjust_time')
            && $order
            && $this->resolveTimeLogService()->canAdjustOrder($order);

        return view('modules.production.mes.operator.operation-execution', compact(
            'ncrActions',
            'op',
            'order',
            'batches',
            'batchQueue',
            'serials',
            'assignment',
            'operators',
            'scheduleOp',
            'workCenters',
            'machines',
            'warehouses',
            'pendingQcQty',
            'targetQty',
            'doneQty',
            'scrapQty',
            'rejectedQty',
            'remainingQty',
            'progressPercent',
            'shiftContext',
            'timeLogs',
            'revisionHistories',
            'canAdjustTime'
        ));
    }

    public function shiftTimersStatus(Request $request)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.mes.execute'), 403);
        $tenantId = require_tenant_id();

        $rawIds = $request->input('schedule_op_ids', []);
        if (is_string($rawIds)) {
            $rawIds = array_filter(explode(',', $rawIds));
        }
        $scheduleOpIds = array_values(array_unique(array_filter(array_map('intval', (array) $rawIds))));

        return response()->json(
            $this->resolveTimeLogService()->getShiftTimersStatus($tenantId, $scheduleOpIds)
        );
    }

    public function snoozeShiftWarning(Request $request, int $op)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.mes.execute'), 403);

        $validated = $request->validate([
            'minutes' => 'nullable|integer|min:1|max:240',
        ]);

        try {
            $tenantId = require_tenant_id();
            $schedOp = ProductionScheduleOperation::where('tenant_id', $tenantId)->findOrFail($op);
            $minutes = (int) ($validated['minutes'] ?? 10);
            $updated = $this->resolveTimeLogService()->snoozeShiftWarning($schedOp, $minutes);

            return $this->timerActionResponse($request, "Shift warning snoozed for {$minutes} minute(s).", [
                'schedule_operation_id' => $updated->id,
                'shift_context'         => $this->resolveShiftContextService()->getShiftContext($updated),
            ]);
        } catch (InvalidArgumentException $e) {
            return $this->timerErrorResponse($request, $e->getMessage());
        }
    }

    public function scheduleAutoPause(Request $request, int $op)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.mes.execute'), 403);

        $validated = $request->validate([
            'auto_pause_at' => 'nullable|date',
            'minutes'       => 'nullable|integer|min:1|max:1440',
        ]);

        try {
            $tenantId = require_tenant_id();
            $schedOp = ProductionScheduleOperation::where('tenant_id', $tenantId)->findOrFail($op);

            if (!empty($validated['auto_pause_at'])) {
                $autoPauseAt = Carbon::parse($validated['auto_pause_at']);
            } elseif (!empty($validated['minutes'])) {
                $autoPauseAt = now()->addMinutes((int) $validated['minutes']);
            } else {
                $ctx = $this->resolveShiftContextService()->getShiftContext($schedOp);
                if (empty($ctx['shift_end_at'])) {
                    throw new InvalidArgumentException('No active shift end time could be resolved; please specify an auto-pause time.');
                }
                $autoPauseAt = Carbon::parse($ctx['shift_end_at']);
            }

            $updated = $this->resolveTimeLogService()->scheduleAutoPause($schedOp, $autoPauseAt);

            return $this->timerActionResponse(
                $request,
                'Auto-pause scheduled for ' . $updated->auto_pause_at->format('Y-m-d H:i:s') . '.',
                [
                    'schedule_operation_id' => $updated->id,
                    'shift_context'         => $this->resolveShiftContextService()->getShiftContext($updated),
                ]
            );
        } catch (InvalidArgumentException $e) {
            return $this->timerErrorResponse($request, $e->getMessage());
        }
    }

    public function cancelAutoPause(Request $request, int $op)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.mes.execute'), 403);

        try {
            $tenantId = require_tenant_id();
            $schedOp = ProductionScheduleOperation::where('tenant_id', $tenantId)->findOrFail($op);
            $updated = $this->resolveTimeLogService()->cancelAutoPause($schedOp);

            return $this->timerActionResponse($request, 'Scheduled auto-pause cancelled.', [
                'schedule_operation_id' => $updated->id,
                'shift_context'         => $this->resolveShiftContextService()->getShiftContext($updated),
            ]);
        } catch (InvalidArgumentException $e) {
            return $this->timerErrorResponse($request, $e->getMessage());
        }
    }

    public function continueOvertime(Request $request, int $op)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.mes.execute'), 403);

        $validated = $request->validate([
            'remarks' => 'nullable|string|max:500',
        ]);

        try {
            $tenantId = require_tenant_id();
            $schedOp = ProductionScheduleOperation::where('tenant_id', $tenantId)->findOrFail($op);
            $updated = $this->resolveTimeLogService()->continueOvertime(
                $schedOp,
                auth()->id(),
                $validated['remarks'] ?? null
            );

            return $this->timerActionResponse($request, 'Operation switched to overtime tracking.', [
                'schedule_operation_id' => $updated->id,
                'shift_context'         => $this->resolveShiftContextService()->getShiftContext($updated),
            ]);
        } catch (InvalidArgumentException $e) {
            return $this->timerErrorResponse($request, $e->getMessage());
        }
    }

    public function addManualTimeGap(Request $request, int $orderOp)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.mes.adjust_time'), 403);

        $validated = $request->validate([
            'pause_at'  => 'required|date',
            'resume_at' => 'required|date|after:pause_at',
            'remarks'   => 'nullable|string|max:1000',
        ]);

        try {
            $tenantId = require_tenant_id();
            $operation = ProductionOrderOperation::where('tenant_id', $tenantId)->findOrFail($orderOp);
            $result = $this->resolveTimeLogService()->addManualTimeGap(
                $operation,
                Carbon::parse($validated['pause_at']),
                Carbon::parse($validated['resume_at']),
                $validated['remarks'] ?? null,
                (int) auth()->id()
            );

            return $this->timerActionResponse($request, 'Manual time gap logged and operation time recalculated.', [
                'order_operation_id' => $operation->id,
                'recalculation'      => $result['recalculation'],
            ]);
        } catch (InvalidArgumentException $e) {
            return $this->timerErrorResponse($request, $e->getMessage());
        }
    }

    public function adjustTimeLogTimestamp(Request $request, int $timeLog)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.mes.adjust_time'), 403);

        $validated = $request->validate([
            'occurred_at'       => 'required|date',
            'quantity_produced' => 'nullable|numeric|min:0',
            'remarks'           => 'nullable|string|max:1000',
        ]);

        $newQty = (array_key_exists('quantity_produced', $validated) && $validated['quantity_produced'] !== null && $validated['quantity_produced'] !== '')
            ? (float) $validated['quantity_produced']
            : null;

        try {
            $tenantId = require_tenant_id();
            $log = ProductionOperationTimeLog::where('tenant_id', $tenantId)->findOrFail($timeLog);
            $result = $this->resolveTimeLogService()->adjustEventTimestamp(
                $log,
                Carbon::parse($validated['occurred_at']),
                $validated['remarks'] ?? null,
                (int) auth()->id(),
                $newQty
            );

            return $this->timerActionResponse($request, 'Time log updated and operation recalculated.', [
                'time_log_id'   => $log->id,
                'recalculation' => $result['recalculation'],
            ]);
        } catch (InvalidArgumentException $e) {
            return $this->timerErrorResponse($request, $e->getMessage());
        }
    }

    public function splitTimeLog(Request $request, int $timeLog)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.mes.adjust_time'), 403);

        $validated = $request->validate([
            'splits'                     => 'required|array|min:2',
            'splits.*.occurred_at'       => 'required|date',
            'splits.*.quantity_produced' => 'required|numeric|min:0',
            'remarks'                    => 'nullable|string|max:1000',
        ]);

        try {
            $tenantId = require_tenant_id();
            $log = ProductionOperationTimeLog::where('tenant_id', $tenantId)->findOrFail($timeLog);
            $result = $this->resolveTimeLogService()->splitOutputLog(
                $log,
                $validated['splits'],
                $validated['remarks'] ?? null,
                (int) auth()->id()
            );

            return $this->timerActionResponse($request, 'Production log split into chronological entries.', [
                'time_log_id'   => $log->id,
                'recalculation' => $result['recalculation'],
            ]);
        } catch (InvalidArgumentException $e) {
            return $this->timerErrorResponse($request, $e->getMessage());
        }
    }

    private function resolveTimeLogService(): OperationTimeLogService
    {
        return $this->timeLogService ?? app(OperationTimeLogService::class);
    }

    private function resolveShiftContextService(): OperationShiftContextService
    {
        return $this->shiftContextService ?? app(OperationShiftContextService::class);
    }

    private function timerActionResponse(Request $request, string $message, array $payload = [])
    {
        if ($request->expectsJson()) {
            return response()->json(array_merge([
                'success' => true,
                'message' => $message,
            ], $payload));
        }

        return redirect()->back()->with('success', $message);
    }

    private function timerErrorResponse(Request $request, string $message)
    {
        if ($request->expectsJson()) {
            return response()->json([
                'success' => false,
                'message' => $message,
            ], 422);
        }

        return redirect()->back()->with('error', $message);
    }
}
