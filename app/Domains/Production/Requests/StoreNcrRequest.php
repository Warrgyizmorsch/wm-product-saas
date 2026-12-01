<?php

namespace App\Domains\Production\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreNcrRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // QU-03: a manual NCR is raised against a completed order (checked in NcrService), optionally on one of its QC records
        return [
            'category'              => 'required|string|in:material,process,machine,human_error',
            'description'           => 'required|string',
            'production_order_id'   => 'required|integer',
            'quality_inspection_id' => 'nullable|integer',
            'quantity'              => 'nullable|numeric|min:0',
        ];
    }
}
