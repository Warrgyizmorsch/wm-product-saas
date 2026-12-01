<?php

namespace App\Core\Tenant;

use App\Models\Tenant;
use Illuminate\Http\Request;

class TenantResolver
{
    public function resolve(Request $request): ?Tenant
    {
        $tenantKey = $request->header(config('tenancy.header'));

        if ($tenantKey) {
            return $this->findByKey($tenantKey);
        }

        $sessionTenantSlug = $request->hasSession() ? $request->session()->get('tenant_slug') : null;

        if ($sessionTenantSlug) {
            return Tenant::query()
                ->where('slug', $sessionTenantSlug)
                ->whereIn('status', Tenant::accessibleStatuses())
                ->first();
        }

        $sessionTenantId = $request->hasSession() ? $request->session()->get('tenant_id') : null;

        if ($sessionTenantId) {
            return Tenant::query()
                ->where('id', $sessionTenantId)
                ->whereIn('status', Tenant::accessibleStatuses())
                ->first();
        }

        if ($request->hasSession() && $request->user() && $request->user()->tenant_id) {
            $userTenant = Tenant::query()
                ->where('id', $request->user()->tenant_id)
                ->whereIn('status', Tenant::accessibleStatuses())
                ->first();

            if ($userTenant !== null) {
                $request->session()->put('tenant_slug', $userTenant->slug);
                $request->session()->put('tenant_id', $userTenant->id);

                return $userTenant;
            }
        }

        $host = $request->getHost();

        if (in_array($host, config('tenancy.central_domains'), true)) {
            return $this->resolveLocalFallback();
        }

        return Tenant::query()
            ->whereIn('status', Tenant::accessibleStatuses())
            ->where(function ($query) use ($host): void {
                $query->where('domain', $host)
                    ->orWhere('slug', $this->subdomainFromHost($host));
            })
            ->first();
    }

    private function findByKey(string $tenantKey): ?Tenant
    {
        return Tenant::query()
            ->whereIn('status', Tenant::accessibleStatuses())
            ->where(function ($query) use ($tenantKey): void {
                $query->where('slug', $tenantKey)
                    ->orWhere('domain', $tenantKey);
            })
            ->first();
    }

    private function resolveLocalFallback(): ?Tenant
    {
        if (! app()->environment('local')) {
            return null;
        }

        $slug = config('tenancy.local_fallback_slug');

        if ($slug) {
            $tenant = Tenant::query()
                ->where('slug', $slug)
                ->whereIn('status', Tenant::accessibleStatuses())
                ->first();

            if ($tenant !== null) {
                return $tenant;
            }
        }

        return Tenant::query()
            ->whereIn('status', Tenant::accessibleStatuses())
            ->first();
    }

    private function subdomainFromHost(string $host): string
    {
        return explode('.', $host)[0];
    }
}
