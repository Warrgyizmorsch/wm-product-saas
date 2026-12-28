<?php

namespace App\Domains\Sales\Controllers;

use App\Domains\Inventory\Models\SerialNumber;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Inventory\Services\StockService;
use App\Domains\Sales\Models\MaterialRequirement;
use App\Domains\Sales\Models\MaterialRequirementItem;
use App\Domains\Sales\Repositories\MaterialRequirementRepository;
use App\Domains\Sales\Services\MaterialRequirementService;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class MaterialRequirementController extends Controller
{
    public function __construct(
        private readonly MaterialRequirementRepository $requirementRepo,
        private readonly MaterialRequirementService $deliveryService,
    ) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', MaterialRequirement::class);

        $filters = $request->only([
            'search', 'status', 'date_from', 'date_to', 'sort_by', 'sort_order', 'per_page'
        ]);

        $perPage = (int) $request->input('per_page', 15);
        if ($perPage < 5 || $perPage > 100) {
            $perPage = 15;
        }

        $deliveries = $this->requirementRepo->getPaginatedRequirements($filters, $perPage);
        $sortBy = $filters['sort_by'] ?? 'id';
        $sortOrder = strtolower($filters['sort_order'] ?? 'desc') === 'asc' ? 'asc' : 'desc';

        return view('modules.sales.material-requirements.index', compact('deliveries', 'sortBy', 'sortOrder'));
    }

    public function create(Request $request): View
    {
        $this->authorize('create', MaterialRequirement::class);
        $data = $this->requirementRepo->getCreateData((int) $request->input('sales_order_id'));

        return view('modules.sales.material-requirements.create', array_merge($data, [
            'nextDeliveryNumber' => $this->deliveryService->getNextRequirementNumber(),
        ]));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', MaterialRequirement::class);

        $tenantId = current_tenant_id() ?? tenant_id() ?? 1;

        $validated = $request->validate([
            'sales_order_id' => [
                'required',
                \Illuminate\Validation\Rule::exists('sales_orders', 'id')->where(fn($q) => $q->where('tenant_id', $tenantId)),
            ],
            'requirement_number' => ['required', 'string', 'max:255'],
            'requirement_date' => ['required', 'date'],
            'carrier' => ['nullable', 'string', 'max:255'],
            'tracking_number' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', \Illuminate\Validation\Rule::exists('products', 'id')->where(fn($q) => $q->where('tenant_id', $tenantId))],
            'items.*.quantity' => ['required', 'numeric', 'min:0'],
            'items.*.warehouse_id' => ['nullable', 'integer', \Illuminate\Validation\Rule::exists('warehouses', 'id')->where(fn($q) => $q->where('tenant_id', $tenantId))],
            'items.*.batch_id' => ['nullable', 'integer', \Illuminate\Validation\Rule::exists('batches', 'id')->where(fn($q) => $q->where('tenant_id', $tenantId))],
        ]);

        try {
            $delivery = $this->deliveryService->create($validated, $request->input('items', []));
            return redirect()->route('inventory.material-requirements.show', $delivery->id)->with('success', 'Material Requirement successfully created!');
        } catch (\InvalidArgumentException|\DomainException $e) {
            return back()->withErrors([$e->getMessage()])->withInput();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('MaterialRequirementController::store failed: ' . $e->getMessage());
            return back()->withErrors(['Unable to create Material Requirement. Please verify your line items and try again.'])->withInput();
        }
    }

    public function show(int $id): View
    {
        $delivery = $this->requirementRepo->find($id);
        if (!$delivery) abort(404);
        $this->authorize('view', $delivery);
        $delivery->loadMissing('items.productionOrderRequests');

        $warehouses = Warehouse::query()->where('status', 'active')->orderBy('name')->get();
        $defaultWarehouseId = Warehouse::where('tenant_id', $delivery->tenant_id)->orderBy('is_default', 'desc')->first()?->id ?? 1;

        $productIds = $delivery->items->pluck('product_id')->filter()->unique()->toArray();
        $allStocks = \App\Domains\Inventory\Models\ProductWarehouseStock::query()
            ->whereIn('product_id', $productIds)
            ->get()
            ->groupBy('product_id');

        foreach ($delivery->items as $item) {
            $warehouseId = $item->warehouse_id ?: $defaultWarehouseId;
            $item->available_qty = $warehouseId ? StockService::getAvailableStock($item->product_id, $warehouseId) : 0;

            $pStocks = $allStocks->get($item->product_id, collect());
            $breakdown = [];
            foreach ($warehouses as $w) {
                $pws = $pStocks->firstWhere('warehouse_id', $w->id);
                $avail = $pws ? max(0.0, (float)$pws->available_qty) : 0.0;
                $breakdown[$w->id] = [
                    'warehouse_id'   => $w->id,
                    'warehouse_name' => $w->name,
                    'available_qty'  => $avail,
                ];
            }
            $item->warehouse_breakdown = $breakdown;
        }

        $itemAllocations = [];
        $availableRemnantsByProduct = empty($productIds) ? collect() : \App\Domains\Inventory\Models\InventoryRemnant::query()
            ->where('tenant_id', $delivery->tenant_id)
            ->whereIn('product_id', $productIds)
            ->whereIn('status', [
                \App\Domains\Inventory\Models\InventoryRemnant::STATUS_AVAILABLE,
                \App\Domains\Inventory\Models\InventoryRemnant::STATUS_PARTIALLY_RESERVED,
            ])
            ->where('current_quantity', '>', 0)
            ->orderBy('id')
            ->get()
            ->groupBy('product_id');

        $remnantCodesById = $availableRemnantsByProduct->flatten(1)->pluck('remnant_code', 'id');

        return view('modules.sales.material-requirements.show', compact('delivery', 'warehouses', 'defaultWarehouseId', 'itemAllocations', 'availableRemnantsByProduct', 'remnantCodesById'));
    }

    public function updateWarehouse(Request $request, int $itemId)
    {
        $item = MaterialRequirementItem::with('materialRequirement')->findOrFail($itemId);
        if ($item->materialRequirement) {
            $this->authorize('ship', $item->materialRequirement);
        }
        $warehouseId = (int) $request->input('warehouse_id');
        $item->update(['warehouse_id' => $warehouseId]);

        return response()->json([
            'success' => true,
            'available_qty' => StockService::getAvailableStock($item->product_id, $warehouseId),
        ]);
    }

    public function reserveQty(Request $request, int $itemId)
    {
        $item = MaterialRequirementItem::with('materialRequirement')->findOrFail($itemId);
        if ($item->materialRequirement) {
            $this->authorize('ship', $item->materialRequirement);
        }
        $sourceMode = (string) $request->input('source_mode', 'full');
        $remnantRows = is_array($request->input('remnant_rows')) ? $request->input('remnant_rows') : [];
        $qtyToReserve = (float) $request->input('quantity_reserve');

        if ($qtyToReserve <= 0 && empty($remnantRows)) {
            return back()->with('error', 'Reserve quantity must be greater than 0.');
        }

        try {
            $totalReserved = 0.0;
            if (in_array($sourceMode, ['remnants', 'both'], true) && !empty($remnantRows)) {
                $tenantId = (int) ($item->materialRequirement?->tenant_id ?? require_tenant_id());
                $remSvc = app(\App\Domains\Inventory\Services\RemnantInventoryService::class);
                $remTotal = \Illuminate\Support\Facades\DB::transaction(function () use ($remSvc, $tenantId, $item, $remnantRows) {
                    $normalized = $remSvc->validateRemnantSelectionRows($tenantId, (int) $item->product_id, $remnantRows, true);
                    $sum = 0.0;
                    $existingAllocs = is_array($item->remnant_allocations) ? $item->remnant_allocations : [];
                    foreach ($normalized as $row) {
                        $remSvc->reserveRemnant($row['remnant']->id, $row['quantity'], $row['length']);
                        $existingAllocs[] = [
                            'remnant_id' => (int) $row['remnant']->id,
                            'quantity'   => (float) $row['quantity'],
                            'length'     => $row['length'],
                        ];
                        $sum = round($sum + $row['quantity'], 4);
                    }
                    if ($sum > 0) {
                        $item->quantity_reserved = round((float) $item->quantity_reserved + $sum, 4);
                        $item->remnant_allocations = $existingAllocs;
                        $item->save();
                    }
                    return $sum;
                });
                $totalReserved = round($totalReserved + $remTotal, 4);
            }

            $fullQty = $sourceMode === 'both'
                ? max(0.0, round($qtyToReserve - $totalReserved, 4))
                : ($sourceMode === 'full' ? $qtyToReserve : 0.0);

            if ($fullQty > 0) {
                $this->deliveryService->reserveQty($item, $fullQty);
                $totalReserved = round($totalReserved + $fullQty, 4);
            }

            return back()->with('success', "Successfully reserved {$totalReserved} unit(s).");
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function mockIndent(Request $request, int $itemId)
    {
        $item = MaterialRequirementItem::with('materialRequirement')->findOrFail($itemId);
        if ($item->materialRequirement) {
            $this->authorize('ship', $item->materialRequirement);
        }
        $qtyToRequest = (float) $request->input('quantity_request');
        if ($qtyToRequest <= 0) return back()->with('error', 'Quantity to request must be greater than 0.');

        $this->deliveryService->createPurchaseRequisition(
            $item,
            $qtyToRequest,
            $request->input('warehouse_id'),
            $request->input('notes'),
            $request->input('expected_date')
        );
        return back()->with('success', "Purchase Requisition successfully generated for {$qtyToRequest} unit(s).");
    }

    public function mockMo(Request $request, int $itemId)
    {
        $tenantId = require_tenant_id();
        $item = MaterialRequirementItem::with('materialRequirement')
            ->whereHas('materialRequirement', fn ($q) => $q->where('tenant_id', $tenantId))
            ->findOrFail($itemId);

        if ($item->materialRequirement) {
            $this->authorize('ship', $item->materialRequirement);
        }

        $orderedQty = (float) ($item->quantity_ordered > 0 ? $item->quantity_ordered : $item->quantity);
        $shortageQty = max(0, $orderedQty - (float) $item->quantity_reserved);
        $qtyToMfg = (float) $request->input('quantity_mfg', $shortageQty > 0 ? $shortageQty : $orderedQty);

        if ($qtyToMfg <= 0) {
            return back()->withErrors(['quantity_mfg' => 'Quantity to manufacture must be greater than 0.']);
        }

        try {
            $this->deliveryService->createProductionRequest($item, $qtyToMfg, $request->input('notes'));
            return back()->with('success', 'Manufacturing Request submitted successfully. Line status set to Waiting Production.');
        } catch (\Exception $e) {
            return back()->withErrors(['quantity_mfg' => $e->getMessage()]);
        }
    }

    public function startPicking(int $id, Request $request)
    {
        $delivery = MaterialRequirement::findOrFail($id);
        $this->authorize('ship', $delivery);

        try {
            $this->deliveryService->startPicking($delivery);
            return back()->with('success', 'Picking process started. Status set to Picked.');
        } catch (\Exception $e) {
            if ($request->wantsJson() || $request->ajax() || $request->expectsJson()) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
            }
            return back()->withErrors([$e->getMessage()]);
        }
    }

    public function pack(int $id)
    {
        $delivery = MaterialRequirement::findOrFail($id);
        $this->authorize('ship', $delivery);
        $this->deliveryService->pack($delivery);
        return back()->with('success', 'Package packed successfully. Status set to Packed.');
    }

    public function dispatch(int $id, Request $request)
    {
        $delivery = MaterialRequirement::with('items.product', 'salesOrder')->findOrFail($id);
        $this->authorize('ship', $delivery);
        $validated = $request->validate(['carrier' => 'nullable|string|max:255', 'tracking_number' => 'nullable|string|max:255', 'notes' => 'nullable|string']);

        $this->deliveryService->dispatch($delivery, $validated);
        return back()->with('success', 'Order dispatched successfully. Stock ledger entries recorded.');
    }

    public function deliver(int $id)
    {
        $delivery = MaterialRequirement::with('items', 'salesOrder')->findOrFail($id);
        $this->authorize('ship', $delivery);
        $this->deliveryService->deliver($delivery);
        return back()->with('success', 'Order delivered successfully! Ready for invoicing.');
    }

    public function ship(int $id, Request $request): RedirectResponse
    {
        $delivery = MaterialRequirement::findOrFail($id);
        $this->authorize('ship', $delivery);

        $allocations = $request->input('allocations', []);
        foreach ($delivery->items as $item) {
            if (!$item->product_id || $item->product?->type === 'Service') continue;

            if ($item->product?->track_serial_number) {
                $serials = array_filter(array_map('trim', $allocations[$item->id]['serials'] ?? []));
                if (count($serials) != (int) $item->quantity) {
                    return back()->withErrors(['Please select exactly '.(int) $item->quantity.' serial number(s) for item: '.$item->product->name]);
                }

                $validCount = SerialNumber::query()->where('product_id', $item->product_id)->where('warehouse_id', $item->warehouse_id)->whereIn('status', ['Available', 'Reserved'])->whereIn('serial_number', $serials)->count();
                if ($validCount != count($serials)) {
                    return back()->withErrors(["One or more selected serial numbers for product '".$item->product->name."' are invalid or already sold."]);
                }
            }
        }

        try {
            $this->deliveryService->ship($delivery, $allocations);
            return redirect()->route('inventory.material-requirements.show', $delivery->id)->with('success', 'Material Requirement shipped successfully! Inventory updated.');
        } catch (\Exception $e) {
            return back()->withErrors([$e->getMessage()]);
        }
    }

    public function cancel(int $id): RedirectResponse
    {
        $delivery = MaterialRequirement::findOrFail($id);
        $this->authorize('cancel', $delivery);

        try {
            $this->deliveryService->cancel($delivery);
            return back()->with('success', 'Material Requirement cancelled successfully.');
        } catch (\Exception $e) {
            return back()->withErrors([$e->getMessage()]);
        }
    }

    public function storeDispatchOrder(int $deliveryId, Request $request): RedirectResponse
    {
        $delivery = MaterialRequirement::with('items.product', 'items.warehouse', 'salesOrder')->findOrFail($deliveryId);
        $this->authorize('ship', $delivery);
        $validated = $request->validate([
            'carrier' => 'nullable|string|max:255', 'tracking_number' => 'nullable|string|max:255',
            'vehicle_number' => 'nullable|string|max:100', 'driver_name' => 'nullable|string|max:150',
            'driver_phone' => 'nullable|string|max:20', 'notes' => 'nullable|string',
        ]);

        $dispatchOrder = $this->deliveryService->storeDispatchOrder($delivery, $validated);

        return redirect()->route('sales.dispatches.show', $dispatchOrder->id)->with('success', "Dispatch Order {$dispatchOrder->dispatch_number} created successfully!");
    }

    public function releaseForDispatch(int $deliveryId, Request $request): RedirectResponse
    {
        $delivery = MaterialRequirement::with(['items.product', 'salesOrder'])->findOrFail($deliveryId);
        $this->authorize('ship', $delivery);

        $selectedItemIds = $request->input('selected_items', []);
        if (is_string($selectedItemIds)) {
            $selectedItemIds = explode(',', $selectedItemIds);
        }
        $selectedItemIds = array_map('intval', array_filter((array) $selectedItemIds));

        $itemWarehouses = (array) $request->input('item_warehouses', []);
        $releaseQuantities = (array) $request->input('release_quantities', []);

        try {
            $result = $this->deliveryService->releaseForDispatch($delivery, $selectedItemIds, $itemWarehouses, $releaseQuantities);
            $releasedCount = $result['released_count'] ?? count($selectedItemIds);
            $fullyReleasedCount = $result['fully_released_count'] ?? $releasedCount;
            $totalCount = $result['total_count'] ?? count($delivery->items);

            if ($fullyReleasedCount === $totalCount) {
                return back()->with('success', "Material Requirement {$delivery->requirement_number} is now 100% fully released for dispatch! All items are active in Pending Dispatches.");
            } else {
                return back()->with('success', "Released {$releasedCount} item(s) for dispatch! The released stock is now active in Pending Dispatches. Remaining shortage items stay in requirement queue for indent/transfer.");
            }
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }
}

