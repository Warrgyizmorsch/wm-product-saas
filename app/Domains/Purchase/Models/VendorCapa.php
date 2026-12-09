<?php

namespace App\Domains\Purchase\Models;

use App\Core\Database\BaseModel;
use App\Domains\Inventory\Models\Vendor;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A corrective action record for a vendor whose monthly rating is below grade A (VCI PDF 5.1: "B, CAPA raised").
 * It is a record only: it changes nothing else. Not the production CAPA, which is raised from an NCR.
 */
class VendorCapa extends BaseModel
{
    protected $table = 'vendor_capas';

    protected $fillable = [
        'tenant_id', 'capa_number', 'vendor_id', 'vendor_rating_id', 'period_month', 'score', 'grade', 'reason',
        'root_cause', 'corrective_action', 'preventive_action', 'owner_id', 'target_date',
        'status', 'closing_remarks', 'closed_at', 'closed_by',
    ];

    protected $casts = [
        'period_month' => 'date',
        'target_date' => 'date',
        'score' => 'float',
        'closed_at' => 'datetime',
    ];

    public function vendor(): BelongsTo { return $this->belongsTo(Vendor::class, 'vendor_id'); }
    public function rating(): BelongsTo { return $this->belongsTo(VendorRating::class, 'vendor_rating_id'); }
    public function owner(): BelongsTo { return $this->belongsTo(User::class, 'owner_id'); }
    public function closer(): BelongsTo { return $this->belongsTo(User::class, 'closed_by'); }

    public function isOpen(): bool
    {
        return $this->status === 'open';
    }
}
