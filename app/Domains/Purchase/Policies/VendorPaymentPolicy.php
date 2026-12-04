<?php

namespace App\Domains\Purchase\Policies;

use App\Domains\Purchase\Models\VendorPayment;
use App\Models\User;
use App\Services\Access\AccessService;

class VendorPaymentPolicy
{
    public function __construct(private readonly AccessService $access)
    {
    }

    public function viewAny(User $user): bool
    {
        return $this->access->allows($user, 'purchase.payments.view', [
            'tenant_id'     => $user->tenant_id,
            'owner_id'      => $user->id,
            'branch_id'     => $user->branch_id,
            'department_id' => $user->department_id,
            'company_id'    => $user->company_id,
        ]);
    }

    public function view(User $user, VendorPayment $payment): bool
    {
        return $this->access->allows($user, 'purchase.payments.view', [
            'tenant_id'     => $payment->tenant_id,
            'owner_id'      => $payment->created_by ?? $user->id,
            'branch_id'     => $payment->branch_id ?? $user->branch_id,
            'department_id' => $user->department_id,
            'company_id'    => $payment->company_id ?? $user->company_id,
        ]);
    }

    public function create(User $user): bool
    {
        return $this->access->allows($user, 'purchase.payments.create', [
            'tenant_id'     => $user->tenant_id,
            'owner_id'      => $user->id,
            'branch_id'     => $user->branch_id,
            'department_id' => $user->department_id,
            'company_id'    => $user->company_id,
        ]);
    }

    public function update(User $user, VendorPayment $payment): bool
    {
        return $this->access->allows($user, 'purchase.payments.edit', [
            'tenant_id'     => $payment->tenant_id,
            'owner_id'      => $payment->created_by ?? $user->id,
            'branch_id'     => $payment->branch_id ?? $user->branch_id,
            'department_id' => $user->department_id,
            'company_id'    => $payment->company_id ?? $user->company_id,
        ]);
    }

    public function delete(User $user, VendorPayment $payment): bool
    {
        return $this->access->allows($user, 'purchase.payments.delete', [
            'tenant_id'     => $payment->tenant_id,
            'owner_id'      => $payment->created_by ?? $user->id,
            'branch_id'     => $payment->branch_id ?? $user->branch_id,
            'department_id' => $user->department_id,
            'company_id'    => $payment->company_id ?? $user->company_id,
        ]);
    }
}
