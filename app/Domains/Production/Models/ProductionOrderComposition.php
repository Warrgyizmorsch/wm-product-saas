<?php

namespace App\Domains\Production\Models;

use App\Core\Database\BaseModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** P2-01 — one version (v1, v2 ...) of a one-time composition asked for a production order. */
class ProductionOrderComposition extends BaseModel
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const MODE_PERCENTAGE = 'percentage';

    public const MODE_MANUAL = 'manual';

    protected $table = 'production_order_compositions';

    protected $fillable = [
        'tenant_id', 'production_order_id', 'version', 'status', 'entry_mode', 'quantity', 'reason',
        'submitted_by', 'submitted_at', 'decided_by', 'decided_at', 'decision_note',
    ];

    protected $casts = [
        'quantity' => 'float',
        'submitted_at' => 'datetime',
        'decided_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class, 'production_order_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(ProductionOrderCompositionItem::class, 'composition_id')->orderBy('id');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isRejected(): bool
    {
        return $this->status === self::STATUS_REJECTED;
    }

    public function isApproved(): bool
    {
        return $this->status === self::STATUS_APPROVED;
    }
}
