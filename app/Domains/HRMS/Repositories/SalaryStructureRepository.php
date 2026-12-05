<?php

namespace App\Domains\HRMS\Repositories;

use App\Domains\HRMS\Models\Company;
use App\Domains\HRMS\Models\Employee;
use App\Domains\HRMS\Models\PayGroup;
use App\Domains\HRMS\Models\SalaryComponent;
use App\Domains\HRMS\Models\SalaryStructure;
use App\Domains\HRMS\Models\SalaryStructureItem;
use Illuminate\Support\Facades\DB;

class SalaryStructureRepository implements SalaryStructureRepositoryInterface
{
    public function getIndexData(array $inputs): array
    {
        $companies = Company::all();
        $payGroupsQuery = PayGroup::with(['company']);
        if (isset($inputs['pg_status']) && $inputs['pg_status'] !== '') {
            $payGroupsQuery->where('status', $inputs['pg_status']);
        }
        if (!empty($inputs['pg_company'])) {
            $payGroupsQuery->where('company_id', $inputs['pg_company']);
        }
        if (!empty($inputs['pg_search'])) {
            $payGroupsQuery->where('name', 'like', '%' . $inputs['pg_search'] . '%');
        }
        if (!empty($inputs['pg_sort'])) {
            $pgSort = $inputs['pg_sort'];
            if ($pgSort === 'name_asc') {
                $payGroupsQuery->orderBy('name', 'asc');
            } elseif ($pgSort === 'name_desc') {
                $payGroupsQuery->orderBy('name', 'desc');
            } elseif ($pgSort === 'newest') {
                $payGroupsQuery->orderBy('created_at', 'desc');
            }
        } else {
            $payGroupsQuery->orderBy('name', 'asc');
        }
        $payGroups = $payGroupsQuery->get();
        
        $selectedPayGroupId = $inputs['pay_group_id'] ?? null;
        $selectedPayGroup = null;
        
        if ($selectedPayGroupId) {
            $selectedPayGroup = PayGroup::with(['company'])->find($selectedPayGroupId);
        }
        
        if (!$selectedPayGroup && $payGroups->isNotEmpty()) {
            $selectedPayGroup = $payGroups->first();
        }

        $salaryComponentsQuery = SalaryComponent::with(['company']);
        $salaryStructuresQuery = SalaryStructure::with(['company', 'items.component']);

        if ($selectedPayGroup) {
            // Ensure all structure items in this pay group reference components belonging specifically to this pay group
            $structureItems = SalaryStructureItem::with(['component'])
                ->whereHas('structure', function ($sq) use ($selectedPayGroup) {
                    $sq->where('pay_group_id', $selectedPayGroup->id);
                })
                ->get();

            foreach ($structureItems as $item) {
                $comp = $item->component;
                if ($comp && $comp->pay_group_id !== $selectedPayGroup->id) {
                    $pgComp = SalaryComponent::firstOrCreate(
                        [
                            'company_id' => $selectedPayGroup->company_id ?? $comp->company_id,
                            'pay_group_id' => $selectedPayGroup->id,
                            'code' => $comp->code,
                        ],
                        [
                            'name' => $comp->name,
                            'type' => $comp->type,
                            'calculation_type' => $comp->calculation_type,
                            'default_value' => $comp->default_value,
                            'description' => $comp->description,
                            'status' => $comp->status,
                            'is_adhoc' => $comp->is_adhoc,
                        ]
                    );

                    $item->update(['salary_component_id' => $pgComp->id]);
                }
            }

            $salaryComponentsQuery->where('pay_group_id', $selectedPayGroup->id);
            $salaryStructuresQuery->where('pay_group_id', $selectedPayGroup->id);
        } else {
            $salaryComponentsQuery->whereNull('pay_group_id');
            $salaryStructuresQuery->whereNull('pay_group_id');
        }

        if (!empty($inputs['struct_search'])) {
            $structSearch = $inputs['struct_search'];
            $salaryStructuresQuery->where('name', 'like', "%{$structSearch}%");
        }

        if (isset($inputs['struct_status']) && $inputs['struct_status'] !== '') {
            $structStatus = $inputs['struct_status'];
            $salaryStructuresQuery->where('status', $structStatus);
        }

        if (!empty($inputs['struct_sort'])) {
            $structSort = $inputs['struct_sort'];
            if ($structSort === 'name_asc') {
                $salaryStructuresQuery->orderBy('name', 'asc');
            } elseif ($structSort === 'name_desc') {
                $salaryStructuresQuery->orderBy('name', 'desc');
            } elseif ($structSort === 'min_ctc_asc') {
                $salaryStructuresQuery->orderBy('min_ctc', 'asc');
            } elseif ($structSort === 'min_ctc_desc') {
                $salaryStructuresQuery->orderBy('min_ctc', 'desc');
            } elseif ($structSort === 'max_ctc_asc') {
                $salaryStructuresQuery->orderBy('max_ctc', 'asc');
            } elseif ($structSort === 'max_ctc_desc') {
                $salaryStructuresQuery->orderBy('max_ctc', 'desc');
            }
        }

        $salaryComponents = $salaryComponentsQuery->get();
        
        // Recurring Components Pagination
        $recurringQuery = SalaryComponent::with(['company'])->where('is_adhoc', false);
        if ($selectedPayGroup) {
            $recurringQuery->where('pay_group_id', $selectedPayGroup->id);
        } else {
            $recurringQuery->whereNull('pay_group_id');
        }

        if (!empty($inputs['rec_status'])) {
            $recurringQuery->where('status', $inputs['rec_status']);
        }
        if (!empty($inputs['rec_type'])) {
            $recurringQuery->where('type', $inputs['rec_type']);
        }
        if (!empty($inputs['rec_search'])) {
            $recSearch = $inputs['rec_search'];
            $recurringQuery->where(function ($q) use ($recSearch) {
                $q->where('name', 'like', "%{$recSearch}%")
                  ->orWhere('code', 'like', "%{$recSearch}%");
            });
        }
        if (!empty($inputs['rec_sort'])) {
            $recSort = $inputs['rec_sort'];
            if ($recSort === 'name_asc') {
                $recurringQuery->orderBy('name', 'asc');
            } elseif ($recSort === 'name_desc') {
                $recurringQuery->orderBy('name', 'desc');
            } elseif ($recSort === 'code_asc') {
                $recurringQuery->orderBy('code', 'asc');
            } elseif ($recSort === 'code_desc') {
                $recurringQuery->orderBy('code', 'desc');
            }
        }

        $recurringComponents = $recurringQuery->paginate(10, ['*'], 'rec_page')->withQueryString();

        // Adhoc Components Pagination
        $adhocQuery = SalaryComponent::with(['company'])->where('is_adhoc', true);
        if ($selectedPayGroup) {
            $adhocQuery->where('pay_group_id', $selectedPayGroup->id);
        } else {
            $adhocQuery->whereNull('pay_group_id');
        }

        if (!empty($inputs['adhoc_status'])) {
            $adhocQuery->where('status', $inputs['adhoc_status']);
        }
        if (!empty($inputs['adhoc_type'])) {
            $adhocQuery->where('type', $inputs['adhoc_type']);
        }
        if (!empty($inputs['adhoc_search'])) {
            $adhocSearch = $inputs['adhoc_search'];
            $adhocQuery->where(function ($q) use ($adhocSearch) {
                $q->where('name', 'like', "%{$adhocSearch}%")
                  ->orWhere('code', 'like', "%{$adhocSearch}%");
            });
        }
        if (!empty($inputs['adhoc_sort'])) {
            $adhocSort = $inputs['adhoc_sort'];
            if ($adhocSort === 'name_asc') {
                $adhocQuery->orderBy('name', 'asc');
            } elseif ($adhocSort === 'name_desc') {
                $adhocQuery->orderBy('name', 'desc');
            } elseif ($adhocSort === 'code_asc') {
                $adhocQuery->orderBy('code', 'asc');
            } elseif ($adhocSort === 'code_desc') {
                $adhocQuery->orderBy('code', 'desc');
            }
        }

        $adhocComponents = $adhocQuery->paginate(10, ['*'], 'adhoc_page')->withQueryString();
        $salaryStructures = $salaryStructuresQuery->paginate(10, ['*'], 'struct_page')->withQueryString();
        $chartOfAccounts = \App\Domains\Accounting\Models\ChartOfAccount::orderBy('code', 'asc')->get();

        $allStructuresForSimulatorQuery = SalaryStructure::with(['company', 'items.component'])
            ->where('status', true);
        if ($selectedPayGroup) {
            $allStructuresForSimulatorQuery->where(function ($q) use ($selectedPayGroup) {
                $q->where('pay_group_id', $selectedPayGroup->id)
                  ->orWhereNull('pay_group_id');
            });
        }
        $allStructuresForSimulator = $allStructuresForSimulatorQuery->get();
        if ($allStructuresForSimulator->isEmpty()) {
            $allStructuresForSimulator = SalaryStructure::with(['company', 'items.component'])
                ->where('status', true)
                ->get();
        }

        return compact(
            'companies',
            'payGroups',
            'selectedPayGroup',
            'salaryComponents',
            'salaryStructures',
            'allStructuresForSimulator',
            'recurringComponents',
            'adhocComponents',
            'chartOfAccounts'
        );
    }

    private function resolveTenantCompanyId(?int $companyId = null): int
    {
        if ($companyId) {
            return $companyId;
        }

        $tenantId = tenant_id() ?? auth()->user()?->tenant_id;

        return auth()->user()?->company_id
            ?? ($tenantId ? Company::where('tenant_id', $tenantId)->value('id') : null)
            ?? Company::first()?->id
            ?? 1;
    }

    public function storeStructure(array $validated): SalaryStructure
    {
        return DB::transaction(function () use ($validated) {
            $salaryStructure = SalaryStructure::create([
                'company_id' => $this->resolveTenantCompanyId($validated['company_id'] ?? null),
                'pay_group_id' => $validated['pay_group_id'] ?? null,
                'name' => $validated['name'],
                'min_ctc' => $validated['min_ctc'],
                'max_ctc' => $validated['max_ctc'],
                'status' => $validated['status'],
            ]);

            if (isset($validated['components']) && is_array($validated['components'])) {
                foreach ($validated['components'] as $componentId => $itemData) {
                    if (isset($itemData['calculation_type']) && $itemData['calculation_type'] !== 'not_included') {
                        $realComponentId = $this->resolveComponentId($componentId, $itemData, $salaryStructure->company_id, $salaryStructure->pay_group_id);
                        if ($realComponentId) {
                            SalaryStructureItem::create([
                                'salary_structure_id' => $salaryStructure->id,
                                'salary_component_id' => $realComponentId,
                                'calculation_type' => $itemData['calculation_type'],
                                'value' => match ($itemData['calculation_type']) {
                                    'balancing' => 0,
                                    'fixed' => convert_to_base((float) ($itemData['value'] ?? 0)),
                                    default => ($itemData['value'] ?? 0),
                                },
                            ]);
                        }
                    }
                }
            }

            return $salaryStructure;
        });
    }

    public function updateStructure(SalaryStructure $salaryStructure, array $validated): bool
    {
        return DB::transaction(function () use ($salaryStructure, $validated) {
            $salaryStructure->update([
                'company_id' => $this->resolveTenantCompanyId($validated['company_id'] ?? $salaryStructure->company_id),
                'pay_group_id' => $validated['pay_group_id'] ?? $salaryStructure->pay_group_id,
                'name' => $validated['name'],
                'min_ctc' => $validated['min_ctc'],
                'max_ctc' => $validated['max_ctc'],
                'status' => $validated['status'],
            ]);

            SalaryStructureItem::where('salary_structure_id', $salaryStructure->id)->delete();

            if (isset($validated['components']) && is_array($validated['components'])) {
                foreach ($validated['components'] as $componentId => $itemData) {
                    if (isset($itemData['calculation_type']) && $itemData['calculation_type'] !== 'not_included') {
                        $realComponentId = $this->resolveComponentId($componentId, $itemData, $salaryStructure->company_id, $salaryStructure->pay_group_id);
                        if ($realComponentId) {
                            SalaryStructureItem::create([
                                'salary_structure_id' => $salaryStructure->id,
                                'salary_component_id' => $realComponentId,
                                'calculation_type' => $itemData['calculation_type'],
                                'value' => match ($itemData['calculation_type']) {
                                    'balancing' => 0,
                                    'fixed' => convert_to_base((float) ($itemData['value'] ?? 0)),
                                    default => ($itemData['value'] ?? 0),
                                },
                            ]);
                        }
                    }
                }
            }

            return true;
        });
    }

    protected function resolveComponentId(mixed $componentId, array $itemData, ?int $companyId, ?int $payGroupId): ?int
    {
        if (is_numeric($componentId) && (int)$componentId > 0) {
            return (int)$componentId;
        }

        // Handle inline dynamic components created directly in structure form
        if (!empty($itemData['name'])) {
            $code = !empty($itemData['code']) 
                ? strtoupper(trim($itemData['code'])) 
                : strtoupper(substr(preg_replace('/[^a-zA-Z0-9]/', '', $itemData['name']), 0, 8));

            $existing = SalaryComponent::where('company_id', $companyId)
                ->where('pay_group_id', $payGroupId)
                ->where('code', $code)
                ->first();

            if ($existing) {
                return $existing->id;
            }

            $newComponent = SalaryComponent::create([
                'company_id' => $this->resolveTenantCompanyId($companyId),
                'pay_group_id' => $payGroupId,
                'name' => trim($itemData['name']),
                'code' => $code,
                'type' => in_array($itemData['type'] ?? '', ['earning', 'deduction']) ? $itemData['type'] : 'earning',
                'calculation_type' => in_array($itemData['calculation_type'] ?? '', ['fixed', 'percentage_of_basic', 'percentage_of_ctc', 'balancing']) ? $itemData['calculation_type'] : 'fixed',
                'is_adhoc' => false,
                'status' => true,
            ]);

            return $newComponent->id;
        }

        return null;
    }

    public function findOverlappingStructure(?int $payGroupId, float $minCtc, float $maxCtc, ?int $ignoreId = null): ?SalaryStructure
    {
        $query = SalaryStructure::where('status', true);
        if ($payGroupId) {
            $query->where('pay_group_id', $payGroupId);
        } else {
            $query->whereNull('pay_group_id');
        }

        if ($ignoreId) {
            $query->where('id', '!=', $ignoreId);
        }

        return $query->where(function ($q) use ($minCtc, $maxCtc) {
            $q->where('min_ctc', '<=', $maxCtc)
              ->where('max_ctc', '>=', $minCtc);
        })->first();
    }

    public function destroyStructure(SalaryStructure $salaryStructure): bool
    {
        return $salaryStructure->delete();
    }

    public function storeComponent(array $validated): SalaryComponent
    {
        $validated['company_id'] = $this->resolveTenantCompanyId($validated['company_id'] ?? null);
        return SalaryComponent::create($validated);
    }

    public function updateComponent(SalaryComponent $salaryComponent, array $validated): bool
    {
        return $salaryComponent->update($validated);
    }

    public function destroyComponent(SalaryComponent $salaryComponent): bool
    {
        return $salaryComponent->delete();
    }

    public function storePayGroup(array $validated): PayGroup
    {
        return PayGroup::create($validated);
    }

    public function updatePayGroup(PayGroup $payGroup, array $validated): bool
    {
        return $payGroup->update($validated);
    }

    public function destroyPayGroup(PayGroup $payGroup): bool
    {
        if (Employee::where('pay_group_id', $payGroup->id)->exists()) {
            return false;
        }

        return $payGroup->delete();
    }

    public function updatePayGroupRules(PayGroup $payGroup, array $rules): bool
    {
        return $payGroup->update([
            'payroll_rules' => $rules,
        ]);
    }
}
