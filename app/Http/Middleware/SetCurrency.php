<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * SetCurrency Middleware
 *
 * Seeds session('active_currency') from the active company's currency (falling
 * back to the tenant's saved currency setting, then config base 'INR') so that
 * `active_currency()` and `format_currency()` automatically follow the active
 * company across all modules.
 */
class SetCurrency
{
    public function handle(Request $request, Closure $next): Response
    {
        $tenant = tenant();
        $settings = $tenant?->settings ?? [];
        $code = strtoupper((string) (company()?->currency ?: ($settings['currency'] ?? '')));

        if (currency_has_rate($code, $tenant?->id)) {
            $request->session()->put('active_currency', $code);
        } elseif (! $request->session()->has('active_currency')) {
            $request->session()->put('active_currency', config('currency.base', 'INR'));
        }

        return $next($request);
    }
}
