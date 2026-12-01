<?php

namespace App\Domains\Production\Controllers;

use App\Http\Controllers\Controller;
use App\Domains\Production\Services\TrendAnalysisService;
use App\Domains\Production\Models\Machine;
use App\Domains\Production\Models\WorkCenter;
use Illuminate\Http\Request;

class AnalyticsController extends Controller
{
    public function __construct(
        private readonly TrendAnalysisService $trendService
    ) {}

    public function historical(Request $request)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.intelligence.view'), 403);
        $tenantId = require_tenant_id();

        $filters = [
            'date_start'     => $request->input('date_start', today()->subDays(6)->toDateString()),
            'date_end'       => $request->input('date_end', today()->toDateString()),
            'machine_id'     => $request->input('machine_id'),
            'work_center_id' => $request->input('work_center_id'),
        ];
        $period = $request->input('period', 'daily');

        // Compile trends using unified services
        $oeeTrend   = $this->trendService->getOeeTrend($tenantId, $period, $filters);
        $prodTrend  = $this->trendService->getProductionTrend($tenantId, $period, $filters);
        $downTrend  = $this->trendService->getDowntimeTrend($tenantId, $period, $filters);

        $machines     = Machine::where('tenant_id', $tenantId)->orderBy('name')->get();
        $workCenters  = WorkCenter::where('tenant_id', $tenantId)->orderBy('name')->get();

        return view('modules.production.intelligence.analytics', compact(
            'oeeTrend', 'prodTrend', 'downTrend', 'machines', 'workCenters', 'filters', 'period'
        ));
    }
}
