<?php

namespace App\Domains\Production\Models;

use App\Core\Database\BaseModel;
use App\Domains\Inventory\Models\Warehouse;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class PlantProductionLog extends BaseModel
{
    use BelongsToCompany, BelongsToBranch, HasFactory, SoftDeletes;

    public const MODE_DAILY = 'daily';
    public const MODE_SHIFT = 'shift';

    protected $table = 'plant_production_logs';

    protected $fillable = [
        'tenant_id',
        'company_id',
        'branch_id',
        'plant_id',
        'log_date',
        'log_mode',
        'shift_id',
        'shift_name',
        'warehouse_id',
        'notes',
        'created_by',
    ];

    protected $casts = [
        'log_date' => 'date',
    ];

    public function plant(): BelongsTo
    {
        return $this->belongsTo(Machine::class, 'plant_id');
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(ProductionShift::class, 'shift_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function entries(): HasMany
    {
        return $this->hasMany(PlantProductionEntry::class, 'plant_production_log_id');
    }
}
