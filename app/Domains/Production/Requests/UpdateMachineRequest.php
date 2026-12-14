<?php

namespace App\Domains\Production\Requests;

use App\Domains\Production\Models\Machine;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateMachineRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $tenantId = require_tenant_id();
        $plantId = $this->route('plant') ?? $this->route('machine');

        return [
            'company_id'              => ['nullable', 'integer', Rule::exists('companies', 'id')->where('tenant_id', $tenantId)],
            'branch_id'               => ['nullable', 'integer', Rule::exists('branches', 'id')->where('tenant_id', $tenantId)],
            'default_warehouse_id'    => ['nullable', 'integer', Rule::exists('warehouses', 'id')->where('tenant_id', $tenantId)],
            'name'                    => 'required|string|max:255',
            'code'                    => [
                'required', 'string', 'max:50',
                Rule::unique('production_machines')
                    ->where('tenant_id', $tenantId)
                    ->ignore($plantId),
            ],
            'machine_type'            => 'nullable|string|max:100',
            'manufacturer'            => 'nullable|string|max:255',
            'model_number'            => 'nullable|string|max:255',
            'capacity'                => 'nullable|numeric|min:0|max:99999999.9999',
            'energy_source'           => ['nullable', 'string', Rule::in(['electricity', 'petrol', 'diesel', 'others'])],
            'consumption_per_hour'    => 'nullable|numeric|min:0',
            'energy_rate_per_unit'    => 'nullable|numeric|min:0',
            'operating_cost_per_hour' => 'nullable|numeric|min:0',
            'status'                  => ['required', Rule::in(Machine::STATUSES)],
            'installation_date'       => 'nullable|date',
            'maintenance_status'      => 'nullable|string|max:255',
        ];
    }

    public function messages(): array
    {
        return [
            'code.unique' => 'A plant with this code already exists in your organization.',
        ];
    }
}
