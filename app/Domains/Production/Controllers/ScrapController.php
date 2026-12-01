<?php

namespace App\Domains\Production\Controllers;

use App\Domains\Production\Models\ProductionScrapDisposal;
use App\Domains\Production\Repositories\ProductionQualityRepositoryInterface;
use App\Http\Controllers\Controller;

/**
 * QU-05 (docs/quality_rework_scrap_map_2026-12-01.md §8): Quality → Scrap is the list of scrap decided on NCRs.
 * There is no manual "log waste scrap" entry and no approval step any more (Q-3) — scrap is decided on the NCR page.
 */
class ScrapController extends Controller
{
    public function __construct(
        private readonly ProductionQualityRepositoryInterface $qualityRepository
    ) {}

    public function index()
    {
        $this->authorize('view', ProductionScrapDisposal::class);
        $scraps = $this->qualityRepository->paginateNcrScraps(require_tenant_id(), 10)->withQueryString();

        return view('modules.production.quality.scrap.index', compact('scraps'));
    }
}
