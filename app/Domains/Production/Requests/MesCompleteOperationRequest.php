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
            // Optional per-OP raw-material consumption lot/serial/remnant overrides (qty strictly follows BOM norm)
            'consumption_overrides' => 'nullable|array',
            'consumption_overrides.*.product_id' => 'nullable|integer|exists:products,id',
            'consumption_overrides.*.source_type' => 'nullable|string|in:inventory_batch,serial_number,remnant,production_batch',
            'consumption_overrides.*.source_id' => 'nullable|integer',
            'consumption_overrides.*.quantity' => 'nullable|numeric|min:0.0001',
            // Optional output batch split for batch/serial orders (sum must stay <= target remaining qty)
            'output_splits' => 'nullable|array',
            'output_splits.*.quantity' => 'nullable|numeric|min:0.0001',
            'output_splits.*.remarks' => 'nullable|string|max:255',
        ];
    }
}
