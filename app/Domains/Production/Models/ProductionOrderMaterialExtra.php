<?php

namespace App\Domains\Production\Models;

use App\Core\Database\BaseModel;
use App\Domains\Inventory\Models\Product;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductionOrderMaterialExtra extends BaseModel
{
    protected $table = 'production_order_material_extras';

    protected $fillable = [
        'tenant_id',
        'production_order_id',
        'production_order_operation_id',
        'rework_order_id',
        'production_batch_id',
        'inventory_batch_id',
        'serial_number_id',
        'remnant_id',
        'production_serial_number_id',
        'product_id',
        'quantity',
        'unit_cost',
        'total_cost',
        'reason',
        'recorded_by',
        'recorded_at',
    ];

    protected $casts = [
        'quantity' => 'float',
        'unit_cost' => 'float',
        'total_cost' => 'float',
        'recorded_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class, 'production_order_id');
    }

    public function operation(): BelongsTo
    {
        return $this->belongsTo(ProductionOrderOperation::class, 'production_order_operation_id');
    }

    public function reworkOrder(): BelongsTo
    {
        return $this->belongsTo(ProductionReworkOrder::class, 'rework_order_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
