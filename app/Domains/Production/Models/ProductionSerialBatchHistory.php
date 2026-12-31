<?php

namespace App\Domains\Production\Models;

use App\Core\Database\BaseModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductionSerialBatchHistory extends BaseModel
{
    protected $table = 'production_serial_batch_histories';

    public const REASON_AUTO_CREATE = 'auto_create';
    public const REASON_MERGE       = 'merge';
    public const REASON_SPLIT       = 'split';
    public const REASON_SWAP        = 'swap';

    protected $fillable = [
        'tenant_id',
        'production_order_id',
        'production_order_operation_id',
        'production_serial_number_id',
        'from_batch_id',
        'to_batch_id',
        'quantity',
        'reason',
        'moved_by',
        'moved_at',
        'remarks',
    ];

    protected $casts = [
        'quantity' => 'decimal:4',
        'moved_at' => 'datetime',
    ];

    public function serial(): BelongsTo
    {
        return $this->belongsTo(ProductionSerialNumber::class, 'production_serial_number_id');
    }

    public function fromBatch(): BelongsTo
    {
        return $this->belongsTo(ProductionBatch::class, 'from_batch_id');
    }

    public function toBatch(): BelongsTo
    {
        return $this->belongsTo(ProductionBatch::class, 'to_batch_id');
    }

    public function mover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'moved_by');
    }
}
