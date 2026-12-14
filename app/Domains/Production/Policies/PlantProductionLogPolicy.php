<?php

namespace App\Domains\Production\Policies;

use App\Domains\Production\Models\PlantProductionLog;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class PlantProductionLogPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->hasProductionPermission('production.mes.execute')
            || $user->hasProductionPermission('production.order.create')
            || $user->hasProductionPermission('production.order.update')
            || $user->hasProductionPermission('production.intelligence.view');
    }

    public function view(User $user, PlantProductionLog $log): bool
    {
        return $user->hasProductionPermission('production.mes.execute', (int) $log->tenant_id)
            || $user->hasProductionPermission('production.order.create', (int) $log->tenant_id)
            || $user->hasProductionPermission('production.order.update', (int) $log->tenant_id)
            || $user->hasProductionPermission('production.intelligence.view', (int) $log->tenant_id);
    }

    public function create(User $user): bool
    {
        return $user->hasProductionPermission('production.mes.execute')
            || $user->hasProductionPermission('production.order.create')
            || $user->hasProductionPermission('production.order.update');
    }

    public function delete(User $user, PlantProductionLog $log): bool
    {
        return $user->hasProductionPermission('production.mes.execute', (int) $log->tenant_id)
            || $user->hasProductionPermission('production.order.create', (int) $log->tenant_id)
            || $user->hasProductionPermission('production.order.update', (int) $log->tenant_id);
    }
}
