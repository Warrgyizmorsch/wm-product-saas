<?php

namespace App\Domains\Inventory\Models;

use App\Core\Database\BaseModel;
use App\Domains\Production\Models\ProductionOrder;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ScrapStock extends BaseModel
{
    use BelongsToCompany, BelongsToBranch;

    protected $table = 'scrap_stocks';

    public const ORIGIN_PRODUCTION_NCR = 'production_ncr';
    public const ORIGIN_MES_PROCESS = 'mes_process';
    public const ORIGIN_REMNANT_SCRAP = 'remnant_scrap';
    public const ORIGIN_STOCK_ADJUSTMENT = 'stock_adjustment';

    public const STATUS_PENDING = 'pending_disposal';
    public const STATUS_PARTIAL = 'partially_disposed';
    public const STATUS_DISPOSED = 'disposed';

    public const CLASS_NORMAL = 'normal';
    public const CLASS_ABNORMAL = 'abnormal';

    protected $fillable = [
        'tenant_id',
        'company_id',
        'branch_id',
        'scrap_code',
        'product_id',
        'uom_id',
        'origin_type',
        'origin_id',
        'origin_reference',
        'cost_classification',
        'source_production_order_id',
        'source_warehouse_id',
        'initial_qty',
        'disposed_qty',
        'remaining_qty',
        'unit_cost',
        'reason',
        'status',
        'recorded_by',
        'recorded_at',
    ];

    protected $casts = [
        'initial_qty' => 'float',
        'disposed_qty' => 'float',
        'remaining_qty' => 'float',
        'unit_cost' => 'float',
        'recorded_at' => 'datetime',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function uom(): BelongsTo
    {
        return $this->belongsTo(Uom::class, 'uom_id');
    }

    public function sourceOrder(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class, 'source_production_order_id');
    }

    public function sourceWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'source_warehouse_id');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(ScrapDisposalAllocation::class, 'scrap_stock_id');
    }

    public function originLabel(): string
    {
        return match ($this->origin_type) {
            self::ORIGIN_PRODUCTION_NCR => 'Production NCR',
            self::ORIGIN_MES_PROCESS => 'MES Process',
            self::ORIGIN_REMNANT_SCRAP => 'Remnant Scrap',
            self::ORIGIN_STOCK_ADJUSTMENT => 'Stock Adjustment',
            default => ucfirst(str_replace('_', ' ', (string) $this->origin_type)),
        };
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_DISPOSED => 'Disposed',
            self::STATUS_PARTIAL => 'Partially Disposed',
            default => 'Pending Disposal',
        };
    }
}
