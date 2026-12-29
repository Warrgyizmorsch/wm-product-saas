<?php

namespace App\Domains\Purchase\Controllers;

use App\Http\Controllers\Controller;
use App\Domains\Purchase\Repositories\GoodsReceiptNoteRepository;
use App\Domains\Purchase\Services\GoodsReceiptNoteService;
use App\Domains\Purchase\Models\GoodsReceiptNote;
use App\Domains\Purchase\Models\PurchaseOrder;
use App\Domains\Purchase\Models\PurchaseOrderItem;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\SerialNumber;
use App\Domains\Inventory\Models\Vendor;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Accounting\Services\JournalService;
use App\Domains\Accounting\Repositories\ChartOfAccountRepositoryInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Exports\GoodsReceiptNoteExport;
use Maatwebsite\Excel\Facades\Excel;

class GoodsReceiptNoteController extends Controller
{
    public function __construct(
        protected GoodsReceiptNoteRepository $grnRepo,
        protected GoodsReceiptNoteService $grnService,
        private readonly JournalService $journals,
        private readonly ChartOfAccountRepositoryInterface $accounts,
    ) {}

    public function indexPending(Request $request)
    {
        $this->authorize('viewAny', GoodsReceiptNote::class);

        $tenantId = require_tenant_id();

        $query = PurchaseOrder::where('tenant_id', $tenantId)
            ->whereIn(DB::raw('LOWER(status)'), ['approved', 'partially received', 'partially_received'])
            ->with(['vendor', 'warehouse', 'items.product']);

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('purchase_order_number', 'like', "%{$search}%")
                  ->orWhereHas('vendor', function ($vq) use ($search) {
                      $vq->where('name', 'like', "%{$search}%");
                  });
            });
        }

        $allOrders = $query->latest()->get();

        $pendingOrders = $allOrders->filter(function ($order) {
            $rem = $order->items->sum(function ($item) {
                // SF-6: subcontract (job-work) lines are received on Production's subcontract receipt page, never here
                if (!empty($item->production_order_operation_id)) return 0;
                return max(0, (float)$item->quantity - (float)($item->received_qty ?? 0));
            });
            return $rem > 0;
        });

        return view('modules.purchase.grns.pending', compact('pendingOrders'));
    }

    public function index(Request $request)
    {
        $this->authorize('viewAny', GoodsReceiptNote::class);

        $grns = $this->grnRepo->getPaginatedGrns($request->all(), 15);
        return view('modules.purchase.grns.index', compact('grns'));
    }

    /**
     * Export GRNs to Excel with custom columns and active query filters
     */
    public function export(Request $request)
    {
        $this->authorize('viewAny', GoodsReceiptNote::class);
        $tenantId = require_tenant_id();

        return Excel::download(
            new GoodsReceiptNoteExport($tenantId, $request->all()),
            'grns_export_' . date('Y-m-d_His') . '.xlsx'
        );
    }

    public function create(Request $request)
    {
        $this->authorize('create', GoodsReceiptNote::class);

        $tenantId = require_tenant_id();
        $companyId = company_id() ?? current_company_id();

        $approvedOrders = PurchaseOrder::where('tenant_id', $tenantId)
            ->whereIn(DB::raw('LOWER(status)'), ['approved', 'partially received', 'partially_received'])
            ->with(['vendor', 'warehouse', 'items.product.uom'])
            ->latest()
            ->get()
            ->filter(function ($order) {
                $rem = $order->items->sum(function ($item) {
                    if (!empty($item->production_order_operation_id)) return 0; // SF-6: received on the subcontract receipt page
                    return max(0, (float)$item->quantity - (float)($item->received_qty ?? 0));
                });
                return $rem > 0;
            });

        $warehouses = Warehouse::where('tenant_id', $tenantId)->get();
        $vendors = Vendor::where('tenant_id', $tenantId)->get();
        $products = Product::where('tenant_id', $tenantId)->with('uom')->sellable()->orderBy('name')->get();

        $serialTrackedIds = $products->where('track_serial_number', true)->pluck('id')->toArray();
        $existingSerialsByProduct = [];
        if (!empty($serialTrackedIds)) {
            $allExistingSerials = SerialNumber::where('tenant_id', $tenantId)
                ->when($companyId, fn($q) => $q->where('company_id', $companyId))
                ->whereIn('product_id', $serialTrackedIds)
                ->get(['product_id', 'serial_number']);
            foreach ($allExistingSerials as $sn) {
                $existingSerialsByProduct[$sn->product_id][] = $sn->serial_number;
            }
        }

        $productsPayload = $products->map(function($p) use ($existingSerialsByProduct) {
            $code = $p->sku ?? $p->code ?? '';
            $prefix = ($code ? preg_replace('/[^a-zA-Z0-9]/', '', $code) : 'SN') . '-';
            $nextStart = 1001;

            if ($p->track_serial_number && isset($existingSerialsByProduct[$p->id])) {
                $maxNum = 0;
                foreach ($existingSerialsByProduct[$p->id] as $sn) {
                    if (str_starts_with($sn, $prefix)) {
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
                $nextStart = $maxNum > 0 ? $maxNum + 1 : 1001;
            }

            return [
                'id' => $p->id,
                'name' => $p->name,
                'code' => $code,
                'hsn_sac' => $p->hsn_sac ?? $p->hsn_code ?? '',
                'uom_name' => $p->uom?->name ?? 'Pcs',
                'cost_price' => round(convert_from_base((float)($p->cost_price ?? $p->unit_cost ?? 0.00)), 4),
                'track_serial_number' => (bool)$p->track_serial_number,
                'track_batch' => (bool)$p->track_batch,
                'next_serial_start' => $nextStart,
                'existing_serials' => $existingSerialsByProduct[$p->id] ?? [],
            ];
        });

        $selectedPo = null;
        if ($request->filled('po_id')) {
            $selectedPo = PurchaseOrder::where('tenant_id', $tenantId)
                ->with(['vendor', 'warehouse', 'items.product.uom'])
                ->find($request->po_id);
        }

        $grnNumber = $this->grnRepo->previewNextGrnNumber($tenantId);

        $transporters = \App\Domains\Platform\Models\Transporter::where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->orderBy('name')
            ->get();

        $autoCode = \App\Domains\Platform\Models\Transporter::nextAutoCode((int) $tenantId);

        return view('modules.purchase.grns.create', compact(
            'approvedOrders',
            'warehouses',
            'vendors',
            'transporters',
            'autoCode',
            'products',
            'productsPayload',
            'selectedPo',
            'grnNumber'
        ));
    }

    public function getPurchaseOrderItems(Request $request, $poId)
    {
        $this->authorize('create', GoodsReceiptNote::class);

        $tenantId = require_tenant_id();

        $order = PurchaseOrder::where('tenant_id', $tenantId)
            ->with(['vendor', 'warehouse', 'items.product.uom'])
            ->findOrFail($poId);

        // Group by product_id + line_type, not product_id alone — otherwise a split
        // purchase of the same product (e.g. 8 units to Stock, 2 to Asset) would
        // incorrectly merge into a single GRN receiving line.
        // SF-6: subcontract (job-work) lines are received on Production's subcontract receipt page (its GRN), not here
        $items = $order->items->filter(fn ($item) => empty($item->production_order_operation_id))->groupBy(fn ($item) => $item->product_id . '|' . $item->line_type)->map(function ($productItems) use ($order) {
            $first = $productItems->first();
            $orderedQty = (float)$productItems->sum('quantity');
            $prevReceived = (float)$productItems->sum('received_qty');
            $remainingQty = max(0.0, $orderedQty - $prevReceived);

            $grossPrice = (float)$first->rate;
            $lineGrossTotal = $orderedQty * $grossPrice;
            $itemDiscount = (float)$productItems->sum('discount_amount');

            $orderDiscShare = 0;
            if ($order->discount_type === 'order_wise' && (float)$order->discount_amount > 0 && (float)$order->subtotal > 0) {
                $orderDiscShare = ($lineGrossTotal / (float)$order->subtotal) * (float)$order->discount_amount;
            }

            $totalItemDisc = ($order->discount_type === 'order_wise') ? $orderDiscShare : $itemDiscount;
            $netUnitRate = ($orderedQty > 0) ? round(($lineGrossTotal - $totalItemDisc) / $orderedQty, 4) : $grossPrice;

            $isSerial = (bool)($first->product?->track_serial_number ?? false);
            $nextStart = 1001;
            $existingSerials = [];
            if ($isSerial) {
                $code = $first->product?->sku ?? $first->product?->code ?? '';
                $prefix = ($code ? preg_replace('/[^a-zA-Z0-9]/', '', $code) : 'SN') . '-';
                $companyId = $order->company_id ?? company_id() ?? current_company_id();
                $existingSerials = SerialNumber::where('tenant_id', $order->tenant_id)
                    ->when($companyId, fn($q) => $q->where('company_id', $companyId))
                    ->where('product_id', $first->product_id)
                    ->pluck('serial_number')
                    ->toArray();
                $maxNum = 0;
                foreach ($existingSerials as $sn) {
                    if (str_starts_with($sn, $prefix)) {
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
                $nextStart = $maxNum > 0 ? $maxNum + 1 : 1001;
            }

            return [
                'purchase_order_item_id' => $first->id,
                'product_id' => $first->product_id,
                'line_type' => $first->line_type,
                'product_name' => $first->product?->name ?? $first->description ?? 'Product #' . $first->product_id,
                'product_code' => $first->product?->sku ?? $first->product?->code ?? '',
                'hsn_sac' => $first->product?->hsn_sac ?? $first->product?->hsn_code ?? '',
                'uom_name' => $first->product?->uom?->name ?? 'Pcs',
                'ordered_qty' => $orderedQty,
                'previous_received_qty' => $prevReceived,
                'remaining_qty' => $remainingQty,
                'unit_rate' => round(convert_from_base($netUnitRate), 4),
                'track_serial_number' => $isSerial,
                'track_batch' => (bool)($first->product?->track_batch ?? false),
                'is_continuous_uom' => \App\Domains\Inventory\Services\StockService::isContinuousUom($first->product),
                'serial_sizing_mode' => $first->product?->serial_sizing_mode ?? 'flexible',
                'qty_per_serial' => $first->product?->qty_per_serial ? (float) $first->product->qty_per_serial : null,
                'next_serial_start' => $nextStart,
                'existing_serials' => $existingSerials,
            ];
        })->values();

        return response()->json([
            'success' => true,
            'purchase_order_id' => $order->id,
            'purchase_order_number' => $order->purchase_order_number,
            'vendor_id' => $order->vendor_id,
            'vendor_name' => $order->vendor?->name ?? 'N/A',
            'warehouse_id' => $order->warehouse?->id ?? null,
            'warehouse_name' => $order->location ?? $order->warehouse?->name ?? 'Main Warehouse',
            'items' => $items,
        ]);
    }

    /**
     * Calculate the next non-colliding serial number sequence for a given product and prefix.
     */
    public function getNextSerialSequence(Request $request)
    {
        $this->authorize('create', GoodsReceiptNote::class);

        $tenantId = require_tenant_id();
        $companyId = company_id() ?? current_company_id();
        $productId = $request->input('product_id');
        $prefix = (string)$request->input('prefix', '');

        $serials = SerialNumber::where('tenant_id', $tenantId)
            ->when($companyId, fn($q) => $q->where('company_id', $companyId))
            ->where('product_id', $productId)
            ->pluck('serial_number');

        $maxNum = 0;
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

        $nextNumber = $maxNum > 0 ? $maxNum + 1 : 1001;

        return response()->json([
            'success' => true,
            'prefix' => $prefix,
            'next_number' => $nextNumber,
            'existing_count' => $serials->count(),
            'existing_serials' => $serials->values()->toArray(),
        ]);
    }

    /**
     * Validate a list of serial numbers against internal list duplicates and database duplicates.
     */
    public function validateSerials(Request $request)
    {
        $this->authorize('create', GoodsReceiptNote::class);

        $tenantId = require_tenant_id();
        $companyId = company_id() ?? current_company_id();
        $productId = $request->input('product_id');
        $serials = $request->input('serials', []);

        if (is_string($serials)) {
            $serials = array_filter(array_map('trim', preg_split('/[\r\n,;]+/', $serials)));
        }

        $serials = array_values(array_filter((array)$serials));

        // Check internal duplicates within input
        $counts = array_count_values($serials);
        $internalDuplicates = array_keys(array_filter($counts, fn($c) => $c > 1));

        // Check against database for this tenant & company
        $dbDuplicates = SerialNumber::where('tenant_id', $tenantId)
            ->when($companyId, fn($q) => $q->where('company_id', $companyId))
            ->where('product_id', $productId)
            ->whereIn('serial_number', $serials)
            ->pluck('serial_number')
            ->toArray();

        $allDuplicates = array_values(array_unique(array_merge($internalDuplicates, $dbDuplicates)));

        return response()->json([
            'valid' => empty($allDuplicates),
            'internal_duplicates' => $internalDuplicates,
            'db_duplicates' => $dbDuplicates,
            'all_duplicates' => $allDuplicates,
            'message' => empty($allDuplicates) ? 'All serial numbers are valid and unique.' : 'Duplicate serial numbers detected: ' . implode(', ', $allDuplicates),
        ]);
    }

    public function store(Request $request)
    {
        $this->authorize('create', GoodsReceiptNote::class);

        $tenantId = require_tenant_id();

        $validated = $request->validate([
            'purchase_order_id' => 'nullable|exists:purchase_orders,id',
            'vendor_id' => 'required|exists:vendors,id',
            'warehouse_id' => 'nullable|exists:warehouses,id',
            'received_date' => 'required|date',
            'challan_number' => 'nullable|string|max:100',
            'challan_date' => 'nullable|date',
            'vehicle_number' => 'nullable|string|max:50',
            'transporter_id' => 'nullable|integer',
            'transporter_name' => 'nullable|string|max:100',
            'lr_number' => 'nullable|string|max:50',
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.purchase_order_item_id' => 'nullable|exists:purchase_order_items,id',
            // Nullable: asset/expense PO lines (line_type != stock) have no product —
            // the GRN line inherits its type from the linked purchase_order_item.
            'items.*.product_id' => 'nullable|exists:products,id',
            'items.*.received_qty' => 'required|numeric|min:0.0001',
            'items.*.rejected_qty' => 'nullable|numeric|min:0',
            'items.*.unit_rate' => 'nullable|numeric|min:0',
            'items.*.remarks' => 'nullable|string',
            'items.*.batch_number' => 'nullable|string',
            'items.*.manufacturing_date' => 'nullable|date',
            'items.*.expiry_date' => 'nullable|date',
            'items.*.serial_numbers' => 'nullable|string',
            'items.*.serial_base_qty' => 'nullable|numeric|min:0.0001',
            'items.*.batches' => 'nullable|array',
            'items.*.batches.*.batch_number' => 'nullable|string',
            'items.*.batches.*.received_qty' => 'nullable|numeric|min:0.0001',
            'items.*.batches.*.manufacturing_date' => 'nullable|date',
            'items.*.batches.*.expiry_date' => 'nullable|date',
            'items.*.batches.*.serial_numbers' => 'nullable',
        ]);

        try {
            $grn = $this->grnService->storeGrn($validated, $tenantId);
        } catch (\Illuminate\Database\QueryException $e) {
            throw $e;
        } catch (\InvalidArgumentException|\DomainException|\Exception $e) {
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 422);
            }
            return redirect()->back()
                ->withInput()
                ->withErrors(['items' => $e->getMessage()])
                ->with('error', $e->getMessage());
        }

        \App\Domains\Purchase\Services\PurchaseNotificationService::notifyGrnReceived($grn);

        return redirect()->route('purchase.grns.show', $grn->id)
            ->with('success', "Goods Receipt Note {$grn->grn_number} created and approved successfully.");
    }

    public function show($id)
    {
        $grn = $this->grnRepo->findWithDetails($id);
        $this->authorize('view', $grn);
        return view('modules.purchase.grns.show', compact('grn'));
    }

    public function edit($id)
    {
        $tenantId = require_tenant_id();
        $grn = $this->grnRepo->findWithDetails($id);
        $this->authorize('view', $grn);

        if ($grn->status !== 'Draft') {
            return redirect()->route('purchase.grns.show', $grn->id)->with('error', 'Approved or Cancelled GRNs cannot be edited.');
        }

        $warehouses = Warehouse::where('tenant_id', $tenantId)->get();
        $vendors = Vendor::where('tenant_id', $tenantId)->get();
        $transporters = \App\Domains\Platform\Models\Transporter::where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->orderBy('name')
            ->get();

        $autoCode = \App\Domains\Platform\Models\Transporter::nextAutoCode((int) $tenantId);

        return view('modules.purchase.grns.edit', compact('grn', 'warehouses', 'vendors', 'transporters', 'autoCode'));
    }

    public function update(Request $request, $id)
    {
        $grn = $this->grnRepo->find($id);
        if (!$grn) abort(404);
        $this->authorize('update', $grn);

        if ($grn->status !== 'Draft') {
            return redirect()->route('purchase.grns.show', $grn->id)->with('error', 'Only Draft GRNs can be updated.');
        }

        $validated = $request->validate([
            'received_date' => 'required|date',
            'challan_number' => 'nullable|string|max:100',
            'challan_date' => 'nullable|date',
            'notes' => 'nullable|string',
            'items' => 'nullable|array',
            'items.*.id' => 'nullable|integer',
            'items.*.batch_number' => 'nullable|string|max:191',
            'items.*.manufacturing_date' => 'nullable|date',
            'items.*.expiry_date' => 'nullable|date',
            'items.*.serial_numbers' => 'nullable|string',
            'items.*.remarks' => 'nullable|string',
        ]);

        try {
            $this->grnService->assertReceivedDateAllowed(
                $validated['received_date'],
                $grn->purchase_order_id ? \App\Domains\Purchase\Models\PurchaseOrder::find($grn->purchase_order_id) : null
            );
        } catch (\InvalidArgumentException $e) {
            return redirect()->back()->withInput()->withErrors(['received_date' => $e->getMessage()]);
        }

        $this->grnRepo->update($grn, collect($validated)->except('items')->all());

        // Persist draft line-level tracking fields (batch / serials / mfg / expiry)
        foreach ((array) ($validated['items'] ?? []) as $itemData) {
            if (empty($itemData['id'])) continue;
            $grnItem = $grn->items()->find((int) $itemData['id']);
            if (!$grnItem) continue;
            $snArr = null;
            if (array_key_exists('serial_numbers', $itemData)) {
                $parts = preg_split('/[\r\n,;]+/', (string) ($itemData['serial_numbers'] ?? ''));
                $clean = array_values(array_filter(array_map('trim', $parts)));
                $snArr = !empty($clean) ? $clean : null;
            }
            $grnItem->update([
                'batch_number' => $itemData['batch_number'] ?? $grnItem->batch_number,
                'manufacturing_date' => $itemData['manufacturing_date'] ?? $grnItem->manufacturing_date,
                'expiry_date' => ($grnItem->product?->track_expiry ? ($itemData['expiry_date'] ?? $grnItem->expiry_date) : null),
                'serial_numbers' => array_key_exists('serial_numbers', $itemData) ? $snArr : $grnItem->serial_numbers,
                'remarks' => $itemData['remarks'] ?? $grnItem->remarks,
            ]);
        }

        return redirect()->route('purchase.grns.show', $grn->id)
            ->with('success', "Goods Receipt Note {$grn->grn_number} updated successfully.");
    }

    public function approve($id)
    {
        $grn = $this->grnRepo->find($id);
        if (!$grn) abort(404);
        $this->authorize('approve', $grn);

        if ($grn->status !== 'Draft') {
            return redirect()->back()->with('error', 'Only Draft GRNs can be approved.');
        }

        try {
            $grn = $this->grnService->approveGrn($grn);
        } catch (\InvalidArgumentException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }

        \App\Domains\Purchase\Services\PurchaseNotificationService::notifyGrnApproved($grn);

        return redirect()->back()
            ->with('success', "Goods Receipt Note {$grn->grn_number} has been Approved!");
    }

    public function downloadPdf($id)
    {
        $grn = $this->grnRepo->findWithDetails($id);
        $this->authorize('view', $grn);
        $pdf = Pdf::loadView('modules.purchase.grns.pdf', compact('grn'));
        $pdf->setPaper('a4', 'portrait');

        return $pdf->download("GRN-{$grn->grn_number}.pdf");
    }

    public function destroy($id)
    {
        $grn = $this->grnRepo->find($id);
        if (!$grn) abort(404);
        $this->authorize('delete', $grn);

        if ($grn->status !== 'Draft') {
            return redirect()->back()->with('error', 'Only Draft GRNs can be deleted.');
        }

        $this->grnRepo->delete($grn);

        return redirect()->route('purchase.grns.index')
            ->with('success', "Goods Receipt Note {$grn->grn_number} deleted successfully.");
    }
}
