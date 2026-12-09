<?php

namespace App\Domains\Production\Controllers;

use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Inventory\Services\StockService;
use App\Domains\Production\DTO\ProductionPlanDTO;
use App\Domains\Production\Models\ProductionBom;
use App\Domains\Production\Models\ProductionOrderRequest;
use App\Domains\Production\Models\ProductionPlan;
use App\Domains\Production\Models\Routing;
use App\Domains\Production\Requests\StoreProductionPlanRequest;
use App\Domains\Production\Requests\UpdateProductionPlanRequest;
use App\Domains\Production\Services\MrpEngineService;
use App\Domains\Production\Services\PlanningValidationService;
use App\Domains\Production\Services\ProductionPlanService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class ProductionPlanController extends Controller
{
    public function __construct(
        private readonly ProductionPlanService $planService,
        private readonly MrpEngineService $mrpEngine,
        private readonly PlanningValidationService $validator
    ) {}

    public function index(Request $request)
    {
        Gate::authorize('viewAny', ProductionPlan::class);

        $tenantId = require_tenant_id();

        // Fetch plans with query filtering
        $query = ProductionPlan::with(['product', 'bom', 'routing']);

        if ($request->filled('search')) {
            $search = '%'.$request->input('search').'%';
            $query->where(function ($q) use ($search) {
                $q->where('plan_number', 'like', $search)
                    ->orWhere('name', 'like', $search)
                    ->orWhereHas('product', function ($p) use ($search) {
                        $p->where('name', 'like', $search)->orWhere('sku', 'like', $search);
                    });
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('start_date')) {
            $query->where('start_date', '>=', $request->input('start_date'));
        }

        if ($request->filled('end_date')) {
            $query->where('end_date', '<=', $request->input('end_date'));
        }

        $sortBy = $request->input('sort_by', 'id');
        $sortOrder = $request->input('sort_order', 'desc');

        if (! in_array($sortBy, ['id', 'plan_number', 'name', 'quantity', 'start_date', 'end_date', 'status'])) {
            $sortBy = 'id';
        }
        if (! in_array($sortOrder, ['asc', 'desc'])) {
            $sortOrder = 'desc';
        }

        $plans = $query->orderBy($sortBy, $sortOrder)->paginate(10)->withQueryString();

        // Calculate state counts for dashboard cards
        $statusCounts = ProductionPlan::selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->toArray();

        return view('modules.production.plans.index', compact('plans', 'statusCounts'));
    }

    public function create(Request $request)
    {
        Gate::authorize('create', ProductionPlan::class);

        $tenantId = require_tenant_id();

        $products = Product::where('tenant_id', $tenantId)
            ->whereIn('type', ['finished_good', 'finished_goods', 'semi_finished', 'semi_finished_goods'])
            ->select(['id', 'name', 'sku'])
            ->orderBy('name')
            ->get();

        // Load default BOM and Routing dropdowns
        $boms = ProductionBom::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('status', 'approved')
            ->where('bom_structure', 'routed') // joint BOMs (one input, several outputs) are not produced from a plan
            ->get();

        $routings = Routing::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->get();

        $productionOrderRequests = ProductionOrderRequest::where('tenant_id', $tenantId)
            ->where('status', 'draft')
            ->whereNull('production_plan_id')
            ->whereNull('production_order_id')
            ->with([
                'product',
                'materialRequirementItem.materialRequirement.salesOrder.customer',
                'materialRequirementItem.salesOrderItem.salesOrder',
            ])
            ->orderByDesc('id')
            ->get();

        return view('modules.production.plans.create', compact('products', 'boms', 'routings', 'productionOrderRequests'));
    }

    public function store(StoreProductionPlanRequest $request)
    {
        Gate::authorize('create', ProductionPlan::class);

        $dto = ProductionPlanDTO::fromArray($request->validated());

        try {
            $tenantId = require_tenant_id();
            $plan = $this->planService->create($dto, $tenantId, Auth::id());

            return redirect()
                ->route('production.plans.show', $plan->id)
                ->with('success', 'Production Plan created successfully.');
        } catch (\Exception $e) {
            return redirect()->back()->withInput()->with('error', $e->getMessage());
        }
    }

    public function show(int $id)
    {
        $plan = ProductionPlan::with([
            'product', 'bom', 'routing', 'creator', 'approver',
            'requirements.product', 'requirements.uom', 'requirements.sourceItem',
            'operations.workCenter', 'operations.machine',
        ])->findOrFail($id);

        Gate::authorize('view', $plan);

        // Get warnings
        $warnings = $this->validator->validatePlan($plan);

        // Get MRP summary calculations if generated
        $summary = null;
        if ($plan->status !== ProductionPlan::STATUS_DRAFT && $plan->status !== ProductionPlan::STATUS_PENDING_APPROVAL) {
            $summary = $this->mrpEngine->getExecutionSummary($plan);
            $summary['warnings_count'] = count($warnings);
        }

        return view('modules.production.plans.show', compact('plan', 'warnings', 'summary'));
    }

    public function edit(int $id)
    {
        $plan = ProductionPlan::findOrFail($id);

        Gate::authorize('update', $plan);

        if ($plan->isFrozen()) {
            return redirect()
                ->route('production.plans.show', $plan->id)
                ->with('error', 'Frozen Production Plans cannot be edited.');
        }

        $products = Product::whereIn('type', ['finished_good', 'finished_goods', 'semi_finished', 'semi_finished_goods'])->get();

        $tenantId = require_tenant_id();

        $boms = ProductionBom::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('product_id', $plan->product_id)
            ->where('status', 'approved')
            ->where('bom_structure', 'routed') // joint BOMs (one input, several outputs) are not produced from a plan
            ->get();

        // PO-IMPL-04: routings come from the product's BOMs (routings.product_id was dropped)
        $routings = Routing::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $boms->pluck('routing_id')->filter()->unique())
            ->where('status', 'active')
            ->get();

        return view('modules.production.plans.edit', compact('plan', 'products', 'boms', 'routings'));
    }

    public function update(UpdateProductionPlanRequest $request, int $id)
    {
        $plan = ProductionPlan::findOrFail($id);

        Gate::authorize('update', $plan);

        $dto = ProductionPlanDTO::fromArray($request->validated());

        try {
            $this->planService->update($id, $dto);

            return redirect()
                ->route('production.plans.show', $plan->id)
                ->with('success', 'Production Plan updated successfully.');
        } catch (\Exception $e) {
            return redirect()->back()->withInput()->with('error', $e->getMessage());
        }
    }

    public function destroy(int $id)
    {
        $plan = ProductionPlan::findOrFail($id);

        Gate::authorize('delete', $plan);

        try {
            $this->planService->delete($id);

            return redirect()
                ->route('production.plans.index')
                ->with('success', 'Production Plan deleted successfully.');
        } catch (\Exception $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    // ── Workflow Actions ───────────────────────────────────────────────────

    public function submitApproval(int $id)
    {
        $plan = ProductionPlan::findOrFail($id);
        Gate::authorize('submit', $plan);

        try {
            $this->planService->submitApproval($id);

            return redirect()->back()->with('success', 'Plan submitted for approval.');
        } catch (\Exception $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function approve(int $id)
    {
        $plan = ProductionPlan::findOrFail($id);
        Gate::authorize('approve', $plan);

        try {
            $this->planService->approve($id, Auth::id());

            return redirect()->back()->with('success', 'Production Plan approved successfully.');
        } catch (\Exception $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function reject(int $id)
    {
        $plan = ProductionPlan::findOrFail($id);
        Gate::authorize('reject', $plan);

        try {
            $this->planService->reject($id);

            return redirect()->back()->with('success', 'Production Plan rejected and returned to Draft status.');
        } catch (\Exception $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function release(int $id)
    {
        $plan = ProductionPlan::findOrFail($id);
        Gate::authorize('release', $plan);

        try {
            $this->planService->release($id);

            return redirect()->back()->with('success', 'Production Plan released to execution.');
        } catch (\Exception $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function complete(int $id)
    {
        $plan = ProductionPlan::findOrFail($id);
        Gate::authorize('complete', $plan);

        try {
            $this->planService->complete($id);

            return redirect()->back()->with('success', 'Production Plan completed.');
        } catch (\Exception $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function close(int $id)
    {
        $plan = ProductionPlan::findOrFail($id);
        Gate::authorize('close', $plan);

        try {
            $this->planService->close($id);

            return redirect()->back()->with('success', 'Production Plan closed and archived.');
        } catch (\Exception $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function cancel(int $id)
    {
        $plan = ProductionPlan::findOrFail($id);
        Gate::authorize('cancel', $plan);

        try {
            $this->planService->cancel($id);

            return redirect()->back()->with('success', 'Production Plan cancelled.');
        } catch (\Exception $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    // ── MRP Operations ─────────────────────────────────────────────────────

    public function runMrp(int $id)
    {
        $plan = ProductionPlan::findOrFail($id);
        Gate::authorize('runMrp', $plan);

        try {
            $this->mrpEngine->runMrp($plan);

            return redirect()->back()->with('success', 'MRP exploded successfully. Component requirements and capacity operations are saved.');
        } catch (\Exception $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    // ── AJAX Engineering Options ───────────────────────────────────────────

    public function getEngineeringOptions(Request $request)
    {
        $productId = $request->input('product_id');
        $tenantId = require_tenant_id();

        $product = Product::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->find($productId);

        $boms = ProductionBom::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('product_id', $productId)
            ->where('status', 'approved')
            ->where('bom_structure', 'routed') // joint BOMs (one input, several outputs) are not produced from a plan
            ->get(['id', 'bom_number', 'bom_name', 'version']);

        // PO-IMPL-04: routings come from the product's BOMs (routings.product_id was dropped)
        $routingIds = ProductionBom::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('product_id', $productId)
            ->where('status', 'approved')
            ->where('bom_structure', 'routed') // joint BOMs (one input, several outputs) are not produced from a plan
            ->pluck('routing_id')->filter()->unique();
        $routings = Routing::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $routingIds)
            ->where('status', 'active')
            ->get(['id', 'routing_number', 'name', 'version']);

        return response()->json([
            'boms' => $boms,
            'routings' => $routings,
            'default_production_model' => $product?->default_production_model ?? 'pure_manufacturing',
        ]);
    }

    public function getBomExplosion(Request $request)
    {
        $productId = $request->input('product_id');
        $bomId = $request->input('bom_id');
        $qtyToManufacture = (float) $request->input('quantity', 1.0);
        $tenantId = require_tenant_id();

        $warehouse = Warehouse::where('tenant_id', $tenantId)->orderByDesc('is_default')->first();
        $warehouseId = $warehouse?->id ?? 0;

        $items = [];
        $visited = [];

        $this->explodeBOMRecursively(
            $productId,
            $bomId,
            $qtyToManufacture,
            $tenantId,
            "",
            $warehouseId,
            $items,
            $visited
        );

        if (empty($items)) {
            return response()->json(['success' => false, 'message' => 'No approved BOM found for this product.']);
        }

        return response()->json([
            'success' => true,
            'items' => $items,
            'warehouse_name' => $warehouse?->name ?? 'Default Warehouse',
            'currency_symbol' => active_currency_symbol(),
        ]);
    }

    private function explodeBOMRecursively(int $productId, ?int $bomId, float $qty, int $tenantId, string $prefix, int $warehouseId, array &$items, array &$visited)
    {
        if (isset($visited[$productId])) {
            return; // Prevent loops
        }
        $visited[$productId] = true;

        if ($bomId) {
            $bom = ProductionBom::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', $bomId)
                ->with(['operationMaterials.material', 'operationMaterials.uom', 'items.material', 'items.uom'])
                ->first();
        } else {
            $bom = ProductionBom::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('product_id', $productId)
                ->whereIn('status', ['approved', 'active'])
                ->with(['operationMaterials.material', 'operationMaterials.uom', 'items.material', 'items.uom'])
                ->first();
        }

        if (!$bom) {
            return;
        }

        $baseQty = $bom->base_quantity > 0 ? $bom->base_quantity : 1.0;
        $multiplier = $qty / $baseQty;

        $sourceRows = ($bom->operationMaterials->isNotEmpty() ? $bom->operationMaterials : $bom->items)
            ->where('is_alternative', false);

        $index = 1;
        foreach ($sourceRows as $item) {
            if (!$item->material) continue;

            $grossUnitQty = method_exists($item, 'calculateGrossQuantity')
                ? (float) ($item->gross_quantity ?? $item->calculateGrossQuantity())
                : ((float) $item->quantity * (1.0 + ((float) ($item->material_scrap_percentage ?? 0) / 100.0)));
            $reqQty = $grossUnitQty * $multiplier;
            $availQty = (float) \App\Domains\Inventory\Models\ProductWarehouseStock::where('tenant_id', $tenantId)
                ->where('product_id', $item->material_id)
                ->sum('available_qty');
            $forProdQty = max(0.0, $reqQty - $availQty);
            $rate = convert_from_base((float) ($item->material->unit_cost ?? 0.0));
            $amount = convert_from_base($reqQty * (float) ($item->material->unit_cost ?? 0.0));

            $itemPrefix = $prefix === "" ? (string)$index : $prefix . "." . $index;

            $items[] = [
                'prefix' => $itemPrefix,
                'component_name' => $item->material->name,
                'component_sku' => $item->material->sku,
                'type' => ucfirst(str_replace('_', ' ', $item->material->type)),
                'quantity_required' => $reqQty,
                'available_quantity' => $availQty,
                'for_production_qty' => $forProdQty,
                'uom' => $item->uom?->code ?? $item->product?->uom?->code ?? 'PCS',
                'rate' => $rate,
                'amount' => $amount,
                'notes' => $item->remarks ?? '',
            ];

            if ($item->material->type === 'semi_finished') {
                $subVisited = $visited;
                $this->explodeBOMRecursively(
                    $item->material_id,
                    $item->child_bom_id,
                    $reqQty,
                    $tenantId,
                    $itemPrefix,
                    $warehouseId,
                    $items,
                    $subVisited
                );
            }

            $index++;
        }
    }
}
