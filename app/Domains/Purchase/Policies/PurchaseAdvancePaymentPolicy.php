<?php

namespace App\Domains\Purchase\Policies;

use App\Domains\Purchase\Models\PurchaseAdvancePayment;
use App\Models\User;
use App\Services\Access\AccessService;

class PurchaseAdvancePaymentPolicy
{
    public function __construct(private readonly AccessService $access)
    {
    }

    public function viewAny(User $user): bool
    {
        return $this->access->allows($user, 'purchase.advances.view', [
            'tenant_id'     => $user->tenant_id,
            'owner_id'      => $user->id,
            'branch_id'     => $user->branch_id,
            'department_id' => $user->department_id,
            'company_id'    => $user->company_id,
        ]);
    }

    public function view(User $user, PurchaseAdvancePayment $advance): bool
    {
        return $this->access->allows($user, 'purchase.advances.view', [
            'tenant_id'     => $advance->tenant_id,
            'owner_id'      => $advance->created_by ?? $user->id,
            'branch_id'     => $advance->branch_id ?? $user->branch_id,
            'department_id' => $user->department_id,
            'company_id'    => $advance->company_id ?? $user->company_id,
        ]);
    }

    public function create(User $user): bool
    {
        return $this->access->allows($user, 'purchase.advances.create', [
            'tenant_id'     => $user->tenant_id,
            'owner_id'      => $user->id,
            'branch_id'     => $user->branch_id,
            'department_id' => $user->department_id,
            'company_id'    => $user->company_id,
        ]);
    }

    public function update(User $user, PurchaseAdvancePayment $advance): bool
    {
        return $this->access->allows($user, 'purchase.advances.create', [
            'tenant_id'     => $advance->tenant_id,
            'owner_id'      => $advance->created_by ?? $user->id,
            'branch_id'     => $advance->branch_id ?? $user->branch_id,
            'department_id' => $user->department_id,
            'company_id'    => $advance->company_id ?? $user->company_id,
        ]);
    }

    public function delete(User $user, PurchaseAdvancePayment $advance): bool
    {
        return $this->access->allows($user, 'purchase.advances.create', [
            'tenant_id'     => $advance->tenant_id,
            'owner_id'      => $advance->created_by ?? $user->id,
            'branch_id'     => $advance->branch_id ?? $user->branch_id,
            'department_id' => $user->department_id,
            'company_id'    => $advance->company_id ?? $user->company_id,
        ]);
    }
}
