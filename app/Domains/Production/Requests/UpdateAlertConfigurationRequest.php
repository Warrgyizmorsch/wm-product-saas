<?php

namespace App\Domains\Production\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateAlertConfigurationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'alert_type' => 'nullable|string|in:oee_below_threshold,scrap_rate_high,machine_idle_limit',
            'threshold'  => 'required|numeric|min:0',
            'severity'   => 'required|string|in:info,warning,critical',
            'active'     => 'nullable|boolean',
        ];
    }
}
