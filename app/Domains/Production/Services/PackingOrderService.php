<?php

namespace App\Domains\Production\Services;

use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Inventory\Services\StockService;
use App\Domains\Production\Models\ProductionBom;
use App\Domains\Production\Models\ProductionOrder;
use App\Domains\Production\Models\Routing;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Packing orders (mineral demo, 2026-12-12). A packing order is a production order of type "packing" in the same table: it turns an
 * unpacked product (kg) into a packed, sized product (bags) using an empty bag. It has operations, a schedule and shop floor logs like
 * any production order, but NO material release: the unpacked product and the bags are already on the shop floor, in the WIP
 * warehouse, and are taken from there automatically when output is logged. Packed bags are received into a warehouse afterwards with
 * the normal "receive finished goods" step.
 *
 * Its BOM is the generic packing BOM (BOM type "packing", owned by the placeholder product "Packing (generic)"): the 5 empty bags
 * and a one-step Packing routing (time, cost, scrap / yield %). The BOM only keeps the order flow working; stock is moved here.
 */
class PackingOrderService
{
    public const BOM_TYPE = 'packing';

    public function __construct(private readonly ProductionOrderService $orders)
    {
    }

    /**
     * @param array{packed_product_id:int|string, source_product_id:int|string, bag_product_id:int|string, warehouse_id:int|string,
     *              quantity:float|string, start_date:string, end_date:string, source_order_id?:int|string|null, description?:?string} $data
     */
    public function create(array $data, int $tenantId, ?int $userId = null): ProductionOrder
    {
        [$packed, $source, $bag, $warehouse, $quantity] = $this->resolve($data, $tenantId);

        [$bom, $routing] = $this->genericPacking($tenantId);

        return DB::transaction(fn () => $this->orders->createPacking([
            'tenant_id' => $tenantId,
            'order_number' => $this->nextNumber($tenantId),
            'product_id' => $packed->id,
            'bom_id' => $bom->id,
            'routing_id' => $routing->id,
            'quantity_ordered' => $quantity,
            'start_date' => $data['start_date'],
            'end_date' => $data['end_date'],
            'description' => $data['description'] ?? null,
            'source_order_id' => $data['source_order_id'] ?? null,
            'packing_source_product_id' => $source->id,
            'packing_bag_product_id' => $bag->id,
            'packing_warehouse_id' => $warehouse->id,
        ], $routing, $userId));
    }

    /** Edit a draft packing order (same checks as create); its operations are rebuilt because their times follow the quantity. */
    public function update(ProductionOrder $order, array $data, int $tenantId, ?int $userId = null): ProductionOrder
    {
        [$packed, $source, $bag, $warehouse, $quantity] = $this->resolve($data, $tenantId);
        [, $routing] = $this->genericPacking($tenantId);

        return $this->orders->updatePacking($order, [
            'product_id' => $packed->id,
            'quantity_ordered' => $quantity,
            'start_date' => $data['start_date'],
            'end_date' => $data['end_date'],
            'description' => $data['description'] ?? null,
            'packing_source_product_id' => $source->id,
            'packing_bag_product_id' => $bag->id,
            'packing_warehouse_id' => $warehouse->id,
        ], $routing, $userId);
    }

    /** The checks shared by create and update. @return array{0:Product,1:Product,2:Product,3:Warehouse,4:float} */
    private function resolve(array $data, int $tenantId): array
    {
        $packed = Product::where('tenant_id', $tenantId)->findOrFail((int) $data['packed_product_id']);
        $source = Product::where('tenant_id', $tenantId)->findOrFail((int) $data['source_product_id']);
        $bag = Product::where('tenant_id', $tenantId)->findOrFail((int) $data['bag_product_id']);
        $quantity = (float) $data['quantity'];

        if ($quantity <= 0) {
            throw new InvalidArgumentException('Enter the number of bags to pack.');
        }
        if ($packed->family && $source->family && $packed->family !== $source->family) {
            throw new InvalidArgumentException("{$packed->name} is not a pack size of {$source->name}.");
        }
        if ($bag->family !== 'PB') {
            throw new InvalidArgumentException("{$bag->name} is not a packing bag.");
        }
        // 25 kg may go into a 50 kg bag (half empty, the user's choice); a bag that holds less than the pack is refused
        if ((float) $bag->weight > 0 && (float) $packed->weight > 0 && (float) $bag->weight < (float) $packed->weight) {
            throw new InvalidArgumentException("{$bag->name} holds less than one {$packed->name}.");
        }

        $warehouse = Warehouse::where('tenant_id', $tenantId)->find((int) $data['warehouse_id']);
        if (! $warehouse || $warehouse->status !== 'active') {
            throw new InvalidArgumentException('Pick an active WIP warehouse.');
        }

        return [$packed, $source, $bag, $warehouse, $quantity];
    }

    /**
     * "Separate packing" on the production order form: one packing order per size row, linked to the production order that makes the
     * unpacked product. Packing is planned to start when that order ends and is a day long (editable by cancel and recreate for now).
     *
     * @param  array<int, array{product_id?:mixed, bags?:mixed, bag_product_id?:mixed}>  $rows
     * @return array<int, ProductionOrder>
     */
    public function createForSource(ProductionOrder $source, array $rows, int|string|null $warehouseId, ?int $userId = null): array
    {
        $rows = array_values(array_filter($rows, fn ($r) => ! empty($r['product_id']) && (float) ($r['bags'] ?? 0) > 0));
        if (! $rows) {
            return [];
        }
        if (! $warehouseId) {
            throw new InvalidArgumentException('Pick the WIP warehouse the unpacked product goes to, to create the packing orders.');
        }

        $tenantId = (int) $source->tenant_id;
        $universal = Product::where('tenant_id', $tenantId)->where('family', 'PB')->whereNull('weight')->orderBy('id')->first();
        $start = \Illuminate\Support\Carbon::parse($source->end_date);

        $orders = [];
        foreach ($rows as $row) {
            $bagId = ! empty($row['bag_product_id']) ? (int) $row['bag_product_id'] : $universal?->id;
            if (! $bagId) {
                throw new InvalidArgumentException('There is no packing bag product. Pick a bag for each size.');
            }
            $orders[] = $this->create([
                'packed_product_id' => $row['product_id'],
                'source_product_id' => $source->product_id,
                'bag_product_id' => $bagId,
                'warehouse_id' => $warehouseId,
                'quantity' => $row['bags'],
                'start_date' => $start->toDateString(),
                'end_date' => $start->copy()->addDay()->toDateString(),
                'source_order_id' => $source->id,
                'description' => "Packing of {$source->order_number}",
            ], $tenantId, $userId);
        }

        return $orders;
    }

    /**
     * Separate packing on the production order EDIT form: bring the packing orders of the source order in line with the rows posted.
     * A row with an id edits that DRAFT packing order; a row without an id creates one; a draft packing order whose row was removed is
     * deleted. A packing order that is no longer a draft (released, started) is never touched. Rows may hold no total check (user's rule).
     *
     * @param  array<int, array{id?:mixed, product_id?:mixed, bags?:mixed, bag_product_id?:mixed}>  $rows
     */
    public function syncForSource(ProductionOrder $source, array $rows, int|string|null $warehouseId, ?int $userId = null): void
    {
        $existing = $source->packingOrders()->get()->keyBy('id');
        $kept = [];
        $new = [];

        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            $valid = ! empty($row['product_id']) && (float) ($row['bags'] ?? 0) > 0;
            if ($id && $existing->has($id)) {
                $order = $existing[$id];
                if (! $order->isDraft()) {
                    $kept[] = $id; // released / started: left exactly as it is
                } elseif ($valid) {
                    $kept[] = $id;
                    $this->update($order, $this->rowData($source, $row, $warehouseId ?: $order->packing_warehouse_id), (int) $source->tenant_id, $userId);
                } // an emptied row of a draft is dropped: it is deleted below
            } elseif ($valid) {
                $new[] = $row;
            }
        }

        foreach ($existing as $id => $order) {
            if (! in_array($id, $kept, true) && $order->isDraft()) {
                $this->orders->delete($id);
            }
        }

        $this->createForSource($source, $new, $warehouseId, $userId);
    }

    /** One posted row as the data of create / update; dates follow the source order (starts when it ends, one day). */
    private function rowData(ProductionOrder $source, array $row, int|string|null $warehouseId): array
    {
        $start = \Illuminate\Support\Carbon::parse($source->end_date);
        $universal = Product::where('tenant_id', $source->tenant_id)->where('family', 'PB')->whereNull('weight')->orderBy('id')->value('id');

        return [
            'packed_product_id' => $row['product_id'],
            'source_product_id' => $source->product_id,
            'bag_product_id' => ! empty($row['bag_product_id']) ? $row['bag_product_id'] : $universal,
            'warehouse_id' => $warehouseId,
            'quantity' => $row['bags'],
            'start_date' => $start->toDateString(),
            'end_date' => $start->copy()->addDay()->toDateString(),
            'description' => "Packing of {$source->order_number}",
        ];
    }

    /** The generic packing BOM and its routing (one per branch / company, found through the BOM type). */
    public function genericPacking(int $tenantId): array
    {
        $bom = ProductionBom::where('tenant_id', $tenantId)->where('bom_type', self::BOM_TYPE)->where('status', 'approved')->orderBy('id')->first()
            ?? ProductionBom::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('bom_type', self::BOM_TYPE)->where('status', 'approved')->orderBy('id')->first();
        if (! $bom) {
            throw new InvalidArgumentException('There is no approved packing BOM (BOM type "packing"). Create it first.');
        }

        $routing = $bom->routing_id ? Routing::withoutGlobalScopes()->where('tenant_id', $tenantId)->find($bom->routing_id) : null;
        if (! $routing) {
            throw new InvalidArgumentException("The packing BOM {$bom->bom_number} has no routing.");
        }

        return [$bom, $routing];
    }

    /** Release / start rule: the unpacked product must be in the WIP warehouse (it gets there after its production order is received). */
    public function assertStockInWip(ProductionOrder $order): void
    {
        if (! $order->packing_source_product_id || ! $order->packing_warehouse_id) {
            return;
        }
        $available = StockService::getAvailableStock((int) $order->packing_source_product_id, (int) $order->packing_warehouse_id, (int) $order->tenant_id);
        if ($available <= 0) {
            throw new InvalidArgumentException('The unpacked product is not in the WIP warehouse yet. Packing can start only after it has been produced and received there.');
        }
    }

    /**
     * What one shop floor log of a packing order takes out of the WIP warehouse: the unpacked kg and the empty bags.
     * kg = bags x kg per bag, raised by the scrap of the packing routing (yield %); a kg figure typed on the log wins
     * (that is how a half-empty bag is allowed).
     *
     * @param  array<int, array<string, mixed>>  $given consumed lines sent with the log (only the unpacked product's kg is read)
     * @return array<int, array{product_id:int, quantity:float, warehouse_id:int}>
     */
    public function consumptionLines(ProductionOrder $order, float $bags, array $given = []): array
    {
        $order->loadMissing('product');
        $weight = (float) ($order->product?->weight ?: 0);
        $kg = round($bags * ($weight > 0 ? $weight : 1) / $this->yieldFactor($order), 4);

        foreach ($given as $line) {
            if ((int) ($line['product_id'] ?? 0) === (int) $order->packing_source_product_id && (float) ($line['quantity'] ?? 0) > 0) {
                $kg = (float) $line['quantity'];
            }
        }

        $warehouseId = (int) $order->packing_warehouse_id;
        $lines = [];
        if ($order->packing_source_product_id) {
            $lines[] = ['product_id' => (int) $order->packing_source_product_id, 'quantity' => $kg, 'warehouse_id' => $warehouseId];
        }
        if ($order->packing_bag_product_id) {
            $lines[] = ['product_id' => (int) $order->packing_bag_product_id, 'quantity' => $bags, 'warehouse_id' => $warehouseId];
        }

        return $lines;
    }

    /** Scrap / yield of the packing routing as a factor (95 % yield = 0.95); 1 when none is set. */
    private function yieldFactor(ProductionOrder $order): float
    {
        $yield = (float) ($order->routing?->operations()->where('is_alternative', false)->orderBy('sequence')->value('expected_yield_percentage') ?? 0);

        return ($yield > 0 && $yield < 100) ? $yield / 100 : 1.0;
    }

    private function nextNumber(int $tenantId): string
    {
        $prefix = 'PKG-'.date('Y').'-';
        $last = ProductionOrder::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('order_number', 'like', $prefix.'%')
            ->orderByDesc('id')->value('order_number');
        $next = $last ? ((int) substr($last, strlen($prefix))) + 1 : 1;

        return $prefix.str_pad((string) $next, 6, '0', STR_PAD_LEFT);
    }
}
