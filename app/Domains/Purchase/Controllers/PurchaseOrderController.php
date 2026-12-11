<?php

namespace App\Domains\Purchase\Controllers;

use App\Http\Controllers\Controller;
use App\Domains\Purchase\Models\PurchaseOrder;
use App\Domains\Purchase\Models\PurchaseRequisition;
use App\Domains\Purchase\Repositories\PurchaseOrderRepository;
use App\Domains\Purchase\Services\PurchaseOrderService;
use App\Domains\Accounting\Models\ChartOfAccount;
use App\Domains\HRMS\Models\AssetCategory;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\Vendor;
use App\Domains\Inventory\Models\Warehouse;
use App\Services\InterCompany\InterCompanyService;
use Illuminate\Http\Request;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Exports\PurchaseOrderExport;
use Maatwebsite\Excel\Facades\Excel;

class PurchaseOrderController extends Controller
{
    public function __construct(
        protected PurchaseOrderRepository $orderRepo,
        protected PurchaseOrderService $orderService
    ) {
    }

    public function index(Request $request)
    {
        $this->authorize('viewAny', PurchaseOrder::class);

        $orders = $this->orderRepo->getPaginatedOrders($request->all(), 10);
        return view('modules.purchase.orders.index', compact('orders'));
    }

    /**
     * Export Purchase Orders to Excel with custom columns and active query filters
     */
    public function export(Request $request)
    {
        $this->authorize('viewAny', PurchaseOrder::class);
        $tenantId = tenant_id() ?? auth()->user()?->tenant_id ?? 1;

        return Excel::download(
            new PurchaseOrderExport($tenantId, $request->all()),
            'purchase_orders_export_' . date('Y-m-d_His') . '.xlsx'
        );
    }

    public function poApprovals(Request $request)
    {
        $this->authorize('viewAny', PurchaseOrder::class);

        $orders = $this->orderRepo->getPaginatedOrders(array_merge($request->all(), ['status' => 'Draft']), 15);
        return view('modules.purchase.approvals.po-index', compact('orders'));
    }

    public function poDetailPartial(PurchaseOrder $order)
    {
        $this->authorize('view', $order);

        $order->load(['vendor', 'requisition', 'items.product']);
        return view('modules.purchase.approvals.po-detail-partial', compact('order'));
    }

    public function create(Request $request)
    {
        $this->authorize('create', PurchaseOrder::class);

        $tenantId = require_tenant_id();

        $vendors = Vendor::where('tenant_id', $tenantId)->where('status', 'active')->get();
        $selfCompanyStatuses = app(InterCompanyService::class)->resolveStatusesForCollection($vendors, (int) $tenantId);
        $products = Product::where('tenant_id', $tenantId)->get();
        $warehouses = Warehouse::where('tenant_id', $tenantId)->get();
        $requisitions = PurchaseRequisition::where('tenant_id', $tenantId)->where('status', 'Approved')->get();

        $selectedRequisitionId = $request->input('requisition_id');
        $requisitionItemIds = (array) $request->input('requisition_item_ids', []);
        $prefilledItems = [];

        // If specific PR item IDs were passed (e.g. from Pending PR page or Convert to PO button)
        if (!empty($requisitionItemIds)) {
            $prItems = \App\Domains\Purchase\Models\PurchaseRequisitionItem::where('tenant_id', $tenantId)
                ->whereIn('id', $requisitionItemIds)
                ->with(['product', 'warehouse', 'requisition'])
                ->get();

            $mergedItems = [];
            foreach ($prItems as $prItem) {
                if (!$selectedRequisitionId && $prItem->purchase_requisition_id) {
                    $selectedRequisitionId = $prItem->purchase_requisition_id;
                }

                $alreadyOrderedQty = (float) $prItem->ordered_qty;
                $poOrderedQty = (float) \App\Domains\Purchase\Models\PurchaseOrderItem::where('tenant_id', $tenantId)
                    ->where('product_id', $prItem->product_id)
                    ->whereHas('order', function ($q) use ($prItem) {
                        $q->where('purchase_requisition_id', $prItem->purchase_requisition_id)
                            ->where('status', 'Approved');
                    })
                    ->sum('quantity');

                $alreadyOrderedQty = max($alreadyOrderedQty, $poOrderedQty);
                $pendingQty = max(0.0, (float) $prItem->quantity - $alreadyOrderedQty);
                if ($pendingQty <= 0) {
                    continue;
                }

                $productId = $prItem->product_id;
                $product = $prItem->product;
                $costRate = convert_from_base((float) ($prItem->estimated_cost ?: ($product?->cost_price ?: ($product?->unit_cost ?: 0.00))));

                if (isset($mergedItems[$productId])) {
                    $mergedItems[$productId]['quantity'] += $pendingQty;
                    $mergedItems[$productId]['requisition_item_ids'][] = $prItem->id;
                } else {
                    $mergedItems[$productId] = [
                        'requisition_item_id' => $prItem->id,
                        'requisition_item_ids' => [$prItem->id],
                        'product_id' => $productId,
                        'product_name' => $product?->name ?? 'Product #' . $productId,
                        'quantity' => $pendingQty,
                        'rate' => $costRate,
                        'warehouse_id' => $prItem->warehouse_id,
                    ];
                }
            }
            $prefilledItems = array_values($mergedItems);
        } elseif ($selectedRequisitionId) {
            $prItems = \App\Domains\Purchase\Models\PurchaseRequisitionItem::where('tenant_id', $tenantId)
                ->where('purchase_requisition_id', $selectedRequisitionId)
                ->with(['product', 'warehouse'])
                ->get();

            $mergedItems = [];
            foreach ($prItems as $prItem) {
                $alreadyOrderedQty = (float) $prItem->ordered_qty;
                $poOrderedQty = (float) \App\Domains\Purchase\Models\PurchaseOrderItem::where('tenant_id', $tenantId)
                    ->where('product_id', $prItem->product_id)
                    ->whereHas('order', function ($q) use ($prItem) {
                        $q->where('purchase_requisition_id', $prItem->purchase_requisition_id)
                            ->where('status', 'Approved');
                    })
                    ->sum('quantity');

                $alreadyOrderedQty = max($alreadyOrderedQty, $poOrderedQty);
                $pendingQty = max(0.0, (float) $prItem->quantity - $alreadyOrderedQty);
                if ($pendingQty <= 0) {
                    continue;
                }

                $productId = $prItem->product_id;
                $product = $prItem->product;
                $costRate = convert_from_base((float) ($prItem->estimated_cost ?: ($product?->cost_price ?: ($product?->unit_cost ?: 0.00))));

                if (isset($mergedItems[$productId])) {
                    $mergedItems[$productId]['quantity'] += $pendingQty;
                    $mergedItems[$productId]['requisition_item_ids'][] = $prItem->id;
                } else {
                    $mergedItems[$productId] = [
                        'requisition_item_id' => $prItem->id,
                        'requisition_item_ids' => [$prItem->id],
                        'product_id' => $productId,
                        'product_name' => $product?->name ?? 'Product #' . $productId,
                        'quantity' => $pendingQty,
                        'rate' => $costRate,
                        'warehouse_id' => $prItem->warehouse_id,
                    ];
                }

                $requisitionItemIds[] = $prItem->id;
            }
            $prefilledItems = array_values($mergedItems);
        }

        $prefilledExpectedDate = null;
        if ($selectedRequisitionId) {
            $selectedReq = PurchaseRequisition::find($selectedRequisitionId);
            $prefilledExpectedDate = $selectedReq?->expected_date ? $selectedReq->expected_date->format('Y-m-d') : null;
        }

        $assetCategories = AssetCategory::where('tenant_id', $tenantId)->orderBy('name')->get();
        $expenseAccounts = ChartOfAccount::where('tenant_id', $tenantId)
            ->where('type', ChartOfAccount::TYPE_EXPENSE)
            ->where('is_active', true)
            ->orderBy('code')
            ->get();

        // RFQ Prefill Handling
        $selectedRfqId = $request->input('rfq_id');
        $selectedVendorId = $request->input('vendor_id');
        $prefilledReference = null;
        $prefilledSupplierQuoteNo = null;
        $prefilledNotes = null;

        if ($selectedRfqId) {
            $rfq = \App\Domains\Purchase\Models\PurchaseRfq::where('tenant_id', $tenantId)
                ->with(['items.product', 'rfqVendors.rates'])
                ->find($selectedRfqId);

            if ($rfq) {
                if (!$selectedRequisitionId && $rfq->purchase_requisition_id) {
                    $selectedRequisitionId = $rfq->purchase_requisition_id;
                }

                $prefilledReference = $rfq->rfq_number;

                $rfqVendor = null;
                if ($selectedVendorId) {
                    $rfqVendor = $rfq->rfqVendors->firstWhere('vendor_id', (int) $selectedVendorId);
                } elseif ($rfq->rfqVendors->isNotEmpty()) {
                    $rfqVendor = $rfq->rfqVendors->first();
                    $selectedVendorId = $rfqVendor->vendor_id;
                }

                if ($rfqVendor) {
                    $prefilledSupplierQuoteNo = $rfqVendor->quotation_number;
                    $prefilledNotes = $rfqVendor->terms_conditions;
                    if (!$prefilledExpectedDate && $rfqVendor->delivery_date) {
                        $prefilledExpectedDate = $rfqVendor->delivery_date->format('Y-m-d');
                    } elseif (!$prefilledExpectedDate && $rfqVendor->rates->whereNotNull('delivery_date')->first()) {
                        $prefilledExpectedDate = \Carbon\Carbon::parse($rfqVendor->rates->whereNotNull('delivery_date')->first()->delivery_date)->format('Y-m-d');
                    }
                }

                // If items were passed from request (e.g. checked items from matrix)
                $requestItems = (array) $request->input('items', []);
                if (!empty($requestItems)) {
                    $prefilledItems = [];
                    foreach ($requestItems as $reqItem) {
                        $pId = (int) ($reqItem['product_id'] ?? 0);
                        if (!$pId) continue;
                        $product = $products->firstWhere('id', $pId);
                        $qty = (float) ($reqItem['quantity'] ?? 1);
                        $rate = (float) ($reqItem['rate'] ?? 0);
                        if ($rate <= 0 && $rfqVendor) {
                            $vRate = $rfqVendor->rates->firstWhere('product_id', $pId);
                            if ($vRate && $vRate->rate > 0) {
                                $rate = convert_from_base((float) $vRate->rate);
                            }
                        }
                        if ($rate <= 0 && $product) {
                            $rate = convert_from_base((float) ($product->cost_price ?: ($product->unit_cost ?: 0)));
                        }

                        $prefilledItems[] = [
                            'product_id' => $pId,
                            'product_name' => $product?->name ?? 'Product #' . $pId,
                            'quantity' => $qty,
                            'rate' => $rate,
                            'warehouse_id' => $rfq->items->firstWhere('product_id', $pId)?->warehouse_id ?? null,
                            'line_type' => 'stock',
                        ];
                    }
                } else {
                    $prefilledItems = [];
                    $linkedPos = \App\Domains\Purchase\Models\PurchaseOrder::where('tenant_id', $tenantId)
                        ->where('source_type', 'rfq')
                        ->where(function ($q) use ($rfq) {
                            $q->where('reference', $rfq->rfq_number)
                              ->orWhere('reference', 'RFQ: ' . $rfq->rfq_number);
                        })
                        ->where('status', '!=', 'Cancelled')
                        ->with('items')
                        ->get();

                    foreach ($rfq->items as $rfqItem) {
                        $pId = $rfqItem->product_id;
                        $alreadyOrderedQty = 0;
                        foreach ($linkedPos as $lpo) {
                            foreach ($lpo->items as $lpoItem) {
                                if ($lpoItem->product_id == $pId) {
                                    $alreadyOrderedQty += (float) $lpoItem->quantity;
                                }
                            }
                        }

                        $pendingQty = max(0.0, (float) $rfqItem->quantity - $alreadyOrderedQty);
                        if ($pendingQty <= 0) {
                            continue;
                        }

                        $product = $rfqItem->product;
                        $rate = 0;
                        if ($rfqVendor) {
                            $vRate = $rfqVendor->rates->firstWhere('product_id', $pId);
                            if ($vRate && $vRate->rate > 0) {
                                $rate = convert_from_base((float) $vRate->rate);
                            }
                        }
                        if ($rate <= 0 && $product) {
                            $rate = convert_from_base((float) ($product->cost_price ?: ($product->unit_cost ?: 0)));
                        }

                        $prefilledItems[] = [
                            'product_id' => $pId,
                            'product_name' => $product?->name ?? 'Product #' . $pId,
                            'quantity' => $pendingQty,
                            'rate' => $rate,
                            'warehouse_id' => $rfqItem->warehouse_id,
                            'line_type' => 'stock',
                        ];
                    }
                }
            }
        }

        return view('modules.purchase.orders.create', compact(
            'vendors',
            'products',
            'warehouses',
            'requisitions',
            'selectedRequisitionId',
            'requisitionItemIds',
            'prefilledItems',
            'prefilledExpectedDate',
            'assetCategories',
            'expenseAccounts',
            'selectedRfqId',
            'selectedVendorId',
            'prefilledReference',
            'prefilledSupplierQuoteNo',
            'prefilledNotes',
            'selfCompanyStatuses'
        ));
    }

    public function store(Request $request)
    {
        $this->authorize('create', PurchaseOrder::class);

        $tenantId = require_tenant_id();

        $validated = $request->validate([
            'date' => 'nullable|date',
            'po_date' => 'nullable|date',
            'delivery_date' => 'nullable|date',
            'expected_delivery_date' => 'nullable|date',
            'vendor_id' => 'required|integer|exists:vendors,id',
            'location' => 'nullable|string',
            'reference' => 'nullable|string',
            'supplier_quotation_number' => 'nullable|string',
            'purchase_requisition_id' => 'nullable|integer',
            'rfq_id' => 'nullable|integer',
            'payment_terms' => 'nullable|string|max:255',
            'discount_type' => 'nullable|string',
            'tax_type' => 'nullable|string',
            'gst_type' => 'nullable|string',
            'freight_terms' => 'nullable|string',
            'freight_amount' => 'nullable|numeric|min:0|max:99999999999.9999',
            'subtotal' => 'nullable|numeric|min:0|max:99999999999.9999',
            'discount_amount' => 'nullable|numeric|min:0|max:99999999999.9999',
            'tax_amount' => 'nullable|numeric|min:0|max:99999999999.9999',
            'cgst_amount' => 'nullable|numeric|min:0|max:99999999999.9999',
            'sgst_amount' => 'nullable|numeric|min:0|max:99999999999.9999',
            'igst_amount' => 'nullable|numeric|min:0|max:99999999999.9999',
            'grand_total' => 'nullable|numeric|min:0|max:99999999999.9999',
            'notes' => 'nullable|string',
            'terms_conditions' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.line_type' => 'nullable|string|in:stock,asset,expense',
            'items.*.product_id' => 'required_unless:items.*.line_type,asset,expense|nullable|integer|exists:products,id',
            'items.*.description' => 'nullable|string|max:255',
            'items.*.asset_category_id' => 'required_if:items.*.line_type,asset|nullable|integer|exists:asset_categories,id',
            'items.*.chart_of_account_id' => 'required_if:items.*.line_type,expense|nullable|integer|exists:chart_of_accounts,id',
            'items.*.warehouse_id' => 'nullable|integer|exists:warehouses,id',
            'items.*.quantity' => 'required|numeric|min:0.0001|max:99999999999.9999',
            'items.*.unit_price' => 'nullable|numeric|min:0|max:99999999999.9999',
            'items.*.rate' => 'nullable|numeric|min:0|max:99999999999.9999',
            'items.*.amount' => 'nullable|numeric|min:0|max:99999999999.9999',
            'items.*.discount' => 'nullable|numeric|min:0|max:99999999999.9999',
            'items.*.discount_percent' => 'nullable|numeric|min:0|max:100',
            'items.*.discount_amount' => 'nullable|numeric|min:0|max:99999999999.9999',
            'items.*.tax_rate' => 'nullable|numeric|min:0|max:100',
            'items.*.tax_percent' => 'nullable|numeric|min:0|max:100',
            'items.*.cgst_percent' => 'nullable|numeric|min:0|max:100',
            'items.*.sgst_percent' => 'nullable|numeric|min:0|max:100',
            'items.*.igst_percent' => 'nullable|numeric|min:0|max:100',
            'items.*.cgst_amount' => 'nullable|numeric|min:0|max:99999999999.9999',
            'items.*.sgst_amount' => 'nullable|numeric|min:0|max:99999999999.9999',
            'items.*.igst_amount' => 'nullable|numeric|min:0|max:99999999999.9999',
            'items.*.tax_amount' => 'nullable|numeric|min:0|max:99999999999.9999',
            'items.*.total_amount' => 'nullable|numeric|min:0|max:99999999999.9999',
        ]);

        // Asset/Expense lines need a product OR a description to identify what's
        // being purchased — but not both, so a reused stocked/traded product can
        // still be picked for a capital/expense line without retyping its name.
        $runningSubtotal = 0.0;
        foreach ($validated['items'] as $idx => $item) {
            $lineType = $item['line_type'] ?? 'stock';
            if (
                in_array($lineType, ['asset', 'expense'], true)
                && empty($item['product_id'])
                && trim((string) ($item['description'] ?? '')) === ''
            ) {
                return back()->withInput()->withErrors([
                    "items.{$idx}.description" => 'Select a product or enter a description for this line.',
                ]);
            }

            $qty = (float) ($item['quantity'] ?? 0);
            $price = (float) ($item['unit_price'] ?? $item['rate'] ?? 0);
            $runningSubtotal += $qty * $price;
            if ($qty * $price > 99999999999.9999 || $runningSubtotal > 99999999999.9999) {
                if ($request->expectsJson()) {
                    return response()->json(['success' => false, 'message' => 'Line or order total exceeds maximum allowed amount (99,999,999,999.9999).'], 422);
                }
                return back()->withInput()->withErrors([
                    "items.{$idx}.unit_price" => 'Line or order total exceeds maximum allowed amount.',
                ]);
            }
        }

        $po = $this->orderService->storeOrder($validated, $tenantId);

        if ($request->filled('rfq_id')) {
            $rfq = \App\Domains\Purchase\Models\PurchaseRfq::where('tenant_id', $tenantId)->find($request->input('rfq_id'));
            if ($rfq) {
                $poUpdates = ['source_type' => 'rfq'];
                if (empty($po->reference)) {
                    $poUpdates['reference'] = $rfq->rfq_number;
                }
                if (empty($po->purchase_requisition_id) && $rfq->purchase_requisition_id) {
                    $poUpdates['purchase_requisition_id'] = $rfq->purchase_requisition_id;
                }
                $po->update($poUpdates);

                // Check whether all RFQ items are now ordered across all linked POs
                $rfq->load('items');
                $linkedOrders = \App\Domains\Purchase\Models\PurchaseOrder::where('tenant_id', $tenantId)
                    ->where('source_type', 'rfq')
                    ->where(function ($q) use ($rfq) {
                        $q->where('reference', $rfq->rfq_number)
                          ->orWhere('reference', 'RFQ: ' . $rfq->rfq_number);
                    })
                    ->where('status', '!=', 'Cancelled')
                    ->with('items')
                    ->get();

                $allFullyOrdered = $rfq->items->isNotEmpty();
                foreach ($rfq->items as $rfqItem) {
                    $itemOrderedQty = 0;
                    foreach ($linkedOrders as $lo) {
                        foreach ($lo->items as $loItem) {
                            if ($loItem->product_id == $rfqItem->product_id) {
                                $itemOrderedQty += (float) $loItem->quantity;
                            }
                        }
                    }
                    if ($itemOrderedQty < (float) $rfqItem->quantity) {
                        $allFullyOrdered = false;
                        break;
                    }
                }

                $newRfqStatus = $allFullyOrdered ? 'Confirmed' : 'Partially Ordered';
                $rfq->update(['status' => $newRfqStatus]);
            }
        }

        \App\Domains\Purchase\Services\PurchaseNotificationService::notifyOrderCreated($po);

        $redirect = redirect()->route('purchase.orders.show', $po->id);

        if ($po->hasInterCompanyCompanyNotFoundWarning()) {
            return $redirect
                ->with('success', "Purchase Order {$po->purchase_order_number} created.")
                ->with('error', $po->inter_company_warning);
        }

        if ($po->isInterCompanyReplicated()) {
            return $redirect->with(
                'success',
                "Purchase Order {$po->purchase_order_number} created (held for approval) and Sales Order {$po->inter_company_linked_order_number} auto-generated in {$po->inter_company_target_company_name}!"
            );
        }

        return $redirect->with('success', "Purchase Order {$po->po_number} created successfully.");
    }

    public function show(int $id)
    {
        $order = $this->orderRepo->findWithDetails($id);
        $this->authorize('view', $order);
        return view('modules.purchase.orders.show', compact('order'));
    }

    public function detailPartial(int $id)
    {
        $order = $this->orderRepo->findWithDetails($id);
        $this->authorize('view', $order);
        return view('modules.purchase.orders.detail-partial', compact('order'));
    }

    public function edit(int $id)
    {
        $tenantId = require_tenant_id();
        $order = $this->orderRepo->findWithDetails($id);
        $this->authorize('update', $order);

        if ($order->status !== 'Draft') {
            return redirect()->route('purchase.orders.show', $id)
                ->with('error', 'Only Draft Purchase Orders can be edited.');
        }

        $vendors = Vendor::where('tenant_id', $tenantId)->where('status', 'active')->get();
        $selfCompanyStatuses = app(InterCompanyService::class)->resolveStatusesForCollection($vendors, (int) $tenantId);
        $products = Product::where('tenant_id', $tenantId)->get();
        $warehouses = Warehouse::where('tenant_id', $tenantId)->get();
        $requisitions = PurchaseRequisition::where('tenant_id', $tenantId)->where('status', 'Approved')->get();

        return view('modules.purchase.orders.edit', compact('order', 'vendors', 'products', 'warehouses', 'requisitions', 'selfCompanyStatuses'));
    }

    public function update(Request $request, int $id)
    {
        $order = $this->orderRepo->find($id);
        if (!$order)
            abort(404);
        $this->authorize('update', $order);

        if ($order->status !== 'Draft') {
            return redirect()->route('purchase.orders.show', $id)
                ->with('error', 'Only Draft Purchase Orders can be updated.');
        }

        $validated = $request->validate([
            'vendor_id' => 'required|integer|exists:vendors,id',
            'po_date' => 'nullable|date',
            'date' => 'nullable|date',
            'expected_delivery_date' => 'nullable|date',
            'delivery_date' => 'nullable|date',
            'payment_terms' => 'nullable|string|max:255',
            'notes' => 'nullable|string',
            'location' => 'nullable|string',
            'reference' => 'nullable|string|max:255',
            'supplier_quotation_number' => 'nullable|string|max:255',
            'purchase_requisition_id' => 'nullable|integer|exists:purchase_requisitions,id',
            'discount_type' => 'nullable|string|in:without_discount,item_wise,order_wise',
            'discount_amount' => 'nullable|numeric|min:0|max:99999999999.9999',
            'tax_type' => 'nullable|string|in:without_tax,item_wise_tax,order_wise_tax',
            'gst_type' => 'nullable|string|in:cgst_sgst,igst',
            'freight_terms' => 'nullable|string|in:to_pay,to_be_billed,prepaid,customer_pickup',
            'freight_amount' => 'nullable|numeric|min:0|max:99999999999.9999',
            'items' => 'nullable|array',
            'items.*.product_id' => 'nullable|integer|exists:products,id',
            'items.*.description' => 'nullable|string',
            'items.*.line_type' => 'nullable|string|in:stock,asset,expense',
            'items.*.chart_of_account_id' => 'nullable|integer|exists:chart_of_accounts,id',
            'items.*.asset_category_id' => 'nullable|integer|exists:asset_categories,id',
            'items.*.warehouse_id' => 'nullable|integer|exists:warehouses,id',
            'items.*.quantity' => 'nullable|numeric|min:0.0001|max:99999999999.9999',
            'items.*.unit_price' => 'nullable|numeric|min:0|max:99999999999.9999',
            'items.*.rate' => 'nullable|numeric|min:0|max:99999999999.9999',
            'items.*.amount' => 'nullable|numeric|min:0|max:99999999999.9999',
            'items.*.discount' => 'nullable|numeric|min:0|max:99999999999.9999',
            'items.*.discount_percent' => 'nullable|numeric|min:0|max:100',
            'items.*.discount_amount' => 'nullable|numeric|min:0|max:99999999999.9999',
            'items.*.tax_rate' => 'nullable|numeric|min:0|max:100',
            'items.*.tax_percent' => 'nullable|numeric|min:0|max:100',
            'items.*.cgst_percent' => 'nullable|numeric|min:0|max:100',
            'items.*.sgst_percent' => 'nullable|numeric|min:0|max:100',
            'items.*.igst_percent' => 'nullable|numeric|min:0|max:100',
            'items.*.cgst_amount' => 'nullable|numeric|min:0|max:99999999999.9999',
            'items.*.sgst_amount' => 'nullable|numeric|min:0|max:99999999999.9999',
            'items.*.igst_amount' => 'nullable|numeric|min:0|max:99999999999.9999',
            'items.*.tax_amount' => 'nullable|numeric|min:0|max:99999999999.9999',
            'items.*.total_amount' => 'nullable|numeric|min:0|max:99999999999.9999',
        ]);

        if (!empty($validated['items'])) {
            $order = $this->orderService->updateOrder($order, $validated);
        } else {
            $this->orderRepo->update($order, $validated);
            app(InterCompanyService::class)->handlePurchaseOrderUpdated($order->fresh());
            $order->refresh();
        }

        $redirect = redirect()->route('purchase.orders.show', $id);
        if ($order->hasInterCompanyCompanyNotFoundWarning()) {
            return $redirect
                ->with('success', 'Purchase Order updated successfully.')
                ->with('error', $order->inter_company_warning);
        }
        if ($order->isInterCompanyReplicated()) {
            return $redirect->with(
                'success',
                "Purchase Order updated and Sales Order {$order->inter_company_linked_order_number} auto-generated in {$order->inter_company_target_company_name}!"
            );
        }

        return $redirect->with('success', 'Purchase Order updated successfully.');
    }

    public function confirm(int $id)
    {
        $order = $this->orderRepo->find($id);
        if (!$order)
            abort(404);
        $this->authorize('approve', $order);

        // Re-read the row under a lock so two simultaneous approvals cannot both see Draft.
        $order = \Illuminate\Support\Facades\DB::transaction(function () use ($order) {
            $locked = PurchaseOrder::lockForUpdate()->find($order->id);
            if (!$locked || $locked->status !== 'Draft') {
                return null;
            }
            $this->orderService->confirmOrder($locked);

            return $locked;
        });

        if (!$order) {
            return redirect()->back()->with('error', 'Only Draft Purchase Orders can be confirmed.');
        }

        \App\Domains\Purchase\Services\PurchaseNotificationService::notifyOrderApproved($order);

        return redirect()->back()->with('success', "Purchase Order {$order->purchase_order_number} has been approved successfully.");
    }

    public function approve(int $id)
    {
        return $this->confirm($id);
    }

    public function reject(Request $request, int $id)
    {
        return $this->cancel($request, $id);
    }

    public function cancel(Request $request, int $id)
    {
        $order = $this->orderRepo->find($id);
        if (!$order)
            abort(404);
        $this->authorize('reject', $order);

        if (in_array($order->status, ['Completed', 'Cancelled'])) {
            return redirect()->back()->with('error', 'This Purchase Order cannot be cancelled.');
        }

        $validated = $request->validate([
            'rejection_reason' => 'required|string|max:1000',
        ]);

        $this->orderService->cancelOrder($order);
        $this->orderRepo->update($order, [
            'rejection_reason' => $validated['rejection_reason'],
        ]);

        \App\Domains\Purchase\Services\PurchaseNotificationService::notifyOrderRejected($order, $validated['rejection_reason']);

        return redirect()->back()->with('success', "Purchase Order {$order->purchase_order_number} has been rejected/cancelled.");
    }

    public function downloadPdf(int $id)
    {
        $order = $this->orderRepo->findWithDetails($id);
        $this->authorize('view', $order);
        $pdf = Pdf::loadView('modules.purchase.orders.pdf', compact('order'));
        $poNum = $order->purchase_order_number ?: ($order->po_number ?: "PO-{$order->id}");
        return $pdf->download("PO_{$poNum}.pdf");
    }

    public function destroy(int $id)
    {
        $order = $this->orderRepo->find($id);
        if (!$order)
            abort(404);
        $this->authorize('delete', $order);

        if ($order->status !== 'Draft') {
            return redirect()->route('purchase.orders.show', $id)
                ->with('error', 'Only Draft Purchase Orders can be deleted.');
        }

        if ($order->goodsReceiptNotes()->exists() || $order->vendorBills()->exists()) {
            $msg = 'Cannot delete Purchase Order because it has linked Goods Receipt Notes or Vendor Bills.';
            if (request()->expectsJson()) {
                return response()->json(['success' => false, 'message' => $msg], 422);
            }
            return redirect()->route('purchase.orders.show', $id)
                ->withErrors(['order' => $msg])
                ->with('error', $msg);
        }

        $this->orderRepo->delete($order);

        return redirect()->route('purchase.orders.index')
            ->with('success', 'Purchase Order deleted successfully.');
    }

    public function getRequisitionItems(Request $request)
    {
        $this->authorize('create', PurchaseOrder::class);

        $tenantId = require_tenant_id();
        $requisitionId = (int) $request->query('requisition_id');
        $requisition = PurchaseRequisition::where('tenant_id', $tenantId)
            ->with(['items.product', 'items.warehouse'])
            ->find($requisitionId);

        if (!$requisition) {
            return response()->json(['success' => false, 'error' => 'Requisition not found.'], 404);
        }

        $items = [];
        foreach ($requisition->items as $item) {
            $items[] = [
                'product_id' => $item->product_id,
                'product_name' => $item->product->name . ($item->product->sku ? ' (' . $item->product->sku . ')' : ''),
                'quantity' => (float) $item->quantity,
                'estimated_cost' => (float) $item->estimated_cost,
            ];
        }

        return response()->json([
            'success' => true,
            'requisition_number' => $requisition->requisition_number,
            'expected_date' => $requisition->expected_date ? $requisition->expected_date->format('Y-m-d') : null,
            'items' => $items,
        ]);
    }

    public function remind(Request $request, int $id)
    {
        $order = $this->orderRepo->find($id);
        if (!$order)
            abort(404);
        $this->authorize('view', $order);

        if ($order->status !== 'Draft') {
            return redirect()->back()->with('error', 'Reminders can only be sent for pending Purchase Orders.');
        }

        if ($order->last_reminded_at && $order->last_reminded_at->diffInSeconds(now()) < 900) {
            $secondsLeft = 900 - $order->last_reminded_at->diffInSeconds(now());
            if ($secondsLeft >= 60) {
                $mins = (int) ceil($secondsLeft / 60);
                $timeStr = "{$mins} minute" . ($mins > 1 ? 's' : '');
            } else {
                $secs = max(1, (int) $secondsLeft);
                $timeStr = "{$secs} second" . ($secs > 1 ? 's' : '');
            }
            return redirect()->back()->with('error', "Reminder already sent recently! Please wait {$timeStr} before sending another reminder.");
        }

        $note = $request->input('note');

        \App\Domains\Purchase\Models\ApprovalReminder::create([
            'tenant_id' => require_tenant_id(),
            'remindable_type' => get_class($order),
            'remindable_id' => $order->id,
            'user_id' => auth()->id(),
            'note' => $note,
        ]);

        $order->increment('reminder_count');
        $order->update(['last_reminded_at' => now()]);

        \App\Domains\Purchase\Services\PurchaseNotificationService::notifyOrderReminder($order);

        return redirect()->back()->with('success', "Quick reminder successfully sent to approvers for PO #{$order->purchase_order_number}!");
    }
}
