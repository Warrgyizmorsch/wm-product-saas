<?php

namespace App\Domains\Production\Models;

use App\Core\Database\BaseModel;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\Warehouse;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlantProductionRawMaterial extends BaseModel
{
    protected $table = 'plant_production_raw_materials';

    protected $fillable = [
        'tenant_id',
        'plant_production_entry_id',
        'product_id',
        'warehouse_id',
        'quantity_mt',
        'unit_cost',
        'total_cost',
    ];

    protected $casts = [
        'quantity_mt' => 'float',
        'unit_cost' => 'float',
        'total_cost' => 'float',
    ];

    public function entry(): BelongsTo
    {
        return $this->belongsTo(PlantProductionEntry::class, 'plant_production_entry_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }
}
