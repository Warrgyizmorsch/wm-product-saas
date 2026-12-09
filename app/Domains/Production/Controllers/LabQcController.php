<?php

namespace App\Domains\Production\Controllers;

use App\Domains\Inventory\Models\Product;
use App\Domains\Production\Models\ProductionBatch;
use App\Domains\Production\Models\ProductionCoa;
use App\Domains\Production\Models\ProductionLabSample;
use App\Domains\Production\Models\ProductionLabSampleResult;
use App\Domains\Production\Services\LabQcService;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * Laboratory QC screens (VCI PDF 6.4): the sample register with the in-process and out-of-spec view (QC-03), sample result entry,
 * and the Certificate of Analysis register (QC-02) with a printable certificate.
 */
class LabQcController extends Controller
{
    public function __construct(private readonly LabQcService $service)
    {
    }

    /** QC-03: one row per reading (Sample | Date | Material | Parameter | Result | Spec | Status | Action | Disposition). */
    public function index(Request $request): View
    {
        $tenantId = require_tenant_id();
        $rows = ProductionLabSampleResult::with(['sample.product', 'sample.batch'])->where('tenant_id', $tenantId)
            ->whereHas('sample', function ($q) use ($request) {
                $q->when($request->filled('product_id'), fn ($x) => $x->where('product_id', $request->integer('product_id')))
                    ->when($request->filled('type'), fn ($x) => $x->where('sample_type', $request->input('type')))
                    ->when($request->filled('from'), fn ($x) => $x->whereDate('sampled_at', '>=', $request->input('from')))
                    ->when($request->filled('to'), fn ($x) => $x->whereDate('sampled_at', '<=', $request->input('to')));
            })
            ->when($request->filled('parameter'), fn ($q) => $q->where('parameter_name', 'like', '%' . $request->input('parameter') . '%'))
            ->when($request->input('outcome') === 'fail', fn ($q) => $q->where('outcome', 'fail'))
            ->orderByDesc('id')->get();
        $open = ProductionLabSample::with(['product', 'batch', 'machine'])->where('tenant_id', $tenantId)->where('status', 'open')->orderBy('id')->get();

        return view('modules.production.lab.index', [
            'rows' => $rows, 'open' => $open,
            'products' => Product::withoutGlobalScopes()->where('tenant_id', $tenantId)->whereIn('type', ['joint_product', 'raw_material'])->orderBy('name')->get(['id', 'name']),
            'batches' => ProductionBatch::with('product')->where('tenant_id', $tenantId)->whereNotIn('status', ['cancelled'])->orderByDesc('id')->get(),
            'instruments' => $this->service->instruments($tenantId),
            'filters' => $request->only(['product_id', 'type', 'from', 'to', 'parameter', 'outcome']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'sample_type' => 'required|in:in_process,release',
            'production_batch_id' => 'nullable|integer',
            'product_id' => 'nullable|integer',
            'machine_id' => 'nullable|integer',
            'quantity_mt' => 'nullable|numeric|min:0',
            'remarks' => 'nullable|string|max:500',
        ]);

        try {
            $sample = $this->service->registerSample(require_tenant_id(), array_filter($data, fn ($v) => $v !== null && $v !== ''), Auth::id());
        } catch (\Throwable $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('production.lab.show', $sample->id)->with('success', "Sample {$sample->sample_number} registered. Retain sample kept until {$sample->retain_until->format('d M Y')}.");
    }

    public function show(int $id): View
    {
        $sample = ProductionLabSample::with(['product', 'batch.parentGenealogies.parentBatch', 'tank', 'machine', 'results', 'coa.signer', 'sampler', 'tester'])
            ->where('tenant_id', require_tenant_id())->findOrFail($id);
        $plan = $this->service->planFor((int) $sample->tenant_id, (int) $sample->product_id);

        // a calculated value for a composite batch: weighted average of the parent batches
        $calculated = [];
        if ($sample->batch && $plan) {
            foreach ($plan->parameters as $p) {
                $v = $this->service->weightedAverageFromParents($sample->batch, (int) $p->id);
                if ($v !== null) {
                    $calculated[$p->id] = $v;
                }
            }
        }

        return view('modules.production.lab.show', [
            'sample' => $sample, 'plan' => $plan, 'calculated' => $calculated, 'service' => $this->service,
            'overdue' => $sample->machine?->next_maintenance_due_date?->lt(today()) ?? false,
        ]);
    }

    public function results(Request $request, int $id): RedirectResponse
    {
        $sample = ProductionLabSample::where('tenant_id', require_tenant_id())->findOrFail($id);
        $request->validate(['readings' => 'required|array', 'readings.*.value' => 'nullable|numeric']);

        $readings = [];
        foreach ($request->input('readings', []) as $key => $r) {
            if (!isset($r['value']) || $r['value'] === '') {
                continue;
            }
            $readings[] = [
                'parameter_id' => (int) $r['parameter_id'], 'value' => $r['value'], 'label' => $r['label'] ?? null,
                'calculated' => !empty($r['calculated']),
            ];
        }

        try {
            $sample = $this->service->enterResults($sample, $readings, Auth::id());
        } catch (\Throwable $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return back()->with($sample->result === 'failed' ? 'error' : 'success', $sample->result === 'failed'
            ? "Sample {$sample->sample_number} is OUT OF SPECIFICATION. An alert is raised and the batch stays in quarantine."
            : "Results of {$sample->sample_number} saved: passed.");
    }

    public function issueCoa(int $id): RedirectResponse
    {
        $sample = ProductionLabSample::with('results')->where('tenant_id', require_tenant_id())->findOrFail($id);

        try {
            $coa = $this->service->issueCoa($sample, Auth::id());
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('production.lab.coas.show', $coa->id)->with('success', "{$coa->coa_number} released. The batch is moved from quarantine to released.");
    }

    /** QC-02: CoA register, one row per parameter. */
    public function coas(Request $request): View
    {
        $tenantId = require_tenant_id();
        $coas = ProductionCoa::with(['product', 'signer'])->where('tenant_id', $tenantId)
            ->when($request->filled('product_id'), fn ($q) => $q->where('product_id', $request->integer('product_id')))
            ->when($request->filled('batch'), fn ($q) => $q->where('batch_number', 'like', '%' . $request->input('batch') . '%'))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('released_at', '>=', $request->input('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('released_at', '<=', $request->input('to')))
            ->orderBy('coa_number')->get();
        if ($request->filled('outcome')) {
            $want = $request->input('outcome') === 'fail' ? 'Fail' : 'Pass';
            $coas = $coas->filter(fn ($c) => collect($c->lines)->contains(fn ($l) => $l['outcome'] === $want))->values();
        }

        return view('modules.production.lab.coas', [
            'coas' => $coas,
            'products' => Product::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('type', 'joint_product')->orderBy('name')->get(['id', 'name']),
            'filters' => $request->only(['product_id', 'batch', 'from', 'to', 'outcome']),
        ]);
    }

    public function coa(int $id): View
    {
        $coa = ProductionCoa::with(['product', 'signer', 'sample.batch'])->where('tenant_id', require_tenant_id())->findOrFail($id);

        return view('modules.production.lab.coa', ['coa' => $coa]);
    }
}
