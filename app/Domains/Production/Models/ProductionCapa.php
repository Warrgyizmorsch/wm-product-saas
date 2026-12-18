<?php

namespace App\Domains\Production\Models;

use App\Core\Database\BaseModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class ProductionCapa extends BaseModel
{
    use HasFactory, SoftDeletes;

    protected $table = 'production_capas';

    public const STATUS_OPEN   = 'open';
    public const STATUS_FILLED = 'filled';
    public const STATUS_CLOSED = 'closed';

    public const OUTCOMES = [
        'misleading' => 'NCR was wrong / misleading (no action)',
        'no_action'  => 'Record only (no rework / scrap)',
        'rework'     => 'Needs rework',
        'scrap'      => 'Needs scrap',
        'use_as_is'  => 'Use as is (waiver)',
    ];

    protected $fillable = [
        'tenant_id',
        'capa_number',
        'ncr_id',
        'raised_by', // QU-04 C-4: who raised it (owner and target date are no longer asked)
        'filled_by',
        'filled_at',
        'status',
        'root_cause_category',
        'rca_analysis_json',
        'corrective_action',
        'preventive_action',
        'action_owner_id',
        'target_date',
        'verification_notes',
        'effectiveness_review',
        'disposition_outcome',
        'disposition_notes',
        'esignature_closed',
        'closed_at',
        'closed_by',
    ];

    protected $casts = [
        'rca_analysis_json' => 'array',
        'target_date'       => 'date',
        'filled_at'         => 'datetime',
        'closed_at'         => 'datetime',
    ];

    public function ncr(): BelongsTo
    {
        return $this->belongsTo(ProductionNcr::class, 'ncr_id');
    }

    public function raiser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'raised_by');
    }

    public function filler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'filled_by');
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN;
    }

    public function isFilled(): bool
    {
        return $this->status === self::STATUS_FILLED;
    }

    public function isClosed(): bool
    {
        return $this->status === self::STATUS_CLOSED;
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_OPEN   => 'Open / Raised',
            self::STATUS_FILLED => 'Filled (Pending Sign-Off)',
            self::STATUS_CLOSED => 'Signed & Completed',
            default             => ucfirst((string) $this->status),
        };
    }

    public function outcomeLabel(): ?string
    {
        return $this->disposition_outcome ? (self::OUTCOMES[$this->disposition_outcome] ?? ucfirst(str_replace('_', ' ', $this->disposition_outcome))) : null;
    }

    /** QU-04: the 5 Whys recorded on the CAPA */
    public function fiveWhys(): array
    {
        return array_values(array_filter((array) (($this->rca_analysis_json ?? [])['five_whys'] ?? []), fn ($v) => trim((string) $v) !== ''));
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'action_owner_id');
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}
