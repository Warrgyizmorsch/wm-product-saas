<?php

namespace App\Domains\StockCorrection\Controllers;

use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\ProductWarehouseStock;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Production\Models\PlantProductionLog;
use App\Domains\Production\Models\ProductionOrder;
use App\Domains\Purchase\Models\PurchaseOrder;
use App\Domains\Purchase\Models\VendorBill;
use App\Domains\Sales\Models\SalesOrder;
use App\Domains\StockCorrection\Models\StockCorrection;
use App\Domains\StockCorrection\Services\StockCorrectionService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class StockCorrectionController extends Controller
{
    public function __construct(private readonly StockCorrectionService $service)
    {
    }

    public function index(Request $request)
    {
        $corrections = StockCorrection::with(['fromProduct.uom', 'toProduct.uom', 'warehouse', 'requester'])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->when($request->filled('warehouse_id'), fn ($q) => $q->where('warehouse_id', (int) $request->query('warehouse_id')))
            ->when($request->filled('search'), fn ($q) => $q->where('correction_number', 'like', '%' . $request->query('search') . '%'))
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        $counts = StockCorrection::selectRaw('status, count(*) c')->groupBy('status')->pluck('c', 'status');
        $warehouses = Warehouse::where('status', 'active')->orderBy('name')->get(['id', 'name']);

        return view('modules.stock_correction.index', compact('corrections', 'counts', 'warehouses'));
    }

    public function create()
    {
        return view('modules.stock_correction.form', $this->formData() + ['correction' => null]);
    }

    public function store(Request $request)
    {
        try {
            $c = $this->service->save(null, $this->validated($request), require_tenant_id(), Auth::id());
            if ($request->input('action') === 'submit') {
                $this->service->submit($c);
            }
        } catch (ValidationException $e) {
            throw $e;
        } catch (\InvalidArgumentException $e) {
            return back()->withInput()->withErrors(['from_quantity' => $e->getMessage()])->with('error', $e->getMessage());
        }

        return redirect()->route('stock-corrections.show', $c->id)->with('success', __('stock_correction.saved', ['number' => $c->correction_number]));
    }

    public function show(int $correction)
    {
        $c = StockCorrection::with(['fromProduct.uom', 'toProduct.uom', 'warehouse', 'requester', 'decider', 'processLogs.user'])->findOrFail($correction);

        $source = $this->resolveSourceLink($c);

        return view('modules.stock_correction.show', ['c' => $c, 'source' => $source, 'canApprove' => $this->canApprove()]);
    }

    public function edit(int $correction)
    {
        $c = StockCorrection::findOrFail($correction);
        if (! $c->isEditable()) {
            return redirect()->route('stock-corrections.show', $c->id)->with('error', __('stock_correction.not_editable'));
        }

        return view('modules.stock_correction.form', $this->formData() + ['correction' => $c]);
    }

    public function update(Request $request, int $correction)
    {
        $c = StockCorrection::findOrFail($correction);
        try {
            $c = $this->service->save($c, $this->validated($request), require_tenant_id(), Auth::id());
            if ($request->input('action') === 'submit') {
                $this->service->submit($c);
            }
        } catch (ValidationException $e) {
            throw $e;
        } catch (\InvalidArgumentException $e) {
            return back()->withInput()->withErrors(['from_quantity' => $e->getMessage()])->with('error', $e->getMessage());
        }

        return redirect()->route('stock-corrections.show', $c->id)->with('success', __('stock_correction.saved', ['number' => $c->correction_number]));
    }

    public function submit(int $correction)
    {
        return $this->act($correction, fn (StockCorrection $c) => $this->service->submit($c), 'submitted_msg');
    }

    public function approve(Request $request, int $correction)
    {
        abort_unless($this->canApprove(), 403);

        return $this->act($correction, fn (StockCorrection $c) => $this->service->approve($c, Auth::id(), $request->input('note')), 'approved_msg');
    }

    public function reject(Request $request, int $correction)
    {
        abort_unless($this->canApprove(), 403);

        return $this->act($correction, fn (StockCorrection $c) => $this->service->reject($c, Auth::id(), $request->input('note')), 'rejected_msg');
    }

    public function cancel(int $correction)
    {
        return $this->act($correction, fn (StockCorrection $c) => $this->service->cancel($c), 'cancelled_msg');
    }

    public function qc(int $correction, string $stage)
    {
        return redirect()->route('stock-corrections.show', $correction)->with('info', 'QC checks are no longer linked to Stock Corrections.');
    }

    public function processStart(int $correction)
    {
        return $this->act($correction, fn (StockCorrection $c) => $this->service->startProcess($c, Auth::id()), 'process_started_msg');
    }

    public function processLog(Request $request, int $correction)
    {
        $data = $request->validate(['entry' => 'required|string|max:1000', 'quantity' => 'nullable|numeric|min:0']);

        return $this->act($correction, fn (StockCorrection $c) => $this->service->logProcess($c, $data['entry'], $data['quantity'] ?? null, Auth::id()), 'process_logged_msg');
    }

    public function processFinish(int $correction)
    {
        return $this->act($correction, fn (StockCorrection $c) => $this->service->finishProcess($c, Auth::id()), 'process_finished_msg');
    }

    public function complete(int $correction)
    {
        return $this->act($correction, fn (StockCorrection $c) => $this->service->complete($c, Auth::id()), 'completed_msg');
    }

    public function scrap(int $correction)
    {
        return redirect()->route('stock-corrections.show', $correction);
    }

    private function act(int $id, callable $fn, string $messageKey)
    {
        $c = StockCorrection::findOrFail($id);
        try {
            $fn($c);
        } catch (ValidationException $e) {
            return redirect()->route('stock-corrections.show', $c->id)->with('error', collect($e->errors())->flatten()->first() ?: 'Validation error.');
        } catch (\InvalidArgumentException $e) {
            return redirect()->route('stock-corrections.show', $c->id)->with('error', $e->getMessage());
        }

        return redirect()->route('stock-corrections.show', $c->id)->with('success', __('stock_correction.' . $messageKey));
    }

    private function canApprove(): bool
    {
        $u = Auth::user();

        return $u && (in_array($u->role, ['admin', 'super_admin'], true) || $u->hasProductionPermission('stock_correction.correction.approve'));
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'source_type' => 'nullable|in:sales_order,plant_log,vendor_bill,production_order,purchase_order',
            'source_id' => 'nullable|integer',
            'from_product_id' => 'required|integer',
            'to_product_id' => 'required|integer',
            'warehouse_id' => 'required|integer|exists:warehouses,id',
            'from_quantity' => 'required|numeric|min:0.0001',
            'to_quantity' => 'nullable|numeric|min:0.0001',
            'extra_cost' => 'nullable|numeric|min:0',
            'reason' => 'nullable|string|max:1000',
            'process_required' => 'nullable|boolean',
            'process_description' => 'nullable|string|max:2000',
        ]);
    }

    private function resolveSourceLink(StockCorrection $c): ?array
    {
        if (! $c->source_type || ! $c->source_id) {
            return null;
        }

        return match ($c->source_type) {
            StockCorrection::SOURCE_SALES_ORDER => ($so = SalesOrder::find($c->source_id))
                ? ['label' => $so->sales_order_number, 'type' => 'Sales Order', 'url' => route('sales.orders.show', $so->id)]
                : null,
            StockCorrection::SOURCE_PLANT_LOG => ($log = PlantProductionLog::with('plant')->find($c->source_id))
                ? ['label' => "Log #{$log->id}" . ($log->plant ? " ({$log->plant->name})" : ''), 'type' => 'Plant Production Log', 'url' => route('production.logs.show', $log->id)]
                : null,
            StockCorrection::SOURCE_VENDOR_BILL => ($bill = VendorBill::find($c->source_id))
                ? ['label' => $bill->bill_number, 'type' => 'Purchase Invoice', 'url' => route('purchase.bills.show', $bill->id)]
                : null,
            StockCorrection::SOURCE_PRODUCTION_ORDER => (Schema::hasTable('production_orders') && ($o = ProductionOrder::find($c->source_id)))
                ? ['label' => $o->order_number, 'type' => 'Production Order', 'url' => route('production.orders.show', $o->id)]
                : null,
            StockCorrection::SOURCE_PURCHASE_ORDER => (Schema::hasTable('purchase_orders') && ($o = PurchaseOrder::find($c->source_id)))
                ? ['label' => $o->purchase_order_number, 'type' => 'Purchase Order', 'url' => null]
                : null,
            default => null,
        };
    }

    /**
     * Raw Materials (excluding empty packing bags) + Finished Good Pack Variants,
     * along with real per-warehouse stock balances and optional references.
     */
    private function formData(): array
    {
        $tenantId = require_tenant_id();

        $allGoods = Product::query()
            ->where('status', 'active')
            ->where('item_type', 'Goods')
            ->where('is_family_head', false)
            ->where(function ($q) {
                $q->where('type', 'raw_material')
                    ->orWhere(function ($fg) {
                        $fg->where('type', 'finished_good')
                            ->where(fn ($v) => $v->whereNotNull('parent_id')->orWhere('variation_type', '!=', 'Variant'));
                    });
            })
            ->with('uom:id,name,code')
            ->orderBy('name')
            ->get(['id', 'name', 'sku', 'type', 'weight', 'bag_size_kg', 'family', 'uom_id'])
            ->reject(function (Product $p): bool {
                // Exclude empty packing bags (NOS) from product conversion/repacking
                $uomCode = strtoupper((string) ($p->uom?->code ?? ''));
                $sku = strtoupper((string) ($p->sku ?? ''));

                return $p->type === 'raw_material'
                    && ($uomCode === 'NOS' || strtoupper((string) ($p->family ?? '')) === 'PB' || str_starts_with($sku, 'PB-'));
            })
            ->map(function (Product $p): array {
                $uomCode = strtoupper((string) ($p->uom?->code ?? 'MT'));
                $unitKg = $uomCode === 'KG' ? 1.0 : 1000.0;

                return [
                    'id' => $p->id,
                    'name' => $p->name,
                    'sku' => $p->sku,
                    'type' => $p->type,
                    'unit' => $p->uom?->code ?: 'MT',
                    'unit_kg' => $unitKg,
                    'bag_size_kg' => (float) ($p->bag_size_kg ?: $p->weight ?: 0),
                    'family' => $p->family,
                ];
            })
            ->values();

        $warehouses = Warehouse::where('status', 'active')->orderByDesc('is_default')->orderBy('name')->get(['id', 'name', 'is_default']);
        $warehouseIds = $warehouses->pluck('id')->all();
        $productIds = $allGoods->pluck('id')->all();

        $stockRows = ProductWarehouseStock::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('warehouse_id', $warehouseIds)
            ->whereIn('product_id', $productIds)
            ->get(['warehouse_id', 'product_id', 'quantity']);

        $warehouseStocks = [];
        foreach ($stockRows as $sr) {
            $qty = max(0.0, (float) $sr->quantity);
            if ($qty > 0.00005) {
                $warehouseStocks[(string) $sr->warehouse_id][(string) $sr->product_id] = round($qty, 4);
            }
        }

        // Real optional references available in this workspace
        $salesOrders = SalesOrder::query()
            ->where('status', '!=', 'Cancelled')
            ->orderByDesc('id')
            ->limit(100)
            ->get(['id', 'sales_order_number', 'order_date'])
            ->map(fn ($o) => ['id' => $o->id, 'label' => $o->sales_order_number . ($o->order_date ? ' (' . $o->order_date->format('d M Y') . ')' : '')])
            ->values();

        $plantLogs = PlantProductionLog::query()
            ->with('plant:id,name,code')
            ->orderByDesc('log_date')
            ->orderByDesc('id')
            ->limit(100)
            ->get(['id', 'plant_id', 'log_date'])
            ->map(fn ($l) => ['id' => $l->id, 'label' => "Log #{$l->id} — " . ($l->plant?->name ?? 'Plant') . ($l->log_date ? ' (' . $l->log_date->format('d M Y') . ')' : '')])
            ->values();

        $vendorBills = VendorBill::query()
            ->where('status', '!=', 'Cancelled')
            ->orderByDesc('id')
            ->limit(100)
            ->get(['id', 'bill_number', 'vendor_invoice_number', 'bill_date'])
            ->map(fn ($b) => ['id' => $b->id, 'label' => $b->bill_number . ($b->vendor_invoice_number ? " ({$b->vendor_invoice_number})" : '')])
            ->values();

        return [
            'products' => $allGoods,
            'warehouses' => $warehouses,
            'warehouseStocks' => $warehouseStocks,
            'references' => [
                'sales_order' => $salesOrders,
                'plant_log' => $plantLogs,
                'vendor_bill' => $vendorBills,
            ],
        ];
    }
}
