<?php

namespace App\Domains\Inventory\Models;

use App\Core\Database\BaseModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A group of products that are the same material in different pack sizes (and its unpacked kg product).
 * Products point at their family by code (products.family = product_families.code). The code never changes after creation.
 */
class ProductFamily extends BaseModel
{
    /** Family whose products are the empty packing bags offered on packing orders. Cannot be deleted or renamed. */
    public const BAG_CODE = 'PB';

    protected $table = 'product_families';

    protected $fillable = ['tenant_id', 'code', 'name'];

    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'family', 'code');
    }

    public function isBagFamily(): bool
    {
        return $this->code === self::BAG_CODE;
    }
}
