<?php

namespace Database\Seeders;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // Laravel's own production prompt is bypassed by --force, which deploy
        // scripts routinely pass. This seeder creates demo masters and calls
        // CleanBeforeHrmsSeeder, which truncates tables, so it refuses outright.
        if (app()->isProduction()) {
            $this->command?->error('DatabaseSeeder seeds demo data and resets tables — refusing to run in production.');

            return;
        }

        $tenantSlug = config('tenancy.local_fallback_slug') ?: 'demo';
        $tenant = Tenant::query()->updateOrCreate(
            ['slug' => $tenantSlug],
            [
                'name' => 'Demo Tenant',
                'domain' => null,
                'status' => Tenant::STATUS_ACTIVE,
                'plan' => Tenant::PLAN_ENTERPRISE,
                'subscription_status' => Tenant::SUBSCRIPTION_ACTIVE,
                'max_users' => 100,
                'max_storage_mb' => 10240,
                'plan_started_at' => now(),
                'timezone' => 'Asia/Kolkata',
                'locale' => 'en',
                'settings' => [
                    'display_name' => 'Mossie ERP',
                    'currency' => 'INR',
                    'financial_year' => 'FY 2026',
                ],
            ],
        );

        User::query()->updateOrCreate(
            [
                'tenant_id' => $tenant->id,
                'email' => 'admin@example.com',
            ],
            [
                'name' => 'Demo Admin',
                'password' => app()->isProduction() ? \Illuminate\Support\Str::random(32) : env('DEMO_ADMIN_PASSWORD', 'password'),
            ],
        );

        $this->call([
            PlanCatalogSeeder::class,
            RbacSeeder::class,
            PlatformAdminSeeder::class,
            CurrencySeeder::class,
            CrmStatusMasterSeeder::class,
            AccountingChartOfAccountsSeeder::class,
            PaymentTermSeeder::class,
            InventoryMasterDemoSeeder::class,
            // // Kept for future Poona Radiators demo usage:
            // // PoonaRadiatorsProductSeeder::class,

            // Test-data reset, in this order: empty the HR / production / inventory tables, let HRMS fill its own data
            // into empty tables (so its ids never drift), then add our masters on top.
            // TableManufacturingProductSeeder is no longer called: AddTestMastersSeeder provides its units and warehouses,
            // ProductionE2EDemoSeeder (last) adds the test production data on top.
            CleanBeforeHrmsSeeder::class,
            HrmsDemoSeeder::class,
            AddTestMastersSeeder::class,
            ProductionE2EDemoSeeder::class, // the test production data (products, employees, work centres, routings, BOMs, orders)
        ]);

        // Same default masters a tenant created from Tenant Console gets, for every
        // tenant. Runs last so it reuses the demo company/branch instead of adding its own.
        foreach (Tenant::query()->when(config('tenancy.seed_only'), fn ($q, $slugs) => $q->whereIn('slug', $slugs))->orderBy('id')->get() as $each) {
            app(\App\Core\Tenant\TenantProvisioner::class)->provision($each);
        }

        // $this->callWith(ProjectsDemoSeeder::class, ['options' => ['wipe' => true]]);
    }
}
