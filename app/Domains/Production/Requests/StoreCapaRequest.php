<?php

namespace App\Domains\Production\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * QU-04: a CAPA is raised from an NCR — its 5 Whys and a corrective and/or preventive action (at least one).
 */
class StoreCapaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'ncr_id'            => 'required|integer',
            'five_whys'         => 'required|array|size:5',
            'five_whys.*'       => 'required|string|max:500',
            'corrective_action' => 'nullable|required_without:preventive_action|string|max:5000',
            'preventive_action' => 'nullable|required_without:corrective_action|string|max:5000',
        ];
    }

    public function messages(): array
    {
        return [
            'five_whys.*.required' => 'Answer all 5 Whys.',
            'corrective_action.required_without' => 'Give a corrective action, a preventive action, or both.',
            'preventive_action.required_without' => 'Give a corrective action, a preventive action, or both.',
        ];
    }
}
