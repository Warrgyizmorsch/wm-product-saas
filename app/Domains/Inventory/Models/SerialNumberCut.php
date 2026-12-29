<?php

namespace App\Domains\Inventory\Models;

use App\Core\Database\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SerialNumberCut extends BaseModel
{
    protected $table = 'serial_number_cuts';

    protected $fillable = [
        'tenant_id',
        'serial_number_id',
        'cut_code',
        'quantity',
        'reference_type',
        'reference_id',
        'stock_transaction_id_out',
        'status',
    ];

    protected $casts = [
        'quantity' => 'float',
    ];

    public function serialNumber(): BelongsTo
    {
        return $this->belongsTo(SerialNumber::class, 'serial_number_id');
    }

    public function transactionOut(): BelongsTo
    {
        return $this->belongsTo(StockTransaction::class, 'stock_transaction_id_out');
    }

    public function getProportionalCostAttribute(): float
    {
        $rate = (float) ($this->serialNumber?->purchase_rate ?? 0.0);
        return round($rate * (float) $this->quantity, 4);
    }
}
