<?php

namespace App\Domains\Production\Controllers;

use App\Domains\Inventory\Models\Product;
use App\Domains\Production\Models\Machine;
use App\Domains\Production\Models\ProductionDcsTag;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** The DCS tag list (instrument master): unit, normal band, alarm limits and the calibration correction factor. */
class DcsTagController extends Controller
{
    public function index(): View
    {
        $tags = ProductionDcsTag::with(['machine', 'product'])->where('tenant_id', require_tenant_id())->orderBy('sort_order')->orderBy('code')->get();

        return view('modules.production.dcs.tags.index', compact('tags'));
    }

    public function create(): View
    {
        return view('modules.production.dcs.tags.form', ['tag' => new ProductionDcsTag(['is_active' => true, 'in_hourly_sheet' => true, 'correction_factor' => 1]), 'machines' => $this->machines(), 'products' => $this->products()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $tenantId = require_tenant_id();
        $data = $this->validated($request, $tenantId, null);
        ProductionDcsTag::create($data + ['tenant_id' => $tenantId]);

        return redirect()->route('production.dcs.tags.index')->with('success', "Tag {$data['code']} created.");
    }

    public function edit(int $id): View
    {
        $tag = ProductionDcsTag::where('tenant_id', require_tenant_id())->findOrFail($id);

        return view('modules.production.dcs.tags.form', ['tag' => $tag, 'machines' => $this->machines(), 'products' => $this->products()]);
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $tenantId = require_tenant_id();
        $tag = ProductionDcsTag::where('tenant_id', $tenantId)->findOrFail($id);
        $tag->update($this->validated($request, $tenantId, $tag->id));

        return redirect()->route('production.dcs.tags.index')->with('success', "Tag {$tag->code} updated.");
    }

    private function validated(Request $request, int $tenantId, ?int $ignoreId): array
    {
        $data = $request->validate([
            'code'                      => ['required', 'string', 'max:30', Rule::unique('production_dcs_tags', 'code')->where('tenant_id', $tenantId)->ignore($ignoreId)],
            'name'                      => ['required', 'string', 'max:150'],
            'parameter'                 => ['required', Rule::in(array_keys(ProductionDcsTag::PARAMETERS))],
            'unit'                      => ['required', 'string', 'max:20'],
            'machine_id'                => ['nullable', 'integer'],
            'product_id'                => ['nullable', 'integer'],
            'normal_min'                => ['nullable', 'numeric'],
            'normal_max'                => ['nullable', 'numeric', 'gte:normal_min'],
            'alarm_low'                 => ['nullable', 'numeric'],
            'alarm_high'                => ['nullable', 'numeric'],
            'correction_factor'         => ['required', 'numeric', 'between:0.5,1.5'],
            'correction_effective_from' => ['nullable', 'date'],
            'sort_order'                => ['nullable', 'integer', 'min:0'],
            'erp_use'                   => ['nullable', 'string', 'max:500'],
        ]);

        $data['is_flow'] = in_array($data['parameter'], ['feed_flow', 'product_flow'], true);
        $data['in_hourly_sheet'] = $request->boolean('in_hourly_sheet');
        $data['is_active'] = $request->boolean('is_active');
        $data['sort_order'] = $data['sort_order'] ?? 0;

        return $data;
    }

    private function machines()
    {
        return Machine::where('tenant_id', require_tenant_id())->orderBy('code')->get(['id', 'code', 'name']);
    }

    private function products()
    {
        return Product::where('tenant_id', require_tenant_id())->orderBy('name')->get(['id', 'name', 'sku']);
    }
}
