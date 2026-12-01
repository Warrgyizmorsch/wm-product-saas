<?php

namespace App\Domains\Production\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * QU-06: a deviation waiver — one QC plan, a start date, an expiry date and the details.
 */
class StoreDeviationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'quality_plan_id' => 'required|integer',
            'start_date'      => 'required|date',
            'expiration_date' => 'required|date|after_or_equal:start_date',
            'description'     => 'required|string|max:5000',
        ];
    }

    public function messages(): array
    {
        return [
            'expiration_date.after_or_equal' => 'The expiry date cannot be before the start date.',
        ];
    }
}
