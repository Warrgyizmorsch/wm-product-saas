<?php

namespace Database\Seeders;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database with the streamlined mineral basic setup.
     */
    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->error('DatabaseSeeder seeds demo data — refusing to run in production.');

            return;
        }

        $tenantSlug = config('tenancy.local_fallback_slug') ?: 'demo';
        $tenant = Tenant::query()->updateOrCreate(
            ['slug' => $tenantSlug],
            [
                'name' => 'RCM & ColorX Minerals',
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

        User::query()->withoutGlobalScopes()->updateOrCreate(
            [
                'tenant_id' => $tenant->id,
                'email' => 'admin@example.com',
            ],
            [
                'name' => 'Super Admin',
                'role' => 'super_admin',
                'password' => env('DEMO_ADMIN_PASSWORD', 'password'),
            ],
        );

        $this->call([
            PlanCatalogSeeder::class,
            RbacSeeder::class,
            PlatformAdminSeeder::class,
            CurrencySeeder::class,
            AccountingChartOfAccountsSeeder::class,
            PaymentTermSeeder::class,
            MineralBasicSetupSeeder::class,
        ]);

        // Reuses RCM + Default Branch as organization baseline while ensuring all default
        // accounting, tax, fiscal year, and inventory UOM defaults are present.
        foreach (Tenant::query()->when(config('tenancy.seed_only'), fn ($q, $slugs) => $q->whereIn('slug', $slugs))->orderBy('id')->get() as $each) {
            app(\App\Core\Tenant\TenantProvisioner::class)->provision($each);
        }
    }
}
