<?php

namespace App\Domains\Production\Services;

use App\Domains\Production\Models\ProductionOrderOperation;
use App\Domains\Production\Models\ProductionOrderOperationQualityPlan;
use App\Domains\Production\Models\ProductionQualityInspection;
use App\Domains\Production\Models\ProductionQualityInspectionPlan;
use App\Domains\Production\Models\ProductionQualityPlan;
use App\Domains\Production\Models\RoutingOperationQualityPlan;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Order-level Quality Plan snapshot (docs/production_quality_rules.md QR-14 / QR-17):
 *  - routing copy: when an order operation is built from a routing operation whose QC gate is on, its linked plans are
 *    copied to production_order_operation_quality_plans (source "routing").
 *    QM-13 (2026-11-26): if a linked plan version is no longer approved (newer version / historical), creating the
 *    order is BLOCKED for now — the production-wide lifecycle rule (use old version vs block) is decided later.
 *    Orders that already exist (copied on first QC use) keep the linked version as it is.
 *  - looped semi: the LAST maker operation of a sub-assembly set made inside the order gets the semi's approved
 *    product plan (source "sub_assembly") and its QC gate switched on — for this order only, never in the routing.
 */
class OrderOperationQualityService
{
    /**
     * Copy the routing operation's plans onto an order operation.
     * $blockOutdated = true while building a NEW order: an outdated linked plan stops the order with a clear message.
     */
    public function copyRoutingPlans(ProductionOrderOperation $op, bool $blockOutdated = true): void
    {
        if (!$op->routing_operation_id) {
            return;
        }
        // the gate is read the same way as everywhere else (order operation flag OR its routing operation flag)
        if (!$op->quality_required && !($op->routingOperation?->quality_required ?? false)) {
            return;
        }

        $links = RoutingOperationQualityPlan::where('routing_operation_id', $op->routing_operation_id)
            ->with(['plan', 'routingOperation.routing'])
            ->orderBy('sort_order')
            ->get();

        foreach ($links as $i => $link) {
            $plan = $link->plan;
            if (!$plan) {
                continue;
            }
            if ($blockOutdated && (!$plan->isApproved() || $plan->trashed())) {
                $this->throwOutdated($link, $plan);
            }
            ProductionOrderOperationQualityPlan::firstOrCreate(
                ['production_order_operation_id' => $op->id, 'quality_plan_id' => $plan->id],
                [
                    'tenant_id'    => $op->tenant_id,
                    'is_mandatory' => (bool) $link->is_mandatory,
                    'source'       => ProductionOrderOperationQualityPlan::SOURCE_ROUTING,
                    'sort_order'   => $i + 1,
                ]
            );
        }
    }

    /**
     * QR-17 / A4: the final maker operation of a sub-assembly set gets every approved product plan of the semi it makes
     * (mandatory) and its QC gate on. Returns true when QC was added.
     */
    public function applySubAssemblyQc(ProductionOrderOperation $finalMaker): bool
    {
        $productId = $finalMaker->source_product_id;
        if (!$productId) {
            return false;
        }

        $plans = $this->approvedProductPlans($finalMaker->tenant_id, (int) $productId);
        if ($plans->isEmpty()) {
            return false;
        }

        $offset = (int) ProductionOrderOperationQualityPlan::where('production_order_operation_id', $finalMaker->id)->max('sort_order');
        foreach ($plans->values() as $i => $plan) {
            ProductionOrderOperationQualityPlan::firstOrCreate(
                ['production_order_operation_id' => $finalMaker->id, 'quality_plan_id' => $plan->id],
                [
                    'tenant_id'    => $finalMaker->tenant_id,
                    'is_mandatory' => true,
                    'source'       => ProductionOrderOperationQualityPlan::SOURCE_SUB_ASSEMBLY,
                    'sort_order'   => $offset + $i + 1,
                ]
            );
        }

        if (!$finalMaker->quality_required) {
            $finalMaker->quality_required = true;
            $finalMaker->save();
        }

        return true;
    }

    /** True when the operation's QC exists only because it makes a looped semi (QR-05 warning text). */
    public function isSubAssemblyQc(ProductionOrderOperation $op): bool
    {
        return ProductionOrderOperationQualityPlan::where('production_order_operation_id', $op->id)
            ->where('source', ProductionOrderOperationQualityPlan::SOURCE_SUB_ASSEMBLY)
            ->exists();
    }

    /**
     * The plans an order operation must run (snapshot), with their plan + parameters loaded.
     *
     * @return Collection<int, ProductionOrderOperationQualityPlan>
     */
    public function plansFor(ProductionOrderOperation $op): Collection
    {
        return ProductionOrderOperationQualityPlan::where('production_order_operation_id', $op->id)
            ->with('plan.parameters')
            ->orderBy('sort_order')
            ->get()
            ->filter(fn ($link) => $link->plan !== null)
            ->values();
    }

    /**
     * The checklist an operation's QC must cover: its snapshot rows; orders built before the snapshot existed get their
     * routing operation's plans copied on first use.
     *
     * @return Collection<int, ProductionOrderOperationQualityPlan>
     */
    public function checklistFor(ProductionOrderOperation $op): Collection
    {
        $links = $this->plansFor($op);
        if ($links->isEmpty()) {
            $this->copyRoutingPlans($op, false); // existing order: keep the linked version as it is (QM-13)
            $links = $this->plansFor($op);
        }

        return $links;
    }

    /**
     * Checklist for a specific inspection record: uses the inspection's own planLinks when present (allowing
     * per-inspection upgrade from a historical snapshot v1 to the latest approved vN), falling back to the snapshot.
     *
     * @return Collection<int, object>
     */
    public function checklistForInspection(ProductionOrderOperation $op, ?ProductionQualityInspection $inspection): Collection
    {
        $snapshot = $this->checklistFor($op);
        if (!$inspection) {
            return $snapshot;
        }

        $inspLinks = ProductionQualityInspectionPlan::where('quality_inspection_id', $inspection->id)
            ->with('plan.parameters')
            ->orderBy('id')
            ->get()
            ->filter(fn ($l) => $l->plan !== null)
            ->values();

        if ($inspLinks->isEmpty()) {
            return $snapshot;
        }

        $sourceByRoot = $snapshot->mapWithKeys(fn ($s) => [($s->plan->root_plan_id ?: $s->plan->id) => $s->source]);

        return $inspLinks->map(function (ProductionQualityInspectionPlan $link) use ($sourceByRoot) {
            $rootId = $link->plan->root_plan_id ?: $link->plan->id;
            $link->source = $sourceByRoot[$rootId] ?? ProductionOrderOperationQualityPlan::SOURCE_ROUTING;

            return $link;
        });
    }

    /**
     * For an open (draft) inspection, find snapshot plans that are now historical and have a currently approved newer
     * version (skipping intermediate historical versions).
     *
     * @return array<int, array{snapshot_plan: ProductionQualityPlan, latest_plan: ProductionQualityPlan, current_plan: ?ProductionQualityPlan, is_upgraded: bool}>
     */
    public function historicalUpgradeOptions(ProductionQualityInspection $inspection, ProductionOrderOperation $op): array
    {
        if ($inspection->status !== 'draft') {
            return [];
        }

        $snapshot = $this->checklistFor($op);
        $inspLinks = ProductionQualityInspectionPlan::where('quality_inspection_id', $inspection->id)
            ->with('plan')
            ->get();

        $options = [];
        foreach ($snapshot as $snapLink) {
            $snapPlan = $snapLink->plan;
            if (!$snapPlan || $snapPlan->isApproved()) {
                continue;
            }
            $latest = $snapPlan->latestApprovedVersion();
            if (!$latest || $latest->id === $snapPlan->id) {
                continue;
            }

            $rootId = $snapPlan->root_plan_id ?: $snapPlan->id;
            $currentLink = $inspLinks->first(fn ($l) => $l->plan && ($l->plan->root_plan_id ?: $l->plan->id) === $rootId);
            $currentPlan = $currentLink?->plan;

            $options[] = [
                'snapshot_plan' => $snapPlan,
                'latest_plan'   => $latest,
                'current_plan'  => $currentPlan,
                'is_upgraded'   => $currentPlan !== null && $currentPlan->id === $latest->id,
            ];
        }

        return $options;
    }

    /**
     * Switch a draft inspection's plan link between the original snapshot plan and its latest approved version.
     * The operation snapshot itself is never overwritten.
     */
    public function switchInspectionPlan(ProductionQualityInspection $inspection, ProductionOrderOperation $op, int $targetPlanId): ProductionQualityPlan
    {
        if ($inspection->status !== 'draft' || (int) $inspection->production_order_operation_id !== (int) $op->id) {
            throw new \InvalidArgumentException('Only open draft inspections for this operation can switch plan versions.');
        }

        $snapshot = $this->checklistFor($op);
        $matchedSnap = null;
        $targetPlan = null;

        foreach ($snapshot as $snapLink) {
            $snapPlan = $snapLink->plan;
            if (!$snapPlan) {
                continue;
            }
            if ($snapPlan->id === $targetPlanId) {
                $matchedSnap = $snapPlan;
                $targetPlan = $snapPlan;
                break;
            }
            $latest = !$snapPlan->isApproved() ? $snapPlan->latestApprovedVersion() : null;
            if ($latest && $latest->id === $targetPlanId) {
                $matchedSnap = $snapPlan;
                $targetPlan = $latest;
                break;
            }
        }

        if (!$matchedSnap || !$targetPlan) {
            throw new \InvalidArgumentException('The selected quality plan version is not available for this operation.');
        }

        $rootId = $matchedSnap->root_plan_id ?: $matchedSnap->id;

        DB::transaction(function () use ($inspection, $rootId, $targetPlan, $snapshot) {
            $inspLinks = ProductionQualityInspectionPlan::where('quality_inspection_id', $inspection->id)
                ->with('plan')
                ->get();

            if ($inspLinks->isEmpty()) {
                foreach ($snapshot as $snapLink) {
                    $pId = (($snapLink->plan->root_plan_id ?: $snapLink->plan->id) === $rootId) ? $targetPlan->id : $snapLink->quality_plan_id;
                    ProductionQualityInspectionPlan::create([
                        'tenant_id'             => $inspection->tenant_id,
                        'quality_inspection_id' => $inspection->id,
                        'quality_plan_id'       => $pId,
                        'is_mandatory'          => (bool) $snapLink->is_mandatory,
                    ]);
                }
            } else {
                foreach ($inspLinks as $link) {
                    if ($link->plan && ($link->plan->root_plan_id ?: $link->plan->id) === $rootId) {
                        $link->update(['quality_plan_id' => $targetPlan->id]);
                    }
                }
            }

            $firstPlanId = ProductionQualityInspectionPlan::where('quality_inspection_id', $inspection->id)
                ->orderBy('id')
                ->value('quality_plan_id');
            if ($firstPlanId) {
                $inspection->update(['quality_plan_id' => $firstPlanId]);
            }
        });

        return $targetPlan;
    }

    /**
     * Detect inspections on an operation (or entire order) where a newer plan version was used instead of the
     * operation's original snapshot, for persistent audit banners.
     *
     * @return array<int, array{inspection_id: int, inspection_number: string, batch_id: ?int, operation_number: ?string, operation_name: ?string, original_plan: ProductionQualityPlan, used_plan: ProductionQualityPlan}>
     */
    public function planUpgradesForOperation(ProductionOrderOperation $op): array
    {
        $snapshot = $this->plansFor($op);
        if ($snapshot->isEmpty()) {
            return [];
        }

        $snapByRoot = $snapshot->mapWithKeys(fn ($s) => [($s->plan->root_plan_id ?: $s->plan->id) => $s->plan]);
        $inspections = ProductionQualityInspection::where('tenant_id', $op->tenant_id)
            ->where('production_order_operation_id', $op->id)
            ->with('planLinks.plan')
            ->orderBy('id')
            ->get();

        $upgrades = [];
        foreach ($inspections as $insp) {
            $usedPlans = $insp->planLinks->isNotEmpty()
                ? $insp->planLinks->pluck('plan')->filter()
                : collect([$insp->plan])->filter();

            foreach ($usedPlans as $used) {
                $rootId = $used->root_plan_id ?: $used->id;
                $orig = $snapByRoot[$rootId] ?? null;
                if ($orig && $orig->id !== $used->id) {
                    $upgrades[] = [
                        'inspection_id'     => $insp->id,
                        'inspection_number' => $insp->inspection_number ?: ('#' . $insp->id),
                        'batch_id'          => $insp->batch_id,
                        'status'            => $insp->status,
                        'operation_number'  => $op->operation_number,
                        'operation_name'    => $op->name,
                        'original_plan'     => $orig,
                        'used_plan'         => $used,
                    ];
                }
            }
        }

        return $upgrades;
    }

    /**
     * @return array<int, array{inspection_id: int, inspection_number: string, batch_id: ?int, operation_number: ?string, operation_name: ?string, original_plan: ProductionQualityPlan, used_plan: ProductionQualityPlan}>
     */
    public function planUpgradesForOrder(int $orderId, int $tenantId): array
    {
        $ops = ProductionOrderOperation::where('tenant_id', $tenantId)
            ->where('production_order_id', $orderId)
            ->orderBy('sequence')
            ->get();

        $all = [];
        foreach ($ops as $op) {
            foreach ($this->planUpgradesForOperation($op) as $item) {
                $all[] = $item;
            }
        }

        return $all;
    }

    /** A4: every approved product-scope plan of a product. */
    public function approvedProductPlans(int $tenantId, int $productId): Collection
    {
        return ProductionQualityPlan::where('tenant_id', $tenantId)
            ->approved()
            ->where('type', ProductionQualityPlan::SCOPE_PRODUCT)
            ->where('product_id', $productId)
            ->with('parameters')
            ->orderBy('name')
            ->get();
    }

    /** The approved version of a plan's family (the plan itself when it is approved). */
    /** QM-13: a new order can't be built while the routing points at a QC plan version that is no longer approved. */
    private function throwOutdated(RoutingOperationQualityPlan $link, ProductionQualityPlan $plan): never
    {
        $op = $link->routingOperation;
        $routing = $op?->routing;
        $where = trim(($routing ? 'Routing ' . ($routing->routing_number ?: $routing->name) : 'The routing')
            . ($op ? ' · Op ' . ($op->operation_number ?: $op->sequence) . ' ' . $op->name : ''));

        $current = $plan->latestApprovedVersion();
        $state = $current && $current->id !== $plan->id
            ? "is outdated — version {$current->version} is the approved one"
            : 'is ' . strtolower($plan->statusLabel()) . ' and has no approved version';

        throw new \InvalidArgumentException(
            "{$where} uses QC plan {$plan->name} v{$plan->version}, which {$state}. Update the routing's QC plans before creating this order."
        );
    }
}
