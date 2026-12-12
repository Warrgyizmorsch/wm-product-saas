<?php

namespace App\Domains\Purchase\Repositories;

use App\Domains\Purchase\Models\PurchaseAdvancePayment;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class PurchaseAdvancePaymentRepository
{
    public function getPaginatedAdvances(array $filters = [], int $perPage = 10): LengthAwarePaginator
    {
        $tenantId = require_tenant_id();

        $query = PurchaseAdvancePayment::where('tenant_id', $tenantId)
            ->with(['vendor', 'purchaseOrder', 'bankAccount']);

        if (!empty($filters['search'])) {
            $search = '%' . trim($filters['search']) . '%';
            $query->where(function ($q) use ($search) {
                $q->where('payment_number', 'like', $search)
                  ->orWhere('reference_number', 'like', $search);
            });
        }

        $sortBy = $filters['sort_by'] ?? 'id';
        $sortOrder = strtolower((string) ($filters['sort_order'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
        if ($sortBy === 'advance_number') {
            $sortBy = 'payment_number';
        }
        $allowedSorts = ['id', 'payment_number', 'payment_date', 'amount'];

        if (in_array($sortBy, $allowedSorts)) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->orderBy('id', 'desc');
        }

        return $query->paginate($perPage)->withQueryString();
    }

    public function find(int $id): ?PurchaseAdvancePayment
    {
        $tenantId = require_tenant_id();
        return PurchaseAdvancePayment::where('tenant_id', $tenantId)->find($id);
    }

    public function getNextAdvanceNumber(int $tenantId): string
    {
        $year = now()->format('Y');
        $prefix = "ADV-{$year}-";

        do {
            $nextNum = \App\Support\TenantSequence::next($tenantId, "purchase_advance:{$year}", fn () => \App\Support\TenantSequence::highestSuffix(
                PurchaseAdvancePayment::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('payment_number', 'like', "{$prefix}%")
                    ->pluck('payment_number')
            ));
            $candidate = $prefix . str_pad((string) $nextNum, 6, '0', STR_PAD_LEFT);
        } while (PurchaseAdvancePayment::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('payment_number', $candidate)->exists());

        return $candidate;
    }

    public function create(array $data): PurchaseAdvancePayment
    {
        return PurchaseAdvancePayment::create($data);
    }
}
