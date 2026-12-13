<?php

namespace App\Services\Approval;

use App\Domains\Inventory\Models\StockAdjustment;
use App\Domains\Inventory\Models\StockTransfer;
use App\Domains\Production\Models\ProductionBom;
use App\Domains\Production\Models\ProductionEco;
use App\Domains\Production\Models\ProductionPlan;
use App\Domains\Production\Models\ProductionScrapDisposal;
use App\Domains\Production\Models\Routing;
use App\Domains\Purchase\Models\PurchaseOrder;
use App\Domains\Purchase\Models\PurchaseRequisition;
use App\Domains\Sales\Models\SalesOrder;
use App\Domains\Sales\Models\SalesReturn;
use App\Models\User;
use App\Services\Access\AccessService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Route;

class ApprovalCenterService
{
    private const MAX_HEADER_ITEMS = 5;

    public function __construct(
        private readonly AccessService $accessService,
    ) {
    }

    /**
     * Get pending approvals currently actionable by the authenticated user across active modules.
     *
     * @return array{
     *     count: int,
     *     items: list<array{
     *         module: string,
     *         type: string,
     *         title: string,
     *         subtitle: string,
     *         url: string,
     *         icon: string,
     *         time: string|null,
     *         created_at: string|null
     *     }>
     * }
     */
    public function getPendingApprovals(?User $user): array
    {
        if ($user === null || empty($user->tenant_id)) {
            return [
                'count' => 0,
                'items' => [],
            ];
        }

        $isProdEnabled = $this->isProductionModuleEnabled();
        $isSalesEnabled = $this->isSalesModuleEnabled();
        $isPurchaseEnabled = $this->isPurchaseModuleEnabled();
        $isInventoryEnabled = $this->isInventoryModuleEnabled();

        if (! $isProdEnabled && ! $isSalesEnabled && ! $isPurchaseEnabled && ! $isInventoryEnabled) {
            return [
                'count' => 0,
                'items' => [],
            ];
        }

        $totalActionableCount = 0;
        $candidateItems = [];

        // ==========================================
        // 1. Production Module Approvals
        // ==========================================
        if ($isProdEnabled) {
            $canApproveBom = $this->hasPermission($user, 'production.bom.approve');
            $canApproveRouting = $this->hasPermission($user, 'production.routing.approve');
            $canApprovePlan = $this->hasPermission($user, 'production.planning.approve') || $user->role === 'admin';
            $canApproveScrap = $this->hasPermission($user, 'production.quality.approve');
            $canApproveEco = $canApproveBom || $canApproveRouting || $user->role === 'admin';

            // BOM Approvals
            if ($canApproveBom) {
                $bomCount = ProductionBom::query()->where('status', 'pending_approval')->count();
                $totalActionableCount += $bomCount;

                if ($bomCount > 0) {
                    $boms = ProductionBom::query()
                        ->where('status', 'pending_approval')
                        ->with(['product'])
                        ->orderBy('created_at', 'asc')
                        ->take(self::MAX_HEADER_ITEMS)
                        ->get();

                    foreach ($boms as $bom) {
                        $subtitle = $bom->bom_name ?: ($bom->product?->name ? "Product: {$bom->product->name}" : 'Approval required');
                        $candidateItems[] = [
                            'module' => 'Production',
                            'type' => 'BOM',
                            'title' => (string) $bom->bom_number,
                            'subtitle' => $subtitle,
                            'url' => Route::has('production.boms.show') ? route('production.boms.show', $bom->id) : url("/production/boms/{$bom->id}"),
                            'icon' => 'feather-layers',
                            'time' => $bom->created_at?->diffForHumans(),
                            'created_at' => $bom->created_at?->toIso8601String(),
                        ];
                    }
                }
            }

            // Routing Approvals
            if ($canApproveRouting) {
                $routingCount = Routing::query()->where('status', Routing::STATUS_PENDING_APPROVAL)->count();
                $totalActionableCount += $routingCount;

                if ($routingCount > 0) {
                    $routings = Routing::query()
                        ->where('status', Routing::STATUS_PENDING_APPROVAL)
                        ->orderBy('created_at', 'asc')
                        ->take(self::MAX_HEADER_ITEMS)
                        ->get();

                    foreach ($routings as $routing) {
                        $subtitle = $routing->routing_number ? "Routing #{$routing->routing_number}" : 'Approval required';
                        $candidateItems[] = [
                            'module' => 'Production',
                            'type' => 'Routing',
                            'title' => (string) ($routing->name ?: "Routing #{$routing->id}"),
                            'subtitle' => $subtitle,
                            'url' => Route::has('production.routing.show') ? route('production.routing.show', $routing->id) : url("/production/routing/{$routing->id}"),
                            'icon' => 'feather-git-commit',
                            'time' => $routing->created_at?->diffForHumans(),
                            'created_at' => $routing->created_at?->toIso8601String(),
                        ];
                    }
                }
            }

            // QR-07: Quality Plan Approvals (draft → pending_approval → approved)
            if ($canApproveScrap) {
                $qpCount = \App\Domains\Production\Models\ProductionQualityPlan::query()
                    ->where('status', \App\Domains\Production\Models\ProductionQualityPlan::STATUS_PENDING_APPROVAL)
                    ->count();
                $totalActionableCount += $qpCount;

                if ($qpCount > 0) {
                    $qualityPlans = \App\Domains\Production\Models\ProductionQualityPlan::query()
                        ->where('status', \App\Domains\Production\Models\ProductionQualityPlan::STATUS_PENDING_APPROVAL)
                        ->orderBy('submitted_at', 'asc')
                        ->take(self::MAX_HEADER_ITEMS)
                        ->get();

                    foreach ($qualityPlans as $qp) {
                        $candidateItems[] = [
                            'module' => 'Production',
                            'type' => 'Quality Plan',
                            'title' => (string) $qp->name . ' v' . $qp->version,
                            'subtitle' => $qp->plan_number ? "Quality Plan {$qp->plan_number}" : 'Approval required',
                            'url' => Route::has('production.quality-plans.show') ? route('production.quality-plans.show', $qp->id) : url("/production/quality-plans/{$qp->id}"),
                            'icon' => 'feather-check-square',
                            'time' => ($qp->submitted_at ?? $qp->created_at)?->diffForHumans(),
                            'created_at' => ($qp->submitted_at ?? $qp->created_at)?->toIso8601String(),
                        ];
                    }
                }
            }

            // Production Plan Approvals
            if ($canApprovePlan) {
                $planCount = ProductionPlan::query()->where('status', ProductionPlan::STATUS_PENDING_APPROVAL)->count();
                $totalActionableCount += $planCount;

                if ($planCount > 0) {
                    $plans = ProductionPlan::query()
                        ->where('status', ProductionPlan::STATUS_PENDING_APPROVAL)
                        ->orderBy('created_at', 'asc')
                        ->take(self::MAX_HEADER_ITEMS)
                        ->get();

                    foreach ($plans as $plan) {
                        $subtitle = $plan->name ? (string) $plan->name : 'Approval required';
                        $candidateItems[] = [
                            'module' => 'Production',
                            'type' => 'Production Plan',
                            'title' => (string) $plan->plan_number,
                            'subtitle' => $subtitle,
                            'url' => Route::has('production.plans.show') ? route('production.plans.show', $plan->id) : url("/production/plans/{$plan->id}"),
                            'icon' => 'feather-calendar',
                            'time' => $plan->created_at?->diffForHumans(),
                            'created_at' => $plan->created_at?->toIso8601String(),
                        ];
                    }
                }
            }

            // Quality Scrap Disposal Approvals
            if ($canApproveScrap) {
                $scrapCount = ProductionScrapDisposal::query()->where('status', 'pending_approval')->count();
                $totalActionableCount += $scrapCount;

                if ($scrapCount > 0) {
                    $scraps = ProductionScrapDisposal::query()
                        ->where('status', 'pending_approval')
                        ->orderBy('created_at', 'asc')
                        ->take(self::MAX_HEADER_ITEMS)
                        ->get();

                    foreach ($scraps as $scrap) {
                        $subtitle = $scrap->category ? "Category: {$scrap->category} ({$scrap->quantity} units)" : 'Approval required';
                        $candidateItems[] = [
                            'module' => 'Production',
                            'type' => 'Scrap Disposal',
                            'title' => "Scrap #{$scrap->id}",
                            'subtitle' => $subtitle,
                            'url' => Route::has('production.quality.scrap.index') ? route('production.quality.scrap.index') : url('/production/quality/scrap'),
                            'icon' => 'feather-trash-2',
                            'time' => $scrap->created_at?->diffForHumans(),
                            'created_at' => $scrap->created_at?->toIso8601String(),
                        ];
                    }
                }
            }

            // Engineering Change Order Approvals
            if ($canApproveEco) {
                $ecoCount = ProductionEco::query()->where('status', ProductionEco::STATUS_UNDER_REVIEW)->count();
                $totalActionableCount += $ecoCount;

                if ($ecoCount > 0) {
                    $ecos = ProductionEco::query()
                        ->where('status', ProductionEco::STATUS_UNDER_REVIEW)
                        ->orderBy('created_at', 'asc')
                        ->take(self::MAX_HEADER_ITEMS)
                        ->get();

                    foreach ($ecos as $eco) {
                        $subtitle = $eco->title ? (string) $eco->title : 'Engineering Change Review';
                        $candidateItems[] = [
                            'module' => 'Production',
                            'type' => 'ECO',
                            'title' => (string) $eco->eco_number,
                            'subtitle' => $subtitle,
                            'url' => Route::has('production.ecos.show') ? route('production.ecos.show', $eco->id) : url("/production/ecos/{$eco->id}"),
                            'icon' => 'feather-git-pull-request',
                            'time' => $eco->created_at?->diffForHumans(),
                            'created_at' => $eco->created_at?->toIso8601String(),
                        ];
                    }
                }
            }
        }

        // ==========================================
        // 2. Purchase Module Approvals (PRs & POs)
        // ==========================================
        if ($isPurchaseEnabled) {
            $canApprovePr = $user->role === 'admin'
                || (bool) ($user->is_super_admin ?? false)
                || $this->hasPermission($user, 'purchase.requisitions.approve')
                || $this->hasPermission($user, 'purchase.requisitions.manage');
            $canApprovePo = $user->role === 'admin'
                || (bool) ($user->is_super_admin ?? false)
                || $this->hasPermission($user, 'purchase.orders.approve')
                || $this->hasPermission($user, 'purchase.orders.manage');

            // Purchase Requisitions
            if ($canApprovePr && class_exists(PurchaseRequisition::class)) {
                $prQuery = PurchaseRequisition::query()
                    ->whereIn('status', ['pending_approval', 'submitted', 'Draft', 'Pending']);
                $prCount = (clone $prQuery)->count();
                $totalActionableCount += $prCount;

                if ($prCount > 0) {
                    $prs = $prQuery->orderBy('created_at', 'asc')
                        ->take(self::MAX_HEADER_ITEMS)
                        ->get();

                    foreach ($prs as $pr) {
                        $candidateItems[] = [
                            'module' => 'Purchase',
                            'type' => 'Purchase Requisition',
                            'title' => (string) ($pr->requisition_number ?: "PR #{$pr->id}"),
                            'subtitle' => 'Purchase Requisition approval required',
                            'url' => Route::has('purchase.pr-approvals.index')
                                ? route('purchase.pr-approvals.index')
                                : (Route::has('purchase.requisitions.show') ? route('purchase.requisitions.show', $pr->id) : url("/purchase/requisitions/{$pr->id}")),
                            'icon' => 'feather-file-plus',
                            'time' => $pr->created_at?->diffForHumans(),
                            'created_at' => $pr->created_at?->toIso8601String(),
                        ];
                    }
                }
            }

            // Purchase Orders
            if ($canApprovePo && class_exists(PurchaseOrder::class)) {
                $poQuery = PurchaseOrder::query()
                    ->whereIn('status', ['Draft', 'Pending', 'pending_approval']);
                $poCount = (clone $poQuery)->count();
                $totalActionableCount += $poCount;

                if ($poCount > 0) {
                    $pos = $poQuery->with(['vendor'])
                        ->orderBy('created_at', 'asc')
                        ->take(self::MAX_HEADER_ITEMS)
                        ->get();

                    foreach ($pos as $po) {
                        $vName = $po->vendor?->name ?: 'Vendor';
                        $amountFormatted = function_exists('format_currency')
                            ? format_currency($po->grand_total ?? 0)
                            : '$' . number_format($po->grand_total ?? 0, 2);

                        $candidateItems[] = [
                            'module' => 'Purchase',
                            'type' => 'Purchase Order',
                            'title' => (string) ($po->purchase_order_number ?: "PO #{$po->id}"),
                            'subtitle' => "{$vName} • {$amountFormatted}",
                            'url' => Route::has('purchase.po-approvals.index')
                                ? route('purchase.po-approvals.index')
                                : (Route::has('purchase.orders.show') ? route('purchase.orders.show', $po->id) : url("/purchase/orders/{$po->id}")),
                            'icon' => 'feather-shopping-cart',
                            'time' => $po->created_at?->diffForHumans(),
                            'created_at' => $po->created_at?->toIso8601String(),
                        ];
                    }
                }
            }
        }

        // ==========================================
        // 5. Sales Module Approvals (Orders & Returns)
        // ==========================================
        if ($isSalesEnabled) {
            $canApproveSo = $user->role === 'admin'
                || (bool) ($user->is_super_admin ?? false)
                || $this->hasPermission($user, 'sales.orders.approve')
                || $this->hasPermission($user, 'sales.orders.manage');
            $canApproveSr = $user->role === 'admin'
                || (bool) ($user->is_super_admin ?? false)
                || $this->hasPermission($user, 'sales.returns.approve')
                || $this->hasPermission($user, 'sales.returns.manage');

            // Sales Orders
            if ($canApproveSo && class_exists(SalesOrder::class)) {
                $soQuery = SalesOrder::query()
                    ->whereIn('status', ['Draft', 'Pending', 'pending_approval']);
                $soCount = (clone $soQuery)->count();
                $totalActionableCount += $soCount;

                if ($soCount > 0) {
                    $sos = $soQuery->with(['customer'])
                        ->orderBy('created_at', 'asc')
                        ->take(self::MAX_HEADER_ITEMS)
                        ->get();

                    foreach ($sos as $so) {
                        $cName = $so->customer?->name ?: 'Customer';
                        $amountFormatted = function_exists('format_currency')
                            ? format_currency($so->total_amount ?? 0)
                            : '$' . number_format($so->total_amount ?? 0, 2);

                        $candidateItems[] = [
                            'module' => 'Sales',
                            'type' => 'Sales Order',
                            'title' => (string) ($so->sales_order_number ?: "SO #{$so->id}"),
                            'subtitle' => "{$cName} • {$amountFormatted}",
                            'url' => Route::has('sales.orders.show')
                                ? route('sales.orders.show', $so->id)
                                : url("/sales/orders/{$so->id}"),
                            'icon' => 'feather-shopping-bag',
                            'time' => $so->created_at?->diffForHumans(),
                            'created_at' => $so->created_at?->toIso8601String(),
                        ];
                    }
                }
            }

            // Sales Returns
            if ($canApproveSr && class_exists(SalesReturn::class)) {
                $srQuery = SalesReturn::query()
                    ->whereIn('status', ['Pending', 'pending', 'Draft']);
                $srCount = (clone $srQuery)->count();
                $totalActionableCount += $srCount;

                if ($srCount > 0) {
                    $srs = $srQuery->with(['customer'])
                        ->orderBy('created_at', 'asc')
                        ->take(self::MAX_HEADER_ITEMS)
                        ->get();

                    foreach ($srs as $sr) {
                        $cName = $sr->customer?->name ?: 'Customer';
                        $candidateItems[] = [
                            'module' => 'Sales',
                            'type' => 'Sales Return',
                            'title' => (string) ($sr->return_number ?: "Return #{$sr->id}"),
                            'subtitle' => "{$cName} • Return clearance required",
                            'url' => Route::has('sales.returns.show')
                                ? route('sales.returns.show', $sr->id)
                                : (Route::has('sales.returns.index') ? route('sales.returns.index') : url("/sales/returns")),
                            'icon' => 'feather-corner-up-left',
                            'time' => $sr->created_at?->diffForHumans(),
                            'created_at' => $sr->created_at?->toIso8601String(),
                        ];
                    }
                }
            }
        }

        // ==========================================
        // 6. Inventory / Store Module Approvals
        // ==========================================
        if ($isInventoryEnabled) {
            $canApproveTransfer = $user->role === 'admin'
                || (bool) ($user->is_super_admin ?? false)
                || $this->hasPermission($user, 'inventory.transfers.approve')
                || $this->hasPermission($user, 'inventory.transfers.manage')
                || $this->hasPermission($user, 'inventory.stock.manage');
            $canApproveAdjustment = $user->role === 'admin'
                || (bool) ($user->is_super_admin ?? false)
                || $this->hasPermission($user, 'inventory.adjustments.approve')
                || $this->hasPermission($user, 'inventory.adjustments.manage')
                || $this->hasPermission($user, 'inventory.stock.manage');

            // Stock Transfers
            if ($canApproveTransfer && class_exists(StockTransfer::class)) {
                $transferQuery = StockTransfer::query()
                    ->whereIn('status', ['pending', 'draft']);
                $transferCount = (clone $transferQuery)->count();
                $totalActionableCount += $transferCount;

                if ($transferCount > 0) {
                    $transfers = $transferQuery->with(['fromWarehouse', 'toWarehouse'])
                        ->orderBy('created_at', 'asc')
                        ->take(self::MAX_HEADER_ITEMS)
                        ->get();

                    foreach ($transfers as $st) {
                        $from = $st->fromWarehouse?->name ?: 'Source';
                        $to = $st->toWarehouse?->name ?: 'Destination';
                        $candidateItems[] = [
                            'module' => 'Inventory',
                            'type' => 'Stock Transfer',
                            'title' => (string) ($st->transfer_number ?: "Transfer #{$st->id}"),
                            'subtitle' => "{$from} → {$to}",
                            'url' => Route::has('inventory.transfers.show')
                                ? route('inventory.transfers.show', $st->id)
                                : (Route::has('inventory.transfers.index') ? route('inventory.transfers.index') : url("/inventory/transfers")),
                            'icon' => 'feather-repeat',
                            'time' => $st->created_at?->diffForHumans(),
                            'created_at' => $st->created_at?->toIso8601String(),
                        ];
                    }
                }
            }

            // Stock Adjustments
            if ($canApproveAdjustment && class_exists(StockAdjustment::class)) {
                $adjQuery = StockAdjustment::query()
                    ->whereIn('status', ['pending', 'draft']);
                $adjCount = (clone $adjQuery)->count();
                $totalActionableCount += $adjCount;

                if ($adjCount > 0) {
                    $adjs = $adjQuery->with(['warehouse'])
                        ->orderBy('created_at', 'asc')
                        ->take(self::MAX_HEADER_ITEMS)
                        ->get();

                    foreach ($adjs as $adj) {
                        $wh = $adj->warehouse?->name ?: 'Warehouse';
                        $candidateItems[] = [
                            'module' => 'Inventory',
                            'type' => 'Stock Adjustment',
                            'title' => (string) ($adj->adjustment_number ?: "Adjustment #{$adj->id}"),
                            'subtitle' => "{$wh} • " . ($adj->reason ?: 'Stock audit adjustment'),
                            'url' => Route::has('inventory.adjustments.show')
                                ? route('inventory.adjustments.show', $adj->id)
                                : (Route::has('inventory.adjustments.index') ? route('inventory.adjustments.index') : url("/inventory/adjustments")),
                            'icon' => 'feather-sliders',
                            'time' => $adj->created_at?->diffForHumans(),
                            'created_at' => $adj->created_at?->toIso8601String(),
                        ];
                    }
                }
            }
        }

        // Bounded Results Sorting: oldest pending first for workflow queue priority
        usort($candidateItems, function (array $a, array $b): int {
            $timeA = $a['created_at'] ?? '';
            $timeB = $b['created_at'] ?? '';
            return strcmp($timeA, $timeB);
        });

        $finalItems = array_slice($candidateItems, 0, self::MAX_HEADER_ITEMS);

        return [
            'count' => $totalActionableCount,
            'items' => $finalItems,
        ];
    }

    /**
     * Verify if the Production module is active in tenant's subscription plan.
     */
    private function isProductionModuleEnabled(): bool
    {
        $planModules = tenant_allowed_modules();

        if ($planModules === null || in_array('*', $planModules, true)) {
            return true;
        }

        return in_array('production', $planModules, true);
    }

    /**
     * Verify if the Sales module is active in tenant's subscription plan.
     */
    private function isSalesModuleEnabled(): bool
    {
        $planModules = tenant_allowed_modules();

        if ($planModules === null || in_array('*', $planModules, true)) {
            return true;
        }

        return in_array('sales', $planModules, true);
    }

    /**
     * Verify if the Purchase module is active in tenant's subscription plan.
     */
    private function isPurchaseModuleEnabled(): bool
    {
        $planModules = tenant_allowed_modules();

        if ($planModules === null || in_array('*', $planModules, true)) {
            return true;
        }

        return in_array('purchase', $planModules, true);
    }

    /**
     * Verify if the Inventory module is active in tenant's subscription plan.
     */
    private function isInventoryModuleEnabled(): bool
    {
        $planModules = tenant_allowed_modules();

        if ($planModules === null || in_array('*', $planModules, true)) {
            return true;
        }

        return in_array('inventory', $planModules, true);
    }

    /**
     * Check if the user holds the given permission in their tenant context.
     */
    private function hasPermission(User $user, string $permission): bool
    {
        return $this->accessService->allows($user, $permission, [
            'tenant_id' => $user->tenant_id,
            'branch_id' => $user->branch_id,
            'company_id' => $user->company_id,
            'department_id' => $user->department_id,
            'owner_id' => $user->id,
        ]);
    }
}

