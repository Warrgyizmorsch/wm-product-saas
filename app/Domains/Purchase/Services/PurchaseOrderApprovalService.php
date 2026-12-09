<?php

namespace App\Domains\Purchase\Services;

use App\Domains\Purchase\Models\PurchaseOrder;
use App\Models\Access\Role;
use App\Models\Tenant;
use App\Models\User;

/**
 * Who may approve a purchase order, decided by its value before GST.
 *
 * The tenant setting `purchase_order_approval_matrix` is a list ordered from the lowest tier to the highest, each
 * `['max_amount' => float|null, 'role' => role slug]` (null = no upper limit). Example (VCI, PDF 5.1):
 *   up to 25 lakh -> vci_purchase_head (purchase manager), up to 1 Cr -> vci_plant_head, above 1 Cr -> vci_cfo.
 * The PDF quotes the value before GST (PO-A 1.12 Cr, PO-B 84 lakh), so the amount here is subtotal less discount.
 * Without a matrix nothing changes: the `purchase.orders.approve` permission alone decides, as before.
 * A user of a higher tier may also approve what a lower tier could; super_admin may approve anything.
 */
class PurchaseOrderApprovalService
{
    /** The matrix of the order's tenant, as a clean list (empty when the tenant has none). */
    public function matrix(?int $tenantId): array
    {
        $tenant = tenant();
        if (! $tenant || ($tenantId && (int) $tenant->id !== $tenantId)) {
            $tenant = $tenantId ? Tenant::query()->find($tenantId) : $tenant;
        }

        $rows = is_array($tenant?->settings) ? ($tenant->settings['purchase_order_approval_matrix'] ?? []) : [];
        $matrix = [];
        foreach ((array) $rows as $row) {
            if (empty($row['role'])) {
                continue;
            }
            $matrix[] = [
                'max_amount' => isset($row['max_amount']) && $row['max_amount'] !== '' ? (float) $row['max_amount'] : null,
                'role' => (string) $row['role'],
            ];
        }

        return $matrix;
    }

    /** Order value before GST, 2 decimals. */
    public function amount(PurchaseOrder $order): float
    {
        return round((float) $order->subtotal - (float) $order->discount_amount, 2);
    }

    /** Index in the matrix of the tier that must approve this amount, or null when there is no matrix. */
    public function requiredTier(array $matrix, float $amount): ?int
    {
        foreach ($matrix as $i => $tier) {
            if ($tier['max_amount'] === null || $amount <= $tier['max_amount'] + 0.005) {
                return $i;
            }
        }

        return $matrix === [] ? null : count($matrix) - 1;
    }

    /** Fills approval_role and approval_amount on the order (before it is saved). */
    public function assign(PurchaseOrder $order): void
    {
        $amount = $this->amount($order);
        $matrix = $this->matrix($order->tenant_id ? (int) $order->tenant_id : null);
        $tier = $this->requiredTier($matrix, $amount);

        $order->approval_amount = $amount;
        $order->approval_role = $tier === null ? null : $matrix[$tier]['role'];
    }

    /** May this user approve or reject the order? (The permission check stays in the policy.) */
    public function userCanApprove(User $user, PurchaseOrder $order): bool
    {
        if ($user->hasAnyRole('super_admin')) {
            return true;
        }

        $matrix = $this->matrix($order->tenant_id ? (int) $order->tenant_id : null);
        if ($matrix === []) {
            return true;
        }

        $required = $this->requiredTier($matrix, $this->amount($order));
        if ($required === null) {
            return true;
        }

        $user->loadMissing(['roles', 'primaryRole']);
        for ($i = count($matrix) - 1; $i >= $required; $i--) {
            if ($user->hasAnyRole($matrix[$i]['role'])) {
                return true;
            }
        }

        return false;
    }

    /** Name of a role from its slug ("CFO"), falling back to the slug. */
    public function roleName(?string $slug): ?string
    {
        if (! $slug) {
            return null;
        }

        return Role::query()->where('slug', $slug)->value('name') ?? $slug;
    }

    /** One line for the (i) icon: who has to approve, or who approved. */
    public function describe(PurchaseOrder $order): string
    {
        $value = 'value ' . number_format((float) ($order->approval_amount ?? $this->amount($order)), 2) . ' before GST';
        $roleName = $this->roleName($order->approval_role);

        if (in_array($order->status, ['Approved', 'Partially Received', 'Received', 'Completed', 'Issued'], true)) {
            $by = $order->approved_by ? User::query()->whereKey($order->approved_by)->value('name') : null;

            return $by
                ? 'Approved by ' . $by . ($order->approved_at ? ' on ' . $order->approved_at->format('d M Y') : '') . " ({$value})"
                : "Approved ({$value})";
        }

        if ($order->status === 'Cancelled') {
            return 'Rejected' . ($order->rejection_reason ? ': ' . $order->rejection_reason : '');
        }

        return $roleName ? "Needs approval by {$roleName} ({$value})" : "Approval needed ({$value})";
    }
}
