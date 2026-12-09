<?php

namespace App\Domains\Production\Models;

use App\Core\Database\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One reading of a lab sample against a quality plan parameter, with the limits it was judged by. */
class ProductionLabSampleResult extends BaseModel
{
    protected $table = 'production_lab_sample_results';

    protected $fillable = ['tenant_id', 'sample_id', 'parameter_id', 'parameter_name', 'label', 'value', 'spec_min', 'spec_max', 'outcome', 'calculated'];

    protected $casts = ['value' => 'float', 'spec_min' => 'float', 'spec_max' => 'float', 'calculated' => 'boolean'];

    public function sample(): BelongsTo { return $this->belongsTo(ProductionLabSample::class, 'sample_id'); }

    /** The specification as printed: "105-115", ">= 56", "<= 0.3". */
    public function specText(): string
    {
        $f = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.');
        if ($this->spec_min !== null && $this->spec_max !== null) {
            return $f($this->spec_min) . ' - ' . $f($this->spec_max);
        }
        if ($this->spec_min !== null) {
            return '>= ' . $f($this->spec_min);
        }
        if ($this->spec_max !== null) {
            return '<= ' . $f($this->spec_max);
        }

        return '-';
    }

    public function displayName(): string
    {
        return $this->parameter_name . ($this->label ? " ({$this->label})" : '');
    }
}
