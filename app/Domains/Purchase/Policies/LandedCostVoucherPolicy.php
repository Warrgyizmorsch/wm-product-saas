<?php

namespace App\Domains\Purchase\Policies;

use App\Domains\Purchase\Models\LandedCostVoucher;
use App\Models\User;
use App\Services\Access\AccessService;

class LandedCostVoucherPolicy
{
    public function __construct(private readonly AccessService $access)
    {
    }

    public function viewAny(User $user): bool
    {
        return $this->access->allows($user, 'purchase.landed_costs.view', [
            'tenant_id'     => $user->tenant_id,
            'owner_id'      => $user->id,
            'branch_id'     => $user->branch_id,
            'department_id' => $user->department_id,
            'company_id'    => $user->company_id,
        ]);
    }

    public function view(User $user, LandedCostVoucher $voucher): bool
    {
        return $this->access->allows($user, 'purchase.landed_costs.view', [
            'tenant_id'     => $voucher->tenant_id,
            'owner_id'      => $voucher->created_by ?? $user->id,
            'branch_id'     => $voucher->branch_id ?? $user->branch_id,
            'department_id' => $user->department_id,
            'company_id'    => $voucher->company_id ?? $user->company_id,
        ]);
    }

    public function create(User $user): bool
    {
        return $this->access->allows($user, 'purchase.landed_costs.create', [
            'tenant_id'     => $user->tenant_id,
            'owner_id'      => $user->id,
            'branch_id'     => $user->branch_id,
            'department_id' => $user->department_id,
            'company_id'    => $user->company_id,
        ]);
    }

    public function update(User $user, LandedCostVoucher $voucher): bool
    {
        return $this->access->allows($user, 'purchase.landed_costs.create', [
            'tenant_id'     => $voucher->tenant_id,
            'owner_id'      => $voucher->created_by ?? $user->id,
            'branch_id'     => $voucher->branch_id ?? $user->branch_id,
            'department_id' => $user->department_id,
            'company_id'    => $voucher->company_id ?? $user->company_id,
        ]);
    }

    public function post(User $user, LandedCostVoucher $voucher): bool
    {
        return $this->access->allows($user, 'purchase.landed_costs.post', [
            'tenant_id'     => $voucher->tenant_id,
            'owner_id'      => $voucher->created_by ?? $user->id,
            'branch_id'     => $voucher->branch_id ?? $user->branch_id,
            'department_id' => $user->department_id,
            'company_id'    => $voucher->company_id ?? $user->company_id,
        ]);
    }

    public function delete(User $user, LandedCostVoucher $voucher): bool
    {
        return $this->access->allows($user, 'purchase.landed_costs.delete', [
            'tenant_id'     => $voucher->tenant_id,
            'owner_id'      => $voucher->created_by ?? $user->id,
            'branch_id'     => $voucher->branch_id ?? $user->branch_id,
            'department_id' => $user->department_id,
            'company_id'    => $voucher->company_id ?? $user->company_id,
        ]);
    }
}
