<?php

namespace App\Domains\Inventory\Models;

use App\Core\Database\BaseModel;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Tank extends BaseModel
{
    use BelongsToCompany, BelongsToBranch;

    public bool $sharedAcrossCompanies = true;

    protected $table = 'tanks';

    protected $fillable = [
        'tenant_id',
        'company_id',
        'branch_id',
        'warehouse_id',
        'code',
        'name',
        'capacity_mt',
        'typical_temperature',
        'strapping_factor',
        'min_dip_mm',
        'max_dip_mm',
        'product_id',
        'notes',
    ];

    protected $casts = [
        'capacity_mt' => 'float',
        'strapping_factor' => 'float',
        'min_dip_mm' => 'float',
        'max_dip_mm' => 'float',
    ];

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id')->withoutGlobalScopes();
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(StockTransaction::class, 'tank_id');
    }

    /**
     * Stock in this tank (MT): ledger IN minus OUT. Warehouse totals are untouched.
     */
    public function stockQty(?int $productId = null): float
    {
        return (float) StockTransaction::withoutGlobalScopes()
            ->where('tank_id', $this->id)
            ->when($productId, fn ($q) => $q->where('product_id', $productId))
            ->selectRaw("COALESCE(SUM(CASE WHEN type = 'IN' THEN quantity ELSE -quantity END), 0) as q")
            ->value('q');
    }

    public function stockValue(): float
    {
        return (float) StockTransaction::withoutGlobalScopes()
            ->where('tank_id', $this->id)
            ->selectRaw("COALESCE(SUM(CASE WHEN type = 'IN' THEN total_value ELSE -total_value END), 0) as v")
            ->value('v');
    }
}
