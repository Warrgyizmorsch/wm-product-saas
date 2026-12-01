<?php

namespace App\Domains\Production\Controllers;

use App\Http\Controllers\Controller;
use App\Domains\Production\Services\DashboardRefreshService;
use App\Domains\Production\Models\Machine;
use Illuminate\Http\Request;

class AndonController extends Controller
{
    public function __construct(
        private readonly DashboardRefreshService $refreshService
    ) {}

    public function index(Request $request)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.intelligence.view'), 403);
        $tenantId = require_tenant_id();

        // Get Live Andon state (machines + active ops + manual production batches) from refresh service
        $andonData = $this->refreshService->refreshAndonBoard($tenantId);

        return view('modules.production.intelligence.andon', compact('andonData'));
    }

    public function data(Request $request)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.intelligence.view'), 403);
        $tenantId = require_tenant_id();

        $andonData = $this->refreshService->refreshAndonBoard($tenantId);

        return response()->json($andonData);
    }
}
