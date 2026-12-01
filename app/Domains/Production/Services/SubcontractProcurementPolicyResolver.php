<?php

namespace App\Domains\Production\Services;

use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\Vendor;
use App\Domains\Production\Models\ProductionOrderOperation;
use App\Models\Tenant;

/**
 * What "Raise PR / PO" may create for an outsourced operation (docs/production_ui_rules_review_2026-11-27.md SF-6,
 * brought back from the pre-28 Nov code and adapted):
 *  - the workflow follows Production → Subcontract Settings (manual_pr_po / auto_draft_po / auto_approved_po + limit);
 *  - the line is the company's one "Job Work" service item (SKU JOB-WORK, created on first use) — the routing has no
 *    service product any more (SF-1);
 *  - the routing has no rate (SF-1), so the line carries no price: purchase types it on the PO. An auto-approved PO
 *    therefore always falls back to a draft PO (the reason goes into the PO notes).
 */
class SubcontractProcurementPolicyResolver
{
    public const JOB_WORK_SKU = 'JOB-WORK';

    public function resolvePolicy(ProductionOrderOperation $op, int $tenantId): array
    {
        $tenant = Tenant::find($tenantId);
        $settings = is_array($tenant?->settings) ? $tenant->settings : [];

        $workflowMode = $settings['subcontract_procurement_workflow'] ?? 'manual_pr_po';
        if (!in_array($workflowMode, ['manual_pr_po', 'auto_draft_po', 'auto_approved_po'], true)) {
            $workflowMode = 'manual_pr_po';
        }
        $autoApprovalLimit = isset($settings['subcontract_auto_approval_limit'])
            ? (float) $settings['subcontract_auto_approval_limit']
            : 0.0;

        $order = $op->order ?? \App\Domains\Production\Models\ProductionOrder::find($op->production_order_id);
        $vendorId = $op->vendor_id;
        $unitCost = 0.0; // SF-1: no rate on the routing — the price is typed on the PO
        $quantity = (float) ($op->target_produced_qty ?: ($order?->quantity_ordered ?: 0.0));
        $totalCost = round($quantity * $unitCost, 2);

        $errors = [];

        if (!$vendorId) {
            $errors[] = "Subcontract vendor is unassigned on operation {$op->operation_number} (set it on the routing).";
        } else {
            $vendor = Vendor::where('tenant_id', $tenantId)->find($vendorId);
            if (!$vendor || strtolower($vendor->status ?? 'active') === 'inactive') {
                $errors[] = "Subcontract vendor (ID: {$vendorId}) is missing or inactive.";
            }
        }
        if ($quantity <= 0) {
            $errors[] = "Operation {$op->operation_number} has no quantity to buy.";
        }

        $canAutoApprove = false;
        $fallbackReason = null;
        if ($workflowMode === 'auto_approved_po') {
            if (!empty($errors)) {
                $fallbackReason = 'Validation errors present: ' . implode(' ', $errors);
            } elseif ($unitCost <= 0) {
                $fallbackReason = 'The job work has no price yet (the routing carries no rate) — type the price on this PO and approve it.';
            } elseif ($autoApprovalLimit > 0 && $totalCost > $autoApprovalLimit) {
                $fallbackReason = "Total PO cost ({$totalCost}) exceeds the auto-approval limit ({$autoApprovalLimit}).";
            } else {
                $canAutoApprove = true;
            }
        }

        $effectiveWorkflow = ($workflowMode === 'auto_approved_po' && !$canAutoApprove) ? 'auto_draft_po' : $workflowMode;

        return [
            'workflow_mode' => $workflowMode,
            'effective_workflow' => $effectiveWorkflow,
            'can_auto_approve' => $canAutoApprove,
            'fallback_reason' => $fallbackReason,
            'vendor_id' => $vendorId,
            'service_product_id' => empty($errors) ? $this->jobWorkProductId($tenantId, $order) : null,
            'unit_cost' => $unitCost,
            'quantity' => $quantity,
            'total_cost' => $totalCost,
            'is_valid' => empty($errors),
            'validation_errors' => $errors,
        ];
    }

    /** The company's one "Job Work" service item (no stock, purchase account 5034 Job Work Charges), created on first use. */
    public function jobWorkProductId(int $tenantId, ?\App\Domains\Production\Models\ProductionOrder $order = null): int
    {
        $existing = Product::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('sku', self::JOB_WORK_SKU)
            ->value('id');
        if ($existing) {
            return (int) $existing;
        }

        $uomId = \App\Domains\Inventory\Models\Uom::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereIn('code', ['Nos', 'NOS', 'nos', 'Pcs', 'PCS', 'pcs'])
            ->value('id');

        return (int) Product::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'company_id' => $order?->company_id ?? company_id(),
            'branch_id' => $order?->branch_id ?? branch_id(),
            'name' => 'Job Work',
            'sku' => self::JOB_WORK_SKU,
            'type' => 'service',
            'item_type' => 'Service',
            'uom_id' => $uomId,
            'status' => 'active',
            'hsn_sac' => '9988',
            'gst_rate' => 18,
            'purchase_account' => $this->jobWorkAccountId($tenantId),
            'description' => 'Subcontract job work bought for outsourced production operations (one line per operation; the price is set on the PO).',
        ])->id;
    }

    /** 5034 Job Work Charges (SF-5) */
    public function jobWorkAccountId(int $tenantId): ?int
    {
        return \App\Domains\Accounting\Models\ChartOfAccount::where('tenant_id', $tenantId)->where('code', '5034')->value('id');
    }
}
