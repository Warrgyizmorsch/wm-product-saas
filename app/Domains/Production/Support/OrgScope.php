<?php

namespace App\Domains\Production\Support;

use App\Core\Branch\BranchContext;
use App\Core\Company\CompanyContext;
use App\Domains\HRMS\Models\Branch;
use App\Domains\HRMS\Models\Company;
use App\Models\User;

/**
 * Resolves (company_id, branch_id) for Production writes when middleware or
 * callers omit them: explicit value -> active context -> user -> tenant default.
 */
final class OrgScope
{
    /** @return array{0: ?int, 1: ?int} */
    public static function resolve(int $tenantId, ?int $companyId = null, ?int $branchId = null, ?int $userId = null): array
    {
        $companyId = $companyId ?: (company_id() ?? app(CompanyContext::class)->id());
        $branchId  = $branchId  ?: (branch_id() ?? app(BranchContext::class)->id());

        $companyId = $companyId ?: self::branchCompanyId($tenantId, $branchId);

        if ((! $companyId || ! $branchId) && ($user = self::resolveUser($tenantId, $userId))) {
            if (! $companyId && $user->company_id) {
                $companyId = (int) $user->company_id;
            }
            if (! $branchId && $user->branch_id) {
                $userBranchCompany = self::branchCompanyId($tenantId, (int) $user->branch_id);
                if ($userBranchCompany && (! $companyId || $userBranchCompany === (int) $companyId)) {
                    $branchId = (int) $user->branch_id;
                    $companyId = $companyId ?: $userBranchCompany;
                }
            }
        }

        if (! $companyId) {
            $companyId = Company::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->orderByDesc('is_default')
                ->orderBy('id')
                ->value('id');
        }

        if ($companyId && ! $branchId) {
            $branchId = Branch::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('company_id', $companyId)
                ->orderByDesc('is_default')
                ->orderBy('id')
                ->value('id');
        }

        return [
            $companyId !== null ? (int) $companyId : null,
            $branchId !== null ? (int) $branchId : null,
        ];
    }

    private static function branchCompanyId(int $tenantId, ?int $branchId): ?int
    {
        if (! $branchId) {
            return null;
        }

        $id = Branch::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', $branchId)
            ->value('company_id');

        return $id !== null ? (int) $id : null;
    }

    private static function resolveUser(int $tenantId, ?int $userId): ?User
    {
        $authUser = auth()->user();
        if ($authUser instanceof User && ($userId === null || (int) $authUser->id === $userId) && (int) $authUser->tenant_id === $tenantId) {
            return $authUser;
        }

        return $userId
            ? User::withoutGlobalScopes()->where('tenant_id', $tenantId)->find($userId)
            : null;
    }
}
