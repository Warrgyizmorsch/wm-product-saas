<?php

namespace App\Domains\Purchase\Models;

use App\Core\Database\BaseModel;
use App\Domains\Inventory\Models\Vendor;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** One vendor's scorecard for one month (VCI PDF 5.1, PUR-03). Worked out by VendorRatingService. */
class VendorRating extends BaseModel
{
    protected $table = 'vendor_ratings';

    protected $fillable = [
        'tenant_id', 'vendor_id', 'period_month', 'run_type', 'run_key', 'period_start', 'period_end',
        'received_qty', 'accepted_qty', 'deliveries', 'deliveries_on_time', 'rejected_deliveries',
        'documents_required', 'documents_received',
        'quality_score', 'delivery_score', 'price_score', 'documents_score', 'total_score', 'grade',
        'details', 'calculated_at', 'calculated_by',
    ];

    protected $casts = [
        'period_month' => 'date',
        'period_start' => 'date',
        'period_end' => 'date',
        'received_qty' => 'float',
        'accepted_qty' => 'float',
        'quality_score' => 'float',
        'delivery_score' => 'float',
        'price_score' => 'float',
        'documents_score' => 'float',
        'total_score' => 'float',
        'details' => 'array',
        'calculated_at' => 'datetime',
    ];

    /** The vendor's name as it was when the snapshot was taken. */
    public function getVendorNameAttribute(): string
    {
        return ($this->details['vendor_name'] ?? null) ?: ($this->vendor?->name ?? '');
    }

    public function vendor(): BelongsTo { return $this->belongsTo(Vendor::class, 'vendor_id'); }
    public function capa(): HasOne { return $this->hasOne(VendorCapa::class, 'vendor_rating_id'); }

    public const TYPE_MONTHLY = 'monthly';
    public const TYPE_RERUN = 'rerun';
    public const TYPE_INTERIM = 'interim';

    /** Month-end card, later run of a finished month, or run of a month still going on. */
    public function typeLabel(): string
    {
        return match ($this->run_type) {
            self::TYPE_INTERIM => 'Interim run',
            self::TYPE_RERUN => 'Re-run',
            default => 'Month-end card',
        };
    }

    public function gradeBadge(): string
    {
        return match ($this->grade) {
            'A' => 'success',
            'B' => 'warning',
            default => 'danger',
        };
    }
}
