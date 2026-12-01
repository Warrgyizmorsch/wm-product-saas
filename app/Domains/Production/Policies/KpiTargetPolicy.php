<?php

namespace App\Domains\Production\Policies;

use App\Models\User;

class KpiTargetPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasProductionPermission('production.intelligence.view');
    }

    public function manage(User $user): bool
    {
        if (!$user->hasProductionPermission('production.intelligence.view')) {
            return false;
        }

        return $user->hasProductionPermission('production.work_center.manage')
            || $user->hasProductionPermission('production.order.update')
            || $user->hasProductionPermission('production.cost_adjustment.create')
            || $user->hasProductionPermission('production.routing.create')
            || $user->hasProductionPermission('production.bom.create');
    }
}
