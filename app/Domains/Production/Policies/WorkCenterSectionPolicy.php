<?php

namespace App\Domains\Production\Policies;

use App\Domains\Production\Models\WorkCenterSection;
use App\Models\User;

class WorkCenterSectionPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasProductionPermission('production.work_center.manage');
    }

    public function view(User $user, WorkCenterSection $section): bool
    {
        return (int) $section->tenant_id === (int) $user->tenant_id
            && $user->hasProductionPermission('production.work_center.manage', (int) $section->tenant_id);
    }

    public function create(User $user): bool
    {
        return $user->hasProductionPermission('production.work_center.manage');
    }

    public function update(User $user, WorkCenterSection $section): bool
    {
        return $user->hasProductionPermission('production.work_center.manage', $section->tenant_id);
    }

    public function delete(User $user, WorkCenterSection $section): bool
    {
        return $user->hasProductionPermission('production.work_center.manage', $section->tenant_id);
    }
}
