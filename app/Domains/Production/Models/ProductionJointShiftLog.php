<?php

namespace App\Domains\Production\Models;

use App\Core\Database\BaseModel;
use App\Domains\Inventory\Models\Tank;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One shift of a joint run (PDF 6.2): the charge drawn from a tank, the water and the loss; outputs + water + loss = charge. */
class ProductionJointShiftLog extends BaseModel
{
    protected $table = 'production_joint_shift_logs';

    protected $fillable = [
        'tenant_id', 'production_order_id', 'shift_date', 'shift_id', 'shift_code', 'tank_id', 'lot_reference', 'issue_id', 'charge_qty',
        'water_qty', 'loss_qty', 'output_posted_at', 'remarks', 'logged_by',
    ];

    protected $casts = [
        'shift_date' => 'date',
        'output_posted_at' => 'datetime',
        'charge_qty' => 'float',
        'water_qty'  => 'float',
        'loss_qty'   => 'float',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class, 'production_order_id');
    }

    public function tank(): BelongsTo
    {
        return $this->belongsTo(Tank::class, 'tank_id')->withoutGlobalScopes();
    }

    public function outputs(): HasMany
    {
        return $this->hasMany(ProductionJointShiftOutput::class, 'shift_log_id');
    }

    public function loggedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'logged_by');
    }
}
