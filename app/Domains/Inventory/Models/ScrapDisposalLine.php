<?php

namespace App\Domains\Inventory\Models;

use App\Core\Database\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ScrapDisposalLine extends BaseModel
{
    protected $table = 'scrap_disposal_lines';

    protected $fillable = [
        'tenant_id',
        'scrap_disposal_id',
        'product_id',
        'uom_id',
        'quantity',
        'unit_price',
        'tax_rate',
        'tax_amount',
        'subtotal',
        'total_amount',
        'estimated_cost',
    ];

    protected $casts = [
        'quantity' => 'float',
        'unit_price' => 'float',
        'tax_rate' => 'float',
        'tax_amount' => 'float',
        'subtotal' => 'float',
        'total_amount' => 'float',
        'estimated_cost' => 'float',
    ];

    public function disposal(): BelongsTo
    {
        return $this->belongsTo(ScrapDisposal::class, 'scrap_disposal_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function uom(): BelongsTo
    {
        return $this->belongsTo(Uom::class, 'uom_id');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(ScrapDisposalAllocation::class, 'scrap_disposal_line_id');
    }
}
