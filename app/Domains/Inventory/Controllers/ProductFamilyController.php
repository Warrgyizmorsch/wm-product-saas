<?php

namespace App\Domains\Inventory\Controllers;

use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\ProductFamily;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Product Families screen: create a family (code + name) and tick the products that belong to it.
 * A product is in one family at most; products point at it by code (products.family). Same permissions as products.
 */
class ProductFamilyController extends Controller
{
    public function index(): View
    {
        $this->authorize('viewAny', Product::class);

        $families = ProductFamily::orderBy('code')->get();
        $counts = Product::whereNotNull('family')->selectRaw('family, count(*) as n')->groupBy('family')->pluck('n', 'family');

        return view('modules.inventory.families.index', compact('families', 'counts'));
    }

    public function create(): View
    {
        $this->authorize('viewAny', Product::class);

        return view('modules.inventory.families.form', ['family' => null, 'products' => $this->products(null), 'memberIds' => []]);
    }

    public function edit(ProductFamily $family): View
    {
        $this->authorize('viewAny', Product::class);

        $products = $this->products($family->code);

        return view('modules.inventory.families.form', [
            'family' => $family,
            'products' => $products,
            'memberIds' => $products->where('family', $family->code)->pluck('id')->all(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', Product::class);
        $tenantId = tenant_id() ?? app(\App\Core\Tenant\TenantContext::class)->id() ?? 1;
        $request->merge(['code' => strtoupper(trim((string) $request->input('code')))]);

        $data = $request->validate([
            'code' => ['required', 'string', 'max:60', 'regex:/^[A-Z0-9][A-Z0-9_\-]*$/', Rule::unique('product_families', 'code')->where('tenant_id', $tenantId)],
            'name' => 'required|string|max:255',
            'product_ids' => 'nullable|array',
            'product_ids.*' => ['integer', Rule::exists('products', 'id')->where('tenant_id', $tenantId)->whereNull('deleted_at')],
        ]);

        DB::transaction(function () use ($data, $tenantId): void {
            $family = ProductFamily::create(['tenant_id' => $tenantId, 'code' => $data['code'], 'name' => trim($data['name'])]);
            $this->assign($family, $data['product_ids'] ?? []);
        });

        return redirect()->route('inventory.families.index')->with('success', __('inventory.family_saved'));
    }

    public function update(Request $request, ProductFamily $family): RedirectResponse
    {
        $this->authorize('create', Product::class);

        $data = $request->validate([
            'name' => 'required|string|max:255',
            'product_ids' => 'nullable|array',
            'product_ids.*' => ['integer', Rule::exists('products', 'id')->where('tenant_id', $family->tenant_id)->whereNull('deleted_at')],
        ]);

        DB::transaction(function () use ($data, $family): void {
            $family->update(['name' => trim($data['name'])]);
            $this->assign($family, $data['product_ids'] ?? []);
        });

        return redirect()->route('inventory.families.index')->with('success', __('inventory.family_saved'));
    }

    public function destroy(ProductFamily $family): RedirectResponse
    {
        $this->authorize('create', Product::class);

        if ($family->isBagFamily()) {
            return back()->with('error', __('inventory.family_delete_bag'));
        }

        DB::transaction(function () use ($family): void {
            // every product of the tenant leaves the family, including the branches this user does not see
            Product::withoutGlobalScopes()->where('tenant_id', $family->tenant_id)->where('family', $family->code)->update(['family' => null]);
            $family->delete();
        });

        return redirect()->route('inventory.families.index')->with('success', __('inventory.family_deleted'));
    }

    /** Ticked products join the family (leaving any other); products of the family that are no longer ticked leave it. */
    private function assign(ProductFamily $family, array $ids): void
    {
        $ids = array_map('intval', $ids);
        Product::where('family', $family->code)->whereNotIn('id', $ids)->update(['family' => null]);
        if ($ids) {
            Product::whereIn('id', $ids)->update(['family' => $family->code]);
        }
    }

    /** Goods the user can see: active ones, plus the current members of the family being edited. */
    private function products(?string $code)
    {
        return Product::query()
            ->where(fn ($q) => $q->whereNull('item_type')->orWhere('item_type', '!=', 'Service'))
            ->where(function ($q) use ($code) {
                $q->where('status', 'active');
                if ($code) {
                    $q->orWhere('family', $code);
                }
            })
            ->orderBy('name')
            ->get(['id', 'name', 'sku', 'family']);
    }
}
