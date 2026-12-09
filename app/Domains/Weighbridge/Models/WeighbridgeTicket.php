<?php

namespace App\Domains\Weighbridge\Models;

use App\Core\Database\BaseModel;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\Vendor;
use App\Domains\Production\Models\Machine;
use App\Domains\Production\Models\ProductionQualityInspection;
use App\Domains\Purchase\Models\GoodsReceiptNote;
use App\Domains\Purchase\Models\PurchaseOrder;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One weighed vehicle (VCI PDF 5.4, 11). A saved ticket is never edited: there is no update route, the quality decision,
 * the goods receipt and the yard status are the only columns the flow fills in afterwards.
 */
class WeighbridgeTicket extends BaseModel
{
    use BelongsToCompany, BelongsToBranch;

    protected $table = 'weighbridge_tickets';

    protected $fillable = [
        'tenant_id', 'company_id', 'branch_id',
        'ticket_number', 'direction', 'ticket_date', 'vehicle_number', 'driver_name',
        'vendor_id', 'purchase_order_id', 'product_id', 'machine_id',
        'gross_kg', 'tare_kg', 'net_kg', 'net_qty', 'uom_code', 'in_time', 'out_time',
        'mode', 'manual_reason', 'manual_status', 'manual_approved_by', 'manual_approved_at', 'camera_reference',
        'tare_variance_percent', 'tare_flag',
        'operator_id', 'quality_inspection_id', 'disposition', 'location', 'yard_status', 'goods_receipt_note_id', 'remarks',
        'documents_received',
        // outward (dispatch) ticket
        'sales_order_id', 'customer_id', 'tank_id', 'batch_numbers', 'dispatch_order_id', 'invoice_id', 'vehicle_capacity_kg', 'tare_date',
        'unloaded_qty', 'short_qty', 'credit_note_id', 'unloaded_at',
    ];

    /** Papers a tanker must bring (vendor rating, PDF 5.1 documents score). Key => label. */
    public const DOCUMENTS = [
        'invoice' => 'Tax invoice',
        'challan' => 'Delivery challan',
        'eway' => 'E-way bill',
        'certificate' => 'Vendor test certificate',
        'lr' => 'Transport / LR copy',
    ];

    protected $casts = [
        'ticket_date' => 'date',
        'in_time' => 'datetime',
        'out_time' => 'datetime',
        'manual_approved_at' => 'datetime',
        'gross_kg' => 'float',
        'tare_kg' => 'float',
        'net_kg' => 'float',
        'net_qty' => 'float',
        'tare_variance_percent' => 'float',
        'tare_flag' => 'boolean',
        'documents_received' => 'array',
        'vehicle_capacity_kg' => 'float',
        'tare_date' => 'date',
        'unloaded_qty' => 'float',
        'short_qty' => 'float',
        'unloaded_at' => 'datetime',
    ];

    public function vendor(): BelongsTo { return $this->belongsTo(Vendor::class, 'vendor_id'); }
    public function purchaseOrder(): BelongsTo { return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id')->withoutGlobalScope('rbac_scope'); }
    public function product(): BelongsTo { return $this->belongsTo(Product::class, 'product_id'); }
    public function machine(): BelongsTo { return $this->belongsTo(Machine::class, 'machine_id'); }
    public function operator(): BelongsTo { return $this->belongsTo(User::class, 'operator_id'); }
    public function manualApprover(): BelongsTo { return $this->belongsTo(User::class, 'manual_approved_by'); }
    public function inspection(): BelongsTo { return $this->belongsTo(ProductionQualityInspection::class, 'quality_inspection_id'); }
    public function goodsReceiptNote(): BelongsTo { return $this->belongsTo(GoodsReceiptNote::class, 'goods_receipt_note_id'); }
    public function salesOrder(): BelongsTo { return $this->belongsTo(\App\Domains\Sales\Models\SalesOrder::class, 'sales_order_id'); }
    public function customer(): BelongsTo { return $this->belongsTo(\App\Domains\CRM\Models\Customer::class, 'customer_id'); }
    public function tank(): BelongsTo { return $this->belongsTo(\App\Domains\Inventory\Models\Tank::class, 'tank_id'); }
    public function dispatchOrder(): BelongsTo { return $this->belongsTo(\App\Domains\Sales\Models\DispatchOrder::class, 'dispatch_order_id'); }
    public function invoice(): BelongsTo { return $this->belongsTo(\App\Domains\Sales\Models\Invoice::class, 'invoice_id'); }
    public function creditNote(): BelongsTo { return $this->belongsTo(\App\Domains\Sales\Models\SalesReturn::class, 'credit_note_id'); }
    public function isOutward(): bool { return $this->direction === 'outbound'; }
    public function returnChallan(): HasOne { return $this->hasOne(ReturnChallan::class, 'weighbridge_ticket_id'); }
    public function gatePass(): HasOne { return $this->hasOne(GatePass::class, 'weighbridge_ticket_id'); }

    /** Manual weight waiting for its approval: no inspection or receipt until approved. */
    public function isAwaitingManualApproval(): bool
    {
        return $this->mode === 'manual' && $this->manual_status === 'pending';
    }

    /** Words for the QC column: Not inspected, Inspection open, Accepted, Rejected. */
    public function qcLabel(): string
    {
        if ($this->disposition === 'accepted') {
            return 'Accepted';
        }
        if ($this->disposition === 'rejected') {
            return 'Rejected';
        }

        return $this->quality_inspection_id ? 'Inspection open' : 'Not inspected';
    }
}
