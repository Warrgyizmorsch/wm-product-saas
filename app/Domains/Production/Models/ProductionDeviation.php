<?php

namespace App\Domains\Production\Models;

use App\Core\Database\BaseModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * QU-06 (docs/quality_rework_scrap_map_2026-12-01.md §8): a deviation waiver for one QC plan, valid from a start date to
 * an expiry date, with a details text. Draft (editable, deletable) → finalized with the e-signature (W-2). An NCR can be
 * decided "use as is" only with a valid waiver (W-1); a waiver used by an NCR can no longer be deleted.
 */
class ProductionDeviation extends BaseModel
{
    use HasFactory, SoftDeletes;

    protected $table = 'production_deviations';

    public const STATUS_DRAFT = 'draft';
    public const STATUS_FINALIZED = 'approved';

    protected $fillable = [
        'tenant_id',
        'deviation_number',
        'quality_plan_id',
        'description',
        'start_date',
        'expiration_date',
        'status',
        'approved_by',
        'approved_at',
        'esignature',
    ];

    protected $casts = [
        'start_date'      => 'date',
        'expiration_date' => 'date',
        'approved_at'     => 'datetime',
    ];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(ProductionQualityPlan::class, 'quality_plan_id')->withTrashed();
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function decisions(): HasMany
    {
        return $this->hasMany(ProductionNcrDecision::class, 'deviation_id');
    }

    public function isFinalized(): bool
    {
        return $this->status === self::STATUS_FINALIZED;
    }

    /** W-1 (date part): finalized and today within start … expiry */
    public function isValidToday(): bool
    {
        $today = now()->startOfDay();

        return $this->isFinalized()
            && $this->start_date && $this->expiration_date
            && $this->start_date->lte($today) && $this->expiration_date->gte($today);
    }

    public function stateLabel(): string
    {
        if (!$this->isFinalized()) {
            return 'Draft';
        }
        if ($this->expiration_date && $this->expiration_date->lt(now()->startOfDay())) {
            return 'Expired';
        }
        if ($this->start_date && $this->start_date->gt(now()->startOfDay())) {
            return 'Not started';
        }

        return 'Valid';
    }
}
