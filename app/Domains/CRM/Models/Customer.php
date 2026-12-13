<?php

namespace App\Domains\CRM\Models;

use App\Core\Database\BaseModel;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasSelfCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Domains\Sales\Models\SalesOrder;
use App\Domains\Sales\Models\Invoice;
use App\Domains\Sales\Models\CustomerPayment;
use App\Models\Concerns\NormalizesTaxIdentity;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class Customer extends BaseModel
{
    use HasFactory, BelongsToCompany, BelongsToBranch, NormalizesTaxIdentity, HasSelfCompany;

    protected ?string $rbacPermission = 'crm.customers.view';

    public function applyRbacScope(Builder $builder, User $user): void
    {
        // Customers are shared tenant/company parties without CRM Account ownership.
    }

    protected $fillable = [
        'tenant_id',
        'company_id',
        'branch_id',
        'name',
        'company_name',
        'email',
        'phone',
        'gstin',
        'status',
        'billing_address',
        'shipping_address',
        'opening_balance',
        'opening_balance_type',
        'opening_bills',
        'is_self_company',
        'self_company_id',
    ];

    protected $casts = [
        'opening_balance' => 'float',
        'opening_bills' => 'array',
        'is_self_company' => 'boolean',
        'self_company_id' => 'integer',
    ];

    public function salesOrders()
    {
        return $this->hasMany(SalesOrder::class, 'customer_id');
    }

    public function invoices()
    {
        return $this->hasMany(Invoice::class, 'customer_id');
    }

    public function payments()
    {
        return $this->hasMany(CustomerPayment::class, 'customer_id');
    }

    /**
     * Opening balance as this party's statements show it: an amount owed by the customer (debit) is positive; an advance received (credit) is negative.
     */
    public function signedOpeningBalance(): float
    {
        $amount = (float) ($this->opening_balance ?? 0);

        return ($this->opening_balance_type ?: 'debit') === 'debit' ? $amount : -$amount;
    }
}
