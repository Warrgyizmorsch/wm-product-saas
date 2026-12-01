<?php

namespace App\Domains\Production\Controllers;

use App\Http\Controllers\Controller;
use App\Domains\Production\Services\DashboardRefreshService;
use App\Domains\Production\Services\DashboardPreferenceService;
use App\Domains\Production\Services\KpiCalculationService;
use App\Domains\Production\Models\Machine;
use App\Domains\Production\Models\WorkCenter;
use Illuminate\Http\Request;
use App\Domains\Production\Requests\SaveDashboardPreferencesRequest;

class ManufacturingDashboardController extends Controller
{
    public function __construct(
        private readonly DashboardRefreshService $refreshService,
        private readonly DashboardPreferenceService $preferenceService,
        private readonly KpiCalculationService $kpiService
    ) {}

    public function executiveDashboard(Request $request)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.intelligence.view'), 403);
        $tenantId = require_tenant_id();
        $userId   = auth()->id();

        // Load saved preferences and apply default_filters when query string doesn't override or reset
        $prefs = $this->preferenceService->getPreferences($tenantId, $userId, 'executive');
        $rawFilters = $request->only(['date_start', 'date_end', 'work_center_id', 'machine_id']);
        $hasExplicitFilters = $request->hasAny(['date_start', 'date_end', 'work_center_id', 'machine_id']);
        $filters = (!$hasExplicitFilters && !$request->boolean('reset') && is_array($prefs['default_filters'] ?? null))
            ? array_merge($prefs['default_filters'], array_filter($rawFilters, fn ($v) => $v !== null && $v !== ''))
            : $rawFilters;

        // Fetch dashboard refresh payload
        $data = $this->refreshService->refreshExecutiveDashboard($tenantId, $filters);

        // Bind real OEE/KPI targets directly from refresh payload (zero hardcoded multipliers)
        $oeeKpi          = $data['today_oee'];
        $scrapKpi        = $this->kpiService->getKpiWithTargetsAndVariance($tenantId, 'scrap_rate', $data['scrap_stats']['scrap_rate']);
        $downtimeKpi     = $this->kpiService->getKpiWithTargetsAndVariance($tenantId, 'downtime', $data['downtime_rate']);
        $availabilityKpi = $data['availability_kpi'];
        $performanceKpi  = $data['performance_kpi'];
        $qualityKpi      = $data['quality_kpi'];
        $throughputKpi   = $data['throughput_kpi'];

        // Fetch filter dropdowns
        $workCenters = WorkCenter::where('tenant_id', $tenantId)->orderBy('name')->get();
        $machines    = Machine::where('tenant_id', $tenantId)->orderBy('name')->get();

        return view('modules.production.intelligence.dashboard', compact(
            'data',
            'prefs',
            'filters',
            'oeeKpi',
            'scrapKpi',
            'downtimeKpi',
            'availabilityKpi',
            'performanceKpi',
            'qualityKpi',
            'throughputKpi',
            'workCenters',
            'machines'
        ));
    }

    public function workCenterDashboard(Request $request)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.intelligence.view'), 403);
        $tenantId = require_tenant_id();
        $workCenters = WorkCenter::where('tenant_id', $tenantId)->orderBy('name')->get();

        $wcSummaries = [];
        foreach ($workCenters as $wc) {
            $wcSummaries[] = $this->refreshService->refreshWorkCenterDashboard($tenantId, $wc->id);
        }

        return view('modules.production.intelligence.work-centers', compact('wcSummaries', 'workCenters'));
    }

    public function savePreferences(SaveDashboardPreferencesRequest $request)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.intelligence.view'), 403);
        $tenantId = require_tenant_id();
        $userId   = auth()->id();

        $data = $request->validated();

        $this->preferenceService->savePreferences(
            $tenantId,
            $userId,
            $data['dashboard_type'],
            array_intersect_key($data, array_flip(['widgets', 'layout', 'default_filters']))
        );

        return response()->json(['success' => true, 'message' => 'Dashboard preferences saved successfully.']);
    }
}
