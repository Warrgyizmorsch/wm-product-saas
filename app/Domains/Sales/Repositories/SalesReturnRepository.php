<?php

namespace App\Domains\Sales\Repositories;

use App\Domains\Sales\Models\SalesReturn;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class SalesReturnRepository
{
    public function getPaginated(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $tenantId = tenant_id() ?? app(\App\Core\Tenant\TenantContext::class)->id() ?? 1;

        $query = SalesReturn::query()
            ->where('tenant_id', $tenantId)
            ->with(['customer.crmAccount', 'salesOrder']);

        if (!empty($filters['search'])) {
            $search = trim($filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('return_number', 'like', "%{$search}%")
                  ->orWhereHas('customer', function ($cq) use ($search) {
                      $cq->where('name', 'like', "%{$search}%");
                  });
            });
        }

        return $query->latest()->paginate($perPage)->withQueryString();
    }

    public function find(int $id): ?SalesReturn
    {
        return SalesReturn::withoutGlobalScope('rbac_scope')->with(['customer', 'salesOrder', 'invoice', 'items.product', 'items.warehouse'])->find($id);
    }

    public function create(array $data): SalesReturn
    {
        return SalesReturn::create($data);
    }
}
