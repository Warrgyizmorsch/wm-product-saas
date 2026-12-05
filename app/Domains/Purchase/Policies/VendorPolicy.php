<?php

namespace App\Domains\Purchase\Policies;

use App\Models\User;
use App\Services\Access\AccessService;
use Illuminate\Database\Eloquent\Model;

class VendorPolicy
{
    public function __construct(private readonly AccessService $access)
    {
    }

    public function viewAny(User $user): bool
    {
        return $this->access->allows($user, 'purchase.vendors.view', [
            'tenant_id'     => $user->tenant_id,
            'owner_id'      => $user->id,
            'branch_id'     => $user->branch_id,
            'department_id' => $user->department_id,
            'company_id'    => $user->company_id,
        ]);
    }

    public function view(User $user, Model $vendor): bool
    {
        return $this->access->allows($user, 'purchase.vendors.view', [
            'tenant_id'     => $vendor->tenant_id ?? $user->tenant_id,
            'owner_id'      => $vendor->created_by ?? $user->id,
            'branch_id'     => $vendor->branch_id ?? $user->branch_id,
            'department_id' => $user->department_id,
            'company_id'    => $vendor->company_id ?? $user->company_id,
        ]);
    }

    public function create(User $user): bool
    {
        return $this->access->allows($user, 'purchase.vendors.create', [
            'tenant_id'     => $user->tenant_id,
            'owner_id'      => $user->id,
            'branch_id'     => $user->branch_id,
            'department_id' => $user->department_id,
            'company_id'    => $user->company_id,
        ]);
    }

    public function update(User $user, Model $vendor): bool
    {
        return $this->access->allows($user, 'purchase.vendors.edit', [
            'tenant_id'     => $vendor->tenant_id ?? $user->tenant_id,
            'owner_id'      => $vendor->created_by ?? $user->id,
            'branch_id'     => $vendor->branch_id ?? $user->branch_id,
            'department_id' => $user->department_id,
            'company_id'    => $vendor->company_id ?? $user->company_id,
        ]);
    }

    public function delete(User $user, Model $vendor): bool
    {
        return $this->access->allows($user, 'purchase.vendors.edit', [
            'tenant_id'     => $vendor->tenant_id ?? $user->tenant_id,
            'owner_id'      => $vendor->created_by ?? $user->id,
            'branch_id'     => $vendor->branch_id ?? $user->branch_id,
            'department_id' => $user->department_id,
            'company_id'    => $vendor->company_id ?? $user->company_id,
        ]);
    }
}
