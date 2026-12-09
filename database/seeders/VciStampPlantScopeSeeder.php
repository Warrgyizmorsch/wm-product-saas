<?php

namespace Database\Seeders;

use App\Domains\HRMS\Models\Branch;
use App\Domains\HRMS\Models\Company;
use App\Models\Tenant;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rows made by services while a seeder runs (or by an artisan command) have no company and no branch, because there is no
 * request to take them from. The screens only show rows of the user's own company and branch, so those rows are invisible:
 * the batches LOT-A and LOT-B1 (the run says "no eligible batch"), 43 of the 54 journals, stock movements, issues and so on.
 *
 * This gives every such row of the tenant the plant's company and branch. VciDemoSeeder calls it at the end; it can also be run
 * alone on a database that is already seeded (nothing is deleted, only empty company / branch columns are filled):
 *
 *   php artisan db:seed --class=VciStampPlantScopeSeeder
 */
class VciStampPlantScopeSeeder extends Seeder
{
    /** Tables where an empty company is meaningful (shared) or that hold the company itself. */
    private const SKIP = ['roles', 'users', 'companies', 'branches', 'tenants', 'notifications'];

    public function run(): void
    {
        $tenant = Tenant::query()->orderBy('id')->first();
        $company = $tenant ? Company::withoutGlobalScopes()->where('tenant_id', $tenant->id)->orderBy('id')->first() : null;
        $branch = $company ? Branch::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('company_id', $company->id)->orderBy('id')->first() : null;
        if (! $tenant || ! $company || ! $branch) {
            $this->command?->error('No tenant, company or branch found.');

            return;
        }

        $this->stamp((int) $tenant->id, (int) $company->id, (int) $branch->id);
    }

    public function stamp(int $tenantId, int $companyId, int $branchId): void
    {
        $filled = 0;
        // only the tables of this database (getTables() can also list other schemas on the same server)
        $tables = collect(Schema::getTables())->filter(fn ($t) => !isset($t['schema']) || $t['schema'] === null || $t['schema'] === DB::getDatabaseName())->pluck('name');
        foreach ($tables as $table) {
            if (in_array($table, self::SKIP, true) || ! Schema::hasColumn($table, 'tenant_id')) {
                continue;
            }
            foreach (['company_id' => $companyId, 'branch_id' => $branchId] as $column => $value) {
                if (Schema::hasColumn($table, $column)) {
                    $filled += DB::table($table)->where('tenant_id', $tenantId)->whereNull($column)->update([$column => $value]);
                }
            }
        }

        $this->command?->line("  Plant company and branch filled on {$filled} rows that had none.");

        // Stock ledgers of the VCI items, where none is set: tar and chemicals in Inventory, raw material (1310), the five products in
        // Inventory, finished goods (1330). The joint run books its output to these.
        $ledger = fn (string $code) => DB::table('chart_of_accounts')->where('tenant_id', $tenantId)->where('code', $code)->value('id');
        foreach ([['1310', ['RM-001', 'RM-CHEM']], ['1330', ['FG-LO', 'FG-NO', 'FG-WO', 'FG-AO', 'FG-CTP']]] as [$code, $skus]) {
            if ($id = $ledger($code)) {
                $n = DB::table('products')->where('tenant_id', $tenantId)->whereIn('sku', $skus)->where(fn ($q) => $q->whereNull('inventory_account')->orWhere('inventory_account', ''))
                    ->update(['inventory_account' => $id]);
                if ($n) {
                    $this->command?->line("  Inventory ledger {$code} set on {$n} items.");
                }
            }
        }
    }
}
