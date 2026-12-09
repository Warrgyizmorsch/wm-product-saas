<?php

namespace App\Domains\Production\Services;

use App\Domains\Inventory\Models\Product;
use App\Domains\Production\Models\ProductionBom;
use App\Domains\Production\Models\RoutingOperationMaterial;
use App\Domains\Purchase\Models\Vendor;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Joint-product planning (PDF 4.3, PRD-01): the sales-order demand for joint products (items of type `joint_product`) is
 * planned as ONE run per input material instead of one demand per product.
 *
 *  - Demand       = pending quantity of every open Material Requirement line (= sales order line) of a joint product.
 *  - Net demand   = demand - stock in hand (oldest sales order first) - open production orders of that product.
 *  - Input need   = net demand x input per unit from the product's approved BOM (BOM input / BOM base quantity, scrap included).
 *  - Group        = joint products whose BOMs use the same set of input materials. The run is sized by the HIGHEST need of
 *                   the group, because one run gives every product of the group at the same time.
 *  - Run size     = typed by the planner (whole numbers). Default = highest need rounded up. A smaller run is allowed and
 *                   shown with a warning.
 *  - Net to buy   = run - stock of the input - open purchase orders - approved purchase requisitions (a PR already turned
 *                   into a PO is not counted twice). Draft PRs are shown, not subtracted.
 *  - No approved BOM = "BOM missing": the product is listed, no yield is guessed.
 *  - A product's BOM is first a JOINT BOM (one input run, outputs by yield %) whose outputs include it, else its own BOM.
 *    Items of type `normal_loss` (process water / loss outputs) are not `joint_product`, so they are never demand.
 */
class JointProductPlanningService
{
    public const TYPE = 'joint_product';

    /** Statuses of a production order that still brings stock (same as the normal MRP screen). */
    private const OPEN_PRODUCTION_STATUSES = ['released', 'in_progress'];

    public function __construct(private readonly MrpShortageService $mrp) {}

    /** True when this Material Requirement line is for a joint product. */
    public static function isJoint(?Product $product): bool
    {
        return $product !== null && $product->type === self::TYPE;
    }

    /**
     * @param  Collection  $pendingMrs  MaterialRequirement models with items.product, salesOrder.customer loaded
     * @param  array<string,mixed>  $runSizes  run size typed by the planner, keyed by group key
     */
    public function plan(int $tenantId, Collection $pendingMrs, ?int $warehouseId = null, array $runSizes = []): array
    {
        $byProduct = $this->collectDemand($pendingMrs);

        $planned = [];      // products with a BOM: [groupKey => [product rows]]
        $bomMissing = [];

        foreach ($byProduct as $productId => $info) {
            $info = $this->allocateSupply($tenantId, $info, $warehouseId);
            $bom = $this->findBom($tenantId, $productId);
            $inputs = $bom ? $this->bomInputs($bom, $productId) : [];

            if (! $bom || $inputs === []) {
                $info['bom_number'] = $bom?->bom_number;
                $info['reason'] = $bom ? 'The BOM has no input material.' : 'No approved BOM for this product.';
                $bomMissing[] = $info;

                continue;
            }

            $ids = array_keys($inputs);
            sort($ids);
            $key = implode('-', $ids);

            $info['bom_number'] = $bom->bom_number;
            $info['inputs'] = $inputs;                 // material_id => ['qty_per_unit', ...]
            $planned[$key][] = $info;
        }

        $groups = [];
        foreach ($planned as $key => $products) {
            $groups[] = $this->buildGroup($tenantId, $key, $products, $warehouseId, $runSizes[$key] ?? null);
        }

        usort($groups, fn ($a, $b) => strcmp($a['run_material']['name'], $b['run_material']['name']));

        return [
            'groups' => $groups,
            'bom_missing' => $bomMissing,
            'summary' => [
                'groups_count' => count($groups),
                'products_count' => count($byProduct),
                'bom_missing_count' => count($bomMissing),
                'estimated_pr_total_cost' => array_sum(array_map(fn ($g) => $g['estimated_cost'], $groups)),
            ],
        ];
    }

    /** Item cost for the estimate: the stock-valued unit cost when there is one, else the cost price set on the item. */
    private function costOf(Product $product): float
    {
        $unit = (float) ($product->unit_cost ?? 0);

        return $unit > 0 ? $unit : (float) ($product->cost_price ?? 0);
    }

    // ── Demand ────────────────────────────────────────────────────────────────

    /** @return array<int, array<string,mixed>> product_id => product info with the demand lines, oldest sales order first */
    private function collectDemand(Collection $pendingMrs): array
    {
        $byProduct = [];

        foreach ($pendingMrs as $mr) {
            foreach ($mr->items as $item) {
                if (! $item->product_id || ! self::isJoint($item->product)) {
                    continue;
                }

                $ordered = (float) ($item->quantity_ordered > 0 ? $item->quantity_ordered : $item->quantity);
                $reserved = (float) $item->quantity_reserved;
                $released = (float) ($item->quantity_released ?? 0);
                $dispatched = (float) $item->dispatched_qty;
                $gone = max($dispatched, $released);
                $pending = max(0.0, $ordered - $gone - $reserved);

                if ($pending <= 0) {
                    continue;
                }

                $product = $item->product;
                $so = $mr->salesOrder;
                $byProduct[$product->id] ??= [
                    'product_id' => $product->id,
                    'name' => $product->name,
                    'sku' => $product->sku,
                    'uom' => $product->uom?->code ?? '',
                    'unit_cost' => $this->costOf($product),
                    'lines' => [],
                ];

                $byProduct[$product->id]['lines'][] = [
                    'mr_number' => $mr->requirement_number,
                    'so_id' => $so?->id,
                    'so_number' => $so?->sales_order_number,
                    'customer' => $so?->customer?->name,
                    'order_date' => $so?->order_date?->toDateString(),
                    'ordered' => $ordered,
                    'reserved' => $reserved,
                    'dispatched' => $gone,
                    'pending' => $pending,
                    'from_stock' => 0.0,
                    'from_production' => 0.0,
                    'net' => $pending,
                ];
            }
        }

        foreach ($byProduct as &$info) {
            usort($info['lines'], fn ($a, $b) => [$a['order_date'] ?? '9999', $a['so_number']] <=> [$b['order_date'] ?? '9999', $b['so_number']]);
        }
        unset($info);

        return $byProduct;
    }

    /** Take stock, then open production orders, off the demand lines (oldest first). */
    private function allocateSupply(int $tenantId, array $info, ?int $warehouseId): array
    {
        $stock = $this->mrp->getInventorySnapshot($tenantId, $info['product_id'], $warehouseId);
        $orders = $this->openProductionOrders($tenantId, $info['product_id']);

        $stockLeft = (float) $stock['available'];
        $woLeft = array_sum(array_column($orders, 'open'));

        foreach ($info['lines'] as &$line) {
            $line['from_stock'] = min($line['pending'], $stockLeft);
            $stockLeft -= $line['from_stock'];

            $rest = $line['pending'] - $line['from_stock'];
            $line['from_production'] = min($rest, $woLeft);
            $woLeft -= $line['from_production'];

            $line['net'] = $rest - $line['from_production'];
        }
        unset($line);

        $info['demand'] = array_sum(array_column($info['lines'], 'pending'));
        $info['stock'] = $stock;
        $info['production_orders'] = $orders;
        $info['production_open'] = array_sum(array_column($orders, 'open'));
        $info['from_stock'] = array_sum(array_column($info['lines'], 'from_stock'));
        $info['from_production'] = array_sum(array_column($info['lines'], 'from_production'));
        $info['net'] = array_sum(array_column($info['lines'], 'net'));

        return $info;
    }

    private function openProductionOrders(int $tenantId, int $productId): array
    {
        return DB::table('production_orders')
            ->leftJoin('sales_orders', 'sales_orders.id', '=', 'production_orders.sales_order_id')
            ->where('production_orders.tenant_id', $tenantId)
            ->where('production_orders.product_id', $productId)
            ->whereNull('production_orders.deleted_at')
            ->whereIn(DB::raw('LOWER(production_orders.status)'), self::OPEN_PRODUCTION_STATUSES)
            ->orderBy('production_orders.end_date')
            ->get([
                'production_orders.id', 'production_orders.order_number', 'production_orders.status',
                'production_orders.quantity_ordered', 'production_orders.quantity_produced',
                'production_orders.end_date', 'sales_orders.sales_order_number as so_number',
            ])
            ->map(fn ($o) => [
                'id' => $o->id,
                'number' => $o->order_number,
                'status' => $o->status,
                'ordered' => (float) $o->quantity_ordered,
                'produced' => (float) $o->quantity_produced,
                'open' => max(0.0, (float) $o->quantity_ordered - (float) $o->quantity_produced),
                'end_date' => $o->end_date,
                'so_number' => $o->so_number,
            ])
            ->filter(fn ($o) => $o['open'] > 0)
            ->values()
            ->all();
    }

    // ── BOM ───────────────────────────────────────────────────────────────────

    /**
     * A JOINT BOM (one input run, outputs by yield %) that is approved/active and lists the product as an output comes
     * first; without one, the product's own approved BOM (the old lookup).
     */
    private function findBom(int $tenantId, int $productId): ?ProductionBom
    {
        $joint = ProductionBom::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->where('bom_structure', ProductionBom::STRUCTURE_JOINT)
            ->whereIn('status', ['approved', 'active'])
            ->whereIn('id', DB::table('production_bom_outputs')
                ->where('tenant_id', $tenantId)
                ->where('product_id', $productId)
                ->select('bom_id'))
            ->with(['outputs', 'items.material.uom'])
            ->orderByDesc('id')
            ->first();

        if ($joint) {
            return $joint;
        }

        return ProductionBom::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('product_id', $productId)
            ->whereIn('status', ['approved', 'active'])
            ->with(['operationMaterials.material.uom', 'operationMaterials.routingOperation', 'items.material.uom'])
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Input material per ONE unit of the BOM's product (BOM input incl. scrap / BOM base quantity).
     *
     * A joint BOM: per ONE unit of output product p, every input line = (line quantity / base quantity) / (yield of p / 100),
     * e.g. 60 of an output with 11.5% needs 60 x 100 / 11.5 = 521.7 of the main input.
     *
     * @return array<int, array{material_id:int, name:string, sku:?string, uom:string, qty_per_unit:float, unit_cost:float}>
     */
    private function bomInputs(ProductionBom $bom, int $productId): array
    {
        $base = (float) $bom->base_quantity > 0 ? (float) $bom->base_quantity : 1.0;
        $inputs = [];

        if ($bom->isJoint()) {
            $yield = (float) ($bom->outputs->firstWhere('product_id', $productId)?->yield_percentage ?? 0);
            if ($yield <= 0) {
                return [];
            }

            foreach ($bom->items as $row) {
                if (! $row->material) {
                    continue;
                }
                $id = (int) $row->material_id;
                $inputs[$id] ??= [
                    'material_id' => $id,
                    'name' => $row->material->name,
                    'sku' => $row->material->sku,
                    'uom' => $row->material->uom?->code ?? '',
                    'qty_per_unit' => 0.0,
                    'unit_cost' => $this->costOf($row->material),
                ];
                $inputs[$id]['qty_per_unit'] += ((float) $row->quantity / $base) / ($yield / 100.0);
            }

            return $inputs;
        }

        $rows = $bom->operationMaterials->isNotEmpty() ? $bom->operationMaterials : $bom->items;

        foreach ($rows as $row) {
            if ($row->is_alternative || ! $row->material) {
                continue;
            }
            if ($row instanceof RoutingOperationMaterial && $row->routingOperation?->is_alternative) {
                continue;
            }

            $scrap = (float) ($row->material_scrap_percentage ?? 0);
            $gross = (float) ($row->gross_quantity ?? 0) > 0
                ? (float) $row->gross_quantity
                : (float) $row->quantity * (1.0 + $scrap / 100.0);

            $id = (int) $row->material_id;
            $inputs[$id] ??= [
                'material_id' => $id,
                'name' => $row->material->name,
                'sku' => $row->material->sku,
                'uom' => $row->material->uom?->code ?? '',
                'qty_per_unit' => 0.0,
                'unit_cost' => $this->costOf($row->material),
            ];
            $inputs[$id]['qty_per_unit'] += $gross / $base;
        }

        return $inputs;
    }

    // ── One group = one run ───────────────────────────────────────────────────

    private function buildGroup(int $tenantId, string $key, array $products, ?int $warehouseId, mixed $typedRun): array
    {
        // The run is counted in the main input material: the biggest input of the first product's BOM.
        $first = $products[0]['inputs'];
        uasort($first, fn ($a, $b) => $b['qty_per_unit'] <=> $a['qty_per_unit']);
        $runMaterialId = (int) array_key_first($first);
        $runMaterial = $first[$runMaterialId];

        // Input need per product = net demand x its input per unit.
        $bindingIdx = 0;
        $maxNeed = -1.0;
        foreach ($products as $i => &$p) {
            $p['per_unit'] = $p['inputs'][$runMaterialId]['qty_per_unit'];
            $p['yield_pct'] = $p['per_unit'] > 0 ? round(100 / $p['per_unit'], 4) : 0.0;
            $p['need'] = $p['net'] * $p['per_unit'];
            $p['demand_need'] = $p['demand'] * $p['per_unit'];
            if ($p['need'] > $maxNeed) {
                $maxNeed = $p['need'];
                $bindingIdx = $i;
            }
        }
        unset($p);

        $need = max(0.0, $maxNeed);
        $minRun = (int) ceil(round($need, 6));
        $run = $this->wholeNumber($typedRun, $minRun);

        foreach ($products as $i => &$p) {
            $p['is_binding'] = $need > 0 && $i === $bindingIdx;
            $p['output_at_run'] = $p['per_unit'] > 0 ? $run / $p['per_unit'] : 0.0;
            $p['surplus'] = $p['output_at_run'] - $p['net'];
        }
        unset($p);

        $shortProducts = array_values(array_filter($products, fn ($p) => $p['net'] > 0.00005 && $p['surplus'] < -0.00005));

        // Every input of the group, scaled from the binding product's BOM so a run of X of the main input is X / per-unit units.
        $bindingInputs = $products[$bindingIdx]['inputs'];
        $materials = [];
        foreach ($bindingInputs as $id => $in) {
            $ratio = $products[$bindingIdx]['per_unit'] > 0 ? $in['qty_per_unit'] / $products[$bindingIdx]['per_unit'] : 0.0;
            $required = $run * $ratio;
            $materials[] = $this->materialSupply($tenantId, $in, $required, $warehouseId) + ['is_run_material' => $id === $runMaterialId];
        }
        usort($materials, fn ($a, $b) => (int) $b['is_run_material'] <=> (int) $a['is_run_material']);

        return [
            'key' => $key,
            'run_material' => $runMaterial,
            'products' => $products,
            'binding_index' => $need > 0 ? $bindingIdx : null,
            'need' => $need,
            'min_run' => $minRun,
            'run' => $run,
            'run_typed' => $typedRun !== null && $typedRun !== '',
            'run_below_need' => $run + 0.00005 < $need,
            'short_products' => $shortProducts,
            'materials' => $materials,
            'net_to_buy_run_material' => $materials[0]['net_to_buy'] ?? 0.0,
            'estimated_cost' => array_sum(array_map(fn ($m) => $m['net_to_buy'] * $m['unit_cost'], $materials)),
        ];
    }

    /** Whole number >= 0; an empty or missing entry falls back to the default. */
    private function wholeNumber(mixed $typed, int $default): int
    {
        if ($typed === null || $typed === '' || ! is_numeric($typed)) {
            return $default;
        }

        return max(0, (int) round((float) $typed));
    }

    // ── Supply of an input material ───────────────────────────────────────────

    private function materialSupply(int $tenantId, array $in, float $required, ?int $warehouseId): array
    {
        $stock = $this->mrp->getInventorySnapshot($tenantId, $in['material_id'], $warehouseId);
        $pos = $this->openPurchaseOrders($tenantId, $in['material_id'], $warehouseId);
        $approved = $this->requisitions($tenantId, $in['material_id'], $warehouseId, ['approved', 'confirm', 'confirmed']);
        $draft = $this->requisitions($tenantId, $in['material_id'], $warehouseId, ['draft', 'pending', 'submitted']);

        $poOpen = array_sum(array_column($pos, 'open'));
        $prApproved = array_sum(array_column($approved, 'quantity'));
        $prDraft = array_sum(array_column($draft, 'quantity'));
        $covered = (float) $stock['available'] + $poOpen + $prApproved;

        return [
            'material_id' => $in['material_id'],
            'name' => $in['name'],
            'sku' => $in['sku'],
            'uom' => $in['uom'],
            'unit_cost' => $in['unit_cost'],
            'required' => $required,
            'stock' => $stock,
            'purchase_orders' => $pos,
            'po_open' => $poOpen,
            'pr_approved_list' => $approved,
            'pr_approved' => $prApproved,
            'pr_draft_list' => $draft,
            'pr_draft' => $prDraft,
            'net_to_buy' => max(0.0, $required - $covered),
        ];
    }

    private function openPurchaseOrders(int $tenantId, int $productId, ?int $warehouseId): array
    {
        $query = DB::table('purchase_order_items')
            ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
            ->where('purchase_orders.tenant_id', $tenantId)
            ->where('purchase_order_items.product_id', $productId)
            ->whereNull('purchase_orders.deleted_at')
            ->whereIn(DB::raw('LOWER(purchase_orders.status)'), ['approved', 'issued', 'partially received', 'partially_received']);

        if ($warehouseId) {
            $query->where(fn ($q) => $q->where('purchase_orders.location', (string) $warehouseId)->orWhereNull('purchase_orders.location'));
        }

        $rows = $query->orderBy('purchase_orders.date')->get([
            'purchase_orders.id as po_id', 'purchase_orders.purchase_order_number', 'purchase_orders.status',
            'purchase_orders.vendor_id', 'purchase_orders.date', 'purchase_orders.delivery_date',
            'purchase_order_items.quantity', 'purchase_order_items.received_qty',
        ]);

        $vendors = $rows->pluck('vendor_id')->filter()->unique()->all();
        $names = $vendors ? Vendor::withoutGlobalScopes()->whereIn('id', $vendors)->pluck('name', 'id') : collect();

        return $rows->map(fn ($r) => [
            'po_id' => $r->po_id,
            'number' => $r->purchase_order_number,
            'status' => $r->status,
            'vendor' => $names[$r->vendor_id] ?? null,
            'date' => $r->date,
            'delivery_date' => $r->delivery_date,
            'ordered' => (float) $r->quantity,
            'received' => (float) ($r->received_qty ?? 0),
            'open' => max(0.0, (float) $r->quantity - (float) ($r->received_qty ?? 0)),
        ])->filter(fn ($r) => $r['open'] > 0)->values()->all();
    }

    /** Purchase requisitions of the last 30 days (same window as the normal screen); a PR whose PO is already approved (or further) is skipped, the PO counts instead. A Draft PO does not hide its PR. */
    private function requisitions(int $tenantId, int $productId, ?int $warehouseId, array $statuses): array
    {
        $query = DB::table('purchase_requisition_items')
            ->join('purchase_requisitions', 'purchase_requisitions.id', '=', 'purchase_requisition_items.purchase_requisition_id')
            ->where('purchase_requisitions.tenant_id', $tenantId)
            ->where('purchase_requisition_items.product_id', $productId)
            ->whereIn(DB::raw('LOWER(purchase_requisitions.status)'), $statuses)
            ->where('purchase_requisitions.created_at', '>=', now()->subDays(30))
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))->from('purchase_orders')
                    ->whereColumn('purchase_orders.purchase_requisition_id', 'purchase_requisitions.id')
                    ->whereNull('purchase_orders.deleted_at')
                    ->whereRaw("LOWER(purchase_orders.status) NOT IN ('draft', 'cancelled', 'rejected')");
            });

        if ($warehouseId) {
            $query->where('purchase_requisition_items.warehouse_id', $warehouseId);
        }

        return $query->orderBy('purchase_requisitions.requisition_date')->get([
            'purchase_requisitions.id', 'purchase_requisitions.requisition_number', 'purchase_requisitions.status',
            'purchase_requisitions.requisition_date', 'purchase_requisition_items.quantity',
        ])->map(fn ($r) => [
            'id' => $r->id,
            'number' => $r->requisition_number,
            'status' => $r->status,
            'date' => $r->requisition_date,
            'quantity' => (float) $r->quantity,
        ])->all();
    }
}
