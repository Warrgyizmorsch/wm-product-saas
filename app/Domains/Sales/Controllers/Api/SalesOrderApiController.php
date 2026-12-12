<?php

namespace App\Domains\Sales\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Domains\Sales\Models\SalesOrder;
use App\Domains\Sales\Models\SalesOrderItem;
use App\Domains\Sales\Models\Invoice;
use App\Domains\Sales\Models\InvoiceItem;
use App\Domains\Sales\Models\DispatchOrder;
use App\Domains\Sales\Models\DispatchOrderItem;
use App\Domains\CRM\Models\Customer;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\Warehouse;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;

class SalesOrderApiController extends Controller
{
    private function resolveTenantContext(): array
    {
        $user      = auth()->user();
        $tenantId  = $user?->tenant_id  ?? (tenant_id() ?? 1);
        $companyId = company_id() ?? $user?->company_id;
        $branchId  = branch_id() ?? $user?->branch_id;

        return [(int)$tenantId, (int)$companyId, $branchId ? (int)$branchId : null];
    }

    /**
     * GET /api/sales/orders/meta
     */
    public function meta(): JsonResponse
    {
        $this->authorize('viewAny', SalesOrder::class);
        [$tenantId] = $this->resolveTenantContext();

        $customers  = Customer::where('tenant_id', $tenantId)->where('status', 'active')->orderBy('name')->get(['id', 'name', 'company_name', 'email', 'phone', 'gstin']);
        $products   = Product::where('tenant_id', $tenantId)->sellable()->orderBy('name')->get(['id', 'name', 'sku', 'selling_price', 'unit_cost', 'gst_rate']);
        $warehouses = Warehouse::where('tenant_id', $tenantId)->orderBy('name')->get(['id', 'name', 'code']);
        $users      = User::where('tenant_id', $tenantId)->orderBy('name')->get(['id', 'name', 'email']);

        return response()->json([
            'success' => true,
            'data'    => [
                'statuses'       => ['Draft', 'Confirmed', 'Processing', 'Closed', 'Cancelled'],
                'discount_types' => ['fixed', 'percentage'],
                'tax_types'      => ['exclusive', 'inclusive'],
                'gst_types'      => ['cgst_sgst', 'igst', 'none'],
                'freight_terms'  => ['Prepaid', 'To Pay', 'Free on Board (FOB)', 'Cost & Freight (CFR)', 'Ex-Works'],
                'payment_terms'  => ['Immediate', 'Net 15', 'Net 30', 'Net 45', 'Net 60', 'Due on Receipt'],
                'customers'      => $customers,
                'products'       => $products,
                'warehouses'     => $warehouses,
                'sales_persons'  => $users,
            ],
        ]);
    }

    /**
     * GET /api/sales/orders
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', SalesOrder::class);
        [$tenantId] = $this->resolveTenantContext();

        $query = SalesOrder::query()
            ->where('tenant_id', $tenantId)
            ->with(['customer:id,name,company_name,email,phone', 'salesPerson:id,name']);

        // Search
        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('sales_order_number', 'like', "%{$search}%")
                  ->orWhereHas('customer', function ($cq) use ($search) {
                      $cq->where('name', 'like', "%{$search}%")
                         ->orWhere('company_name', 'like', "%{$search}%");
                  });
            });
        }

        // Filters
        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }
        if ($customerId = $request->input('customer_id')) {
            $query->where('customer_id', $customerId);
        }
        if ($salesPersonId = $request->input('sales_person_id')) {
            $query->where('sales_person_id', $salesPersonId);
        }
        if ($fromDate = $request->input('from_date')) {
            $query->whereDate('order_date', '>=', $fromDate);
        }
        if ($toDate = $request->input('to_date')) {
            $query->whereDate('order_date', '<=', $toDate);
        }

        // Trashed filter
        if ($request->boolean('trashed_only')) {
            $query->onlyTrashed();
        }

        // Sorting
        $sortBy  = $request->input('sort_by', 'order_date');
        $sortDir = strtolower($request->input('sort_direction', 'desc')) === 'asc' ? 'asc' : 'desc';
        $allowedSorts = ['id', 'sales_order_number', 'order_date', 'shipment_date', 'status', 'total_amount', 'created_at'];
        if ($sortBy === 'order_date') {
            $query->orderBy('order_date', $sortDir)
                  ->orderBy('sales_order_number', $sortDir === 'asc' ? 'asc' : 'desc')
                  ->orderBy('id', $sortDir === 'asc' ? 'asc' : 'desc');
        } elseif ($sortBy === 'sales_order_number') {
            $query->orderBy('sales_order_number', $sortDir)
                  ->orderBy('order_date', 'desc')
                  ->orderBy('id', $sortDir);
        } elseif (in_array($sortBy, $allowedSorts, true)) {
            $query->orderBy($sortBy, $sortDir)
                  ->orderBy('sales_order_number', 'desc')
                  ->orderBy('id', 'desc');
        } else {
            $query->orderBy('order_date', 'desc')
                  ->orderBy('sales_order_number', 'desc')
                  ->orderBy('id', 'desc');
        }

        $perPage = min((int)$request->input('per_page', 15), 100);
        $orders  = $query->paginate($perPage);

        return $this->paginatedJson($orders);
    }

    /**
     * POST /api/sales/orders
     */
    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', SalesOrder::class);

        $input = $request->all();

        // Support aliases
        if (empty($input['shipment_date']) && !empty($input['delivery_date'])) {
            $input['shipment_date'] = $input['delivery_date'];
        }

        [$tenantId] = $this->resolveTenantContext();

        $validator = Validator::make($input, [
            'customer_id'       => ['required', 'integer', \Illuminate\Validation\Rule::exists('customers', 'id')->where('tenant_id', $tenantId)],
            'quotation_id'      => ['nullable', 'integer', \Illuminate\Validation\Rule::exists('quotations', 'id')->where('tenant_id', $tenantId)],
            'order_date'        => ['required', 'date'],
            'shipment_date'     => ['nullable', 'date'],
            'delivery_date'     => ['nullable', 'date'],
            'warehouse_id'      => ['nullable', 'integer', \Illuminate\Validation\Rule::exists('warehouses', 'id')->where('tenant_id', $tenantId)],
            'status'            => ['nullable', 'string', 'in:Draft,Confirmed,Processing,Closed,Cancelled'],
            'billing_address'   => ['nullable', 'string'],
            'shipping_address'  => ['nullable', 'string'],
            'payment_terms'     => ['nullable', 'string'],
            'sales_person_id'   => ['nullable', 'integer', \Illuminate\Validation\Rule::exists('users', 'id')->where('tenant_id', $tenantId)],
            'discount_type'     => ['nullable', 'in:fixed,percentage'],
            'tax_type'          => ['nullable', 'in:exclusive,inclusive'],
            'gst_type'          => ['nullable', 'in:cgst_sgst,igst,none'],
            'freight_terms'     => ['nullable', 'string'],
            'freight_amount'    => ['nullable', 'numeric'],
            'shipping_charges'  => ['nullable', 'numeric'],
            'adjustment'        => ['nullable', 'numeric'],
            'terms_conditions'  => ['nullable', 'string'],
            'notes'             => ['nullable', 'string'],
            'items'             => ['required', 'array', 'min:1'],
            'items.*.product_id'        => ['nullable', 'integer', \Illuminate\Validation\Rule::exists('products', 'id')->where('tenant_id', $tenantId)],
            'items.*.warehouse_id'      => ['nullable', 'integer', \Illuminate\Validation\Rule::exists('warehouses', 'id')->where('tenant_id', $tenantId)],
            'items.*.item_name'         => ['nullable', 'string', 'max:255'],
            'items.*.quantity'          => ['required', 'numeric', 'min:0.01'],
            'items.*.unit_price'        => ['required', 'numeric', 'min:0'],
            'items.*.tax_rate'          => ['nullable', 'numeric', 'min:0'],
            'items.*.tax_percent'       => ['nullable', 'numeric', 'min:0'],
            'items.*.discount'          => ['nullable', 'numeric', 'min:0'],
            'items.*.discount_percent'  => ['nullable', 'numeric', 'min:0', 'max:100'],
            'items.*.description'       => ['nullable', 'string'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error',
                'errors'  => $validator->errors(),
            ], 422);
        }

        [$tenantId, $companyId, $branchId] = $this->resolveTenantContext();
        $validated = $validator->validated();

        $order = DB::transaction(function () use ($validated, $tenantId, $companyId, $branchId) {
            // Auto generate SO number atomically per tenant
            $seq = \App\Support\TenantSequence::next(
                (int) $tenantId,
                'sales_order:api',
                fn () => \App\Support\TenantSequence::highestSuffix(
                    SalesOrder::withTrashed()
                        ->withoutGlobalScopes()
                        ->where('tenant_id', $tenantId)
                        ->where('sales_order_number', 'like', 'SO-%')
                        ->pluck('sales_order_number')
                )
            );
            $soNumber = 'SO-' . str_pad((string) $seq, 5, '0', STR_PAD_LEFT);
            while (SalesOrder::withTrashed()->withoutGlobalScopes()->where('tenant_id', $tenantId)->where('sales_order_number', $soNumber)->exists()) {
                $seq = \App\Support\TenantSequence::next((int) $tenantId, 'sales_order:api', fn () => $seq);
                $soNumber = 'SO-' . str_pad((string) $seq, 5, '0', STR_PAD_LEFT);
            }

            // Calculate totals
            $subtotal    = 0;
            $totalTax    = 0;
            $itemRecords = [];

            foreach ($validated['items'] as $row) {
                $qty       = (float)$row['quantity'];
                $price     = (float)$row['unit_price'];
                $taxRate   = (float)($row['tax_rate'] ?? ($row['tax_percent'] ?? 0));
                
                $discount = (float)($row['discount'] ?? 0);
                if (empty($discount) && !empty($row['discount_percent'])) {
                    $discount = (($qty * $price) * (float)$row['discount_percent']) / 100;
                }

                $productId = $row['product_id'] ?? null;
                $itemName  = $row['item_name'] ?? null;
                if (empty($itemName) && $productId) {
                    $product  = Product::find($productId);
                    $itemName = $product?->name ?? "Product #{$productId}";
                }
                if (empty($itemName)) {
                    $itemName = 'Item';
                }

                $warehouseId = $row['warehouse_id'] ?? ($validated['warehouse_id'] ?? null);

                $lineSubtotal = max(0, ($qty * $price) - $discount);
                $lineTax      = $lineSubtotal * ($taxRate / 100);
                $lineTotal    = $lineSubtotal + $lineTax;

                $subtotal += $lineSubtotal;
                $totalTax += $lineTax;

                $itemRecords[] = [
                    'tenant_id'    => $tenantId,
                    'company_id'   => $companyId,
                    'branch_id'    => $branchId,
                    'product_id'   => $productId,
                    'warehouse_id' => $warehouseId,
                    'item_name'    => $itemName,
                    'description'  => $row['description'] ?? null,
                    'quantity'     => $qty,
                    'unit_price'   => $price,
                    'tax_rate'     => $taxRate,
                    'discount'     => $discount,
                    'amount'       => $lineTotal,
                ];
            }

            $freight    = (float)($validated['freight_amount'] ?? 0);
            $shipping   = (float)($validated['shipping_charges'] ?? 0);
            $adjustment = (float)($validated['adjustment'] ?? 0);
            $grandTotal = $subtotal + $totalTax + $freight + $shipping + $adjustment;

            $resolvedGstType = $validated['gst_type'] ?? null;
            if (empty($resolvedGstType) && ($validated['tax_type'] ?? '') !== 'without_tax') {
                $resolvedGstType = app(\App\Domains\Sales\Services\SalesOrderService::class)->resolveGstType((int)$validated['customer_id'], $companyId, $tenantId);
            }

            $so = SalesOrder::create([
                'tenant_id'          => $tenantId,
                'company_id'         => $companyId,
                'branch_id'          => $branchId,
                'customer_id'        => $validated['customer_id'],
                'quotation_id'       => $validated['quotation_id'] ?? null,
                'sales_order_number' => $soNumber,
                'order_date'         => $validated['order_date'],
                'shipment_date'      => $validated['shipment_date'] ?? null,
                'status'             => $validated['status'] ?? 'Draft',
                'billing_address'    => $validated['billing_address'] ?? null,
                'shipping_address'   => $validated['shipping_address'] ?? null,
                'payment_terms'      => $validated['payment_terms'] ?? null,
                'sales_person_id'    => $validated['sales_person_id'] ?? null,
                'discount_type'      => $validated['discount_type'] ?? 'fixed',
                'tax_type'           => $validated['tax_type'] ?? 'exclusive',
                'gst_type'           => $resolvedGstType ?? 'cgst_sgst',
                'subtotal'           => $subtotal,
                'tax'                => $totalTax,
                'discount'           => 0,
                'freight_terms'      => $validated['freight_terms'] ?? 'Ex-Works',
                'freight_amount'     => $freight,
                'shipping_charges'   => $shipping,
                'adjustment'         => $adjustment,
                'total_amount'       => $grandTotal,
                'terms_conditions'   => $validated['terms_conditions'] ?? null,
                'notes'              => $validated['notes'] ?? null,
            ]);

            foreach ($itemRecords as $itemData) {
                $itemData['sales_order_id'] = $so->id;
                SalesOrderItem::create($itemData);
            }

            return $so->load(['items.product', 'customer', 'salesPerson']);
        });

        return response()->json([
            'success' => true,
            'message' => 'Sales Order created successfully',
            'data'    => $order,
        ], 201);
    }

    /**
     * GET /api/sales/orders/{id}
     */
    public function show(int $id): JsonResponse
    {
        [$tenantId] = $this->resolveTenantContext();

        $order = SalesOrder::where('tenant_id', $tenantId)
            ->with([
                'customer',
                'salesPerson',
                'items.product',
                'items.warehouse',
                'quotation',
            ])
            ->find($id);

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Sales Order not found',
            ], 404);
        }

        $this->authorize('view', $order);

        $invoices   = Invoice::where('tenant_id', $tenantId)->where('sales_order_id', $id)->get();
        $dispatches = DispatchOrder::where('tenant_id', $tenantId)->where('sales_order_id', $id)->get();

        return response()->json([
            'success' => true,
            'data'    => [
                'order'      => $order,
                'invoices'   => $invoices,
                'dispatches' => $dispatches,
            ],
        ]);
    }

    /**
     * PUT/PATCH /api/sales/orders/{id}
     */
    public function update(Request $request, int $id): JsonResponse
    {
        [$tenantId, $companyId, $branchId] = $this->resolveTenantContext();
        $order = SalesOrder::where('tenant_id', $tenantId)->find($id);
        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Sales Order not found',
            ], 404);
        }

        $this->authorize('update', $order);

        $input = $request->all();

        // Support aliases
        if (empty($input['shipment_date']) && !empty($input['delivery_date'])) {
            $input['shipment_date'] = $input['delivery_date'];
        }

        $validator = Validator::make($input, [
            'customer_id'       => ['sometimes', 'required', 'integer'],
            'order_date'        => ['sometimes', 'required', 'date'],
            'shipment_date'     => ['nullable', 'date'],
            'delivery_date'     => ['nullable', 'date'],
            'warehouse_id'      => ['nullable', 'integer'],
            'status'            => ['nullable', 'string', 'in:Draft,Confirmed,Processing,Closed,Cancelled'],
            'billing_address'   => ['nullable', 'string'],
            'shipping_address'  => ['nullable', 'string'],
            'payment_terms'     => ['nullable', 'string'],
            'sales_person_id'   => ['nullable', 'integer'],
            'discount_type'     => ['nullable', 'in:fixed,percentage'],
            'tax_type'          => ['nullable', 'in:exclusive,inclusive'],
            'gst_type'          => ['nullable', 'in:cgst_sgst,igst,none'],
            'freight_terms'     => ['nullable', 'string'],
            'freight_amount'    => ['nullable', 'numeric'],
            'shipping_charges'  => ['nullable', 'numeric'],
            'adjustment'        => ['nullable', 'numeric'],
            'terms_conditions'  => ['nullable', 'string'],
            'notes'             => ['nullable', 'string'],
            'items'             => ['nullable', 'array'],
            'items.*.product_id'        => ['nullable', 'integer'],
            'items.*.warehouse_id'      => ['nullable', 'integer'],
            'items.*.item_name'         => ['nullable', 'string', 'max:255'],
            'items.*.quantity'          => ['required', 'numeric', 'min:0.01'],
            'items.*.unit_price'        => ['required', 'numeric', 'min:0'],
            'items.*.tax_rate'          => ['nullable', 'numeric', 'min:0'],
            'items.*.tax_percent'       => ['nullable', 'numeric', 'min:0'],
            'items.*.discount'          => ['nullable', 'numeric', 'min:0'],
            'items.*.discount_percent'  => ['nullable', 'numeric', 'min:0', 'max:100'],
            'items.*.description'       => ['nullable', 'string'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error',
                'errors'  => $validator->errors(),
            ], 422);
        }

        $validated = $validator->validated();

        $order = DB::transaction(function () use ($order, $validated, $tenantId, $companyId, $branchId) {
            if (isset($validated['items'])) {
                $subtotal = 0;
                $totalTax = 0;

                SalesOrderItem::where('sales_order_id', $order->id)->delete();

                foreach ($validated['items'] as $row) {
                    $qty       = (float)$row['quantity'];
                    $price     = (float)$row['unit_price'];
                    $taxRate   = (float)($row['tax_rate'] ?? ($row['tax_percent'] ?? 0));
                    
                    $discount = (float)($row['discount'] ?? 0);
                    if (empty($discount) && !empty($row['discount_percent'])) {
                        $discount = (($qty * $price) * (float)$row['discount_percent']) / 100;
                    }

                    $productId = $row['product_id'] ?? null;
                    $itemName  = $row['item_name'] ?? null;
                    if (empty($itemName) && $productId) {
                        $product  = Product::find($productId);
                        $itemName = $product?->name ?? "Product #{$productId}";
                    }
                    if (empty($itemName)) {
                        $itemName = 'Item';
                    }

                    $warehouseId = $row['warehouse_id'] ?? ($validated['warehouse_id'] ?? null);

                    $lineSubtotal = max(0, ($qty * $price) - $discount);
                    $lineTax      = $lineSubtotal * ($taxRate / 100);
                    $lineTotal    = $lineSubtotal + $lineTax;

                    $subtotal += $lineSubtotal;
                    $totalTax += $lineTax;

                    SalesOrderItem::create([
                        'tenant_id'      => $tenantId,
                        'company_id'     => $companyId,
                        'branch_id'      => $branchId,
                        'sales_order_id' => $order->id,
                        'product_id'     => $productId,
                        'warehouse_id'   => $warehouseId,
                        'item_name'      => $itemName,
                        'description'    => $row['description'] ?? null,
                        'quantity'       => $qty,
                        'unit_price'     => $price,
                        'tax_rate'       => $taxRate,
                        'discount'       => $discount,
                        'amount'         => $lineTotal,
                    ]);
                }

                $freight    = (float)($validated['freight_amount'] ?? $order->freight_amount);
                $shipping   = (float)($validated['shipping_charges'] ?? $order->shipping_charges);
                $adjustment = (float)($validated['adjustment'] ?? $order->adjustment);
                $grandTotal = $subtotal + $totalTax + $freight + $shipping + $adjustment;

                $validated['subtotal']     = $subtotal;
                $validated['tax']          = $totalTax;
                $validated['total_amount'] = $grandTotal;
            }

            unset($validated['items']);
            $order->update($validated);

            return $order->fresh()->load(['items.product', 'customer', 'salesPerson']);
        });

        return response()->json([
            'success' => true,
            'message' => 'Sales Order updated successfully',
            'data'    => $order,
        ]);
    }

    /**
     * PATCH /api/sales/orders/{id}/status
     */
    public function updateStatus(Request $request, int $id): JsonResponse
    {
        [$tenantId] = $this->resolveTenantContext();
        $order      = SalesOrder::where('tenant_id', $tenantId)->find($id);

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Sales Order not found',
            ], 404);
        }

        if ($request->input('status') === 'Confirmed') {
            $this->authorize('confirm', $order);
        } elseif (in_array($request->input('status'), ['Cancelled', 'Closed'])) {
            $this->authorize('cancel', $order);
        } else {
            $this->authorize('update', $order);
        }

        $validator = Validator::make($request->all(), [
            'status' => ['required', 'string', 'in:Draft,Confirmed,Processing,Closed,Cancelled'],
            'notes'  => ['nullable', 'string'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error',
                'errors'  => $validator->errors(),
            ], 422);
        }

        $targetStatus = $request->input('status');
        $allowedTransitions = [
            'Draft'      => ['Confirmed', 'Processing', 'Cancelled'],
            'Confirmed'  => ['Processing', 'Closed', 'Cancelled'],
            'Processing' => ['Closed', 'Cancelled'],
            'Closed'     => [],
            'Cancelled'  => [],
        ];

        if ($order->status !== $targetStatus && !in_array($targetStatus, $allowedTransitions[$order->status] ?? [], true)) {
            return response()->json([
                'success' => false,
                'message' => "Cannot transition Sales Order from '{$order->status}' to '{$targetStatus}'.",
            ], 422);
        }

        $order->status = $targetStatus;
        if ($notes = $request->input('notes')) {
            $order->notes = ($order->notes ? $order->notes . "\n" : '') . "[" . now()->toDateTimeString() . "] Status changed to {$order->status}: {$notes}";
        }
        $order->save();

        return response()->json([
            'success' => true,
            'message' => "Sales order status updated to {$order->status}",
            'data'    => $order,
        ]);
    }

    /**
     * POST /api/sales/orders/{id}/convert-to-invoice
     */
    public function convertToInvoice(Request $request, int $id): JsonResponse
    {
        [$tenantId, $companyId, $branchId] = $this->resolveTenantContext();
        $order = SalesOrder::where('tenant_id', $tenantId)->with('items')->find($id);

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Sales Order not found',
            ], 404);
        }

        $this->authorize('view', $order);
        $this->authorize('create', Invoice::class);

        $invoice = DB::transaction(function () use ($order, $tenantId, $companyId, $branchId, $request) {
            $lockedOrder = SalesOrder::where('tenant_id', $tenantId)
                ->with('items')
                ->lockForUpdate()
                ->findOrFail($order->id);

            if ($lockedOrder->status === 'Cancelled') {
                return 'cancelled';
            }

            $existingInvoices = Invoice::where('tenant_id', $tenantId)
                ->where('sales_order_id', $lockedOrder->id)
                ->where('status', '!=', 'Cancelled')
                ->with('items')
                ->get();

            $billableItems = [];
            foreach ($lockedOrder->items as $item) {
                $alreadyInvoiced = (float) $existingInvoices->flatMap->items
                    ->filter(fn ($ii) => $ii->sales_order_item_id
                        ? ((int) $ii->sales_order_item_id === (int) $item->id)
                        : ((int) $ii->product_id === (int) $item->product_id))
                    ->sum('quantity');
                $remaining = max(0.0, (float) $item->quantity - $alreadyInvoiced);
                if ($remaining > 0.0001) {
                    $billableItems[] = ['item' => $item, 'qty' => $remaining];
                }
            }

            if (empty($billableItems)) {
                return null;
            }

            $seq = \App\Support\TenantSequence::next(
                (int) $tenantId,
                'invoice:api',
                fn () => \App\Support\TenantSequence::highestSuffix(
                    Invoice::withoutGlobalScopes()
                        ->where('tenant_id', $tenantId)
                        ->where('invoice_number', 'like', 'INV-%')
                        ->pluck('invoice_number')
                )
            );
            $invoiceNumber = 'INV-' . str_pad((string) $seq, 5, '0', STR_PAD_LEFT);
            while (Invoice::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('invoice_number', $invoiceNumber)->exists()) {
                $seq = \App\Support\TenantSequence::next((int) $tenantId, 'invoice:api', fn () => $seq);
                $invoiceNumber = 'INV-' . str_pad((string) $seq, 5, '0', STR_PAD_LEFT);
            }

            $gstType = $lockedOrder->gst_type ?? 'cgst_sgst';
            $orderTax = (float)($lockedOrder->tax ?? 0);
            $cgstAmt = 0.0;
            $sgstAmt = 0.0;
            $igstAmt = 0.0;
            if ($gstType === 'cgst_sgst') {
                $cgstAmt = round($orderTax / 2, 2);
                $sgstAmt = round($orderTax - $cgstAmt, 2);
            } elseif ($gstType === 'igst') {
                $igstAmt = $orderTax;
            }

            $inv = Invoice::create([
                'tenant_id'        => $tenantId,
                'company_id'       => $companyId,
                'branch_id'        => $branchId,
                'customer_id'      => $lockedOrder->customer_id,
                'sales_order_id'   => $lockedOrder->id,
                'invoice_number'   => $invoiceNumber,
                'invoice_date'     => $request->input('invoice_date', now()->toDateString()),
                'due_date'         => $request->input('due_date', now()->addDays(30)->toDateString()),
                'payment_terms'    => $lockedOrder->payment_terms,
                'status'           => 'Draft',
                'subtotal'         => $lockedOrder->subtotal,
                'tax_amount'       => $lockedOrder->tax,
                'tax_type'         => $lockedOrder->tax_type,
                'discount_type'    => $lockedOrder->discount_type,
                'discount_amount'  => (float)($lockedOrder->discount ?? 0),
                'order_tax_rate'   => $lockedOrder->order_tax_rate,
                'gst_type'         => $gstType,
                'cgst_amount'      => $cgstAmt,
                'sgst_amount'      => $sgstAmt,
                'igst_amount'      => $igstAmt,
                'freight_terms'    => $lockedOrder->freight_terms ?? 'To Pay',
                'freight_amount'   => $lockedOrder->freight_amount,
                'adjustment'       => $lockedOrder->adjustment,
                'total_amount'     => $lockedOrder->total_amount,
                'amount_paid'      => 0,
                'balance_due'      => $lockedOrder->total_amount,
                'notes'            => 'Generated from Sales Order #' . $lockedOrder->sales_order_number,
            ]);

            foreach ($billableItems as $entry) {
                $item = $entry['item'];
                $qty = $entry['qty'];
                $ratio = ((float) $item->quantity > 0) ? ($qty / (float) $item->quantity) : 1.0;

                InvoiceItem::create([
                    'tenant_id'           => $tenantId,
                    'company_id'          => $companyId,
                    'branch_id'           => $branchId,
                    'invoice_id'          => $inv->id,
                    'sales_order_item_id' => $item->id,
                    'product_id'          => $item->product_id,
                    'item_name'           => $item->item_name,
                    'description'         => $item->description,
                    'quantity'            => $qty,
                    'unit_price'          => $item->unit_price,
                    'tax_rate'            => $item->tax_rate,
                    'discount'            => round((float) ($item->discount ?? 0) * $ratio, 2),
                    'amount'              => round((float) ($item->amount ?? 0) * $ratio, 2),
                ]);
            }

            return $inv->load(['items', 'customer']);
        });

        if ($invoice === 'cancelled') {
            return response()->json([
                'success' => false,
                'message' => 'Cannot convert a Cancelled Sales Order to Invoice.',
            ], 422);
        }

        if (!$invoice) {
            return response()->json([
                'success' => false,
                'message' => 'All items on this Sales Order have already been invoiced.',
            ], 422);
        }

        event(new \App\Domains\Sales\Events\InvoicePosted($invoice));

        return response()->json([
            'success' => true,
            'message' => 'Sales Order successfully converted to Invoice',
            'data'    => $invoice->fresh(['items', 'customer']),
        ], 201);
    }

    /**
     * POST /api/sales/orders/{id}/convert-to-dispatch
     */
    public function convertToDispatch(Request $request, int $id): JsonResponse
    {
        [$tenantId, $companyId, $branchId] = $this->resolveTenantContext();
        $order = SalesOrder::where('tenant_id', $tenantId)->with('items')->find($id);

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Sales Order not found',
            ], 404);
        }

        $this->authorize('view', $order);
        $this->authorize('create', DispatchOrder::class);

        if ($order->hasOnlyServices()) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot create dispatch order for service-only Sales Order. Services do not require physical shipping and can be directly converted to Invoice.',
            ], 422);
        }

        $mrs = $order->materialRequirements;
        if ($mrs && $mrs->isNotEmpty()) {
            $isReleased = $mrs->contains(fn($mr) => in_array($mr->status, ['Released', 'Ready', 'Partially Ready', 'Picked', 'Packed', 'Dispatched']));
            if (!$isReleased) {
                return response()->json([
                    'success' => false,
                    'message' => "Cannot create dispatch order: Material Requirement {$mrs->first()->requirement_number} has not been released by Store Incharge yet.",
                ], 422);
            }
        }

        $dispatchNo = 'DO-' . strtoupper(bin2hex(random_bytes(4)));

        $dispatch = DB::transaction(function () use ($order, $dispatchNo, $tenantId, $companyId, $branchId, $request) {
            $do = DispatchOrder::create([
                'tenant_id'        => $tenantId,
                'company_id'       => $companyId,
                'branch_id'        => $branchId,
                'customer_id'      => $order->customer_id,
                'sales_order_id'   => $order->id,
                'dispatch_number'  => $dispatchNo,
                'dispatch_date'    => $request->input('dispatch_date', now()->toDateString()),
                'status'           => 'Draft',
                'carrier'          => $request->input('carrier', $request->input('transporter_name')),
                'tracking_number'  => $request->input('tracking_number'),
                'notes'            => $request->input('notes'),
            ]);

            foreach ($order->items as $item) {
                if ($item->isService()) {
                    continue; // Skip service items from physical dispatch orders
                }

                DispatchOrderItem::create([
                    'tenant_id'           => $tenantId,
                    'company_id'          => $companyId,
                    'branch_id'           => $branchId,
                    'dispatch_order_id'   => $do->id,
                    'sales_order_item_id' => $item->id,
                    'product_id'          => $item->product_id,
                    'warehouse_id'        => $item->warehouse_id,
                    'quantity_ordered'    => $item->quantity,
                    'quantity_dispatched' => 0,
                ]);
            }

            return $do->load(['items.product', 'salesOrder']);
        });

        return response()->json([
            'success' => true,
            'message' => 'Sales Order converted to Dispatch Order / Challan successfully',
            'data'    => $dispatch,
        ], 201);
    }

    /**
     * DELETE /api/sales/orders/{id}
     */
    public function destroy(int $id): JsonResponse
    {
        [$tenantId] = $this->resolveTenantContext();
        $order      = SalesOrder::where('tenant_id', $tenantId)->find($id);

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Sales Order not found',
            ], 404);
        }

        $this->authorize('delete', $order);

        $order->delete();

        return response()->json([
            'success' => true,
            'message' => 'Sales Order deleted successfully',
        ]);
    }

    /**
     * POST /api/sales/orders/{id}/restore
     */
    public function restore(int $id): JsonResponse
    {
        [$tenantId] = $this->resolveTenantContext();
        $order      = SalesOrder::where('tenant_id', $tenantId)->onlyTrashed()->find($id);

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Sales Order not found in trash',
            ], 404);
        }

        $this->authorize('delete', $order);

        $order->restore();

        return response()->json([
            'success' => true,
            'message' => 'Sales Order restored successfully',
            'data'    => $order,
        ]);
    }

    /**
     * POST /api/sales/orders/{id}/confirm
     * Confirm a draft Sales Order and generate Material Requirement if physical items exist.
     */
    public function confirm(int $id): JsonResponse
    {
        [$tenantId] = $this->resolveTenantContext();
        $order = SalesOrder::where('tenant_id', $tenantId)->with('items')->find($id);

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Sales Order not found',
            ], 404);
        }

        $this->authorize('confirm', $order);

        if ($order->status !== 'Draft') {
            return response()->json([
                'success' => false,
                'message' => 'Only Draft Sales Orders can be confirmed.',
            ], 422);
        }

        try {
            app(\App\Domains\Sales\Repositories\SalesOrderRepository::class)->confirmOrder($order);

            return response()->json([
                'success' => true,
                'message' => "Sales Order {$order->sales_order_number} confirmed successfully.",
                'data'    => $order->fresh(['customer', 'items.product', 'materialRequirements']),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * POST /api/sales/orders/{id}/cancel
     * Cancel a Sales Order (with cascading cleanup of open DOs and reservations).
     */
    public function cancel(Request $request, int $id): JsonResponse
    {
        [$tenantId] = $this->resolveTenantContext();
        $order = SalesOrder::where('tenant_id', $tenantId)->find($id);

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Sales Order not found',
            ], 404);
        }

        $authUser = auth()->user();
        $ownerId = $order->sales_person_id
            ?? $order->quotation?->sales_person_id
            ?? $order->customer?->crmAccount?->owner_id;

        if ($authUser && !app(\App\Services\Access\AccessService::class)->allows($authUser, 'sales.orders.view', [
            'tenant_id' => $tenantId,
            'owner_id'  => $ownerId,
        ])) {
            return response()->json(['success' => false, 'message' => 'Unauthorized to view this sales order.'], 403);
        }

        $this->authorize('cancel', $order);

        $reason = $request->input('reason', 'Cancelled via API');

        try {
            app(\App\Domains\Sales\Repositories\SalesOrderRepository::class)->cancelOrder($order, $reason);

            return response()->json([
                'success' => true,
                'message' => "Sales Order {$order->sales_order_number} and associated un-shipped dispatch orders cancelled.",
                'data'    => $order->fresh(['items']),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * POST /api/sales/orders/{id}/short-close
     * Short-Close a Sales Order (cancel remaining open quantities).
     */
    public function shortClose(Request $request, int $id): JsonResponse
    {
        [$tenantId] = $this->resolveTenantContext();
        $order = SalesOrder::where('tenant_id', $tenantId)->find($id);

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Sales Order not found',
            ], 404);
        }

        $authUser = auth()->user();
        $ownerId = $order->sales_person_id
            ?? $order->quotation?->sales_person_id
            ?? $order->customer?->crmAccount?->owner_id;

        if ($authUser && !app(\App\Services\Access\AccessService::class)->allows($authUser, 'sales.orders.view', [
            'tenant_id' => $tenantId,
            'owner_id'  => $ownerId,
        ])) {
            return response()->json(['success' => false, 'message' => 'Unauthorized to view this sales order.'], 403);
        }

        $this->authorize('shortClose', $order);

        $validator = Validator::make($request->all(), [
            'reason' => ['required', 'string', 'max:500'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error',
                'errors'  => $validator->errors(),
            ], 422);
        }

        try {
            app(\App\Domains\Sales\Repositories\SalesOrderRepository::class)->shortCloseOrder($order, $request->input('reason'));

            return response()->json([
                'success' => true,
                'message' => "Sales Order {$order->sales_order_number} has been Short-Closed successfully.",
                'data'    => $order->fresh(['items.product', 'customer']),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * GET /api/sales/orders/export
     */
    public function export(Request $request)
    {
        $this->authorize('viewAny', SalesOrder::class);
        [$tenantId] = $this->resolveTenantContext();

        return \Maatwebsite\Excel\Facades\Excel::download(
            new \App\Exports\SalesOrderExport($tenantId, $request->all()),
            'sales_orders_export_' . date('Y-m-d_His') . '.xlsx'
        );
    }

    /**
     * POST /api/sales/orders/{id}/convert-to-project
     */
    public function convertToProject(Request $request, int $id, \App\Domains\Sales\Services\SalesOrderProjectBridgeService $bridgeService): JsonResponse
    {
        [$tenantId] = $this->resolveTenantContext();
        $order = SalesOrder::where('tenant_id', $tenantId)->find($id);

        if (!$order) {
            return response()->json(['success' => false, 'message' => 'Sales Order not found'], 404);
        }

        $this->authorize('view', $order);
        $this->authorize('create', \App\Domains\Projects\Models\Project::class);

        if (in_array($order->status, ['Draft', 'Cancelled'])) {
            return response()->json([
                'success' => false,
                'message' => 'Draft or Cancelled Sales Orders cannot be converted to a Delivery Project.'
            ], 422);
        }

        if ($order->projects()->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'A Delivery Project has already been created for this Sales Order.'
            ], 422);
        }

        $validator = Validator::make($request->all(), [
            'project_name'   => 'nullable|string|max:255',
            'manager_id'     => ['nullable', 'integer', \Illuminate\Validation\Rule::exists('users', 'id')->where('tenant_id', $tenantId)],
            'start_date'     => 'nullable|date',
            'end_date'       => 'nullable|date|after_or_equal:start_date',
            'budget_amount'  => 'nullable|numeric|min:0',
            'cost_center_id' => ['nullable', 'integer', \Illuminate\Validation\Rule::exists('cost_centers', 'id')->where('tenant_id', $tenantId)],
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Validation error', 'errors' => $validator->errors()], 422);
        }

        $validated = $validator->validated();
        $customData = array_filter([
            'name'           => $validated['project_name'] ?? null,
            'manager_id'     => $validated['manager_id'] ?? null,
            'start_date'     => $validated['start_date'] ?? null,
            'end_date'       => $validated['end_date'] ?? null,
            'budget_amount'  => $validated['budget_amount'] ?? null,
            'cost_center_id' => $validated['cost_center_id'] ?? null,
        ]);

        try {
            $project = $bridgeService->convertSalesOrderToProject($order, $customData);

            return response()->json([
                'success' => true,
                'message' => "Delivery Project {$project->project_code} created successfully from Sales Order {$order->sales_order_number}.",
                'data'    => $project,
            ], 201);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    /**
     * GET /api/sales/orders/{id}/download-pdf
     */
    public function downloadPdf(int $id)
    {
        [$tenantId] = $this->resolveTenantContext();
        $order = SalesOrder::where('tenant_id', $tenantId)->find($id);

        if (!$order) {
            return response()->json(['success' => false, 'message' => 'Sales Order not found'], 404);
        }

        $this->authorize('view', $order);

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('modules.sales.orders.pdf', compact('order'));
        return $pdf->download("SalesOrder_{$order->sales_order_number}.pdf");
    }
}
