<?php

namespace App\Domains\Production\Models;

use App\Core\Database\BaseModel;
use App\Domains\Inventory\Models\Product;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductionSerialNumber extends BaseModel
{
    use HasFactory;

    protected $table = 'production_serial_numbers';

    public const STATUS_PLANNED     = 'planned';
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_PRODUCED    = 'produced';
    public const STATUS_QC_PENDING  = 'qc_pending';
    public const STATUS_REWORK      = 'rework';
    public const STATUS_CONSUMED    = 'consumed';
    public const STATUS_PACKED      = 'packed';
    public const STATUS_SHIPPED     = 'shipped';
    public const STATUS_INSTALLED   = 'installed';
    public const STATUS_RETURNED    = 'returned';
    public const STATUS_SCRAPPED    = 'scrapped';
    public const STATUS_REWORKED    = 'reworked';

    protected $fillable = [
        'tenant_id',
        'production_order_id',
        'batch_id',
        'current_operation_id',
        'product_id',
        'serial_number',
        'quantity',
        'manufactured_at',
        'status',
        'barcode',
        'qr_code',
    ];

    protected $casts = [
        'quantity'        => 'decimal:4',
        'manufactured_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class, 'production_order_id');
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(ProductionBatch::class, 'batch_id');
    }

    public function currentOperation(): BelongsTo
    {
        return $this->belongsTo(ProductionOrderOperation::class, 'current_operation_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function batchHistories(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ProductionSerialBatchHistory::class, 'production_serial_number_id')->orderByDesc('moved_at')->orderByDesc('id');
    }
}
