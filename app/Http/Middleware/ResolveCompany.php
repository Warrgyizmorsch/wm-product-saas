<?php

namespace App\Http\Middleware;

use App\Core\Company\CompanyContext;
use App\Core\Company\CompanyResolver;
use App\Services\Access\AccessService;
use App\Support\Companying;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveCompany
{
    public function __construct(
        private readonly CompanyResolver $companies,
        private readonly CompanyContext $context,
        private readonly AccessService $access,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $isSuperAdmin = $user !== null && $this->access->hasRole($user, 'super_admin');

        if ($user && $user->tenant_id && ! $isSuperAdmin) {
            if (tenant_id() !== (int) $user->tenant_id) {
                $userTenant = \App\Models\Tenant::find($user->tenant_id);
                if ($userTenant) {
                    app(\App\Core\Tenant\TenantContext::class)->set($userTenant);
                    app(\App\Support\Tenancy::class)->set($userTenant);
                    if ($request->hasSession()) {
                        $request->session()->put('tenant_slug', $userTenant->slug);
                        $request->session()->put('tenant_id', $userTenant->id);
                    }
                }
            }
        }

        $tenantId = $isSuperAdmin
            ? (tenant_id() ?? $user?->tenant_id)
            : ($user?->tenant_id ?? tenant_id());

        $company = $tenantId !== null ? $this->companies->resolve($request, (int) $tenantId) : null;

        $this->context->set($company);
        app(Companying::class)->set($company);

        try {
            return $next($request);
        } finally {
            $this->context->clear();
            app(Companying::class)->clear();
        }
    }
}
