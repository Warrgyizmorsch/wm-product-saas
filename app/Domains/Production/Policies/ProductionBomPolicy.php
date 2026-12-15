<?php

namespace App\Domains\Production\Policies;

use App\Domains\Production\Models\ProductionBom;
use App\Models\User;

class ProductionBomPolicy
{
    private const VIEW_PERMISSIONS = [
        'production.bom.create',
        'production.bom.update',
        'production.bom.approve',
    ];

    public function viewAny(User $user): bool
    {
        return $user->hasAnyProductionPermission(self::VIEW_PERMISSIONS);
    }

    public function view(User $user, ProductionBom $bom): bool
    {
        return (int) $bom->tenant_id === (int) $user->tenant_id
            && $user->hasAnyProductionPermission(self::VIEW_PERMISSIONS, (int) $bom->tenant_id);
    }

    public function create(User $user): bool
    {
        return $user->hasProductionPermission('production.bom.create');
    }

    public function update(User $user, ProductionBom $bom): bool
    {
        return $bom->status === 'draft'
            && $user->hasProductionPermission('production.bom.update', $bom->tenant_id);
    }

    public function delete(User $user, ProductionBom $bom): bool
    {
        return in_array($bom->status, ['draft', 'under_revision'])
            && $user->hasProductionPermission('production.bom.update', $bom->tenant_id);
    }

    public function approve(User $user, ProductionBom $bom): bool
    {
        return $bom->status === 'pending_approval'
            && $user->hasProductionPermission('production.bom.approve', $bom->tenant_id);
    }

    public function cancel(User $user, ProductionBom $bom): bool
    {
        return $user->hasProductionPermission('production.bom.approve', $bom->tenant_id);
    }
}
