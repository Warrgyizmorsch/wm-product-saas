<?php

namespace App\Domains\Purchase\Controllers;

use App\Http\Controllers\Controller;
use App\Domains\Purchase\Repositories\VendorBillRepository;
use App\Domains\Purchase\Services\VendorBillService;
use App\Domains\Purchase\Models\GoodsReceiptNote;
use App\Domains\Purchase\Models\PurchaseOrder;
use App\Domains\Purchase\Models\VendorBill;
use App\Domains\Inventory\Models\Vendor;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Purchase\Events\BillPosted;
use App\Exports\VendorBillExport;
use Maatwebsite\Excel\Facades\Excel;
use Illuminate\Http\Request;

class VendorBillController extends Controller
{
    public function __construct(
        protected VendorBillRepository $billRepo,
        protected VendorBillService $billService
    ) {}

    protected function getPendingGrnsQuery(int $tenantId)
    {
        return GoodsReceiptNote::where('tenant_id', $tenantId)
            ->whereIn('status', ['Approved', 'Completed'])
            // a Production subcontract receipt's GRN written against the subcontract PO is billed like any PO GRN (SF-6);
            // one with no PO (rework slip / older receipt) is billed as a Service Bill from the receipt page
            ->where(fn ($q) => $q->whereNull('source_type')
                ->orWhere('source_type', '!=', \App\Domains\Purchase\Services\GoodsReceiptNoteService::SOURCE_SUBCONTRACT_RECEIPT)
                ->orWhereNotNull('purchase_order_id'))
            ->where(function ($q) {
                // Either missing Material Bill (vendorBill where vendor_id == grns.vendor_id)
                $q->where(function ($mq) {
                    $mq->whereDoesntHave('vendorBills', function ($vbq) {
                        $vbq->where('status', '!=', 'Cancelled')
                            ->whereColumn('vendor_bills.vendor_id', 'goods_receipt_notes.vendor_id');
                    })
                    // not covered by a bill made from the PO before receipt (tracker 20)
                    ->whereNotExists(function ($pb) {
                        $pb->select(\DB::raw(1))->from('vendor_bills as pob')
                            ->whereColumn('pob.purchase_order_id', 'goods_receipt_notes.purchase_order_id')
                            ->whereColumn('pob.vendor_id', 'goods_receipt_notes.vendor_id')
                            ->where('pob.is_po_bill', true)
                            ->where('pob.status', '!=', 'Cancelled');
                    });
                })
                // OR has 'to_pay' PO AND missing Freight Bill (vendorBill where vendor_id != grns.vendor_id)
                ->orWhere(function ($frq) {
                    $frq->whereHas('purchaseOrder', function ($poq) {
                        $poq->whereIn(\DB::raw('LOWER(freight_terms)'), ['to_pay', 'to pay']);
                    })
                    ->whereDoesntHave('vendorBills', function ($vbq) {
                        $vbq->where('status', '!=', 'Cancelled')
                            ->whereColumn('vendor_bills.vendor_id', '!=', 'goods_receipt_notes.vendor_id');
                    })
                    // the freight may also have been booked through a posted Landed Cost Voucher (tracker item 21)
                    ->whereDoesntHave('landedCostReceipts', function ($lcr) {
                        $lcr->whereHas('landedCostVoucher', fn ($v) => $v->where('status', 'Posted'));
                    });
                });
            })
            ->with([
                'purchaseOrder',
                'vendor',
                'warehouse',
                'items',
                'landedCostReceipts.landedCostVoucher',
                'vendorBills' => fn($vbq) => $vbq->where('status', '!=', 'Cancelled')->with('items')
            ]);
    }

    public function index(Request $request)
    {
        $this->authorize('viewAny', VendorBill::class);

        $tenantId = require_tenant_id();
        $bills = $this->billRepo->getPaginatedBills($request->all(), 15);

        $pendingGrnsCount = $this->getPendingGrnsQuery($tenantId)->count();

        $pendingFreightCount = \App\Domains\Sales\Models\DispatchOrder::where('tenant_id', $tenantId)
            ->pendingFreightBill()
            ->count();

        return view('modules.purchase.bills.index', compact('bills', 'pendingGrnsCount', 'pendingFreightCount'));
    }

    /**
     * Export Vendor Bills to Excel with custom columns and active query filters
     */
    public function export(Request $request)
    {
        $this->authorize('viewAny', VendorBill::class);
        $tenantId = tenant_id() ?? auth()->user()?->tenant_id ?? 1;

        return Excel::download(
            new VendorBillExport($tenantId, $request->all()),
            'vendor_bills_export_' . date('Y-m-d_His') . '.xlsx'
        );
    }

    public function pendingGrns(Request $request)
    {
        $this->authorize('viewAny', VendorBill::class);

        $tenantId = require_tenant_id();

        $query = $this->getPendingGrnsQuery($tenantId);

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('grn_number', 'like', "%{$search}%")
                  ->orWhereHas('vendor', fn($vq) => $vq->where('name', 'like', "%{$search}%"))
                  ->orWhereHas('purchaseOrder', fn($pq) => $pq->where('purchase_order_number', 'like', "%{$search}%"));
            });
        }

        $pendingGrns = $query->latest()->paginate(15);
        $pendingGrnsCount = $pendingGrns->total();

        $pendingFreightCount = \App\Domains\Sales\Models\DispatchOrder::where('tenant_id', $tenantId)
            ->pendingFreightBill()
            ->count();

        return view('modules.purchase.bills.pending', compact('pendingGrns', 'pendingGrnsCount', 'pendingFreightCount'));
    }

    public function pendingFreight(Request $request)
    {
        $this->authorize('viewAny', VendorBill::class);

        $tenantId = require_tenant_id();

        $query = \App\Domains\Sales\Models\DispatchOrder::where('tenant_id', $tenantId)
            ->pendingFreightBill()
            ->with(['transporter', 'customer', 'invoice', 'salesOrder']);

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('dispatch_number', 'like', "%{$search}%")
                  ->orWhere('lr_number', 'like', "%{$search}%")
                  ->orWhereHas('transporter', fn($tq) => $tq->where('name', 'like', "%{$search}%"))
                  ->orWhereHas('customer', fn($cq) => $cq->where('name', 'like', "%{$search}%"))
                  ->orWhereHas('invoice', fn($iq) => $iq->where('invoice_number', 'like', "%{$search}%"))
                  ->orWhereHas('salesOrder', fn($sq) => $sq->where('sales_order_number', 'like', "%{$search}%"));
            });
        }

        $pendingFreightDispatches = $query->latest()->paginate(15);
        $pendingFreightCount = $pendingFreightDispatches->total();

        $pendingGrnsCount = $this->getPendingGrnsQuery($tenantId)->count();

        return view('modules.purchase.bills.pending-freight', compact(
            'pendingFreightDispatches',
            'pendingFreightCount',
            'pendingGrnsCount'
        ));
    }

    public function create(Request $request)
    {
        $this->authorize('create', VendorBill::class);

        $tenantId = require_tenant_id();

        $grnId = $request->query('grn_id');
        $poId = $request->query('purchase_order_id');

        $selectedGrn = null;
        if ($grnId) {
            $selectedGrn = GoodsReceiptNote::where('tenant_id', $tenantId)
                ->with(['purchaseOrder', 'vendor', 'items.product', 'items.purchaseOrderItem'])
                ->find($grnId);
        }

        if (!$selectedGrn && $poId) {
            $selectedGrn = GoodsReceiptNote::where('tenant_id', $tenantId)
                ->where('purchase_order_id', $poId)
                ->whereIn('status', ['Approved', 'Completed'])
                ->with(['purchaseOrder', 'vendor', 'items.product', 'items.purchaseOrderItem'])
                ->latest()
                ->first();
        }

        if (!$selectedGrn) {
            $selectedGrn = GoodsReceiptNote::where('tenant_id', $tenantId)
                ->whereIn('status', ['Approved', 'Completed'])
                ->with(['purchaseOrder', 'vendor', 'items.product', 'items.purchaseOrderItem'])
                ->latest()
                ->first();
        }

        if (!$selectedGrn) {
            return redirect()->route('purchase.grns.index')
                ->with('error', 'No Approved Goods Receipt Note found to create a bill.');
        }

        $vendors = Vendor::where('tenant_id', $tenantId)->where('status', 'active')->get();
        $warehouses = Warehouse::where('tenant_id', $tenantId)->get();
        $availableAdvance = $selectedGrn ? $this->billService->getAvailableVendorAdvance($selectedGrn->vendor_id, $tenantId) : 0.0;

        return view('modules.purchase.bills.create', compact('selectedGrn', 'vendors', 'warehouses', 'availableAdvance'));
    }

    public function store(Request $request)
    {
        $this->authorize('create', VendorBill::class);

        $tenantId = require_tenant_id();

        $invoiceUniqueRule = \Illuminate\Validation\Rule::unique('vendor_bills', 'vendor_invoice_number')
            ->where(fn ($q) => $q
                ->where('tenant_id', $tenantId)
                ->where('vendor_id', (int) $request->input('vendor_id'))
                ->where('status', '!=', 'Cancelled'));

        $validated = $request->validate([
            'bill_date' => 'required|date',
            'due_date' => 'required|date|after_or_equal:bill_date',
            'purchase_order_id' => 'nullable|integer',
            'goods_receipt_note_id' => 'nullable|integer',
            'vendor_id' => 'required|integer|exists:vendors,id',
            'vendor_bill_number'    => ['nullable', 'string', 'max:255', $invoiceUniqueRule],
            'vendor_invoice_number' => ['nullable', 'string', 'max:255', $invoiceUniqueRule],
            'discount_type'         => 'nullable|string',
            'tax_type'              => 'nullable|string',
            'gst_type'              => 'nullable|string',
            'discount_amount'       => 'nullable|numeric|min:0',
            'order_tax_percent'     => 'nullable|numeric|min:0',
            'freight_terms'         => 'nullable|string',
            'freight_amount'        => 'nullable|numeric|min:0',
            'freight_tax_percent'   => 'nullable|numeric|min:0',
            'freight_tax_method'    => 'nullable|string',
            'freight_allocation_method' => 'nullable|string|in:by_amount,by_quantity,none,direct_expense',
            'adjustment'            => 'nullable|numeric',
            'tds_section_id'        => 'nullable|integer|exists:tds_sections,id',
            'tds_amount'            => 'nullable|numeric|min:0',
            'tds_overridden'        => 'nullable|boolean',
            'notes'                 => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'nullable|integer',
            'items.*.purchase_order_item_id' => 'nullable|integer',
            'items.*.goods_receipt_note_item_id' => 'nullable|integer',
            'items.*.quantity' => 'required|numeric|min:0.0001',
            'items.*.unit_price' => 'nullable|numeric|min:0',
            'items.*.unit_rate' => 'nullable|numeric|min:0',
            'items.*.discount_percent' => 'nullable|numeric|min:0',
            'items.*.discount_amount' => 'nullable|numeric|min:0',
            'items.*.tax_rate' => 'nullable|numeric|min:0',
            'items.*.tax_percentage' => 'nullable|numeric|min:0',
        ]);

        if (empty($validated['vendor_bill_number']) && !empty($validated['vendor_invoice_number'])) {
            $validated['vendor_bill_number'] = $validated['vendor_invoice_number'];
        }

        try {
            $bill = $this->billService->storeBill($validated, $tenantId);
        } catch (\InvalidArgumentException|\DomainException $e) {
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
            }
            return redirect()->back()->withInput()->withErrors(['bill_date' => $e->getMessage()]);
        }

        event(new BillPosted($bill));

        \App\Domains\Purchase\Services\PurchaseNotificationService::notifyBillCreated($bill);

        return redirect()->route('purchase.bills.show', $bill->id)
            ->with('success', "Vendor Bill {$bill->bill_number} created successfully.");
    }

    /** Bill made from the purchase order before any receipt (tracker 20): small form, the PO lines are billed in full. */
    public function createFromPo(int $order)
    {
        $this->authorize('create', VendorBill::class);
        $tenantId = require_tenant_id();

        $po = PurchaseOrder::withoutRbacScope()->where('tenant_id', $tenantId)->with(['vendor', 'items.product'])->findOrFail($order);

        return view('modules.purchase.bills.create-from-po', ['order' => $po]);
    }

    public function storeFromPo(Request $request, int $order)
    {
        $this->authorize('create', VendorBill::class);
        $tenantId = require_tenant_id();

        $po = PurchaseOrder::withoutRbacScope()->where('tenant_id', $tenantId)->findOrFail($order);

        $data = $request->validate([
            'bill_date' => 'required|date',
            'due_date' => 'nullable|date|after_or_equal:bill_date',
            'vendor_invoice_number' => ['nullable', 'string', 'max:255', \Illuminate\Validation\Rule::unique('vendor_bills', 'vendor_invoice_number')
                ->where(fn ($q) => $q->where('tenant_id', $tenantId)->where('vendor_id', $po->vendor_id)->where('status', '!=', 'Cancelled'))],
            'notes' => 'nullable|string|max:1000',
        ]);

        try {
            $bill = $this->billService->createBillFromPo($po, $tenantId, $data['vendor_invoice_number'] ?? null, $data['bill_date'], $data['due_date'] ?? null, $data['notes'] ?? null);
        } catch (\InvalidArgumentException|\DomainException $e) {
            return redirect()->back()->withInput()->with('error', $e->getMessage());
        }

        \App\Domains\Purchase\Services\PurchaseNotificationService::notifyBillCreated($bill);

        return redirect()->route('purchase.bills.show', $bill->id)
            ->with('success', "Vendor Bill {$bill->bill_number} created from purchase order {$po->purchase_order_number}. Its first GRN will be linked to it; later GRNs of this order are not billed again.");
    }

    /** TDS the bill form shows while it is filled in (JSON). */
    public function tdsPreview(Request $request, \App\Domains\Purchase\Services\VendorBillTdsService $tds)
    {
        $this->authorize('create', VendorBill::class);

        $validated = $request->validate([
            'vendor_id' => 'required|integer',
            'base' => 'required|numeric|min:0',
            'bill_date' => 'nullable|date',
            'tds_section_id' => 'nullable|integer',
        ]);

        return response()->json($tds->preview(
            (int) $validated['vendor_id'],
            (float) $validated['base'],
            $validated['bill_date'] ?? now()->toDateString(),
            filled($validated['tds_section_id'] ?? null) ? (int) $validated['tds_section_id'] : null,
        ));
    }

    public function show(int $id)
    {
        $tenantId = require_tenant_id();
        $bill = $this->billRepo->findWithDetails($id);
        if ($bill) {
            $this->authorize('view', $bill);
        }
        $poId = $bill ? ($bill->purchase_order_id ?? $bill->goodsReceiptNote?->purchase_order_id) : null;
        $availableAdvance = $bill ? $this->billService->getAvailableVendorAdvance($bill->vendor_id, $tenantId, $poId) : 0.0;
        return view('modules.purchase.bills.show', compact('bill', 'availableAdvance'));
    }

    public function applyAdvance(int $id)
    {
        $tenantId = require_tenant_id();
        $bill = $this->billRepo->find($id);
        if (!$bill) abort(404);
        $this->authorize('update', $bill);

        try {
            $res = $this->billService->applyAdvanceCredit($bill, $tenantId);
        } catch (\InvalidArgumentException $e) {
            return redirect()->route('purchase.bills.show', $id)->with('error', $e->getMessage());
        }
        if ($res) {
            return redirect()->route('purchase.bills.show', $id)
                ->with('success', 'Vendor Advance Credit applied successfully!');
        }

        return redirect()->route('purchase.bills.show', $id)
            ->with('error', 'No available vendor advance credit found to apply.');
    }

    public function update(Request $request, int $id)
    {
        $bill = $this->billRepo->find($id);
        if (!$bill) abort(404);
        $this->authorize('update', $bill);

        $validated = $request->validate([
            'due_date' => 'required|date',
            'notes' => 'nullable|string',
        ]);

        $this->billRepo->update($bill, $validated);

        return redirect()->route('purchase.bills.show', $id)
            ->with('success', 'Vendor bill updated successfully.');
    }

    public function destroy(int $id)
    {
        $bill = $this->billRepo->find($id);
        if (!$bill) abort(404);
        $this->authorize('update', $bill);

        $bill->delete();

        return redirect()->route('purchase.bills.index')
            ->with('success', 'Vendor bill deleted successfully.');
    }

    public function detailPartial(int $id)
    {
        $bill = $this->billRepo->findWithDetails($id);
        if (!$bill) {
            abort(404);
        }
        $this->authorize('view', $bill);

        return view('modules.purchase.bills.detail-partial', compact('bill'));
    }

    public function createService(Request $request)
    {
        $this->authorize('create', VendorBill::class);

        $tenantId = require_tenant_id();

        $mode = $request->query('mode', $request->query('dispatch_order_id') ? 'outbound' : ($request->query('grn_id') ? 'inbound' : 'outbound'));

        $grnId = $request->query('grn_id');
        $selectedGrn = null;
        if ($grnId) {
            $selectedGrn = GoodsReceiptNote::where('tenant_id', $tenantId)
                ->with(['purchaseOrder', 'vendor'])
                ->find($grnId);
        }

        $dispatchId = $request->query('dispatch_order_id') ?? $request->query('dispatch_id');
        $selectedDispatch = null;
        if ($dispatchId) {
            $selectedDispatch = \App\Domains\Sales\Models\DispatchOrder::where('tenant_id', $tenantId)
                ->with('transporter')
                ->find($dispatchId);
        }

        // Auto-extract form information from Dispatch / GRN payload
        $prefilledVendorId    = $request->query('vendor_id');
        $prefilledAmount      = $request->query('amount');
        $prefilledInvoice     = $request->query('vendor_invoice_number');
        $prefilledNotes       = $request->query('notes');
        $prefilledServiceHead = $request->query('service_head');
        $prefilledGstType     = $request->query('gst_type');
        $prefilledTaxRate     = $request->query('tax_rate');

        if ($selectedDispatch) {
            $transporter = $selectedDispatch->transporter;
            $prefilledVendorId = $prefilledVendorId ?: ($transporter?->vendor_id ?? null);
            if (!$prefilledVendorId && $transporter) {
                $matchedVendor = Vendor::where('tenant_id', $tenantId)
                    ->where(function ($q) use ($transporter) {
                        $q->where('name', $transporter->name);
                        if (!empty($transporter->gstin) && \Illuminate\Support\Facades\Schema::hasColumn('vendors', 'gstin')) {
                            $q->orWhere('gstin', $transporter->gstin);
                        }
                    })->first();
                if ($matchedVendor) {
                    $prefilledVendorId = $matchedVendor->id;
                }
            }
            if (!$prefilledVendorId) {
                $prefilledVendorId = $selectedDispatch->transporter_id;
            }

            $prefilledAmount      = $prefilledAmount      ?: ($selectedDispatch->freight_amount > 0 ? convert_from_base((float) $selectedDispatch->freight_amount) : null);
            $prefilledInvoice     = $prefilledInvoice     ?: ('LR-' . ($selectedDispatch->lr_number ?: ($selectedDispatch->dispatch_number ?? $selectedDispatch->id)));
            $prefilledNotes       = $prefilledNotes       ?: "Freight Obligation Bill for Dispatch #{$selectedDispatch->dispatch_number} | Customer: " . ($selectedDispatch->customer?->name ?? 'N/A') . " | Vehicle: " . ($selectedDispatch->vehicle_number ?: 'N/A');
            $prefilledServiceHead = $prefilledServiceHead ?: 'Freight & Transport';
            $prefilledGstType     = $prefilledGstType     ?: 'rcm';
            $prefilledTaxRate     = $prefilledTaxRate     ?: 5;
        } elseif ($selectedGrn) {
            $prefilledVendorId    = $prefilledVendorId    ?: $selectedGrn->vendor_id;
            // a Production subcontract receipt's GRN is billed as job work
            $isJobWork = $selectedGrn->source_type === \App\Domains\Purchase\Services\GoodsReceiptNoteService::SOURCE_SUBCONTRACT_RECEIPT;
            $prefilledServiceHead = $prefilledServiceHead ?: ($isJobWork ? 'Job Work' : 'Freight & Transport');
            $prefilledNotes       = $prefilledNotes       ?: ($isJobWork ? (string) $selectedGrn->notes : null);

            // Freight agreed on the PO (To Pay terms): PO freight x this GRN's accepted qty / PO ordered qty (tracker item 21).
            // The transporter is not on the PO, so the vendor is still chosen by hand.
            if (!$isJobWork && ($prefilledServiceHead === 'Freight & Transport') && !$prefilledAmount) {
                $share = app(\App\Domains\Purchase\Services\LandedCostService::class)
                    ->poFreightShare($selectedGrn, (float) $selectedGrn->items()->sum('accepted_qty'));
                if ($share > 0) {
                    $prefilledVendorId = null; // the GRN's own vendor is the material supplier, not the transporter
                    $prefilledAmount   = convert_from_base($share);
                    $prefilledNotes    = $prefilledNotes ?: "Freight agreed on PO {$selectedGrn->purchaseOrder?->purchase_order_number} (To Pay) for GRN {$selectedGrn->grn_number}";
                }
            }
        }

        $grns = GoodsReceiptNote::where('tenant_id', $tenantId)
            ->whereIn('status', ['Approved', 'Completed'])
            ->with('vendor')
            ->orderBy('id', 'desc')
            ->get();

        $dispatches = \App\Domains\Sales\Models\DispatchOrder::where('tenant_id', $tenantId)
            ->where('freight_amount', '>', 0)
            ->with('transporter')
            ->latest('id')
            ->get();

        $vendors = Vendor::where('tenant_id', $tenantId)->get();
        $transporterVendorIds = [];
        if (\Illuminate\Support\Facades\Schema::hasColumn('transporters', 'vendor_id')) {
            $transporterVendorIds = \App\Domains\Platform\Models\Transporter::where('tenant_id', $tenantId)
                ->whereNotNull('vendor_id')
                ->pluck('vendor_id')
                ->toArray();
        }

        $vendors->each(function ($v) use ($transporterVendorIds) {
            $nameLower = strtolower($v->name);
            $v->is_transporter = in_array($v->id, $transporterVendorIds)
                || str_contains($nameLower, 'logistics')
                || str_contains($nameLower, 'transport')
                || str_contains($nameLower, 'express')
                || str_contains($nameLower, 'carrier');
            $v->type_label = $v->is_transporter ? 'Transporter / Logistics' : 'Supplier / Vendor';
        });

        $prefilled = [
            'vendor_id'             => $prefilledVendorId,
            'amount'                => $prefilledAmount,
            'vendor_invoice_number' => $prefilledInvoice,
            'notes'                 => $prefilledNotes,
            'service_head'          => $prefilledServiceHead,
            'gst_type'              => $prefilledGstType,
            'tax_rate'              => $prefilledTaxRate,
        ];

        $payableLedgers = app(\App\Domains\Accounting\Services\AccountResolverService::class)->payableLedgerOptions($tenantId);

        return view('modules.purchase.bills.create-service', compact(
            'mode',
            'grns',
            'selectedGrn',
            'dispatches',
            'selectedDispatch',
            'vendors',
            'prefilled',
            'payableLedgers'
        ));
    }

    public function storeService(Request $request)
    {
        $this->authorize('create', VendorBill::class);

        $tenantId = require_tenant_id();

        $invoiceUniqueRule = \Illuminate\Validation\Rule::unique('vendor_bills', 'vendor_invoice_number')
            ->where(fn ($q) => $q
                ->where('tenant_id', $tenantId)
                ->where('vendor_id', (int) $request->input('vendor_id'))
                ->where('status', '!=', 'Cancelled'));

        $validated = $request->validate([
            'vendor_id'             => 'required|integer|exists:vendors,id',
            'goods_receipt_note_id' => 'nullable|integer|exists:goods_receipt_notes,id',
            'dispatch_order_id'     => 'nullable|integer|exists:dispatch_orders,id',
            'service_head'          => 'required|string',
            'amount'                => 'required|numeric|min:0.01',
            'tax_rate'              => 'required|numeric|min:0',
            'gst_type'              => 'required|string|in:cgst_sgst,igst,rcm,rcm_cgst_sgst,rcm_igst',
            'bill_date'             => 'required|date',
            'due_date'              => 'required|date|after_or_equal:bill_date',
            'vendor_invoice_number' => ['nullable', 'string', 'max:255', $invoiceUniqueRule],
            'tds_section_id'        => 'nullable|integer|exists:tds_sections,id',
            'tds_amount'            => 'nullable|numeric|min:0',
            'tds_overridden'        => 'nullable|boolean',
            'payable_account_id'    => 'nullable|integer|exists:chart_of_accounts,id',
            'notes'                 => 'nullable|string',
        ]);

        try {
            app(\App\Domains\Accounting\Services\FiscalPeriodService::class)
                ->assertOpenPeriodForDate(\Carbon\Carbon::parse($validated['bill_date']));
        } catch (\InvalidArgumentException|\DomainException $e) {
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
            }
            return redirect()->back()->withInput()->withErrors(['bill_date' => $e->getMessage()]);
        }

        $rawAmount  = (float) $validated['amount'];
        $subtotal   = convert_to_base($rawAmount);
        $taxRate    = (float) $validated['tax_rate'];
        $gstType    = $validated['gst_type'];
        $isRcm      = in_array($gstType, ['rcm', 'rcm_cgst_sgst', 'rcm_igst']);
        $isIgst     = in_array($gstType, ['igst', 'rcm_igst']);

        $taxAmount  = ($subtotal * $taxRate) / 100;
        $grandTotal = $isRcm ? $subtotal : ($subtotal + $taxAmount);

        $cgstAmount = $isIgst ? 0 : round($taxAmount / 2, 4);
        $sgstAmount = $isIgst ? 0 : round($taxAmount - $cgstAmount, 4);
        $igstAmount = $isIgst ? round($taxAmount, 4) : 0;

        $billNumber = $this->billRepo->getNextBillNumber($tenantId);

        $grn = !empty($validated['goods_receipt_note_id'])
            ? GoodsReceiptNote::find($validated['goods_receipt_note_id'])
            : null;

        $dispatchOrder = !empty($validated['dispatch_order_id'])
            ? \App\Domains\Sales\Models\DispatchOrder::find($validated['dispatch_order_id'])
            : null;

        $serviceHead = $validated['service_head'];
        // The head always leads the notes: PostPurchaseBillJournal picks the
        // expense ledger (Insurance, Customs, Loading ...) from it, so user notes
        // must not replace it.
        $notesParts = ["{$serviceHead} Service Charge"];
        if (!empty($validated['notes'])) {
            $notesParts[] = $validated['notes'];
        }
        if ($dispatchOrder) {
            $notesParts[] = "Dispatch #{$dispatchOrder->dispatch_number}";
        }
        if ($grn) {
            $notesParts[] = "GRN #{$grn->grn_number}";
        }
        $notes = implode(' | ', array_filter($notesParts));

        try {
            $bill = DB::transaction(function () use (
                $tenantId, $billNumber, $validated, $grn, $dispatchOrder,
                $gstType, $subtotal, $taxAmount, $cgstAmount, $sgstAmount,
                $igstAmount, $grandTotal, $taxRate, $notes
            ) {
                $bill = \App\Domains\Purchase\Models\VendorBill::create([
                    'tenant_id'             => $tenantId,
                    'company_id'            => require_company_id(),
                    'branch_id'             => require_branch_id(),
                    'bill_number'           => $billNumber,
                    'vendor_invoice_number' => $validated['vendor_invoice_number'] ?: "SRV-BILL-" . time(),
                    'vendor_id'             => (int) $validated['vendor_id'],
                    'goods_receipt_note_id' => $grn?->id,
                    'dispatch_order_id'     => $dispatchOrder?->id,
                    'purchase_order_id'     => $grn?->purchase_order_id,
                    'bill_date'             => $validated['bill_date'],
                    'due_date'              => $validated['due_date'],
                    'status'                => 'Unpaid',
                    'gst_type'              => $gstType,
                    'subtotal'              => $subtotal,
                    'tax_amount'            => $taxAmount,
                    'cgst_amount'           => $cgstAmount,
                    'sgst_amount'           => $sgstAmount,
                    'igst_amount'           => $igstAmount,
                    'grand_total'           => $grandTotal,
                    'paid_amount'           => 0,
                    'due_amount'            => round($grandTotal, 4),
                    'payable_account_id'    => !empty($validated['payable_account_id']) ? (int) $validated['payable_account_id'] : null,
                    ...\App\Domains\Purchase\Services\VendorBillTdsService::fromInput($validated),
                    'notes'                 => $notes,
                    'created_by'            => auth()->id() ?: 1,
                ]);

                \App\Domains\Purchase\Models\VendorBillItem::create([
                    'tenant_id'      => $tenantId,
                    'vendor_bill_id' => $bill->id,
                    'quantity'       => 1,
                    'unit_rate'      => $subtotal,
                    'tax_percentage' => $taxRate,
                    'total_amount'   => $grandTotal,
                ]);

                app(\App\Domains\Accounting\Listeners\PostPurchaseBillJournal::class)
                    ->handle(new \App\Domains\Purchase\Events\BillPosted($bill));

                return $bill;
            });
        } catch (\InvalidArgumentException|\DomainException $e) {
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
            }
            return redirect()->back()->withInput()->withErrors(['bill_date' => $e->getMessage()]);
        }

        // Dispatch BillPosted event for any additional listeners
        event(new \App\Domains\Purchase\Events\BillPosted($bill));

        \App\Domains\Purchase\Services\PurchaseNotificationService::notifyBillCreated($bill);

        return redirect()->route('purchase.bills.show', $bill->id)
            ->with('success', "Service Bill {$bill->bill_number} created successfully.");
    }

    public function downloadPdf($id)
    {
        $tenantId = require_tenant_id();
        $bill = VendorBill::where('tenant_id', $tenantId)
            ->with(['vendor', 'purchaseOrder', 'goodsReceiptNote', 'items.product'])
            ->findOrFail($id);

        $this->authorize('view', $bill);

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('modules.purchase.bills.pdf', compact('bill'));
        return $pdf->download("Bill_{$bill->bill_number}.pdf");
    }
}
