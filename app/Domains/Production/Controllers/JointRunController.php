<?php

namespace App\Domains\Production\Controllers;

use App\Domains\Inventory\Models\Product;
use App\Domains\Production\Models\ProductionBom;
use App\Domains\Production\Models\ProductionJointRun;
use App\Domains\Production\Models\ProductionJointShiftLog;
use App\Domains\Production\Models\ProductionOrder;
use App\Domains\Production\Models\ProductionShift;
use App\Domains\Production\Models\ProductionJointRunAllocation;
use App\Domains\Production\Services\JointCostingService;
use App\Domains\Production\Services\JointProductionService;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * Joint-product production runs (VCI PDF 6.1, 6.2, 6.5, S14): list, create from a joint BOM, charge a shift from a tank, post the shift's
 * output, close the run, approve the abnormal loss. The logic is in JointProductionService.
 */
class JointRunController extends Controller
{
    public function __construct(private readonly JointProductionService $service, private readonly JointCostingService $costing)
    {
    }

    public function index(): View
    {
        $tenantId = require_tenant_id();
        $runs = ProductionJointRun::with(['order', 'inputProduct'])->where('tenant_id', $tenantId)->orderByDesc('id')->get();

        return view('modules.production.joint.index', ['runs' => $runs]);
    }

    public function create(): View
    {
        $tenantId = require_tenant_id();

        return view('modules.production.joint.create', [
            'boms' => ProductionBom::with(['outputs.product', 'items.material'])->where('tenant_id', $tenantId)->where('bom_structure', 'joint')
                ->whereIn('status', ['approved', 'active'])->orderBy('bom_number')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'bom_id' => 'required|integer',
            'quantity' => 'required|numeric|min:0.0001',
            'order_number' => 'nullable|string|max:50',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
        ]);

        try {
            $order = $this->service->createRun(require_tenant_id(), Auth::id(), array_filter($data, fn ($v) => $v !== null && $v !== ''));
        } catch (\Throwable $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('production.joint.show', $order->id)->with('success', "Joint run {$order->order_number} created.");
    }

    public function show(Request $request, int $id): View
    {
        $order = $this->order($id);
        $summary = $this->service->summary($order);
        $run = $summary['run'];

        // PDF 7.3: the allocation under another method, calculated only (nothing is posted or changed)
        $method = (string) $request->query('method', '');
        $further = collect((array) $request->query('further', []))->map(fn ($v) => max(0.0, (float) $v))->all();
        $preview = null;
        if ($run->status === 'completed' && $run->costing_status !== 'none' && $method !== '') {
            try {
                $preview = $this->costing->preview($order, $run, $method, $further);
            } catch (\Throwable $e) {
                session()->now('error', $e->getMessage());
            }
        }

        return view('modules.production.joint.show', $summary + [
            'order' => $order,
            'allocations' => ProductionJointRunAllocation::with('product')->where('tenant_id', $order->tenant_id)->where('production_order_id', $order->id)->get(),
            'preview' => $preview,
            'previewFurther' => $further,
            'methods' => JointCostingService::METHODS,
            'defaultHours' => $this->costing->defaultHours($order),
            'feedTanks' => $this->service->feedTanks((int) $order->tenant_id, (int) $run->input_product_id),
            'shifts' => ProductionShift::where('tenant_id', $order->tenant_id)->where('active', true)->orderBy('start_time')->get(),
            'outputProducts' => Product::withoutGlobalScopes()->whereIn('id', collect($run->standard_yields ?? [])->pluck('product_id'))
                ->where('type', '!=', 'normal_loss')->get()->sortBy(fn ($p) => array_search($p->id, collect($run->standard_yields)->pluck('product_id')->all()))->values(),
            'planned' => (float) $run->planned_input,
            'nextShift' => $this->nextShift($summary['logs']),
        ]);
    }

    public function charge(Request $request, int $id): RedirectResponse
    {
        $order = $this->order($id);
        $data = $request->validate([
            'shift_date' => 'required|date',
            'shift_code' => 'required|string|max:20',
            'tank_id' => 'required|integer',
            'quantity' => 'required|numeric|min:0.0001',
        ]);

        try {
            $log = $this->service->chargeShift($order, $data['shift_date'], $data['shift_code'], (int) $data['tank_id'], (float) $data['quantity'], Auth::id());
        } catch (\Throwable $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return back()->with('success', "Shift {$log->shift_code} of {$data['shift_date']} charged: {$data['quantity']} MT from {$log->tank?->code}" . ($log->lot_reference ? " (lot {$log->lot_reference})" : '') . '. Post its output when the shift ends.');
    }

    public function output(Request $request, int $logId): RedirectResponse
    {
        $log = ProductionJointShiftLog::where('tenant_id', require_tenant_id())->findOrFail($logId);
        $data = $request->validate([
            'outputs' => 'required|array',
            'outputs.*' => 'nullable|numeric|min:0',
            'water' => 'nullable|numeric|min:0',
            'loss' => 'nullable|numeric|min:0',
            'remarks' => 'nullable|string|max:500',
        ]);

        try {
            $this->service->postShiftOutput($log, $data['outputs'], (float) ($data['water'] ?? 0), (float) ($data['loss'] ?? 0), Auth::id(), $data['remarks'] ?? null);
        } catch (\Throwable $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return back()->with('success', "Output of shift {$log->shift_code} posted into the tanks.");
    }

    public function close(Request $request, int $id): RedirectResponse
    {
        $data = $request->validate(['run_hours' => 'nullable|numeric|min:0']);

        try {
            $run = $this->service->closeRun($this->order($id), Auth::id(), isset($data['run_hours']) && $data['run_hours'] !== '' ? (float) $data['run_hours'] : null);
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Run closed. The materials and the conversion cost are booked.'
            . ($run->variance_status === ProductionJointRun::VARIANCE_PENDING
                ? ' The abnormal loss is waiting for approval; the finished goods get their cost when it is decided.'
                : ' The finished goods are received at cost.'));
    }

    public function variance(Request $request, int $id): RedirectResponse
    {
        $data = $request->validate(['decision' => 'required|in:approve,reject', 'reason' => 'nullable|string|max:500']);

        try {
            $this->service->decideVariance($this->order($id), $data['decision'] === 'approve', $data['reason'] ?? null, Auth::id());
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Abnormal loss ' . ($data['decision'] === 'approve' ? 'approved: it is written off to the profit and loss account' : 'rejected: it stays in the cost of the products') . ', and the finished goods are received at cost.');
    }

    private function order(int $id): ProductionOrder
    {
        return ProductionOrder::where('tenant_id', require_tenant_id())->where('production_type', ProductionOrder::TYPE_JOINT)->findOrFail($id);
    }

    /** The next shift to charge after the last charged one: C, A, B, then C of the next day. */
    private function nextShift($logs): array
    {
        $last = $logs->last();
        if (!$last) {
            return ['date' => now()->toDateString(), 'code' => 'C'];
        }
        $order = ['C', 'A', 'B'];
        $i = array_search($last->shift_code, $order, true);
        if ($i === false || $i === 2) {
            return ['date' => $last->shift_date->copy()->addDay()->toDateString(), 'code' => 'C'];
        }

        return ['date' => $last->shift_date->toDateString(), 'code' => $order[$i + 1]];
    }
}
