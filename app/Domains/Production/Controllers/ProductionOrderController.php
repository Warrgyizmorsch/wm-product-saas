<?php

namespace App\Domains\Production\Controllers;

use App\Domains\Production\Models\PlantProductionLog;
use App\Domains\Production\Models\ProductionOrder;
use App\Domains\Sales\Models\SalesOrder;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * Blind Sales Order Production Queue: shows confirmed Sales Orders to the production team
 * with ONLY items and quantities to be produced — never rates, taxes, discounts, or amounts.
 */
class ProductionOrderController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', ProductionOrder::class);

        $tenantId = require_tenant_id();
        $search = trim((string) $request->input('search', ''));

        $orders = SalesOrder::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->whereIn('status', ['Confirmed', 'Processing', 'Partially Dispatched'])
            ->when($search !== '', fn ($q) => $q->where('sales_order_number', 'like', '%' . str_replace('SO-', '', $search) . '%'))
            ->select(['id', 'tenant_id', 'sales_order_number', 'order_date', 'shipment_date', 'status'])
            ->with([
                'items' => fn ($q) => $q->select(['id', 'sales_order_id', 'product_id', 'item_name', 'description', 'quantity', 'produced_qty'])
                    ->with(['product:id,name,sku,parent_id,is_family_head,variation_type,bag_size_kg,weight,weight_unit,uom_id', 'product.uom:id,code,name']),
            ])
            ->orderByDesc('order_date')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        return view('modules.production.orders.index', compact('orders'));
    }

    public function show(int $id): View
    {
        Gate::authorize('viewAny', ProductionOrder::class);

        $tenantId = require_tenant_id();

        $order = SalesOrder::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->select(['id', 'tenant_id', 'sales_order_number', 'order_date', 'shipment_date', 'status', 'notes'])
            ->with([
                'items' => fn ($q) => $q->select(['id', 'sales_order_id', 'product_id', 'item_name', 'description', 'quantity', 'produced_qty'])
                    ->with(['product:id,name,sku,parent_id,is_family_head,variation_type,bag_size_kg,weight,weight_unit,uom_id', 'product.uom:id,code,name', 'product.variants:id,parent_id,name,sku,bag_size_kg,uom_id']),
            ])
            ->find($id);

        abort_if(! $order, 404, 'Sales Order not found in production queue.');

        $logs = PlantProductionLog::where('tenant_id', $tenantId)
            ->whereHas('entries', fn ($q) => $q->where('sales_order_id', $order->id))
            ->with(['plant:id,name,code', 'shift:id,name', 'entries' => fn ($q) => $q->where('sales_order_id', $order->id)->with(['product:id,name,sku,bag_size_kg'])])
            ->orderByDesc('log_date')
            ->orderByDesc('id')
            ->get();

        return view('modules.production.orders.show', compact('order', 'logs'));
    }
}
