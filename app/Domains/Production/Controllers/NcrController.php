<?php

namespace App\Domains\Production\Controllers;

use App\Domains\Production\Models\ProductionNcr;
use App\Domains\Production\Models\ProductionOrder;
use App\Domains\Production\Models\WorkCenter;
use App\Domains\Production\Requests\NcrDispositionRequest;
use App\Domains\Production\Requests\StoreNcrRequest;
use App\Domains\Production\Services\NcrService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class NcrController extends Controller
{
    public function __construct(
        private readonly NcrService $ncrService
    ) {}

    public function index(Request $request)
    {
        $this->authorize('view', ProductionNcr::class);
        $tenantId = require_tenant_id();

        $query = ProductionNcr::where('tenant_id', $tenantId)
            ->with(['order.product', 'inspection', 'operation']);

        // QU-03: the order page links here filtered to its NCRs
        if ($request->filled('production_order_id')) {
            $query->where('production_order_id', (int) $request->input('production_order_id'));
        }
        // QU-05: the MES board links here filtered to one operation's NCRs (when it has several open)
        if ($request->filled('operation_id')) {
            $query->where('production_order_operation_id', (int) $request->input('operation_id'));
        }
        $query->with('capa:id,ncr_id,capa_number');

        if ($request->filled('search')) {
            $search = '%'.$request->input('search').'%';
            $query->where(function ($q) use ($search) {
                $q->where('ncr_number', 'like', $search)
                    ->orWhere('description', 'like', $search);
            });
        }

        if ($request->filled('category')) {
            $query->where('category', $request->input('category'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        $sortBy = $request->input('sort_by', 'id');
        $sortOrder = $request->input('sort_order', 'desc');

        if (! in_array($sortBy, ['id', 'ncr_number', 'category', 'status'])) {
            $sortBy = 'id';
        }
        if (! in_array($sortOrder, ['asc', 'desc'])) {
            $sortOrder = 'desc';
        }

        $ncrs = $query->orderBy($sortBy, $sortOrder)->paginate(10)->withQueryString();

        return view('modules.production.quality.ncrs.index', compact('ncrs'));
    }

    public function create()
    {
        $this->authorize('manage', ProductionNcr::class);
        $tenantId = require_tenant_id();
        // QU-03: a manual NCR is raised only against a completed order; its performed QC records can be linked
        $orders = ProductionOrder::where('tenant_id', $tenantId)
            ->whereIn('status', [ProductionOrder::STATUS_COMPLETED, ProductionOrder::STATUS_CLOSED])
            ->with('product:id,name,sku')
            ->orderByDesc('id')
            ->get(['id', 'order_number', 'product_id', 'status']);

        $fmt = static fn ($v) => rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.');
        $qcRecords = \App\Domains\Production\Models\ProductionQualityInspection::where('tenant_id', $tenantId)
            ->whereIn('production_order_id', $orders->pluck('id'))
            ->where('status', 'approved')
            ->with('operation:id,operation_number,name')
            ->orderByRaw("CASE WHEN stage = 'final' THEN 0 ELSE 1 END")
            ->orderByDesc('id')
            ->get()
            ->groupBy('production_order_id')
            ->map(fn ($rows) => $rows->map(fn ($insp) => [
                'id' => $insp->id,
                'label' => trim(($insp->inspection_number ?: ('#' . $insp->id)) . ' · '
                    . ($insp->production_order_operation_id
                        ? trim(($insp->operation?->operation_number ?? 'Operation') . ' ' . ($insp->operation?->name ?? ''))
                        : ($insp->stage === 'final' ? 'Final QC' : 'QC'))
                    . ' · ' . $fmt($insp->passed_qty) . ' passed / ' . $fmt($insp->failed_qty) . ' failed'
                    . ' · ' . optional($insp->inspected_at ?? $insp->created_at)->format('d M Y')),
            ])->values());

        $batchesByOrder = \App\Domains\Production\Models\ProductionBatch::where('tenant_id', $tenantId)
            ->whereIn('production_order_id', $orders->pluck('id'))
            ->orderByDesc('id')
            ->get(['id', 'production_order_id', 'batch_number'])
            ->groupBy('production_order_id');
        $serialsByOrder = \App\Domains\Production\Models\ProductionSerialNumber::where('tenant_id', $tenantId)
            ->whereIn('production_order_id', $orders->pluck('id'))
            ->orderBy('id')
            ->get(['id', 'production_order_id', 'serial_number'])
            ->groupBy('production_order_id');

        return view('modules.production.quality.ncrs.create', compact('orders', 'qcRecords', 'batchesByOrder', 'serialsByOrder'));
    }

    public function store(StoreNcrRequest $request)
    {
        $this->authorize('manage', ProductionNcr::class);
        $tenantId = require_tenant_id();
        $data = $request->validated();
        if ($request->filled('batch_id')) {
            $data['batch_id'] = (int) $request->input('batch_id');
        }
        if ($request->filled('serial_number_id')) {
            $data['serial_number_id'] = (int) $request->input('serial_number_id');
        }

        try {
            $ncr = $this->ncrService->createNcr($tenantId, $data);
        } catch (\InvalidArgumentException $e) {
            return redirect()->back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('production.ncrs.show', $ncr->id)
            ->with('success', 'NCR logged successfully.');
    }

    public function show(int $id)
    {
        $this->authorize('view', ProductionNcr::class);
        $tenantId = require_tenant_id();
        $ncr = ProductionNcr::where('tenant_id', $tenantId)
            ->with([
                'order.product', 'inspection', 'operation.vendor', 'capa',
                'decisions' => fn ($q) => $q->orderBy('id'),
                'decisions.reworkOrder', 'decisions.orderScrap', 'decisions.deviation.plan', 'decisions.decider',
            ])
            ->findOrFail($id);

        // QU-05: the NCR page is where faulty units are decided
        $decisionService = app(\App\Domains\Production\Services\NcrDecisionService::class);
        $total = $decisionService->totalQuantity($ncr);
        $undecided = $decisionService->undecidedQuantity($ncr);
        $canDecide = $decisionService->canDecide($ncr);
        $isOutsourced = $decisionService->isOutsourced($ncr->operation);
        $hasOpenRework = $decisionService->hasOpenRework($ncr);
        $waivers = $canDecide ? $decisionService->validWaivers($ncr) : collect();

        $workCenters = WorkCenter::where('tenant_id', $tenantId)->orderBy('name')->get();
        $selectedWcId = (int) (old('work_center_id', $ncr->operation?->work_center_id) ?: ($workCenters->first()?->id ?? 0));
        $machines = \App\Domains\Production\Models\Machine::where('tenant_id', $tenantId)
            ->when($selectedWcId > 0, fn ($q) => $q->whereHas('section', fn ($s) => $s->where('work_center_id', $selectedWcId)))
            ->orderBy('name')
            ->get();
        $manualBatches = \App\Domains\Production\Models\SectionManualProduction::where('tenant_id', $tenantId)
            ->where('active', true)
            ->when($selectedWcId > 0, fn ($q) => $q->whereHas('section', fn ($s) => $s->where('work_center_id', $selectedWcId)))
            ->orderBy('batch_name')
            ->get();

        return view('modules.production.quality.ncrs.show', compact(
            'ncr', 'workCenters', 'machines', 'manualBatches', 'selectedWcId', 'total', 'undecided', 'canDecide', 'isOutsourced', 'hasOpenRework', 'waivers'
        ));
    }

    /** AJAX: return active machines and manual batches belonging to a work center for the NCR Base Resource dropdown. */
    public function workCenterResources(int $workCenter): \Illuminate\Http\JsonResponse
    {
        $this->authorize('view', ProductionNcr::class);
        $tenantId = require_tenant_id();
        WorkCenter::where('tenant_id', $tenantId)->findOrFail($workCenter);

        $machines = \App\Domains\Production\Models\Machine::where('tenant_id', $tenantId)
            ->whereHas('section', fn ($s) => $s->where('work_center_id', $workCenter))
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn ($m) => ['value' => 'machine:' . $m->id, 'label' => $m->name]);

        $manualBatches = \App\Domains\Production\Models\SectionManualProduction::where('tenant_id', $tenantId)
            ->where('active', true)
            ->whereHas('section', fn ($s) => $s->where('work_center_id', $workCenter))
            ->orderBy('batch_name')
            ->get(['id', 'batch_name'])
            ->map(fn ($b) => ['value' => 'manual:' . $b->id, 'label' => $b->batch_name]);

        return response()->json([
            'machines'       => $machines->values(),
            'manual_batches' => $manualBatches->values(),
        ]);
    }

    /** QU-05 / QU-06: decide part (or all) of the NCR's units — rework, scrap, or use as is with a valid waiver */
    public function disposition(NcrDispositionRequest $request, int $id)
    {
        $this->authorize('manage', ProductionNcr::class);
        $tenantId = require_tenant_id();
        $ncr = ProductionNcr::where('tenant_id', $tenantId)->findOrFail($id);

        try {
            $decision = app(\App\Domains\Production\Services\NcrDecisionService::class)->decide($ncr, $request->validated(), (int) auth()->id());
        } catch (\InvalidArgumentException $e) {
            return redirect()->back()->withInput()->with('error', $e->getMessage());
        }

        $fmt = rtrim(rtrim(number_format((float) $decision->quantity, 4, '.', ''), '0'), '.');
        $msg = "{$fmt} unit(s) of {$ncr->ncr_number} → {$decision->label()}.";
        if ($decision->rework_order_id && ($rw = $decision->reworkOrder)) {
            $msg .= " Rework order {$rw->rework_number} created" . ($rw->rework_location === 'vendor' ? ' with a rework slip back to the vendor.' : '.');
        }

        return redirect()->route('production.ncrs.show', $ncr->id)->with('success', $msg);
    }

    public function close(Request $request, int $id)
    {
        $tenantId = require_tenant_id();
        $ncr = ProductionNcr::where('tenant_id', $tenantId)->findOrFail($id);

        if ($ncr->source === ProductionNcr::SOURCE_MANUAL) {
            $this->authorize('manage', ProductionNcr::class);
            $signature = 'manual-info-only';
        } else {
            $this->authorize('approve', ProductionNcr::class);
            \App\Domains\Production\Support\ESignature::verify($request->input('esignature')); // QU-02
            $signature = 'login-password';
        }

        $userId = auth()->id();

        try {
            $this->ncrService->closeNcr($id, $userId, $signature, $tenantId);
        } catch (\InvalidArgumentException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }

        return redirect()->back()->with('success', 'NCR closed successfully.');
    }
}
