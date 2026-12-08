<?php

namespace App\Domains\Weighbridge\Models;

use App\Core\Database\BaseModel;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\Vendor;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Gate pass for a rejected tanker leaving the plant (issued, then marked exited at the gate). */
class GatePass extends BaseModel
{
    use BelongsToCompany, BelongsToBranch;

    protected $table = 'gate_passes';

    protected $fillable = [
        'tenant_id', 'company_id', 'branch_id', 'gate_pass_number', 'pass_type', 'weighbridge_ticket_id', 'return_challan_id',
        'vehicle_number', 'driver_name', 'vendor_id', 'product_id', 'quantity', 'reason', 'status',
        'issued_by', 'issued_at', 'exited_at', 'exited_by',
    ];

    protected $casts = ['issued_at' => 'datetime', 'exited_at' => 'datetime', 'quantity' => 'float'];

    public function ticket(): BelongsTo { return $this->belongsTo(WeighbridgeTicket::class, 'weighbridge_ticket_id'); }
    public function returnChallan(): BelongsTo { return $this->belongsTo(ReturnChallan::class, 'return_challan_id'); }
    public function vendor(): BelongsTo { return $this->belongsTo(Vendor::class, 'vendor_id'); }
    public function product(): BelongsTo { return $this->belongsTo(Product::class, 'product_id'); }
}
