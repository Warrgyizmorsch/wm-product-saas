<?php

namespace App\Models\Concerns;

use App\Domains\HRMS\Models\Company;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Shared inter-company metadata helpers for SalesOrder and PurchaseOrder.
 */
trait HasInterCompanyOrder
{
    public function interCompanyTargetCompany(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'inter_company_target_company_id');
    }

    public function hasInterCompanyCompanyNotFoundWarning(): bool
    {
        return (bool) $this->is_inter_company
            && $this->inter_company_status === 'company_not_found';
    }

    public function isInterCompanyReplicated(): bool
    {
        return (bool) $this->is_inter_company
            && $this->inter_company_status === 'synced';
    }

    public function isIncomingInterCompany(): bool
    {
        return (bool) $this->is_inter_company
            && $this->inter_company_direction === 'incoming';
    }

    public function isOutgoingInterCompany(): bool
    {
        return (bool) $this->is_inter_company
            && $this->inter_company_direction === 'outgoing';
    }
}
