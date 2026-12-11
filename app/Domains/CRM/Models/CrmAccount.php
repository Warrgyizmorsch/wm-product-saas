<?php

namespace App\Domains\CRM\Models;

use App\Core\Database\BaseModel;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasSelfCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Domains\CRM\Models\Customer;
use App\Domains\CRM\Models\CrmContact;
use App\Domains\CRM\Models\CrmDeal;
use App\Domains\CRM\Models\Quotation;
use App\Domains\Sales\Models\SalesOrder;
use App\Domains\Sales\Models\Invoice;
use App\Models\Concerns\NormalizesTaxIdentity;

class CrmAccount extends BaseModel
{
    use HasFactory, SoftDeletes, BelongsToCompany, BelongsToBranch, NormalizesTaxIdentity, HasSelfCompany;

    protected ?string $rbacPermission = 'crm.customers.view';
    protected ?string $rbacOwnerColumn = 'owner_id';

    protected $table = 'crm_accounts';

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($account) {
            if (empty($account->account_number)) {
                $tenantId = (int) ($account->tenant_id ?? require_tenant_id());
                $year = date('Y');
                $prefix = 'ACC-' . $year . '-';
                $next = \App\Support\TenantSequence::next($tenantId, "account:{$year}", fn () => \App\Support\TenantSequence::highestSuffix(
                    static::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('account_number', 'like', $prefix . '%')->pluck('account_number')
                ));
                $candidate = $prefix . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
                $attempts = 0;
                while ($attempts < 100 && static::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('account_number', $candidate)->exists()) {
                    $next = \App\Support\TenantSequence::next($tenantId, "account:{$year}", fn () => (int) $next);
                    $candidate = $prefix . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
                    $attempts++;
                }
                $account->account_number = $candidate;
            }
            if (empty($account->owner_id) && auth()->check()) {
                $account->owner_id = auth()->id();
            }
        });
    }

    protected $fillable = [
        'tenant_id',
        'company_id',
        'branch_id',
        'customer_id',
        'account_number',
        'name',
        'gstin',
        'email',
        'phone',
        'website',
        'industry_type',
        'credit_limit',
        'street',
        'city',
        'state',
        'country',
        'zip_code',
        'status',
        'is_self_company',
        'self_company_id',
        'owner_id',
    ];

    protected $casts = [
        'is_self_company' => 'boolean',
        'self_company_id' => 'integer',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function getOpeningBalanceAttribute(): float
    {
        return (float) ($this->customer?->signedOpeningBalance() ?? 0.00);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'owner_id');
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(CrmContact::class, 'crm_account_id');
    }

    public function primaryContact()
    {
        return $this->hasOne(CrmContact::class, 'crm_account_id')->where('is_primary', true);
    }

    public function deals(): HasMany
    {
        return $this->hasMany(CrmDeal::class, 'crm_account_id');
    }

    public function quotations(): HasMany
    {
        return $this->hasMany(Quotation::class, 'crm_account_id');
    }

    public function salesOrders(): HasMany
    {
        if ($this->customer_id) {
            return $this->hasMany(SalesOrder::class, 'customer_id', 'customer_id');
        }
        return $this->hasMany(SalesOrder::class, 'crm_account_id', 'id');
    }

    public function getLifetimeRevenueAttribute(): float
    {
        if ($this->customer_id) {
            return (float) SalesOrder::where('customer_id', $this->customer_id)
                ->whereNotIn('status', ['Cancelled', 'Draft'])
                ->sum('total_amount');
        }
        return (float) $this->deals()->where('stage', 'Closed Won')->sum('estimated_value');
    }

    public function getOpenDealsCountAttribute(): int
    {
        return $this->deals()->whereNotIn('stage', ['Closed Won', 'Closed Lost'])->count();
    }

    public function getWonDealsCountAttribute(): int
    {
        return $this->deals()->where('stage', 'Closed Won')->count();
    }

    public function getLastPurchaseDateAttribute()
    {
        if ($this->customer_id) {
            $so = SalesOrder::where('customer_id', $this->customer_id)->latest()->first();
            return $so ? $so->created_at : null;
        }
        return null;
    }
}
