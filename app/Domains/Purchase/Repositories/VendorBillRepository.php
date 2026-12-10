<?php

namespace App\Domains\Purchase\Repositories;

use App\Domains\Purchase\Models\VendorBill;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class VendorBillRepository
{
    public function getPaginatedBills(array $filters = [], int $perPage = 10): LengthAwarePaginator
    {
        $tenantId = require_tenant_id();

        $query = VendorBill::where('tenant_id', $tenantId)
            ->with(['vendor', 'purchaseOrder', 'goodsReceiptNote', 'items.product']);

        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (!empty($filters['search'])) {
            $search = '%' . trim($filters['search']) . '%';
            $query->where('bill_number', 'like', $search);
        }

        $sortBy = $filters['sort_by'] ?? 'id';
        $sortOrder = strtolower((string) ($filters['sort_order'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
        $allowedSorts = ['id', 'bill_number', 'bill_date', 'due_date', 'grand_total', 'status'];

        if (in_array($sortBy, $allowedSorts)) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->orderBy('id', 'desc');
        }

        return $query->paginate($perPage)->withQueryString();
    }

    public function find(int $id): ?VendorBill
    {
        $tenantId = require_tenant_id();
        return VendorBill::where('tenant_id', $tenantId)->find($id);
    }

    public function findWithDetails(int $id): VendorBill
    {
        $tenantId = require_tenant_id();
        return VendorBill::where('tenant_id', $tenantId)
            ->with([
                'vendor',
                'purchaseOrder',
                'items.product',
                'payments',
                'purchaseReturns'
            ])
            ->findOrFail($id);
    }

    public function getNextBillNumber(int $tenantId): string
    {
        $year = now()->format('Y');
        $prefix = "BILL-{$year}-";

        $lastBill = DB::table('vendor_bills')
            ->where('tenant_id', $tenantId)
            ->where('bill_number', 'like', "{$prefix}%")
            ->orderBy('id', 'desc')
            ->value('bill_number');

        $nextNum = 1;
        if ($lastBill) {
            $numStr = str_replace($prefix, '', $lastBill);
            $nextNum = ((int) $numStr) + 1;
        }

        $billNumber = $prefix . str_pad($nextNum, 6, '0', STR_PAD_LEFT);
        while (DB::table('vendor_bills')->where('tenant_id', $tenantId)->where('bill_number', $billNumber)->exists()) {
            $nextNum++;
            $billNumber = $prefix . str_pad($nextNum, 6, '0', STR_PAD_LEFT);
        }

        return $billNumber;
    }

    public function create(array $data): VendorBill
    {
        return VendorBill::create($data);
    }

    public function update(VendorBill $bill, array $data): bool
    {
        return $bill->update($data);
    }
}
