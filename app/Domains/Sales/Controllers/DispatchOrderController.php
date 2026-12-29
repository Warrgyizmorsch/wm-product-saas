<?php

namespace App\Domains\Sales\Controllers;

use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Sales\Models\DispatchOrder;
use App\Domains\Sales\Models\MaterialRequirement;
use App\Domains\Platform\Models\Transporter;
use App\Domains\Sales\Repositories\DispatchOrderRepository;
use App\Domains\Sales\Services\DispatchOrderService;
use App\Http\Controllers\Controller;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use App\Exports\DispatchOrderExport;
use Maatwebsite\Excel\Facades\Excel;

class DispatchOrderController extends Controller
{
    public function __construct(
        private readonly DispatchOrderService $dispatchService,
        private readonly DispatchOrderRepository $dispatchRepo
    ) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', DispatchOrder::class);

        $tenantId = tenant_id() ?? auth()->user()?->tenant_id ?? 1;
        $activeTab = $request->get('tab', 'pending');

        $pendingSalesOrders = $this->dispatchRepo->getPendingSalesOrders($tenantId, $request->all(), 15);
        $pendingSalesOrdersCount = $this->dispatchRepo->getPendingSalesOrdersCount($tenantId);
        $dispatches = $this->dispatchRepo->getPaginated($request->all(), 15);
        $allDispatchesCount = DispatchOrder::where('tenant_id', $tenantId)->count();

        return view('modules.sales.dispatches.index', compact(
            'dispatches',
            'pendingSalesOrders',
            'pendingSalesOrdersCount',
            'allDispatchesCount',
            'activeTab'
        ));
    }

    /**
     * Export Dispatch Orders to Excel with custom columns and active query filters
     */
    public function export(Request $request)
    {
        $this->authorize('viewAny', DispatchOrder::class);
        $tenantId = tenant_id() ?? auth()->user()->tenant_id ?? 1;

        return Excel::download(
            new DispatchOrderExport($tenantId, $request->all()),
            'dispatch_orders_export_' . date('Y-m-d_His') . '.xlsx'
        );
    }

    public function create(Request $request): View|RedirectResponse
    {
        $this->authorize('create', DispatchOrder::class);

        $tenantId = require_tenant_id();
        $warehouses   = Warehouse::where('tenant_id', $tenantId)->orderBy('name')->get();
        $transporters = Transporter::where('tenant_id', $tenantId)->where('status', 'active')->orderBy('name')->get();

        $mrId = $request->input('material_requirement_id') ?: $request->input('mr_id');
        $soId = $request->input('sales_order_id') ?: $request->input('so_id');

        $prefillSalesOrder = null;
        if ($soId) {
            $prefillSalesOrder = \App\Domains\Sales\Models\SalesOrder::with(['items', 'customer'])->find($soId);
            if ($prefillSalesOrder && !in_array($prefillSalesOrder->status, ['Confirmed', 'Partially Shipped', 'In Fulfillment', 'Partially Delivered'])) {
                return redirect()->route('sales.dispatches.index')
                    ->with('error', 'Sales Order must be Confirmed before creating a Dispatch Order.');
            }
            if ($prefillSalesOrder && $prefillSalesOrder->hasOnlyServices()) {
                return redirect()->route('sales.orders.show', $prefillSalesOrder->id)
                    ->with('info', "Sales Order {$prefillSalesOrder->sales_order_number} contains only service items. Services do not require physical dispatch or shipping and can be directly invoiced.");
            }
            if ($prefillSalesOrder) {
                $mr = MaterialRequirement::where('sales_order_id', $prefillSalesOrder->id)->first();
                $mrId = $mr?->id;
            }
        } elseif ($mrId) {
            $mr = MaterialRequirement::with('salesOrder.customer')->find($mrId);
            if ($mr && $mr->salesOrder && !in_array($mr->salesOrder->status, ['Confirmed', 'Partially Shipped', 'In Fulfillment', 'Partially Delivered'])) {
                return redirect()->route('sales.dispatches.index')
                    ->with('error', 'Sales Order must be Confirmed before creating a Dispatch Order.');
            }
            $prefillSalesOrder = $mr?->salesOrder;
            $soId = $prefillSalesOrder?->id;
        }

        $pendingDOsFormatted = $this->dispatchService->getPendingMaterialRequirementsFormatted();
        $pendingDOIds = array_column($pendingDOsFormatted, 'id');
        if ($mrId && !in_array((int)$mrId, $pendingDOIds)) {
            $pendingDOIds[] = (int)$mrId;
        }

        $pendingDOs = MaterialRequirement::with([
            'salesOrder.customer',
            'items.product',
            'items.warehouse',
            'items.serialNumbers',
        ])
        ->whereHas('salesOrder', function ($q) {
            $q->whereIn('status', ['Confirmed', 'Partially Shipped', 'In Fulfillment', 'Partially Delivered']);
        })
        ->whereIn('id', $pendingDOIds)
        ->latest()
        ->get();

        $customers    = \App\Domains\CRM\Models\Customer::where('tenant_id', $tenantId)->orderBy('name')->get();
        $products     = Product::where('tenant_id', $tenantId)->with(['uom'])->orderBy('name')->get();

        $formattedWarehouses = $warehouses->map(fn ($w) => ['id' => $w->id, 'name' => $w->name])->values()->all();
        $formattedProducts   = $products->map(fn ($p) => [
            'id' => $p->id,
            'name' => $p->name,
            'sku' => $p->sku ?: '',
            'track_serial_number' => (bool) $p->track_serial_number,
            'track_batch' => (bool) $p->track_batch,
            'is_continuous_uom' => \App\Domains\Inventory\Services\StockService::isContinuousUom($p),
        ])->values()->all();

        $autoCode = Transporter::nextAutoCode((int) $tenantId);

        return view('modules.sales.dispatches.create', compact('warehouses', 'transporters', 'autoCode', 'pendingDOs', 'customers', 'products', 'formattedWarehouses', 'formattedProducts', 'mrId', 'prefillSalesOrder', 'soId'));
    }

    public function pendingMaterialRequirements(Request $request): JsonResponse
    {
        $this->authorize('create', DispatchOrder::class);

        $result = $this->dispatchService->getPendingMaterialRequirementsFormatted();

        return response()->json(['data' => $result]);
    }

    public function getSalesOrderInvoices(Request $request): JsonResponse
    {
        $this->authorize('create', DispatchOrder::class);
        $salesOrderId = (int) $request->input('sales_order_id');

        if (!$salesOrderId) {
            return response()->json(['invoices' => []]);
        }

        $invoices = $this->dispatchService->getFormattedInvoicesForSalesOrder($salesOrderId);

        return response()->json(['invoices' => $invoices]);
    }

    public function getAvailableSerials(Request $request): JsonResponse
    {
        $this->authorize('viewAny', DispatchOrder::class);
        $productId = (int) $request->input('product_id');
        $warehouseId = (int) $request->input('warehouse_id');
        $mrItemId = (int) $request->input('material_requirement_item_id');
        $status = $request->input('status', 'Available');
        $tenantId = require_tenant_id();
        $companyId = company_id() ?? current_company_id();

        $query = \App\Domains\Inventory\Models\SerialNumber::where('tenant_id', $tenantId)
            ->when($companyId, fn($q) => $q->where('company_id', $companyId))
            ->where('product_id', $productId);

        if ($warehouseId) {
            $query->where('warehouse_id', $warehouseId);
        }

        $query->where(function ($q) use ($mrItemId) {
            $q->where('status', 'Available')
              ->orWhere(function ($sub) use ($mrItemId) {
                  $sub->where('status', 'Reserved')
                      ->where(function ($mrQ) use ($mrItemId) {
                          if ($mrItemId) {
                              $mrQ->where('material_requirement_item_id', $mrItemId)
                                  ->orWhereNull('material_requirement_item_id');
                          } else {
                              $mrQ->whereNull('material_requirement_item_id');
                          }
                      });
              });
        });

        if ($mrItemId) {
            $query->orderByRaw("CASE WHEN material_requirement_item_id = {$mrItemId} THEN 0 ELSE 1 END");
        }

        $rows = $query->orderBy('serial_number')->get(['serial_number', 'current_quantity']);
        $serials = $rows->pluck('serial_number')->values();
        $serialQuantities = [];
        foreach ($rows as $r) {
            $serialQuantities[$r->serial_number] = (float) ($r->current_quantity ?? 1.0);
        }

        return response()->json([
            'success' => true,
            'serials' => $serials,
            'serial_quantities' => $serialQuantities,
        ]);
    }

    public function getAvailableBatches(Request $request): JsonResponse
    {
        $this->authorize('viewAny', DispatchOrder::class);
        $tenantId = require_tenant_id();
        $productId = $request->input('product_id');
        $warehouseId = $request->input('warehouse_id');

        if (!$productId) {
            return response()->json(['batches' => []]);
        }

        $query = \App\Domains\Inventory\Models\Batch::query()
            ->where('tenant_id', $tenantId)
            ->where('product_id', $productId)
            ->where('available_qty', '>', 0)
            ->with('warehouse');

        if ($warehouseId) {
            $query->where('warehouse_id', $warehouseId);
        }

        $batches = $query->orderBy('expiry_date', 'asc')->get();

        if ($batches->isEmpty() && $warehouseId) {
            $batches = \App\Domains\Inventory\Models\Batch::query()
                ->where('tenant_id', $tenantId)
                ->where('product_id', $productId)
                ->where('available_qty', '>', 0)
                ->with('warehouse')
                ->orderBy('expiry_date', 'asc')
                ->get();
        }

        $formatted = $batches->map(function ($b) {
            $daysLeft = (int) now()->diffInDays($b->expiry_date, false);
            $whName = $b->warehouse ? $b->warehouse->name : 'Main Warehouse';
            return [
                'id' => $b->id,
                'batch_number' => $b->batch_number,
                'available_qty' => (float) $b->available_qty,
                'expiry_date' => $b->expiry_date ? $b->expiry_date->format('d-M-Y') : 'N/A',
                'is_expired' => $daysLeft < 0,
                'is_expiring_soon' => $daysLeft >= 0 && $daysLeft <= 30,
                'warehouse_name' => $whName,
            ];
        });

        return response()->json(['batches' => $formatted]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', DispatchOrder::class);
        $tenantId = require_tenant_id();

        $validated = $request->validate([
            'sales_order_id'          => ['nullable', \Illuminate\Validation\Rule::exists('sales_orders', 'id')->where('tenant_id', $tenantId)],
            'material_requirement_id' => ['nullable', \Illuminate\Validation\Rule::exists('material_requirements', 'id')->where('tenant_id', $tenantId)],
            'invoice_id'              => ['nullable', \Illuminate\Validation\Rule::exists('invoices', 'id')->where('tenant_id', $tenantId)],
            'customer_id'             => ['nullable', \Illuminate\Validation\Rule::exists('customers', 'id')->where('tenant_id', $tenantId)],
            'transporter_id'          => ['nullable', \Illuminate\Validation\Rule::exists('transporters', 'id')->where('tenant_id', $tenantId)],
            'carrier'                 => ['nullable', 'string', 'max:255'],
            'tracking_number'         => ['nullable', 'string', 'max:255'],
            'eway_bill_number'        => ['nullable', 'string', 'max:50'],
            'eway_bill_date'          => ['nullable', 'date'],
            'lr_number'               => ['nullable', 'string', 'max:50'],
            'lr_date'                 => ['nullable', 'date'],
            'freight_terms'           => ['nullable', 'string', 'max:50'],
            'freight_amount'          => ['nullable', 'numeric', 'min:0'],
            'shipping_address'        => ['nullable', 'string'],
            'total_packages'          => ['nullable', 'integer', 'min:0'],
            'gross_weight'            => ['nullable', 'numeric', 'min:0'],
            'net_weight'              => ['nullable', 'numeric', 'min:0'],
            'volume_cbm'              => ['nullable', 'numeric', 'min:0'],
            'vehicle_number'          => ['nullable', 'string', 'max:100'],
            'driver_name'             => ['nullable', 'string', 'max:100'],
            'driver_phone'            => ['nullable', 'string', 'max:50'],
            'dispatch_date'           => ['required', 'date'],
            'notes'                   => ['nullable', 'string'],
            'items'                   => ['required', 'array', 'min:1'],
            'items.*.material_requirement_item_id' => ['nullable', \Illuminate\Validation\Rule::exists('material_requirement_items', 'id')->where('tenant_id', $tenantId)],
            'items.*.invoice_item_id' => ['nullable', \Illuminate\Validation\Rule::exists('invoice_items', 'id')->where('tenant_id', $tenantId)],
            'items.*.product_id'      => ['required', \Illuminate\Validation\Rule::exists('products', 'id')->where('tenant_id', $tenantId)],
            'items.*.warehouse_id'    => ['required', \Illuminate\Validation\Rule::exists('warehouses', 'id')->where('tenant_id', $tenantId)],
            'items.*.quantity'        => ['required', 'numeric', 'min:0.0001'],
            'items.*.serial_numbers'  => ['nullable'],
            'items.*.batch_number'    => ['nullable', 'string'],
        ], [
            'items.*.quantity.min'      => 'Dispatch quantity must be greater than 0.',
            'items.*.quantity.required' => 'Dispatch quantity is required.',
            'items.*.quantity.numeric'  => 'Dispatch quantity must be a valid number.',
        ]);

        foreach ($validated['items'] as $idx => $itemData) {
            $product = Product::find($itemData['product_id']);
            if ($product && $product->track_serial_number) {
                $rawSn = $itemData['serial_numbers'] ?? '';
                $serials = is_array($rawSn) ? $rawSn : array_values(array_filter(array_map('trim', preg_split('/[\r\n,;]+/', (string)$rawSn))));
                $qty = (float) $itemData['quantity'];
                $isCont = \App\Domains\Inventory\Services\StockService::isContinuousUom($product);
                if (empty($serials)) {
                    return redirect()->back()->withInput()->with('error', "Product '{$product->name}' is serial-tracked. Please select serial number(s).");
                }
                if (count(array_unique($serials)) !== count($serials)) {
                    return redirect()->back()->withInput()->with('error', "Duplicate serial numbers are not allowed for product '{$product->name}'.");
                }
                if ($isCont) {
                    $covered = (float) \App\Domains\Inventory\Models\SerialNumber::where('tenant_id', $tenantId)
                        ->where('product_id', $product->id)
                        ->whereIn('serial_number', $serials)
                        ->sum('current_quantity');
                    if ($covered + 0.0001 < $qty) {
                        return redirect()->back()->withInput()->with('error', "Product '{$product->name}' selected roll(s) only cover {$covered} (requested {$qty}). Select additional roll(s).");
                    }
                } elseif (count($serials) < $qty) {
                    return redirect()->back()->withInput()->with('error', "Product '{$product->name}' is serial-tracked. Please enter all " . (int)$qty . " serial number(s) (currently entered: " . count($serials) . ").");
                }

                $validSerials = \App\Domains\Inventory\Models\SerialNumber::query()
                    ->where('tenant_id', $tenantId)
                    ->where('product_id', $product->id)
                    ->when(!empty($itemData['warehouse_id']), fn ($q) => $q->where('warehouse_id', (int) $itemData['warehouse_id']))
                    ->whereIn('status', ['Available', 'Reserved'])
                    ->whereIn('serial_number', $serials)
                    ->pluck('serial_number')
                    ->all();

                $missingSerials = array_diff($serials, $validSerials);
                if (!empty($missingSerials)) {
                    $invalidList = implode(', ', $missingSerials);
                    return redirect()->back()->withInput()->with('error', "Invalid or unavailable serial number(s) for '{$product->name}': {$invalidList}.");
                }
            }
        }

        try {
            $dispatch = $this->dispatchService->createDispatchOrder($validated, Auth::id() ?? 1);
            \App\Domains\Sales\Services\SalesNotificationService::notifyDispatchCreated($dispatch);
            return redirect()->route('sales.dispatches.index')->with('success', "Dispatch Order {$dispatch->dispatch_number} created successfully.");
        } catch (Exception $e) {
            return redirect()->back()->withInput()->with('error', $e->getMessage());
        }
    }

    public function show(int $id): View
    {
        $dispatch = $this->dispatchRepo->find($id);
        if (!$dispatch) abort(404);
        $this->authorize('view', $dispatch);

        return view('modules.sales.dispatches.show', compact('dispatch'));
    }

    public function confirm(Request $request, int $id): RedirectResponse
    {
        $dispatch = $this->dispatchRepo->find($id);
        if (!$dispatch) abort(404);
        $this->authorize('update', $dispatch);

        try {
            $dispatch = $this->dispatchService->confirmDispatchOrder($dispatch);
            $redirectTo = $request->input('redirect_to');
            $redirect = ($redirectTo && str_starts_with($redirectTo, '/') && !str_starts_with($redirectTo, '//') && !str_contains($redirectTo, '\\'))
                ? redirect()->to($redirectTo)
                : redirect()->back();

            return $redirect
                ->with('success', "Dispatch Order {$dispatch->dispatch_number} confirmed and warehouse stock reserved successfully. Invoice creation is now enabled.");
        } catch (Exception $e) {
            if ($request->wantsJson() || $request->ajax() || $request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 422);
            }

            $redirectTo = $request->input('redirect_to');
            $redirect = ($redirectTo && str_starts_with($redirectTo, '/') && !str_starts_with($redirectTo, '//') && !str_contains($redirectTo, '\\'))
                ? redirect()->to($redirectTo)
                : redirect()->back();

            return $redirect->with('error', $e->getMessage());
        }
    }

    public function ship(Request $request, int $id): RedirectResponse
    {
        $dispatch = $this->dispatchRepo->find($id);
        if (!$dispatch) abort(404);
        $this->authorize('update', $dispatch);

        try {
            $dispatch = $this->dispatchService->shipDispatchOrder($dispatch);

            \App\Domains\Sales\Services\SalesNotificationService::notifyDispatchShipped($dispatch);

            $redirectTo = $request->input('redirect_to');
            $redirect = ($redirectTo && str_starts_with($redirectTo, '/') && !str_starts_with($redirectTo, '//') && !str_contains($redirectTo, '\\'))
                ? redirect()->to($redirectTo)
                : redirect()->back();

            return $redirect
                ->with('success', "Dispatch Order {$dispatch->dispatch_number} marked as Shipped (Gate Outward) and physical stock deducted from warehouse successfully.");
        } catch (Exception $e) {
            if ($request->wantsJson() || $request->ajax() || $request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 422);
            }

            $redirectTo = $request->input('redirect_to');
            $redirect = ($redirectTo && str_starts_with($redirectTo, '/') && !str_starts_with($redirectTo, '//') && !str_contains($redirectTo, '\\'))
                ? redirect()->to($redirectTo)
                : redirect()->back();

            return $redirect->with('error', $e->getMessage());
        }
    }

    public function downloadChallan(int $id)
    {
        $dispatch = $this->dispatchRepo->find($id);
        if (!$dispatch) abort(404);
        $this->authorize('view', $dispatch);

        return view('modules.sales.dispatches.pdf', compact('dispatch'));
    }

    public function uploadPod(Request $request, int $id): RedirectResponse
    {
        $dispatch = $this->dispatchRepo->find($id);
        if (!$dispatch) abort(404);
        $this->authorize('update', $dispatch);

        $request->validate([
            'pod_file' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:5120',
            'delivered_at' => 'nullable|date',
        ]);

        $updateData = [
            'delivered_at' => $request->input('delivered_at') ?: now(),
            'status' => 'Delivered',
        ];

        if ($request->hasFile('pod_file')) {
            $updateData['pod_attachment_path'] = $request->file('pod_file')->storeTenantFile('pods', 'local');
        }

        $dispatch->update($updateData);

        // Auto sync Material Requirement and Sales Order status to Delivered / Partially Delivered
        $this->dispatchService->syncFulfillmentStatuses((int)$dispatch->sales_order_id, $dispatch->material_requirement_id ? (int)$dispatch->material_requirement_id : null);

        \App\Domains\Sales\Services\SalesNotificationService::notifyDispatchDelivered($dispatch);

        return redirect()->route('sales.dispatches.show', $dispatch->id)
            ->with('success', 'Dispatch Order status updated to Delivered successfully.');
    }

    public function downloadPod(int $id)
    {
        $dispatch = $this->dispatchRepo->find($id);
        if (!$dispatch || empty($dispatch->pod_attachment_path)) {
            abort(404, 'POD attachment not found.');
        }
        $this->authorize('view', $dispatch);

        $path = $dispatch->pod_attachment_path;
        $disk = \Illuminate\Support\Facades\Storage::disk('local')->exists($path)
            ? 'local'
            : (\Illuminate\Support\Facades\Storage::disk('public')->exists($path) ? 'public' : null);

        if (!$disk) {
            abort(404, 'POD file not found.');
        }

        return \Illuminate\Support\Facades\Storage::disk($disk)->response($path);
    }

    public function updateTracking(Request $request, int $id): RedirectResponse
    {
        $dispatch = $this->dispatchRepo->find($id);
        if (!$dispatch) abort(404);
        $this->authorize('update', $dispatch);

        $validated = $request->validate([
            'carrier'          => 'nullable|string|max:255',
            'tracking_number'  => 'nullable|string|max:255',
            'vehicle_number'   => 'nullable|string|max:100',
            'driver_name'      => 'nullable|string|max:100',
            'driver_phone'     => 'nullable|string|max:50',
            'eway_bill_number' => 'nullable|string|max:50',
            'lr_number'        => 'nullable|string|max:50',
            'lr_date'          => 'nullable|date',
            'freight_terms'    => 'nullable|string|in:To Pay,To Be Billed,Prepaid,Customer Pickup',
            'freight_amount'   => 'nullable|numeric|min:0',
        ]);

        $dispatch->update($validated);

        return redirect()->route('sales.dispatches.show', $dispatch->id)
            ->with('success', 'Tracking & logistics details updated successfully.');
    }

    public function warehouseAddress(\App\Domains\Inventory\Models\Warehouse $warehouse): JsonResponse
    {
        $this->authorize('view', $warehouse);

        return response()->json([
            'success' => true,
            'id'      => $warehouse->id,
            'name'    => $warehouse->name,
            'code'    => $warehouse->code,
            'address' => $warehouse->address ?? '',
        ]);
    }

    public function cancel(Request $request, int $id): RedirectResponse
    {
        $dispatch = $this->dispatchRepo->find($id);
        if (!$dispatch) abort(404);
        $this->authorize('update', $dispatch);

        $reason = $request->input('reason', 'Cancelled by user');

        try {
            $this->dispatchService->cancelDispatchOrder($dispatch, $reason);
            return redirect()->route('sales.dispatches.show', $dispatch->id)
                ->with('success', "Dispatch Order {$dispatch->dispatch_number} cancelled and reserved inventory restored to available stock.");
        } catch (\Exception $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }
}
