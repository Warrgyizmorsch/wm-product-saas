<?php

namespace App\Domains\Production\Models;

use App\Core\Database\BaseModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One hourly DCS value of one tag. quality: good | bad (record missing, value null) | substituted (filled in, needs supervisor approval). */
class ProductionDcsReading extends BaseModel
{
    protected $table = 'production_dcs_readings';

    public const QUALITY_GOOD        = 'good';
    public const QUALITY_BAD         = 'bad';
    public const QUALITY_SUBSTITUTED = 'substituted';

    public const QUALITIES = [self::QUALITY_GOOD, self::QUALITY_BAD, self::QUALITY_SUBSTITUTED];

    /** Reason codes offered when a gap is filled (PDF 6.3 uses COMM-LOSS). */
    public const REASON_CODES = [
        'COMM-LOSS'   => 'Communication loss (DCS to ERP link)',
        'SENSOR-FAIL' => 'Sensor or transmitter failure',
        'CAL-WORK'    => 'Instrument under calibration or maintenance',
        'OTHER'       => 'Other (explain in remarks)',
    ];

    protected $fillable = [
        'tenant_id', 'tag_id', 'production_order_id', 'run_reference', 'reading_at', 'value', 'quality', 'source', 'original_quality',
        'reason_code', 'remarks', 'entered_by', 'approved_by', 'approved_at',
    ];

    protected $casts = [
        'reading_at'  => 'datetime',
        'approved_at' => 'datetime',
        'value'       => 'float',
    ];

    public function tag(): BelongsTo
    {
        return $this->belongsTo(ProductionDcsTag::class, 'tag_id');
    }

    public function enteredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'entered_by');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** A substituted value counts in the DCS totals only once a supervisor has approved it. */
    public function countsInTotals(): bool
    {
        return $this->value !== null
            && ($this->quality === self::QUALITY_GOOD || ($this->quality === self::QUALITY_SUBSTITUTED && $this->approved_at !== null));
    }

    public function isPendingApproval(): bool
    {
        return $this->quality === self::QUALITY_SUBSTITUTED && $this->approved_at === null;
    }
}
