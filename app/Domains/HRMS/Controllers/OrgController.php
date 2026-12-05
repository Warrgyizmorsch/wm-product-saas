<?php

namespace App\Domains\HRMS\Controllers;

use App\Domains\HRMS\Models\Branch;
use App\Domains\HRMS\Models\BusinessUnit;
use App\Domains\HRMS\Models\Company;
use App\Domains\HRMS\Models\Department;
use App\Domains\HRMS\Models\Designation;
use App\Domains\HRMS\Repositories\OrgRepositoryInterface;
use App\Http\Controllers\Controller;
use App\Models\Currency;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OrgController extends Controller
{
    public function __construct(
        private readonly OrgRepositoryInterface $orgRepository
    ) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', Company::class);

        $data = $this->orgRepository->getIndexData($request->all());
        // ISO reference data (global, not tenant-owned) shared with the Accounting ledger.
        $currencies = Currency::query()->where('is_active', true)->orderBy('code')->get(['code', 'name', 'symbol']);
        $tenantId = current_tenant_id();
        $baseCode = strtoupper((string) config('currency.base', 'INR'));
        $ratedCodes = array_merge([$baseCode], array_keys(config('currency.currencies', [])));

        if ($tenantId !== null && \Illuminate\Support\Facades\Schema::hasTable('exchange_rates')) {
            $pairs = \Illuminate\Support\Facades\DB::table('exchange_rates')
                ->where('tenant_id', (int) $tenantId)
                ->whereDate('effective_date', '<=', now()->toDateString())
                ->where('rate', '>', 0)
                ->where(function ($q) use ($baseCode): void {
                    $q->where('from_currency', $baseCode)
                        ->orWhere('to_currency', $baseCode);
                })
                ->get(['from_currency', 'to_currency']);

            foreach ($pairs as $pair) {
                $ratedCodes[] = strtoupper((string) $pair->from_currency);
                $ratedCodes[] = strtoupper((string) $pair->to_currency);
            }
        }

        $ratedLookup = array_flip($ratedCodes);
        $data['currencies'] = $currencies;
        $data['currenciesWithRate'] = $currencies
            ->pluck('code')
            ->map(fn (string $c) => strtoupper($c))
            ->filter(fn (string $c) => isset($ratedLookup[$c]))
            ->values()
            ->all();

        return view('modules.hrms.org-structure.org', $data);
    }

    public function create()
    {
        return redirect()->route('hrms.org.index', ['tab' => 'legal-entities']);
    }

    public function createBusinessUnit()
    {
        return redirect()->route('hrms.org.index', ['tab' => 'business-units']);
    }

    public function createBranch()
    {
        return redirect()->route('hrms.org.index', ['tab' => 'branches']);
    }

    public function createDepartment()
    {
        return redirect()->route('hrms.org.index', ['tab' => 'departments']);
    }

    public function createDesignation()
    {
        return redirect()->route('hrms.org.index', ['tab' => 'designations']);
    }

    public function storeCompany(Request $request)
    {
        $this->authorize('create', Company::class);

        $validated = $request->validate([
            'company_name' => 'required|max:255',
            'legal_name' => 'required|max:255',
            'email' => 'required|email|max:255',
            'phone' => ['nullable', 'string', 'max:50', 'regex:/^(?=.*[0-9])[0-9+().\s-]+$/'],
            'website' => 'nullable|max:255',
            'gst_number' => 'nullable|max:255',
            'pan_number' => 'nullable|max:255',
            'cin_number' => 'nullable|max:255',
            'registration_number' => 'nullable|max:255',
            'currency' => [
                'required',
                Rule::exists('currencies', 'code')->where('is_active', true),
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $code = strtoupper(trim((string) $value));
                    if ($code !== '' && ! currency_has_rate($code, current_tenant_id())) {
                        $fail(__('ui.currency_rate_missing_validation', ['code' => $code]));
                    }
                },
            ],
            'time_zone' => 'required|max:50',
            'address' => 'nullable|max:500',
            'city' => 'nullable|max:100',
            'state' => 'nullable|max:100',
            'country' => 'nullable|max:100',
            'postal_code' => 'nullable|max:20',
            'status' => 'required|in:0,1',
            'logo' => 'nullable|image|max:2048',
        ]);

        $validated['timezone'] = $validated['time_zone'];
        unset($validated['time_zone']);

        if ($request->hasFile('logo')) {
            $validated['logo'] = $request->file('logo')->store('companies', 'public');
        }

        $validated['status'] = ($request->status === '1' || $request->status === 'active' || $request->status === true);
        $this->orgRepository->storeCompany($validated);

        return redirect()->route('hrms.org.index', ['tab' => 'legal-entities'])->with('success', __('hrms.org.company_created'));
    }

    public function updateCompany(Request $request, Company $company)
    {
        $this->authorize('update', $company);

        $validated = $request->validate([
            'company_name' => 'required|max:255',
            'legal_name' => 'required|max:255',
            'email' => 'required|email|max:255',
            'phone' => ['nullable', 'string', 'max:50', 'regex:/^(?=.*[0-9])[0-9+().\s-]+$/'],
            'website' => 'nullable|max:255',
            'gst_number' => 'nullable|max:255',
            'pan_number' => 'nullable|max:255',
            'cin_number' => 'nullable|max:255',
            'registration_number' => 'nullable|max:255',
            'currency' => [
                'required',
                Rule::exists('currencies', 'code')->where('is_active', true),
                function (string $attribute, mixed $value, \Closure $fail) use ($company): void {
                    $code = strtoupper(trim((string) $value));
                    $existingCode = strtoupper((string) ($company->currency ?? ''));
                    if ($code !== '' && $code !== $existingCode && ! currency_has_rate($code, current_tenant_id())) {
                        $fail(__('ui.currency_rate_missing_validation', ['code' => $code]));
                    }
                },
            ],
            'time_zone' => 'required|max:50',
            'address' => 'nullable|max:500',
            'city' => 'nullable|max:100',
            'state' => 'nullable|max:100',
            'country' => 'nullable|max:100',
            'postal_code' => 'nullable|max:20',
            'status' => 'required|in:0,1',
            'logo' => 'nullable|image|max:2048',
        ]);

        $validated['timezone'] = $validated['time_zone'];
        unset($validated['time_zone']);

        if ($request->hasFile('logo')) {
            if ($company->logo) {
                \Illuminate\Support\Facades\Storage::disk('public')->delete($company->logo);
            }
            $validated['logo'] = $request->file('logo')->store('companies', 'public');
        }

        $validated['status'] = ($request->status === '1' || $request->status === 'active' || $request->status === true);
        $this->orgRepository->updateCompany($company, $validated);

        return redirect()->route('hrms.org.index', ['tab' => 'legal-entities'])->with('success', __('hrms.org.company_updated'));
    }

    public function destroyCompany(Request $request, Company $company)
    {
        $this->authorize('delete', $company);

        $this->orgRepository->destroyCompany($company);

        return redirect()->route('hrms.org.index', ['tab' => 'legal-entities'])->with('success', __('hrms.org.company_deleted'));
    }

    public function store(Request $request)
    {
        return $this->storeCompany($request);
    }

    public function update(Request $request, Company $company)
    {
        return $this->updateCompany($request, $company);
    }

    public function destroy(Request $request, Company $company)
    {
        return $this->destroyCompany($request, $company);
    }

    public function storeBusinessUnit(Request $request)
    {
        $this->authorize('create', Company::class);

        $validated = $request->validate([
            'company_id' => 'required|exists:companies,id',
            'name' => 'required|max:255',
            'code' => 'required|max:50',
            'head_employee_id' => 'nullable|exists:employees,id',
            'description' => 'nullable',
            'status' => 'required|in:0,1',
        ]);

        $validated['status'] = ($request->status === '1' || $request->status === 'active' || $request->status === true);
        $this->orgRepository->storeBusinessUnit($validated);

        return redirect()->route('hrms.org.index', ['tab' => 'business-units'])->with('success', __('hrms.org.bu_created'));
    }

    public function updateBusinessUnit(Request $request, BusinessUnit $businessUnit)
    {
        $this->authorize('update', Company::class);

        $validated = $request->validate([
            'company_id' => 'required|exists:companies,id',
            'name' => 'required|max:255',
            'code' => 'required|max:50',
            'head_employee_id' => 'nullable|exists:employees,id',
            'description' => 'nullable',
            'status' => 'required|in:0,1',
        ]);

        $validated['status'] = ($request->status === '1' || $request->status === 'active' || $request->status === true);
        $this->orgRepository->updateBusinessUnit($businessUnit, $validated);

        return redirect()->route('hrms.org.index', ['tab' => 'business-units'])->with('success', __('hrms.org.bu_updated'));
    }

    public function destroyBusinessUnit(Request $request, BusinessUnit $businessUnit)
    {
        $this->authorize('delete', Company::class);

        $this->orgRepository->destroyBusinessUnit($businessUnit);

        return redirect()->route('hrms.org.index', ['tab' => 'business-units'])->with('success', __('hrms.org.bu_deleted'));
    }

    public function storeBranch(Request $request)
    {
        $this->authorize('create', Company::class);

        $validated = $request->validate([
            'company_id' => 'required_without:business_unit_id|nullable|exists:companies,id',
            'business_unit_id' => 'required_without:company_id|nullable|exists:business_units,id',
            'name' => 'required|max:255',
            'code' => 'required|max:50',
            'city' => 'nullable|max:100',
            'state' => 'nullable|max:100',
            'country' => 'nullable|max:100',
            'manager_employee_id' => 'nullable|exists:employees,id',
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^(?=.*[0-9])[0-9+().\s-]+$/'],
            'email' => 'nullable|email|max:255',
            'address' => 'nullable|max:500',
            'postal_code' => 'nullable|max:20',
            'timezone' => 'nullable|string|max:64',
            'time_zone' => 'nullable|string|max:64',
            'status' => 'required|in:0,1',
        ]);

        if ($request->filled('business_unit_id')) {
            $bu = BusinessUnit::find($request->business_unit_id);
            $validated['company_id'] = $bu ? $bu->company_id : $request->company_id;
        } else {
            $validated['company_id'] = $request->company_id;
        }
        $validated['timezone'] = $validated['timezone'] ?? $validated['time_zone'] ?? null;
        unset($validated['time_zone']);
        $validated['status'] = ($request->status === '1' || $request->status === 'active' || $request->status === true);

        $this->orgRepository->storeBranch($validated);

        return redirect()->route('hrms.org.index', ['tab' => 'branches'])->with('success', __('hrms.org.branch_created'));
    }

    public function updateBranch(Request $request, Branch $branch)
    {
        $this->authorize('update', Company::class);

        $validated = $request->validate([
            'company_id' => 'required_without:business_unit_id|nullable|exists:companies,id',
            'business_unit_id' => 'required_without:company_id|nullable|exists:business_units,id',
            'name' => 'required|max:255',
            'code' => 'required|max:50',
            'city' => 'nullable|max:100',
            'state' => 'nullable|max:100',
            'country' => 'nullable|max:100',
            'manager_employee_id' => 'nullable|exists:employees,id',
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^(?=.*[0-9])[0-9+().\s-]+$/'],
            'email' => 'nullable|email|max:255',
            'address' => 'nullable|max:500',
            'postal_code' => 'nullable|max:20',
            'timezone' => 'nullable|string|max:64',
            'time_zone' => 'nullable|string|max:64',
            'status' => 'required|in:0,1',
        ]);

        if ($request->filled('business_unit_id')) {
            $bu = BusinessUnit::find($request->business_unit_id);
            $validated['company_id'] = $bu ? $bu->company_id : $request->company_id;
        } else {
            $validated['company_id'] = $request->company_id;
        }
        $validated['timezone'] = $validated['timezone'] ?? $validated['time_zone'] ?? null;
        unset($validated['time_zone']);
        $validated['status'] = ($request->status === '1' || $request->status === 'active' || $request->status === true);

        $this->orgRepository->updateBranch($branch, $validated);

        return redirect()->route('hrms.org.index', ['tab' => 'branches'])->with('success', __('hrms.org.branch_updated'));
    }

    public function destroyBranch(Request $request, Branch $branch)
    {
        $this->authorize('delete', Company::class);

        $this->orgRepository->destroyBranch($branch);

        return redirect()->route('hrms.org.index', ['tab' => 'branches'])->with('success', __('hrms.org.branch_deleted'));
    }

    public function storeDepartment(Request $request)
    {
        $this->authorize('create', Company::class);

        $validated = $request->validate([
            'company_id' => 'required_without_all:business_unit_id,branch_id|nullable|exists:companies,id',
            'business_unit_id' => 'required_without_all:company_id,branch_id|nullable|exists:business_units,id',
            'branch_id' => 'required_without_all:company_id,business_unit_id|nullable|exists:branches,id',
            'name' => 'required|max:255',
            'code' => 'required|max:50',
            'head_employee_id' => 'nullable|exists:employees,id',
            'parent_department_id' => 'nullable|exists:departments,id',
            'description' => 'nullable',
            'status' => 'required|in:0,1',
        ]);

        if ($request->filled('branch_id')) {
            $branch = Branch::find($request->branch_id);
            $validated['business_unit_id'] = $branch ? $branch->business_unit_id : $request->business_unit_id;
            $validated['company_id'] = $branch ? $branch->company_id : $request->company_id;
        } elseif ($request->filled('business_unit_id')) {
            $bu = BusinessUnit::find($request->business_unit_id);
            $validated['company_id'] = $bu ? $bu->company_id : $request->company_id;
            $validated['branch_id'] = null;
        } else {
            $validated['company_id'] = $request->company_id;
            $validated['business_unit_id'] = null;
            $validated['branch_id'] = null;
        }
        $validated['status'] = ($request->status === '1' || $request->status === 'active' || $request->status === true);

        $this->orgRepository->storeDepartment($validated);

        return redirect()->route('hrms.org.index', ['tab' => 'departments'])->with('success', __('hrms.org.dept_created'));
    }

    public function updateDepartment(Request $request, Department $department)
    {
        $this->authorize('update', Company::class);

        $validated = $request->validate([
            'company_id' => 'required_without_all:business_unit_id,branch_id|nullable|exists:companies,id',
            'business_unit_id' => 'required_without_all:company_id,branch_id|nullable|exists:business_units,id',
            'branch_id' => 'required_without_all:company_id,business_unit_id|nullable|exists:branches,id',
            'name' => 'required|max:255',
            'code' => 'required|max:50',
            'head_employee_id' => 'nullable|exists:employees,id',
            'parent_department_id' => 'nullable|exists:departments,id',
            'description' => 'nullable',
            'status' => 'required|in:0,1',
        ]);

        if ($request->filled('branch_id')) {
            $branch = Branch::find($request->branch_id);
            $validated['business_unit_id'] = $branch ? $branch->business_unit_id : $request->business_unit_id;
            $validated['company_id'] = $branch ? $branch->company_id : $request->company_id;
        } elseif ($request->filled('business_unit_id')) {
            $bu = BusinessUnit::find($request->business_unit_id);
            $validated['company_id'] = $bu ? $bu->company_id : $request->company_id;
            $validated['branch_id'] = null;
        } else {
            $validated['company_id'] = $request->company_id;
            $validated['business_unit_id'] = null;
            $validated['branch_id'] = null;
        }
        $validated['status'] = ($request->status === '1' || $request->status === 'active' || $request->status === true);

        $this->orgRepository->updateDepartment($department, $validated);

        return redirect()->route('hrms.org.index', ['tab' => 'departments'])->with('success', __('hrms.org.dept_updated'));
    }

    public function destroyDepartment(Request $request, Department $department)
    {
        $this->authorize('delete', Company::class);

        $this->orgRepository->destroyDepartment($department);

        return redirect()->route('hrms.org.index', ['tab' => 'departments'])->with('success', __('hrms.org.dept_deleted'));
    }

    public function storeDesignation(Request $request)
    {
        $this->authorize('create', Company::class);

        $validated = $request->validate([
            'department_id' => 'required|exists:departments,id',
            'name' => 'required|max:255',
            'level' => 'nullable|max:50',
            'status' => 'required|in:0,1',
        ]);

        $validated['status'] = ($request->status === '1' || $request->status === 'active' || $request->status === true);
        $this->orgRepository->storeDesignation($validated);

        return redirect()->route('hrms.org.index', ['tab' => 'designations'])->with('success', __('hrms.org.desig_created'));
    }

    public function updateDesignation(Request $request, Designation $designation)
    {
        $this->authorize('update', Company::class);

        $validated = $request->validate([
            'department_id' => 'required|exists:departments,id',
            'name' => 'required|max:255',
            'level' => 'nullable|max:50',
            'status' => 'required|in:0,1',
        ]);

        $validated['status'] = ($request->status === '1' || $request->status === 'active' || $request->status === true);
        $this->orgRepository->updateDesignation($designation, $validated);

        return redirect()->route('hrms.org.index', ['tab' => 'designations'])->with('success', __('hrms.org.desig_updated'));
    }

    public function destroyDesignation(Request $request, Designation $designation)
    {
        $this->authorize('delete', Company::class);

        $this->orgRepository->destroyDesignation($designation);

        return redirect()->route('hrms.org.index', ['tab' => 'designations'])->with('success', __('hrms.org.desig_deleted'));
    }

    
    // ─────────────────────────────────────────────────────────────────────────
    // Salary Component (delegated to SalaryStructureController)
    // ─────────────────────────────────────────────────────────────────────────

    public function storeSalaryComponent(\Illuminate\Http\Request $request)
    {
        $this->authorize('create', Company::class);

        $validated = $request->validate([
            'pay_group_id' => 'nullable|exists:pay_groups,id',
            'name'         => 'required|string|max:255',
            'code'         => 'required|string|max:50',
            'type'         => 'required|in:earning,deduction',
            'is_adhoc'     => 'required|boolean',
            'status'       => 'required|boolean',
            'description'  => 'nullable|string',
        ]);

        if (!empty($validated['pay_group_id'])) {
            $payGroup = \App\Domains\HRMS\Models\PayGroup::find($validated['pay_group_id']);
            if ($payGroup) {
                $validated['company_id'] = $payGroup->company_id;
            }
        }

        \App\Domains\HRMS\Models\SalaryComponent::create($validated);

        return redirect()->route('hrms.org.index')->with('success', __('hrms.salary.component_created_success'));
    }

    public function updateSalaryComponent(\Illuminate\Http\Request $request, \App\Domains\HRMS\Models\SalaryComponent $salaryComponent)
    {
        $this->authorize('update', Company::class);

        $validated = $request->validate([
            'name'        => 'required|string|max:255',
            'code'        => 'required|string|max:50',
            'type'        => 'required|in:earning,deduction',
            'is_adhoc'    => 'required|boolean',
            'status'      => 'required|boolean',
            'description' => 'nullable|string',
        ]);

        $salaryComponent->update($validated);

        return redirect()->route('hrms.org.index')->with('success', __('hrms.salary.component_updated_success'));
    }

    public function destroySalaryComponent(\Illuminate\Http\Request $request, \App\Domains\HRMS\Models\SalaryComponent $salaryComponent)
    {
        $this->authorize('delete', Company::class);

        $salaryComponent->delete();

        return redirect()->route('hrms.org.index')->with('success', __('hrms.salary.component_deleted_success'));
    }
}

