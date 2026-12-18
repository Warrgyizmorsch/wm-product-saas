<?php

namespace App\Domains\StockCorrection\Controllers;

use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Production\Models\ProductionOrder;
use App\Domains\Production\Models\ProductionQualityPlan;
use App\Domains\Purchase\Models\PurchaseOrder;
use App\Domains\StockCorrection\Models\StockCorrection;
use App\Domains\StockCorrection\Services\StockCorrectionService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;

/** P2-04 — Stock Correction: list, request (create / edit), approval, QC stages, one-time process and completion. */
class StockCorrectionController extends Controller
{
    public function __construct(private readonly StockCorrectionService $service)
    {
    }

    public function index(Request $request)
    {
        $corrections = StockCorrection::with(['fromProduct', 'toProduct', 'requester'])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->when($request->filled('search'), fn ($q) => $q->where('correction_number', 'like', '%' . $request->query('search') . '%'))
            ->orderByDesc('id')->paginate(15)->withQueryString();
        $counts = StockCorrection::selectRaw('status, count(*) c')->groupBy('status')->pluck('c', 'status');

        return view('modules.stock_correction.index', compact('corrections', 'counts'));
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
        } catch (\InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('stock-corrections.show', $c->id)->with('success', __('stock_correction.saved', ['number' => $c->correction_number]));
    }

    public function show(int $correction)
    {
        $c = StockCorrection::with(['fromProduct', 'toProduct', 'warehouse', 'requester', 'decider', 'qcStages.plan', 'qcStages.inspection', 'processLogs.user'])->findOrFail($correction);
        $this->service->refreshBlock($c);
        $c->refresh()->load(['qcStages.plan', 'qcStages.inspection']);

        $source = null;
        if ($c->source_type === StockCorrection::SOURCE_PRODUCTION_ORDER) {
            $o = ProductionOrder::find($c->source_id);
            $source = $o ? ['label' => $o->order_number, 'url' => route('production.orders.show', $o->id)] : null;
        } elseif ($c->source_type === StockCorrection::SOURCE_PURCHASE_ORDER) {
            $o = PurchaseOrder::find($c->source_id);
            $source = $o ? [
                'label' => $o->purchase_order_number,
                'url' => \Illuminate\Support\Facades\Route::has('purchase.orders.show') ? route('purchase.orders.show', $o->id) : null,
            ] : null;
        }

        return view('modules.stock_correction.show', ['c' => $c, 'source' => $source, 'canApprove' => $this->canApprove()]);
    }

    public function edit(int $correction)
    {
        $c = StockCorrection::with('qcStages')->findOrFail($correction);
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
        } catch (\InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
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

    /** Make the inspection of a stage and go to the existing QC screen to perform it. */
    public function qc(int $correction, string $stage)
    {
        $c = StockCorrection::findOrFail($correction);
        try {
            $qc = $this->service->createInspection($c, $stage);
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('production.inspections.show', $qc->inspection_id)->with('success', __('stock_correction.qc_perform_hint'));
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
        return $this->act($correction, fn (StockCorrection $c) => $this->service->scrap($c, Auth::id()), 'scrapped_msg');
    }

    private function act(int $id, callable $fn, string $messageKey)
    {
        $c = StockCorrection::findOrFail($id);
        try {
            $fn($c);
        } catch (\InvalidArgumentException $e) {
            return redirect()->route('stock-corrections.show', $c->id)->with('error', $e->getMessage());
        }

        return redirect()->route('stock-corrections.show', $c->id)->with('success', __('stock_correction.' . $messageKey));
    }

    /** Example permission only for the demo: admin / super admin always pass. */
    private function canApprove(): bool
    {
        $u = Auth::user();

        return $u && ($u->role === 'admin' || $u->hasProductionPermission('stock_correction.correction.approve'));
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'type' => 'required|in:product,repack',
            'source_type' => 'nullable|in:production_order,purchase_order',
            'source_id' => 'nullable|integer',
            'from_product_id' => 'nullable|integer',
            'to_product_id' => 'required|integer',
            'warehouse_id' => 'required|integer|exists:warehouses,id',
            'from_quantity' => 'required|numeric|min:0.0001',
            'to_quantity' => 'nullable|numeric|min:0',
            'extra_cost' => 'nullable|numeric|min:0',
            'reason' => 'nullable|string|max:1000',
            'process_required' => 'nullable|boolean',
            'process_description' => 'nullable|string|max:2000',
            'qc_before_plan_id' => 'nullable|integer',
            'qc_after_plan_id' => 'nullable|integer',
        ]);
    }

    /** The lists the form's script works with (products of this branch, open production / purchase orders, warehouses, approved QC plans). */
    private function formData(): array
    {
        $products = Product::query()->where('status', 'active')->with('uom:id,name,code')->orderBy('name')
            ->get(['id', 'name', 'sku', 'weight', 'family', 'uom_id'])
            ->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'sku' => $p->sku, 'weight' => (float) $p->weight, 'family' => $p->family, 'unit' => $p->uom?->code ?: ($p->uom?->name ?: '')])
            ->values();
        $productionOrders = Schema::hasTable('production_orders')
            ? ProductionOrder::with('product:id,name')->where('type', ProductionOrder::TYPE_PRODUCTION)
                ->whereNotIn('status', [ProductionOrder::STATUS_CANCELLED, ProductionOrder::STATUS_COMPOSITION_PENDING])
                ->orderByDesc('id')->limit(200)->get()
                ->map(fn ($o) => ['id' => $o->id, 'number' => $o->order_number, 'product_id' => $o->product_id, 'product' => $o->product?->name, 'quantity' => (float) $o->quantity_ordered])->values()
            : collect();
        $purchaseOrders = Schema::hasTable('purchase_orders')
            ? PurchaseOrder::with('items.product:id,name')->where('status', '!=', 'Cancelled')->orderByDesc('id')->limit(200)->get()
                ->map(fn ($o) => ['id' => $o->id, 'number' => $o->purchase_order_number, 'items' => $o->items->filter(fn ($i) => $i->product_id)
                    ->map(fn ($i) => ['product_id' => $i->product_id, 'name' => $i->product?->name, 'quantity' => (float) $i->quantity, 'received' => (float) $i->received_qty])->values()])->values()
            : collect();
        $plans = Schema::hasTable('production_quality_plans')
            ? ProductionQualityPlan::approved()->orderBy('name')->get(['id', 'name', 'product_id'])
            : collect();

        return [
            'products' => $products,
            'productionOrders' => $productionOrders,
            'purchaseOrders' => $purchaseOrders,
            'warehouses' => Warehouse::where('status', 'active')->orderBy('name')->get(['id', 'name']),
            'plans' => $plans,
        ];
    }
}
