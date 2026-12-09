<?php

namespace App\Domains\Inventory\Models;

use App\Core\Database\BaseModel;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TankDipCheck extends BaseModel
{
    use BelongsToCompany, BelongsToBranch;

    protected $table = 'tank_dip_checks';

    protected $fillable = [
        'tenant_id',
        'company_id',
        'branch_id',
        'tank_id',
        'product_id',
        'checked_on',
        'dip_mm',
        'temperature_c',
        'density',
        'volume_m3',
        'dip_mt',
        'book_mt',
        'difference_mt',
        'tolerance_mt',
        'status',
        'notes',
        'checked_by',
        'approved_by',
        'approved_at',
    ];

    protected $casts = [
        'checked_on' => 'date',
        'dip_mm' => 'float',
        'temperature_c' => 'float',
        'density' => 'float',
        'volume_m3' => 'float',
        'dip_mt' => 'float',
        'book_mt' => 'float',
        'difference_mt' => 'float',
        'tolerance_mt' => 'float',
        'approved_at' => 'datetime',
    ];

    public function tank(): BelongsTo
    {
        return $this->belongsTo(Tank::class, 'tank_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function checker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_by');
    }
}
