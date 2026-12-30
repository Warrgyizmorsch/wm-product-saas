<?php

namespace App\Domains\Production\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * QU-05 / QU-06: a decision on an NCR — part (or all) of its units go to rework, scrap or use as is (with a waiver).
 */
class NcrDispositionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'decision'        => 'required|string|in:rework,scrap,use_as_is',
            'quantity'        => 'required|numeric|min:0.0001',
            'rework_type'     => 'nullable|required_if:decision,rework|string|in:minor,basic,major',
            'rework_location' => 'nullable|string|in:in_house,vendor',
            'work_center_id'  => 'nullable|integer',
            'machine_id'      => 'nullable|integer',
            'base_resource'   => 'nullable|string|max:50',
            'instructions'    => 'nullable|string|max:1000',
            'reason'          => 'nullable|required_if:decision,scrap|string|max:500',
            'scrap_action'    => 'nullable|required_if:decision,scrap|string|in:reduce_qty,replenish',
            'deviation_id'    => 'nullable|required_if:decision,use_as_is|integer',
        ];
    }

    public function messages(): array
    {
        return [
            'reason.required_if' => 'Give the scrap reason.',
            'scrap_action.required_if' => 'Choose whether to reduce order qty or replenish upstream routes.',
            'deviation_id.required_if' => '"Use as is" needs a valid deviation waiver.',
            'rework_type.required_if' => 'Choose the rework type.',
        ];
    }
}
