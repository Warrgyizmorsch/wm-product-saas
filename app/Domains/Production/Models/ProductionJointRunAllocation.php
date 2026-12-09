<?php

namespace App\Domains\Production\Models;

use App\Core\Database\BaseModel;
use App\Domains\Inventory\Models\Product;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The share of a joint run's cost carried by one output product (PDF 7.3). */
class ProductionJointRunAllocation extends BaseModel
{
    protected $table = 'production_joint_run_allocations';

    protected $fillable = [
        'tenant_id', 'production_order_id', 'product_id', 'quantity', 'price', 'price_week', 'sales_value', 'allocated_cost', 'cost_per_mt', 'method',
    ];

    protected $casts = [
        'quantity' => 'float', 'price' => 'float', 'sales_value' => 'float', 'allocated_cost' => 'float', 'cost_per_mt' => 'float', 'price_week' => 'date',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }
}
