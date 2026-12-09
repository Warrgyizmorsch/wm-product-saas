<?php

namespace App\Domains\Production\Requests;

use App\Domains\Production\Requests\Concerns\ValidatesBomAllocations;
use Illuminate\Foundation\Http\FormRequest;

class StoreProductionBomRequest extends FormRequest
{
    use ValidatesBomAllocations;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->prepareBomAllocationsInput();
    }

    /** Web create accepts the BOM structure (routed | joint) and the outputs of a joint BOM. */
    protected function supportsJointBom(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $structure = $this->resolveBomStructure(null);

        return array_merge(
            $this->bomHeaderRules(isUpdate: false, isApiPartial: false),
            $this->bomAllocationRules(itemsRequired: true, joint: $structure === 'joint'),
            $this->bomJointRules($structure)
        );
    }

    public function withValidator($validator): void
    {
        $validator->after(fn ($v) => $this->validateBomAllocations($v, null));
    }
}
