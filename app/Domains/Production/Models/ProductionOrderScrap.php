<?php

namespace App\Domains\Production\Models;

use App\Core\Database\BaseModel;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\ScrapStock;
use App\Domains\Inventory\Models\StockTransaction;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ProductionOrderScrap extends BaseModel
{
    use BelongsToCompany, BelongsToBranch;

    protected $table = 'production_order_scraps';

    protected $fillable = [
        'tenant_id',
        'company_id',
        'branch_id',
        'ncr_id',
        'production_order_id',
        'production_order_operation_id',
        'production_batch_id',
        'inventory_batch_id',
        'serial_number_id',
        'remnant_id',
        'production_serial_number_id',
        'product_id',
        'quantity',
        'reason',
        'scrap_type',
        'source_mode',
        'measurement_type',
        'length',
        'width',
        'thickness',
        'pieces',
        'weight',
        'weight_unit',
        'scrap_warehouse_id',
        'storage_location',
        'recorded_by',
        'recorded_at',
        'stock_transaction_id', // idempotency guard: set once when stock outflow is posted
    ];

    protected $casts = [
        'quantity' => 'float',
        'length' => 'float',
        'width' => 'float',
        'thickness' => 'float',
        'pieces' => 'integer',
        'weight' => 'float',
        'recorded_at' => 'datetime',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($scrap) {
            if (empty($scrap->recorded_at)) {
                $scrap->recorded_at = now();
            }
            if ((empty($scrap->company_id) || empty($scrap->branch_id)) && !empty($scrap->production_order_id)) {
                $order = $scrap->order ?: ProductionOrder::withoutGlobalScopes()->find($scrap->production_order_id);
                if ($order) {
                    if (empty($scrap->company_id)) {
                        $scrap->company_id = $order->company_id;
                    }
                    if (empty($scrap->branch_id)) {
                        $scrap->branch_id = $order->branch_id;
                    }
                }
            }
        });
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class, 'production_order_id');
    }

    public function operation(): BelongsTo
    {
        return $this->belongsTo(ProductionOrderOperation::class, 'production_order_operation_id');
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(ProductionBatch::class, 'production_batch_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function scrapWarehouse(): BelongsTo
    {
        return $this->belongsTo(\App\Domains\Inventory\Models\Warehouse::class, 'scrap_warehouse_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function ncr(): BelongsTo
    {
        return $this->belongsTo(ProductionNcr::class, 'ncr_id');
    }

    public function scrapStock(): HasOne
    {
        return $this->hasOne(ScrapStock::class, 'origin_id')
            ->whereIn('origin_type', [ScrapStock::ORIGIN_MES_PROCESS, ScrapStock::ORIGIN_PRODUCTION_NCR]);
    }

    public function getNcrAttribute()
    {
        if (!$this->ncr_id) {
            return null;
        }
        if ($this->relationLoaded('ncr')) {
            return $this->getRelation('ncr');
        }
        return ProductionNcr::find($this->ncr_id);
    }

    public function getDisposalAttribute()
    {
        // Legacy production_scrap_disposals table dropped; active pool is scrap_stocks.
        return null;
    }

    /**
     * The stock outflow transaction that recorded this scrap.
     * If null, the stock has not yet been posted (or was posted before this column existed).
     */
    public function stockTransaction(): BelongsTo
    {
        return $this->belongsTo(StockTransaction::class, 'stock_transaction_id');
    }

    /**
     * Returns true if the inventory stock outflow has already been posted.
     */
    public function isStockPosted(): bool
    {
        return !is_null($this->stock_transaction_id);
    }
}
