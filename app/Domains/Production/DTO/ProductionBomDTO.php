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
        public readonly ?array $operation_vendor_material_flags = null, // SF-2
        // 'routed' (default) | 'joint' — a joint BOM has one input run and several outputs given as yield %
        public readonly string $bom_structure = 'routed',
        /** @var array<int, array{product_id:int, yield_percentage:float}> outputs of a joint BOM */
        public readonly array $outputs = [],
    ) {
    }

    public function isJoint(): bool
    {
        return $this->bom_structure === 'joint';
    }

    public static function fromArray(array $data): self
    {
        $items = [];
        if (isset($data['items']) && is_array($data['items'])) {
            foreach ($data['items'] as $item) {
                $items[] = ProductionBomItemDTO::fromArray($item);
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
            operation_input_flags: isset($data['operation_input_flags']) && is_array($data['operation_input_flags'])
                ? collect($data['operation_input_flags'])->mapWithKeys(fn ($v, $k) => [(string) (int) $k => filter_var($v, FILTER_VALIDATE_BOOLEAN)])->all()
                : null,
            // SF-2: only ticked operations are kept
            operation_vendor_material_flags: isset($data['operation_vendor_material_flags']) && is_array($data['operation_vendor_material_flags'])
                ? collect($data['operation_vendor_material_flags'])->filter(fn ($v) => filter_var($v, FILTER_VALIDATE_BOOLEAN))->mapWithKeys(fn ($v, $k) => [(string) (int) $k => true])->all()
                : null,
            bom_structure: ($data['bom_structure'] ?? 'routed') === 'joint' ? 'joint' : 'routed',
            outputs: self::outputsFromArray($data['outputs'] ?? []),
        );
    }

    /** Rows with a product and a yield, in the order given. */
    private static function outputsFromArray(mixed $rows): array
    {
        $outputs = [];
        foreach ((is_array($rows) ? $rows : []) as $row) {
            if (! is_array($row) || empty($row['product_id'])) {
                continue;
            }
            $outputs[] = [
                'product_id' => (int) $row['product_id'],
                'yield_percentage' => (float) ($row['yield_percentage'] ?? 0),
            ];
        }

        return $outputs;
    }

    public function toArray(): array
    {
        return [
            'bom_number' => $this->bom_number,
            'bom_name' => $this->bom_name,
            'bom_type' => $this->bom_type,
            'bom_structure' => $this->bom_structure,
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
          + ($this->operation_vendor_material_flags !== null ? ['operation_vendor_material_flags' => $this->operation_vendor_material_flags] : []);
    }
}
