<?php

namespace App\Domains\Inventory\Models;

use App\Core\Database\BaseModel;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SerialNumber extends BaseModel
{
    use HasFactory, BelongsToCompany, BelongsToBranch;

    protected $table = 'serial_numbers';

    protected $fillable = [
        'tenant_id',
        'company_id',
        'branch_id',
        'product_id',
        'warehouse_id',
        'batch_id',
        'serial_number',
        'status', // Available, Reserved, Sold, Returned, Damaged, In Transit, Scrapped
        'purchase_rate',
        'initial_quantity',
        'current_quantity',
        'manufacturing_date',
        'expiry_date',
        'stock_transaction_id_in',
        'stock_transaction_id_out',
    ];

    protected $casts = [
        'purchase_rate' => 'float',
        'initial_quantity' => 'float',
        'current_quantity' => 'float',
        'manufacturing_date' => 'date',
        'expiry_date' => 'date',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(Batch::class, 'batch_id');
    }

    public function transactionIn(): BelongsTo
    {
        return $this->belongsTo(StockTransaction::class, 'stock_transaction_id_in');
    }

    public function transactionOut(): BelongsTo
    {
        return $this->belongsTo(StockTransaction::class, 'stock_transaction_id_out');
    }

    public function cuts(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(SerialNumberCut::class, 'serial_number_id');
    }
}
