<?php

namespace App\Domains\Production\Models;

use App\Core\Database\BaseModel;
use App\Domains\Inventory\Models\Product;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One output of a joint BOM: the product and its yield as a percentage of the BOM's input (all outputs total 100).
 */
class ProductionBomOutput extends BaseModel
{
    protected $table = 'production_bom_outputs';

    protected $fillable = [
        'tenant_id',
        'bom_id',
        'product_id',
        'yield_percentage',
        'sequence',
    ];

    protected $casts = [
        'yield_percentage' => 'float',
        'sequence' => 'integer',
    ];

    public function bom(): BelongsTo
    {
        return $this->belongsTo(ProductionBom::class, 'bom_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }
}
