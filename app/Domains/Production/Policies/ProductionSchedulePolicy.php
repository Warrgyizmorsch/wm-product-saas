<?php

namespace App\Domains\Production\Policies;

use App\Domains\Production\Models\ProductionSchedule;
use App\Models\User;

class ProductionSchedulePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasProductionPermission('production.schedule.manage');
    }

    public function view(User $user, ProductionSchedule $schedule): bool
    {
        return (int) $schedule->tenant_id === (int) $user->tenant_id
            && $user->hasProductionPermission('production.schedule.manage', (int) $schedule->tenant_id);
    }

    public function create(User $user): bool
    {
        return $user->hasProductionPermission('production.schedule.manage');
    }

    public function delete(User $user, ProductionSchedule $schedule): bool
    {
        return $user->hasProductionPermission('production.schedule.manage', $schedule->tenant_id);
    }

    public function release(User $user, ProductionSchedule $schedule): bool
    {
        return $user->hasProductionPermission('production.schedule.manage', $schedule->tenant_id);
    }

    public function cancel(User $user, ProductionSchedule $schedule): bool
    {
        return $user->hasProductionPermission('production.schedule.manage', $schedule->tenant_id);
    }
}
