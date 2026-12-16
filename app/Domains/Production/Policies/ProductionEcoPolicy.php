<?php

namespace App\Domains\Production\Policies;

use App\Domains\Production\Models\ProductionEco;
use App\Models\User;

class ProductionEcoPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canManageMasterChanges($user);
    }

    public function view(User $user, ProductionEco $eco): bool
    {
        return (int) $eco->tenant_id === (int) $user->tenant_id
            && $this->canManageMasterChanges($user, (int) $eco->tenant_id);
    }

    public function create(User $user): bool
    {
        return $this->canManageMasterChanges($user);
    }

    public function update(User $user, ProductionEco $eco): bool
    {
        return $eco->isEditable()
            && $this->canManageMasterChanges($user, $eco->tenant_id);
    }

    public function delete(User $user, ProductionEco $eco): bool
    {
        return ($eco->isEditable() || $eco->isCancelled())
            && $this->canManageMasterChanges($user, $eco->tenant_id);
    }

    public function complete(User $user, ProductionEco $eco): bool
    {
        return $eco->canBeCompleted()
            && $this->canManageMasterChanges($user, $eco->tenant_id);
    }

    public function close(User $user, ProductionEco $eco): bool
    {
        return $this->complete($user, $eco);
    }

    public function cancel(User $user, ProductionEco $eco): bool
    {
        return $eco->canBeCancelled()
            && $this->canManageMasterChanges($user, $eco->tenant_id);
    }

    /**
     * Authorize BOM/Routing creators, updaters, or approvers within the target tenant.
     */
    private function canManageMasterChanges(User $user, ?int $tenantId = null): bool
    {
        foreach ([
            'production.bom.create',
            'production.bom.update',
            'production.bom.approve',
            'production.routing.create',
            'production.routing.update',
            'production.routing.approve',
        ] as $permission) {
            if ($user->hasProductionPermission($permission, $tenantId)) {
                return true;
            }
        }

        return false;
    }
}
