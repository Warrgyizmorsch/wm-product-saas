<?php

namespace App\Models\Concerns;

use App\Domains\HRMS\Models\Company;
use App\Services\InterCompany\InterCompanyService;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Shared self-company link & status resolution for counterparty records
 * (Customer, CrmAccount, Vendor).
 */
trait HasSelfCompany
{
    public function selfCompany(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'self_company_id');
    }

    /**
     * Resolve whether this party's designated self-company exists in the tenant's companies table.
     *
     * @return array{is_self_company: bool, found: bool, company: ?Company, status: ?string, warning: ?string, target_name: ?string}
     */
    public function resolveSelfCompanyStatus(): array
    {
        return app(InterCompanyService::class)->resolvePartyStatus($this);
    }
}
