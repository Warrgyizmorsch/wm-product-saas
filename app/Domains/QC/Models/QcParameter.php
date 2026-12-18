<?php

namespace App\Domains\QC\Models;

use App\Core\Database\BaseModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;

class QcParameter extends BaseModel
{
    use HasFactory, SoftDeletes;

    public const TYPE_RANGE = 'range';
    public const TYPE_PASS_FAIL = 'pass_fail';

    protected $table = 'qc_parameters';

    protected $fillable = [
        'tenant_id',
        'name',
        'type',
        'unit',
        'min_value',
        'max_value',
        'sort_order',
        'is_active',
    ];

    protected $casts = [
        'min_value' => 'float',
        'max_value' => 'float',
        'sort_order' => 'integer',
        'is_active' => 'boolean',
    ];

    public function isRange(): bool
    {
        return $this->type === self::TYPE_RANGE;
    }

    public function isPassFail(): bool
    {
        return $this->type === self::TYPE_PASS_FAIL;
    }

    /**
     * Evaluate a raw entered value against this parameter's Pass/Fail or Min-Max rule.
     */
    public function evaluateValue(?string $value): ?bool
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        $trimmed = trim($value);

        if ($this->isPassFail()) {
            if (strcasecmp($trimmed, 'Pass') === 0) {
                return true;
            }
            if (strcasecmp($trimmed, 'Fail') === 0) {
                return false;
            }

            return false;
        }

        if (! is_numeric($trimmed)) {
            return false;
        }

        $num = (float) $trimmed;
        if ($this->min_value !== null && $num < (float) $this->min_value) {
            return false;
        }
        if ($this->max_value !== null && $num > (float) $this->max_value) {
            return false;
        }

        return true;
    }

    public function rangeLabel(): string
    {
        if ($this->isPassFail()) {
            return 'Pass / Fail';
        }

        $min = $this->min_value !== null ? rtrim(rtrim(number_format((float) $this->min_value, 4, '.', ''), '0'), '.') : '—';
        $max = $this->max_value !== null ? rtrim(rtrim(number_format((float) $this->max_value, 4, '.', ''), '0'), '.') : '—';
        $unit = $this->unit ? " {$this->unit}" : '';

        return "{$min} – {$max}{$unit}";
    }
}
