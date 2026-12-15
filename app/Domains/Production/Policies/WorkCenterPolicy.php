<?php

namespace App\Domains\Production\Policies;

use App\Domains\Production\Models\WorkCenter;
use App\Models\User;

class WorkCenterPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasProductionPermission('production.work_center.manage');
    }

    public function view(User $user, WorkCenter $workCenter): bool
    {
        return (int) $workCenter->tenant_id === (int) $user->tenant_id
            && $user->hasProductionPermission('production.work_center.manage', (int) $workCenter->tenant_id);
    }

    public function create(User $user): bool
    {
        return $user->hasProductionPermission('production.work_center.manage');
    }

    public function update(User $user, WorkCenter $workCenter): bool
    {
        return $user->hasProductionPermission('production.work_center.manage', $workCenter->tenant_id);
    }

    public function delete(User $user, WorkCenter $workCenter): bool
    {
        if (!$user->hasProductionPermission('production.work_center.manage', $workCenter->tenant_id)) {
            return false;
        }

        return !$workCenter->operations()->exists();
    }
}
