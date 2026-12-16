<?php

namespace App\Domains\Production\Models;

use App\Core\Database\BaseModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductionOperationTimeLog extends BaseModel
{
    protected $table = 'production_operation_time_logs';

    // ─── Event Type Constants ─────────────────────────────────────────────────

    public const EVENT_STARTED          = 'started';
    public const EVENT_PAUSED           = 'paused';
    public const EVENT_AUTO_PAUSED      = 'auto_paused';
    public const EVENT_RESUMED          = 'resumed';
    public const EVENT_PROGRESS_LOGGED  = 'progress_logged';
    public const EVENT_OVERTIME_ENABLED = 'overtime_enabled';
    public const EVENT_COMPLETED        = 'completed';
    public const EVENT_MANUAL_PAUSE     = 'manual_pause';
    public const EVENT_MANUAL_RESUME    = 'manual_resume';

    public const EVENT_TYPES = [
        self::EVENT_STARTED,
        self::EVENT_PAUSED,
        self::EVENT_AUTO_PAUSED,
        self::EVENT_RESUMED,
        self::EVENT_PROGRESS_LOGGED,
        self::EVENT_OVERTIME_ENABLED,
        self::EVENT_COMPLETED,
        self::EVENT_MANUAL_PAUSE,
        self::EVENT_MANUAL_RESUME,
    ];

    // ─── Source Category Constants ────────────────────────────────────────────

    public const SOURCE_USER_ACTION  = 'user_action';
    public const SOURCE_SYSTEM_AUTO  = 'system_auto';
    public const SOURCE_MANUAL_ENTRY = 'manual_entry';

    public const SOURCE_CATEGORIES = [
        self::SOURCE_USER_ACTION,
        self::SOURCE_SYSTEM_AUTO,
        self::SOURCE_MANUAL_ENTRY,
    ];

    protected $fillable = [
        'root_log_id',
        'parent_log_id',
        'superseded_by_log_id',
        'tenant_id',
        'production_order_id',
        'production_order_operation_id',
        'production_schedule_operation_id',
        'production_wip_id',
        'machine_id',
        'operator_id',
        'shift_id',
        'event_type',
        'source_category',
        'occurred_at',
        'previous_occurred_at',
        'logged_at',
        'duration_seconds',
        'quantity_produced',
        'is_overtime',
        'remarks',
        'created_by',
        'is_active',
    ];

    protected $casts = [
        'root_log_id'                      => 'integer',
        'parent_log_id'                    => 'integer',
        'superseded_by_log_id'             => 'integer',
        'tenant_id'                        => 'integer',
        'production_order_id'              => 'integer',
        'production_order_operation_id'    => 'integer',
        'production_schedule_operation_id' => 'integer',
        'production_wip_id'                => 'integer',
        'machine_id'                       => 'integer',
        'operator_id'                      => 'integer',
        'shift_id'                         => 'integer',
        'occurred_at'                      => 'datetime',
        'previous_occurred_at'             => 'datetime',
        'logged_at'                        => 'datetime',
        'duration_seconds'                 => 'integer',
        'quantity_produced'                => 'float',
        'is_overtime'                      => 'boolean',
        'created_by'                       => 'integer',
        'is_active'                        => 'boolean',
    ];

    // ─── Relationships ────────────────────────────────────────────────────────

    public function order(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class, 'production_order_id');
    }

    public function rootLog(): BelongsTo
    {
        return $this->belongsTo(self::class, 'root_log_id');
    }

    public function parentLog(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_log_id');
    }

    public function supersededBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'superseded_by_log_id');
    }

    public function orderOperation(): BelongsTo
    {
        return $this->belongsTo(ProductionOrderOperation::class, 'production_order_operation_id');
    }

    public function scheduleOperation(): BelongsTo
    {
        return $this->belongsTo(ProductionScheduleOperation::class, 'production_schedule_operation_id');
    }

    public function wip(): BelongsTo
    {
        return $this->belongsTo(ProductionWip::class, 'production_wip_id');
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(ProductionShift::class, 'shift_id');
    }

    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class, 'machine_id');
    }

    public function operator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'operator_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    // ─── Scopes ───────────────────────────────────────────────────────────────

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
