<?php

namespace App\Domains\Production\Requests;

use Illuminate\Foundation\Http\FormRequest;

class MesCompleteOperationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'batch_id' => 'nullable|integer|exists:production_batches,id',
            'production_batch_id' => 'nullable|integer|exists:production_batches,id',
            'operator_id' => 'nullable|integer|exists:users,id',
            'quantity_produced' => 'required|numeric|min:0',
            'quantity_rejected' => 'nullable|numeric|min:0',
            'quantity_scrapped' => 'nullable|numeric|min:0',
            'setup_minutes' => 'nullable|numeric|min:0',
            'run_minutes' => 'nullable|numeric|min:0',
            'remarks' => 'nullable|string|max:1000',
            // Rework execution: mandatory material consumption (check "none" OR one or more rows)
            'rework_no_material' => 'nullable|boolean',
            'rework_consumed_materials' => 'nullable|array',
            'rework_consumed_materials.*.product_id' => 'nullable|integer|exists:products,id',
            'rework_consumed_materials.*.quantity' => 'nullable|numeric|min:0',
            // Temp no-BOM flow: raw materials consumed by this log
            'consumed_materials' => 'nullable|array',
            'consumed_materials.*.product_id' => 'nullable|integer|exists:products,id',
            'consumed_materials.*.quantity' => 'nullable|numeric|min:0',
            'consumed_materials.*.warehouse_id' => 'nullable|integer|exists:warehouses,id',
        ];
    }
}
