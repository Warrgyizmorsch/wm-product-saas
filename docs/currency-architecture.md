# Currency Architecture & Flow Guide

This document explains how currency works across the ERP, how Tenant and Company (Legal Entity) currencies are resolved, and how each module stores, converts, and displays monetary amounts.

---

## 1. High-Level Architecture

The ERP uses two complementary currency layers:

1. **Operational / UI Currency (`active_currency()`, `format_currency()`, `convert_to_base()`, `convert_from_base()`)**
   - Used by **Sales, Purchase, CRM, Inventory, Production, Projects, HRMS, and Visitor**.
   - **Priority order** (resolved in `app/helpers.php` and `app/Http/Middleware/SetCurrency.php`):
     1. Active **Company** currency (`company()?->currency`)
     2. Session currency (`session('active_currency')`)
     3. **Tenant** setting (`tenant()?->settings['currency']`)
     4. Fallback base currency (`config('currency.base', 'INR')`)
   - Amounts are **normalized to `INR` (`config('currency.base')`) on save** via `convert_to_base()`, and **converted back to the active currency on display/export/edit** via `convert_from_base()` / `format_currency()`.

2. **Accounting / Ledger Functional Currency (`company_currency()`, `App\Domains\Accounting\Services\CurrencyService`)**
   - Used by **Accounting** (`JournalService`, Balance Sheet, P&L, Trial Balance, Bank Reconciliation, and the top header pill in `ShellContext`).
   - Always reads the active legal entity's `companies.currency` via `CurrencyService::baseCurrencyFor(company_id())`.
   - **Never** applies `convert_to_base()` or `config/currency.php` display rates to ledger journals.

---

## 2. Currency Master Data & Rates

| Source | Scope | Purpose |
| :--- | :--- | :--- |
| `currencies` table (`App\Models\Currency`) | Global (shared across all tenants) | ISO 4217 currency master (`code`, `name`, `symbol`, `decimals`, `is_active`). Seeded by `Database\Seeders\CurrencySeeder` and managed at **Platform → Currencies** (`Platform\CurrencyController`). |
| `config/currency.php` | Application config | Static rates relative to `INR` for `INR` (`1.0`), `USD` (`0.011765`), and `BGN` (`0.021176`), plus `prefix`/`suffix` symbol position. |
| `exchange_rates` table (`ExchangeRate`) | Tenant-owned | Market exchange rates per tenant (`from_currency`, `to_currency`, `rate`, `effective_date`), entered manually or synced via `ExchangeRateSyncService` (`FrankfurterProvider`). |

### Rate Requirement for Non-Config Currencies
`active_currency()` only accepts a currency outside `config/currency.php` (i.e. not `INR`/`USD`/`BGN`) when it is active in `currencies` **and** an `INR → code` rate exists in `exchange_rates` for the tenant. Without a rate it skips that source and falls through to the next one (session → tenant → base `INR`). This prevents amounts being saved unconverted (rate `1.0`) while labelled in a foreign currency. To use such a currency (e.g. `EUR`), add the rate under **Accounting → Exchange Rates** first. The check is cached per request.

### How `active_currency_info()` Resolves Symbol & Rate
In `app/helpers.php`:
1. If the active currency code exists in `config('currency.currencies')` (`INR`, `USD`, `BGN`), that config entry is returned directly.
2. Otherwise, `active_currency_info()` looks up `code`, `name`, and `symbol` from the `currencies` table and attempts to fetch the latest rate from `INR` → `code` via `CurrencyService::rate()` (falling back safely to `1.0` if no exchange rate row exists in `exchange_rates`). Results are cached per request.

---

## 3. Tenant & Company Creation Flow

1. **Creating a Tenant (`Platform\TenantController` → `TenantService`)**
   - The Tenant form (`resources/views/modules/platform/tenants/partials/form-fields.blade.php`) stores the chosen currency in `tenants.settings['currency']` (default `'INR'`).
   - Each currency option is annotated with `data-has-rate` via `currency_has_rate($code, $tenant?->id)`. If a currency without a configured rate is selected, an inline warning (`__('ui.currency_rate_missing_ui')`) appears immediately (for both native `change` and Select2/jQuery `change`), the Submit button is disabled, and `TenantController::validated()` rejects it. On Edit, an existing tenant's unchanged currency remains submittable while still showing the warning if unconfigured.
   - **New-tenant rate constraint:** Because `exchange_rates` is tenant-owned (`tenant_id`), a brand-new tenant (`$tenant->id === null`) has no `exchange_rates` rows yet. At creation time, `currency_has_rate()` only passes for currencies defined in `config/currency.php` (`INR`, `USD`, `BGN`). Other Tenant dropdown currencies (`EUR`, `GBP`, `AED`, `SGD`, `AUD`, `CAD`) require either adding them to `config/currency.php` or creating the tenant in `INR`/`USD` first, adding the rate in `exchange_rates`, and then updating both the tenant and its default company.
   - `TenantService::create()` runs `TenantProvisioner::provision()` → `DefaultOrganization::ensure()`.
   - `DefaultOrganization::ensure()` creates the tenant's **default Company** (`is_default = true`) with `companies.currency` copied from `tenants.settings['currency']`. Note that `DefaultOrganization::ensure()` only sets `companies.currency` when the default company does not exist yet; editing the tenant's currency later does not overwrite an existing company's currency.

2. **Creating Additional Companies (`HRMS\OrgController` & `OrgApiController`)**
   - The Legal Entity form (`company-form-fields.blade.php`) loads all active currencies from the `currencies` table, along with `$currenciesWithRate` (via `currency_has_rate($code, current_tenant_id())`).
   - On **Add Company**, it pre-selects `tenant()?->settings['currency'] ?? 'INR'`, and allows choosing any active currency with a configured rate.
   - In `legal-entities.blade.php`, selecting a currency without a configured rate (`data-has-rate="0"`) immediately shows `__('ui.currency_rate_missing_ui')` and disables the modal Submit button. On Edit, keeping the company's existing unchanged currency remains submittable.
   - Validation in `OrgController::storeCompany()`, `OrgController::updateCompany()`, and `OrgApiController::resolveValidatedCurrency()` enforces active `currencies` membership and `currency_has_rate()`.

3. **Existing Companies Created Before This Architecture**
   - `companies.currency` defaulted to `INR`, so older default companies may disagree with `tenants.settings['currency']`. Since the company currency now wins, such a tenant would display (and convert) in `INR`.
   - Run `php artisan currency:audit-companies` to list mismatches (read-only). Add `--apply` to set the default company currency to the tenant currency. Stored amounts are always INR, so this restores the previous display without altering data.
   - Companies that already have journals (`SKIPPED (has journals)`) or whose target currency has no configured rate (`SKIPPED (no rate)`) are **never** changed by `--apply`. Use `--tenant=<id>` to limit to one tenant.

4. **Request Lifecycle (`ResolveCompany` + `SetCurrency`)**
   - `ResolveCompany` (`app/Http/Middleware/ResolveCompany.php`) resolves the active `Company` from `X-Company-Id` / `X-Company` header, `company_id` input, `session('company_id')`, `user->company_id`, or the tenant's default company.
   - `SetCurrency` (`app/Http/Middleware/SetCurrency.php`) syncs `session('active_currency')` when the currency is valid in `config/currency.php` or active in `currencies`.
   - `active_currency()` checks `company()?->currency` first so switching companies takes effect immediately even when `SetCurrency` runs before route-level `ResolveCompany`.

---

## 4. Module Implementation Rules (Avoiding Double-Conversion)

### Standard Operational Modules (Sales, Purchase, CRM, Inventory, Production, Projects, HRMS)
- **Save / Update:** Pass user-entered monetary inputs through `convert_to_base((float) $value)` before persisting.
- **Display (Views, PDFs, Emails):** Format stored values using `format_currency($amount)` (which calls `convert_from_base()`).
- **Edit Form Prefills & Exports:** Use `round(convert_from_base((float) $amount), 2)` so inputs and CSV/Excel exports show the active currency's value.
- **DomPDF Rupee Symbol (`₹`):** For PDFs rendered with DomPDF (`pdf_payslip.blade.php`, `pdf_payslips_range.blade.php`, `sales/payments/pdf.blade.php`), use `&#8377;` when `active_currency() === 'INR'`.

### Key Integration Rules
- **Projects → Sales Invoice (`ProjectBillingService::generateDraftInvoice`):**
  `SalesInvoiceCreationService::createDraftInvoice()` already calls `convert_to_base()` on `unit_price`. Therefore, `ProjectBillingService` passes `round(convert_from_base(...), 2)` into `createDraftInvoice()` to prevent double-conversion.
- **Milestone Percentage Calculation (`MilestoneService`):**
  When `billing_amount` is derived from `billing_percentage * $project->budget_amount`, `$project->budget_amount` is already in base currency and must **not** be passed through `convert_to_base()`. Only direct user-entered `billing_amount` values are converted.
- **Travel & Expense Paying Account Balances (`TravelExpenseApiController`):**
  Bank/cash ledger balances returned by `PayrollAccountingService::balance()` are already in `company_currency()`, so they are formatted with `company_currency()['symbol']` rather than `format_currency()`.

---

## 5. Key Files Reference

| File | Responsibility |
| :--- | :--- |
| `app/helpers.php` | `company_currency()`, `currency_has_rate()`, `active_currency()`, `active_currency_info()`, `active_currency_symbol()`, `active_currency_rate()`, `convert_from_base()`, `convert_to_base()`, `format_currency()` |
| `app/Http/Middleware/SetCurrency.php` | Syncs `session('active_currency')` from active company / tenant |
| `app/Http/Middleware/ResolveCompany.php` | Resolves `company()` / `company_id()` per request |
| `config/currency.php` | Base currency (`INR`) and static rates for `INR`, `USD`, `BGN` |
| `app/Models/Currency.php` | Global ISO 4217 `currencies` table model |
| `database/seeders/CurrencySeeder.php` | Seeds ISO 4217 currencies |
| `app/Domains/Platform/Controllers/CurrencyController.php` | Platform Admin CRUD & status toggle for `currencies` |
| `app/Domains/Platform/Controllers/TenantController.php` | Tenant CRUD & `currency_has_rate()` validation |
| `app/Core/Tenant/DefaultOrganization.php` | Creates default Company on Tenant provisioning with Tenant's currency |
| `app/Domains/HRMS/Controllers/OrgController.php` | Company CRUD, `$currenciesWithRate`, `currencies` & `currency_has_rate()` validation |
| `app/Domains/HRMS/Controllers/Api/OrgApiController.php` | Company API CRUD & `resolveValidatedCurrency()` (`currencies` + `currency_has_rate()`) |
| `app/Console/Commands/AuditCompanyCurrency.php` | `php artisan currency:audit-companies [--apply]` — reports/fixes default companies whose currency differs from the tenant's (skips journals and rate-less currencies) |
| `lang/{en,hi,bg}/ui.php` | Translated currency warning and validation strings (`currency_rate_missing_*`, `currency_invalid_or_inactive`) |
| `app/Domains/Accounting/Services/CurrencyService.php` | Ledger base currency & `exchange_rates` conversion |
| `app/Domains/Accounting/Controllers/ExchangeRateController.php` | Tenant exchange rates & Frankfurter sync |
