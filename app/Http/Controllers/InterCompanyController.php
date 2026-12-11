<?php

namespace App\Http\Controllers;

use App\Services\InterCompany\InterCompanyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InterCompanyController extends Controller
{
    public function __construct(
        private readonly InterCompanyService $interCompany,
    ) {
    }

    /**
     * Check whether a given company (by ID, GSTIN, name, or email) exists
     * in the current tenant's companies database.
     */
    public function check(Request $request): JsonResponse
    {
        $tenantId = current_tenant_id() ?? tenant_id();
        abort_if($tenantId === null, 403, 'Tenant context is required.');

        $result = $this->interCompany->checkSelfCompanyInput((int) $tenantId, $request->all());

        return response()->json([
            'success' => true,
            ...$result,
        ]);
    }

    /**
     * List the current tenant's companies for self-company dropdowns.
     */
    public function options(Request $request): JsonResponse
    {
        $tenantId = current_tenant_id() ?? tenant_id();
        abort_if($tenantId === null, 403, 'Tenant context is required.');

        $excludeCurrent = $request->boolean('exclude_current', false);
        $activeCompanyId = company_id() ?? current_company_id();
        $filterCompanyId = $excludeCurrent ? $activeCompanyId : null;

        $companies = $this->interCompany->tenantCompanies((int) $tenantId, $filterCompanyId)
            ->map(fn ($c) => [
                'id' => $c->id,
                'company_name' => $c->company_name,
                'legal_name' => $c->legal_name,
                'gst_number' => $c->gst_number,
                'email' => $c->email,
                'phone' => $c->phone,
                'address' => $c->address,
                'is_current' => $activeCompanyId !== null && (int) $activeCompanyId === (int) $c->id,
            ])
            ->values();

        return response()->json([
            'success' => true,
            'data' => $companies,
        ]);
    }
}
