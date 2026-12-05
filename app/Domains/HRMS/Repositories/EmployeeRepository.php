<?php

namespace App\Domains\HRMS\Repositories;

use App\Domains\HRMS\Models\AttendancePenalty;
use App\Domains\HRMS\Models\Branch;
use App\Domains\HRMS\Models\BusinessUnit;
use App\Domains\HRMS\Models\Company;
use App\Domains\HRMS\Models\Department;
use App\Domains\HRMS\Models\Designation;
use App\Domains\HRMS\Models\Employee;
use App\Domains\HRMS\Models\LeavePlan;
use App\Domains\HRMS\Models\PayGroup;
use App\Domains\HRMS\Models\SalaryStructure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class EmployeeRepository implements EmployeeRepositoryInterface
{
    public function getDirectoryData(array $inputs): array
    {
        $filters = [
            'search' => trim((string) ($inputs['search'] ?? '')),
            'company_id' => isset($inputs['company_id']) ? (int) $inputs['company_id'] : null,
            'department_id' => isset($inputs['department_id']) ? (int) $inputs['department_id'] : null,
            'status' => isset($inputs['status']) && $inputs['status'] !== '' ? (string) $inputs['status'] : null,
            'sort' => !empty($inputs['sort']) ? (string) $inputs['sort'] : 'name_asc',
        ];

        $employeesQuery = Employee::query()
            ->with(['company', 'businessUnit', 'branch', 'department', 'designation', 'payGroup', 'salaryStructure', 'leavePlan', 'attendancePenalty']);
        app(\App\Domains\HRMS\Services\HrmsScopeService::class)->applyEmployeeScope($employeesQuery, auth()->user());

        $employees = $employeesQuery
            ->when($filters['search'], function ($query, string $search): void {
                $query->where(function ($inner) use ($search): void {
                    $inner->where('full_name', 'like', "%{$search}%")
                        ->orWhere('employee_id', 'like', "%{$search}%")
                        ->orWhere('personal_email', 'like', "%{$search}%")
                        ->orWhere('office_email', 'like', "%{$search}%")
                        ->orWhere('personal_mobile_number', 'like', "%{$search}%")
                        ->orWhereHas('user', function ($uq) use ($search) {
                            $uq->where('email', 'like', "%{$search}%")
                               ->orWhere('name', 'like', "%{$search}%");
                        })
                        ->orWhereHas('designation', function ($dq) use ($search) {
                            $dq->where('name', 'like', "%{$search}%");
                        })
                        ->orWhereHas('department', function ($dpq) use ($search) {
                            $dpq->where('name', 'like', "%{$search}%");
                        });
                });
            })
            ->when($filters['company_id'], fn ($query, int $companyId) => $query->where('company_id', $companyId))
            ->when($filters['department_id'], fn ($query, int $departmentId) => $query->where('department_id', $departmentId))
            ->when($filters['status'] !== null && $filters['status'] !== '', function ($query) use ($filters): void {
                $query->where('status', $filters['status'] === '1');
            })
            ->when($filters['sort'], function ($query, string $sort): void {
                switch ($sort) {
                    case 'id_asc':
                        $query->orderBy('employee_id', 'asc');
                        break;
                    case 'id_desc':
                        $query->orderBy('employee_id', 'desc');
                        break;
                    case 'name_desc':
                        $query->orderBy('full_name', 'desc');
                        break;
                    case 'doj_asc':
                        $query->orderBy('date_of_joining', 'asc');
                        break;
                    case 'doj_desc':
                        $query->orderBy('date_of_joining', 'desc');
                        break;
                    case 'salary_asc':
                        $query->orderBy('current_salary', 'asc');
                        break;
                    case 'salary_desc':
                        $query->orderBy('current_salary', 'desc');
                        break;
                    case 'name_asc':
                    default:
                        $query->orderBy('full_name', 'asc');
                        break;
                }
            })
            ->paginate(10)
            ->withQueryString();

        $options = $this->getDropdownOptions();

        return array_merge([
            'employees' => $employees,
            'filters' => $filters,
        ], $options);
    }

    public function getProfileData(Employee $employee, array $inputs): array
    {
        $employee->load([
            'company', 'businessUnit', 'branch', 'department', 'designation',
            'payGroup', 'salaryStructure', 'leavePlan', 'attendancePenalty',
            'reportingManager', 'shift', 'employmentHistories', 'documents',
            'assets.category',
            'assetRequests.requestedAsset',
            'assetRequests.allocatedAsset',
            'assetRequests.allocatedAssets',
            'probationEvaluations.reviewer',
            'activeExit.clearances',
            'activeExit.documents',
            'activeExit.fnfSettlement',
        ]);

        $availableAssets = \App\Domains\HRMS\Models\Asset::query()
            ->where('status', 'available')
            ->orderBy('name')
            ->get();

        $leaveTypes = [];
        if ($employee->leavePlan) {
            $leaveTypes = \App\Domains\HRMS\Models\LeaveType::query()
                ->where('leave_plan_id', $employee->leave_plan_id)
                ->where('status', true)
                ->orderBy('name')
                ->get();
        }

        $allEmployees = Employee::query()
            ->where('id', '!=', $employee->id)
            ->orderBy('full_name')
            ->get();

        $salaryStructure = null;
        if ($employee->pay_group_id) {
            $salaryStructure = \App\Domains\HRMS\Models\SalaryStructure::query()
                ->where('pay_group_id', $employee->pay_group_id)
                ->where('min_ctc', '<=', $employee->current_salary)
                ->where('max_ctc', '>=', $employee->current_salary)
                ->where('status', true)
                ->first();
        }
        if (!$salaryStructure && $employee->salaryStructure) {
            $salaryStructure = $employee->salaryStructure;
        }

        $computedComponents = [];
        if ($salaryStructure) {
            $items = $salaryStructure->items()->with('component')->get()->filter(function($i) {
                if (!$i->component) {
                    return false;
                }
                if (in_array($i->component->code, ['TE_RECOVERY', 'ADV_RECOVERY'])) {
                    if (!$i->component->is_adhoc) {
                        $i->component->update(['is_adhoc' => true]);
                    }
                    return false;
                }
                return !$i->component->is_adhoc;
            });
            $ctc = (float) $employee->current_salary;
            // Find the "basic" item: first earning component that is fixed or % of CTC (code-agnostic)
            $basicItemFound = $items->first(function($i) {
                return $i->component &&
                       $i->component->type === 'earning' &&
                       in_array($i->calculation_type, ['fixed', 'percentage_of_ctc']);
            });

            $basicAmount = 0.0;
            if ($basicItemFound) {
                if ($basicItemFound->calculation_type === 'fixed') {
                    $basicAmount = (float) $basicItemFound->value; // stored as yearly
                } elseif ($basicItemFound->calculation_type === 'percentage_of_ctc') {
                    $basicAmount = ($basicItemFound->value / 100) * $ctc;
                }
            }

            $totalOtherEarnings = 0.0;
            $balancingItem = null;

            foreach ($items as $item) {
                if (!$item->component || $item->component->is_adhoc || in_array($item->component->code, ['TE_RECOVERY', 'ADV_RECOVERY'])) {
                    continue;
                }
                $amount = 0.0;
                if ($item->calculation_type === 'fixed') {
                    $amount = (float) $item->value;
                } elseif ($item->calculation_type === 'percentage_of_ctc') {
                    $amount = ($item->value / 100) * $ctc;
                } elseif ($item->calculation_type === 'percentage_of_basic') {
                    $amount = ($item->value / 100) * $basicAmount;
                } elseif ($item->calculation_type === 'balancing') {
                    $balancingItem = $item;
                    continue;
                }

                $computedComponents[$item->id] = [
                    'item'   => $item,
                    'amount' => $amount,
                ];

                if ($item->component->type === 'earning') {
                    $totalOtherEarnings += $amount;
                }
            }

            if ($balancingItem && $balancingItem->component && !$balancingItem->component->is_adhoc && !in_array($balancingItem->component->code, ['TE_RECOVERY', 'ADV_RECOVERY'])) {
                $balancingAmount = max(0.0, $ctc - $totalOtherEarnings);
                $computedComponents[$balancingItem->id] = [
                    'item'   => $balancingItem,
                    'amount' => $balancingAmount,
                ];
            }
        }

        $adhocComponents = \App\Domains\HRMS\Models\EmployeeAdhocComponent::where('employee_id', $employee->id)
            ->where('status', 'pending')
            ->with('component')
            ->get();
        $penalties = \App\Domains\HRMS\Models\EmployeePenalty::where('employee_id', $employee->id)->get();

        $tenantId = tenant_id() ?? $employee->tenant_id ?? 1;
        $requiredMasters = \App\Domains\HRMS\Models\DocumentMaster::where('status', 'active')
            ->where('is_required', true)
            ->get();

        foreach ($requiredMasters as $rm) {
            $exists = \App\Domains\HRMS\Models\Document::where('documentable_type', Employee::class)
                ->where('documentable_id', $employee->id)
                ->where(function ($q) use ($rm) {
                    $q->where('document_master_id', $rm->id)
                      ->orWhere('name', $rm->name);
                })
                ->exists();

            if (!$exists) {
                \App\Domains\HRMS\Models\Document::create([
                    'tenant_id'          => $tenantId,
                    'documentable_type'  => Employee::class,
                    'documentable_id'    => $employee->id,
                    'document_master_id' => $rm->id,
                    'name'               => $rm->name,
                    'description'        => $rm->description,
                    'status'             => 'requested',
                    'has_expiry'         => (bool) $rm->expiry_applicable,
                    'requires_signature' => (bool) $rm->requires_signature,
                ]);
            }
        }

        $documents = \App\Domains\HRMS\Models\Document::with(['documentMaster.category', 'requestedBy', 'signedBy'])
            ->where('documentable_type', Employee::class)
            ->where('documentable_id', $employee->id)
            ->orderBy('id', 'desc')
            ->paginate(10, ['*'], 'doc_page')
            ->withQueryString();

        $isAdminUser = true;

        $availableAdhocComponents = \App\Domains\HRMS\Models\SalaryComponent::adhoc()->where('status', true)->get();
        if ($availableAdhocComponents->isEmpty()) {
            $availableAdhocComponents = \App\Domains\HRMS\Models\SalaryComponent::where('status', true)->get();
        }

        $options = $this->getDropdownOptions();

        $documentMasters = \App\Domains\HRMS\Models\DocumentMaster::where('status', 'active')->orderBy('name')->get();
        $pipPlans = \App\Domains\HRMS\Models\PerformanceImprovementPlan::where('employee_id', $employee->id)
            ->with(['category', 'manager', 'objectives', 'checkins'])
            ->orderBy('created_at', 'desc')
            ->get();
        $activeTabName = $inputs['active_tab'] ?? $inputs['tab'] ?? 'overview';

        return array_merge([
            'employee'                  => $employee,
            'pipPlans'                  => $pipPlans,
            'availableAssets'           => collect(),
            'leaveTypes'                => collect(),
            'documentMasters'           => $documentMasters,
            'allEmployees'              => $allEmployees,
            'salaryStructure'           => $salaryStructure,
            'computedComponents'        => $computedComponents,
            'adhocComponents'           => $adhocComponents,
            'availableAdhocComponents'  => $availableAdhocComponents,
            'penalties'                 => $penalties,
            'leaveAllowances'           => collect(),
            'leaveRequests'             => collect(),
            'encashmentRequests'        => collect(),
            'empLeaveRequests'          => collect(),
            'empLeaveEncashments'       => collect(),
            'empWfhRequests'            => collect(),
            'empShiftChangeRequests'    => collect(),
            'empOvertimeRequests'       => collect(),
            'documents'                 => $documents,
            'attendancePenalty'         => null,
            'attendancePenalties'       => collect(),
            'empAttendances'            => collect(),
            'todayAttendance'           => null,
            'isAdminUser'               => $isAdminUser,
            'isAdmin'                   => $isAdminUser,
            'employeeDataMap'           => [],
            'activeTabName'             => $activeTabName,
        ], $options);
    }

    public function storeEmployee(array $validated, Request $request): Employee
    {
        $validated['status'] = $request->input('status', '1') === '1';

        if ($request->hasFile('photo')) {
            $validated['photo'] = $request->file('photo')->storeTenantFile('employees', 'public');
        }

        if ($request->hasFile('resume')) {
            $validated['resume_path'] = $request->file('resume')->storeTenantFile('employees/resumes', 'local');
        }

        $userIdInput = $validated['user_id'] ?? $request->input('user_id');
        $validated['timezone'] = $validated['timezone'] ?? $request->input('timezone') ?? $request->input('time_zone') ?? null;

        if (isset($validated['current_salary']) && $validated['current_salary'] !== '' && $validated['current_salary'] !== null) {
            $validated['current_salary'] = convert_to_base((float) $validated['current_salary']);
        }

        $employee = \Illuminate\Support\Facades\DB::transaction(function () use (&$validated, $request, $userIdInput) {
            if (empty($userIdInput) || $userIdInput === 'auto_create' || $userIdInput === 'new') {
                $userEmail = !empty($validated['office_email']) ? $validated['office_email'] : (!empty($validated['personal_email']) ? $validated['personal_email'] : null);
                if (!empty($userEmail)) {
                    $existingUser = \App\Models\User::where('email', $userEmail)->first();
                    if ($existingUser) {
                        $validated['user_id'] = $existingUser->id;
                        $validated['office_email'] = $validated['office_email'] ?: $existingUser->email;
                    } else {
                        $newUser = \App\Models\User::create([
                            'tenant_id'     => auth()->user()?->tenant_id ?? $request->input('tenant_id') ?? 1,
                            'company_id'    => $validated['company_id'] ?? null,
                            'branch_id'     => $validated['branch_id'] ?? null,
                            'department_id' => $validated['department_id'] ?? null,
                            'role_id'       => $request->input('role_id') ?: null,
                            'name'          => $validated['full_name'],
                            'email'         => $userEmail,
                            'password'      => \Illuminate\Support\Facades\Hash::make(\Illuminate\Support\Str::random(32)),
                        ]);
                        $validated['user_id'] = $newUser->id;
                        $validated['office_email'] = $validated['office_email'] ?: $userEmail;

                        try {
                            \Illuminate\Support\Facades\Password::broker()->createToken($newUser);
                        } catch (\Throwable $e) {
                            \Illuminate\Support\Facades\Log::warning("Could not issue password reset token in repository: " . $e->getMessage());
                        }
                    }
                } else {
                    $validated['user_id'] = null;
                }
            } elseif (!empty($validated['user_id'])) {
                $user = \App\Models\User::find($validated['user_id']);
                if ($user && !empty($user->email)) {
                    $validated['office_email'] = $user->email;
                }
            }

            $employee = Employee::create($validated);

            if ($request->filled('role_id') && $employee->user) {
                $employee->user->update(['role_id' => $request->role_id]);
            }

            return $employee;
        });

        return $employee;
    }

    public function updateEmployee(Employee $employee, array $validated, Request $request): bool
    {
        $validated['status'] = $request->input('status', '1') === '1';

        if ($request->hasFile('photo')) {
            if ($employee->photo) {
                Storage::disk('public')->delete($employee->photo);
            }
            $validated['photo'] = $request->file('photo')->storeTenantFile('employees', 'public');
        }

        if ($request->hasFile('resume')) {
            if ($employee->resume_path) {
                if (Storage::disk('local')->exists($employee->resume_path)) {
                    Storage::disk('local')->delete($employee->resume_path);
                }
                if (Storage::disk('public')->exists($employee->resume_path)) {
                    Storage::disk('public')->delete($employee->resume_path);
                }
            }
            $validated['resume_path'] = $request->file('resume')->storeTenantFile('employees/resumes', 'local');
        }

        if ($request->has('timezone') || $request->has('time_zone')) {
            $validated['timezone'] = $request->input('timezone') ?: ($request->input('time_zone') ?: null);
        }

        if (array_key_exists('current_salary', $validated) && $validated['current_salary'] !== '' && $validated['current_salary'] !== null) {
            $validated['current_salary'] = convert_to_base((float) $validated['current_salary']);
        }

        $updated = $employee->update($validated);

        if ($request->filled('role_id') && $employee->user) {
            $employee->user->update(['role_id' => $request->role_id]);
        }

        return $updated;
    }

    public function deleteEmployee(Employee $employee): bool
    {
        if ($employee->photo) {
            Storage::disk('public')->delete($employee->photo);
        }
        return $employee->delete();
    }

    public function getDropdownOptions(): array
    {
        return [
            'companies' => Company::query()->where('status', true)->orderBy('company_name')->get(),
            'businessUnits' => BusinessUnit::query()->where('status', true)->orderBy('name')->get(),
            'branches' => Branch::query()->where('status', true)->orderBy('name')->get(),
            'departments' => Department::query()->where('status', true)->orderBy('name')->get(),
            'designations' => Designation::query()->where('status', true)->orderBy('name')->get(),
            'payGroups' => PayGroup::query()->where('status', true)->orderBy('name')->get(),
            'salaryStructures' => SalaryStructure::query()->where('status', true)->orderBy('name')->get(),
            'leavePlans' => LeavePlan::query()->where('status', true)->orderBy('name')->get(),
            'attendancePenalties' => AttendancePenalty::query()->where('status', true)->orderBy('rule_type')->get(),
            'employmentTypes' => ['full_time' => 'Full-time', 'part_time' => 'Part-time', 'contract' => 'Contract', 'intern' => 'Intern'],
            'employeeStages' => ['probation' => 'Probation', 'confirmed' => 'Confirmed', 'notice' => 'Notice Period', 'exited' => 'Exited'],
            'genders' => ['male' => 'Male', 'female' => 'Female', 'other' => 'Other'],
            'maritalStatuses' => ['single' => 'Single', 'married' => 'Married', 'divorced' => 'Divorced', 'widowed' => 'Widowed'],
            'bloodGroups' => ['A+' => 'A+', 'A-' => 'A-', 'B+' => 'B+', 'B-' => 'B-', 'AB+' => 'AB+', 'AB-' => 'AB-', 'O+' => 'O+', 'O-' => 'O-'],
            'dietPreferences' => ['veg' => 'Vegetarian', 'non_veg' => 'Non-Vegetarian', 'vegan' => 'Vegan', 'eggetarian' => 'Eggetarian'],
            'reportingManagers' => Employee::query()->orderBy('full_name')->get(),
            'shifts' => \App\Domains\Production\Models\ProductionShift::query()->where('active', true)->orderBy('name')->get(),
            'unmappedUsers' => \App\Models\User::query()
                ->where('tenant_id', auth()->user()?->tenant_id ?: 1)
                ->whereDoesntHave('employee')
                ->orderBy('name')
                ->get(),
            'allTenantUsers' => \App\Models\User::query()
                ->where('tenant_id', auth()->user()?->tenant_id ?: 1)
                ->orderBy('name')
                ->get(),
            'roles' => auth()->check()
                ? app(\App\Services\Access\AccessService::class)->assignableRoles(auth()->user(), tenant_id() ?? auth()->user()->tenant_id)
                : collect(),
        ];
    }
}
