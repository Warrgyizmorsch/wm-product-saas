<?php

namespace App\Domains\Purchase\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Domains\Purchase\Models\PurchaseOrder;
use App\Domains\Purchase\Models\PurchaseOrderItem;
use App\Domains\Purchase\Models\GoodsReceiptNote;
use App\Domains\Purchase\Models\GoodsReceiptNoteItem;
use App\Domains\Purchase\Models\VendorBill;
use App\Domains\Purchase\Models\VendorBillItem;
use App\Domains\Inventory\Models\Vendor;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\Warehouse;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PurchaseOrderApiController extends Controller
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
     * GET /api/purchase/orders/meta
     */
    public function meta(): JsonResponse
    {
        $this->authorize('viewAny', PurchaseOrder::class);
        [$tenantId] = $this->resolveTenantContext();

        $vendors    = Vendor::where('tenant_id', $tenantId)->where('status', 'active')->orderBy('name')->get(['id', 'name', 'company_name', 'email', 'phone', 'gstin']);
        $products   = Product::where('tenant_id', $tenantId)->orderBy('name')->get(['id', 'name', 'sku', 'cost_price', 'unit_cost', 'gst_rate']);
        $warehouses = Warehouse::where('tenant_id', $tenantId)->orderBy('name')->get(['id', 'name', 'code']);

        return response()->json([
            'success' => true,
            'data'    => [
                'statuses'       => ['Draft', 'Approved', 'Completed', 'Cancelled'],
                'discount_types' => ['without_discount', 'order_wise', 'item_wise'],
                'tax_types'      => ['without_tax', 'item_wise_tax', 'order_wise_tax'],
                'gst_types'      => ['cgst_sgst', 'igst'],
                'freight_terms'  => ['to_pay', 'to_be_billed', 'prepaid', 'customer_pickup'],
                'vendors'        => $vendors,
                'products'       => $products,
                'warehouses'     => $warehouses,
            ],
        ]);
    }

    /**
     * GET /api/purchase/orders
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', PurchaseOrder::class);
        [$tenantId] = $this->resolveTenantContext();

        $query = PurchaseOrder::query()
            ->where('tenant_id', $tenantId)
            ->with(['vendor:id,name,company_name,email,phone', 'creator:id,name']);

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('purchase_order_number', 'like', "%{$search}%")
                  ->orWhere('reference', 'like', "%{$search}%")
                  ->orWhereHas('vendor', function ($vq) use ($search) {
                      $vq->where('name', 'like', "%{$search}%")
                         ->orWhere('company_name', 'like', "%{$search}%");
                  });
            });
        }

        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }
        if ($vendorId = $request->input('vendor_id')) {
            $query->where('vendor_id', $vendorId);
        }
        if ($fromDate = $request->input('from_date')) {
            $query->whereDate('date', '>=', $fromDate);
        }
        if ($toDate = $request->input('to_date')) {
            $query->whereDate('date', '<=', $toDate);
        }

        if ($request->boolean('trashed_only')) {
            $query->onlyTrashed();
        }

        $sortBy  = $request->input('sort_by', 'id');
        $sortDir = strtolower($request->input('sort_direction', 'desc')) === 'asc' ? 'asc' : 'desc';
        $allowedSorts = ['id', 'purchase_order_number', 'date', 'delivery_date', 'status', 'grand_total', 'created_at'];
        if (in_array($sortBy, $allowedSorts, true)) {
            $query->orderBy($sortBy, $sortDir);
        } else {
            $query->orderBy('id', 'desc');
        }

        $perPage = min((int)$request->input('per_page', 15), 100);
        $orders  = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'data'    => \App\Domains\Purchase\Resources\Api\PurchaseOrderListResource::collection($orders->items())->resolve($request),
            'meta'    => [
                'current_page' => $orders->currentPage(),
                'last_page'    => $orders->lastPage(),
                'per_page'     => $orders->perPage(),
                'total'        => $orders->total(),
            ],
        ]);
    }

    /**
     * POST /api/purchase/orders
     */
    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', PurchaseOrder::class);

        [$tenantId, $companyId, $branchId] = $this->resolveTenantContext();

        // Same field names and enums as the web form (PurchaseOrderController::store),
        // so one payload works on both and PurchaseOrderService does the maths.
        $own = fn (string $table) => Rule::exists($table, 'id')->where('tenant_id', $tenantId);
        $max = 'max:99999999999.9999';

        $validator = Validator::make($request->all(), [
            'vendor_id'                  => ['required', 'integer', $own('vendors')],
            'date'                       => ['nullable', 'date'],
            'po_date'                    => ['nullable', 'date'],
            'delivery_date'              => ['nullable', 'date'],
            'expected_delivery_date'     => ['nullable', 'date'],
            'location'                   => ['nullable', 'string'],
            'reference'                  => ['nullable', 'string', 'max:100'],
            'supplier_quotation_number'  => ['nullable', 'string', 'max:100'],
            'purchase_requisition_id'    => ['nullable', 'integer', $own('purchase_requisitions')],
            'discount_type'              => ['nullable', 'in:without_discount,order_wise,item_wise'],
            'tax_type'                   => ['nullable', 'in:without_tax,item_wise_tax,order_wise_tax'],
            'gst_type'                   => ['nullable', 'in:cgst_sgst,igst'],
            'freight_terms'              => ['nullable', 'in:to_pay,to_be_billed,prepaid,customer_pickup'],
            'freight_amount'             => ['nullable', 'numeric', 'min:0', $max],
            'discount_amount'            => ['nullable', 'numeric', 'min:0', $max],
            'tax_amount'                 => ['nullable', 'numeric', 'min:0', $max],
            'cgst_amount'                => ['nullable', 'numeric', 'min:0', $max],
            'sgst_amount'                => ['nullable', 'numeric', 'min:0', $max],
            'igst_amount'                => ['nullable', 'numeric', 'min:0', $max],
            'notes'                      => ['nullable', 'string'],
            'items'                      => ['required', 'array', 'min:1'],
            'items.*.line_type'          => ['nullable', 'in:stock,asset,expense'],
            'items.*.product_id'         => ['required_unless:items.*.line_type,asset,expense', 'nullable', 'integer', $own('products')],
            'items.*.description'        => ['required_without:items.*.product_id', 'nullable', 'string', 'max:255'],
            'items.*.asset_category_id'  => ['required_if:items.*.line_type,asset', 'nullable', 'integer',
                Rule::exists('asset_categories', 'id')->where('company_id', $companyId)],
            'items.*.chart_of_account_id' => ['required_if:items.*.line_type,expense', 'nullable', 'integer', $own('chart_of_accounts')],
            'items.*.warehouse_id'       => ['nullable', 'integer', $own('warehouses')],
            'items.*.quantity'           => ['required', 'numeric', 'min:0.0001', $max],
            'items.*.unit_price'         => ['required_without:items.*.rate', 'nullable', 'numeric', 'min:0', $max],
            'items.*.rate'               => ['required_without:items.*.unit_price', 'nullable', 'numeric', 'min:0', $max],
            'items.*.discount'           => ['nullable', 'numeric', 'min:0', $max],
            'items.*.discount_percent'   => ['nullable', 'numeric', 'min:0', 'max:100'],
            'items.*.discount_amount'    => ['nullable', 'numeric', 'min:0', $max],
            'items.*.tax_rate'           => ['nullable', 'numeric', 'min:0', 'max:100'],
            'items.*.tax_percent'        => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error',
                'errors'  => $validator->errors(),
            ], 422);
        }

        $validated = $validator->validated();

        $runningSubtotal = 0.0;
        foreach ($validated['items'] as $row) {
            $lineTotal = (float) $row['quantity'] * (float) ($row['unit_price'] ?? $row['rate'] ?? 0);
            $runningSubtotal += $lineTotal;
            if ($lineTotal > 99999999999.9999 || $runningSubtotal > 99999999999.9999) {
                return response()->json([
                    'success' => false,
                    'message' => 'Line or order total exceeds maximum allowed amount (99,999,999,999.9999).',
                ], 422);
            }
        }

        // storeOrder() always creates the PO as Draft; approval goes through the approve endpoint.
        $order = app(\App\Domains\Purchase\Services\PurchaseOrderService::class)
            ->storeOrder($validated + ['company_id' => $companyId, 'branch_id' => $branchId], $tenantId)
            ->load(['items.product', 'vendor']);

        return response()->json([
            'success' => true,
            'message' => 'Purchase Order created successfully',
            'warning' => $order->inter_company_warning,
            'inter_company' => $order->is_inter_company ? [
                'status' => $order->inter_company_status,
                'warning' => $order->inter_company_warning,
                'linked_order_id' => $order->inter_company_linked_order_id,
                'linked_order_number' => $order->inter_company_linked_order_number,
                'target_company_id' => $order->inter_company_target_company_id,
                'target_company_name' => $order->inter_company_target_company_name,
            ] : null,
            'data'    => $order,
        ], 201);
    }

    /**
     * GET /api/purchase/orders/{id}
     */
    public function show(int $id): JsonResponse
    {
        [$tenantId] = $this->resolveTenantContext();

        $order = PurchaseOrder::where('tenant_id', $tenantId)
            ->with([
                'vendor',
                'items.product',
                'goodsReceiptNotes',
                'vendorBills',
                'advancePayments.bankAccount',
            ])
            ->find($id);

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Purchase Order not found',
            ], 404);
        }

        $this->authorize('view', $order);

        $orderData = $order->toArray();
        $orderData['remaining_advance_limit'] = $order->getRemainingAdvanceLimit();
        $orderData['unbilled_advance']        = $order->getUnappliedAdvanceAmount();
        $orderData['total_advance_paid']      = (float)$order->advancePayments->where('status', '!=', 'cancelled')->sum('amount');

        return response()->json([
            'success' => true,
            'data'    => $orderData,
        ]);
    }

    /**
     * PATCH /api/purchase/orders/{id}/status
     */
    public function updateStatus(Request $request, int $id): JsonResponse
    {
        [$tenantId] = $this->resolveTenantContext();
        $order      = PurchaseOrder::where('tenant_id', $tenantId)->find($id);

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Purchase Order not found',
            ], 404);
        }

        if ($request->input('status') === 'Approved') {
            $this->authorize('approve', $order);
        } else {
            $this->authorize('update', $order);
        }

        $validator = Validator::make($request->all(), [
            'status'           => ['required', 'string', 'in:Draft,Approved,Completed,Cancelled'],
            'rejection_reason' => ['nullable', 'string'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error',
                'errors'  => $validator->errors(),
            ], 422);
        }

        $newStatus = (string) $request->input('status');
        $allowedTransitions = [
            'Draft'              => ['Approved', 'Cancelled'],
            'Approved'           => ['Completed', 'Cancelled'],
            'Partially Received' => ['Completed', 'Cancelled'],
            'Received'           => ['Completed'],
            'Completed'          => [],
            'Cancelled'          => [],
        ];

        $validTargets = $allowedTransitions[$order->status] ?? [];
        if (!in_array($newStatus, $validTargets, true)) {
            return response()->json([
                'success' => false,
                'message' => "Cannot transition Purchase Order from '{$order->status}' to '{$newStatus}'.",
            ], 422);
        }

        $order->status = $newStatus;
        if ($order->status === 'Cancelled') {
            $order->rejection_reason = $request->input('rejection_reason');
        } elseif ($order->status === 'Completed') {
            $order->completed_at = now();
        }
        $order->save();

        return response()->json([
            'success' => true,
            'message' => "Purchase order status updated to {$order->status}",
            'data'    => $order,
        ]);
    }

    /**
     * POST /api/purchase/orders/{id}/convert-to-grn
     */
    public function convertToGrn(Request $request, int $id): JsonResponse
    {
        [$tenantId, $companyId, $branchId] = $this->resolveTenantContext();
        $order = PurchaseOrder::where('tenant_id', $tenantId)->with('items')->find($id);

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Purchase Order not found',
            ], 404);
        }

        $this->authorize('view', $order);
        $this->authorize('create', GoodsReceiptNote::class);

        $grnNo = 'GRN-' . strtoupper(bin2hex(random_bytes(4)));

        $targetWhId = $request->input('warehouse_id')
            ?? $order->warehouse_id
            ?? \App\Domains\Inventory\Models\Warehouse::where('tenant_id', $tenantId)->value('id')
            ?? \App\Domains\Inventory\Models\Warehouse::value('id');

        if (!$targetWhId) {
            $defaultWh = \App\Domains\Inventory\Models\Warehouse::create([
                'tenant_id' => $tenantId,
                'name'      => 'Main Warehouse',
                'code'      => 'WH-MAIN-' . rand(100, 999),
                'status'    => 'active',
            ]);
            $targetWhId = $defaultWh->id;
        }

        $grn = DB::transaction(function () use ($order, $grnNo, $tenantId, $companyId, $branchId, $request, $targetWhId) {
            $grnModel = GoodsReceiptNote::create([
                'tenant_id'          => $tenantId,
                'company_id'         => $companyId,
                'branch_id'          => $branchId,
                'purchase_order_id'  => $order->id,
                'vendor_id'          => $order->vendor_id,
                'grn_number'         => $grnNo,
                'received_date'      => $request->input('received_date') ?? $request->input('receipt_date') ?? now()->toDateString(),
                'status'             => 'Received',
                'warehouse_id'       => $targetWhId,
                'challan_number'     => $request->input('challan_number'),
                'challan_date'       => $request->input('challan_date'),
                'notes'              => $request->input('notes'),
            ]);

            foreach ($order->items as $item) {
                GoodsReceiptNoteItem::create([
                    'tenant_id'              => $tenantId,
                    'company_id'             => $companyId,
                    'branch_id'              => $branchId,
                    'goods_receipt_note_id'  => $grnModel->id,
                    'purchase_order_item_id' => $item->id,
                    'product_id'             => $item->product_id,
                    'ordered_qty'            => $item->quantity,
                    'received_qty'           => $item->quantity,
                    'accepted_qty'           => $item->quantity,
                    'rejected_qty'           => 0,
                    'remaining_qty'          => 0,
                    'unit_rate'              => (float)($item->rate ?? $item->unit_price ?? 0),
                    'total_amount'           => (float)($item->quantity * ($item->rate ?? $item->unit_price ?? 0)),
                ]);
            }

            return $grnModel->load(['items.product', 'vendor', 'purchaseOrder']);
        });

        return response()->json([
            'success' => true,
            'message' => 'Goods Receipt Note (GRN) created successfully from Purchase Order',
            'data'    => $grn,
        ], 201);
    }

    /**
     * POST /api/purchase/orders/{id}/convert-to-bill
     */
    public function convertToBill(Request $request, int $id): JsonResponse
    {
        [$tenantId, $companyId, $branchId] = $this->resolveTenantContext();
        $order = PurchaseOrder::where('tenant_id', $tenantId)->with('items')->find($id);

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Purchase Order not found',
            ], 404);
        }

        $this->authorize('view', $order);
        $this->authorize('create', VendorBill::class);

        try {
            app(\App\Domains\Accounting\Services\FiscalPeriodService::class)
                ->assertOpenPeriodForDate(\Carbon\Carbon::parse($request->input('bill_date', now()->toDateString())));
        } catch (\InvalidArgumentException|\DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        $billNo = 'BILL-' . strtoupper(bin2hex(random_bytes(4)));

        $bill = DB::transaction(function () use ($order, $billNo, $tenantId, $companyId, $branchId, $request) {
            $vb = VendorBill::create([
                'tenant_id'             => $tenantId,
                'company_id'            => $companyId,
                'branch_id'             => $branchId,
                'vendor_id'             => $order->vendor_id,
                'purchase_order_id'     => $order->id,
                'bill_number'           => $billNo,
                'vendor_invoice_number' => $request->input('vendor_invoice_no', $order->supplier_quotation_number),
                'bill_date'             => $request->input('bill_date', now()->toDateString()),
                'due_date'              => $request->input('due_date', now()->addDays(30)->toDateString()),
                'status'                => 'Draft',
                'subtotal'              => $order->subtotal ?? 0,
                'tax_amount'            => $order->tax_amount ?? 0,
                'cgst_amount'           => $order->cgst_amount ?? 0,
                'sgst_amount'           => $order->sgst_amount ?? 0,
                'igst_amount'           => $order->igst_amount ?? 0,
                'discount_amount'       => $order->discount_amount ?? 0,
                'grand_total'           => $order->grand_total ?? 0,
                'paid_amount'           => 0,
                'due_amount'            => $order->grand_total ?? 0,
                'notes'                 => $request->input('notes', 'Generated from PO #' . $order->purchase_order_number),
            ]);

            foreach ($order->items as $item) {
                $unitRate = (float) ($item->rate ?? $item->unit_price ?? 0);
                $taxPct = (float) ($item->tax_percent ?? $item->tax_rate ?? 0);
                $lineTotal = (float) ($item->total ?? $item->total_amount ?? (($item->quantity * $unitRate) + ($item->tax_amount ?? 0) - ($item->discount_amount ?? 0)));

                VendorBillItem::create([
                    'tenant_id'      => $tenantId,
                    'company_id'     => $companyId,
                    'branch_id'      => $branchId,
                    'vendor_bill_id' => $vb->id,
                    'product_id'     => $item->product_id,
                    'quantity'       => $item->quantity,
                    'unit_rate'      => $unitRate,
                    'tax_percentage' => $taxPct,
                    'total_amount'   => $lineTotal,
                ]);
            }

            return $vb->load(['items.product', 'vendor']);
        });

        event(new \App\Domains\Purchase\Events\BillPosted($bill));

        return response()->json([
            'success' => true,
            'message' => 'Vendor Bill created successfully from Purchase Order',
            'data'    => $bill->fresh(['items.product', 'vendor']),
        ], 201);
    }

    /**
     * DELETE /api/purchase/orders/{id}
     */
    public function destroy(int $id): JsonResponse
    {
        [$tenantId] = $this->resolveTenantContext();
        $order      = PurchaseOrder::where('tenant_id', $tenantId)->find($id);

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Purchase Order not found',
            ], 404);
        }

        $this->authorize('delete', $order);

        if ($order->goodsReceiptNotes()->exists() || $order->vendorBills()->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot delete Purchase Order because it has linked Goods Receipt Notes or Vendor Bills.',
            ], 422);
        }

        $order->delete();

        return response()->json([
            'success' => true,
            'message' => 'Purchase Order deleted successfully',
        ]);
    }

    /**
     * POST /api/purchase/orders/{id}/restore
     */
    public function restore(int $id): JsonResponse
    {
        [$tenantId] = $this->resolveTenantContext();
        $order      = PurchaseOrder::where('tenant_id', $tenantId)->onlyTrashed()->find($id);

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Purchase Order not found in trash',
            ], 404);
        }

        $this->authorize('delete', $order);

        $order->restore();

        return response()->json([
            'success' => true,
            'message' => 'Purchase Order restored successfully',
            'data'    => $order,
        ]);
    }

    /**
     * POST /api/purchase/orders/{id}/approve
     */
    public function approve(int $id): JsonResponse
    {
        [$tenantId] = $this->resolveTenantContext();
        $order      = PurchaseOrder::where('tenant_id', $tenantId)->find($id);

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Purchase Order not found',
            ], 404);
        }

        $this->authorize('approve', $order);

        if ($order->status !== 'Draft') {
            return response()->json([
                'success' => false,
                'message' => 'Only Draft Purchase Orders can be approved.',
            ], 422);
        }

        $order->update([
            'status'      => 'Approved',
            'approved_by' => auth()->id() ?? 1,
            'approved_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Purchase Order approved successfully.',
            'data'    => $order->fresh(['items.product', 'vendor']),
        ]);
    }

    /**
     * POST /api/purchase/orders/{id}/reject
     */
    public function reject(Request $request, int $id): JsonResponse
    {
        [$tenantId] = $this->resolveTenantContext();
        $order      = PurchaseOrder::where('tenant_id', $tenantId)->find($id);

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Purchase Order not found',
            ], 404);
        }

        $this->authorize('approve', $order);

        if ($order->status !== 'Draft') {
            return response()->json([
                'success' => false,
                'message' => 'Only Draft Purchase Orders can be rejected.',
            ], 422);
        }

        $validator = Validator::make($request->all(), [
            'rejection_reason' => ['required', 'string', 'max:1000'],
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Validation error', 'errors' => $validator->errors()], 422);
        }

        $order->update([
            'status'           => 'Cancelled',
            'rejection_reason' => $request->input('rejection_reason'),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Purchase Order rejected.',
            'data'    => $order,
        ]);
    }

    /**
     * POST /api/purchase/orders/{id}/remind
     */
    public function remind(Request $request, int $id): JsonResponse
    {
        [$tenantId] = $this->resolveTenantContext();
        $order      = PurchaseOrder::where('tenant_id', $tenantId)->find($id);

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Purchase Order not found',
            ], 404);
        }

        $this->authorize('view', $order);

        if ($order->status !== 'Draft') {
            return response()->json([
                'success' => false,
                'message' => 'Reminders can only be sent for pending Draft Purchase Orders.',
            ], 422);
        }

        // Same 15-minute cooldown as the web remind().
        if ($order->last_reminded_at && $order->last_reminded_at->diffInSeconds(now()) < 900) {
            return response()->json([
                'success' => false,
                'message' => 'Reminder already sent recently. Please wait before sending another reminder.',
            ], 429);
        }

        \App\Domains\Purchase\Models\ApprovalReminder::create([
            'tenant_id'       => $tenantId,
            'remindable_type' => get_class($order),
            'remindable_id'   => $order->id,
            'user_id'         => auth()->id() ?? 1,
            'note'            => $request->input('note'),
        ]);

        $order->increment('reminder_count');
        $order->update(['last_reminded_at' => now()]);

        \App\Domains\Purchase\Services\PurchaseNotificationService::notifyOrderReminder($order);

        return response()->json([
            'success' => true,
            'message' => "Reminder successfully recorded for PO #{$order->purchase_order_number}.",
            'data'    => $order,
        ]);
    }

    /**
     * GET /api/purchase/orders/approvals
     */
    public function poApprovals(Request $request): JsonResponse
    {
        $this->authorize('viewAny', PurchaseOrder::class);
        [$tenantId] = $this->resolveTenantContext();

        $query = PurchaseOrder::where('tenant_id', $tenantId)
            ->where('status', 'Draft')
            ->with(['vendor:id,name,company_name', 'creator:id,name', 'items.product:id,name,sku']);

        $perPage = min((int)$request->input('per_page', 15), 100);
        $orders  = $query->orderBy('id', 'desc')->paginate($perPage);

        return response()->json([
            'success' => true,
            'data'    => $orders->items(),
            'meta'    => [
                'current_page' => $orders->currentPage(),
                'last_page'    => $orders->lastPage(),
                'per_page'     => $orders->perPage(),
                'total'        => $orders->total(),
            ],
        ]);
    }

    /**
     * GET /api/purchase/orders/get-requisition-items
     */
    public function getRequisitionItems(Request $request): JsonResponse
    {
        $this->authorize('viewAny', PurchaseOrder::class);
        [$tenantId]    = $this->resolveTenantContext();
        $requisitionId = (int)$request->query('requisition_id');
        $requisition   = \App\Domains\Purchase\Models\PurchaseRequisition::where('tenant_id', $tenantId)
            ->with(['items.product'])
            ->find($requisitionId);

        if (!$requisition) {
            return response()->json(['success' => false, 'message' => 'Requisition not found.'], 404);
        }

        $items = [];
        foreach ($requisition->items as $item) {
            $items[] = [
                'product_id'     => $item->product_id,
                'product_name'   => $item->product->name . ($item->product->sku ? ' (' . $item->product->sku . ')' : ''),
                'quantity'       => (float)$item->quantity,
                'unit_price'     => (float)($item->estimated_cost ?: ($item->product->cost_price ?? 0)),
                'tax_rate'       => (float)($item->product->tax_rate ?? 0),
            ];
        }

        return response()->json([
            'success' => true,
            'data'    => $items,
        ]);
    }

    /**
     * GET /api/purchase/orders/export
     */
    public function export(Request $request)
    {
        $this->authorize('viewAny', PurchaseOrder::class);
        [$tenantId] = $this->resolveTenantContext();

        return \Maatwebsite\Excel\Facades\Excel::download(
            new \App\Exports\PurchaseOrderExport($tenantId, $request->all()),
            'purchase_orders_export_' . date('Y-m-d_His') . '.xlsx'
        );
    }

    /**
     * GET /api/purchase/orders/{id}/download-pdf
     */
    public function downloadPdf(int $id)
    {
        [$tenantId] = $this->resolveTenantContext();
        $order = PurchaseOrder::where('tenant_id', $tenantId)->find($id);

        if (!$order) {
            return response()->json(['success' => false, 'message' => 'Purchase Order not found'], 404);
        }

        $this->authorize('view', $order);

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('modules.purchase.orders.pdf', compact('order'));
        return $pdf->download("PurchaseOrder_{$order->purchase_order_number}.pdf");
    }
}
