<?php

namespace App\Domains\Production\Models;

use App\Core\Database\BaseModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class ProductionReworkOrder extends BaseModel
{
    use HasFactory, SoftDeletes;

    protected $table = 'production_rework_orders';

    protected $fillable = [
        'tenant_id',
        'rework_number',
        'ncr_id',
        'original_production_order_id',
        // QU-05: the rework order's own quantity, operation, batch, type, place and instructions (QA-03 / QA-37)
        'production_order_operation_id',
        'batch_id',
        'quantity',
        'rework_type',
        'rework_location',
        'instructions',
        'status',
        'cost_estimate',
        'actual_cost',
        'material_consumed_cost',
        'material_consumption_logged',
        'labor_hours_actual',
        'machine_hours_actual',
    ];

    protected $casts = [
        'cost_estimate' => 'float',
        'actual_cost' => 'float',
        'material_consumed_cost' => 'float',
        'material_consumption_logged' => 'boolean',
        'labor_hours_actual' => 'float',
        'machine_hours_actual' => 'float',
    ];

    public const TYPES = [
        'minor' => 'Minor rework',
        'basic' => 'Basic rework',
        'major' => 'Major rework',
    ];

    public const LOCATION_IN_HOUSE = 'in_house';
    public const LOCATION_VENDOR = 'vendor';

    public function typeLabel(): string
    {
        return self::TYPES[$this->rework_type] ?? ($this->rework_type ? ucfirst(str_replace('_', ' ', $this->rework_type)) : '—');
    }

    public function isOpen(): bool
    {
        return !in_array($this->status, ['completed', 'failed', 'cancelled'], true);
    }

    public function ncr(): BelongsTo
    {
        return $this->belongsTo(ProductionNcr::class, 'ncr_id');
    }

    public function operation(): BelongsTo
    {
        return $this->belongsTo(ProductionOrderOperation::class, 'production_order_operation_id');
    }

    public function originalOrder(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class, 'original_production_order_id');
    }

    public function operations(): HasMany
    {
        return $this->hasMany(ProductionReworkOperation::class, 'rework_order_id');
    }

    public function mesOperation(): HasOne
    {
        return $this->hasOne(ProductionOrderOperation::class, 'rework_order_id');
    }

    public function mesScheduleOperation(): HasOne
    {
        return $this->hasOne(ProductionScheduleOperation::class, 'rework_order_id');
    }

    public function issues(): HasMany
    {
        return $this->hasMany(ProductionOrderIssue::class, 'rework_order_id');
    }

    public function requisitionSlips(): HasMany
    {
        return $this->hasMany(ProductionRequisitionSlip::class, 'rework_order_id');
    }

    public function materialConsumptions(): HasMany
    {
        return $this->hasMany(ProductionOrderMaterialExtra::class, 'rework_order_id')->orderByDesc('recorded_at')->orderByDesc('id');
    }

    public function getMaterialCostAttribute(): float
    {
        return (float) ($this->attributes['material_consumed_cost'] ?? 0.0);
    }

    public function getIssuedMaterialCostAttribute(): float
    {
        $issues = $this->relationLoaded('issues')
            ? $this->issues
            : $this->issues()->with(['product', 'batches.stockTransaction'])->get();

        return (float) $issues->sum(fn($issue) => $issue->total_cost);
    }

    /**
     * Format decimal hours to clock-based HH.MM hours display (e.g. 0.75 hrs [45 mins] => "0.45 hrs")
     */
    public function getFormattedLaborHoursAttribute(): string
    {
        $totalMins = (int) round(((float) $this->labor_hours_actual) * 60);
        $h = intdiv($totalMins, 60);
        $m = $totalMins % 60;

        return sprintf('%d.%02d hrs', $h, $m);
    }

    /**
     * Format decimal hours to clock-based HH.MM hours display (e.g. 0.75 hrs [45 mins] => "0.45 hrs")
     */
    public function getFormattedMachineHoursAttribute(): string
    {
        $totalMins = (int) round(((float) $this->machine_hours_actual) * 60);
        $h = intdiv($totalMins, 60);
        $m = $totalMins % 60;

        return sprintf('%d.%02d hrs', $h, $m);
    }
}
