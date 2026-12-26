<?php

namespace App\Domains\Inventory\Models;

use App\Core\Database\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ScrapDisposalAllocation extends BaseModel
{
    protected $table = 'scrap_disposal_allocations';

    protected $fillable = [
        'tenant_id',
        'scrap_disposal_id',
        'scrap_disposal_line_id',
        'scrap_stock_id',
        'quantity',
        'unit_cost',
        'allocated_cost',
        'allocated_recovery',
        'net_loss',
    ];

    protected $casts = [
        'quantity' => 'float',
        'unit_cost' => 'float',
        'allocated_cost' => 'float',
        'allocated_recovery' => 'float',
        'net_loss' => 'float',
    ];

    public function disposal(): BelongsTo
    {
        return $this->belongsTo(ScrapDisposal::class, 'scrap_disposal_id');
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(ScrapDisposalLine::class, 'scrap_disposal_line_id');
    }

    public function scrapStock(): BelongsTo
    {
        return $this->belongsTo(ScrapStock::class, 'scrap_stock_id');
    }
}
