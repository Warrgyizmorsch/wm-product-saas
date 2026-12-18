<?php

namespace App\Domains\QC\Models;

use App\Core\Database\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QcLogValue extends BaseModel
{
    protected $table = 'qc_log_values';

    protected $fillable = [
        'tenant_id',
        'qc_log_row_id',
        'qc_parameter_id',
        'value',
        'is_passed',
    ];

    protected $casts = [
        'is_passed' => 'boolean',
    ];

    public function row(): BelongsTo
    {
        return $this->belongsTo(QcLogRow::class, 'qc_log_row_id');
    }

    public function parameter(): BelongsTo
    {
        return $this->belongsTo(QcParameter::class, 'qc_parameter_id');
    }
}
