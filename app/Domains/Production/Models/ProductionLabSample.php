<?php

namespace App\Domains\Production\Models;

use App\Core\Database\BaseModel;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\Tank;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** A laboratory sample (PDF 6.4, LIMS): in-process (a quantity of a running batch) or release (the batch the CoA is for). */
class ProductionLabSample extends BaseModel
{
    protected $table = 'production_lab_samples';

    public const TYPE_IN_PROCESS = 'in_process';
    public const TYPE_RELEASE    = 'release';

    protected $fillable = [
        'tenant_id', 'sample_number', 'sample_type', 'product_id', 'quality_plan_id', 'production_order_id', 'production_batch_id', 'tank_id',
        'machine_id', 'quantity_mt', 'sampled_at', 'sampled_by', 'retain_until', 'status', 'result', 'tested_at', 'tested_by', 'action',
        'disposition', 'remarks',
    ];

    protected $casts = [
        'quantity_mt' => 'float',
        'sampled_at'  => 'datetime',
        'tested_at'   => 'datetime',
        'retain_until' => 'date',
    ];

    public function product(): BelongsTo { return $this->belongsTo(Product::class, 'product_id'); }
    public function batch(): BelongsTo { return $this->belongsTo(ProductionBatch::class, 'production_batch_id'); }
    public function tank(): BelongsTo { return $this->belongsTo(Tank::class, 'tank_id')->withoutGlobalScopes(); }
    public function machine(): BelongsTo { return $this->belongsTo(Machine::class, 'machine_id'); }
    public function plan(): BelongsTo { return $this->belongsTo(ProductionQualityPlan::class, 'quality_plan_id')->withTrashed(); }
    public function sampler(): BelongsTo { return $this->belongsTo(User::class, 'sampled_by'); }
    public function tester(): BelongsTo { return $this->belongsTo(User::class, 'tested_by'); }
    public function results(): HasMany { return $this->hasMany(ProductionLabSampleResult::class, 'sample_id')->orderBy('id'); }
    public function coa(): HasOne { return $this->hasOne(ProductionCoa::class, 'sample_id'); }
}
