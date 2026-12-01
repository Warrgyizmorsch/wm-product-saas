<?php

namespace App\Domains\Production\Policies;

use App\Models\User;

class ManufacturingIntelligencePolicy
{
    /**
     * Determine if the user can view dashboards, reports, and analytics.
     */
    public function view(User $user): bool
    {
        return $user->hasProductionPermission('production.intelligence.view');
    }

    /**
     * Determine if the user can manage dashboard preferences and alert rules.
     */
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
