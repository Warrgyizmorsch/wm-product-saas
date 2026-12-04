<?php

namespace App\Domains\Purchase\Policies;

use App\Domains\Purchase\Models\ApprovalReminder;
use App\Domains\Purchase\Models\GoodsReceiptNoteItem;
use App\Domains\Purchase\Models\LandedCostExpense;
use App\Domains\Purchase\Models\LandedCostItem;
use App\Domains\Purchase\Models\LandedCostReceipt;
use App\Domains\Purchase\Models\PurchaseOrderItem;
use App\Domains\Purchase\Models\PurchaseRequisitionItem;
use App\Domains\Purchase\Models\PurchaseReturnItem;
use App\Domains\Purchase\Models\PurchaseRfqItem;
use App\Domains\Purchase\Models\PurchaseRfqVendor;
use App\Domains\Purchase\Models\PurchaseRfqVendorRate;
use App\Domains\Purchase\Models\VendorBillItem;
use App\Domains\Purchase\Models\VendorPaymentAllocation;
use App\Models\User;
use App\Services\Access\AccessService;
use Illuminate\Database\Eloquent\Model;

class PurchaseChildModelPolicy
{
    private const PERMISSION_MAP = [
        ApprovalReminder::class        => ['view' => 'purchase.orders.view', 'create' => 'purchase.orders.edit', 'edit' => 'purchase.orders.edit', 'delete' => 'purchase.orders.edit'],
        GoodsReceiptNoteItem::class    => ['view' => 'grns.view', 'create' => 'grns.create', 'edit' => 'grns.update', 'delete' => 'grns.delete'],
        LandedCostExpense::class       => ['view' => 'purchase.landed_costs.view', 'create' => 'purchase.landed_costs.create', 'edit' => 'purchase.landed_costs.create', 'delete' => 'purchase.landed_costs.delete'],
        LandedCostItem::class          => ['view' => 'purchase.landed_costs.view', 'create' => 'purchase.landed_costs.create', 'edit' => 'purchase.landed_costs.create', 'delete' => 'purchase.landed_costs.delete'],
        LandedCostReceipt::class       => ['view' => 'purchase.landed_costs.view', 'create' => 'purchase.landed_costs.create', 'edit' => 'purchase.landed_costs.create', 'delete' => 'purchase.landed_costs.delete'],
        PurchaseOrderItem::class       => ['view' => 'purchase.orders.view', 'create' => 'purchase.orders.create', 'edit' => 'purchase.orders.edit', 'delete' => 'purchase.orders.delete'],
        PurchaseRequisitionItem::class => ['view' => 'purchase.requisitions.view', 'create' => 'purchase.requisitions.create', 'edit' => 'purchase.requisitions.edit', 'delete' => 'purchase.requisitions.delete'],
        PurchaseReturnItem::class      => ['view' => 'purchase.returns.view', 'create' => 'purchase.returns.create', 'edit' => 'purchase.returns.create', 'delete' => 'purchase.returns.create'],
        PurchaseRfqItem::class         => ['view' => 'purchase.rfqs.view', 'create' => 'purchase.rfqs.create', 'edit' => 'purchase.rfqs.edit', 'delete' => 'purchase.rfqs.delete'],
        PurchaseRfqVendor::class       => ['view' => 'purchase.rfqs.view', 'create' => 'purchase.rfqs.create', 'edit' => 'purchase.rfqs.edit', 'delete' => 'purchase.rfqs.delete'],
        PurchaseRfqVendorRate::class   => ['view' => 'purchase.rfqs.view', 'create' => 'purchase.rfqs.create', 'edit' => 'purchase.rfqs.edit', 'delete' => 'purchase.rfqs.delete'],
        VendorBillItem::class          => ['view' => 'purchase.bills.view', 'create' => 'purchase.bills.create', 'edit' => 'purchase.bills.edit', 'delete' => 'purchase.bills.edit'],
        VendorPaymentAllocation::class => ['view' => 'purchase.payments.view', 'create' => 'purchase.payments.create', 'edit' => 'purchase.payments.edit', 'delete' => 'purchase.payments.delete'],
    ];

    public function __construct(private readonly AccessService $access)
    {
    }

    public function view(User $user, Model $model): bool
    {
        return $this->check($user, $model, 'view');
    }

    public function update(User $user, Model $model): bool
    {
        return $this->check($user, $model, 'edit');
    }

    public function delete(User $user, Model $model): bool
    {
        return $this->check($user, $model, 'delete');
    }

    private function check(User $user, Model $model, string $action): bool
    {
        $map = self::PERMISSION_MAP[$model::class] ?? null;
        if (!$map || empty($map[$action])) {
            return false;
        }

        return $this->access->allows($user, $map[$action], [
            'tenant_id'     => $model->tenant_id ?? $user->tenant_id,
            'owner_id'      => $model->created_by ?? $user->id,
            'branch_id'     => $model->branch_id ?? $user->branch_id,
            'department_id' => $user->department_id,
            'company_id'    => $model->company_id ?? $user->company_id,
        ]);
    }
}
