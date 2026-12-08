<?php

namespace App\Domains\Purchase\Controllers;

use App\Domains\Inventory\Models\Vendor;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Purchase\Events\PurchaseReturnApproved;
use App\Domains\Purchase\Models\PurchaseOrder;
use App\Domains\Purchase\Models\PurchaseReturn;
use App\Domains\Purchase\Models\PurchaseReturnItem;
use App\Domains\Purchase\Repositories\PurchaseReturnRepository;
use App\Http\Controllers\Controller;
use App\Services\Access\AccessService;
use App\Exports\PurchaseReturnExport;
use Maatwebsite\Excel\Facades\Excel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class PurchaseReturnController extends Controller
{
    public function __construct(
        private readonly PurchaseReturnRepository $returnRepo
    ) {}

    public function index(Request $request): View
    {
        $this->authorizePurchase('purchase.returns.view');

        $returns = $this->returnRepo->getPaginated($request->all(), 15);

        return view('modules.purchase.returns.index', compact('returns'));
    }

    /**
     * Export Purchase Returns to Excel with custom columns and active query filters
     */
    public function export(Request $request)
    {
        $this->authorizePurchase('purchase.returns.view');
        $tenantId = tenant_id() ?? auth()->user()?->tenant_id ?? 1;

        return Excel::download(
            new PurchaseReturnExport($tenantId, $request->all()),
            'purchase_returns_export_' . date('Y-m-d_His') . '.xlsx'
        );
    }

    public function create(Request $request): View
    {
        $this->authorizePurchase('purchase.returns.create');

        $tenantId = require_tenant_id();
        $purchaseOrderId = $request->input('purchase_order_id');
        $goodsReceiptNoteId = $request->input('goods_receipt_note_id');

        $mode = $request->input('mode');
        if (!$mode || $mode === 'po') {
            $mode = 'grn';
        }

        $goodsReceiptNote = null;
        if ($goodsReceiptNoteId) {
            $goodsReceiptNote = \App\Domains\Purchase\Models\GoodsReceiptNote::with(['items.product', 'vendor', 'purchaseOrder'])->find($goodsReceiptNoteId);
        } elseif ($purchaseOrderId) {
            $goodsReceiptNote = \App\Domains\Purchase\Models\GoodsReceiptNote::with(['items.product', 'vendor', 'purchaseOrder'])
                ->where('purchase_order_id', $purchaseOrderId)
                ->latest()
                ->first();
            if ($goodsReceiptNote) {
                $goodsReceiptNoteId = $goodsReceiptNote->id;
            }
        }

        $purchaseOrder = null;
        if ($purchaseOrderId) {
            $purchaseOrder = PurchaseOrder::with('items.product', 'vendor')->find($purchaseOrderId);
        } elseif ($goodsReceiptNote?->purchase_order_id) {
            $purchaseOrder = $goodsReceiptNote->purchaseOrder;
            $purchaseOrderId = $goodsReceiptNote->purchase_order_id;
        }

        $vendors = Vendor::where('tenant_id', $tenantId)->where('status', 'active')->orderBy('name')->get();
        $purchaseOrders = PurchaseOrder::with('vendor')->whereIn('status', ['Approved', 'Partially Received', 'Received', 'Completed'])->latest()->get();
        $goodsReceiptNotes = \App\Domains\Purchase\Models\GoodsReceiptNote::with('vendor')->latest()->get();
        $warehouses = Warehouse::where('tenant_id', $tenantId)->orderBy('name')->get();
        $products = \App\Domains\Inventory\Models\Product::where('tenant_id', $tenantId)->orderBy('name')->get();

        $latest = PurchaseReturn::withoutGlobalScopes()->where('tenant_id', $tenantId)->latest('id')->first();
        $nextSeq = $latest ? intval(str_replace('PRET-', '', $latest->return_number)) + 1 : 1;
        $nextReturnNumber = 'PRET-' . str_pad($nextSeq, 4, '0', STR_PAD_LEFT);
        while (PurchaseReturn::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('return_number', $nextReturnNumber)->exists()) {
            $nextSeq++;
            $nextReturnNumber = 'PRET-' . str_pad($nextSeq, 4, '0', STR_PAD_LEFT);
        }

        $prefillPurchaseOrderId = $purchaseOrderId;
        $prefillGrnId = $goodsReceiptNoteId;
        $prefillVendorId = $goodsReceiptNote?->vendor_id ?: $purchaseOrder?->vendor_id;

        $firstWhId = $warehouses->first()?->id;

        $productsJson = $products->map(fn($p) => [
            'id' => $p->id,
            'name' => $p->name,
            'sku' => $p->sku ?: '',
            'price' => floatval(convert_from_base($p->cost_price ?: $p->unit_cost ?? 0)),
        ])->values()->toArray();

        $warehousesJson = $warehouses->map(fn($w) => [
            'id' => $w->id,
            'name' => $w->name,
        ])->values()->toArray();

        $prefillItemsJson = [];
        if ($mode === 'grn' && $goodsReceiptNote && $goodsReceiptNote->items) {
            $grnWhId = $goodsReceiptNote->warehouse_id ?? $firstWhId;
            $prefillItemsJson = $goodsReceiptNote->items->map(fn($i) => [
                'product_id'   => $i->product_id,
                'warehouse_id' => $i->warehouse_id ?? $grnWhId,
                'quantity'     => floatval(($i->accepted_qty > 0) ? $i->accepted_qty : (($i->received_qty > 0) ? $i->received_qty : 1)),
                'unit_price'   => floatval(convert_from_base($i->unit_rate ?? 0)),
            ])->values()->toArray();
        } elseif ($mode === 'po' && $purchaseOrder && $purchaseOrder->items) {
            $prefillItemsJson = $purchaseOrder->items->map(fn($i) => [
                'product_id'   => $i->product_id,
                'warehouse_id' => $i->warehouse_id ?? $firstWhId,
                'quantity'     => floatval($i->quantity),
                'unit_price'   => floatval(convert_from_base($i->unit_price ?? 0)),
            ])->values()->toArray();
        }

        return view('modules.purchase.returns.create', compact(
            'vendors', 'purchaseOrders', 'goodsReceiptNotes', 'purchaseOrder', 'goodsReceiptNote', 'warehouses', 'nextReturnNumber',
            'prefillPurchaseOrderId', 'prefillGrnId', 'prefillVendorId', 'products', 'mode',
            'productsJson', 'warehousesJson', 'prefillItemsJson'
        ));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizePurchase('purchase.returns.create');

        if (!$request->filled('vendor_id') && $request->filled('purchase_order_id')) {
            $po = PurchaseOrder::find($request->input('purchase_order_id'));
            if ($po) {
                $request->merge(['vendor_id' => $po->vendor_id]);
            }
        }
        if (!$request->filled('vendor_id') && $request->filled('goods_receipt_note_id')) {
            $grn = \App\Domains\Purchase\Models\GoodsReceiptNote::find($request->input('goods_receipt_note_id'));
            if ($grn) {
                $request->merge(['vendor_id' => $grn->vendor_id]);
            }
        }

        // Level 1: Auto-detect linked Vendor Bill if not explicitly provided
        if (!$request->filled('vendor_bill_id')) {
            $grnId = $request->input('goods_receipt_note_id');
            $poId  = $request->input('purchase_order_id');
            $foundBill = null;
            if ($grnId) {
                $foundBill = \App\Domains\Purchase\Models\VendorBill::where('goods_receipt_note_id', $grnId)
                    ->where('status', '!=', 'Cancelled')
                    ->latest('id')
                    ->first();
            }
            if (!$foundBill && $poId) {
                $foundBill = \App\Domains\Purchase\Models\VendorBill::where('purchase_order_id', $poId)
                    ->where('status', '!=', 'Cancelled')
                    ->latest('id')
                    ->first();
            }
            if ($foundBill) {
                $request->merge(['vendor_bill_id' => $foundBill->id]);
            }
        }

        $tenantId = require_tenant_id();
        $ownTenant = fn (string $table) => \Illuminate\Validation\Rule::exists($table, 'id')->where('tenant_id', $tenantId);

        $validated = $request->validate([
            'vendor_id'             => ['required', $ownTenant('vendors')],
            'purchase_order_id'     => ['nullable', $ownTenant('purchase_orders')],
            'goods_receipt_note_id' => ['nullable', $ownTenant('goods_receipt_notes')],
            'vendor_bill_id'        => ['nullable', $ownTenant('vendor_bills')],
            'return_number'         => ['required', 'string', 'max:255', 'unique:purchase_returns,return_number'],
            'return_date'           => ['required', 'date'],
            'reason'                => ['nullable', 'string'],
            'items'                 => ['required', 'array', 'min:1'],
            'items.*.product_id'    => ['required', 'exists:products,id'],
            'items.*.warehouse_id'  => ['required', 'exists:warehouses,id'],
            'items.*.quantity'      => ['required', 'numeric', 'min:0.0001'],
            'items.*.unit_price'    => ['required', 'numeric', 'min:0'],
            'items.*.serial_numbers' => ['nullable', 'string'],
        ]);

        if ($grnQtyError = PurchaseReturn::validateReturnQuantitiesAgainstGrn(
            $tenantId,
            !empty($validated['goods_receipt_note_id']) ? (int) $validated['goods_receipt_note_id'] : null,
            $validated['items']
        )) {
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => $grnQtyError], 422);
            }
            return redirect()->back()->withInput()->withErrors(['items' => $grnQtyError])->with('error', $grnQtyError);
        }

        $return = DB::transaction(function () use ($validated, $tenantId) {
            $totals = PurchaseReturn::calculateTotalsWithTax(
                $tenantId,
                !empty($validated['vendor_bill_id']) ? (int) $validated['vendor_bill_id'] : null,
                $validated['items'],
                true
            );

            $purchaseReturn = PurchaseReturn::create([
                'tenant_id'             => $tenantId,
                'vendor_id'             => $validated['vendor_id'],
                'purchase_order_id'     => $validated['purchase_order_id'] ?? null,
                'goods_receipt_note_id' => $validated['goods_receipt_note_id'] ?? null,
                'vendor_bill_id'        => $validated['vendor_bill_id'] ?? null,
                'return_number'         => $validated['return_number'],
                'return_date'           => $validated['return_date'],
                'status'                => 'Pending',
                'reason'                => $validated['reason'] ?? null,
                'total_amount'          => $totals['total_refund'],
                'total_refund_amount'   => $totals['total_refund'],
            ]);

            foreach ($validated['items'] as $idx => $item) {
                $lineCalc = $totals['lines'][$idx];
                PurchaseReturnItem::create([
                    'purchase_return_id' => $purchaseReturn->id,
                    'product_id'         => $item['product_id'],
                    'warehouse_id'       => $item['warehouse_id'],
                    'quantity'           => $item['quantity'],
                    'unit_price'         => $lineCalc['unit_price'],
                    'total_amount'       => $lineCalc['total_amount'],
                    'serial_numbers'     => $item['serial_numbers'] ?? null,
                ]);
            }

            return $purchaseReturn;
        });

        \App\Domains\Purchase\Services\PurchaseNotificationService::notifyReturnCreated($return);

        return redirect()->route('purchase.returns.show', $return->id)
            ->with('success', "Purchase Return {$return->return_number} recorded successfully.");
    }

    public function show(int $id): View
    {
        $this->authorizePurchase('purchase.returns.view');

        $return = $this->returnRepo->find($id);
        if (!$return) abort(404);

        $return->load([
            'vendor',
            'purchaseOrder',
            'goodsReceiptNote',
            'vendorBill',
            'items.product',
            'items.warehouse',
        ]);

        return view('modules.purchase.returns.show', compact('return'));
    }

    public function downloadPdf(int $id)
    {
        $this->authorizePurchase('purchase.returns.view');

        $return = $this->returnRepo->find($id);
        if (!$return) abort(404);

        $return->load([
            'vendor',
            'purchaseOrder',
            'goodsReceiptNote',
            'vendorBill',
            'items.product',
            'items.warehouse',
        ]);

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('modules.purchase.returns.pdf', compact('return'))
            ->setPaper('a4', 'portrait')
            ->setOptions([
                'isHtml5ParserEnabled' => true,
                'isRemoteEnabled' => true,
            ]);

        $fileName = 'Debit_Note_' . str_replace(['/', '\\', ' '], '_', $return->return_number) . '.pdf';

        return $pdf->download($fileName);
    }

    public function approve(int $id): RedirectResponse
    {
        $this->authorizePurchase('purchase.returns.approve');

        $purchaseReturn = $this->returnRepo->find($id);
        if (!$purchaseReturn) abort(404);

        if (!in_array($purchaseReturn->status, ['Pending', 'Draft'])) {
            return redirect()->back()->with('error', 'Only Pending or Draft Purchase Returns can be approved.');
        }

        DB::transaction(function () use ($purchaseReturn) {
            $tenantId = $purchaseReturn->tenant_id ?: require_tenant_id();

            // stock_effect = false: goods rejected at the gate (Weighbridge) never entered stock, so there is nothing to take out
            $itemsToIssue = $purchaseReturn->stock_effect === false ? [] : $purchaseReturn->items;

            foreach ($itemsToIssue as $item) {
                $serials = [];
                if (!empty($item->serial_numbers)) {
                    $serials = array_filter(array_map('trim', preg_split('/[\r\n,;]+/', $item->serial_numbers)));
                }

                \App\Domains\Inventory\Services\StockService::recordOutflow(
                    $tenantId,
                    (int) $item->product_id,
                    (int) $item->warehouse_id,
                    (float) $item->quantity,
                    'PurchaseReturn',
                    (int) $purchaseReturn->id,
                    $serials
                );
            }

            // Level 1: Auto-resolve bill if not explicitly linked, and adjust due amount
            $bill = null;
            if ($purchaseReturn->vendor_bill_id) {
                $bill = \App\Domains\Purchase\Models\VendorBill::find($purchaseReturn->vendor_bill_id);
            } elseif ($purchaseReturn->goods_receipt_note_id) {
                $bill = \App\Domains\Purchase\Models\VendorBill::where('goods_receipt_note_id', $purchaseReturn->goods_receipt_note_id)
                    ->where('status', '!=', 'Cancelled')
                    ->latest('id')
                    ->first();
            } elseif ($purchaseReturn->purchase_order_id) {
                $bill = \App\Domains\Purchase\Models\VendorBill::where('purchase_order_id', $purchaseReturn->purchase_order_id)
                    ->where('status', '!=', 'Cancelled')
                    ->latest('id')
                    ->first();
            }

            if ($bill) {
                if (!$purchaseReturn->vendor_bill_id) {
                    $purchaseReturn->vendor_bill_id = $bill->id;
                    $purchaseReturn->save();
                }
                $apply = min((float) $purchaseReturn->total_refund_amount, (float) $bill->due_amount);
                $bill->due_amount = max(0, (float) $bill->due_amount - $apply);
                // A bill On Hold (3-way match) keeps its hold: only releasing it may change that status (tracker 20)
                if (!$bill->isOnHold()) {
                    $bill->status = $bill->due_amount <= 0.001 ? 'Paid' : 'Partially Paid';
                }
                $bill->save();
            }

            $purchaseReturn->update(['status' => 'Completed']);
            event(new PurchaseReturnApproved($purchaseReturn));
        });

        \App\Domains\Purchase\Services\PurchaseNotificationService::notifyReturnApproved($purchaseReturn);

        return redirect()->route('purchase.returns.show', $purchaseReturn->id)
            ->with('success', $purchaseReturn->stock_effect === false
                ? "Purchase Return {$purchaseReturn->return_number} approved (goods rejected at the gate, no stock taken out)."
                : "Purchase Return {$purchaseReturn->return_number} approved and stock removed from inventory successfully.");
    }

    private function authorizePurchase(string $permission): void
    {
        abort_unless(
            app(AccessService::class)->allows(auth()->user(), $permission, [
                'tenant_id' => auth()->user()?->tenant_id,
            ]),
            403
        );
    }
}
