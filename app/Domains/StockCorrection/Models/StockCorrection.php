<?php

namespace App\Domains\StockCorrection\Models;

use App\Core\Database\BaseModel;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\Warehouse;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** P2-04 — a request to move stock between products (product correction A to B, or repack inside one family). */
class StockCorrection extends BaseModel
{
    use SoftDeletes, BelongsToCompany, BelongsToBranch;

    public const TYPE_PRODUCT = 'product';

    public const TYPE_REPACK = 'repack';

    public const SOURCE_PRODUCTION_ORDER = 'production_order';

    public const SOURCE_PURCHASE_ORDER = 'purchase_order';

    public const SOURCE_SALES_ORDER = 'sales_order';

    public const SOURCE_PLANT_LOG = 'plant_log';

    public const SOURCE_VENDOR_BILL = 'vendor_bill';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_BLOCKED = 'blocked';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_SCRAPPED = 'scrapped';

    public const STATUS_CANCELLED = 'cancelled';

    protected $table = 'stock_corrections';

    protected $fillable = [
        'tenant_id', 'company_id', 'branch_id', 'correction_number', 'type', 'status', 'source_type', 'source_id',
        'from_product_id', 'to_product_id', 'warehouse_id', 'from_quantity', 'to_quantity', 'quantity_kg', 'extra_cost',
        'reason', 'process_required', 'process_description', 'process_status', 'requested_by', 'submitted_at',
        'decided_by', 'decided_at', 'decision_note', 'completed_by', 'completed_at',
        'stock_out_transaction_id', 'stock_in_transaction_id',
    ];

    protected $casts = [
        'from_quantity' => 'float',
        'to_quantity' => 'float',
        'quantity_kg' => 'float',
        'extra_cost' => 'float',
        'process_required' => 'boolean',
        'submitted_at' => 'datetime',
        'decided_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function fromProduct(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'from_product_id');
    }

    public function toProduct(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'to_product_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function qcStages(): HasMany
    {
        return $this->hasMany(StockCorrectionQc::class, 'stock_correction_id');
    }

    public function processLogs(): HasMany
    {
        return $this->hasMany(StockCorrectionProcessLog::class, 'stock_correction_id')->orderBy('id');
    }

    public function isRepack(): bool
    {
        return $this->type === self::TYPE_REPACK;
    }

    /** Draft or rejected: the request can still be edited and (re)sent. */
    public function isEditable(): bool
    {
        return in_array($this->status, [self::STATUS_DRAFT, self::STATUS_REJECTED], true);
    }

    public function isFinished(): bool
    {
        return in_array($this->status, [self::STATUS_COMPLETED, self::STATUS_SCRAPPED, self::STATUS_CANCELLED], true);
    }
}
