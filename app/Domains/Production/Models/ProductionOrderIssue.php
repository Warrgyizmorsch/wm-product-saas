<?php

namespace App\Domains\Production\Models;

use App\Core\Database\BaseModel;
use App\Domains\Inventory\Models\Batch;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\Warehouse;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductionOrderIssue extends BaseModel
{
    use BelongsToCompany, BelongsToBranch;

    public bool $sharedAcrossCompanies = true;
    public bool $sharedAcrossBranches = true;

    protected $table = 'production_order_issues';

    protected $fillable = [
        'tenant_id',
        'company_id',
        'branch_id',
        'production_order_id',
        'rework_order_id',
        'rework_operation_id',
        'reservation_id',
        'requisition_slip_item_id',
        'product_id',
        'warehouse_id',
        'inventory_batch_id', // FK to Inventory::Batch consumed (nullOnDelete — see migration)
        'serial_numbers',
        'remnant_id',
        'quantity_issued',
        'issue_type',
        'issued_by',
        'issued_at',
        'remarks',
    ];

    protected $casts = [
        'quantity_issued' => 'float',
        'serial_numbers' => 'array',
        'issued_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class, 'production_order_id');
    }

    public function reworkOrder(): BelongsTo
    {
        return $this->belongsTo(ProductionReworkOrder::class, 'rework_order_id');
    }

    public function reworkOperation(): BelongsTo
    {
        return $this->belongsTo(ProductionReworkOperation::class, 'rework_operation_id');
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(ProductionOrderReservation::class, 'reservation_id');
    }

    public function requisitionSlipItem(): BelongsTo
    {
        return $this->belongsTo(ProductionRequisitionSlipItem::class, 'requisition_slip_item_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    /**
     * The Inventory Batch that was consumed during this material issue.
     * Populated by ProductionMaterialService::issueMaterial() when the product
     * uses batch tracking. FK is nullOnDelete — does NOT delete this issue record
     * if the inventory batch is removed.
     */
    public function inventoryBatch(): BelongsTo
    {
        return $this->belongsTo(Batch::class, 'inventory_batch_id');
    }

    public function batches(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ProductionOrderIssueBatch::class, 'production_order_issue_id');
    }

    public function remnant(): BelongsTo
    {
        return $this->belongsTo(\App\Domains\Inventory\Models\InventoryRemnant::class, 'remnant_id');
    }

    public function getTotalCostAttribute(): float
    {
        if ($this->batches->isNotEmpty()) {
            $batchCost = (float) $this->batches->sum(function ($b) {
                return (float) $b->quantity * (float) ($b->stockTransaction?->unit_cost ?? 0.0);
            });
            if ($batchCost > 0.0) {
                return $batchCost;
            }
        }

        $unitCost = (float) ($this->product?->unit_cost ?? $this->product?->cost_price ?? 0.0);
        return (float) $this->quantity_issued * $unitCost;
    }
}
