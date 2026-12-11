<?php

namespace Database\Seeders;

use App\Models\Tenant;
use Database\Seeders\Support\MineralOrg;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Anand Plaza Mineral demo: employees in the two new companies, copied from the original company (which is left untouched).
 * 4 employees per branch, 12 per company. Employee rows carry company_id and branch_id; the app also checks that a department
 * belongs to the same company / branch and that pay group and leave plan belong to the same company, so the setup masters an
 * employee points to are copied per company too: pay groups, salary components and structures (with items), leave plans (with
 * leave types), attendance penalties, shifts, departments (per branch) and designations (per department).
 *
 * The copies have no login (user_id empty), no reporting manager, no photo / CV, and new employee codes (APM-0001...), Aadhaar, PAN
 * and e-mail (the database needs these unique). Leave balances and attendance are not copied.
 * Safe to run again: everything is matched on its natural key and updated in place. Run through MineralDemoSeeder.
 */
class MineralEmployeesSeeder extends Seeder
{
    /** Source employee ids (original company) per branch slot. */
    private const PLAN = [
        'A' => [6, 7, 10, 11],   // Sales manager, sales executive, HR manager, accountant
        'B' => [4, 5, 8, 9],     // Production manager, production engineer, inventory manager, purchase manager
        'C' => [17, 28, 39, 41], // Production supervisor, CNC operator, press technician, prep technician
    ];

    private array $memo = [];

    private array $leaveTypeMap = [];

    public function run(): void
    {
        $tenant = Tenant::where('slug', config('tenancy.local_fallback_slug', 'demo'))->first() ?? Tenant::first();
        if (! $tenant) {
            $this->command?->error('No tenant found.');

            return;
        }

        $newCompanyIds = collect(MineralOrg::load($tenant->id))->pluck('company_id')->all();
        $sourceCompanyId = DB::table('companies')->where('tenant_id', $tenant->id)->whereNotIn('id', $newCompanyIds)->orderBy('id')->value('id');
        $source = DB::table('employees')->where('tenant_id', $tenant->id)->where('company_id', $sourceCompanyId)
            ->whereIn('id', array_merge(...array_values(self::PLAN)))->get()->keyBy('id');
        if ($source->count() < 12) {
            $this->command?->error('Source employees not found in the original company ('.$source->count().' of 12). Nothing done.');

            return;
        }

        $count = 0;
        DB::transaction(function () use ($tenant, &$count, $source) {
            foreach (MineralOrg::load($tenant->id) as $org) {
                $cid = $org['company_id'];
                $seq = 0;
                foreach ($org['branches'] as $branch) {
                    foreach (self::PLAN[$branch['slot']] as $srcId) {
                        $e = (array) $source[$srcId];
                        $seq++;
                        $code = sprintf('%s-%04d', $org['prefix'], $seq);
                        $slug = Str::slug($e['full_name'], '.');

                        $dept = $this->department((int) $e['department_id'], $cid, $branch['id'], $org['unit_id']);
                        $values = [
                            'user_id' => null, 'reporting_manager_id' => null, 'photo' => null, 'resume_path' => null,
                            'company_id' => $cid, 'business_unit_id' => $org['unit_id'], 'branch_id' => $branch['id'],
                            'department_id' => $dept,
                            'designation_id' => $this->designation((int) $e['designation_id'], $dept),
                            'pay_group_id' => $this->payGroup($e['pay_group_id'], $cid),
                            'salary_structure_id' => $this->salaryStructure($e['salary_structure_id'], $cid),
                            'leave_plan_id' => $this->leavePlan($e['leave_plan_id'], $cid),
                            'attendance_penalty_id' => $this->penalty($e['attendance_penalty_id'], $cid),
                            'shift_id' => $this->shift($e['shift_id'], $cid),
                            'employee_id' => $code,
                            'aadhaar_card_number' => sprintf('7%03d %04d %04d', array_search($org['prefix'], array_keys(MineralOrg::COMPANIES)) + 1, $seq, 1000 + $srcId),
                            'pan_card_number' => sprintf('%sZZ%04dA', $org['prefix'], $seq),
                            'personal_email' => $slug.'.'.strtolower($code).'@mineral-demo.test',
                            'office_email' => $slug.'@'.strtolower($org['prefix']).'.mineral-demo.test',
                            'created_at' => now(), 'updated_at' => now(),
                        ];
                        unset($e['id']);
                        $row = array_merge($e, $values);
                        $this->upsert('employees', ['tenant_id' => $tenant->id, 'employee_id' => $code], array_diff_key($row, ['tenant_id' => 1, 'employee_id' => 1]));
                        $count++;
                    }
                }
            }
        });

        $this->command?->info("$count employees seeded in the 2 new companies (4 per branch).");
    }

    // ---- setup masters, copied per company ---------------------------------------------------------------------

    private function payGroup(?int $old, int $cid): ?int
    {
        return $old ? $this->copyRow('pay_groups', $old, ['company_id' => $cid], ['company_id', 'name']) : null;
    }

    private function salaryComponent(int $old, int $cid): int
    {
        $src = DB::table('salary_components')->find($old);

        return $this->copyRow('salary_components', $old, ['company_id' => $cid, 'pay_group_id' => $this->payGroup($src->pay_group_id, $cid)], ['company_id', 'pay_group_id', 'code']);
    }

    private function salaryStructure(?int $old, int $cid): ?int
    {
        if (! $old) {
            return null;
        }
        $src = DB::table('salary_structures')->find($old);
        $new = $this->copyRow('salary_structures', $old, ['company_id' => $cid, 'pay_group_id' => $this->payGroup($src->pay_group_id, $cid)], ['company_id', 'name']);

        foreach (DB::table('salary_structure_items')->where('salary_structure_id', $old)->get() as $item) {
            $this->copyRow('salary_structure_items', $item->id, [
                'salary_structure_id' => $new, 'salary_component_id' => $this->salaryComponent($item->salary_component_id, $cid),
            ], ['salary_structure_id', 'salary_component_id']);
        }

        return $new;
    }

    private function leavePlan(?int $old, int $cid): ?int
    {
        if (! $old) {
            return null;
        }
        $new = $this->copyRow('leave_plans', $old, ['company_id' => $cid], ['company_id', 'name']);
        foreach (DB::table('leave_types')->where('leave_plan_id', $old)->get() as $type) {
            $this->leaveTypeMap[$cid][$type->id] = $this->copyRow('leave_types', $type->id, ['leave_plan_id' => $new], ['leave_plan_id', 'code']);
        }

        return $new;
    }

    private function penalty(?int $old, int $cid): ?int
    {
        if (! $old) {
            return null;
        }
        $src = DB::table('attendance_penalties')->find($old);
        $typeId = null;
        if ($src->leave_type_id) {
            $this->leavePlan(DB::table('leave_types')->where('id', $src->leave_type_id)->value('leave_plan_id'), $cid);
            $typeId = $this->leaveTypeMap[$cid][$src->leave_type_id] ?? null;
        }

        return $this->copyRow('attendance_penalties', $old, ['company_id' => $cid, 'leave_type_id' => $typeId], ['company_id', 'rule_type']);
    }

    private function shift(?int $old, int $cid): ?int
    {
        return $old ? $this->copyRow('production_shifts', $old, ['company_id' => $cid], ['tenant_id', 'company_id', 'code']) : null;
    }

    private function department(int $old, int $cid, int $branchId, int $unitId): int
    {
        return $this->copyRow('departments', $old, [
            'company_id' => $cid, 'branch_id' => $branchId, 'business_unit_id' => $unitId, 'head_employee_id' => null,
        ], ['company_id', 'branch_id', 'code']);
    }

    private function designation(int $old, int $newDepartmentId): int
    {
        return $this->copyRow('designations', $old, ['department_id' => $newDepartmentId], ['department_id', 'name']);
    }

    // ---- helpers -----------------------------------------------------------------------------------------------

    /** Copies row $old of $table with $over applied, or updates the copy already there (found by $key columns). Returns its id. */
    private function copyRow(string $table, int $old, array $over, array $key): int
    {
        $memoKey = $table.'|'.$old.'|'.json_encode($over);
        if (isset($this->memo[$memoKey])) {
            return $this->memo[$memoKey];
        }

        $row = (array) DB::table($table)->find($old);
        unset($row['id']);
        $values = array_merge($row, $over);
        if (array_key_exists('created_at', $values)) {
            $values['created_at'] = $values['updated_at'] = now();
        }
        $keyValues = array_intersect_key($values, array_flip($key));

        return $this->memo[$memoKey] = $this->upsert($table, $keyValues, array_diff_key($values, $keyValues));
    }

    private function upsert(string $table, array $key, array $values): int
    {
        $existing = DB::table($table)->where($key)->first();
        if ($existing) {
            DB::table($table)->where('id', $existing->id)->update($values);

            return (int) $existing->id;
        }

        return (int) DB::table($table)->insertGetId($key + $values);
    }
}
