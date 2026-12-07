<?php

namespace App\Domains\CRM\Models;

use App\Core\Database\BaseModel;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Domains\CRM\Models\CrmAccount;
use App\Domains\CRM\Models\CrmContact;
use App\Domains\CRM\Models\Quotation;
use App\Domains\Sales\Models\SalesOrder;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class CrmDeal extends BaseModel
{
    use HasFactory, SoftDeletes, BelongsToCompany, BelongsToBranch;

    protected ?string $rbacPermission = 'crm.deals.view';

    public function applyRbacScope(Builder $builder, User $user): void
    {
        $builder->where(function (Builder $sub) use ($user) {
            $sub->where('crm_deals.owner_id', $user->id)
                ->orWhereHas('account', fn($aq) => $aq->where('owner_id', $user->id));
        });
    }

    protected $table = 'crm_deals';

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($deal) {
            if (empty($deal->deal_number)) {
                $tenantId = (int) ($deal->tenant_id ?? require_tenant_id());
                $year = date('Y');
                $prefix = 'DL-' . $year . '-';
                $next = \App\Support\TenantSequence::next($tenantId, "deal:{$year}", fn () => \App\Support\TenantSequence::highestSuffix(
                    static::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('deal_number', 'like', $prefix . '%')->pluck('deal_number')
                ));
                $candidate = $prefix . str_pad((string) $next, 5, '0', STR_PAD_LEFT);
                $attempts = 0;
                while ($attempts < 100 && static::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('deal_number', $candidate)->exists()) {
                    $next = \App\Support\TenantSequence::next($tenantId, "deal:{$year}", fn () => (int) $next);
                    $candidate = $prefix . str_pad((string) $next, 5, '0', STR_PAD_LEFT);
                    $attempts++;
                }
                $deal->deal_number = $candidate;
            }
            if (empty($deal->owner_id) && auth()->check()) {
                $deal->owner_id = auth()->id();
            }
        });

        static::updated(function ($deal) {
            if ($deal->isDirty('stage')) {
                $stage = strtolower((string)$deal->stage);
                // Deal won (sales order made): its samples that are still Requested or Sent are accepted.
                if (in_array($stage, ['won', 'closed won'], true)) {
                    app(\App\Domains\CRM\Services\DealSampleService::class)->acceptForWonDeal($deal);
                }
                if (in_array($stage, ['lost', 'closed lost'], true)) {
                    $linkedLeads = Lead::where('crm_deal_id', $deal->id)->get();
                    foreach ($linkedLeads as $lead) {
                        $oldStatus = $lead->status;
                        // The deal's close reason becomes the lead's loss reason (kept if the lead already had its own).
                        $lostFields = $oldStatus === 'Lost' ? [] : Lead::lostFieldsFromDealReason($deal->close_reason);
                        $lead->update(['status' => 'Lost'] + $lostFields + ($oldStatus === 'Lost' ? [] : ['lost_at' => now()]));
                        if ($oldStatus !== 'Lost') {
                            LeadHistory::logEvent(
                                $lead,
                                'status_updated',
                                $oldStatus,
                                'Lost',
                                "Lead status marked as Lost because associated Deal #{$deal->deal_number} was Lost."
                            );
                        }
                    }
                }
            }
        });
    }

    protected $fillable = [
        'tenant_id',
        'company_id',
        'branch_id',
        'crm_account_id',
        'crm_contact_id',
        'deal_number',
        'title',
        'estimated_value',
        'stage', // Qualification, Needs Analysis, Proposal, Negotiation, Closed Won, Closed Lost
        'close_reason', // Lost: Competitor, Price, Budget. Won: Lowest Price, Relationship, Best Delivery
        'closing_date',
        'lead_source',
        'probability',
        'owner_id',
        'notes',
        'product_ids',
        'product_items',
        'risk_level',
        'health_score',
        'sentiment_score',
        'next_best_action',
        'health_synced_at',
    ];

    protected $casts = [
        'closing_date'     => 'date',
        'estimated_value'  => 'decimal:2',
        'product_ids'      => 'array',
        'product_items'    => 'array',
        'health_synced_at' => 'datetime',
    ];

    public function account(): BelongsTo
    {
        return $this->belongsTo(CrmAccount::class, 'crm_account_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(CrmContact::class, 'crm_contact_id');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'owner_id');
    }

    public function quotations(): HasMany
    {
        return $this->hasMany(Quotation::class, 'crm_deal_id');
    }

    public function salesOrders(): HasMany
    {
        return $this->hasMany(SalesOrder::class, 'crm_deal_id');
    }

    public function samples(): HasMany
    {
        return $this->hasMany(DealSample::class, 'crm_deal_id')->orderByDesc('requested_on')->orderByDesc('id');
    }

    public function followups(): HasMany
    {
        return $this->hasMany(LeadFollowup::class, 'crm_deal_id')->orderBy('followup_date', 'desc');
    }

    public function lead(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(Lead::class, 'crm_deal_id');
    }

    public function getActualValueAttribute(): float
    {
        $so = $this->salesOrders()->whereNotIn('status', ['Cancelled'])->orderByDesc('id')->first();
        if ($so && (float)$so->total_amount > 0) {
            return (float) $so->total_amount;
        }

        $acceptedQuote = $this->quotations()->whereIn('status', ['Accepted', 'Converted', 'Won'])->orderByDesc('id')->first();
        if ($acceptedQuote && (float)$acceptedQuote->total_amount > 0) {
            return (float) $acceptedQuote->total_amount;
        }

        return (float) $this->estimated_value;
    }

    public function setLeadSourceAttribute($value)
    {
        $this->attributes['lead_source'] = (empty($value) || in_array($value, ['Select an Option', 'Select an option', 'Select Option'], true)) ? null : $value;
    }
}
