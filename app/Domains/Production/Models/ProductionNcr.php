<?php

namespace App\Domains\Production\Models;

use App\Core\Database\BaseModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class ProductionNcr extends BaseModel
{
    use HasFactory, SoftDeletes;

    protected $table = 'production_ncrs';

    protected $fillable = [
        'tenant_id',
        'ncr_number',
        'category',
        'source',
        'quantity',
        'status',
        'disposition_type',
        'quality_inspection_id',
        'production_order_id',
        'production_order_operation_id',
        'machine_id',
        'operator_id',
        'batch_id',
        'serial_number_id',
        'description',
        'esignature_closed',
        'closed_at',
        'closed_by',
    ];

    protected $casts = [
        'closed_at' => 'datetime',
        'quantity' => 'decimal:4',
    ];

    /** QU-03: where an NCR comes from — a failed operation QC record, final QC rejects, or raised by hand on a completed order */
    public const SOURCE_OPERATION_QC = 'operation_qc';
    public const SOURCE_FINAL_QC = 'final_qc';
    public const SOURCE_MANUAL = 'manual';
    /** QU-05 Q-2: units rejected on a subcontract receipt get an NCR too, decided on the NCR page */
    public const SOURCE_SUBCONTRACT_RECEIPT = 'subcontract_receipt';

    public const SOURCE_LABELS = [
        self::SOURCE_OPERATION_QC => 'Operation QC',
        self::SOURCE_FINAL_QC => 'Final QC',
        self::SOURCE_MANUAL => 'Manual',
        self::SOURCE_SUBCONTRACT_RECEIPT => 'Subcontract receipt',
    ];

    public function sourceLabel(): string
    {
        return self::SOURCE_LABELS[$this->source] ?? 'Other';
    }

    public function inspection(): BelongsTo
    {
        return $this->belongsTo(ProductionQualityInspection::class, 'quality_inspection_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class, 'production_order_id');
    }

    public function operation(): BelongsTo
    {
        return $this->belongsTo(ProductionOrderOperation::class, 'production_order_operation_id');
    }

    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class, 'machine_id');
    }

    public function operator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'operator_id');
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function reworkOrder(): HasOne
    {
        return $this->hasOne(ProductionReworkOrder::class, 'ncr_id');
    }

    /** QU-05: an NCR can be split over several rework orders */
    public function reworkOrders(): HasMany
    {
        return $this->hasMany(ProductionReworkOrder::class, 'ncr_id');
    }

    /** QU-05: what was decided on this NCR, part by part */
    public function decisions(): HasMany
    {
        return $this->hasMany(ProductionNcrDecision::class, 'ncr_id');
    }

    /** QU-04 C-1: one CAPA per NCR */
    public function capa(): HasOne
    {
        return $this->hasOne(ProductionCapa::class, 'ncr_id');
    }

    public function scrapDisposal(): HasOne
    {
        return $this->hasOne(ProductionScrapDisposal::class, 'ncr_id');
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(ProductionBatch::class, 'batch_id');
    }

    public function serialNumber(): BelongsTo
    {
        return $this->belongsTo(ProductionSerialNumber::class, 'serial_number_id');
    }
}
