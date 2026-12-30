<?php

namespace App\Domains\Production\DTO;

class ProductionBomDTO
{
    /**
     * @param ProductionBomItemDTO[] $items
     */
    public function __construct(
        public readonly string $bom_number,
        public readonly ?string $bom_name = null,
        public readonly string $bom_type = 'manufacturing',
        public readonly int $product_id = 0,
        public readonly ?int $routing_id = null,
        public readonly float $base_quantity = 1.00,
        public readonly ?int $base_uom_id = null,
        public readonly string $version = '1.0.0',
        public readonly ?string $revision_reason = null,
        public readonly ?string $effective_date = null,
        public readonly ?string $expiry_date = null,
        public readonly ?string $notes = null,
        public readonly array $items = [],
        public readonly ?string $usage_context = 'manufacturing',
        // BM-IMPL-03: set when saving a Duplicate / Revise copy (not a column)
        public readonly ?int $source_bom_id = null,
        // TF-01: {routing_operation_id: bool} — the operation works on the previous operation's output
        public readonly ?array $operation_input_flags = null,
        // Multi-source WIP map: {routing_operation_id: [source_routing_operation_ids]}
        public readonly ?array $operation_wip_sources = null,
        public readonly ?array $operation_vendor_material_flags = null, // SF-2
    ) {
    }

    public static function fromArray(array $data): self
    {
        $items = [];
        if (isset($data['items']) && is_array($data['items'])) {
            foreach ($data['items'] as $item) {
                $items[] = ProductionBomItemDTO::fromArray($item);
            }
        }

        $wipSources = null;
        if (isset($data['operation_wip_sources']) && is_array($data['operation_wip_sources'])) {
            $wipSources = [];
            foreach ($data['operation_wip_sources'] as $opId => $sources) {
                $wipSources[(string) (int) $opId] = array_values(array_unique(array_filter(array_map('intval', (array) $sources))));
            }
        }
        $inputFlags = isset($data['operation_input_flags']) && is_array($data['operation_input_flags'])
            ? collect($data['operation_input_flags'])->mapWithKeys(fn ($v, $k) => [(string) (int) $k => filter_var($v, FILTER_VALIDATE_BOOLEAN)])->all()
            : null;
        if ($wipSources !== null) {
            $inputFlags = $inputFlags ?? [];
            foreach ($wipSources as $opId => $srcIds) {
                $inputFlags[$opId] = !empty($srcIds);
            }
        }

        return new self(
            bom_number: $data['bom_number'] ?? '',
            bom_name: $data['bom_name'] ?? null,
            bom_type: $data['bom_type'] ?? 'manufacturing',
            product_id: (int) ($data['product_id'] ?? 0),
            routing_id: !empty($data['routing_id']) ? (int) $data['routing_id'] : null,
            base_quantity: isset($data['base_quantity']) ? (float) $data['base_quantity'] : 1.00,
            base_uom_id: !empty($data['base_uom_id']) ? (int) $data['base_uom_id'] : null,
            version: $data['version'] ?? '1.0.0',
            revision_reason: $data['revision_reason'] ?? null,
            effective_date: $data['effective_date'] ?? now()->toDateString(),
            expiry_date: $data['expiry_date'] ?? null,
            notes: $data['notes'] ?? null,
            items: $items,
            usage_context: $data['usage_context'] ?? 'manufacturing',
            source_bom_id: !empty($data['source_bom_id']) ? (int) $data['source_bom_id'] : null,
            operation_input_flags: $inputFlags,
            operation_wip_sources: $wipSources,
            // SF-2: only ticked operations are kept
            operation_vendor_material_flags: isset($data['operation_vendor_material_flags']) && is_array($data['operation_vendor_material_flags'])
                ? collect($data['operation_vendor_material_flags'])->filter(fn ($v) => filter_var($v, FILTER_VALIDATE_BOOLEAN))->mapWithKeys(fn ($v, $k) => [(string) (int) $k => true])->all()
                : null,
        );
    }

    public function toArray(): array
    {
        return [
            'bom_number' => $this->bom_number,
            'bom_name' => $this->bom_name,
            'bom_type' => $this->bom_type,
            'product_id' => $this->product_id,
            'routing_id' => $this->routing_id,
            'base_quantity' => $this->base_quantity,
            'base_uom_id' => $this->base_uom_id,
            'version' => $this->version,
            'revision_reason' => $this->revision_reason,
            'effective_date' => $this->effective_date,
            'expiry_date' => $this->expiry_date,
            'notes' => $this->notes,
            'usage_context' => $this->usage_context,
        ] + ($this->operation_input_flags !== null ? ['operation_input_flags' => $this->operation_input_flags] : [])
          + ($this->operation_wip_sources !== null ? ['operation_wip_sources' => $this->operation_wip_sources] : [])
          + ($this->operation_vendor_material_flags !== null ? ['operation_vendor_material_flags' => $this->operation_vendor_material_flags] : []);
    }
}
