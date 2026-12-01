<?php

namespace App\Domains\Production\Services;

use App\Domains\Production\Models\ProductionEco;
use App\Support\TenantSequence;

class ProductionEcoNumberService
{
    /**
     * Generate next ECO number for a tenant (e.g. ECO-2026-0001).
     */
    public function generateNextNumber(int $tenantId): string
    {
        $year = date('Y');
        $prefix = "ECO-{$year}-";

        $next = TenantSequence::next(
            $tenantId,
            "eco:{$year}",
            fn (): int => TenantSequence::highestSuffix(
                ProductionEco::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('eco_number', 'LIKE', "{$prefix}%")
                    ->pluck('eco_number')
            )
        );

        return $prefix . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }
}
