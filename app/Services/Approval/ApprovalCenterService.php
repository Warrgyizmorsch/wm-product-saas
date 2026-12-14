<?php

namespace App\Services\Approval;

use App\Domains\Inventory\Models\StockAdjustment;
use App\Domains\Inventory\Models\StockTransfer;
use App\Domains\Production\Models\ProductionBom;
use App\Domains\Production\Models\ProductionEco;
use App\Domains\Production\Models\ProductionScrapDisposal;
use App\Domains\Production\Models\Routing;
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

        // Section 1 (Legacy Production Approvals) removed in simplified flow.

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

