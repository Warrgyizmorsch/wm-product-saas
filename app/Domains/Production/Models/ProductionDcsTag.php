<?php

namespace App\Domains\Production\Models;

use App\Core\Database\BaseModel;
use App\Domains\Inventory\Models\Product;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One DCS / SCADA instrument tag (PDF 6.3): FT-101 feed flow, TI-201 furnace outlet temperature, FT-205 pitch flow ...
 * The tag points at the instrument machine already loaded in Production, so calibration and maintenance stay on the machine.
 */
class ProductionDcsTag extends BaseModel
{
    protected $table = 'production_dcs_tags';

    public const PARAMETERS = [
        'feed_flow'    => 'Feed flow',
        'product_flow' => 'Product flow',
        'temperature'  => 'Temperature',
        'pressure'     => 'Pressure',
        'level'        => 'Tank level',
    ];

    protected $fillable = [
        'tenant_id', 'machine_id', 'product_id', 'code', 'name', 'parameter', 'unit', 'normal_min', 'normal_max', 'alarm_low',
        'alarm_high', 'is_flow', 'in_hourly_sheet', 'sort_order', 'correction_factor', 'correction_effective_from', 'erp_use', 'is_active',
    ];

    protected $casts = [
        'normal_min'                => 'float',
        'normal_max'                => 'float',
        'alarm_low'                 => 'float',
        'alarm_high'                => 'float',
        'correction_factor'         => 'float',
        'correction_effective_from' => 'date',
        'is_flow'                   => 'boolean',
        'in_hourly_sheet'           => 'boolean',
        'is_active'                 => 'boolean',
    ];

    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class, 'machine_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function readings(): HasMany
    {
        return $this->hasMany(ProductionDcsReading::class, 'tag_id');
    }

    public function parameterLabel(): string
    {
        return self::PARAMETERS[$this->parameter] ?? ucfirst(str_replace('_', ' ', (string) $this->parameter));
    }

    /** True when a value sits outside the normal band (the hourly sheet colours it; it never blocks the entry). */
    public function isOutsideNormal(?float $value): bool
    {
        if ($value === null) {
            return false;
        }
        if ($this->normal_min !== null && $value < $this->normal_min) {
            return true;
        }

        return $this->normal_max !== null && $value > $this->normal_max;
    }

    /** Calibration factor that applies on a date (1 before the effective date). */
    public function factorOn(\DateTimeInterface $at): float
    {
        if ($this->correction_effective_from === null || (float) $this->correction_factor === 1.0) {
            return 1.0;
        }

        return $at >= $this->correction_effective_from->copy()->startOfDay() ? (float) $this->correction_factor : 1.0;
    }
}
