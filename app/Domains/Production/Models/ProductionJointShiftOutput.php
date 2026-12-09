<?php

namespace App\Domains\Production\Models;

use App\Core\Database\BaseModel;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\Tank;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The quantity of one product made in one shift, with the batch it was added to and the tank it went into. */
class ProductionJointShiftOutput extends BaseModel
{
    protected $table = 'production_joint_shift_outputs';

    protected $fillable = ['tenant_id', 'shift_log_id', 'production_order_id', 'product_id', 'quantity', 'tank_id', 'production_batch_id', 'receipt_id'];

    protected $casts = ['quantity' => 'float'];

    public function shiftLog(): BelongsTo
    {
        return $this->belongsTo(ProductionJointShiftLog::class, 'shift_log_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function tank(): BelongsTo
    {
        return $this->belongsTo(Tank::class, 'tank_id')->withoutGlobalScopes();
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(ProductionBatch::class, 'production_batch_id');
    }
}
