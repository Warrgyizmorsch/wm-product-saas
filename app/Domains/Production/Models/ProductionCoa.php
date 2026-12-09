<?php

namespace App\Domains\Production\Models;

use App\Core\Database\BaseModel;
use App\Domains\Inventory\Models\Product;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A released Certificate of Analysis (PDF 6.4, QC-02): the results against the specification as they were on release. */
class ProductionCoa extends BaseModel
{
    protected $table = 'production_coas';

    protected $fillable = ['tenant_id', 'coa_number', 'sample_id', 'product_id', 'production_batch_id', 'batch_number', 'lines', 'status', 'released_at', 'signed_by', 'retain_until'];

    protected $casts = ['lines' => 'array', 'released_at' => 'datetime', 'retain_until' => 'date'];

    public function sample(): BelongsTo { return $this->belongsTo(ProductionLabSample::class, 'sample_id'); }
    public function product(): BelongsTo { return $this->belongsTo(Product::class, 'product_id'); }
    public function batch(): BelongsTo { return $this->belongsTo(ProductionBatch::class, 'production_batch_id'); }
    public function signer(): BelongsTo { return $this->belongsTo(User::class, 'signed_by'); }
}
