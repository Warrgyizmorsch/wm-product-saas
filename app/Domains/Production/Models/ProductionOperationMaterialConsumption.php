<?php

namespace App\Domains\Production\Models;

use App\Core\Database\BaseModel;
use App\Domains\Inventory\Models\Product;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductionOperationMaterialConsumption extends BaseModel
{
    protected $table = 'production_operation_material_consumptions';

    protected $fillable = [
        'tenant_id',
        'production_order_id',
        'operation_id',
        'progress_log_id',
        'production_batch_id',
        'product_id',
        'quantity',
        'source_type',
        'source_id',
        'is_auto_fifo',
        'consumption_type',
    ];

    protected $casts = [
        'quantity' => 'float',
        'is_auto_fifo' => 'boolean',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class, 'production_order_id');
    }

    public function operation(): BelongsTo
    {
        return $this->belongsTo(ProductionOrderOperation::class, 'operation_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function productionBatch(): BelongsTo
    {
        return $this->belongsTo(ProductionBatch::class, 'production_batch_id');
    }
}
