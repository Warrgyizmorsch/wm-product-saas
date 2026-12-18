<?php

namespace App\Domains\Production\Controllers;

use App\Domains\Production\Models\ProductionCapa;
use App\Domains\Production\Models\ProductionNcr;
use App\Domains\Production\Requests\StoreCapaRequest;
use App\Domains\Production\Repositories\ProductionQualityRepositoryInterface;
use App\Domains\Production\Services\CapaService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

/**
 * QU-04 (docs/quality_rework_scrap_map_2026-12-01.md §8): a CAPA is raised only from an NCR ("Raise CAPA" on the NCR
 * page / list), one per NCR; one form with the 5 Whys and a corrective and/or preventive action; closed with the
 * e-signature (login password). It is a record only.
 */
class CapaController extends Controller
{
    public function __construct(
        private readonly CapaService $capaService,
        private readonly ProductionQualityRepositoryInterface $qualityRepository
    ) {}

    public function index(Request $request)
    {
        $this->authorize('view', ProductionCapa::class);

        $filters = $request->only(['search', 'status', 'sort_by', 'sort_order']);
        $capas = $this->qualityRepository->paginateCapas($filters, 10)->withQueryString();

        return view('modules.production.quality.capas.index', compact('capas'));
    }

    public function create(Request $request)
    {
        $this->authorize('manage', ProductionCapa::class);
        $tenantId = require_tenant_id();

        $ncr = $request->filled('ncr_id')
            ? ProductionNcr::where('tenant_id', $tenantId)->with(['order.product', 'operation'])->find((int) $request->input('ncr_id'))
            : null;
        if (!$ncr) {
            return redirect()->route('production.ncrs.index')
                ->with('error', 'A CAPA is raised from an NCR — open the NCR and use "Raise CAPA".');
        }
        if ($existing = ProductionCapa::where('tenant_id', $tenantId)->where('ncr_id', $ncr->id)->first()) {
            return redirect()->route('production.capas.show', $existing->id)
                ->with('info', "NCR {$ncr->ncr_number} already has a CAPA.");
        }

        return view('modules.production.quality.capas.create', compact('ncr'));
    }

    public function store(StoreCapaRequest $request)
    {
        $this->authorize('manage', ProductionCapa::class);
        $tenantId = require_tenant_id();

        try {
            $capa = $this->capaService->createCapa($tenantId, $request->validated());
        } catch (\InvalidArgumentException $e) {
            return redirect()->back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('production.capas.show', $capa->id)
            ->with('success', 'CAPA raised.');
    }

    /** Immediately raise an Open CAPA for an NCR (without opening a form first). */
    public function raise(Request $request)
    {
        $this->authorize('manage', ProductionCapa::class);
        $tenantId = require_tenant_id();
        $request->validate(['ncr_id' => 'required|integer']);

        try {
            $capa = $this->capaService->raiseCapa($tenantId, (int) $request->input('ncr_id'), auth()->id());
        } catch (\InvalidArgumentException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }

        return redirect()->route('production.capas.show', $capa->id)
            ->with('success', "CAPA {$capa->capa_number} raised in Open stage. Fill in the 5 Whys and actions when ready.");
    }

    public function fill(Request $request, int $id)
    {
        $this->authorize('manage', ProductionCapa::class);
        $tenantId = require_tenant_id();

        $validated = $request->validate([
            'five_whys'         => 'required|array|size:5',
            'five_whys.*'       => 'required|string|max:500',
            'corrective_action' => 'nullable|required_without:preventive_action|string|max:5000',
            'preventive_action' => 'nullable|required_without:corrective_action|string|max:5000',
        ], [
            'five_whys.*.required'               => 'Answer all 5 Whys.',
            'corrective_action.required_without' => 'Give a corrective action, a preventive action, or both.',
            'preventive_action.required_without' => 'Give a corrective action, a preventive action, or both.',
        ]);

        try {
            $this->capaService->fillCapa($id, (int) auth()->id(), $validated, $tenantId);

            return redirect()->route('production.capas.show', $id)
                ->with('success', 'CAPA details filled and locked. Pending deciding authority sign-off.');
        } catch (\InvalidArgumentException $e) {
            return redirect()->back()->withInput()->with('error', $e->getMessage());
        }
    }

    public function show(int $id)
    {
        $this->authorize('view', ProductionCapa::class);

        $capa = $this->qualityRepository->findCapa($id);
        abort_if(!$capa, 404, 'CAPA record not found.');
        $capa->loadMissing(['ncr.order', 'raiser', 'filler', 'closer']);

        return view('modules.production.quality.capas.show', compact('capa'));
    }

    public function close(Request $request, int $id)
    {
        $this->authorize('approve', ProductionCapa::class);
        $tenantId = require_tenant_id();
        $userId = auth()->id();
        \App\Domains\Production\Support\ESignature::verify($request->input('esignature')); // QU-02
        $signature = 'login-password';

        try {
            $this->capaService->closeCapa(
                $id,
                $userId,
                $request->input('closing_remarks'),
                $signature,
                $tenantId,
                $request->input('disposition_outcome'),
                $request->input('disposition_notes')
            );

            return redirect()->back()->with('success', 'CAPA signed and completed.');
        } catch (\InvalidArgumentException $e) {
            return redirect()->back()->withInput()->with('error', $e->getMessage());
        }
    }
}
