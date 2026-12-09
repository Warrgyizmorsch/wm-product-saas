<?php

namespace App\Domains\Production\Requests\Concerns;

use App\Domains\Inventory\Models\Product;

/**
 * Joint-BOM only checks (one input run, several outputs given as yield percentages). Used by ValidatesBomAllocations;
 * a routed BOM never reaches these.
 *
 *  - the main input (the BOM's product) is one of the input lines, once, with the base quantity;
 *  - every input material appears once (no alternatives, no operation allocation is needed);
 *  - at least one output, no duplicate output, the input is not an output;
 *  - the output yields total exactly 100 (tolerance 0.0001).
 */
trait ValidatesJointBom
{
    /** Whether this request accepts bom_structure / outputs (web create + update only; API and import stay routed). */
    protected function supportsJointBom(): bool
    {
        return false;
    }

    /** 'joint' or 'routed'. An existing BOM keeps its structure (it is chosen at creation only). */
    protected function resolveBomStructure(?\App\Domains\Production\Models\ProductionBom $existing = null): string
    {
        if (! $this->supportsJointBom()) {
            return 'routed';
        }
        if ($existing) {
            return $existing->bom_structure === 'joint' ? 'joint' : 'routed';
        }

        return $this->input('bom_structure') === 'joint' ? 'joint' : 'routed';
    }

    protected function bomJointRules(string $structure): array
    {
        if (! $this->supportsJointBom()) {
            return [];
        }

        $rules = ['bom_structure' => 'nullable|in:routed,joint'];

        if ($structure === 'joint') {
            $rules += [
                'outputs'                    => 'required|array|min:1',
                'outputs.*.product_id'       => ['required', 'integer', $this->tenantExists('products')],
                'outputs.*.yield_percentage' => 'required|numeric|gt:0|max:100',
            ];
        }

        return $rules;
    }

    protected function validateJointBom($validator, int $productId): void
    {
        $this->validateJointInputs($validator, $productId);
        $this->validateJointOutputs($validator, $productId);
    }

    private function jointProductNames(array $ids): \Illuminate\Support\Collection
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === []) {
            return collect();
        }

        return Product::withoutGlobalScopes()->whereIn('id', $ids)->pluck('name', 'id');
    }

    private function validateJointInputs($validator, int $productId): void
    {
        $items = $this->input('items');
        if (! is_array($items)) {
            return;
        }

        $names = $this->jointProductNames(collect($items)->pluck('material_id')->all());
        $baseQuantity = (float) $this->input('base_quantity', 0);
        $seen = [];
        $mainFound = false;

        foreach ($items as $index => $item) {
            if (! is_array($item)) {
                continue;
            }
            $materialId = (int) ($item['material_id'] ?? 0);
            if ($materialId <= 0) {
                continue;
            }

            if (isset($seen[$materialId])) {
                $validator->errors()->add(
                    "items.{$index}.material_id",
                    'Input material ' . ($names[$materialId] ?? ('#' . $materialId)) . ' is listed twice. Each input material can be on one line only.'
                );
            }
            $seen[$materialId] = true;

            if ($productId > 0 && $materialId === $productId) {
                $mainFound = true;
                $qty = (float) ($item['quantity'] ?? 0);
                if ($baseQuantity > 0 && abs($qty - $baseQuantity) > 0.0001) {
                    $validator->errors()->add(
                        "items.{$index}.quantity",
                        'The main input line must have the base quantity (' . $baseQuantity . '): the output yields are percentages of it.'
                    );
                }
            }
        }

        if ($productId > 0 && ! $mainFound) {
            $validator->errors()->add('items', 'The main input material (the BOM product) must be one of the input lines.');
        }
    }

    private function validateJointOutputs($validator, int $productId): void
    {
        $outputs = $this->input('outputs');
        if (! is_array($outputs) || $outputs === []) {
            $validator->errors()->add('outputs', 'A joint BOM needs at least one output.');

            return;
        }

        $names = $this->jointProductNames(collect($outputs)->pluck('product_id')->all());
        $seen = [];
        $total = 0.0;

        foreach ($outputs as $index => $row) {
            if (! is_array($row)) {
                continue;
            }
            $outputId = (int) ($row['product_id'] ?? 0);
            $total += (float) ($row['yield_percentage'] ?? 0);
            if ($outputId <= 0) {
                continue;
            }
            $label = $names[$outputId] ?? ('#' . $outputId);

            if ($productId > 0 && $outputId === $productId) {
                $validator->errors()->add("outputs.{$index}.product_id", "{$label} is the input material of this BOM and cannot also be an output.");
            }
            if (isset($seen[$outputId])) {
                $validator->errors()->add("outputs.{$index}.product_id", "Output {$label} is listed twice. Each output can be on one row only.");
            }
            $seen[$outputId] = true;
        }

        if (abs($total - 100.0) > 0.0001) {
            $validator->errors()->add('outputs', 'The output yields must total exactly 100% (now ' . rtrim(rtrim(number_format($total, 4, '.', ''), '0'), '.') . '%).');
        }
    }
}
