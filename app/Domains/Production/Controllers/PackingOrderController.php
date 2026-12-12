<?php

namespace App\Domains\Production\Controllers;

use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Production\Models\ProductionOrder;
use App\Domains\Production\Repositories\ProductionOrderRepositoryInterface;
use App\Domains\Production\Services\PackingOrderService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * Packing orders: production orders of type "packing" (see PackingOrderService). Listed and created here; opened, released, logged,
 * received and cancelled on the normal production order screens / shop floor.
 */
class PackingOrderController extends Controller
{
    public function __construct(
        private readonly PackingOrderService $packing,
        private readonly ProductionOrderRepositoryInterface $orderRepository
    ) {
    }

    public function index(Request $request)
    {
        Gate::authorize('viewAny', ProductionOrder::class);

        $filters = $request->only(['search', 'status', 'sort_by', 'sort_order']) + ['type' => ProductionOrder::TYPE_PACKING];
        $orders = $this->orderRepository->paginateWithFilters($filters, 10)->withQueryString();
        $orders->load(['product']);
        $names = Product::whereIn('id', $orders->pluck('packing_source_product_id')->merge($orders->pluck('packing_bag_product_id'))->filter()->unique())
            ->pluck('name', 'id');
        $statusCounts = $this->orderRepository->getStatusCounts(ProductionOrder::TYPE_PACKING);

        return view('modules.production.packing.index', compact('orders', 'names', 'statusCounts'));
    }

    public function create()
    {
        Gate::authorize('create', ProductionOrder::class);

        return view('modules.production.packing.create', $this->formData() + ['order' => null]);
    }

    public function store(Request $request)
    {
        Gate::authorize('create', ProductionOrder::class);

        try {
            $order = $this->packing->create($request->validate($this->rules()), require_tenant_id(), Auth::id());
        } catch (\InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('production.orders.show', $order->id)->with('success', __('production.packing_order_created', ['number' => $order->order_number]));
    }

    /** Edit a draft packing order, until packing starts. */
    public function edit(int $id)
    {
        $order = ProductionOrder::where('type', ProductionOrder::TYPE_PACKING)->findOrFail($id);
        Gate::authorize('update', $order);

        if (! $order->isDraft() || ($reason = $order->editBlockReason())) {
            return redirect()->route('production.orders.show', $order->id)->with('error', $reason ?? 'Only a draft packing order can be edited.');
        }

        return view('modules.production.packing.create', $this->formData() + ['order' => $order]);
    }

    public function update(Request $request, int $id)
    {
        $order = ProductionOrder::where('type', ProductionOrder::TYPE_PACKING)->findOrFail($id);
        Gate::authorize('update', $order);

        try {
            $order = $this->packing->update($order, $request->validate($this->rules()), require_tenant_id(), Auth::id());
        } catch (\InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('production.orders.show', $order->id)->with('success', __('production.packing_order_updated', ['number' => $order->order_number]));
    }

    private function rules(): array
    {
        return [
            'source_product_id' => 'required|exists:products,id',
            'packed_product_id' => 'required|exists:products,id',
            'bag_product_id' => 'required|exists:products,id',
            'warehouse_id' => 'required|exists:warehouses,id',
            'quantity' => 'required|numeric|min:0.0001',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'description' => 'nullable|string|max:500',
        ];
    }

    /** The lists of the form: made products only (finished / semi-finished, never raw material bags), the empty bags, the warehouses. */
    private function formData(): array
    {
        $made = Product::whereNotNull('family')->where('family', '!=', 'PB')->where('status', 'active')
            ->whereIn('type', ['finished_good', 'finished_goods', 'semi_finished', 'semi_finished_goods']);
        $packed = (clone $made)->where('weight', '>', 0)->orderBy('name')->get(['id', 'name', 'family', 'weight']);
        $sources = (clone $made)->where(fn ($q) => $q->whereNull('weight')->orWhere('weight', '<=', 0))
            ->where('supplier_method', 'manufacture')->orderBy('name')->get(['id', 'name', 'family']);
        $bags = Product::where('family', 'PB')->where('status', 'active')->orderBy('weight')->get(['id', 'name', 'weight']);
        $warehouses = Warehouse::where('status', 'active')->orderBy('name')->get(['id', 'name']);

        return compact('packed', 'sources', 'bags', 'warehouses');
    }
}
