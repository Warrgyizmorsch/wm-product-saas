<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Finds tenants whose default company currency differs from the tenant's saved
 * currency (companies created before the company-currency architecture defaulted
 * to INR). Read-only unless --apply is passed.
 *
 * Companies that already have journals are never changed, even with --apply:
 * their ledger is labelled in the company currency, so that needs a manual decision.
 */
class AuditCompanyCurrency extends Command
{
    protected $signature = 'currency:audit-companies
                            {--tenant= : Only this tenant id}
                            {--apply : Set the default company currency to the tenant currency (skips companies with journals)}';

    protected $description = 'Report (and optionally fix) default companies whose currency differs from the tenant currency';

    public function handle(): int
    {
        $rows = [];
        $fixed = 0;

        $tenants = Tenant::query()
            ->when($this->option('tenant'), fn ($q, $id) => $q->whereKey($id))
            ->get();

        foreach ($tenants as $tenant) {
            $tenantCode = strtoupper((string) ($tenant->settings['currency'] ?? ''));
            if ($tenantCode === '') {
                continue;
            }

            $company = DB::table('companies')
                ->where('tenant_id', $tenant->id)
                ->where('is_default', true)
                ->first();

            if (! $company || strtoupper((string) $company->currency) === $tenantCode) {
                continue;
            }

            $hasJournals = Schema::hasTable('journals')
                && DB::table('journals')->where('company_id', $company->id)->exists();
            $hasRate = currency_has_rate($tenantCode, (int) $tenant->id);

            $status = match (true) {
                $hasJournals => 'SKIPPED (has journals)',
                ! $hasRate => 'SKIPPED (no rate)',
                default => 'needs fix',
            };

            if ($this->option('apply') && ! $hasJournals && $hasRate) {
                DB::table('companies')->where('id', $company->id)->update(['currency' => $tenantCode]);
                $status = 'FIXED';
                $fixed++;
            }

            $rows[] = [$tenant->id, $tenant->name, $tenantCode, $company->currency, $status];
        }

        if ($rows === []) {
            $this->info('All default companies already match their tenant currency.');

            return self::SUCCESS;
        }

        $this->table(['Tenant ID', 'Tenant', 'Tenant currency', 'Company currency', 'Status'], $rows);
        $this->line($this->option('apply') ? "{$fixed} company(ies) updated." : 'Dry run — nothing changed. Re-run with --apply to fix.');

        return self::SUCCESS;
    }
}
