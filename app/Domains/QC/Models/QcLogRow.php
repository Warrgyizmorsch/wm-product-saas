<?php

namespace App\Domains\QC\Models;

use App\Core\Database\BaseModel;
use App\Domains\Production\Models\ProductionShift;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class QcLogRow extends BaseModel
{
    protected $table = 'qc_log_rows';

    protected $fillable = [
        'tenant_id',
        'qc_log_id',
        'row_order',
        'slot_label',
        'shift_id',
        'remarks',
    ];

    protected $casts = [
        'row_order' => 'integer',
    ];

    public function log(): BelongsTo
    {
        return $this->belongsTo(QcLog::class, 'qc_log_id');
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(ProductionShift::class, 'shift_id');
    }

    public function values(): HasMany
    {
        return $this->hasMany(QcLogValue::class, 'qc_log_row_id');
    }
}
