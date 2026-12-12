<?php

namespace App\Domains\Production\Controllers;

use App\Domains\Production\Models\ProductionOrder;
use App\Domains\Production\Models\ProductionOrderComposition;
use App\Domains\Production\Services\ProductionCompositionService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/** P2-01 — the approval list of one-time compositions, and approve / reject / revise. */
class ProductionCompositionController extends Controller
{
    public function __construct(private readonly ProductionCompositionService $service)
    {
    }

    /** Compositions waiting for a decision, and the rejected ones waiting for Revise. */
    public function index(Request $request)
    {
        Gate::authorize('viewAny', ProductionOrder::class);

        $show = $request->query('show', 'pending');
        $compositions = ProductionOrderComposition::with(['order.product', 'items.material', 'submitter'])
            ->whereHas('order', fn ($q) => $q->where('type', ProductionOrder::TYPE_PRODUCTION))
            ->when($show === 'all', fn ($q) => $q, fn ($q) => $q->where('status', ProductionOrderComposition::STATUS_PENDING))
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        return view('modules.production.compositions.index', compact('compositions', 'show'));
    }

    public function approve(Request $request, int $composition)
    {
        $comp = ProductionOrderComposition::findOrFail($composition);
        Gate::authorize('approveComposition', $comp->order);

        try {
            $order = $this->service->approve($comp, Auth::id(), $request->input('note'));
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('production.orders.show', $order->id)
            ->with('success', __('production.composition_approved_msg', ['number' => $order->order_number]));
    }

    public function reject(Request $request, int $composition)
    {
        $comp = ProductionOrderComposition::findOrFail($composition);
        Gate::authorize('approveComposition', $comp->order);

        try {
            $order = $this->service->reject($comp, Auth::id(), $request->input('note'));
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('production.orders.show', $order->id)
            ->with('success', __('production.composition_rejected_msg', ['number' => $order->order_number]));
    }

    /** After a rejection: a new version of the composition (the quantity may change). */
    public function revise(Request $request, int $order)
    {
        $po = ProductionOrder::findOrFail($order);
        Gate::authorize('reviseComposition', $po);

        $data = $request->validate($this->payloadRules());

        try {
            $composition = $this->service->submit($po, $data['composition'], Auth::id());
        } catch (\InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('production.orders.show', $po->id)
            ->with('success', __('production.composition_revised_msg', ['version' => $composition->version]));
    }

    /** The same rules for the create form (nested under "composition") and for Revise. */
    public static function payloadRules(): array
    {
        return [
            'composition' => 'required|array',
            'composition.mode' => 'required|in:percentage,manual',
            'composition.reason' => 'required|string|max:1000',
            'composition.quantity' => 'required|numeric|min:0.0001',
            'composition.items' => 'required|array|min:1',
            'composition.items.*.material_id' => 'required|integer|exists:products,id',
            'composition.items.*.percentage' => 'nullable|numeric|min:0',
            'composition.items.*.quantity' => 'nullable|numeric|min:0',
        ];
    }
}
