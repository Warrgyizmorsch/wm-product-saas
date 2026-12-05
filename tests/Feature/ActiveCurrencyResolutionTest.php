<?php

namespace Tests\Feature;

use App\Core\Tenant\TenantContext;
use App\Domains\Accounting\Models\ExchangeRate;
use App\Domains\HRMS\Models\Company;
use App\Models\Currency;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ActiveCurrencyResolutionTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'name' => 'T', 'slug' => 't', 'status' => 'active', 'plan' => 'enterprise',
            'settings' => ['currency' => 'USD'],
        ]);
        app(TenantContext::class)->set($this->tenant);
    }

    private function useCompany(string $currency): void
    {
        Company::create(['company_name' => 'Co', 'currency' => $currency, 'is_default' => true]);
        app()->forgetInstance(\App\Core\Company\CompanyContext::class);
    }

    /** @test */
    public function builtin_company_currency_wins_over_tenant_setting(): void
    {
        $this->useCompany('INR');

        $this->assertSame('INR', active_currency());
        $this->assertEqualsWithDelta(100.0, convert_from_base(100), 0.0001);
    }

    /** @test */
    public function currency_without_an_exchange_rate_is_skipped_instead_of_silently_using_rate_one(): void
    {
        Currency::query()->updateOrCreate(['code' => 'EUR'], ['name' => 'Euro', 'symbol' => '€', 'decimals' => 2, 'is_active' => true]);
        $this->useCompany('EUR');

        // No INR->EUR rate: falls back to the tenant currency (USD), not a mislabelled EUR at 1.0.
        $this->assertSame('USD', active_currency());
    }

    /** @test */
    public function currency_with_an_exchange_rate_is_used_and_converted(): void
    {
        Currency::query()->updateOrCreate(['code' => 'EUR'], ['name' => 'Euro', 'symbol' => '€', 'decimals' => 2, 'is_active' => true]);
        ExchangeRate::create([
            'from_currency' => 'INR', 'to_currency' => 'EUR', 'rate' => 0.01, 'effective_date' => now()->subDay()->toDateString(),
        ]);
        $this->useCompany('EUR');

        $this->assertSame('EUR', active_currency());
        $this->assertEqualsWithDelta(1000.0, convert_from_base(100000), 0.001);
        $this->assertEqualsWithDelta(100000.0, convert_to_base(1000), 0.001);
    }

    /** @test */
    public function audit_command_reports_without_changing_then_fixes_with_apply(): void
    {
        $company = Company::create(['company_name' => 'Co', 'currency' => 'INR', 'is_default' => true]);

        $this->artisan('currency:audit-companies')->assertExitCode(0);
        $this->assertSame('INR', $company->fresh()->currency);

        $this->artisan('currency:audit-companies', ['--apply' => true])->assertExitCode(0);
        $this->assertSame('USD', $company->fresh()->currency);
    }
}
