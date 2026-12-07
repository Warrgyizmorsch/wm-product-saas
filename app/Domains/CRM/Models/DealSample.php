<?php

namespace App\Domains\CRM\Models;

use App\Core\Database\BaseModel;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\Uom;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One sample sent to the customer of a deal (product, quantity, unit, CoA yes/no). Recorded on the deal, never on a bare lead.
 */
class DealSample extends BaseModel
{
    use BelongsToCompany, BelongsToBranch;

    protected $table = 'deal_samples';

    /** Flow: Requested -> Sent -> Accepted or Rejected. A won deal accepts its open samples by itself. */
    public const STATUSES = ['Requested', 'Sent', 'Accepted', 'Rejected'];

    protected $fillable = [
        'tenant_id',
        'company_id',
        'branch_id',
        'crm_deal_id',
        'product_id',
        'quantity',
        'uom_id',
        'requires_coa',
        'status',
        'requested_on',
        'sent_on',
        'notes',
        'requested_by',
    ];

    protected $casts = [
        'quantity'     => 'float',
        'requires_coa' => 'boolean',
        'requested_on' => 'date',
        'sent_on'      => 'date',
    ];

    public function deal(): BelongsTo
    {
        return $this->belongsTo(CrmDeal::class, 'crm_deal_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function uom(): BelongsTo
    {
        return $this->belongsTo(Uom::class, 'uom_id');
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}
