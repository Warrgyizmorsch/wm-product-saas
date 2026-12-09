<?php

namespace App\Domains\Production\Repositories;

use App\Domains\Production\Models\ProductionBom;
use Illuminate\Database\Eloquent\Collection;

class ProductionBomRepository implements ProductionBomRepositoryInterface
{
    public function getAll(array $filters = []): Collection
    {
        $query = ProductionBom::query()->with(['product', 'creator', 'routing.operations', 'operationMaterials']);

        if (!empty($filters['product_id'])) {
            $query->where('product_id', $filters['product_id']);
        }

        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (!empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($q) use ($search) {
                $q->where('bom_number', 'like', "%{$search}%")
                  ->orWhereHas('product', function ($pq) use ($search) {
                      $pq->where('name', 'like', "%{$search}%")
                        ->orWhere('sku', 'like', "%{$search}%");
                  });
            });
        }

        return $query->orderBy('bom_number')->get();
    }

    public function paginateAll(array $filters = [], int $perPage = 10): \Illuminate\Contracts\Pagination\LengthAwarePaginator
    {
        $query = ProductionBom::query()->with(['product', 'creator', 'routing.operations', 'operationMaterials']);

        if (!empty($filters['product_id'])) {
            $query->where('product_id', $filters['product_id']);
        }

        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (!empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($q) use ($search) {
                $q->where('bom_number', 'like', "%{$search}%")
                  ->orWhereHas('product', function ($pq) use ($search) {
                      $pq->where('name', 'like', "%{$search}%")
                        ->orWhere('sku', 'like', "%{$search}%");
                  });
            });
        }

        $sortBy = $filters['sort_by'] ?? 'bom_number';
        $sortOrder = $filters['sort_order'] ?? 'asc';

        if (!in_array($sortBy, ['bom_number', 'bom_name', 'base_quantity'])) {
            $sortBy = 'bom_number';
        }
        if (!in_array($sortOrder, ['asc', 'desc'])) {
            $sortOrder = 'asc';
        }

        return $query->orderBy($sortBy, $sortOrder)->paginate($perPage);
    }

    public function find(int $id): ?ProductionBom
    {
        return ProductionBom::find($id);
    }

    public function create(array $data): ProductionBom
    {
        return ProductionBom::create($data);
    }

    public function update(int $id, array $data): ProductionBom
    {
        $bom = ProductionBom::findOrFail($id);
        $bom->update($data);
        return $bom;
    }

    public function delete(int $id): bool
    {
        $bom = ProductionBom::findOrFail($id);
        return $bom->delete();
    }

    public function getActiveBom(int $productId): ?ProductionBom
    {
        return ProductionBom::query()
            ->active()
            ->where('product_id', $productId)
            ->first();
    }

    public function getBomWithComponents(int $id): ?ProductionBom
    {
        return ProductionBom::query()
            ->with([
                'product',
                'baseUom',
                'routing.operations' => fn($q) => $q->orderBy('sequence'),
                'routing.operations.workCenter',
                'routing.operations.section',
                'routing.operations.machine',
                'routing.operations.manualProduction',
                'routing.operations.vendor',
                'routing.operations.primaryOperation',
                'items.material',
                'items.uom',
                'outputs.product.uom', // joint BOM outputs
                'operationMaterials.routingOperation' => fn($q) => $q->withTrashed(),
                'operationMaterials.material.uom',
                'operationMaterials.uom',
                'operationMaterials.childBom',
                'operationMaterials.replacesMaterial.material',
                'approvals.user',
                'creator',
                'approver',
            ])
            ->find($id);
    }

    public function getBomsByProductUnscoped(int $productId, int $tenantId): Collection
    {
        return ProductionBom::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('product_id', $productId)
            ->get();
    }

    public function versionExistsUnscoped(int $productId, string $version, int $tenantId): bool
    {
        return ProductionBom::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('product_id', $productId)
            ->where('version', $version)
            ->exists();
    }
}
