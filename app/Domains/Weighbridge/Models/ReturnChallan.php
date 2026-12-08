<?php

namespace App\Domains\Weighbridge\Models;

use App\Core\Database\BaseModel;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\Vendor;
use App\Domains\Purchase\Models\PurchaseOrder;
use App\Domains\Purchase\Models\PurchaseReturn;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** The document that goes with a rejected tanker back to the vendor. */
class ReturnChallan extends BaseModel
{
    use BelongsToCompany, BelongsToBranch;

    protected $table = 'return_challans';

    protected $fillable = [
        'tenant_id', 'company_id', 'branch_id', 'challan_number', 'challan_date', 'weighbridge_ticket_id',
        'vendor_id', 'purchase_order_id', 'product_id', 'quantity', 'uom_code', 'vehicle_number', 'reason',
        'purchase_return_id', 'issued_by',
    ];

    protected $casts = ['challan_date' => 'date', 'quantity' => 'float'];

    public function ticket(): BelongsTo { return $this->belongsTo(WeighbridgeTicket::class, 'weighbridge_ticket_id'); }
    public function vendor(): BelongsTo { return $this->belongsTo(Vendor::class, 'vendor_id'); }
    public function purchaseOrder(): BelongsTo { return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id')->withoutGlobalScope('rbac_scope'); }
    public function product(): BelongsTo { return $this->belongsTo(Product::class, 'product_id'); }
    public function purchaseReturn(): BelongsTo { return $this->belongsTo(PurchaseReturn::class, 'purchase_return_id'); }
    public function gatePass(): HasOne { return $this->hasOne(GatePass::class, 'return_challan_id'); }
}
