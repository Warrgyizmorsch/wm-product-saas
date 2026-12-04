<?php

namespace App\Domains\Purchase\Policies;

use App\Domains\Purchase\Models\PurchaseReturn;
use App\Models\User;
use App\Services\Access\AccessService;

class PurchaseReturnPolicy
{
    public function __construct(private readonly AccessService $access)
    {
    }

    public function viewAny(User $user): bool
    {
        return $this->access->allows($user, 'purchase.returns.view', [
            'tenant_id'     => $user->tenant_id,
            'owner_id'      => $user->id,
            'branch_id'     => $user->branch_id,
            'department_id' => $user->department_id,
            'company_id'    => $user->company_id,
        ]);
    }

    public function view(User $user, PurchaseReturn $return): bool
    {
        return $this->access->allows($user, 'purchase.returns.view', [
            'tenant_id'     => $return->tenant_id,
            'owner_id'      => $return->created_by ?? $user->id,
            'branch_id'     => $return->branch_id ?? $user->branch_id,
            'department_id' => $user->department_id,
            'company_id'    => $return->company_id ?? $user->company_id,
        ]);
    }

    public function create(User $user): bool
    {
        return $this->access->allows($user, 'purchase.returns.create', [
            'tenant_id'     => $user->tenant_id,
            'owner_id'      => $user->id,
            'branch_id'     => $user->branch_id,
            'department_id' => $user->department_id,
            'company_id'    => $user->company_id,
        ]);
    }

    public function update(User $user, PurchaseReturn $return): bool
    {
        return $this->access->allows($user, 'purchase.returns.create', [
            'tenant_id'     => $return->tenant_id,
            'owner_id'      => $return->created_by ?? $user->id,
            'branch_id'     => $return->branch_id ?? $user->branch_id,
            'department_id' => $user->department_id,
            'company_id'    => $return->company_id ?? $user->company_id,
        ]);
    }

    public function approve(User $user, PurchaseReturn $return): bool
    {
        return $this->access->allows($user, 'purchase.returns.approve', [
            'tenant_id'     => $return->tenant_id,
            'owner_id'      => $return->created_by ?? $user->id,
            'branch_id'     => $return->branch_id ?? $user->branch_id,
            'department_id' => $user->department_id,
            'company_id'    => $return->company_id ?? $user->company_id,
        ]);
    }

    public function delete(User $user, PurchaseReturn $return): bool
    {
        return $this->access->allows($user, 'purchase.returns.create', [
            'tenant_id'     => $return->tenant_id,
            'owner_id'      => $return->created_by ?? $user->id,
            'branch_id'     => $return->branch_id ?? $user->branch_id,
            'department_id' => $user->department_id,
            'company_id'    => $return->company_id ?? $user->company_id,
        ]);
    }
}
