<?php

namespace App\Domains\Inventory\Controllers;

use App\Domains\Inventory\Models\StockTransaction;
use App\Domains\Inventory\Models\Tank;
use App\Domains\Inventory\Models\TankDipCheck;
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
        $latestDip = TankDipCheck::query()
            ->orderByDesc('checked_on')
            ->orderByDesc('id')
            ->get()
            ->unique('tank_id')
            ->keyBy('tank_id');
        $warehouses = Warehouse::query()->where('status', 'active')->orderBy('name')->get();

        return view('modules.inventory.tanks.index', compact('tanks', 'stock', 'latestDip', 'warehouses'));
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
        $dipChecks = TankDipCheck::query()
            ->with(['product', 'checker'])
            ->where('tank_id', $tank->id)
            ->orderByDesc('checked_on')
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        return view('modules.inventory.tanks.show', compact('tank', 'stockQty', 'movements', 'dipChecks'));
    }

    public function logDipCheck(Request $request, Tank $tank): RedirectResponse
    {
        $this->authorize('update', $tank->warehouse);

        $data = $request->validate([
            'checked_on' => 'nullable|date',
            'dip_mm' => 'nullable|numeric|min:0',
            'temperature_c' => 'nullable|numeric',
            'dip_mt' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:500',
        ]);

        $tank->load('product');
        $product = $tank->product;
        $bookMt = round($tank->stockQty(), 4);

        $dipMm = isset($data['dip_mm']) && $data['dip_mm'] !== '' ? (float) $data['dip_mm'] : null;
        $tempC = isset($data['temperature_c']) && $data['temperature_c'] !== ''
            ? (float) $data['temperature_c']
            : ($product?->operating_temperature !== null ? (float) $product->operating_temperature : null);

        $volumeM3 = ($dipMm !== null && $tank->strapping_factor !== null)
            ? round($dipMm * (float) $tank->strapping_factor, 4)
            : null;

        $density = ($tempC !== null && $product?->density_d20 !== null && $product?->density_k !== null)
            ? round((float) $product->density_d20 * (1 - (float) $product->density_k * ($tempC - 20)), 6)
            : null;

        if (isset($data['dip_mt']) && $data['dip_mt'] !== '') {
            $dipMt = round((float) $data['dip_mt'], 4);
        } elseif ($volumeM3 !== null && $density !== null) {
            $dipMt = round($volumeM3 * $density, 4);
        } else {
            $dipMt = $bookMt;
        }

        $diffMt = round($dipMt - $bookMt, 4);
        $toleranceMt = round(max(0.003 * $bookMt, 0.10), 4);
        $status = abs($diffMt) > $toleranceMt ? 'breach' : 'within_tolerance';

        TankDipCheck::create([
            'tenant_id' => $this->tenantId(),
            'company_id' => $tank->company_id ?? auth()->user()?->company_id,
            'branch_id' => $tank->branch_id ?? auth()->user()?->branch_id,
            'tank_id' => $tank->id,
            'product_id' => $tank->product_id,
            'checked_on' => $data['checked_on'] ?? now()->toDateString(),
            'dip_mm' => $dipMm,
            'temperature_c' => $tempC,
            'density' => $density,
            'volume_m3' => $volumeM3,
            'dip_mt' => $dipMt,
            'book_mt' => $bookMt,
            'difference_mt' => $diffMt,
            'tolerance_mt' => $toleranceMt,
            'status' => $status,
            'notes' => $data['notes'] ?? null,
            'checked_by' => auth()->id(),
        ]);

        $msg = "Dip check logged for {$tank->code}: Dip {$dipMt} MT vs Book {$bookMt} MT (Diff {$diffMt} MT, Tolerance ±{$toleranceMt} MT — " . ($status === 'breach' ? 'BREACH, approval needed' : 'Within tolerance') . ').';

        return back()->with($status === 'breach' ? 'warning' : 'success', $msg);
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
