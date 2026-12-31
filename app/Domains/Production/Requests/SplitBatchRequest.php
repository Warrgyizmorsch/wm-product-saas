<?php

namespace App\Domains\Production\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SplitBatchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'parent_batch_id'           => 'required|integer',
            'operation_id'              => 'nullable|integer',
            'splits'                    => 'required|array|min:2',
            'splits.*.planned_quantity' => 'required|numeric|min:0.0001',
            'splits.*.good_quantity'    => 'nullable|numeric|min:0',
            'splits.*.scrap_quantity'   => 'nullable|numeric|min:0',
            'splits.*.rework_quantity'  => 'nullable|numeric|min:0',
            'splits.*.rejected_quantity'=> 'nullable|numeric|min:0',
            'splits.*.serial_ids'       => 'nullable|array',
            'splits.*.serial_ids.*'     => 'integer',
            'splits.*.remarks'          => 'nullable|string|max:255',
        ];
    }
}
