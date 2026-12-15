<?php

namespace App\Domains\Production\Policies;

use App\Domains\Production\Models\ProductionOrder;
use App\Models\User;

class ProductionOrderPolicy
{
    private const VIEW_PERMISSIONS = [
        'production.order.view',
        'production.order.create',
        'production.order.update',
        'production.order.cancel',
        'production.mes.execute',
    ];

    public function viewAny(User $user): bool
    {
        return $user->hasAnyProductionPermission(self::VIEW_PERMISSIONS);
    }

    public function view(User $user, ProductionOrder $order): bool
    {
        return (int) $order->tenant_id === (int) $user->tenant_id
            && $user->hasAnyProductionPermission(self::VIEW_PERMISSIONS, (int) $order->tenant_id);
    }

    public function create(User $user): bool
    {
        return $user->hasProductionPermission('production.order.create');
    }

    public function update(User $user, ProductionOrder $order): bool
    {
        return !$order->isFrozen()
            && $user->hasProductionPermission('production.order.update', $order->tenant_id);
    }

    public function delete(User $user, ProductionOrder $order): bool
    {
        return $order->isDraft()
            && $user->hasProductionPermission('production.order.update', $order->tenant_id);
    }

    public function release(User $user, ProductionOrder $order): bool
    {
        // a draft or a locked draft (UR-12) can be released
        return $order->isPreRelease()
            && $user->hasProductionPermission('production.order.update', $order->tenant_id);
    }

    public function issue(User $user, ProductionOrder $order): bool
    {
        return ($order->isPreRelease() || $order->isReleased() || $order->isInProgress())
            && $user->hasProductionPermission('production.order.update', $order->tenant_id);
    }

    /**
     * UR-10: change how a sub-assembly is made ("produce all at one level"). Allowed on a locked order too (it only moves operations
     * around, the material totals stay); whether it is still possible (not scheduled, no work started) is checked by SubAssemblySetService.
     */
    public function restructure(User $user, ProductionOrder $order): bool
    {
        return !$order->isCompleted()
            && !$order->isClosed()
            && !$order->isCancelled()
            && $user->hasProductionPermission('production.order.update', $order->tenant_id);
    }

    /** SF-6: raise subcontract PR / PO on any non-terminal order (including locked, released, in-progress). */
    public function procureSubcontract(User $user, ProductionOrder $order): bool
    {
        return !$order->isCompleted()
            && !$order->isClosed()
            && !$order->isCancelled()
            && $user->hasProductionPermission('production.order.update', $order->tenant_id);
    }

    public function return(User $user, ProductionOrder $order): bool
    {
        return ($order->isReleased() || $order->isInProgress())
            && $user->hasProductionPermission('production.order.update', $order->tenant_id);
    }

    public function logProgress(User $user, ProductionOrder $order): bool
    {
        return ($order->isReleased() || $order->isInProgress())
            && $user->hasProductionPermission('production.order.update', $order->tenant_id);
    }

    public function receiveFg(User $user, ProductionOrder $order): bool
    {
        // PX-19: the order auto-completes with its last operation — finished goods can still be received afterwards
        return ($order->isInProgress() || $order->isReleased() || ($order->isCompleted() && $order->pendingFgQuantity() > 0))
            && $user->hasProductionPermission('production.order.update', $order->tenant_id);
    }

    public function complete(User $user, ProductionOrder $order): bool
    {
        return $order->isInProgress()
            && $user->hasProductionPermission('production.order.update', $order->tenant_id);
    }

    public function close(User $user, ProductionOrder $order): bool
    {
        return $order->isCompleted()
            && $user->hasProductionPermission('production.order.update', $order->tenant_id);
    }

    public function cancel(User $user, ProductionOrder $order): bool
    {
        return !$order->isClosed()
            && !$order->isCompleted()
            && !$order->isCancelled()
            && $user->hasProductionPermission('production.order.cancel', $order->tenant_id);
    }
}
