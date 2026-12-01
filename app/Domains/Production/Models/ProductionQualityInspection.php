<?php

namespace App\Domains\Production\Models;

use App\Core\Database\BaseModel;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class ProductionQualityInspection extends BaseModel
{
    use HasFactory, SoftDeletes, BelongsToCompany, BelongsToBranch;

    protected $table = 'production_quality_inspections';

    protected $fillable = [
        'tenant_id',
        'company_id',
        'branch_id',
        'inspection_number',
        'quality_plan_id',
        'stage',
        'status',
        'result',
        'sample_size',
        'inspected_quantity',
        'passed_qty',
        'failed_qty',
        'production_order_id',
        'production_order_operation_id',
        'machine_id',
        'operator_id',
        'batch_id',
        'serial_number_id',
        'remarks',
        'inspected_at',
        'audited_by',
        'audited_at',
        'esignature',
        'attachments_json',
    ];

    protected $casts = [
        'attachments_json' => 'array',
        'audited_at'       => 'datetime',
        'inspected_at'     => 'datetime',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($inspection) {
            if ((empty($inspection->company_id) || empty($inspection->branch_id)) && !empty($inspection->production_order_id)) {
                $order = $inspection->order ?: ProductionOrder::withoutGlobalScopes()->find($inspection->production_order_id);
                if ($order) {
                    if (empty($inspection->company_id)) {
                        $inspection->company_id = $order->company_id;
                    }
                    if (empty($inspection->branch_id)) {
                        $inspection->branch_id = $order->branch_id;
                    }
                }
            }
        });
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(ProductionQualityPlan::class, 'quality_plan_id')->withTrashed();
    }

    /** QR-16: every plan this inspection covered. */
    public function planLinks(): HasMany
    {
        return $this->hasMany(ProductionQualityInspectionPlan::class, 'quality_inspection_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class, 'production_order_id');
    }

    public function operation(): BelongsTo
    {
        return $this->belongsTo(ProductionOrderOperation::class, 'production_order_operation_id');
    }

    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class, 'machine_id');
    }

    public function operator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'operator_id');
    }

    public function auditor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'audited_by');
    }

    public function results(): HasMany
    {
        return $this->hasMany(ProductionQualityInspectionResult::class, 'quality_inspection_id');
    }

    /** QU-03: NCRs that point at this inspection record */
    public function ncrs(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ProductionNcr::class, 'quality_inspection_id');
    }
}
