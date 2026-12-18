<?php

namespace App\Domains\Production\Models;

use App\Core\Database\BaseModel;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Sales\Models\SalesOrder;
use App\Domains\Sales\Models\SalesOrderItem;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class PlantProductionEntry extends BaseModel
{
    use HasFactory, SoftDeletes;

    public const LABOR_COUNT = 'count';
    public const LABOR_COST = 'cost';

    protected $table = 'plant_production_entries';

    protected $fillable = [
        'tenant_id',
        'plant_production_log_id',
        'sales_order_id',
        'sales_order_item_id',
        'product_id',
        'batch_number',
        'warehouse_id',
        'supervisor_name',
        'running_hours',
        'units_consumed',
        'labor_type',
        'labor_value',
        'produced_qty_mt',
        'packing_type',
        'bag_size_kg',
        'bags_count',
        'bag_product_id',
        'bag_qty_consumed',
        'bag_unit_cost',
        'bag_total_cost',
        'remarks',
    ];

    protected $casts = [
        'running_hours' => 'float',
        'units_consumed' => 'float',
        'labor_value' => 'float',
        'produced_qty_mt' => 'float',
        'bag_size_kg' => 'float',
        'bags_count' => 'float',
        'bag_qty_consumed' => 'float',
        'bag_unit_cost' => 'float',
        'bag_total_cost' => 'float',
    ];

    public function log(): BelongsTo
    {
        return $this->belongsTo(PlantProductionLog::class, 'plant_production_log_id');
    }

    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'sales_order_id');
    }

    public function salesOrderItem(): BelongsTo
    {
        return $this->belongsTo(SalesOrderItem::class, 'sales_order_item_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function bagProduct(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'bag_product_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }

    public function rawMaterials(): HasMany
    {
        return $this->hasMany(PlantProductionRawMaterial::class, 'plant_production_entry_id');
    }
}
