<?php

namespace App\Domains\Production\Requests;

use App\Domains\Production\Requests\Concerns\ValidatesBomAllocations;
use Illuminate\Foundation\Http\FormRequest;

class UpdateProductionBomRequest extends FormRequest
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

    /** Web update: a joint BOM keeps its structure and sends its outputs with the form. */
    protected function supportsJointBom(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $structure = $this->resolveBomStructure($this->resolveRouteBom());

        return array_merge(
            $this->bomHeaderRules(isUpdate: true, isApiPartial: false),
            $this->bomAllocationRules(itemsRequired: true, joint: $structure === 'joint'),
            $this->bomJointRules($structure)
        );
    }

    public function withValidator($validator): void
    {
        $validator->after(fn ($v) => $this->validateBomAllocations($v, $this->resolveRouteBom()));
    }
}
