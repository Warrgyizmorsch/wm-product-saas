<?php

namespace App\Domains\Production\Controllers;

use App\Domains\HRMS\Models\Branch;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Production\Models\Machine;
use App\Domains\Production\Models\PlantProductionLog;
use App\Domains\Production\Models\ProductionShift;
use App\Domains\Production\Services\PlantProductionLogService;
use App\Domains\Sales\Models\SalesOrder;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class PlantProductionLogController extends Controller
{
    public function __construct(private readonly PlantProductionLogService $logService)
    {
    }

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', PlantProductionLog::class);

        $tenantId = require_tenant_id();

        $query = PlantProductionLog::where('tenant_id', $tenantId)
            ->with(['company', 'branch', 'plant.company', 'plant.branch', 'shift', 'warehouse', 'creator', 'entries.product.uom', 'entries.salesOrder:id,sales_order_number'])
            ->when($request->filled('branch_id'), fn ($q) => $q->where('branch_id', (int) $request->branch_id))
            ->when($request->filled('plant_id'), fn ($q) => $q->where('plant_id', (int) $request->plant_id))
            ->when($request->filled('log_mode'), fn ($q) => $q->where('log_mode', $request->log_mode))
            ->when($request->filled('from_date'), fn ($q) => $q->whereDate('log_date', '>=', $request->from_date))
            ->when($request->filled('to_date'), fn ($q) => $q->whereDate('log_date', '<=', $request->to_date))
            ->orderByDesc('log_date')
            ->orderByDesc('id');

        $logs = $query->paginate(15)->withQueryString();
        $plants = Machine::where('tenant_id', $tenantId)->with(['company', 'branch'])->orderBy('name')->get(['id', 'company_id', 'branch_id', 'name', 'code']);
        $branches = Branch::where('tenant_id', $tenantId)->with('company:id,company_name')->orderBy('company_id')->orderBy('name')->get();

        return view('modules.production.logs.index', compact('logs', 'plants', 'branches'));
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', PlantProductionLog::class);

        $tenantId = require_tenant_id();

        $plants = Machine::where('tenant_id', $tenantId)->where('status', Machine::STATUS_ACTIVE)->orderBy('name')->get();
        $shifts = ProductionShift::where('tenant_id', $tenantId)->where('active', true)->orderBy('name')->get();
        $warehouses = Warehouse::where('tenant_id', $tenantId)->where('status', 'active')->orderByDesc('is_default')->orderBy('name')->get();

        // Blind SO options: select ONLY non-financial columns + product IDs for mismatch auto-clear
        $salesOrders = SalesOrder::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->whereIn('status', ['Confirmed', 'Processing', 'Partially Dispatched'])
            ->with(['items' => function ($q) {
                $q->select(['id', 'sales_order_id', 'product_id', 'item_name', 'quantity', 'produced_qty'])
                    ->with(['product:id,name,parent_id,is_family_head,bag_size_kg,weight,uom_id', 'product.uom:id,code']);
            }])
            ->orderByDesc('order_date')
            ->orderByDesc('id')
            ->get(['id', 'sales_order_number', 'order_date', 'shipment_date']);

        $finishedProducts = Product::where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->where('item_type', 'Goods')
            ->whereNull('parent_id')
            ->whereIn('type', ['finished_good', 'semi_finished'])
            ->with(['uom', 'variants.uom', 'variants.bagProduct', 'variants.warehouseStocks:id,product_id,warehouse_id,quantity'])
            ->orderBy('name')
            ->get(['id', 'name', 'sku', 'parent_id', 'is_family_head', 'variation_type', 'uom_id', 'bag_size_kg', 'weight', 'weight_unit', 'bag_product_id']);

        $allRaw = Product::where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->where('item_type', 'Goods')
            ->whereIn('type', ['raw_material', 'component', 'semi_finished'])
            ->with('uom')
            ->orderBy('name')
            ->get(['id', 'name', 'sku', 'uom_id', 'bag_size_kg', 'weight', 'family']);

        $isEmptyBag = static function (Product $p): bool {
            $uomCode = strtoupper((string) ($p->uom?->code ?? ''));
            $sku = strtoupper((string) ($p->sku ?? ''));
            $name = strtolower((string) ($p->name ?? ''));

            return strtoupper((string) ($p->family ?? '')) === 'PB'
                || $uomCode === 'NOS'
                || str_starts_with($sku, 'PB-')
                || (str_contains($name, 'empty') && str_contains($name, 'bag'));
        };

        $emptyBags = $allRaw->filter($isEmptyBag)->values();
        $rawMaterials = $allRaw->reject($isEmptyBag)->values();

        $preselectedPlantId = $request->query('plant_id');
        $preselectedSoId = $request->query('sales_order_id');
        $preselectedSoItemId = $request->query('sales_order_item_id');

        return view('modules.production.logs.create', compact(
            'plants',
            'shifts',
            'warehouses',
            'salesOrders',
            'finishedProducts',
            'emptyBags',
            'rawMaterials',
            'preselectedPlantId',
            'preselectedSoId',
            'preselectedSoItemId'
        ));
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', PlantProductionLog::class);

        $tenantId = require_tenant_id();

        $validated = $request->validate([
            'plant_id' => ['required', Rule::exists('production_machines', 'id')->where('tenant_id', $tenantId)],
            'log_date' => 'required|date',
            'log_mode' => 'required|in:daily,shift',
            'shift_id' => ['nullable', Rule::exists('production_shifts', 'id')->where('tenant_id', $tenantId)],
            'shift_name' => 'nullable|string|max:100',
            'warehouse_id' => ['nullable', Rule::exists('warehouses', 'id')->where('tenant_id', $tenantId)],
            'notes' => 'nullable|string|max:1000',
            'entries' => 'required|array|min:1',
            'entries.*.sales_order_id' => ['nullable', Rule::exists('sales_orders', 'id')->where('tenant_id', $tenantId)],
            'entries.*.sales_order_item_id' => 'nullable|integer|exists:sales_order_items,id',
            'entries.*.product_id' => ['required', Rule::exists('products', 'id')->where('tenant_id', $tenantId)],
            'entries.*.batch_number' => 'nullable|string|max:64',
            'entries.*.warehouse_id' => ['nullable', Rule::exists('warehouses', 'id')->where('tenant_id', $tenantId)],
            'entries.*.supervisor_name' => 'required|string|max:255',
            'entries.*.running_hours' => 'required|numeric|min:0|max:24',
            'entries.*.units_consumed' => 'nullable|numeric|min:0',
            'entries.*.labor_type' => 'required|in:count,cost',
            'entries.*.labor_value' => 'required|numeric|min:0',
            'entries.*.produced_qty_mt' => 'required|numeric|gt:0',
            'entries.*.packing_type' => 'nullable|string|max:100',
            'entries.*.bag_size_kg' => 'nullable|numeric|min:0',
            'entries.*.bag_product_id' => ['nullable', Rule::exists('products', 'id')->where('tenant_id', $tenantId)],
            'entries.*.remarks' => 'nullable|string|max:500',
            'entries.*.rm_input_mode' => 'nullable|in:percentage,fixed_kg',
            'entries.*.raw_materials' => 'required|array|min:1',
            'entries.*.raw_materials.*.product_id' => ['nullable', Rule::exists('products', 'id')->where('tenant_id', $tenantId)],
            'entries.*.raw_materials.*.consume_variant_id' => ['nullable', Rule::exists('products', 'id')->where('tenant_id', $tenantId)],
            'entries.*.raw_materials.*.quantity_mt' => 'nullable|numeric|min:0.0001',
            'entries.*.raw_materials.*.input_value' => 'nullable|numeric|min:0.0001',
        ], [
            'entries.*.raw_materials.required' => 'At least one raw material or input finished good is required.',
            'entries.*.raw_materials.min' => 'At least one raw material or input finished good is required.',
        ]);

        try {
            $log = $this->logService->createLog($validated, $tenantId, Auth::id());

            return redirect()
                ->route('production.logs.show', $log->id)
                ->with('success', 'Daily plant production log saved and inventory updated.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return redirect()->back()->withInput()->with('error', $e->getMessage());
        }
    }

    public function show(PlantProductionLog $log): View
    {
        Gate::authorize('view', $log);

        $log->load([
            'company',
            'branch',
            'plant.company',
            'plant.branch',
            'shift',
            'warehouse',
            'creator',
            'entries.product.uom',
            'entries.product.parent',
            'entries.bagProduct',
            'entries.salesOrder:id,sales_order_number,order_date',
            'entries.salesOrderItem:id,sales_order_id,product_id,item_name,quantity,produced_qty',
            'entries.rawMaterials.product.uom',
        ]);

        return view('modules.production.logs.show', compact('log'));
    }

    public function destroy(PlantProductionLog $log): RedirectResponse
    {
        Gate::authorize('delete', $log);

        try {
            $this->logService->deleteLog($log);

            return redirect()
                ->route('production.logs.index')
                ->with('success', 'Production log deleted and inventory entries reversed.');
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    /**
     * Blind Sales Order items endpoint for Production Log form — NEVER exposes unit_price, tax, discount, or amounts.
     */
    public function salesOrderItems(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', PlantProductionLog::class);

        $tenantId = require_tenant_id();
        $soId = (int) $request->query('sales_order_id', 0);

        $order = SalesOrder::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->select(['id', 'sales_order_number', 'order_date'])
            ->with(['items' => function ($q) {
                $q->select(['id', 'sales_order_id', 'product_id', 'item_name', 'quantity', 'produced_qty'])
                    ->with(['product:id,name,sku,parent_id,is_family_head,variation_type,bag_size_kg,weight,weight_unit,bag_product_id,uom_id', 'product.uom:id,code,name', 'product.variants:id,parent_id,name,sku,bag_size_kg,weight,weight_unit,bag_product_id,uom_id']);
            }])
            ->find($soId);

        if (! $order) {
            return response()->json(['items' => []]);
        }

        $items = $order->items->map(function ($item) {
            $product = $item->product;
            $orderedMt = $product ? $product->toMetricTons((float) $item->quantity) : (float) $item->quantity;
            $producedMt = (float) ($item->produced_qty ?? 0);
            $remainingMt = max(0.0, round($orderedMt - $producedMt, 4));

            $childPacks = [];
            if ($product && $product->isHeadProduct()) {
                $childPacks = $product->variants->map(fn ($v) => [
                    'id' => $v->id,
                    'name' => $v->name,
                    'sku' => $v->sku,
                    'bag_size_kg' => $v->effectiveBagSizeKg(),
                    'bag_product_id' => $v->bag_product_id ?? $v->resolveEmptyBagProduct()?->id,
                ])->values()->all();
            }

            return [
                'sales_order_item_id' => $item->id,
                'product_id' => $item->product_id,
                'head_product_id' => $product ? ($product->parent_id ?: ($product->isHeadProduct() ? $product->id : null)) : null,
                'name' => $product?->name ?? $item->item_name,
                'ordered_qty_mt' => $orderedMt,
                'produced_qty_mt' => $producedMt,
                'remaining_qty_mt' => $remainingMt,
                'is_head_product' => $product ? $product->isHeadProduct() : false,
                'bag_size_kg' => $product?->effectiveBagSizeKg(),
                'bag_product_id' => $product ? ($product->bag_product_id ?? $product->resolveEmptyBagProduct()?->id) : null,
                'child_packs' => $childPacks,
            ];
        })->values();

        return response()->json(['items' => $items]);
    }
}
