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
        $builder->whereHas('crmAccount', fn($aq) => $aq->where('owner_id', $user->id));
    }

    /**
     * Set to TRUE before Customer::create() inside deal conversion
     * to prevent the boot hook from auto-creating a duplicate CrmAccount.
     * Reset to FALSE immediately after. Direct customer creation leaves
     * this as FALSE so the hook runs normally.
     */
    public static bool $skipAccountAutoCreate = false;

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

    protected static function boot()
    {
        parent::boot();

        static::created(function ($customer) {
            // Skip when called from deal conversion or direct account creation
            if (static::$skipAccountAutoCreate) {
                return;
            }

            $alreadyExists = CrmAccount::where('tenant_id', $customer->tenant_id)
                ->where('customer_id', $customer->id)
                ->exists();

            if (!$alreadyExists) {
                CrmAccount::create([
                    'tenant_id' => $customer->tenant_id,
                    'company_id' => $customer->company_id,
                    'branch_id' => $customer->branch_id,
                    'customer_id' => $customer->id,
                    'name' => $customer->name,
                    'email' => $customer->email,
                    'phone' => $customer->phone,
                    'gstin' => $customer->gstin,
                    'billing_address' => $customer->billing_address ?? null,
                    'shipping_address' => $customer->shipping_address ?? null,
                    'status' => strtolower($customer->status ?: 'active') === 'active' ? 'active' : 'inactive',
                    'is_self_company' => (bool) ($customer->is_self_company ?? false),
                    'self_company_id' => $customer->self_company_id,
                    'owner_id' => auth()->id() ?? 1,
                ]);
            }
        });
    }

    public function crmAccount()
    {
        return $this->hasOne(CrmAccount::class, 'customer_id');
    }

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
