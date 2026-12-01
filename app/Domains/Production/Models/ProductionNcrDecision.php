<?php

namespace App\Domains\Production\Models;

use App\Core\Database\BaseModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * QU-05 (docs/quality_rework_scrap_map_2026-12-01.md §8): one decision taken on an NCR for part (or all) of its units —
 * rework, scrap or use as is (QU-06, with a deviation waiver). A failed rework marks its decision `failed`: the units are
 * back on the NCR, to be decided again.
 */
class ProductionNcrDecision extends BaseModel
{
    protected $table = 'production_ncr_decisions';

    public const REWORK = 'rework';
    public const SCRAP = 'scrap';
    public const USE_AS_IS = 'use_as_is';

    public const STATUS_ACTIVE = 'active';
    public const STATUS_FAILED = 'failed';

    public const LABELS = [
        self::REWORK => 'Rework',
        self::SCRAP => 'Scrap',
        self::USE_AS_IS => 'Use as is',
    ];

    protected $fillable = [
        'tenant_id',
        'ncr_id',
        'decision',
        'quantity',
        'status',
        'rework_order_id',
        'order_scrap_id',
        'deviation_id',
        'reason',
        'decided_by',
        'decided_at',
    ];

    protected $casts = [
        'quantity' => 'decimal:4',
        'decided_at' => 'datetime',
    ];

    public function label(): string
    {
        return self::LABELS[$this->decision] ?? ucfirst((string) $this->decision);
    }

    public function ncr(): BelongsTo
    {
        return $this->belongsTo(ProductionNcr::class, 'ncr_id');
    }

    public function reworkOrder(): BelongsTo
    {
        return $this->belongsTo(ProductionReworkOrder::class, 'rework_order_id');
    }

    public function orderScrap(): BelongsTo
    {
        return $this->belongsTo(ProductionOrderScrap::class, 'order_scrap_id');
    }

    public function deviation(): BelongsTo
    {
        return $this->belongsTo(ProductionDeviation::class, 'deviation_id')->withTrashed();
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
