<?php

namespace App\Domains\CRM\Services;

use App\Domains\CRM\Models\Quotation;
use App\Models\Access\Role;
use App\Models\Tenant;
use App\Models\User;

/**
 * Who may approve a quotation, decided by its discount.
 *
 * The tenant setting `quotation_approval_matrix` is a list ordered from the lowest tier to the highest, each
 * `['max_percent' => float|null, 'role' => role slug]` (null = no upper limit). Example (VCI, PDF 4.1):
 *   up to 1 %  -> vci_sales_executive (the base role), above 1 % up to 3 % -> vci_sales_head, above 3 % -> vci_director.
 * Without a matrix nothing changes: the `crm.quotations.approve` permission alone decides, as before.
 * A user of a higher tier may also approve what a lower tier could; super_admin may approve anything.
 */
class QuotationApprovalService
{
    /** The matrix of the quotation's tenant, as a clean list (empty when the tenant has none). */
    public function matrix(?int $tenantId): array
    {
        $tenant = tenant();
        if (! $tenant || ($tenantId && (int) $tenant->id !== $tenantId)) {
            $tenant = $tenantId ? Tenant::query()->find($tenantId) : $tenant;
        }

        $rows = is_array($tenant?->settings) ? ($tenant->settings['quotation_approval_matrix'] ?? []) : [];
        $matrix = [];
        foreach ((array) $rows as $row) {
            if (empty($row['role'])) {
                continue;
            }
            $matrix[] = [
                'max_percent' => isset($row['max_percent']) && $row['max_percent'] !== '' ? (float) $row['max_percent'] : null,
                'role' => (string) $row['role'],
            ];
        }

        return $matrix;
    }

    /** Discount as a percentage of the gross total (subtotal), 4 decimals. */
    public function discountPercent(float $subtotal, float $discount): float
    {
        return $subtotal > 0 ? round($discount / $subtotal * 100, 4) : 0.0;
    }

    /** Index in the matrix of the tier that must approve this discount %, or null when there is no matrix. */
    public function requiredTier(array $matrix, float $percent): ?int
    {
        foreach ($matrix as $i => $tier) {
            if ($tier['max_percent'] === null || $percent <= $tier['max_percent'] + 0.00001) {
                return $i;
            }
        }

        return $matrix === [] ? null : count($matrix) - 1;
    }

    /** Fills approval_role and approval_discount_percent on the quotation (before it is saved). */
    public function assign(Quotation $quotation): void
    {
        $percent = $this->discountPercent((float) $quotation->subtotal, (float) $quotation->discount);
        $matrix = $this->matrix($quotation->tenant_id ? (int) $quotation->tenant_id : null);
        $tier = $this->requiredTier($matrix, $percent);

        $quotation->approval_discount_percent = $percent;
        $quotation->approval_role = $tier === null ? null : $matrix[$tier]['role'];
    }

    /** May this user approve or reject the quotation? (The permission check stays in the policy.) */
    public function userCanApprove(User $user, Quotation $quotation): bool
    {
        if ($user->hasAnyRole('super_admin')) {
            return true;
        }

        $matrix = $this->matrix($quotation->tenant_id ? (int) $quotation->tenant_id : null);
        if ($matrix === []) {
            return true;
        }

        $required = $this->requiredTier($matrix, $this->discountPercent((float) $quotation->subtotal, (float) $quotation->discount));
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

    /** Name of a role from its slug ("Sales Head"), falling back to the slug. */
    public function roleName(?string $slug): ?string
    {
        if (! $slug) {
            return null;
        }

        return Role::query()->where('slug', $slug)->value('name') ?? $slug;
    }

    /** One line for the (i) icon: who has to approve, or who approved. */
    public function describe(Quotation $quotation): string
    {
        $percent = $quotation->approval_discount_percent;
        $discountText = $percent !== null && (float) $percent > 0
            ? 'discount ' . rtrim(rtrim(number_format((float) $percent, 2, '.', ''), '0'), '.') . '%'
            : 'no discount';
        $roleName = $this->roleName($quotation->approval_role);

        if ($quotation->status === 'Approved' || in_array($quotation->status, ['Quotation Sent', 'Sent', 'Accepted', 'Converted', 'Won'], true)) {
            $by = $quotation->approved_by ? User::query()->whereKey($quotation->approved_by)->value('name') : null;

            return $by
                ? 'Approved by ' . $by . ($quotation->approved_at ? ' on ' . $quotation->approved_at->format('d M Y') : '') . " ({$discountText})"
                : "Approved ({$discountText})";
        }

        if ($quotation->status === 'Rejected') {
            return 'Rejected' . ($quotation->rejection_reason ? ': ' . $quotation->rejection_reason : '');
        }

        if (! $roleName) {
            return "Approval needed ({$discountText})";
        }

        return $quotation->status === 'Pending Approval'
            ? "Waiting for approval by {$roleName} ({$discountText})"
            : "Needs approval by {$roleName} ({$discountText})";
    }
}
