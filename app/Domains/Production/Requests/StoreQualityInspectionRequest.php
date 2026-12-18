<?php

namespace App\Domains\Production\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreQualityInspectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $tenantId = function_exists('tenant_id') ? tenant_id() : null;

        return [
            'quality_plan_id'               => 'required|exists:production_quality_plans,id',
            'stage'                         => 'required|string|in:incoming,in_process,final',
            'production_order_id'           => [
                'nullable',
                'integer',
                Rule::exists('production_orders', 'id')->where(fn ($q) => $tenantId ? $q->where('tenant_id', $tenantId) : $q),
            ],
            'production_order_operation_id' => [
                'nullable',
                'integer',
                Rule::exists('production_order_operations', 'id')->where(fn ($q) => $tenantId ? $q->where('tenant_id', $tenantId) : $q),
            ],
        ];
    }
}
