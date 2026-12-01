<?php

namespace App\Domains\Production\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SaveDashboardPreferencesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'dashboard_type'                 => 'required|string|in:executive,work_center,machine,andon',
            'widgets'                        => 'required|array',
            'widgets.*'                      => 'string|max:64',
            'layout'                         => 'nullable|string|in:grid,list,compact',
            'default_filters'                => 'nullable|array',
            'default_filters.work_center_id' => 'nullable|integer',
            'default_filters.machine_id'     => 'nullable|integer',
            'default_filters.date_start'     => 'nullable|date',
            'default_filters.date_end'       => 'nullable|date',
        ];
    }
}
