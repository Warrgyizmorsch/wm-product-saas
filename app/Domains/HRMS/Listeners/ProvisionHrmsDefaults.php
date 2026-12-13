<?php

namespace App\Domains\HRMS\Listeners;

use App\Core\Tenant\Events\TenantProvisioning;
use App\Domains\HRMS\Models\Department;
use App\Domains\HRMS\Models\Designation;

/**
 * Minimal starter organization masters for a new tenant: departments and
 * designations, scoped to the tenant's default company/branch from the
 * TenantProvisioning event (see DefaultOrganization).
 *
 * Idempotent: every create is guarded by firstOrCreate keyed on tenant_id + a
 * natural key, so re-running never duplicates rows.
 */
class ProvisionHrmsDefaults
{
    /** name => code */
    private const DEPARTMENTS = [
        'Administration' => 'ADMIN',
        'Sales' => 'SALES',
        'Operations' => 'OPS',
        'Finance' => 'FIN',
    ];

    /** name => level */
    private const DESIGNATIONS = [
        'Manager' => 'L3',
        'Executive' => 'L1',
    ];

    public function handle(TenantProvisioning $event): void
    {
        $departments = $this->provisionDepartments($event);
        $this->provisionDesignations($event, $departments);
    }

    /** @return array<string, Department> */
    private function provisionDepartments(TenantProvisioning $event): array
    {
        $departments = [];

        foreach (self::DEPARTMENTS as $name => $code) {
            $departments[$name] = Department::query()->firstOrCreate(
                ['tenant_id' => $event->tenantId, 'branch_id' => $event->branchId, 'code' => $code],
                [
                    'company_id' => $event->companyId,
                    'name' => $name,
                    'status' => true,
                ],
            );
        }

        return $departments;
    }

    /** @param array<string, Department> $departments */
    private function provisionDesignations(TenantProvisioning $event, array $departments): void
    {
        foreach ($departments as $department) {
            foreach (self::DESIGNATIONS as $name => $level) {
                Designation::query()->firstOrCreate(
                    ['tenant_id' => $event->tenantId, 'department_id' => $department->id, 'name' => $name],
                    ['level' => $level, 'status' => true],
                );
            }
        }
    }
}
