<?php

namespace App\Domains\Production\Models;

use App\Core\Database\BaseModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductionMachineDowntime extends BaseModel
{
    use HasFactory;

    /**
     * Categories that represent an operation/PO-level pause rather than a physical
     * machine outage. 'Operator Pause' is always operation-scoped; the others are
     * operation-scoped when attached to a production_order_operation_id.
     */
    public const OPERATION_PAUSE_CATEGORIES = [
        'operator pause',
        'operator shortage',
        'material shortage',
        'quality hold',
        'engineering hold',
    ];

    /**
     * PX-10: opening / closing a machine-blocking downtime changes the readiness of the operations planned on that machine.
     */
    protected static function booted(): void
    {
        $refresh = function (self $downtime, bool $force = false) {
            if ($downtime->machine_id && ($force || $downtime->blocksMachine())) {
                app(\App\Domains\Production\Services\ProductionReadinessRefresher::class)
                    ->forMachine((int) $downtime->tenant_id, (int) $downtime->machine_id);
            }
        };
        static::saved(fn (self $downtime) => $refresh(
            $downtime,
            $downtime->wasChanged('category') || $downtime->wasChanged('production_order_operation_id')
        ));
        static::deleted(fn (self $downtime) => $refresh($downtime));
    }

    protected $table = 'production_machine_downtimes';

    public const STATUS_OPEN   = 'open';
    public const STATUS_CLOSED = 'closed';

    protected $fillable = [
        'tenant_id',
        'machine_id',
        'work_center_id',
        'production_order_id',
        'production_order_operation_id',
        'reason',
        'category',
        'start_time',
        'end_time',
        'duration_minutes',
        'created_by',
        'approved_by',
        'remarks',
        'status',
    ];

    protected $casts = [
        'start_time'       => 'datetime',
        'end_time'         => 'datetime',
        'duration_minutes' => 'decimal:2',
    ];

    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class, 'machine_id');
    }

    public function workCenter(): BelongsTo
    {
        return $this->belongsTo(WorkCenter::class, 'work_center_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class, 'production_order_id');
    }

    public function operation(): BelongsTo
    {
        return $this->belongsTo(ProductionOrderOperation::class, 'production_order_operation_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function workOrderLogs(): HasMany
    {
        return $this->hasMany(ProductionMaintenanceWorkOrderLog::class, 'downtime_id');
    }

    public function isOperationPause(): bool
    {
        $category = strtolower(trim((string) $this->category));
        if ($category === 'operator pause') {
            return true;
        }

        return $this->production_order_operation_id !== null
            && in_array($category, self::OPERATION_PAUSE_CATEGORIES, true);
    }

    public function blocksMachine(): bool
    {
        return !$this->isOperationPause();
    }

    public function scopeBlockingMachine(Builder $query): void
    {
        $placeholders = implode(', ', array_fill(0, count(self::OPERATION_PAUSE_CATEGORIES), '?'));

        $query->where(function (Builder $q) use ($placeholders) {
            $q->where(function (Builder $inner) {
                $inner->whereNull('production_order_operation_id')
                    ->whereRaw("LOWER(TRIM(COALESCE(category, ''))) != ?", ['operator pause']);
            })->orWhereRaw(
                "LOWER(TRIM(COALESCE(category, ''))) NOT IN ({$placeholders})",
                self::OPERATION_PAUSE_CATEGORIES
            );
        });
    }

    public function scopeOperationPauses(Builder $query): void
    {
        $placeholders = implode(', ', array_fill(0, count(self::OPERATION_PAUSE_CATEGORIES), '?'));

        $query->where(function (Builder $q) use ($placeholders) {
            $q->whereRaw("LOWER(TRIM(COALESCE(category, ''))) = ?", ['operator pause'])
                ->orWhere(function (Builder $inner) use ($placeholders) {
                    $inner->whereNotNull('production_order_operation_id')
                        ->whereRaw(
                            "LOWER(TRIM(COALESCE(category, ''))) IN ({$placeholders})",
                            self::OPERATION_PAUSE_CATEGORIES
                        );
                });
        });
    }
}
