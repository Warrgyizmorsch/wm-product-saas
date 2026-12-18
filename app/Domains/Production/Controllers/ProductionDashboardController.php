<?php

namespace App\Domains\Production\Controllers;

use App\Domains\Production\Models\Machine;
use App\Domains\Production\Models\PlantProductionEntry;
use App\Domains\Production\Models\PlantProductionLog;
use App\Domains\Production\Models\ProductionShift;
use App\Domains\Sales\Models\SalesOrder;
use App\Http\Controllers\Controller;
use Illuminate\View\View;

class ProductionDashboardController extends Controller
{
    public function index(): View
    {
        $user = auth()->user();
        abort_unless(
            $user && (
                $user->hasProductionPermission('production.intelligence.view')
                || $user->hasProductionPermission('production.order.create')
                || $user->hasProductionPermission('production.order.update')
                || $user->hasProductionPermission('production.mes.execute')
                || $user->hasProductionPermission('production.machine.manage')
            ),
            403
        );

        $tenantId = require_tenant_id();
        $today = now()->toDateString();

        $activePlantsCount = Machine::where('tenant_id', $tenantId)->where('status', Machine::STATUS_ACTIVE)->count();
        $pendingSoCount = SalesOrder::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->whereIn('status', ['Confirmed', 'Processing', 'Partially Dispatched'])
            ->count();

        $todayMt = (float) PlantProductionEntry::where('tenant_id', $tenantId)
            ->whereHas('log', fn ($q) => $q->whereDate('log_date', $today))
            ->sum('produced_qty_mt');

        $monthMt = (float) PlantProductionEntry::where('tenant_id', $tenantId)
            ->whereHas('log', fn ($q) => $q->whereMonth('log_date', now()->month)->whereYear('log_date', now()->year))
            ->sum('produced_qty_mt');

        $recentLogs = PlantProductionLog::where('tenant_id', $tenantId)
            ->with(['plant:id,name,code', 'shift:id,name', 'entries.product:id,name,bag_size_kg'])
            ->orderByDesc('log_date')
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        $plants = Machine::where('tenant_id', $tenantId)->orderBy('name')->get(['id', 'name', 'code']);
        $shifts = ProductionShift::where('tenant_id', $tenantId)->orderBy('name')->get(['id', 'name']);
        $batches = PlantProductionEntry::where('tenant_id', $tenantId)
            ->whereNotNull('batch_number')
            ->where('batch_number', '!=', '')
            ->orderByDesc('id')
            ->distinct()
            ->limit(100)
            ->pluck('batch_number');

        $pendingSalesOrders = SalesOrder::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->whereIn('status', ['Confirmed', 'Processing', 'Partially Dispatched'])
            ->select(['id', 'sales_order_number', 'order_date', 'shipment_date', 'status'])
            ->with(['items' => fn ($q) => $q->select(['id', 'sales_order_id', 'product_id', 'item_name', 'quantity', 'produced_qty'])->with(['product:id,name,bag_size_kg,uom_id', 'product.uom:id,code'])])
            ->orderByDesc('order_date')
            ->limit(10)
            ->get();

        return view('modules.production.dashboard', compact(
            'activePlantsCount',
            'pendingSoCount',
            'todayMt',
            'monthMt',
            'recentLogs',
            'pendingSalesOrders',
            'plants',
            'shifts',
            'batches'
        ));
    }
}
