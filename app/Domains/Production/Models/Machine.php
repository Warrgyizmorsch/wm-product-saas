<?php

namespace App\Domains\Production\Models;

use App\Core\Database\BaseModel;
use App\Domains\HRMS\Models\Asset;
use App\Models\Concerns\Loggable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Machine extends BaseModel
{
    use HasFactory, SoftDeletes, Loggable;

    /**
     * PX-10: a machine status change (inactive / under maintenance / active) changes the readiness of the operations planned on it.
     */
    protected static function booted(): void
    {
        // Plants no longer push readiness updates into removed routing/schedule caches.
    }

    protected $table = 'production_machines';

    // Q3: Defined status constants — no magic strings in application code
    public const STATUS_ACTIVE            = 'active';
    public const STATUS_INACTIVE          = 'inactive';
    public const STATUS_UNDER_MAINTENANCE = 'under_maintenance';
    public const STATUS_DECOMMISSIONED    = 'decommissioned';

    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_INACTIVE,
        self::STATUS_UNDER_MAINTENANCE,
        self::STATUS_DECOMMISSIONED,
    ];

    public const ENERGY_ELECTRICITY = 'electricity';
    public const ENERGY_PETROL      = 'petrol';
    public const ENERGY_DIESEL      = 'diesel';
    public const ENERGY_OTHERS      = 'others';

    public const ENERGY_SOURCES = [
        self::ENERGY_ELECTRICITY,
        self::ENERGY_PETROL,
        self::ENERGY_DIESEL,
        self::ENERGY_OTHERS,
    ];

    protected $fillable = [
        'tenant_id',
        'section_id',
        'default_warehouse_id',
        'asset_id',
        'name',
        'code',
        'machine_type',
        'manufacturer',
        'model_number',
        'capacity',
        'energy_source',
        'consumption_per_hour',
        'energy_rate_per_unit',
        'operating_cost_per_hour',
        'status',
        'installation_date',
        'maintenance_status', // A7: future maintenance module integration point
        'last_maintenance_date',
        'next_maintenance_due_date',
        'current_state',
        'current_state_reason',
    ];

    protected $casts = [
        'capacity'                  => 'float',
        'consumption_per_hour'      => 'float',
        'energy_rate_per_unit'      => 'float',
        'operating_cost_per_hour'   => 'float',
        'installation_date'         => 'date',
        'last_maintenance_date'     => 'date',
        'next_maintenance_due_date' => 'date',
    ];

    // ─── Relationships ────────────────────────────────────────────────────────

    public function defaultWarehouse(): BelongsTo
    {
        return $this->belongsTo(\App\Domains\Inventory\Models\Warehouse::class, 'default_warehouse_id');
    }

    public function dailyLogs(): HasMany
    {
        return $this->hasMany(PlantProductionLog::class, 'plant_id');
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(WorkCenterSection::class, 'section_id');
    }

    public function routingOperations(): HasMany
    {
        return $this->hasMany(RoutingOperation::class, 'machine_id');
    }

    /**
     * Operational Work Center derived through the assigned Section.
     * Returns null when the machine has no Section assignment.
     */
    public function workCenter(): \Illuminate\Database\Eloquent\Relations\HasOneThrough
    {
        return $this->hasOneThrough(
            WorkCenter::class,
            WorkCenterSection::class,
            'id',             // Foreign key on WorkCenterSection table
            'id',             // Foreign key on WorkCenter table
            'section_id',     // Local key on Machine table
            'work_center_id'  // Local key on WorkCenterSection table
        );
    }

    /**
     * The Fixed Asset accounting record this machine was capitalized from
     * (nullable — most machines are commissioned before/without a linked
     * asset, or the link is added retroactively via link-asset).
     */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'asset_id');
    }

    public function isLinkedToAsset(): bool
    {
        return $this->asset_id !== null;
    }

    public function operations(): HasMany
    {
        return $this->hasMany(RoutingOperation::class, 'machine_id');
    }

    public function pmSchedules(): HasMany
    {
        return $this->hasMany(ProductionPmSchedule::class, 'machine_id');
    }

    public function maintenanceWorkOrders(): HasMany
    {
        return $this->hasMany(ProductionMaintenanceWorkOrder::class, 'machine_id');
    }

    public function downtimes(): HasMany
    {
        return $this->hasMany(ProductionMachineDowntime::class, 'machine_id');
    }

    // ─── Status Helpers ───────────────────────────────────────────────────────

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function isInactive(): bool
    {
        return $this->status === self::STATUS_INACTIVE;
    }

    public function isUnderMaintenance(): bool
    {
        return $this->status === self::STATUS_UNDER_MAINTENANCE;
    }

    public function isDecommissioned(): bool
    {
        return $this->status === self::STATUS_DECOMMISSIONED;
    }

    public function isAvailable(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    // ─── Scopes ───────────────────────────────────────────────────────────────

    public function scopeActive(Builder $query): void
    {
        $query->where('status', self::STATUS_ACTIVE);
    }

    public function scopeForWorkCenter(Builder $query, int $workCenterId): void
    {
        $query->whereHas('section', fn (Builder $q) => $q->where('work_center_id', $workCenterId));
    }

    public function scopeForSection(Builder $query, int $sectionId): void
    {
        $query->where('section_id', $sectionId);
    }

    public function scopeAvailableForProduction(Builder $query): void
    {
        $query->whereIn('status', [self::STATUS_ACTIVE]);
    }

    // ─── Accessors ────────────────────────────────────────────────────────────

    public function getCapacityPerHourAttribute(): float
    {
        return (float) ($this->capacity ?? 0);
    }

    public function getPowerConsumptionKwAttribute(): float
    {
        return (float) ($this->consumption_per_hour ?? 0);
    }

    // ─── Operating cost (WC-08 / RT-IMPL-11) ──────────────────────────────────

    /**
     * The one rule for a machine's operating cost per hour, shared by the section calculation and routing:
     * the saved `operating_cost_per_hour` exactly as entered (the field the user edits in the machine form —
     * it may be above or below consumption × energy rate). Nothing is substituted when it is 0.
     * Also returns the info breakdown (base energy cost, additional cost, deductibles) and the explanation type;
     * those never change the final cost.
     *
     * @return array{base_energy_cost: float, entered_cost: float, additional_cost: float, deductibles: float,
     *               final_cost_per_hour: float, explanation_type: string}
     */
    public function operatingCostBreakdown(): array
    {
        $consumption = (float) ($this->consumption_per_hour ?? 0.0);
        $rate        = (float) ($this->energy_rate_per_unit ?? 0.0);
        $base        = round($consumption * $rate, 4);
        $entered     = (float) ($this->operating_cost_per_hour ?? 0.0);

        $additional = 0.0;
        $deductibles = 0.0;
        if ($entered > 0.0 && $base > 0.0) {
            if ($entered > $base) {
                $additional = round($entered - $base, 4);
                $type = 'additional';
            } elseif ($entered < $base) {
                $deductibles = round($base - $entered, 4);
                $type = 'deductible';
            } else {
                $type = 'matches';
            }
            $final = $entered;
        } elseif ($entered > 0.0) {
            $final = $entered;
            $type = 'flat';
        } else {
            $final = 0.0;
            $type = 'none';
        }

        return [
            'base_energy_cost'    => $base,
            'entered_cost'        => $entered,
            'additional_cost'     => $additional,
            'deductibles'         => $deductibles,
            'final_cost_per_hour' => (float) $final,
            'explanation_type'    => $type,
        ];
    }

    /** Final operating cost per hour (base currency) — see operatingCostBreakdown(). */
    public function finalOperatingCostPerHour(): float
    {
        return $this->operatingCostBreakdown()['final_cost_per_hour'];
    }
}
