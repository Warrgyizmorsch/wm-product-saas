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

    public function show(int $id)
    {
        $this->authorize('view', ProductionCapa::class);

        $capa = $this->qualityRepository->findCapa($id);
        abort_if(!$capa, 404, 'CAPA record not found.');
        $capa->loadMissing(['ncr.order', 'raiser', 'closer']);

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
            // QU-04 C-3: optional closing remarks (no more "Verified effective." filled in by the system)
            $this->capaService->closeCapa($id, $userId, $request->input('closing_remarks'), $signature, $tenantId);

            return redirect()->back()->with('success', 'CAPA closed successfully.');
        } catch (\InvalidArgumentException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }
}
