<?php

namespace App\Domains\Production\Models;

use App\Core\Database\BaseModel;
use App\Domains\Inventory\Models\Product;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** The joint-product side of a production order of type joint: yield standard, run status, yield variance and its approval. */
class ProductionJointRun extends BaseModel
{
    protected $table = 'production_joint_runs';

    public const STATUS_PLANNED   = 'planned';
    public const STATUS_RUNNING   = 'running';
    public const STATUS_COMPLETED = 'completed';

    public const VARIANCE_NONE     = 'none';
    public const VARIANCE_PENDING  = 'pending';
    public const VARIANCE_APPROVED = 'approved';
    public const VARIANCE_REJECTED = 'rejected';

    protected $fillable = [
        'tenant_id', 'production_order_id', 'bom_id', 'run_reference', 'input_product_id', 'planned_input', 'standard_yields', 'status',
        'started_at', 'completed_at', 'variance_status', 'variance', 'abnormal_loss_qty', 'variance_requested_by', 'variance_decided_by',
        'variance_decided_at', 'variance_reason',
        'run_hours', 'material_cost', 'conversion_cost', 'conversion_breakdown', 'total_cost', 'avg_cost_per_mt', 'abnormal_loss_value',
        'allocation_method', 'costing_status', 'materials_journal_id', 'conversion_journal_id', 'output_journal_id', 'costed_at',
    ];

    protected $casts = [
        'run_hours'            => 'float',
        'material_cost'        => 'float',
        'conversion_cost'      => 'float',
        'conversion_breakdown' => 'array',
        'total_cost'           => 'float',
        'avg_cost_per_mt'      => 'float',
        'abnormal_loss_value'  => 'float',
        'costed_at'            => 'datetime',
        'planned_input'       => 'float',
        'abnormal_loss_qty'   => 'float',
        'standard_yields'     => 'array',
        'variance'            => 'array',
        'started_at'          => 'datetime',
        'completed_at'        => 'datetime',
        'variance_decided_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class, 'production_order_id');
    }

    public function inputProduct(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'input_product_id');
    }

    public function shiftLogs(): HasMany
    {
        return $this->hasMany(ProductionJointShiftLog::class, 'production_order_id', 'production_order_id');
    }
}
