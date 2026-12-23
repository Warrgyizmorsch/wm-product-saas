<?php

namespace App\Domains\Production\Controllers;

use App\Domains\Production\Models\ProductionReworkOrder;
use App\Domains\Production\Requests\CompleteReworkOperationRequest;
use App\Domains\Production\Requests\IssueReworkMaterialRequest;
use App\Domains\Production\Repositories\ProductionQualityRepositoryInterface;
use App\Domains\Production\Services\ProductionMaterialService;
use App\Domains\Production\Services\ReworkService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class ReworkController extends Controller
{
    public function __construct(
        private readonly ReworkService $reworkService,
        private readonly ProductionQualityRepositoryInterface $qualityRepository
    ) {
    }

    public function index(Request $request)
    {
        $this->authorize('view', ProductionReworkOrder::class);

        $filters = $request->only(['search', 'status', 'sort_by', 'sort_order']);
        $reworks = $this->qualityRepository->paginateReworkOrders($filters, 10)->withQueryString();

        return view('modules.production.quality.rework.index', compact('reworks'));
    }

    public function show(int $id)
    {
        $this->authorize('view', ProductionReworkOrder::class);

        $rework = $this->qualityRepository->findReworkOrder($id);
        abort_if(!$rework, 404, 'Rework order not found.');

        $rework->loadMissing([
            'operation.vendor',
            'mesOperation.workCenter',
            'mesOperation.machine',
            'mesOperation.manualProduction',
            'mesOperation.operatorAssignments.user',
            'mesScheduleOperation',
            'operations.workCenter.machines',
            'operations.machine',
            'requisitionSlips.items.product',
            'requisitionSlips.items.uom',
            'issues.product.uom',
            'issues.warehouse',
            'issues.user',
            'materialConsumptions.product.uom',
            'materialConsumptions.recorder',
        ]);

        $tenantId = require_tenant_id();
        $warehouses = \App\Domains\Inventory\Models\Warehouse::where('tenant_id', $tenantId)->where('status', 'active')->get();
        $products = \App\Domains\Inventory\Models\Product::where('tenant_id', $tenantId)->where('status', 'active')->orderBy('name')->get();
        $operatorOptions = $rework->mesOperation
            ? app(\App\Domains\Production\Services\OperatorAssignmentService::class)->getOperatorOptionsForOperation($rework->mesOperation, $tenantId)
            : collect();
        $timeLogService = app(\App\Domains\Production\Services\OperationTimeLogService::class);
        $reworkTimeLogs = $rework->mesOperation
            ? \App\Domains\Production\Models\ProductionOperationTimeLog::where('tenant_id', $tenantId)
                ->where('production_order_operation_id', $rework->mesOperation->id)
                ->where('is_active', true)
                ->with(['orderOperation:id,operation_number,name,actual_start_time,status', 'operator:id,name', 'machine:id,name', 'shift:id,name'])
                ->orderByDesc('occurred_at')
                ->orderByDesc('id')
                ->get()
            : collect();
        $reworkRevisionHistories = $reworkTimeLogs->isNotEmpty()
            ? $timeLogService->getRevisionHistoryMap($reworkTimeLogs)
            : [];
        $canAdjustReworkTime = $rework->mesOperation
            && auth()->user()?->hasProductionPermission('production.mes.adjust_time')
            && $rework->originalOrder
            && $timeLogService->canAdjustOrder($rework->originalOrder);

        $vendorReworkChallans = collect();
        if ($rework->rework_location === ProductionReworkOrder::LOCATION_VENDOR && $rework->production_order_operation_id) {
            $vendorReworkChallans = \App\Domains\Production\Models\DeliveryChallan::where('tenant_id', $tenantId)
                ->where('production_order_operation_id', $rework->production_order_operation_id)
                ->where('type', 'vendor_rework')
                ->with('vendor:id,name,code')
                ->orderByDesc('id')
                ->get();
        }

        $totalOrderWipCost = $rework->original_production_order_id
            ? (float) \App\Domains\Production\Models\ProductionWip::where('tenant_id', $tenantId)
                ->where('production_order_id', $rework->original_production_order_id)
                ->sum('total_value')
            : 0.0;
        $totalOrderReworkCost = $rework->original_production_order_id
            ? (float) ProductionReworkOrder::where('tenant_id', $tenantId)
                ->where('original_production_order_id', $rework->original_production_order_id)
                ->sum('actual_cost')
            : (float) $rework->actual_cost;
        $originalOrderCost = max(0.0, round($totalOrderWipCost - $totalOrderReworkCost, 4));
        $reworkAuditCosts = [
            'original_total' => $originalOrderCost,
            'rework_total' => round($totalOrderReworkCost, 4),
            'combined_total' => round($originalOrderCost + $totalOrderReworkCost, 4),
        ];

        $reworkShiftContext = $rework->mesScheduleOperation
            ? app(\App\Domains\Production\Services\OperationShiftContextService::class)->getShiftContext($rework->mesScheduleOperation)
            : [];

        $orderIssuedMaterials = collect();
        if ($rework->originalOrder) {
            $balanceOp = $rework->mesOperation ?? $rework->operation;
            $orderIssuedMaterials = $rework->originalOrder->reservations()
                ->with(['product.uom', 'uom'])
                ->where('quantity_issued', '>', 0)
                ->get()
                ->map(function ($r) use ($balanceOp) {
                    $bal = $balanceOp ? $balanceOp->getMaterialBalance((int) $r->product_id) : ['remaining_qty' => (float) $r->quantity_issued];
                    return [
                        'product_id' => $r->product_id,
                        'name' => $r->product?->name ?? ('Product #' . $r->product_id),
                        'sku' => $r->product?->sku,
                        'uom' => $r->uom?->code ?? $r->product?->uom?->code ?? '',
                        'issued' => (float) $r->quantity_issued,
                        'remaining' => (float) ($bal['remaining_qty'] ?? 0.0),
                    ];
                })
                ->values();
        }

        return view('modules.production.quality.rework.show', compact('rework', 'warehouses', 'products', 'operatorOptions', 'reworkTimeLogs', 'reworkRevisionHistories', 'canAdjustReworkTime', 'reworkShiftContext', 'vendorReworkChallans', 'reworkAuditCosts', 'orderIssuedMaterials'));
    }

    public function startOp(Request $request, int $id)
    {
        $this->authorize('manage', ProductionReworkOrder::class);
        $tenantId = require_tenant_id();
        $machineId = $request->filled('machine_id') ? (int) $request->input('machine_id') : null;

        try {
            $this->reworkService->startOperation($id, $tenantId, $machineId);
        } catch (\InvalidArgumentException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }

        return redirect()->back()->with('success', 'Rework operation started.');
    }

    public function requestMaterial(Request $request, int $id)
    {
        $this->authorize('manage', ProductionReworkOrder::class);

        $data = $request->validate([
            'product_id' => 'required|integer|exists:products,id',
            'quantity' => 'required|numeric|min:0.0001',
            'rework_operation_id' => 'nullable|integer|exists:production_rework_operations,id',
            'remarks' => 'nullable|string|max:500',
        ]);

        $tenantId = require_tenant_id();

        try {
            $slip = $this->reworkService->requestMaterial(
                reworkId: $id,
                tenantId: $tenantId,
                productId: (int) $data['product_id'],
                quantity: (float) $data['quantity'],
                reworkOpId: !empty($data['rework_operation_id']) ? (int) $data['rework_operation_id'] : null,
                reason: $data['remarks'] ?? null,
                userId: auth()->id()
            );
        } catch (\InvalidArgumentException $e) {
            return redirect()->back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->back()->with('success', "Material request submitted to store on Requisition Slip #{$slip->requisition_number}.");
    }

    public function completeOp(CompleteReworkOperationRequest $request, int $id)
    {
        $this->authorize('manage', ProductionReworkOrder::class);
        $tenantId = require_tenant_id();
        $data = $request->validated();

        try {
            $this->reworkService->completeOperation($id, $data, $tenantId);
        } catch (\InvalidArgumentException $e) {
            return redirect()->back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->back()->with('success', 'Rework operation completed.');
    }

    public function fail(Request $request, int $id)
    {
        $this->authorize('manage', ProductionReworkOrder::class);
        $tenantId = require_tenant_id();

        $data = $request->validate([
            'reason' => 'nullable|string|max:500',
            'remarks' => 'nullable|string|max:500',
        ]);

        try {
            $this->reworkService->failRework($id, $data, $tenantId);
        } catch (\InvalidArgumentException $e) {
            return redirect()->back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->back()->with('success', 'Rework order marked failed — its units are back on the NCR to be decided again.');
    }

    public function issueMaterial(
        IssueReworkMaterialRequest $request,
        int $id,
        ProductionMaterialService $materialService
    ) {
        $this->authorize('manage', ProductionReworkOrder::class);
        $tenantId = require_tenant_id();

        $rework = ProductionReworkOrder::where('tenant_id', $tenantId)->findOrFail($id);
        $data = $request->validated();

        $issue = $materialService->issueReworkMaterial(
            reworkOrderId: $rework->id,
            productId: (int) $data['product_id'],
            quantity: (float) $data['quantity'],
            warehouseId: !empty($data['warehouse_id']) ? (int) $data['warehouse_id'] : null,
            reworkOperationId: !empty($data['rework_operation_id']) ? (int) $data['rework_operation_id'] : null,
            remarks: $data['remarks'] ?? null,
            userId: auth()->id()
        );

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Material successfully issued for rework.',
                'data' => $issue,
            ]);
        }

        return redirect()->back()->with('success', 'Material successfully issued for rework order.');
    }
}
