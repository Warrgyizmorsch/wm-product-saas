<?php

namespace App\Domains\Inventory\Controllers;

use App\Domains\Inventory\Models\StockTransaction;
use App\Domains\Inventory\Models\Tank;
use App\Domains\Inventory\Models\Warehouse;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

// shortcut: no repository/service layer for the demo; add one if tank logic grows.
// Access reuses the warehouse policy ('inventory.warehouses.manage'), so no new permission to seed.
class TankController extends Controller
{
    private function tenantId(): int
    {
        return tenant_id() ?? app(\App\Core\Tenant\TenantContext::class)->id() ?? 1;
    }

    private function rules(Request $request, ?Tank $tank = null): array
    {
        $tenantId = $this->tenantId();

        return [
            'warehouse_id' => ['required', Rule::exists('warehouses', 'id')->where('tenant_id', $tenantId)],
            'name' => 'required|string|max:255',
            'code' => [
                'required', 'string', 'max:50',
                Rule::unique('tanks', 'code')->where('tenant_id', $tenantId)->ignore($tank?->id),
            ],
            'capacity_mt' => 'nullable|numeric|min:0',
            'typical_temperature' => 'nullable|string|max:50',
            'strapping_factor' => 'nullable|numeric|min:0',
            'min_dip_mm' => 'nullable|numeric|min:0',
            'max_dip_mm' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:5000',
        ];
    }

    public function index(): View
    {
        $this->authorize('viewAny', Warehouse::class);

        $tanks = Tank::query()->with(['warehouse', 'product'])->orderBy('code')->get();
        $stock = $tanks->mapWithKeys(fn (Tank $t) => [$t->id => $t->stockQty()]);
        $warehouses = Warehouse::query()->where('status', 'active')->orderBy('name')->get();

        return view('modules.inventory.tanks.index', compact('tanks', 'stock', 'warehouses'));
    }

    public function show(Tank $tank): View
    {
        $this->authorize('viewAny', Warehouse::class);

        $tank->load(['warehouse', 'product']);
        $stockQty = $tank->stockQty();
        $movements = StockTransaction::query()
            ->with('product')
            ->where('tank_id', $tank->id)
            ->latest()
            ->limit(25)
            ->get();

        return view('modules.inventory.tanks.show', compact('tank', 'stockQty', 'movements'));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', Warehouse::class);

        $data = $request->validate($this->rules($request));
        $data['code'] = strtoupper($data['code']);

        Tank::create($data + ['tenant_id' => $this->tenantId()]);

        return redirect()->route('inventory.tanks.index')->with('success', 'Tank created successfully.');
    }

    public function update(Request $request, Tank $tank): RedirectResponse
    {
        $this->authorize('update', $tank->warehouse);

        $data = $request->validate($this->rules($request, $tank));
        $data['code'] = strtoupper($data['code']);

        // shortcut: moving a tank to another warehouse while it holds stock is not blocked for the demo.
        $tank->update($data);

        return redirect()->route('inventory.tanks.index')->with('success', 'Tank updated successfully.');
    }

    public function destroy(Tank $tank): RedirectResponse
    {
        $this->authorize('delete', $tank->warehouse);

        if ($tank->transactions()->exists()) {
            return redirect()->route('inventory.tanks.index')->with('error', 'Cannot delete a tank that has stock history.');
        }

        $tank->delete();

        return redirect()->route('inventory.tanks.index')->with('success', 'Tank deleted successfully.');
    }
}
