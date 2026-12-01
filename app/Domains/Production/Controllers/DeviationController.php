<?php

namespace App\Domains\Production\Controllers;

use App\Domains\Production\Models\ProductionDeviation;
use App\Domains\Production\Models\ProductionQualityPlan;
use App\Domains\Production\Requests\StoreDeviationRequest;
use App\Domains\Production\Services\DeviationService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

/**
 * QU-06 (docs/quality_rework_scrap_map_2026-12-01.md §8): deviation waivers per QC plan. An NCR can be decided
 * "use as is" only with a valid waiver for a QC plan of its QC record.
 */
class DeviationController extends Controller
{
    public function __construct(
        private readonly DeviationService $deviationService
    ) {}

    public function index()
    {
        $this->authorize('view', ProductionDeviation::class);
        $tenantId = require_tenant_id();
        $deviations = ProductionDeviation::where('tenant_id', $tenantId)
            ->with(['approver', 'plan:id,name,version'])
            ->withCount('decisions')
            ->orderBy('id', 'desc')
            ->paginate(15)
            ->withQueryString();

        // W-3: approved plans only
        $plans = ProductionQualityPlan::where('tenant_id', $tenantId)->approved()->orderBy('name')->get(['id', 'name', 'version']);

        return view('modules.production.quality.deviations.index', compact('deviations', 'plans'));
    }

    public function store(StoreDeviationRequest $request)
    {
        $this->authorize('manage', ProductionDeviation::class);

        try {
            $deviation = $this->deviationService->createDeviation(require_tenant_id(), $request->validated());
        } catch (\InvalidArgumentException $e) {
            return redirect()->back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->back()->with('success', "Waiver {$deviation->deviation_number} created as a draft — finalize it to use it.");
    }

    public function update(StoreDeviationRequest $request, int $id)
    {
        $this->authorize('manage', ProductionDeviation::class);

        try {
            $deviation = $this->deviationService->updateDeviation($id, $request->validated(), require_tenant_id());
        } catch (\InvalidArgumentException $e) {
            return redirect()->back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->back()->with('success', "Waiver {$deviation->deviation_number} updated.");
    }

    /** Finalize with the e-signature (login password) */
    public function approve(Request $request, int $id)
    {
        $this->authorize('approve', ProductionDeviation::class);
        $tenantId = require_tenant_id();
        $userId = auth()->id();
        \App\Domains\Production\Support\ESignature::verify($request->input('esignature')); // QU-02
        $signature = 'login-password';

        try {
            $this->deviationService->approveDeviation($id, $userId, $signature, $tenantId);
        } catch (\InvalidArgumentException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }

        return redirect()->back()->with('success', 'Waiver finalized.');
    }

    public function destroy(int $id)
    {
        $this->authorize('manage', ProductionDeviation::class);

        try {
            $this->deviationService->deleteDeviation($id, require_tenant_id());
        } catch (\InvalidArgumentException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }

        return redirect()->back()->with('success', 'Waiver deleted (kept as a deleted record).');
    }
}
