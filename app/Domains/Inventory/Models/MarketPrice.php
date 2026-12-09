<?php

namespace App\Domains\Inventory\Models;

use App\Core\Database\BaseModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The market price of one joint product for one week (per MT). Only an approved price is used for cost allocation. */
class MarketPrice extends BaseModel
{
    protected $table = 'product_market_prices';

    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'tenant_id', 'company_id', 'branch_id', 'product_id', 'week_start', 'price', 'status', 'remarks',
        'entered_by', 'approved_by', 'approved_at',
    ];

    protected $casts = [
        'week_start' => 'date',
        'price' => 'float',
        'approved_at' => 'datetime',
    ];

    public function product(): BelongsTo { return $this->belongsTo(Product::class, 'product_id')->withTrashed(); }
    public function enteredBy(): BelongsTo { return $this->belongsTo(User::class, 'entered_by'); }
    public function approvedBy(): BelongsTo { return $this->belongsTo(User::class, 'approved_by'); }

    public function statusBadge(): string
    {
        return match ($this->status) {
            self::STATUS_APPROVED => 'success',
            self::STATUS_REJECTED => 'danger',
            default => 'warning',
        };
    }
}
