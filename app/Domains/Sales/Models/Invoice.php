<?php

namespace App\Domains\Sales\Models;

use App\Core\Database\BaseModel;
use App\Domains\CRM\Models\Customer;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Invoice extends BaseModel
{
    use BelongsToCompany, BelongsToBranch;

    protected ?string $rbacPermission = 'sales.invoices.view';

    public function applyRbacScope(Builder $builder, User $user): void
    {
        $canViewScrap = app(\App\Services\Access\AccessService::class)->allows($user, 'sales.scrap_invoices.view', [
            'tenant_id' => $user->tenant_id,
            'company_id' => $user->company_id,
            'branch_id' => $user->branch_id,
        ]) || app(\App\Services\Access\AccessService::class)->allows($user, 'sales.scrap_invoices.manage', [
            'tenant_id' => $user->tenant_id,
            'company_id' => $user->company_id,
            'branch_id' => $user->branch_id,
        ]);

        $builder->where(function (Builder $sub) use ($user, $canViewScrap) {
            $sub->whereHas('salesOrder', fn($soq) => $soq->where('sales_orders.sales_person_id', $user->id))
                ->orWhereHas('customer.crmAccount', fn($caq) => $caq->where('crm_accounts.owner_id', $user->id));

            if ($canViewScrap) {
                $sub->orWhere('invoices.source_type', 'scrap_sale');
            }
        });
    }

    protected $fillable = [
        'tenant_id',
        'company_id',
        'branch_id',
        'customer_id',
        'billing_address',
        'shipping_address',
        'project_id',
        'sales_order_id',
        'material_requirement_id',
        'source_type',
        'invoice_number',
        'invoice_date',
        'due_date',
        'payment_terms',
        'status',
        'subtotal',
        'tax_amount',
        'tax_type',
        'tax_mode',
        'discount_type',
        'order_tax_rate',
        'gst_type',
        'cgst_amount',
        'sgst_amount',
        'igst_amount',
        'discount_amount',
        'total_amount',
        'amount_paid',
        'balance_due',
        'notes',
        'freight_terms',
        'freight_amount',
        'freight_tax_rate',
        'adjustment',
        // E-Invoice
        'einvoice_status',
        'irn',
        'ack_no',
        'ack_date',
        'signed_qrcode',
        'signed_invoice',
        'einvoice_error',
        // E-Way Bill
        'eway_bill_status',
        'eway_bill_no',
        'eway_bill_date',
        'eway_bill_valid_till',
        'transporter_id',
        'transporter_name',
        'transport_mode',
        'vehicle_no',
        'vehicle_type',
        'transport_doc_no',
        'transport_doc_date',
        'distance_km',
        'eway_bill_error',
    ];

    protected $casts = [
        'invoice_date'         => 'date',
        'due_date'             => 'date',
        'ack_date'             => 'datetime',
        'eway_bill_date'       => 'datetime',
        'eway_bill_valid_till' => 'datetime',
        'transport_doc_date'   => 'date',
        'subtotal'             => 'decimal:2',
        'tax_amount'           => 'decimal:2',
        'order_tax_rate'       => 'decimal:2',
        'discount_amount'      => 'decimal:2',
        'freight_amount'       => 'decimal:2',
        'adjustment'           => 'decimal:2',
        'total_amount'         => 'decimal:2',
        'amount_paid'          => 'decimal:2',
        'balance_due'          => 'decimal:2',
        'distance_km'          => 'integer',
        'notes'                => \App\Casts\SafeHtml::class,
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class);
    }

    public function materialRequirement(): BelongsTo
    {
        return $this->belongsTo(MaterialRequirement::class, 'material_requirement_id');
    }

    public function getGrandTotalAttribute(): float
    {
        return (float) ($this->attributes['total_amount'] ?? 0);
    }

    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }

    public function dispatchOrders(): HasMany
    {
        return $this->hasMany(DispatchOrder::class, 'invoice_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(\App\Domains\Projects\Models\Project::class);
    }

    public function timeLogs(): HasMany
    {
        return $this->hasMany(\App\Domains\Projects\Models\TimeLog::class);
    }

    public function milestones(): HasMany
    {
        return $this->hasMany(\App\Domains\Projects\Models\Milestone::class);
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class);
    }

    public function getEffectiveTaxModeAttribute(): string
    {
        if (!empty($this->attributes['tax_mode'])) {
            return $this->attributes['tax_mode'];
        }

        if ($this->salesOrder && !empty($this->salesOrder->effective_tax_mode)) {
            return $this->salesOrder->effective_tax_mode;
        }

        return 'exclusive';
    }

    public function getTaxableAmountAttribute(): float
    {
        $subtotal = (float)($this->subtotal ?? 0);
        $discount = (float)($this->discount_amount ?? 0);
        $net = max(0, $subtotal - $discount);

        if ($this->effective_tax_mode === 'inclusive') {
            $tax = (float)($this->tax_amount ?? 0);
            return round(max(0, $net - $tax), 2);
        }

        return round($net, 2);
    }
}
