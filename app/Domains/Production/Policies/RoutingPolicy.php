<?php

namespace App\Domains\Production\Policies;

use App\Domains\Production\Models\Routing;
use App\Models\User;

class RoutingPolicy
{
    private const VIEW_PERMISSIONS = [
        'production.routing.create',
        'production.routing.update',
        'production.routing.approve',
        'production.routing.cancel',
    ];

    public function viewAny(User $user): bool
    {
        return $user->hasAnyProductionPermission(self::VIEW_PERMISSIONS);
    }

    public function view(User $user, Routing $routing): bool
    {
        return (int) $routing->tenant_id === (int) $user->tenant_id
            && $user->hasAnyProductionPermission(self::VIEW_PERMISSIONS, (int) $routing->tenant_id);
    }

    public function create(User $user): bool
    {
        return $user->hasProductionPermission('production.routing.create');
    }

    public function update(User $user, Routing $routing): bool
    {
        return $routing->isEditable()
            && $user->hasProductionPermission('production.routing.update', $routing->tenant_id);
    }

    public function delete(User $user, Routing $routing): bool
    {
        return $routing->isDraft()
            && $user->hasProductionPermission('production.routing.update', $routing->tenant_id);
    }

    public function submit(User $user, Routing $routing): bool
    {
        return $routing->isDraft()
            && $user->hasProductionPermission('production.routing.update', $routing->tenant_id);
    }

    public function approve(User $user, Routing $routing): bool
    {
        return $routing->isPendingApproval()
            && $user->hasProductionPermission('production.routing.approve', $routing->tenant_id);
    }

    public function reject(User $user, Routing $routing): bool
    {
        return $routing->isPendingApproval()
            && $user->hasProductionPermission('production.routing.approve', $routing->tenant_id);
    }

    public function cancel(User $user, Routing $routing): bool
    {
        return !$routing->isCancelled()
            && !$routing->isHistorical()
            && $user->hasProductionPermission('production.routing.cancel', $routing->tenant_id);
    }

    /** RT-IMPL-02: retire (active / scheduled → historical) needs the approve permission. */
    public function retire(User $user, Routing $routing): bool
    {
        return $routing->canBeRetired()
            && $user->hasProductionPermission('production.routing.approve', $routing->tenant_id);
    }

    public function duplicate(User $user, Routing $routing): bool
    {
        return $user->hasProductionPermission('production.routing.create', $routing->tenant_id);
    }
}
