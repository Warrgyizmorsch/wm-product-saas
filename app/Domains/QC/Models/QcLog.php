<?php

namespace App\Domains\QC\Models;

use App\Core\Database\BaseModel;
use App\Domains\HRMS\Models\Branch;
use App\Domains\HRMS\Models\Company;
use App\Domains\Inventory\Models\Product;
use App\Domains\Production\Models\Machine;
use App\Domains\Production\Models\PlantProductionEntry;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class QcLog extends BaseModel
{
    use HasFactory, SoftDeletes;

    public const SOURCE_BATCH = 'batch';
    public const SOURCE_IN_PRODUCTION = 'in_production';

    public const MODE_HOURLY = 'hourly';
    public const MODE_SHIFT = 'shift';
    public const MODE_DAILY = 'daily';

    protected $table = 'qc_logs';

    protected $fillable = [
        'tenant_id',
        'company_id',
        'branch_id',
        'test_date',
        'source_type',
        'plant_production_entry_id',
        'batch_number',
        'product_id',
        'plant_id',
        'entry_mode',
        'parameter_ids',
        'inspector_name',
        'remarks',
        'created_by',
    ];

    protected $casts = [
        'test_date' => 'date',
        'parameter_ids' => 'array',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    public function productionEntry(): BelongsTo
    {
        return $this->belongsTo(PlantProductionEntry::class, 'plant_production_entry_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function plant(): BelongsTo
    {
        return $this->belongsTo(Machine::class, 'plant_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function rows(): HasMany
    {
        return $this->hasMany(QcLogRow::class, 'qc_log_id')->orderBy('row_order')->orderBy('id');
    }
}
