<?php

namespace App\Domains\HRMS\Controllers;

use App\Domains\HRMS\Models\Asset;
use App\Domains\HRMS\Models\AssetCategory;
use App\Domains\HRMS\Models\AssetItem;
use App\Domains\HRMS\Repositories\AssetRepositoryInterface;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\Rule;

class AssetController extends Controller
{
    public function __construct(
        private readonly AssetRepositoryInterface $assetRepository
    ) {}

    private function redirectToRegister(): RedirectResponse
    {
        return Route::has('accounting.fixed-assets.index')
            ? redirect()->route('accounting.fixed-assets.index')
            : redirect()->back();
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', Asset::class);

        $rules = [
            'asset_category_id' => 'required|exists:asset_categories,id',
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:500',
            'brand' => 'nullable|string|max:255',
            'model_number' => 'nullable|string|max:255',
            'purchase_date' => 'nullable|date',
            'purchase_cost' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:1000',
            'units' => 'required|array|min:1',
            'units.*.asset_code' => 'required|string|max:255',
            'units.*.serial_number' => 'required|string|max:255',
            'units.*.condition' => 'required|string|in:new,good,fair,damaged,scrapped',
        ];

        $submittedCodes = [];
        $submittedSerials = [];
        foreach ($request->input('units', []) as $u) {
            $code = trim($u['asset_code'] ?? '');
            $serial = trim($u['serial_number'] ?? '');
            if ($code !== '') {
                if (in_array($code, $submittedCodes)) {
                    return redirect()->back()->withInput()->with('error', __('hrms.assets.error_dup_code', ['code' => $code]));
                }
                $submittedCodes[] = $code;
            }
            if ($serial !== '') {
                if (in_array($serial, $submittedSerials)) {
                    return redirect()->back()->withInput()->with('error', __('hrms.assets.error_dup_serial', ['serial' => $serial]));
                }
                $submittedSerials[] = $serial;
            }
        }

        $validated = $request->validate($rules);
        $this->assetRepository->createAssetItemWithUnits($validated);

        return $this->redirectToRegister()->with('success', __('hrms.assets.success_logged'));
    }

    public function update(Request $request, Asset $asset): RedirectResponse
    {
        $this->authorize('update', $asset);

        $rules = [
            'asset_code' => [
                'required', 'string', 'max:255',
                Rule::unique('assets', 'asset_code')
                    ->where('asset_item_id', $asset->asset_item_id)
                    ->where('tenant_id', $asset->tenant_id)
                    ->ignore($asset->id)
            ],
            'brand' => 'nullable|string|max:255',
            'model_number' => 'nullable|string|max:255',
            'serial_number' => 'required|string|max:255',
            'purchase_date' => 'nullable|date',
            'purchase_cost' => 'nullable|numeric|min:0',
            'condition' => 'required|string|in:new,good,fair,damaged,scrapped',
            'notes' => 'nullable|string|max:1000',
        ];

        if ($request->has('asset_item_id')) {
            $rules['asset_item_id'] = 'required|exists:asset_items,id';
        } else {
            $rules['asset_category_id'] = 'required|exists:asset_categories,id';
            $rules['name'] = 'required|string|max:255';
        }

        $validated = $request->validate($rules);
        $this->assetRepository->updateAsset($asset, $validated);

        return $this->redirectToRegister()->with('success', __('hrms.assets.success_updated'));
    }

    public function destroy(Asset $asset): RedirectResponse
    {
        $this->authorize('delete', $asset);

        if ($asset->status === 'allocated' || $asset->assigned_employee_id !== null) {
            return redirect()->back()->with('error', __('hrms.assets.error_asset_allocated', ['code' => $asset->asset_code]));
        }

        if ($reason = $asset->blockingAccountingRecords()) {
            return redirect()->back()->with('error', __('hrms.assets.error_asset_blocked_accounting', ['code' => $asset->asset_code, 'reason' => $reason]));
        }

        $this->assetRepository->deleteAsset($asset);

        return $this->redirectToRegister()->with('success', __('hrms.assets.success_deleted'));
    }

    public function storeCategory(Request $request): RedirectResponse
    {
        $this->authorize('create', Asset::class);

        $validated = $request->validate([
            'company_id' => 'required|exists:companies,id',
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:500',
            'fixed_asset_account_id' => 'nullable|integer|exists:chart_of_accounts,id',
            'is_production_machinery' => 'boolean',
        ]);
        $validated['is_production_machinery'] = $request->boolean('is_production_machinery');

        $this->assetRepository->storeCategory($validated);

        return $this->redirectToRegister()->with('success', __('hrms.assets.success_cat_created'));
    }

    public function updateCategory(Request $request, AssetCategory $assetCategory): RedirectResponse
    {
        $this->authorize('update', Asset::class);

        $validated = $request->validate([
            'company_id' => 'required|exists:companies,id',
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:500',
            'fixed_asset_account_id' => 'nullable|integer|exists:chart_of_accounts,id',
            'is_production_machinery' => 'boolean',
        ]);
        $validated['is_production_machinery'] = $request->boolean('is_production_machinery');

        $this->assetRepository->updateCategory($assetCategory, $validated);

        return $this->redirectToRegister()->with('success', __('hrms.assets.success_cat_updated'));
    }

    public function destroyCategory(AssetCategory $assetCategory): RedirectResponse
    {
        $this->authorize('delete', Asset::class);

        $assetCount = $assetCategory->assets()->count();
        if ($assetCount > 0) {
            return redirect()->back()->with('error', __('hrms.assets.error_cat_has_assets', ['name' => $assetCategory->name, 'count' => $assetCount]));
        }

        $itemCount = AssetItem::where('asset_category_id', $assetCategory->id)->count();
        if ($itemCount > 0) {
            return redirect()->back()->with('error', __('hrms.assets.error_cat_has_items', ['name' => $assetCategory->name, 'count' => $itemCount]));
        }

        $this->assetRepository->deleteCategory($assetCategory);

        return $this->redirectToRegister()->with('success', __('hrms.assets.success_cat_deleted'));
    }

    public function export(Request $request): \Illuminate\Http\Response|\Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        $this->authorize('viewAny', Asset::class);

        return $this->assetRepository->export($request->all());
    }

    public function import(Request $request): RedirectResponse
    {
        $this->authorize('create', Asset::class);

        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv|max:5120',
        ]);

        $result = $this->assetRepository->import($request->file('file'));

        if (isset($result['success']) && !$result['success']) {
            return redirect()->back()->with('error', $result['message'] ?? __('hrms.assets.error_import_assets'));
        }

        return redirect()->back()->with('success', $result['message'] ?? __('hrms.assets.success_assets_imported', ['count' => '']));
    }

    public function downloadTemplate(): \Illuminate\Http\Response|\Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        $this->authorize('viewAny', Asset::class);

        return $this->assetRepository->downloadTemplate();
    }

    public function exportCategories(Request $request): \Illuminate\Http\Response|\Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        $this->authorize('viewAny', Asset::class);

        return $this->assetRepository->exportCategories($request->all());
    }

    public function importCategories(Request $request): RedirectResponse
    {
        $this->authorize('create', Asset::class);

        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv|max:5120',
        ]);

        $result = $this->assetRepository->importCategories($request->file('file'));

        if (isset($result['success']) && !$result['success']) {
            return redirect()->back()->with('error', $result['message'] ?? __('hrms.assets.error_import_categories'));
        }

        return redirect()->back()->with('success', $result['message'] ?? __('hrms.assets.success_categories_imported', ['count' => '']));
    }

    public function downloadCategoriesTemplate(): \Illuminate\Http\Response|\Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        $this->authorize('viewAny', Asset::class);

        return $this->assetRepository->downloadCategoriesTemplate();
    }

    /**
     * Delegate any accidental static method calls to container-resolved instance.
     */
    public static function __callStatic(string $method, array $parameters)
    {
        return app(static::class)->$method(...$parameters);
    }
}

