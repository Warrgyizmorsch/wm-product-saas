<?php

namespace App\Domains\HRMS\Repositories;

use App\Domains\HRMS\Models\Asset;
use App\Domains\HRMS\Models\AssetCategory;
use App\Domains\HRMS\Models\AssetItem;

interface AssetRepositoryInterface
{
    public function storeAsset(array $validated): Asset;

    public function createAssetItemWithUnits(array $validated): AssetItem;

    public function updateAsset(Asset $asset, array $validated): bool;

    public function updateAssetItem(AssetItem $assetItem, array $validated): bool;

    public function deleteAsset(Asset $asset): bool;

    public function storeCategory(array $validated): AssetCategory;

    public function updateCategory(AssetCategory $category, array $validated): bool;

    public function deleteCategory(AssetCategory $category): bool;

    public function storeAssetItem(array $validated): AssetItem;

    public function export(array $filters = []): \Illuminate\Http\Response|\Symfony\Component\HttpFoundation\BinaryFileResponse;

    public function import(\Illuminate\Http\UploadedFile $file): array;

    public function downloadTemplate(): \Illuminate\Http\Response|\Symfony\Component\HttpFoundation\BinaryFileResponse;

    public function exportCategories(array $filters = []): \Illuminate\Http\Response|\Symfony\Component\HttpFoundation\BinaryFileResponse;

    public function importCategories(\Illuminate\Http\UploadedFile $file): array;

    public function downloadCategoriesTemplate(): \Illuminate\Http\Response|\Symfony\Component\HttpFoundation\BinaryFileResponse;
}
