<?php

namespace App\Domains\Inventory\Models;

use App\Core\Database\BaseModel;
use App\Domains\CRM\Models\Customer;
use App\Domains\Sales\Models\Invoice;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ScrapDisposal extends BaseModel
{
    use BelongsToCompany, BelongsToBranch;

    protected $table = 'scrap_disposals';

    public const MODE_SOLD = 'sold';
    public const MODE_DISPOSED = 'disposed';

    protected $fillable = [
        'tenant_id',
        'company_id',
        'branch_id',
        'disposal_number',
        'mode',
        'customer_id',
        'disposal_date',
        'due_date',
        'payment_terms',
        'reason',
        'witnessed_by',
        'gate_pass_no',
        'vehicle_no',
        'tax_type',
        'gst_type',
        'sales_invoice_id',
        'total_qty',
        'total_cost',
        'subtotal',
        'tax_amount',
        'total_recovered',
        'net_loss',
        'notes',
        'status',
        'created_by',
    ];

    protected $casts = [
        'disposal_date' => 'date',
        'due_date' => 'date',
        'total_qty' => 'float',
        'total_cost' => 'float',
        'subtotal' => 'float',
        'tax_amount' => 'float',
        'total_recovered' => 'float',
        'net_loss' => 'float',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'sales_invoice_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(ScrapDisposalLine::class, 'scrap_disposal_id');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(ScrapDisposalAllocation::class, 'scrap_disposal_id');
    }
}
