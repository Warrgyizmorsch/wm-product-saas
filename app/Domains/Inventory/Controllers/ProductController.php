<?php

namespace App\Domains\Inventory\Controllers;

use App\Http\Controllers\Controller;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\SerialNumber;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Inventory\Models\Vendor;
use App\Domains\Inventory\Repositories\ProductRepository;
use App\Domains\Inventory\Repositories\WarehouseRepository;
use App\Domains\Inventory\Repositories\UomRepository;
use App\Domains\Inventory\Services\ProductService;
use App\Exports\ProductExport;
use App\Exports\ProductSampleExport;
use App\Imports\ProductImport;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Maatwebsite\Excel\Facades\Excel;

class ProductController extends Controller
{
    public function __construct(
        protected ProductRepository $productRepo,
        protected ProductService $productService,
        protected WarehouseRepository $warehouseRepo,
        protected UomRepository $uomRepo
    ) {}

    public function downloadSample()
    {
        $this->authorize('viewAny', Product::class);
        return Excel::download(new ProductSampleExport, 'product_sample.xlsx');
    }

    public function import(Request $request): RedirectResponse
    {
        $this->authorize('create', Product::class);

        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv,txt',
        ]);

        $file = $request->file('file');
        $ext = strtolower($file->getClientOriginalExtension());
        $limitMsg = 'Import file exceeds the maximum batch limit of 500 rows. Please split your file.';

        if (in_array($ext, ['csv', 'txt'], true)) {
            $lineCount = 0;
            $handle = fopen($file->getRealPath(), 'r');
            if ($handle) {
                while (($line = fgets($handle)) !== false) {
                    if (trim($line) !== '') $lineCount++;
                    if ($lineCount > 501) {
                        fclose($handle);
                        throw \Illuminate\Validation\ValidationException::withMessages(['file' => $limitMsg]);
                    }
                }
                fclose($handle);
            }
        } elseif (in_array($ext, ['xlsx', 'xls'], true) && class_exists(\PhpOffice\PhpSpreadsheet\IOFactory::class)) {
            try {
                $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReaderForFile($file->getRealPath());
                if (method_exists($reader, 'listWorksheetInfo')) {
                    $info = $reader->listWorksheetInfo($file->getRealPath());
                    $totalRows = (int) ($info[0]['totalRows'] ?? 0);
                    if ($totalRows > 501) {
                        throw \Illuminate\Validation\ValidationException::withMessages(['file' => $limitMsg]);
                    }
                }
            } catch (\Illuminate\Validation\ValidationException $e) {
                throw $e;
            } catch (\Throwable $e) {
                // Let Excel::import handle malformed/unreadable spreadsheets
            }
        }

        try {
            Excel::import(new ProductImport, $request->file('file'));
            return redirect()->route('inventory.products.index')->with('success', 'Products imported successfully!');
        } catch (\Maatwebsite\Excel\Validators\ValidationException $e) {
            $failures = $e->failures();
            $errors = [];
            foreach ($failures as $failure) {
                $errors[] = "Row {$failure->row()}: " . implode(', ', $failure->errors());
            }
            return redirect()->route('inventory.products.index')->withErrors($errors);
        } catch (\Exception $e) {
            return redirect()->route('inventory.products.index')->withErrors(['file' => 'Failed to import file: ' . $e->getMessage()]);
        }
    }

    public function parseImportFile(Request $request): JsonResponse
    {
        $this->authorize('create', Product::class);
        $tenantId = tenant_id() ?? current_tenant_id() ?? auth()->user()?->tenant_id;
        if (!$tenantId) abort(403, 'Tenant context missing.');

        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv,txt|max:20480',
        ]);

        try {
            $service = app(\App\Domains\Inventory\Services\ProductImportMapperService::class);
            $result = $service->parseFile($request->file('file'), $tenantId);

            if (isset($result['total_rows']) && $result['total_rows'] > 500) {
                return response()->json([
                    'success' => false,
                    'message' => 'Import file exceeds the maximum batch limit of 500 rows. Please split your file into smaller batches.',
                ], 422);
            }

            return response()->json([
                'success' => true,
                'data' => $result,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function processMappedImport(Request $request): JsonResponse
    {
        $this->authorize('create', Product::class);
        $tenantId = tenant_id() ?? auth()->user()?->tenant_id ?? 1;
        $companyId = company_id() ?? auth()->user()?->company_id ?? null;
        $branchId = branch_id() ?? auth()->user()?->branch_id ?? null;
        $userId = auth()->id() ?: 1;

        $request->validate([
            'file_token' => 'required|string',
            'mapping' => 'required|array',
            'options' => 'nullable|array',
        ]);

        try {
            $service = app(\App\Domains\Inventory\Services\ProductImportMapperService::class);
            $result = $service->processImport(
                fileToken: (string)$request->input('file_token'),
                mapping: (array)$request->input('mapping', []),
                options: (array)$request->input('options', []),
                tenantId: $tenantId,
                userId: $userId,
                companyId: $companyId,
                branchId: $branchId
            );

            return response()->json($result);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function export(Request $request)
    {
        $this->authorize('viewAny', Product::class);
        $tenantId = tenant_id() ?? auth()->user()?->tenant_id ?? 1;
        return Excel::download(
            new ProductExport($tenantId, $request->all()),
            'products_export_' . date('Y-m-d_His') . '.xlsx'
        );
    }

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Product::class);
        $products = $this->productRepo->getPaginatedProducts($request->all(), 10);
        $accountsData = $this->productRepo->getAccountsData();

        $tenantId = tenant_id() ?? current_tenant_id() ?? auth()->user()?->tenant_id;
        $productIds = $products->pluck('id')->all();
        $remnantTotals = empty($productIds) ? collect() : \App\Domains\Inventory\Models\InventoryRemnant::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('product_id', $productIds)
            ->whereIn('status', [
                \App\Domains\Inventory\Models\InventoryRemnant::STATUS_AVAILABLE,
                \App\Domains\Inventory\Models\InventoryRemnant::STATUS_PARTIALLY_RESERVED,
                \App\Domains\Inventory\Models\InventoryRemnant::STATUS_FULLY_RESERVED,
                \App\Domains\Inventory\Models\InventoryRemnant::STATUS_PENDING_CONFIRMATION,
            ])
            ->where('current_quantity', '>', 0)
            ->selectRaw('product_id, SUM(current_quantity) as total_qty, SUM(pieces) as total_pieces')
            ->groupBy('product_id')
            ->get()
            ->keyBy('product_id');

        return view('modules.inventory.products.index', array_merge(compact('products', 'remnantTotals'), $accountsData));
    }

    public function create(): View
    {
        $this->authorize('create', Product::class);

        $uoms = $this->uomRepo->getAll();
        $vendors = Vendor::query()->where('status', 'active')->get();
        $warehouses = $this->warehouseRepo->getActive();
        $accountsData = $this->productRepo->getAccountsData();

        return view('modules.inventory.products.create', array_merge(
            compact('uoms', 'vendors', 'warehouses'),
            $accountsData
        ));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', Product::class);
        $tenantId = tenant_id() ?? app(\App\Core\Tenant\TenantContext::class)->id() ?? 1;

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'item_type' => 'required|in:Goods,Service',
            'supplier_method' => 'nullable|in:buy,trade,manufacture',
            'type' => 'required|in:finished_good,semi_finished,raw_material,component,service',
            'variation_type' => 'required|in:Single,Variant',
            'sku' => [
                'nullable',
                'string',
                'max:255',
                function ($attribute, $value, $fail) use ($tenantId, $request) {
                    if ($request->input('variation_type') === 'Single' && empty($value)) {
                        $fail("The SKU field is required for single items.");
                    }
                    if (!empty($value) && Product::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('sku', $value)->exists()) {
                        $fail("The SKU '{$value}' has already been taken.");
                    }
                }
            ],
            'uom_id' => 'nullable|exists:uoms,id',
            'hsn_sac' => 'nullable|string|max:50',
            'gst_rate' => 'nullable|numeric|min:0|max:100',
            'preferred_vendor_id' => 'nullable|exists:vendors,id',
            'selling_price' => 'nullable|numeric|min:0|max:999999999.99',
            'cost_price' => 'nullable|numeric|min:0|max:999999999.99',
            'sales_account' => 'nullable|string|max:255',
            'purchase_account' => 'nullable|string|max:255',
            'inventory_account' => 'nullable|string|max:255',
            'reorder_point' => 'nullable|numeric|min:0|max:999999999.99',
            'minimum_order_qty' => 'nullable|numeric|min:0|max:999999999.99',
            'order_multiple' => 'nullable|numeric|min:0|max:999999999.99',
            'opening_stock' => 'nullable|numeric|min:0|max:999999999.99',
            'opening_stock_rate' => 'nullable|numeric|min:0|max:999999999.99',
            'description' => 'nullable|string',
            'brand' => 'nullable|string|max:255',
            'manufacturer' => 'nullable|string|max:255',
            'mpn' => 'nullable|string|max:255',
            'barcode' => 'nullable|string|max:255',
            'upc' => 'nullable|string|max:255',
            'ean' => 'nullable|string|max:255',
            'isbn' => 'nullable|string|max:255',
            'length' => 'nullable|numeric|min:0',
            'width' => 'nullable|numeric|min:0',
            'height' => 'nullable|numeric|min:0',
            'weight' => 'nullable|numeric|min:0',
            'dimension_unit' => 'nullable|string|in:cm,in,mm,m',
            'weight_unit' => 'nullable|string|in:kg,g,lb,oz',
            'track_serial_number' => 'nullable|boolean',
            'track_batch' => 'nullable|boolean',
            'track_expiry' => 'nullable|boolean',
            'serial_sizing_mode' => 'nullable|string|in:semi_fixed,flexible',
            'qty_per_serial' => 'nullable|numeric|min:0.0001',
            'inventory_valuation_method' => 'nullable|string|in:FIFO,Weighted Average',
            'default_production_model' => 'nullable|string|in:pure_manufacturing,subcontract_complete,subcontract_company_material,hybrid',
            'attributes' => 'nullable|array',
            'attributes.*.name' => 'nullable|string',
            'attributes.*.options' => 'nullable|array',
            'attributes.*.values' => 'nullable|array',
            'variants' => 'nullable|array',
            'variants.*.id' => 'nullable|integer',
            'variants.*.name' => 'nullable|string|max:255',
            'variants.*.sku' => 'nullable|string|max:255',
            'variants.*.attributes' => 'nullable|string|max:255',
            'variants.*.selling_price' => 'nullable|numeric|min:0',
            'variants.*.cost_price' => 'nullable|numeric|min:0',
            'variants.*.opening_stock' => 'nullable|numeric|min:0',
            'variants.*.reorder_point' => 'nullable|numeric|min:0',
            'variants.*.status' => 'nullable|in:active,inactive',
            'variants.*.image' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:5120',
            'variants.*.main_image' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:5120',
            'variants.*.detail_images' => 'nullable|array',
            'variants.*.detail_images.*' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:5120',
            'variants.*.deleted_image_ids' => 'nullable|array',
            'variants.*.deleted_image_ids.*' => 'nullable|integer',
            'variants.*.primary_image_id' => 'nullable|integer',
            'warehouse_stocks' => 'nullable|array',
            'main_image' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:5120',
            'detail_images' => 'nullable|array',
            'detail_images.*' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:5120',
        ]);

        $this->productService->createProduct($validated, $tenantId, $request->all());

        return redirect()->route('inventory.products.index')->with('success', 'Product created successfully.');
    }

    public function show(Product $product): View
    {
        $this->authorize('view', $product);
        $product = $this->productRepo->findWithDetails($product);
        $product->load(['images', 'primaryImage', 'detailImages', 'variants.images', 'variants.primaryImage', 'variants.detailImages']);
        $warehouses = $this->warehouseRepo->getActive();

        $remnants = \App\Domains\Inventory\Models\InventoryRemnant::query()
            ->where('tenant_id', $product->tenant_id)
            ->where('product_id', $product->id)
            ->whereIn('status', [
                \App\Domains\Inventory\Models\InventoryRemnant::STATUS_AVAILABLE,
                \App\Domains\Inventory\Models\InventoryRemnant::STATUS_PARTIALLY_RESERVED,
                \App\Domains\Inventory\Models\InventoryRemnant::STATUS_FULLY_RESERVED,
                \App\Domains\Inventory\Models\InventoryRemnant::STATUS_PENDING_CONFIRMATION,
            ])
            ->where('current_quantity', '>', 0)
            ->with(['warehouse', 'uom', 'sourceOrder'])
            ->latest('id')
            ->get();

        return view('modules.inventory.products.show', compact('product', 'warehouses', 'remnants'));
    }

    public function edit(Product $product): View
    {
        $this->authorize('update', $product);

        $product->load(['uom', 'vendor', 'warehouseStocks', 'variants.warehouseStocks', 'images', 'primaryImage', 'detailImages', 'variants.images', 'variants.primaryImage', 'variants.detailImages']);
        $uoms = $this->uomRepo->getAll();
        $vendors = Vendor::query()->where('status', 'active')->get();
        $warehouses = $this->warehouseRepo->getActive();

        $warehouseStocksMap = $product->warehouseStocks->pluck('quantity', 'warehouse_id')->toArray();
        $warehouseCostsMap = $product->warehouseStocks->pluck('unit_cost', 'warehouse_id')->toArray();
        $accountsData = $this->productRepo->getAccountsData();

        return view('modules.inventory.products.edit', array_merge(
            compact('product', 'uoms', 'vendors', 'warehouses', 'warehouseStocksMap', 'warehouseCostsMap'),
            $accountsData
        ));
    }

    public function update(Request $request, Product $product): RedirectResponse
    {
        $this->authorize('update', $product);
        $tenantId = tenant_id() ?? app(\App\Core\Tenant\TenantContext::class)->id() ?? 1;

        if ($product->stockTransactions()->exists() && $request->filled('inventory_valuation_method')) {
            $existingVal = $product->inventory_valuation_method ?: ($product->valuation_method ?: 'FIFO');
            $requestedVal = $request->input('inventory_valuation_method');
            if (strtolower(str_replace(' ', '_', $existingVal)) !== strtolower(str_replace(' ', '_', $requestedVal))) {
                return back()->withInput()->withErrors([
                    'inventory_valuation_method' => 'Valuation method cannot be changed once stock transactions (GRN/Dispatch/Opening Stock) exist for this product.'
                ]);
            }
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'type' => 'nullable|in:finished_good,semi_finished,raw_material,component,service',
            'supplier_method' => 'nullable|in:buy,trade,manufacture',
            'sku' => [
                'required',
                'string',
                'max:255',
                Rule::unique('products', 'sku')->where(fn($q) => $q->where('tenant_id', $tenantId))->ignore($product->id)
            ],
            'uom_id' => 'nullable|exists:uoms,id',
            'hsn_sac' => 'nullable|string|max:50',
            'gst_rate' => 'nullable|numeric|min:0|max:100',
            'preferred_vendor_id' => 'nullable|exists:vendors,id',
            'selling_price' => 'nullable|numeric|min:0|max:999999999.99',
            'cost_price' => 'nullable|numeric|min:0|max:999999999.99',
            'sales_account' => 'nullable|string|max:255',
            'purchase_account' => 'nullable|string|max:255',
            'inventory_account' => 'nullable|string|max:255',
            'reorder_point' => 'nullable|numeric|min:0|max:999999999.99',
            'minimum_order_qty' => 'nullable|numeric|min:0|max:999999999.99',
            'order_multiple' => 'nullable|numeric|min:0|max:999999999.99',
            'description' => 'nullable|string',
            'brand' => 'nullable|string|max:255',
            'manufacturer' => 'nullable|string|max:255',
            'mpn' => 'nullable|string|max:255',
            'barcode' => 'nullable|string|max:255',
            'upc' => 'nullable|string|max:255',
            'ean' => 'nullable|string|max:255',
            'isbn' => 'nullable|string|max:255',
            'length' => 'nullable|numeric|min:0',
            'width' => 'nullable|numeric|min:0',
            'height' => 'nullable|numeric|min:0',
            'weight' => 'nullable|numeric|min:0',
            'dimension_unit' => 'nullable|string|in:cm,in,mm,m',
            'weight_unit' => 'nullable|string|in:kg,g,lb,oz',
            'track_serial_number' => 'nullable|boolean',
            'track_batch' => 'nullable|boolean',
            'track_expiry' => 'nullable|boolean',
            'serial_sizing_mode' => 'nullable|string|in:semi_fixed,flexible',
            'qty_per_serial' => 'nullable|numeric|min:0.0001',
            'inventory_valuation_method' => 'nullable|string|in:FIFO,Weighted Average',
            'default_production_model' => 'nullable|string|in:pure_manufacturing,subcontract_complete,subcontract_company_material,hybrid',
            'warehouse_stocks' => 'nullable|array',
            'attributes' => 'nullable|array',
            'attributes.*.name' => 'nullable|string',
            'attributes.*.options' => 'nullable|array',
            'attributes.*.values' => 'nullable|array',
            'variants' => 'nullable|array',
            'variants.*.id' => 'nullable|integer',
            'variants.*.name' => 'nullable|string|max:255',
            'variants.*.sku' => 'nullable|string|max:255',
            'variants.*.attributes' => 'nullable|string|max:255',
            'variants.*.selling_price' => 'nullable|numeric|min:0',
            'variants.*.cost_price' => 'nullable|numeric|min:0',
            'variants.*.opening_stock' => 'nullable|numeric|min:0',
            'variants.*.reorder_point' => 'nullable|numeric|min:0',
            'variants.*.status' => 'nullable|in:active,inactive',
            'variants.*.image' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:5120',
            'variants.*.main_image' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:5120',
            'variants.*.detail_images' => 'nullable|array',
            'variants.*.detail_images.*' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:5120',
            'variants.*.deleted_image_ids' => 'nullable|array',
            'variants.*.deleted_image_ids.*' => 'nullable|integer',
            'variants.*.primary_image_id' => 'nullable|integer',
            'main_image' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:5120',
            'detail_images' => 'nullable|array',
            'detail_images.*' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:5120',
            'deleted_image_ids' => 'nullable|array',
            'deleted_image_ids.*' => 'nullable|integer',
            'primary_image_id' => 'nullable|integer',
            'status' => 'required|in:active,inactive',
        ]);

        $this->productService->updateProduct($product, $validated, $tenantId, $request->all());

        return redirect()->route('inventory.products.index')->with('success', 'Product updated successfully.');
    }

    public function openingStock(Product $product): View
    {
        $this->authorize('update', $product);

        $product->load(['uom', 'warehouseStocks.warehouse', 'variants.warehouseStocks.warehouse']);
        $warehouses = $this->warehouseRepo->getActive();

        $stockMap = $product->warehouseStocks->keyBy('warehouse_id')->map(fn($ws) => [
            'quantity'  => $ws->quantity,
            'unit_cost' => $ws->unit_cost ? round(convert_from_base((float)$ws->unit_cost), 2) : 0,
        ])->toArray();

        $variantStockMap = [];
        foreach ($product->variants as $variant) {
            $variantStockMap[$variant->id] = $variant->warehouseStocks->keyBy('warehouse_id')->map(fn($ws) => [
                'quantity'  => $ws->quantity,
                'unit_cost' => $ws->unit_cost ? round(convert_from_base((float)$ws->unit_cost), 2) : 0,
            ])->toArray();
        }

        return view('modules.inventory.products.opening-stock', compact('product', 'warehouses', 'stockMap', 'variantStockMap'));
    }

    public function saveOpeningStock(Request $request, Product $product): RedirectResponse
    {
        $this->authorize('update', $product);
        $tenantId = tenant_id() ?? app(\App\Core\Tenant\TenantContext::class)->id() ?? 1;

        $request->validate([
            'warehouse_stocks'                  => 'nullable|array',
            'warehouse_stocks.*.quantity'       => 'nullable|numeric|min:0',
            'warehouse_stocks.*.unit_cost'      => 'nullable|numeric|min:0',
            'warehouse_stocks.*.batch_number'   => 'nullable|string',
            'warehouse_stocks.*.serial_numbers' => 'nullable|string',
            'variant_stocks'                    => 'nullable|array',
            'variant_stocks.*.*.quantity'       => 'nullable|numeric|min:0',
            'variant_stocks.*.*.unit_cost'      => 'nullable|numeric|min:0',
            'variant_stocks.*.*.batch_number'   => 'nullable|string',
            'variant_stocks.*.*.serial_numbers' => 'nullable|string',
        ]);

        $this->productService->saveOpeningStock($product, $request->all(), $tenantId);

        return redirect()->route('inventory.products.show', $product)->with('success', 'Opening stock updated successfully.');
    }

    public function destroy(Product $product): RedirectResponse
    {
        $this->authorize('delete', $product);
        $this->productRepo->delete($product);

        return redirect()->route('inventory.products.index')->with('success', 'Product deleted successfully.');
    }

    public function quickCreate(Request $request): JsonResponse
    {
        $this->authorize('create', Product::class);
        $tenantId = tenant_id() ?? app(\App\Core\Tenant\TenantContext::class)->id() ?? 1;

        $defaultUomId = $request->input('uom_id') ?? \App\Domains\Inventory\Models\Uom::where('tenant_id', $tenantId)->value('id');
        $request->merge([
            'supplier_method' => $request->input('supplier_method', 'buy'),
            'uom_id' => $defaultUomId,
            'inventory_valuation_method' => $request->input('inventory_valuation_method', 'FIFO'),
        ]);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'sku' => [
                'required',
                'string',
                'max:255',
                function ($attribute, $value, $fail) use ($tenantId) {
                    if (Product::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('sku', $value)->exists()) {
                        $fail("The SKU '{$value}' has already been taken.");
                    }
                }
            ],
            'type' => 'required|in:finished_good,semi_finished,raw_material,component,service',
            'supplier_method' => 'required|in:buy,trade,manufacture',
            'uom_id' => 'required|exists:uoms,id',
            'inventory_valuation_method' => 'required|in:FIFO,Weighted Average',
            'unit_cost' => 'nullable|numeric|min:0',
            'selling_price' => 'nullable|numeric|min:0',
            'sales_account' => 'nullable|string|max:255',
            'purchase_account' => 'nullable|string|max:255',
            'inventory_account' => 'nullable|string|max:255',
            'preferred_vendor_id' => 'nullable|exists:vendors,id',
        ]);

        $product = $this->productService->quickCreateProduct($validated, $tenantId);

        return response()->json([
            'id'   => $product->id,
            'name' => $product->name,
            'type' => $product->type,
        ]);
    }

    /**
     * Global paginated AJAX product search for Select2 infinite-scroll dropdowns
     * across Inventory, Purchase, Sales, CRM, and Visitor Management.
     */
    public function ajaxSearch(Request $request): JsonResponse
    {
        $tenantId = current_tenant_id() ?? tenant_id() ?? auth()->user()?->tenant_id;
        if (!$tenantId) {
            return response()->json(['results' => [], 'pagination' => ['more' => false]], 403);
        }

        $term = trim((string) ($request->input('q', $request->input('term', ''))));
        $perPage = max(10, min(100, (int) $request->input('per_page', 100)));

        $query = Product::query()
            ->where('tenant_id', $tenantId)
            ->sellable()
            ->with('uom:id,name,code');

        if (!$request->boolean('include_inactive')) {
            $query->where('status', 'active');
        }
        if ($request->boolean('track_serial')) {
            $query->where('track_serial_number', true);
        }
        if ($request->boolean('track_batch')) {
            $query->where('track_batch', true);
        }
        if ($request->filled('item_type')) {
            $query->where('item_type', $request->input('item_type'));
        }

        if ($term !== '') {
            $query->where(function ($q) use ($term) {
                $q->where('name', 'like', "%{$term}%")
                  ->orWhere('sku', 'like', "%{$term}%")
                  ->orWhere('barcode', 'like', "%{$term}%")
                  ->orWhere('hsn_sac', 'like', "%{$term}%");
            });
        }

        $paginator = $query->orderBy('name')
            ->select([
                'id', 'name', 'sku', 'barcode', 'hsn_sac', 'gst_rate',
                'selling_price', 'cost_price', 'uom_id', 'item_type',
                'preferred_vendor_id', 'track_serial_number', 'track_batch',
            ])
            ->simplePaginate($perPage);

        $results = $paginator->getCollection()->map(function (Product $p) {
            $label = $p->sku ? "{$p->name} ({$p->sku})" : $p->name;
            return [
                'id'                  => $p->id,
                'text'                => $label,
                'name'                => $p->name,
                'sku'                 => $p->sku ?? '',
                'hsn_sac'             => $p->hsn_sac ?? '',
                'gst_rate'            => (float) ($p->gst_rate ?? 0),
                'selling_price'       => (float) ($p->selling_price ?? 0),
                'cost_price'          => (float) ($p->cost_price ?? 0),
                'uom_id'              => $p->uom_id,
                'uom_name'            => $p->uom?->name ?? $p->uom?->code ?? 'PCS',
                'uom_code'            => $p->uom?->code ?? 'PCS',
                'preferred_vendor_id' => $p->preferred_vendor_id,
                'track_serial_number' => (bool) $p->track_serial_number,
                'track_batch'         => (bool) $p->track_batch,
            ];
        })->values();

        return response()->json([
            'results'    => $results,
            'pagination' => [
                'more' => $paginator->hasMorePages(),
            ],
        ]);
    }

    public function barcodeLookup(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Product::class);

        $tenantId = current_tenant_id() ?? tenant_id() ?? 1;
        $code = trim($request->input('code', ''));

        if (empty($code)) {
            return response()->json(['success' => false, 'message' => 'No barcode provided'], 400);
        }

        // Extract embedded @warehouse_id if barcode was printed with specific warehouse
        $embeddedWhId = null;
        if (str_contains($code, '@')) {
            $parts = explode('@', $code, 2);
            $code = trim($parts[0]);
            $embeddedWhId = trim($parts[1] ?? '');
        }

        $isSerial = false;
        $serialNumber = null;
        $snRecord = null;

        // 1. Try finding product directly by barcode, sku, id, or name
        $product = Product::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where(function($q) use ($code) {
                $q->where('barcode', $code)
                  ->orWhere('sku', $code)
                  ->orWhere('id', $code)
                  ->orWhere('name', 'LIKE', "%{$code}%");
            })
            ->sellable()
            ->first();

        // 2. If not found directly, check SerialNumber table by exact serial_number string
        if (!$product) {
            $snRecord = SerialNumber::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('serial_number', $code)
                ->with(['product', 'warehouse'])
                ->first();

            if (!$snRecord) {
                // Case-insensitive fallback, still tenant-scoped
                $snRecord = SerialNumber::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('serial_number', 'LIKE', $code)
                    ->with(['product', 'warehouse'])
                    ->first();
            }

            if ($snRecord && $snRecord->product) {
                $product = $snRecord->product;
                $isSerial = true;
                $serialNumber = $snRecord->serial_number;
            }
        }

        // 3. Fallback: If code is formatted as SKU-XXXX / PROD-XXXX / LAP123-1001
        if (!$product && str_contains($code, '-')) {
            $parts = explode('-', $code);
            $possibleSku = trim($parts[0]);
            if (!empty($possibleSku)) {
                $possibleProduct = Product::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where(function($q) use ($possibleSku) {
                        $q->where('sku', $possibleSku)
                          ->orWhere('barcode', $possibleSku);
                    })
                    ->where('track_serial_number', true)
                    ->sellable()
                    ->first();

                if ($possibleProduct) {
                    $product = $possibleProduct;
                    $isSerial = true;
                    $serialNumber = $code;
                }
            }
        }

        if (!$product) {
            return response()->json(['success' => false, 'message' => 'Product or Serial Number not found for code: ' . $code], 404);
        }

        // 4. Resolve Warehouse: Embedded WH ID > Serial WH ID > Default WH ID
        $warehouseId = null;
        $warehouseName = null;

        if (!empty($embeddedWhId)) {
            $whObj = Warehouse::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', $embeddedWhId)
                ->first();
            if ($whObj) {
                $warehouseId = $whObj->id;
                $warehouseName = $whObj->name;
            }
        }

        if (!$warehouseId && $snRecord && $snRecord->warehouse_id) {
            $warehouseId = $snRecord->warehouse_id;
            $warehouseName = $snRecord->warehouse?->name;
        }

        if (!$warehouseId) {
            $defaultWh = Warehouse::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('is_default', true)
                ->first() ?? Warehouse::withoutGlobalScopes()->where('tenant_id', $tenantId)->first();

            if ($defaultWh) {
                $warehouseId = $defaultWh->id;
                $warehouseName = $defaultWh->name;
            }
        }

        return response()->json([
            'success' => true,
            'is_serial' => $isSerial,
            'serial_number' => $serialNumber,
            'warehouse_id' => $warehouseId,
            'warehouse_name' => $warehouseName,
            'product' => [
                'id' => $product->id,
                'name' => $product->name,
                'sku' => $product->sku,
                'barcode' => $product->barcode,
                'track_serial_number' => (bool)$product->track_serial_number,
                'track_batch' => (bool)$product->track_batch,
                'selling_price' => round(convert_from_base((float)($product->selling_price ?: $product->unit_cost)), 2),
                'cost_price' => round(convert_from_base((float)($product->cost_price ?: $product->unit_cost)), 2),
                'unit_cost' => round(convert_from_base((float)$product->unit_cost), 2),
                'gst_rate' => (float)$product->gst_rate,
                'hsn_sac' => $product->hsn_sac,
                'uom' => $product->uom?->name ?? 'Pcs',
                'total_stock' => $product->total_stock,
            ]
        ]);
    }

    public function stockCheck(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Product::class);

        $tenantId = current_tenant_id() ?? tenant_id() ?? 1;
        $productId = $request->input('product_id');
        $warehouseId = $request->input('warehouse_id');
        $mrItemId = $request->input('material_requirement_item_id');
        $invoiceItemId = $request->input('invoice_item_id');
        $salesOrderId = $request->input('sales_order_id');

        if (!$productId || !$warehouseId) {
            return response()->json(['success' => false, 'message' => 'Missing product or warehouse ID'], 400);
        }

        $stock = \App\Domains\Inventory\Models\ProductWarehouseStock::where('tenant_id', $tenantId)
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->first();

        $physicalQty = $stock ? (float)$stock->quantity : 0.0;
        $reservedQty = $stock ? (float)$stock->reserved_qty : 0.0;
        $availableQty = $stock ? (float)$stock->available_qty : 0.0;

        $itemReservedQty = 0;
        $mrItem = null;
        if ($mrItemId) {
            $mrItem = \App\Domains\Sales\Models\MaterialRequirementItem::find($mrItemId);
        }
        if (!$mrItem && $invoiceItemId) {
            $invItem = \App\Domains\Sales\Models\InvoiceItem::with('invoice')->find($invoiceItemId);
            if ($invItem) {
                if (!empty($invItem->material_requirement_item_id)) {
                    $mrItem = \App\Domains\Sales\Models\MaterialRequirementItem::find($invItem->material_requirement_item_id);
                } elseif (!empty($invItem->sales_order_item_id)) {
                    $mrItem = \App\Domains\Sales\Models\MaterialRequirementItem::where('sales_order_item_id', $invItem->sales_order_item_id)->first();
                } elseif (!empty($invItem->invoice?->sales_order_id)) {
                    $mrItem = \App\Domains\Sales\Models\MaterialRequirementItem::whereHas('materialRequirement', function($q) use ($invItem) {
                        $q->where('sales_order_id', $invItem->invoice->sales_order_id);
                    })->where('product_id', $productId)->first();
                }
            }
        }
        if (!$mrItem && $salesOrderId) {
            $mrItem = \App\Domains\Sales\Models\MaterialRequirementItem::whereHas('materialRequirement', function($q) use ($salesOrderId) {
                $q->where('sales_order_id', $salesOrderId);
            })->where('product_id', $productId)->first();
        }

        if ($mrItem) {
            $res = \App\Domains\Inventory\Models\StockReservation::where('tenant_id', $tenantId)
                ->where('product_id', $productId)
                ->where('warehouse_id', $warehouseId)
                ->where(function($q) use ($mrItem, $salesOrderId) {
                    $q->where(function($q2) use ($mrItem) {
                        $q2->whereIn('reference_type', ['DeliveryOrder', 'MaterialRequirement', 'SalesOrder', 'DispatchOrder'])
                           ->where('reference_id', $mrItem->material_requirement_id);
                    })->orWhere('reference_item_id', $mrItem->id);

                    if ($salesOrderId) {
                        $q->orWhere(function($sq) use ($salesOrderId) {
                            $sq->where('reference_type', 'SalesOrder')->where('reference_id', $salesOrderId);
                        })->orWhere(function($sq) use ($salesOrderId) {
                            $sq->where('reference_type', 'DispatchOrder')->whereIn('reference_id', function($sub) use ($salesOrderId) {
                                $sub->select('id')->from('dispatch_orders')->where('sales_order_id', $salesOrderId);
                            });
                        });
                    }
                })
                ->where('status', 'Active')
                ->sum('reserved_qty');

            $itemReservedQty = (float)$res;

            if ($itemReservedQty <= 0 && (int)($mrItem->warehouse_id ?: 1) === (int)$warehouseId) {
                $itemReservedQty = (float)$mrItem->quantity_reserved;
            }
        }

        $product = Product::where('tenant_id', $tenantId)->find($productId);

        $availableBatches = [];
        if ($product && $product->track_batch) {
            $availableBatches = \App\Domains\Inventory\Models\Batch::where('tenant_id', $tenantId)
                ->where('product_id', $productId)
                ->where('warehouse_id', $warehouseId)
                ->where('available_qty', '>', 0)
                ->orderBy('expiry_date', 'asc')
                ->get(['id', 'batch_number', 'available_qty', 'expiry_date'])
                ->map(function ($b) {
                    return [
                        'id' => $b->id,
                        'batch_number' => $b->batch_number,
                        'available_qty' => (float)$b->available_qty,
                        'expiry_date' => $b->expiry_date ? $b->expiry_date->format('d M Y') : null,
                    ];
                });
        }

        $serialsQuery = \App\Domains\Inventory\Models\SerialNumber::where('tenant_id', $tenantId)
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->where('status', 'Available');

        $totalSerials = $serialsQuery->count();
        $availableSerials = (clone $serialsQuery)
            ->orderBy('id', 'asc')
            ->limit(20)
            ->pluck('serial_number')
            ->all();

        return response()->json([
            'success' => true,
            'physical_qty' => $physicalQty,
            'reserved_qty' => $reservedQty,
            'item_reserved_qty' => $itemReservedQty,
            'available_qty' => $availableQty,
            'track_serial_number' => (bool)($product?->track_serial_number),
            'track_batch' => (bool)($product?->track_batch),
            'available_batches' => $availableBatches,
            'available_serials' => $availableSerials,
            'serials_total' => $totalSerials,
            'serials_has_more' => $totalSerials > 20,
        ]);
    }

    /**
     * AJAX endpoint to fetch paginated available serial numbers (20 at a time with infinite scroll)
     */
    public function availableSerials(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Product::class);

        $tenantId = current_tenant_id() ?? tenant_id() ?? 1;
        $productId = $request->input('product_id');
        $warehouseId = $request->input('warehouse_id');
        $batchId = $request->input('batch_id');
        $search = trim((string)$request->input('search', ''));
        $page = max(1, (int)$request->input('page', 1));
        $perPage = max(1, min(100, (int)$request->input('per_page', 20)));

        if (!$productId || !$warehouseId) {
            return response()->json(['success' => false, 'message' => 'Missing product or warehouse ID'], 400);
        }

        $query = \App\Domains\Inventory\Models\SerialNumber::where('tenant_id', $tenantId)
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->where('status', 'Available');

        if (!empty($batchId)) {
            $query->where('batch_id', $batchId);
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('serial_number', 'LIKE', "%{$search}%");
            });
        }

        $total = $query->count();
        $serials = $query->orderBy('id', 'asc')
            ->skip(($page - 1) * $perPage)
            ->take($perPage)
            ->pluck('serial_number')
            ->all();

        return response()->json([
            'success' => true,
            'serials' => $serials,
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'has_more' => ($page * $perPage) < $total,
        ]);
    }

    /**
     * AJAX endpoint to compute next available serial sequence number for auto-generation
     */
    public function nextSerialSequence(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Product::class);

        $tenantId = current_tenant_id() ?? tenant_id() ?? 1;
        $productId = $request->input('product_id');
        $prefix = (string)$request->input('prefix', '');

        $product = Product::withoutGlobalScopes()->where('tenant_id', $tenantId)->find($productId);
        if (empty($prefix) && $product) {
            $prefix = ($product->sku ?: 'SN') . '-';
        }

        $serials = \App\Domains\Inventory\Models\SerialNumber::where('tenant_id', $tenantId)
            ->where('product_id', $productId)
            ->pluck('serial_number');

        $maxNum = 1000;
        foreach ($serials as $sn) {
            if (!empty($prefix) && str_starts_with($sn, $prefix)) {
                $rest = substr($sn, strlen($prefix));
                if (preg_match('/^([0-9]+)$/', $rest, $m)) {
                    $val = (int)$m[1];
                    if ($val > $maxNum) $maxNum = $val;
                }
            } else if (preg_match('/(?:^|[^0-9])([0-9]+)$/', $sn, $m)) {
                $val = (int)$m[1];
                if ($val > $maxNum) $maxNum = $val;
            }
        }

        return response()->json([
            'success' => true,
            'next_number' => $maxNum + 1,
            'prefix' => $prefix,
        ]);
    }

    public function toggleStatus(Request $request, Product $product): RedirectResponse
    {
        $this->authorize('update', $product);

        if ($request->filled('status')) {
            $newStatus = in_array(strtolower((string)$request->input('status')), ['active', 'inactive'], true)
                ? strtolower((string)$request->input('status'))
                : 'active';
        } else {
            $newStatus = strtolower((string)$product->status) === 'active' ? 'inactive' : 'active';
        }

        $product->update(['status' => $newStatus]);

        $statusLabel = ucfirst($newStatus);

        return redirect()
            ->back()
            ->with('success', "Item '{$product->name}' marked as {$statusLabel} successfully.");
    }
}
