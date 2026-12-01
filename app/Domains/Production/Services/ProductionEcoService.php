<?php

namespace App\Domains\Production\Services;

use App\Domains\Production\Models\ProductionBom;
use App\Domains\Production\Models\ProductionEco;
use App\Domains\Production\Models\ProductionEcoApproval;
use App\Domains\Production\Models\Routing;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Simplified Engineering Change Order (ECO) workflow:
 * 1. Issue lightweight Rework / New Version Orders targeting an existing BOM and/or Routing with a target date,
 *    and send an in-app notification so engineers create the new version inside the BOM/Routing modules.
 * 2. Surface BOMs and Routings submitted for approval (`pending_approval`) on the ECO hub and delegate
 *    Approve / Reject actions directly to ProductionBomService and RoutingService.
 */
class ProductionEcoService
{
    public function __construct(
        private readonly ProductionEcoNumberService $numberService,
        private readonly ProductionNotificationService $notificationService,
        private readonly ProductionBomService $bomService,
        private readonly RoutingService $routingService
    ) {
    }

    /**
     * Create and issue an ECO Rework / New Version Order (sends notification immediately when issued as Open).
     */
    public function createEco(array $data, ?int $userId = null): ProductionEco
    {
        $tenantId = $this->resolveTenantId($data);
        $actorId = $userId ?? auth()->id();
        $changeType = (string) ($data['change_type'] ?? ProductionEco::CHANGE_TYPE_BOM);
        $status = (string) ($data['status'] ?? ProductionEco::STATUS_OPEN);

        $targets = $this->resolveTargets($tenantId, $changeType, $data);
        $ecoNumber = $this->numberService->generateNextNumber($tenantId);

        $eco = DB::transaction(function () use ($data, $ecoNumber, $tenantId, $changeType, $status, $targets, $actorId): ProductionEco {
            /** @var ProductionBom|null $currentBom */
            $currentBom = $targets['bom'];
            /** @var Routing|null $currentRouting */
            $currentRouting = $targets['routing'];

            $bomRev = $currentBom ? (int) $currentBom->revision : 0;
            $routingRev = $currentRouting ? (int) $currentRouting->revision : 0;

            $eco = ProductionEco::create([
                'tenant_id' => $tenantId,
                'eco_number' => $ecoNumber,
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
                'reason' => $data['reason'] ?? null,
                'change_type' => $changeType,
                'product_id' => $targets['product_id'],
                'current_bom_id' => $currentBom?->id,
                'proposed_bom_id' => null,
                'current_bom_revision' => $bomRev,
                'proposed_bom_revision' => $targets['includes_bom'] ? $bomRev + 1 : $bomRev,
                'current_routing_id' => $currentRouting?->id,
                'proposed_routing_id' => null,
                'current_routing_revision' => $routingRev,
                'proposed_routing_revision' => $targets['includes_routing'] ? $routingRev + 1 : $routingRev,
                'effective_date' => $data['effective_date'] ?? Carbon::today()->toDateString(),
                'status' => $status,
                'created_by' => $actorId,
            ]);

            $this->recordHistory(
                $eco,
                $actorId,
                $status === ProductionEco::STATUS_OPEN ? 'Issued' : 'Created',
                $status === ProductionEco::STATUS_OPEN
                    ? 'ECO rework order issued and notification sent to engineering.'
                    : 'Initial ECO draft created.'
            );

            return $eco;
        });

        if ($eco->status === ProductionEco::STATUS_OPEN) {
            $this->notificationService->notifyEcoReworkOrder($eco, force: true);
        }

        return $eco;
    }

    /**
     * Update an editable ECO Rework Order and optionally re-notify engineering.
     */
    public function updateEco(ProductionEco|int $ecoOrId, array $data, ?int $userId = null): ProductionEco
    {
        $eco = $this->findEco($ecoOrId);

        if (!$eco->isEditable()) {
            throw new InvalidArgumentException('Only open or draft ECO orders can be edited.');
        }

        $actorId = $userId ?? auth()->id();
        $changeType = (string) ($data['change_type'] ?? $eco->change_type);
        $targets = $this->resolveTargets((int) $eco->tenant_id, $changeType, $data);

        $updated = DB::transaction(function () use ($eco, $data, $changeType, $targets, $actorId): ProductionEco {
            /** @var ProductionBom|null $currentBom */
            $currentBom = $targets['bom'];
            /** @var Routing|null $currentRouting */
            $currentRouting = $targets['routing'];

            $bomRev = $currentBom ? (int) $currentBom->revision : 0;
            $routingRev = $currentRouting ? (int) $currentRouting->revision : 0;

            $eco->update([
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
                'reason' => $data['reason'] ?? null,
                'change_type' => $changeType,
                'product_id' => $targets['product_id'],
                'current_bom_id' => $currentBom?->id,
                'proposed_bom_id' => null,
                'current_bom_revision' => $bomRev,
                'proposed_bom_revision' => $targets['includes_bom'] ? $bomRev + 1 : $bomRev,
                'current_routing_id' => $currentRouting?->id,
                'proposed_routing_id' => null,
                'current_routing_revision' => $routingRev,
                'proposed_routing_revision' => $targets['includes_routing'] ? $routingRev + 1 : $routingRev,
                'effective_date' => $data['effective_date'] ?? $eco->effective_date?->toDateString(),
            ]);

            $this->recordHistory($eco, $actorId, 'Updated', 'ECO rework order updated.');

            return $eco->fresh();
        });

        if ($updated->status === ProductionEco::STATUS_OPEN) {
            $this->notificationService->notifyEcoReworkOrder($updated, force: true);
        }

        return $updated;
    }

    /**
     * Mark an ECO Rework Order as completed (legacy close routes also delegate here).
     */
    public function complete(ProductionEco|int $ecoOrId, ?string $comments = null, ?int $userId = null): ProductionEco
    {
        $eco = $this->findEco($ecoOrId);

        if (!$eco->canBeCompleted()) {
            throw new InvalidArgumentException('Only open ECO orders can be marked as completed.');
        }

        $actorId = $userId ?? auth()->id();

        DB::transaction(function () use ($eco, $actorId, $comments): void {
            $eco->update([
                'status' => ProductionEco::STATUS_COMPLETED,
                'closed_at' => now(),
            ]);

            $this->recordHistory(
                $eco,
                $actorId,
                'Completed',
                $comments ?: 'ECO rework order marked as completed.'
            );
        });

        return $eco->fresh();
    }

    public function close(ProductionEco|int $ecoOrId, ?int $userId = null): ProductionEco
    {
        return $this->complete($ecoOrId, 'ECO order closed.', $userId);
    }

    /**
     * Cancel an active ECO Rework Order.
     */
    public function cancel(ProductionEco|int $ecoOrId, ?string $reason = null, ?int $userId = null): ProductionEco
    {
        $eco = $this->findEco($ecoOrId);

        if (!$eco->canBeCancelled()) {
            throw new InvalidArgumentException('Completed or already cancelled ECO orders cannot be cancelled.');
        }

        $actorId = $userId ?? auth()->id();

        DB::transaction(function () use ($eco, $actorId, $reason): void {
            $eco->update(['status' => ProductionEco::STATUS_CANCELLED]);
            $this->recordHistory($eco, $actorId, 'Cancelled', $reason ?: 'ECO rework order cancelled.');
        });

        return $eco->fresh();
    }

    /**
     * Re-send an in-app notification reminder for an open ECO Rework Order.
     */
    public function resendNotification(ProductionEco|int $ecoOrId, ?int $userId = null): ProductionEco
    {
        $eco = $this->findEco($ecoOrId);

        if (!$eco->canBeCancelled()) {
            throw new InvalidArgumentException('Cannot send reminders for completed or cancelled ECO orders.');
        }

        $this->notificationService->notifyEcoReworkOrder($eco, force: true);
        $this->recordHistory($eco, $userId ?? auth()->id(), 'Notified', 'Rework notification reminder sent.');

        return $eco;
    }

    /**
     * Fetch live BOMs and Routings currently awaiting approval for this tenant.
     *
     * @return array{boms: \Illuminate\Database\Eloquent\Collection, routings: \Illuminate\Database\Eloquent\Collection}
     */
    public function getPendingApprovals(int $tenantId): array
    {
        $boms = ProductionBom::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('status', ProductionBom::STATUS_PENDING_APPROVAL)
            ->with([
                'product',
                'routing',
                'creator',
                'approvals' => fn ($q) => $q->latest('id')->with('user'),
            ])
            ->orderByDesc('updated_at')
            ->get();

        $routings = Routing::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('status', Routing::STATUS_PENDING_APPROVAL)
            ->with([
                'creator',
                'operations',
                'boms.product',
                'approvals' => fn ($q) => $q->latest('id')->with('user'),
            ])
            ->orderByDesc('updated_at')
            ->get();

        return compact('boms', 'routings');
    }

    /**
     * Fetch newer BOM/Routing versions related to a rework order's targets so reviewers can see progress.
     *
     * @return array{boms: \Illuminate\Support\Collection, routings: \Illuminate\Support\Collection}
     */
    public function getRelatedVersions(ProductionEco $eco): array
    {
        $relatedBoms = collect();
        if ($eco->currentBom) {
            $relatedBoms = ProductionBom::withoutGlobalScopes()
                ->where('tenant_id', $eco->tenant_id)
                ->where('product_id', $eco->currentBom->product_id)
                ->where('id', '!=', $eco->current_bom_id)
                ->where('revision', '>=', $eco->current_bom_revision)
                ->with('product')
                ->orderByDesc('id')
                ->limit(10)
                ->get();
        }

        $relatedRoutings = collect();
        if ($eco->currentRouting) {
            $relatedRoutings = Routing::withoutGlobalScopes()
                ->where('tenant_id', $eco->tenant_id)
                ->where('name', $eco->currentRouting->name)
                ->where('id', '!=', $eco->current_routing_id)
                ->orderByDesc('id')
                ->limit(10)
                ->get();
        }

        return [
            'boms' => $relatedBoms,
            'routings' => $relatedRoutings,
        ];
    }

    public function approveBom(int $bomId, int $userId): ProductionBom
    {
        return $this->bomService->approve($bomId, $userId);
    }

    public function rejectBom(int $bomId, int $userId, ?string $comments = null): ProductionBom
    {
        return $this->bomService->reject($bomId, $userId, $comments);
    }

    public function approveRouting(int $routingId, int $userId): Routing
    {
        return $this->routingService->approve($routingId, $userId);
    }

    public function rejectRouting(int $routingId, int $userId, ?string $comments = null): Routing
    {
        return $this->routingService->reject($routingId, $userId, $comments);
    }

    private function findEco(ProductionEco|int $ecoOrId): ProductionEco
    {
        if ($ecoOrId instanceof ProductionEco) {
            return $ecoOrId;
        }

        $tenantId = current_tenant_id();
        $query = ProductionEco::query();
        if ($tenantId !== null) {
            $query->where('tenant_id', $tenantId);
        }

        return $query->findOrFail($ecoOrId);
    }

    private function resolveTenantId(array $data): int
    {
        $tenantId = $data['tenant_id'] ?? current_tenant_id();
        if ($tenantId === null) {
            throw new InvalidArgumentException('Tenant context is required to create an ECO.');
        }

        return (int) $tenantId;
    }

    /**
     * Resolve tenant-scoped BOM and Routing targets cleanly without querying dropped routings.product_id.
     *
     * @return array{
     *     bom: ProductionBom|null,
     *     routing: Routing|null,
     *     product_id: int|null,
     *     includes_bom: bool,
     *     includes_routing: bool
     * }
     */
    private function resolveTargets(int $tenantId, string $changeType, array $data): array
    {
        $includesBom = in_array($changeType, [
            ProductionEco::CHANGE_TYPE_BOM,
            ProductionEco::CHANGE_TYPE_BOM_AND_ROUTING,
        ], true);

        $includesRouting = in_array($changeType, [
            ProductionEco::CHANGE_TYPE_ROUTING,
            ProductionEco::CHANGE_TYPE_BOM_AND_ROUTING,
        ], true);

        $currentBom = null;
        if ($includesBom) {
            if (!empty($data['current_bom_id'])) {
                $currentBom = ProductionBom::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->find($data['current_bom_id']);
                if (!$currentBom) {
                    throw new InvalidArgumentException('Selected BOM was not found for this tenant.');
                }
            } elseif (!empty($data['product_id'])) {
                $currentBom = ProductionBom::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('product_id', $data['product_id'])
                    ->whereIn('status', [ProductionBom::STATUS_APPROVED, ProductionBom::STATUS_SCHEDULED, ProductionBom::STATUS_DRAFT])
                    ->orderByRaw("CASE WHEN status = 'approved' THEN 1 WHEN status = 'scheduled' THEN 2 ELSE 3 END")
                    ->orderByDesc('revision')
                    ->first();
            }
        }

        $currentRouting = null;
        if ($includesRouting) {
            if (!empty($data['current_routing_id'])) {
                $currentRouting = Routing::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->find($data['current_routing_id']);
                if (!$currentRouting) {
                    throw new InvalidArgumentException('Selected Routing was not found for this tenant.');
                }
            } elseif ($currentBom && $currentBom->routing_id) {
                $currentRouting = Routing::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->find($currentBom->routing_id);
            }
        }

        // Derive product_id automatically from selected BOM when present; null is valid for routing-only orders.
        $derivedProductId = $currentBom?->product_id ?? (!empty($data['product_id']) ? (int) $data['product_id'] : null);

        return [
            'bom' => $currentBom,
            'routing' => $currentRouting,
            'product_id' => $derivedProductId,
            'includes_bom' => $includesBom,
            'includes_routing' => $includesRouting,
        ];
    }

    private function recordHistory(ProductionEco $eco, ?int $userId, string $action, string $comments): void
    {
        ProductionEcoApproval::create([
            'tenant_id' => $eco->tenant_id,
            'eco_id' => $eco->id,
            'user_id' => $userId,
            'action' => $action,
            'comments' => $comments,
        ]);
    }
}
