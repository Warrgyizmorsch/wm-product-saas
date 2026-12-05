<?php

use App\Core\Branch\BranchContext;
use App\Core\Company\CompanyContext;
use App\Core\Tenant\TenantContext;
use App\Domains\HRMS\Models\Branch;
use App\Domains\HRMS\Models\Company;
use App\Models\Tenant;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

if (! function_exists('clean_html')) {
    function clean_html(?string $html): string
    {
        return \App\Support\HtmlSanitizer::clean($html);
    }
}

if (! function_exists('spreadsheet_safe')) {
    /**
     * Stop a spreadsheet app from evaluating a cell as a formula (CSV/XLSX
     * injection) by prefixing a single quote.
     *
     * Numeric strings are returned untouched on purpose: report cells arrive
     * already formatted (number_format gives "-1,234.00"), and quoting those
     * would turn every negative figure into text and corrupt the export.
     */
    function spreadsheet_safe(mixed $value): mixed
    {
        if (! is_string($value) || $value === '') {
            return $value;
        }

        if (is_numeric(str_replace([',', ' '], '', $value))) {
            return $value;
        }

        return in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)
            ? "'".$value
            : $value;
    }
}

if (! function_exists('tenant')) {
    function tenant(): ?Tenant
    {
        return app(TenantContext::class)->tenant();
    }
}

if (! function_exists('tenant_id')) {
    function tenant_id(): ?int
    {
        return app(TenantContext::class)->id();
    }
}

if (! function_exists('current_tenant_id')) {
    function current_tenant_id(): ?int
    {
        return auth()->user()?->tenant_id ?? tenant_id();
    }
}

if (! function_exists('require_tenant_id')) {
    function require_tenant_id(): int
    {
        $tenantId = current_tenant_id();

        abort_if($tenantId === null, 403, 'Tenant context is required.');

        return (int) $tenantId;
    }
}

if (! function_exists('tenant_context')) {
    function tenant_context(): TenantContext
    {
        return app(TenantContext::class);
    }
}

if (! function_exists('tenant_exists')) {
    /**
     * `exists` validation limited to the current tenant's rows. Use instead of a
     * bare 'exists:table,id' for any tenant-owned table, so a request can't point
     * at another tenant's record. Fails closed when no tenant is resolved.
     */
    function tenant_exists(string $table, string $column = 'id'): \Illuminate\Validation\Rules\Exists
    {
        return \Illuminate\Validation\Rule::exists($table, $column)->where('tenant_id', tenant_id());
    }
}

if (! function_exists('tenant_storage')) {
    /** Quota-checked, usage-recorded file storage for the current tenant. */
    function tenant_storage(): \App\Domains\Platform\Services\TenantStorage
    {
        return app(\App\Domains\Platform\Services\TenantStorage::class);
    }
}

if (! function_exists('tenant_allowed_modules')) {
    /**
     * @return list<string>|null null means unrestricted (no plan gating; tenant
     *     has no plan_id linked, or that plan's features column is null)
     */
    function tenant_allowed_modules(): ?array
    {
        // Includes self-service module add-ons (see TenantModuleController) on top
        // of the plan's own list — Tenant::planModules() merges them.
        return tenant()?->planModules();
    }
}

if (! function_exists('company')) {
    function company(): ?Company
    {
        return app(CompanyContext::class)->company();
    }
}

if (! function_exists('company_id')) {
    function company_id(): ?int
    {
        return app(CompanyContext::class)->id();
    }
}

if (! function_exists('current_company_id')) {
    function current_company_id(): ?int
    {
        return auth()->user()?->company_id ?? company_id();
    }
}

if (! function_exists('company_currency')) {
    /**
     * The selected company's base (reporting) currency — what every ledger amount
     * is stored in. Not to be confused with active_currency(), the older
     * session-based display switcher used by Production/Purchase screens.
     *
     * @return array{code: string, symbol: string, name: string, decimals: int}
     */
    function company_currency(): array
    {
        $code = app(\App\Domains\Accounting\Services\CurrencyService::class)->baseCurrencyFor(company_id());
        $currency = \App\Models\Currency::query()->where('code', $code)->first(['code', 'name', 'symbol', 'decimals']);

        return [
            'code' => $code,
            'symbol' => $currency?->symbol ?? $code,
            'name' => $currency?->name ?? $code,
            'decimals' => (int) ($currency?->decimals ?? 2),
        ];
    }
}

if (! function_exists('require_company_id')) {
    function require_company_id(): int
    {
        $companyId = current_company_id();

        abort_if($companyId === null, 422, 'Company context is required.');

        return (int) $companyId;
    }
}

if (! function_exists('company_context')) {
    function company_context(): CompanyContext
    {
        return app(CompanyContext::class);
    }
}

if (! function_exists('branch')) {
    function branch(): ?Branch
    {
        return app(BranchContext::class)->branch();
    }
}

if (! function_exists('branch_id')) {
    function branch_id(): ?int
    {
        return app(BranchContext::class)->id();
    }
}

if (! function_exists('current_branch_id')) {
    function current_branch_id(): ?int
    {
        return auth()->user()?->branch_id ?? branch_id();
    }
}

if (! function_exists('require_branch_id')) {
    function require_branch_id(): int
    {
        $branchId = current_branch_id();

        abort_if($branchId === null, 422, 'Branch context is required.');

        return (int) $branchId;
    }
}

if (! function_exists('branch_context')) {
    function branch_context(): BranchContext
    {
        return app(BranchContext::class);
    }
}

if (! function_exists('tenant_branding')) {
    function tenant_branding(?Tenant $tenant = null): array
    {
        $tenant ??= tenant();

        $settings = $tenant?->settings ?? [];
        $name = $settings['display_name'] ?? $tenant?->name ?? config('app.name', 'SaaS ERP');
        $fullLogo = $settings['logo_full'] ?? null;
        $abbrLogo = $settings['logo_abbr'] ?? $settings['logo_full'] ?? null;

        return [
            'name' => $name,
            'full_logo' => tenant_branding_url($fullLogo, 'assets/images/logo-full.png'),
            'abbr_logo' => tenant_branding_url($abbrLogo, 'assets/images/logo-abbr.png'),
            'has_full_logo' => filled($fullLogo),
            'has_abbr_logo' => filled($abbrLogo),
        ];
    }
}

if (! function_exists('tenant_branding_url')) {
    function tenant_branding_url(?string $path, string $fallback): string
    {
        if (blank($path)) {
            return asset($fallback);
        }

        if (Str::startsWith($path, ['http://', 'https://', '//', 'data:'])) {
            return $path;
        }

        $path = ltrim($path, '/');

        if (Str::startsWith($path, 'storage/')) {
            return asset($path);
        }

        if (Storage::disk('public')->exists($path)) {
            return asset('storage/'.$path);
        }

        return asset($path);
    }
}

if (! function_exists('currency_has_rate')) {
    /**
     * Whether a currency is active (in config/currency.php or the currencies
     * table) and has a configured conversion rate against the base currency
     * for $tenantId. Cached on the container for the current request/test.
     */
    function currency_has_rate(string $code, ?int $tenantId = null): bool
    {
        $code = strtoupper(trim($code));
        if ($code === '') {
            return false;
        }

        if (isset(config('currency.currencies', [])[$code])) {
            return true;
        }

        $key = "{$code}|{$tenantId}";
        $cache = app()->bound('currency.supported_cache') ? app('currency.supported_cache') : [];
        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }

        $ok = false;
        try {
            $ok = \Illuminate\Support\Facades\Schema::hasTable('currencies')
                && \App\Models\Currency::query()->where('code', $code)->where('is_active', true)->exists();

            if ($ok) {
                $baseCode = strtoupper((string) config('currency.base', 'INR'));
                if ($code !== $baseCode) {
                    if ($tenantId === null) {
                        $ok = false;
                    } else {
                        app(\App\Domains\Accounting\Services\CurrencyService::class)
                            ->rate($baseCode, $code, now(), $tenantId);
                    }
                }
            }
        } catch (\Throwable) {
            $ok = false;
        }

        $cache[$key] = $ok;
        app()->instance('currency.supported_cache', $cache);

        return $ok;
    }
}

if (! function_exists('active_currency')) {
    function active_currency(): string
    {
        $tenantId = current_tenant_id();

        $companyCurrency = strtoupper((string) (company()?->currency ?? ''));
        if (currency_has_rate($companyCurrency, $tenantId)) {
            return $companyCurrency;
        }

        $sessionCurrency = strtoupper((string) (session('active_currency') ?? ''));
        if (currency_has_rate($sessionCurrency, $tenantId)) {
            return $sessionCurrency;
        }

        $tenantCurrency = strtoupper((string) (tenant()?->settings['currency'] ?? ''));
        if (currency_has_rate($tenantCurrency, $tenantId)) {
            return $tenantCurrency;
        }

        return config('currency.base', 'INR');
    }
}

if (! function_exists('active_currency_info')) {
    function active_currency_info(): array
    {
        $code = active_currency();
        $currencies = config('currency.currencies', []);

        if (isset($currencies[$code])) {
            return $currencies[$code];
        }

        $baseCode = strtoupper((string) config('currency.base', 'INR'));
        $tenantId = current_tenant_id();
        $cacheKey = "{$code}|{$tenantId}";

        $cache = app()->bound('currency.info_cache') ? app('currency.info_cache') : [];
        if (isset($cache[$cacheKey])) {
            return $cache[$cacheKey];
        }

        $currency = null;
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('currencies')) {
                $currency = \App\Models\Currency::query()->where('code', $code)->first(['code', 'name', 'symbol']);
            }
        } catch (\Throwable) {
            $currency = null;
        }

        if ($currency !== null) {
            $rate = 1.0;
            if ($code !== $baseCode && $tenantId !== null) {
                try {
                    $rate = app(\App\Domains\Accounting\Services\CurrencyService::class)
                        ->rate($baseCode, $code, now(), (int) $tenantId);
                } catch (\Throwable) {
                    $rate = 1.0;
                }
            }

            $cache[$cacheKey] = [
                'code' => $code,
                'name' => $currency->name,
                'symbol' => $currency->symbol,
                'rate' => $rate,
                'position' => 'prefix',
            ];
            app()->instance('currency.info_cache', $cache);

            return $cache[$cacheKey];
        }

        return $currencies[$baseCode] ?? [
            'code' => 'INR',
            'name' => 'Indian Rupee',
            'symbol' => '₹',
            'rate' => 1.0,
            'position' => 'prefix',
        ];
    }
}

if (! function_exists('active_currency_symbol')) {
    function active_currency_symbol(): string
    {
        return active_currency_info()['symbol'] ?? '₹';
    }
}

if (! function_exists('active_currency_rate')) {
    function active_currency_rate(): float
    {
        return (float) (active_currency_info()['rate'] ?? 1.0);
    }
}

if (! function_exists('convert_from_base')) {
    function convert_from_base($amountInBase): float
    {
        if ($amountInBase === null || $amountInBase === '') {
            return 0.0;
        }

        return (float) $amountInBase * active_currency_rate();
    }
}

if (! function_exists('convert_to_base')) {
    function convert_to_base($amountInActiveCurrency): float
    {
        if ($amountInActiveCurrency === null || $amountInActiveCurrency === '') {
            return 0.0;
        }

        $rate = active_currency_rate();
        if ($rate <= 0) {
            return (float) $amountInActiveCurrency;
        }

        return (float) $amountInActiveCurrency / $rate;
    }
}

if (! function_exists('format_indian_number')) {
    function format_indian_number(float|int $value, int $decimals = 2): string
    {
        $absVal = abs((float) $value);
        $parts = explode('.', sprintf('%.' . $decimals . 'f', $absVal));
        $intPart = $parts[0];
        $decPart = isset($parts[1]) && $decimals > 0 ? '.' . $parts[1] : '';

        if (strlen($intPart) <= 3) {
            $formattedInt = $intPart;
        } else {
            $lastThree = substr($intPart, -3);
            $rest = substr($intPart, 0, -3);
            $restFormatted = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);
            $formattedInt = $restFormatted . ',' . $lastThree;
        }

        return $formattedInt . $decPart;
    }
}

if (! function_exists('decimal_is_whole')) {
    /** True when the value has no digits after the decimal point at the given precision (e.g. 15.00001 at 4 → true). */
    function decimal_is_whole($value, int $decimals = 4): bool
    {
        $r = round((float) $value, $decimals);

        return $r == floor($r);
    }
}

if (! function_exists('format_decimal')) {
    /**
     * Display rule for precise figures (times, rates, quantities): 4 decimals when there are decimal digits,
     * none when the value is whole — 11.5 → "11.5000", 0.0167 → "0.0167", 15 → "15", 0 → "0".
     */
    function format_decimal($value, int $decimals = 4, string $thousandsSep = ''): string
    {
        $v = (float) ($value ?? 0);
        if (decimal_is_whole($v, $decimals)) {
            $decimals = 0;
        }

        return number_format($v, $decimals, '.', $thousandsSep);
    }
}

if (! function_exists('format_currency')) {
    function format_currency($amountInBase, int $decimals = 2, bool $includeSymbol = true): string
    {
        if ($amountInBase === null || $amountInBase === '') {
            $val = 0.0;
        } else {
            $val = convert_from_base($amountInBase);
        }

        $code = active_currency();
        $isNegative = $val < 0;

        // Precise figures (4+ decimals, no-rounding rule): a whole number is shown without decimals (₹15, not ₹15.0000)
        if ($decimals >= 4 && decimal_is_whole($val, $decimals)) {
            $decimals = 0;
        }

        if ($code === 'INR') {
            $formatted = format_indian_number($val, $decimals);
        } else {
            $formatted = number_format(abs($val), $decimals);
        }

        if (! $includeSymbol) {
            return ($isNegative ? '-' : '') . $formatted;
        }

        $info = active_currency_info();
        $symbol = $info['symbol'] ?? '₹';
        $position = $info['position'] ?? 'prefix';

        if ($position === 'suffix') {
            return ($isNegative ? '-' : '') . $formatted . ' ' . $symbol;
        }

        return ($isNegative ? '-' : '') . $symbol . $formatted;
    }
}

if (! function_exists('cost_per_unit_value')) {
    /**
     * Cost per unit with the zero-output rule (WC-23 rule 5):
     * output > 0 → cost ÷ output (4 decimals); output = 0 and cost > 0 → null ("N/A"); both 0 → 0.
     */
    function cost_per_unit_value($cost, $output): ?float
    {
        $cost = (float) $cost;
        $output = (float) $output;
        if ($output > 0) {
            return round($cost / $output, 4);
        }

        return $cost > 0 ? null : 0.0;
    }
}

if (! function_exists('format_cost_per_unit')) {
    /**
     * Display a cost-per-unit figure. null → "N/A" with an explanation tooltip (WC-23 rule 5).
     * Not rounded to 2 decimals (no-rounding rule) — shown with 4.
     *
     * @param  float|null  $valueInBase  cost per unit in base currency, or null when it cannot be calculated
     * @param  float|null  $dailyCostInBase  daily cost being incurred (for the tooltip)
     */
    function format_cost_per_unit($valueInBase, $dailyCostInBase = null, string $suffix = ' / unit'): string
    {
        if ($valueInBase === null) {
            $tip = 'Output is 0 — cost per unit cannot be calculated.';
            if ($dailyCostInBase !== null && (float) $dailyCostInBase > 0) {
                $tip .= ' Daily cost ' . format_currency($dailyCostInBase) . ' is being incurred with no production.';
            }

            return '<span class="text-warning fw-semibold" data-bs-toggle="tooltip" title="' . e($tip) . '">N/A</span>';
        }

        return e(format_currency($valueInBase, 4)) . e($suffix);
    }
}

if (! function_exists('hours_to_decimal')) {
    /**
     * Convert H.MM format (where .MM is 00-59 minutes) or H:MM into decimal hours for costing.
     * E.g. 0.09 (9 mins) -> 0.15, 1.25 (1 hr 25 mins) -> 1.4167, 2.5 (decimal) -> 2.5, "1:30" -> 1.5
     */
    function hours_to_decimal($hmm): float
    {
        if (is_string($hmm) && str_contains($hmm, ':')) {
            $parts = explode(':', trim($hmm));
            $h = (int) ($parts[0] ?? 0);
            $m = (int) ($parts[1] ?? 0);
            return (float) ($h + ($m / 60.0));
        }

        $val = (float) ($hmm ?: 0.0);
        $str = (string) $val;
        $dotPos = strpos($str, '.');

        // If 1 decimal digit (e.g. 2.5, 0.5, 1.8), it is standard decimal hours
        if ($dotPos !== false && strlen(substr($str, $dotPos + 1)) === 1) {
            return $val;
        }

        $h = (int) floor($val);
        $m = (int) round(($val - $h) * 100);

        if ($m >= 60) {
            return $val;
        }

        return (float) ($h + ($m / 60.0));
    }
}

if (! function_exists('format_hours')) {
    /**
     * Format hours such that the decimal part represents actual minutes (00-59),
     * ensuring it never exceeds .59.
     *
     * Example: 0.25 (decimal) -> "0.15 hrs" (15 minutes)
     *          0.50 (decimal) -> "0.30 hrs" (30 minutes)
     *          1.75 (decimal) -> "1.45 hrs" (1 hour, 45 minutes)
     *          2.50 (decimal) -> "2.30 hrs" (2 hours, 30 minutes)
     *          "43.50 hrs"    -> "43.50 hrs" (idempotent, never double-converted)
     */
    function format_hours($val, bool $includeSuffix = true): string
    {
        if ($val === null || $val === '' || $val === false) {
            return $includeSuffix ? '0.00 hrs' : '0.00';
        }

        // If already formatted with suffix (e.g. "43.50 hrs"), return as is (idempotent)
        if (is_string($val) && preg_match('/hrs?$/i', trim($val))) {
            return $includeSuffix ? trim($val) : preg_replace('/\s*hrs?$/i', '', trim($val));
        }

        if (is_array($val) || $val instanceof \Traversable) {
            $totalMinutes = 0;
            foreach ($val as $item) {
                $hVal = is_object($item) ? ($item->worked_hours ?? 0) : (is_array($item) ? ($item['worked_hours'] ?? 0) : $item);
                $totalMinutes += (int) round(hours_to_decimal($hVal) * 60);
            }
            $hours = intdiv($totalMinutes, 60);
            $minutes = $totalMinutes % 60;
            $formatted = sprintf('%d.%02d', $hours, $minutes);
            return $includeSuffix ? $formatted . ' hrs' : $formatted;
        }

        $raw = trim((string) $val);
        $rawNum = preg_replace('/[^\d.]/', '', $raw);
        $f = (float) ($rawNum ?: 0.0);

        // Standard decimal hours to clock minutes conversion:
        // Any calculation or backend sending decimal hours (e.g. 0.25 = 15m, 0.5 = 30m, 1.75 = 1h45m, 2.5 = 2h30m)
        $totalMinutes = (int) round($f * 60);
        $hours = intdiv($totalMinutes, 60);
        $minutes = $totalMinutes % 60;

        $formatted = sprintf('%d.%02d', $hours, $minutes);

        return $includeSuffix ? $formatted . ' hrs' : $formatted;
    }
}

if (! function_exists('format_duration')) {
    /**
     * Format minutes into human-readable clock duration string (e.g. "1h 15m 30s", "11m 30s", "12s").
     *
     * Example: 0.20  -> "12s"
     *          0.19  -> "11s"
     *          1.36  -> "1m 22s"
     *          8.50  -> "8m 30s"
     *          11.50 -> "11m 30s"
     *          29.09 -> "29m 05s"
     *          60.00 -> "1h"
     *          90.00 -> "1h 30m"
     */
    function format_duration($minutes, bool $includeSeconds = true): string
    {
        if ($minutes === null || $minutes === '' || (float) $minutes <= 0.0) {
            return '0s';
        }

        $mFloat = (float) $minutes;
        if ($mFloat * 60 < 1) {
            return '< 1s'; // anything under 1 second (0.6s too — never rounded up to "1s")
        }
        $totalSeconds = (int) round($mFloat * 60);

        $hours = intdiv($totalSeconds, 3600);
        $remainingSecs = $totalSeconds % 3600;
        $mins = intdiv($remainingSecs, 60);
        $secs = $remainingSecs % 60;

        if ($hours > 0) {
            if ($mins > 0 && $secs > 0 && $includeSeconds) {
                return sprintf('%dh %dm %02ds', $hours, $mins, $secs);
            }
            if ($mins > 0) {
                return sprintf('%dh %dm', $hours, $mins);
            }
            if ($secs > 0 && $includeSeconds) {
                return sprintf('%dh %02ds', $hours, $secs);
            }
            return sprintf('%dh', $hours);
        }

        if ($mins > 0) {
            if ($secs > 0 && $includeSeconds) {
                return sprintf('%dm %02ds', $mins, $secs);
            }
            return sprintf('%dm', $mins);
        }

        return sprintf('%ds', $secs);
    }
}

if (! function_exists('billing_organization_details')) {
    /**
     * Resolves dynamic corporate billing/seller organization details
     * from Company, Branch, GstConfiguration or Tenant with intelligent fallbacks.
     *
     * @param object|null $model
     * @return array{
     *     name: string,
     *     legal_name: string|null,
     *     avatar_char: string,
     *     unit_subtext: string,
     *     address: string,
     *     gstin: string,
     *     state_code: string,
     *     state_name: string,
     *     email: string|null,
     *     phone: string|null
     * }
     */
    function billing_organization_details(?object $model = null): array
    {
        $comp = ($model && method_exists($model, 'company')) ? $model->company : null;
        $comp = $comp ?: company();
        if (! $comp && class_exists(\App\Domains\HRMS\Models\Company::class)) {
            $comp = \App\Domains\HRMS\Models\Company::withoutGlobalScopes()
                ->where('tenant_id', tenant('id'))
                ->orderByDesc('is_default')
                ->first();
        }

        $warehouse = ($model && method_exists($model, 'warehouse')) ? $model->warehouse : null;
        $branch = ($model && method_exists($model, 'branch')) ? $model->branch : null;
        if (! $branch && $warehouse && method_exists($warehouse, 'branch')) {
            $branch = $warehouse->branch;
        }
        if (! $comp && $warehouse && method_exists($warehouse, 'company')) {
            $comp = $warehouse->company;
        }
        $tenant = tenant();

        $gstConfig = null;
        if (class_exists(\App\Models\GstConfiguration::class)) {
            $gstQuery = \App\Models\GstConfiguration::query()
                ->where('tenant_id', $tenant?->id ?? 1)
                ->where('is_active', true);
            if ($comp?->id) {
                $gstQuery->where(function ($q) use ($comp) {
                    $q->where('company_id', $comp->id)->orWhereNull('company_id');
                });
            }
            $gstConfig = $gstQuery->orderByDesc('is_default')->first();
        }

        // 1. Organization Name
        $name = $comp?->legal_name
            ?: ($comp?->company_name
            ?: ($tenant?->billing_name ?: ($tenant?->name ?: '')));

        // 2. Address Line
        $addrLine = $warehouse?->address
            ?: ($branch?->address
            ?: ($comp?->address
            ?: ($gstConfig?->address_line1
            ?: ($tenant?->billing_address ?: ''))));

        $city = $branch?->city
            ?: ($comp?->city
            ?: ($gstConfig?->city ?: ''));

        $pincode = $branch?->postal_code
            ?: ($comp?->postal_code
            ?: ($gstConfig?->pincode ?: ''));

        $state = $comp?->state
            ?: ($branch?->state
            ?: ($tenant?->billing_state ?: ''));

        $country = $branch?->country
            ?: ($comp?->country ?: null);

        $parts = array_filter([$addrLine, $city, $pincode, $state]);
        if (! empty($parts) && $country) {
            $parts[] = $country;
        }
        $address = ! empty($parts)
            ? implode(', ', $parts)
            : null;

        // 3. GSTIN & State
        $gstin = $comp?->gst_number
            ?: ($gstConfig?->seller_gstin
            ?: ($tenant?->billing_gstin ?: null));

        $stateCode = ($gstin && strlen($gstin) >= 2 && is_numeric(substr($gstin, 0, 2)))
            ? substr($gstin, 0, 2)
            : ($gstConfig?->state_code ?: null);

        $stateName = $comp?->state ?: ($branch?->state ?: ($tenant?->billing_state ?: ($stateCode ? \App\Domains\Accounting\Support\GstStates::name($stateCode) : null)));

        // 4. Contact Email & Phone
        $email = $comp?->email
            ?: ($branch?->email
            ?: ($gstConfig?->contact_email ?: ($tenant?->billing_email ?: null)));

        $phone = $comp?->phone
            ?: ($branch?->phone
            ?: ($gstConfig?->contact_phone ?: ($tenant?->billing_phone ?: null)));

        return [
            'name'         => $name,
            'legal_name'   => $comp?->legal_name,
            'avatar_char'  => $name ? strtoupper(substr($name, 0, 1)) : '',
            'unit_subtext' => $branch?->name ? $branch->name . ' Billing Unit' : null,
            'address'      => $address,
            'gstin'        => $gstin,
            'state_code'   => $stateCode,
            'state_name'   => $stateName,
            'email'        => $email,
            'phone'        => $phone,
        ];
    }
}





if (! function_exists('qty_format')) {
    /**
     * Production quantity display (rule G1, "no rounding — show the truth"):
     * whole numbers without decimals, anything else with 4 decimals. Never rounded to 2.
     */
    function qty_format(int|float|string|null $value): string
    {
        $v = (float) $value;
        if (abs($v - round($v)) < 0.00005) {
            return number_format(round($v), 0);
        }

        return number_format($v, 4);
    }
}
