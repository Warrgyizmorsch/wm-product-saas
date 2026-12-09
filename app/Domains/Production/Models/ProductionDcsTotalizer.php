<?php

namespace App\Domains\Production\Models;

use App\Core\Database\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A cumulative counter snapshot of a flow meter (FT-101 reads 118,420.0 MT on 18 Oct 00:00 and 119,021.2 MT on 23 Oct 00:00). */
class ProductionDcsTotalizer extends BaseModel
{
    protected $table = 'production_dcs_totalizers';

    protected $fillable = ['tenant_id', 'tag_id', 'run_reference', 'reading_at', 'value', 'remarks', 'entered_by'];

    protected $casts = [
        'reading_at' => 'datetime',
        'value'      => 'float',
    ];

    public function tag(): BelongsTo
    {
        return $this->belongsTo(ProductionDcsTag::class, 'tag_id');
    }
}
