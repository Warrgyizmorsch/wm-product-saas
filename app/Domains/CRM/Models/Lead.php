<?php

namespace App\Domains\CRM\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Domains\CRM\Models\Customer;
use App\Domains\CRM\Models\Quotation;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasRbacScope;
use App\Models\User;
use App\Domains\Inventory\Models\Product;
use App\Models\Concerns\NormalizesTaxIdentity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;

class Lead extends Model
{
    use BelongsToTenant, BelongsToCompany, BelongsToBranch, HasFactory, SoftDeletes, NormalizesTaxIdentity, HasRbacScope;

    protected ?string $rbacPermission = 'crm.leads.view';

    public function applyRbacScope(Builder $builder, User $user): void
    {
        $builder->where(function (Builder $sub) use ($user) {
            $sub->where('leads.lead_owner_id', $user->id)
                ->orWhereHas('crmAccount', fn($aq) => $aq->where('owner_id', $user->id))
                ->orWhereHas('crmDeal.account', fn($aq) => $aq->where('owner_id', $user->id));
        });
    }

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($lead) {
            if (empty($lead->lead_owner_id) && auth()->check()) {
                $lead->lead_owner_id = auth()->id();
            }
            if (empty($lead->lead_number)) {
                $tenantId = (int) ($lead->tenant_id ?? require_tenant_id());
                $year = date('Y');
                $prefix = 'LD-' . $year . '-';
                $next = \App\Support\TenantSequence::next($tenantId, "lead:{$year}", fn () => \App\Support\TenantSequence::highestSuffix(
                    static::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('lead_number', 'like', $prefix . '%')->pluck('lead_number')
                ));
                $candidate = $prefix . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
                $attempts = 0;
                while ($attempts < 100 && static::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('lead_number', $candidate)->exists()) {
                    $next = \App\Support\TenantSequence::next($tenantId, "lead:{$year}", fn () => (int) $next);
                    $candidate = $prefix . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
                    $attempts++;
                }
                $lead->lead_number = $candidate;
            }
        });

        static::saving(function ($lead) {
            // Auto-detect and normalize lead_type (b2b vs b2c) across all ingestion sources
            if (!empty($lead->lead_type)) {
                $normalized = strtolower(trim((string)$lead->lead_type));
                $lead->lead_type = ($normalized === 'b2c' || str_contains($normalized, 'individual') || str_contains($normalized, 'consumer')) ? 'b2c' : 'b2b';
            } else {
                $hasGstin = !empty(trim((string)$lead->gstin));
                $companyName = trim((string)$lead->company_name);
                $contactPerson = trim((string)$lead->contact_person);

                $hasDistinctCompany = !empty($companyName) && 
                    strcasecmp($companyName, 'Individual Customer') !== 0 && 
                    strcasecmp($companyName, 'Walk-in Visitor') !== 0 &&
                    ($companyName !== $contactPerson || $hasGstin);

                $lead->lead_type = ($hasGstin || $hasDistinctCompany) ? 'b2b' : 'b2c';
            }
        });

        static::updating(function ($lead) {
            if ($lead->isDirty('status')) {
                $oldStatus = strtolower((string) $lead->getOriginal('status'));
                $newStatus = strtolower((string) $lead->status);

                // Permanent lock: Once Won, it cannot be changed to another status manually
                if ($oldStatus === 'won' && $newStatus !== 'won' && !static::$allowWonTransition) {
                    throw new \InvalidArgumentException('Lead status is Won and permanently locked. Status cannot be changed.');
                }

                // Permanent lock: Once Dealing, it cannot be changed to another status manually (except to Won or Lost when authorized/deal closes)
                if ($oldStatus === 'dealing' && !in_array($newStatus, ['dealing', 'won', 'lost']) && !static::$allowWonTransition) {
                    throw new \InvalidArgumentException('Lead status in Dealing stage is locked. Status cannot be changed.');
                }

                // Direct Won transition guard: Cannot manually change status to Won
                if ($newStatus === 'won' && !static::$allowWonTransition) {
                    throw new \InvalidArgumentException('Lead cannot be marked as Won directly. It is automatically marked as Won when Quotation is accepted in Deal or converted to Customer.');
                }
            }
        });

        static::saved(function ($lead) {
            $tid = $lead->tenant_id ?? require_tenant_id();
            \Illuminate\Support\Facades\Cache::forget("tenant_{$tid}_dup_graph_v2");
            \Illuminate\Support\Facades\Cache::forget("tenant_{$tid}_lead_status_counts");
        });

        static::deleted(function ($lead) {
            $tid = $lead->tenant_id ?? require_tenant_id();
            \Illuminate\Support\Facades\Cache::forget("tenant_{$tid}_dup_graph_v2");
            \Illuminate\Support\Facades\Cache::forget("tenant_{$tid}_lead_status_counts");
        });
    }

    public static bool $allowWonTransition = false;

    protected $fillable = [
        'tenant_id',
        'company_id',
        'branch_id',
        'lead_number',
        'lead_owner_id',
        'call_date',
        'company_name',
        'company_email',
        'company_phone',
        'gstin',
        'lead_type',
        'contact_person',
        'designation',
        'email',
        'phone',
        'requirement',
        'crm_account_id',
        'crm_contact_id',
        'crm_deal_id',
        'converted_at',
        'expected_amount',
        'expected_sale_date',
        'source',
        'utm_source',
        'utm_medium',
        'utm_campaign',
        'utm_term',
        'utm_content',
        'priority',
        'segment',
        'industry_type',
        'country',
        'state',
        'city',
        'address',
        'product_ids',
        'product_items',
        'status',
        'lost_reason',
        'lost_notes',
        'lost_at',
        'next_followup_date',
        'is_customer',
        'documents',
        'additional_contacts',
        'custom_fields',
    ];

    /**
     * Lead source dropdown (create form and the lead sheet). The last five are the VCI PDF 4.1 words the app had no option for
     * (user rule 2026-12-05: where the PDF's wording has no matching option, add the option).
     */
    public const SOURCES = [
        'Direct Inquiry', 'Website Form', 'Web Search', 'Meta Ads', 'IndiaMART', 'TradeIndia', 'Justdial', 'Cold Call', 'Referral',
        'Employee Referral', 'Partner', 'Advertisement', 'Trade Show', 'WhatsApp Bot', 'WhatsApp', 'Email', 'Phone Call', 'Walk In',
        'LinkedIn', 'Google Ads', 'Other',
        'Trade fair', 'Web enquiry', 'Trade portal', 'Web form',
    ];

    /**
     * Reasons offered when a lead is marked Lost. Same wording as the deal board's "mark deal as lost" list, so lead and
     * deal loss reasons can be read together; "Other" needs the note.
     */
    public const LOST_REASONS = [
        'Lost to Competitor',
        'Price Too High',
        'No Budget / Project Cancelled',
        'No Response / Unresponsive',
        'Other',
    ];

    /**
     * A deal's close_reason is one string: "<reason>" or "<reason> - <notes>". Split it back into the lead's two fields,
     * anything that is not one of the listed reasons becomes "Other" with the whole text as the note.
     */
    public static function lostFieldsFromDealReason(?string $closeReason): array
    {
        $text = trim((string) $closeReason);
        if ($text === '') {
            return [];
        }

        foreach (self::LOST_REASONS as $reason) {
            if ($text === $reason) {
                return ['lost_reason' => $reason, 'lost_notes' => null];
            }
            if (str_starts_with($text, $reason . ' - ')) {
                return ['lost_reason' => $reason, 'lost_notes' => trim(substr($text, strlen($reason) + 3))];
            }
        }

        return ['lost_reason' => 'Other', 'lost_notes' => $text];
    }

    protected $casts = [
        'lost_at' => 'datetime',
        'call_date' => 'datetime',
        'expected_sale_date' => 'date',
        'expected_amount' => 'decimal:2',
        'next_followup_date' => 'datetime',
        'is_customer' => 'boolean',
        'product_ids' => 'array',
        'product_items' => 'array',
        'documents' => 'array',
        'additional_contacts' => 'array',
        'custom_fields' => 'array',
    ];

    /**
     * Get formatted key-value pairs for dynamic custom fields.
     */
    public function getCustomFieldsFormattedAttribute(): array
    {
        if (empty($this->custom_fields) || !is_array($this->custom_fields)) {
            return [];
        }
        $result = [];
        foreach ($this->custom_fields as $key => $value) {
            $label = ucwords(str_replace('_', ' ', $key));
            $result[$label] = is_array($value) ? implode(', ', $value) : $value;
        }
        return $result;
    }

    /**
     * Get all interested products models.
     */
    public function getProductsAttribute()
    {
        $ids = $this->product_ids ?: [];
        if (empty($ids) || !is_array($ids)) {
            return collect();
        }
        return Product::whereIn('id', $ids)->get();
    }

    /**
     * Helper to get comma separated product names.
     */
    public function getProductNamesAttribute()
    {
        $products = $this->products;
        if ($products->isEmpty()) {
            return '—';
        }
        return $products->pluck('name')->implode(', ');
    }

    /**
     * Get the owner (user) of the lead.
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'lead_owner_id');
    }

    /**
     * Get the follow-ups for the lead.
     */
    public function followups(): HasMany
    {
        return $this->hasMany(LeadFollowup::class)->whereNull('crm_deal_id')->orderBy('followup_date', 'desc');
    }

    /**
     * Get the history entries for the lead.
     */
    public function histories(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(LeadHistory::class)->orderBy('created_at', 'desc');
    }

    /**
     * Get the documents uploaded for this lead.
     */
    public function leadDocuments(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(LeadDocument::class)->orderBy('created_at', 'desc');
    }

    /**
     * Get all quotations belonging to this specific lead (by lead_id).
     * Using lead_id prevents same-email leads from sharing quotations.
     */
    public function quotations(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Quotation::class);
    }

    /**
     * Helper to get quotations as a collection (used in status checks).
     */
    public function getQuotations()
    {
        return Quotation::where('lead_id', $this->id)->latest()->get();
    }

    /**
     * Get the linked customer record for this lead.
     * Looks up by email first, then phone.
     */
    public function getCustomer()
    {
        if ($this->email) {
            $customer = Customer::where('email', $this->email)->first();
            if ($customer) return $customer;
        }
        if ($this->phone) {
            $customer = Customer::where('phone', $this->phone)->first();
            if ($customer) return $customer;
        }
        return null;
    }

    public function crmAccount(): BelongsTo
    {
        return $this->belongsTo(CrmAccount::class, 'crm_account_id');
    }

    public function crmContact(): BelongsTo
    {
        return $this->belongsTo(CrmContact::class, 'crm_contact_id');
    }

    public function crmDeal(): BelongsTo
    {
        return $this->belongsTo(CrmDeal::class, 'crm_deal_id');
    }

    public function setSourceAttribute($value)
    {
        $this->attributes['source'] = (empty($value) || in_array($value, ['Select an Option', 'Select an option', 'Select Option'], true)) ? null : $value;
    }

    public function setPriorityAttribute($value)
    {
        $this->attributes['priority'] = (empty($value) || in_array($value, ['Select an Option', 'Select an option', 'Select Option'], true)) ? null : $value;
    }

    public function setSegmentAttribute($value)
    {
        $this->attributes['segment'] = (empty($value) || in_array($value, ['Select an Option', 'Select an option', 'Select Option'], true)) ? null : $value;
    }

    public function setIndustryTypeAttribute($value)
    {
        $this->attributes['industry_type'] = (empty($value) || in_array($value, ['Select an Option', 'Select an option', 'Select Option'], true)) ? null : $value;
    }
}
