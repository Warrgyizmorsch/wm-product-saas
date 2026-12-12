<?php

namespace App\Domains\Production\Models;

use App\Core\Database\BaseModel;
use App\Domains\Inventory\Models\Product;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** P2-01 — one component line of a one-time composition. */
class ProductionOrderCompositionItem extends BaseModel
{
    protected $table = 'production_order_composition_items';

    protected $fillable = ['tenant_id', 'composition_id', 'material_id', 'uom_id', 'percentage', 'quantity', 'weight_kg'];

    protected $casts = [
        'percentage' => 'float',
        'quantity' => 'float',
        'weight_kg' => 'float',
    ];

    public function composition(): BelongsTo
    {
        return $this->belongsTo(ProductionOrderComposition::class, 'composition_id');
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'material_id');
    }
}
