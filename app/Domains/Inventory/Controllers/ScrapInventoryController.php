<?php

namespace App\Domains\Inventory\Controllers;

use App\Domains\CRM\Models\Customer;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\ScrapDisposal;
use App\Domains\Inventory\Models\ScrapStock;
use App\Domains\Inventory\Services\ScrapDisposalService;
use App\Domains\Platform\Models\PaymentTerm;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ScrapInventoryController extends Controller
{
    public function __construct(
        private readonly ScrapDisposalService $disposalService
    ) {}

    private function checkPermission(string|array $permissions): void
    {
        $user = auth()->user();
        if (!$user) {
            abort(401);
        }
        if ($user->hasRole('super_admin')) {
            return;
        }

        $access = app(\App\Services\Access\AccessService::class);
        foreach ((array) $permissions as $perm) {
            if ($access->allows($user, $perm, ['tenant_id' => $user->tenant_id])) {
                return;
            }
        }

        abort(403, 'Unauthorized action.');
    }

    public function index(Request $request): View
    {
        $this->checkPermission(['sales.scrap_invoices.view', 'sales.scrap_invoices.manage', 'inventory.warehouses.manage', 'inventory.products.view', 'production.quality.manage']);

        $tenantId = require_tenant_id();

        $query = ScrapStock::query()
            ->where('tenant_id', $tenantId)
            ->with(['product.uom', 'uom', 'sourceOrder', 'sourceWarehouse', 'recorder'])
            ->latest('id');

        if ($request->filled('origin_type')) {
            $query->where('origin_type', $request->input('origin_type'));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }
        if ($request->filled('product_id')) {
            $query->where('product_id', $request->input('product_id'));
        }
        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('scrap_code', 'like', "%{$search}%")
                  ->orWhere('origin_reference', 'like', "%{$search}%")
                  ->orWhere('reason', 'like', "%{$search}%")
                  ->orWhereHas('product', function ($pq) use ($search) {
                      $pq->where('name', 'like', "%{$search}%")
                         ->orWhere('sku', 'like', "%{$search}%");
                  });
            });
        }

        $stocks = $query->paginate(20)->withQueryString();

        $baseStats = ScrapStock::where('tenant_id', $tenantId);
        $stats = [
            'pending_count' => (clone $baseStats)->where('status', ScrapStock::STATUS_PENDING)->count(),
            'partial_count' => (clone $baseStats)->where('status', ScrapStock::STATUS_PARTIAL)->count(),
            'disposed_count' => (clone $baseStats)->where('status', ScrapStock::STATUS_DISPOSED)->count(),
            'remaining_value' => (float) (clone $baseStats)->selectRaw('COALESCE(SUM(remaining_qty * unit_cost), 0) as val')->value('val'),
        ];

        $products = Product::where('tenant_id', $tenantId)->orderBy('name')->get(['id', 'name', 'sku']);

        return view('modules.inventory.scrap.index', compact('stocks', 'stats', 'products'));
    }

    public function disposals(Request $request): View
    {
        $this->checkPermission(['sales.scrap_invoices.view', 'sales.scrap_invoices.manage', 'inventory.warehouses.manage', 'production.quality.manage']);

        $tenantId = require_tenant_id();

        $query = ScrapDisposal::query()
            ->where('tenant_id', $tenantId)
            ->with(['customer', 'invoice', 'creator', 'allocations.scrapStock'])
            ->latest('id');

        if ($request->filled('mode')) {
            $query->where('mode', $request->input('mode'));
        }
        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('disposal_number', 'like', "%{$search}%")
                  ->orWhere('reason', 'like', "%{$search}%")
                  ->orWhere('gate_pass_no', 'like', "%{$search}%")
                  ->orWhere('vehicle_no', 'like', "%{$search}%")
                  ->orWhereHas('customer', fn ($cq) => $cq->where('name', 'like', "%{$search}%"));
            });
        }

        $disposals = $query->paginate(20)->withQueryString();

        return view('modules.inventory.scrap.disposals.index', compact('disposals'));
    }

    public function create(Request $request): View
    {
        $this->checkPermission(['sales.scrap_invoices.manage', 'inventory.warehouses.manage', 'production.quality.manage']);

        $tenantId = require_tenant_id();

        $pendingStocks = ScrapStock::query()
            ->where('tenant_id', $tenantId)
            ->where('remaining_qty', '>', 0)
            ->with(['product.uom', 'uom'])
            ->orderBy('recorded_at')
            ->orderBy('id')
            ->get();

        $productIds = $pendingStocks->pluck('product_id')->unique()->values();
        $products = Product::where('tenant_id', $tenantId)
            ->whereIn('id', $productIds)
            ->with('uom')
            ->orderBy('name')
            ->get(['id', 'name', 'sku', 'uom_id', 'gst_rate']);

        $batchesJson = $pendingStocks->map(function (ScrapStock $s) {
            return [
                'id' => $s->id,
                'code' => $s->scrap_code,
                'product_id' => $s->product_id,
                'origin' => $s->originLabel(),
                'origin_type' => $s->origin_type,
                'ref' => $s->origin_reference ?? '—',
                'date' => $s->recorded_at?->format('Y-m-d') ?? $s->created_at?->format('Y-m-d'),
                'remaining' => (float) $s->remaining_qty,
                'initial' => (float) $s->initial_qty,
                'unit_cost' => (float) $s->unit_cost,
                'uom' => $s->uom?->code ?? $s->product?->uom?->code ?? 'Unit',
            ];
        })->values();

        $productsJson = $products->map(function (Product $p) {
            return [
                'id' => $p->id,
                'name' => $p->name,
                'sku' => $p->sku ?? '',
                'uom' => $p->uom?->code ?? 'Unit',
                'gst_rate' => (float) ($p->gst_rate ?? 18),
            ];
        })->values();

        $customers = Customer::query()->orderBy('name')->get(['id', 'name', 'company_name', 'gstin']);
        $paymentTerms = PaymentTerm::query()->where('is_active', true)->orderBy('due_days')->get(['id', 'name', 'due_days']);
        $nextNumber = $this->disposalService->generateNextNumber($tenantId);

        $preselectedBatchId = $request->integer('batch_id') ?: null;

        return view('modules.inventory.scrap.disposals.create', compact(
            'products',
            'customers',
            'paymentTerms',
            'nextNumber',
            'batchesJson',
            'productsJson',
            'preselectedBatchId'
        ));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->checkPermission(['sales.scrap_invoices.manage', 'inventory.warehouses.manage', 'production.quality.manage']);

        $tenantId = require_tenant_id();

        $validated = $request->validate([
            'mode' => 'required|in:sold,disposed',
            'customer_id' => 'nullable|required_if:mode,sold|integer',
            'disposal_date' => 'required|date',
            'due_date' => 'nullable|date|after_or_equal:disposal_date',
            'payment_terms' => 'nullable|string|max:100',
            'reason' => 'nullable|required_if:mode,disposed|string|max:255',
            'witnessed_by' => 'nullable|string|max:150',
            'gate_pass_no' => 'nullable|string|max:100',
            'vehicle_no' => 'nullable|string|max:100',
            'tax_type' => 'nullable|in:item_wise_tax,without_tax',
            'gst_type' => 'nullable|in:cgst_sgst,igst',
            'notes' => 'nullable|string|max:2000',
            'lines' => 'required|array|min:1',
            'lines.*.product_id' => 'required|integer',
            'lines.*.unit_price' => 'nullable|numeric|min:0',
            'lines.*.tax_rate' => 'nullable|numeric|min:0|max:100',
            'lines.*.allocations' => 'required|array|min:1',
            'lines.*.allocations.*.scrap_stock_id' => 'required|integer',
            'lines.*.allocations.*.quantity' => 'required|numeric|gt:0',
        ]);

        try {
            $disposal = $this->disposalService->createDisposal($tenantId, $validated, (int) auth()->id());
        } catch (\Throwable $e) {
            return redirect()->back()->withInput()->with('error', $e->getMessage());
        }

        $msg = $disposal->mode === ScrapDisposal::MODE_SOLD
            ? "Scrap sale {$disposal->disposal_number} recorded" . ($disposal->invoice ? " and Draft Invoice {$disposal->invoice->invoice_number} created." : '.')
            : "Disposal memo {$disposal->disposal_number} logged successfully.";

        return redirect()->route('inventory.scrap.disposals.show', $disposal->id)->with('success', $msg);
    }

    public function show(int $disposal): View
    {
        $this->checkPermission(['sales.scrap_invoices.view', 'sales.scrap_invoices.manage', 'inventory.warehouses.manage', 'production.quality.manage']);

        $tenantId = require_tenant_id();

        $record = ScrapDisposal::query()
            ->where('tenant_id', $tenantId)
            ->with(['customer', 'invoice', 'creator', 'lines.product.uom', 'lines.allocations.scrapStock'])
            ->findOrFail($disposal);

        return view('modules.inventory.scrap.disposals.show', ['disposal' => $record]);
    }

    public function markDispatched(int $disposal): RedirectResponse
    {
        $this->checkPermission(['sales.scrap_invoices.manage', 'inventory.warehouses.manage', 'production.quality.manage']);

        $tenantId = require_tenant_id();
        $record = ScrapDisposal::where('tenant_id', $tenantId)->findOrFail($disposal);

        if ($record->isDispatched()) {
            return redirect()->back()->with('info', "Disposal {$record->disposal_number} is already marked dispatched.");
        }

        $record->update([
            'dispatch_status' => ScrapDisposal::DISPATCH_DISPATCHED,
            'dispatched_at' => now(),
            'dispatched_by' => auth()->id(),
        ]);

        return redirect()->back()->with('success', "Disposal {$record->disposal_number} marked as dispatched.");
    }

    public function gatePass(int $disposal): View
    {
        $this->checkPermission(['sales.scrap_invoices.view', 'sales.scrap_invoices.manage', 'inventory.warehouses.manage', 'production.quality.manage']);

        $tenantId = require_tenant_id();
        $record = ScrapDisposal::query()
            ->where('tenant_id', $tenantId)
            ->with(['customer', 'invoice', 'creator', 'dispatcher', 'lines.product.uom', 'lines.allocations.scrapStock'])
            ->findOrFail($disposal);

        return view('modules.inventory.scrap.disposals.gate-pass', ['disposal' => $record]);
    }

    public function restoreReversedStock(int $disposal): RedirectResponse
    {
        $this->checkPermission(['sales.scrap_invoices.manage', 'inventory.warehouses.manage']);

        $tenantId = require_tenant_id();
        try {
            $restored = $this->disposalService->restoreScrapDisposal($tenantId, $disposal, (int) auth()->id(), 'Manual return after invoice credit note/cancellation');
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }

        return redirect()->back()->with('success', "Scrap stock restored for {$restored->disposal_number}.");
    }
}
