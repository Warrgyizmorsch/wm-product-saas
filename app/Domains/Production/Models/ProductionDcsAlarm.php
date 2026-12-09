<?php

namespace App\Domains\Production\Models;

use App\Core\Database\BaseModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A DCS alarm event (PDF 6.3: TI-201 high alarm at 372 C for 2 minutes on 21 Oct 03:20). It is written to the production event log and
 * shown in the alarm list, but it never changes a posted quantity.
 */
class ProductionDcsAlarm extends BaseModel
{
    protected $table = 'production_dcs_alarms';

    protected $fillable = [
        'tenant_id', 'tag_id', 'production_order_id', 'run_reference', 'alarm_at', 'duration_minutes', 'alarm_type', 'value', 'limit_value',
        'severity', 'remarks', 'event_timeline_id', 'entered_by', 'acknowledged_by', 'acknowledged_at',
    ];

    protected $casts = [
        'alarm_at'        => 'datetime',
        'acknowledged_at' => 'datetime',
        'value'           => 'float',
        'limit_value'     => 'float',
    ];

    public function tag(): BelongsTo
    {
        return $this->belongsTo(ProductionDcsTag::class, 'tag_id');
    }

    public function acknowledgedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }
}
