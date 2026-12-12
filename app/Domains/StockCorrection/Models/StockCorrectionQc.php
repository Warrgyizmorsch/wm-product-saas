<?php

namespace App\Domains\StockCorrection\Models;

use App\Core\Database\BaseModel;
use App\Domains\Production\Models\ProductionQualityInspection;
use App\Domains\Production\Models\ProductionQualityPlan;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** P2-04 — the QC plan chosen for a stage of a stock correction (before / after approval) and the inspection made from it. */
class StockCorrectionQc extends BaseModel
{
    public const STAGE_BEFORE = 'before';

    public const STAGE_AFTER = 'after';

    protected $table = 'stock_correction_qc';

    protected $fillable = ['tenant_id', 'stock_correction_id', 'stage', 'quality_plan_id', 'inspection_id'];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(ProductionQualityPlan::class, 'quality_plan_id')->withTrashed();
    }

    public function inspection(): BelongsTo
    {
        return $this->belongsTo(ProductionQualityInspection::class, 'inspection_id')->withTrashed();
    }

    /** pending (no inspection / not yet performed), passed or failed — read from the existing QC inspection. */
    public function state(): string
    {
        $i = $this->inspection;
        if (! $i || $i->status === 'draft') {
            return 'pending';
        }

        return $i->result === 'failed' ? 'failed' : 'passed';
    }
}
