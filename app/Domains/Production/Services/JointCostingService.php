<?php

namespace App\Domains\Production\Services;

use App\Domains\Accounting\Models\ChartOfAccount;
use App\Domains\Accounting\Models\Journal;
use App\Domains\Accounting\Services\AccountResolverService;
use App\Domains\Accounting\Services\JournalService;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\ProductWarehouseStock;
use App\Domains\Inventory\Models\StockTransaction;
use App\Domains\Inventory\Services\MarketPriceService;
use App\Domains\Production\Models\ProductionJointRun;
use App\Domains\Production\Models\ProductionJointRunAllocation;
use App\Domains\Production\Models\ProductionJointShiftLog;
use App\Domains\Production\Models\ProductionJointShiftOutput;
use App\Domains\Production\Models\ProductionOrder;
use App\Domains\Production\Models\ProductionShift;
use App\Domains\Production\Models\WorkCenterSection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Cost of a joint-product run (VCI PDF 7.2, 7.3, 8.4 J4 to J6).
 *
 *   At Close run (postWip):
 *     J4  Dr WIP / Cr Inventory          the tar and chemicals issued to the run, ONE journal for the whole run
 *                                         (a run's material issues no longer post one journal each, see PostProductionConsumptionJournal)
 *     J5  Dr WIP / Cr Conversion absorbed  the hours typed at close x the section's rates (fuel, power, labour, maintenance, depreciation, lab and misc)
 *   When the abnormal loss is decided, or at once when there is none (postOutput):
 *     J6  Dr Inventory FG (each product) + Dr Abnormal process loss / Cr WIP
 *         the abnormal loss = the loss above standard x the average cost per MT of input; the rest goes to the products by the allocation method
 *         (default: sales value at split-off, the approved weekly market price). A rejected loss is NOT written off: it stays in the product cost.
 *   preview() re-runs the allocation with another method without posting anything.
 */
class JointCostingService
{
    public const SALES_VALUE = 'sales_value';
    public const PHYSICAL = 'physical';
    public const NRV = 'nrv';

    public const METHODS = [
        self::SALES_VALUE => 'Sales value at split-off',
        self::PHYSICAL => 'Physical quantity',
        self::NRV => 'Net realisable value',
    ];

    public function __construct(
        private readonly JournalService $journals,
        private readonly AccountResolverService $accounts,
        private readonly MarketPriceService $prices,
    ) {
    }

    // ───────────────────────────── before the close ─────────────────────────────

    /** Hours of the run: the charged shifts x the length of each shift (C, A, B are 8 hours). */
    public function defaultHours(ProductionOrder $order): float
    {
        $hours = 0.0;
        $lengths = [];
        $logs = ProductionJointShiftLog::where('tenant_id', $order->tenant_id)->where('production_order_id', $order->id)->get();
        foreach ($logs->unique(fn ($l) => $l->shift_date->toDateString() . '|' . $l->shift_code) as $log) {
            $code = (string) $log->shift_code;
            if (!isset($lengths[$code])) {
                $shift = ProductionShift::where('tenant_id', $order->tenant_id)->where('code', $code)->first();
                $lengths[$code] = $shift ? $this->shiftHours((string) $shift->start_time, (string) $shift->end_time) : 8.0;
            }
            $hours += $lengths[$code];
        }

        return round($hours, 4);
    }

    /**
     * Every valued output needs an approved weekly market price on or before today, or the allocation cannot be made.
     *
     * @throws InvalidArgumentException
     */
    public function assertPricesReady(ProductionOrder $order): void
    {
        $products = $this->outputQuantities($order);
        if ($products->isEmpty()) {
            return;
        }
        $found = $this->prices->approvedPrices((int) $order->tenant_id, $products->keys()->all(), now());
        $missing = $products->keys()->reject(fn ($id) => isset($found[$id]))->map(fn ($id) => Product::withoutGlobalScopes()->find($id)?->name ?? "#{$id}");
        if ($missing->isNotEmpty()) {
            throw new InvalidArgumentException('No approved weekly market price for ' . $missing->implode(', ') . '. Enter it under Inventory > Weekly Market Prices and have it approved, then close the run.');
        }
    }

    // ───────────────────────────── J4 and J5 ─────────────────────────────

    /** Books the materials (J4) and the conversion cost (J5) of the run and works out the cost per MT of input. */
    public function postWip(ProductionOrder $order, ProductionJointRun $run, ?float $hours, ?int $userId = null): ProductionJointRun
    {
        $tenantId = (int) $order->tenant_id;
        $hours = round($hours ?? $this->defaultHours($order), 4);
        if ($hours < 0) {
            throw new InvalidArgumentException('The run hours cannot be negative.');
        }
        $charged = (float) ProductionJointShiftLog::where('tenant_id', $tenantId)->where('production_order_id', $order->id)->sum('charge_qty');

        $wip = $this->account($tenantId, 'work_in_progress', '1320');
        $absorbed = $this->account($tenantId, null, '5130');
        if (!$wip || !$absorbed) {
            throw new InvalidArgumentException('The chart of accounts has no Inventory, WIP (1320) or Conversion cost absorbed (5130) ledger.');
        }

        return DB::transaction(function () use ($order, $run, $tenantId, $hours, $charged, $wip, $absorbed) {
            // J4: material issues of the run. An issue that already has its own journal (older runs) is not posted twice.
            $issues = StockTransaction::where('tenant_id', $tenantId)->where('reference_type', 'Production Material Issue')
                ->where('reference_id', $order->id)->where('total_value', '>', 0)->get();
            $materialCost = round((float) $issues->sum('total_value'), 2);
            $materialJournal = null;
            $open = $issues->filter(fn ($tx) => $this->journals->activePosting($tenantId, 'stock_transaction', (int) $tx->id) === null);
            if ($open->isNotEmpty()) {
                $lines = [];
                foreach ($open->groupBy('product_id') as $productId => $rows) {
                    $inventory = $this->accounts->resolveInventoryAccount(Product::withoutGlobalScopes()->find((int) $productId), $tenantId);
                    if (!$inventory) {
                        throw new InvalidArgumentException('No inventory ledger for product #' . $productId . '.');
                    }
                    $name = Product::withoutGlobalScopes()->find((int) $productId)?->name;
                    $lines[] = ['chart_of_account_id' => $inventory->id, 'credit' => round((float) $rows->sum('total_value'), 2),
                        'description' => "{$name} issued to run {$run->run_reference}: " . $this->num((float) $rows->sum('quantity')) . ' MT'];
                }
                array_unshift($lines, ['chart_of_account_id' => $wip->id, 'debit' => round((float) $open->sum('total_value'), 2),
                    'description' => "Material issued to run {$run->run_reference}"]);
                $materialJournal = $this->journals->postOnce($lines, [
                    'tenant_id' => $tenantId, 'journal_date' => now(), 'source' => Journal::SOURCE_PRODUCTION,
                    'reference_type' => 'joint_run_materials', 'reference_id' => $run->id,
                    'memo' => "PDF J4: materials issued to run {$run->run_reference}, one journal for the whole run.",
                ]);
            }

            // J5: conversion cost of the hours run
            $breakdown = $this->conversionBreakdown($order, $hours);
            $conversion = round((float) array_sum($breakdown['elements']), 2);
            $conversionJournal = null;
            if ($conversion > 0) {
                $conversionJournal = $this->journals->postOnce([
                    ['chart_of_account_id' => $wip->id, 'debit' => $conversion, 'description' => "Conversion cost of run {$run->run_reference}, {$this->num($hours)} h"],
                    ['chart_of_account_id' => $absorbed->id, 'credit' => $conversion, 'description' => 'Conversion cost absorbed: ' . collect($breakdown['elements'])->map(fn ($v, $k) => ucfirst($k) . ' ' . number_format($v, 2))->implode(', ')],
                ], [
                    'tenant_id' => $tenantId, 'journal_date' => now(), 'source' => Journal::SOURCE_PRODUCTION,
                    'reference_type' => 'joint_run_conversion', 'reference_id' => $run->id,
                    'memo' => "PDF J5: conversion cost absorbed by run {$run->run_reference} ({$this->num($hours)} h at section {$breakdown['section']}).",
                ]);
            }

            $total = round($materialCost + $conversion, 2);
            $avg = $charged > 0 ? round($total / $charged, 4) : 0.0;
            $variance = $run->variance ?? [];
            $abnormalQty = (float) $run->abnormal_loss_qty;
            $variance['unit_value'] = $avg;
            $variance['abnormal_loss_value'] = round($abnormalQty * $avg, 2);

            $run->update([
                'run_hours' => $hours, 'material_cost' => $materialCost, 'conversion_cost' => $conversion, 'conversion_breakdown' => $breakdown,
                'total_cost' => $total, 'avg_cost_per_mt' => $avg, 'abnormal_loss_value' => $variance['abnormal_loss_value'], 'variance' => $variance,
                'costing_status' => 'wip', 'costed_at' => now(),
                'materials_journal_id' => $materialJournal?->id, 'conversion_journal_id' => $conversionJournal?->id,
            ]);

            return $run->fresh();
        });
    }

    // ───────────────────────────── J6 ─────────────────────────────

    /** True when the output journal can be posted: the WIP is booked and the abnormal loss is not waiting for a decision. */
    public function readyForOutput(ProductionJointRun $run): bool
    {
        return $run->costing_status === 'wip' && $run->variance_status !== ProductionJointRun::VARIANCE_PENDING;
    }

    /** Books the finished goods and the abnormal loss (J6) and gives the stock its cost. */
    public function postOutput(ProductionOrder $order, ProductionJointRun $run, ?int $userId = null): ProductionJointRun
    {
        if ($run->costing_status === 'complete') {
            return $run;
        }
        if (!$this->readyForOutput($run)) {
            throw new InvalidArgumentException('The run cost is not ready: close the run and decide the abnormal loss first.');
        }
        $tenantId = (int) $order->tenant_id;
        $wip = $this->account($tenantId, 'work_in_progress', '1320');
        $lossAccount = $this->account($tenantId, null, '5120');
        if (!$wip || !$lossAccount) {
            throw new InvalidArgumentException('The chart of accounts has no WIP (1320) or Abnormal process loss (5120) ledger.');
        }
        $priceDate = $run->completed_at ?? now();

        return DB::transaction(function () use ($order, $run, $tenantId, $wip, $lossAccount, $priceDate) {
            $abnormalValue = $run->variance_status === ProductionJointRun::VARIANCE_APPROVED
                ? round((float) $run->abnormal_loss_qty * (float) $run->avg_cost_per_mt, 2) : 0.0;
            $toProducts = round((float) $run->total_cost - $abnormalValue, 2);

            $rows = $this->allocate($order, $toProducts, $run->allocation_method ?: self::SALES_VALUE, $priceDate);
            if ($rows->isEmpty()) {
                throw new InvalidArgumentException('The run made no valued output to carry the cost.');
            }

            $lines = [];
            foreach ($rows->groupBy(fn ($r) => (int) $this->accounts->resolveInventoryAccount(Product::withoutGlobalScopes()->find($r['product_id']), $tenantId)?->id) as $accountId => $group) {
                foreach ($group as $r) {
                    $lines[] = ['chart_of_account_id' => $accountId, 'debit' => $r['allocated_cost'],
                        'description' => "{$r['name']} {$this->num($r['quantity'])} MT at " . number_format($r['cost_per_mt'], 2) . ' per MT'];
                }
            }
            if ($abnormalValue > 0) {
                $lines[] = ['chart_of_account_id' => $lossAccount->id, 'debit' => $abnormalValue,
                    'description' => "Abnormal process loss {$this->num((float) $run->abnormal_loss_qty)} MT at " . number_format((float) $run->avg_cost_per_mt, 2) . ' per MT'];
            }
            $lines[] = ['chart_of_account_id' => $wip->id, 'credit' => round((float) $run->total_cost, 2), 'description' => "Run {$run->run_reference} cost out of WIP"];

            $journal = $this->journals->postOnce($lines, [
                'tenant_id' => $tenantId, 'journal_date' => now(), 'source' => Journal::SOURCE_PRODUCTION,
                'reference_type' => 'joint_run_output', 'reference_id' => $run->id,
                'memo' => "PDF J6: output of run {$run->run_reference} received at cost (" . (self::METHODS[$run->allocation_method] ?? $run->allocation_method) . ')'
                    . ($abnormalValue > 0 ? ', abnormal loss to the profit and loss account.' : '.'),
            ]);

            ProductionJointRunAllocation::where('tenant_id', $tenantId)->where('production_order_id', $order->id)->delete();
            foreach ($rows as $r) {
                ProductionJointRunAllocation::create([
                    'tenant_id' => $tenantId, 'production_order_id' => $order->id, 'product_id' => $r['product_id'], 'quantity' => $r['quantity'],
                    'price' => $r['price'], 'price_week' => $r['price_week'], 'sales_value' => $r['sales_value'], 'allocated_cost' => $r['allocated_cost'],
                    'cost_per_mt' => $r['cost_per_mt'], 'method' => $run->allocation_method ?: self::SALES_VALUE,
                ]);
                $this->costStock($order, (int) $r['product_id'], (float) $r['cost_per_mt']);
            }

            $variance = $run->variance ?? [];
            $variance['abnormal_loss_value'] = $abnormalValue;
            $run->update(['costing_status' => 'complete', 'output_journal_id' => $journal->id, 'abnormal_loss_value' => $abnormalValue, 'variance' => $variance, 'costed_at' => now()]);

            return $run->fresh();
        });
    }

    // ───────────────────────────── allocation ─────────────────────────────

    /**
     * The allocation of $cost over the run's outputs, without posting anything: used by postOutput() and by the "other method" preview.
     *
     * @param array<int,float> $furtherCost per product, per MT, taken off the sales value by the NRV method
     * @return Collection<int, array<string,mixed>>
     */
    public function allocate(ProductionOrder $order, float $cost, string $method, $priceDate, array $furtherCost = []): Collection
    {
        $tenantId = (int) $order->tenant_id;
        $quantities = $this->outputQuantities($order);
        if ($quantities->isEmpty()) {
            return collect();
        }
        $prices = $this->prices->approvedPrices($tenantId, $quantities->keys()->all(), $priceDate);
        $products = Product::withoutGlobalScopes()->whereIn('id', $quantities->keys())->get()->keyBy('id');

        $rows = $quantities->map(function ($qty, $productId) use ($prices, $products, $method, $furtherCost) {
            $price = (float) ($prices[$productId]['price'] ?? 0);
            $further = max(0.0, (float) ($furtherCost[$productId] ?? 0));
            $sales = round($qty * $price, 2);
            $weight = match ($method) {
                self::PHYSICAL => $qty,
                self::NRV => max(0.0, $qty * ($price - $further)),
                default => $qty * $price,
            };

            return ['product_id' => (int) $productId, 'name' => $products->get($productId)?->name, 'sku' => $products->get($productId)?->sku, 'quantity' => (float) $qty,
                'price' => $price, 'price_week' => $prices[$productId]['week_start'] ?? null, 'sales_value' => $sales, 'weight' => $weight, 'further' => $further];
        })->values();

        $totalWeight = (float) $rows->sum('weight');
        if ($totalWeight <= 0) {
            throw new InvalidArgumentException('The allocation base is zero: the products have no approved market price (or no quantity).');
        }

        $left = round($cost, 2);
        $count = $rows->count();

        return $rows->map(function ($r, $i) use (&$left, $cost, $totalWeight, $count) {
            $share = $i === $count - 1 ? $left : round($cost * $r['weight'] / $totalWeight, 2);
            $left = round($left - $share, 2);
            $r['allocated_cost'] = $share;
            $r['cost_per_mt'] = $r['quantity'] > 0 ? round($share / $r['quantity'], 4) : 0.0;

            return $r;
        });
    }

    /**
     * The allocation as it would be with another method. Nothing is posted or changed (PDF 7.3: switch the method and re-run).
     *
     * @return array{rows: Collection, cost: float, method: string}
     */
    public function preview(ProductionOrder $order, ProductionJointRun $run, string $method, array $furtherCost = []): array
    {
        $method = array_key_exists($method, self::METHODS) ? $method : self::SALES_VALUE;
        $abnormal = $run->variance_status === ProductionJointRun::VARIANCE_REJECTED ? 0.0 : round((float) $run->abnormal_loss_qty * (float) $run->avg_cost_per_mt, 2);
        $cost = round((float) $run->total_cost - $abnormal, 2);

        return ['rows' => $this->allocate($order, $cost, $method, $run->completed_at ?? now(), $furtherCost), 'cost' => $cost, 'method' => $method];
    }

    // ───────────────────────────── conversion cost ─────────────────────────────

    /**
     * The conversion cost of $hours at the section the run's routing works in: fuel and power from the energy the section's machines use
     * (units per hour x rate per unit), labour from the section's labour cost per hour, maintenance, depreciation and lab and misc from the
     * section's per-hour rates. Chemicals are not here: they are a real material issued to the run (part of J4).
     *
     * @return array{section: string, hours: float, elements: array<string,float>}
     */
    public function conversionBreakdown(ProductionOrder $order, float $hours): array
    {
        $tenantId = (int) $order->tenant_id;
        $sectionId = null;
        $routingId = DB::table('production_boms')->where('id', $order->bom_id)->value('routing_id');
        if ($routingId) {
            $sectionId = DB::table('production_routing_operations')->where('routing_id', $routingId)->whereNotNull('section_id')->orderBy('id')->value('section_id');
        }
        $section = $sectionId
            ? WorkCenterSection::withoutGlobalScopes()->where('tenant_id', $tenantId)->find($sectionId)
            : WorkCenterSection::withoutGlobalScopes()->where('tenant_id', $tenantId)->orderBy('id')->first();
        if (!$section) {
            return ['section' => '-', 'hours' => $hours, 'elements' => []];
        }

        $fuel = $power = 0.0;
        foreach (DB::table('production_machines')->where('tenant_id', $tenantId)->where('section_id', $section->id)->where('consumption_per_hour', '>', 0)->get(['energy_source', 'consumption_per_hour', 'energy_rate_per_unit']) as $m) {
            $perHour = (float) $m->consumption_per_hour * (float) $m->energy_rate_per_unit;
            if (strtolower((string) $m->energy_source) === 'electricity') {
                $power += $perHour;
            } else {
                $fuel += $perHour;
            }
        }
        $labour = (float) (app(SectionCalculationService::class)->calculate($section)['labor_cost_per_hour'] ?? 0);

        $elements = [
            'fuel' => round($fuel * $hours, 2),
            'power' => round($power * $hours, 2),
            'labour' => round($labour * $hours, 2),
            'maintenance' => round((float) $section->maintenance_cost_per_hour * $hours, 2),
            'depreciation' => round((float) $section->depreciation_cost_per_hour * $hours, 2),
            'lab and misc' => round((float) $section->lab_misc_cost_per_hour * $hours, 2),
        ];

        return ['section' => $section->code, 'hours' => $hours, 'elements' => array_filter($elements, fn ($v) => $v > 0)];
    }

    // ───────────────────────────── helpers ─────────────────────────────

    /** @return Collection<int,float> product id => MT made by the run (valued outputs only) */
    private function outputQuantities(ProductionOrder $order): Collection
    {
        return ProductionJointShiftOutput::where('tenant_id', $order->tenant_id)->where('production_order_id', $order->id)->get()
            ->groupBy('product_id')->map(fn ($rows) => round((float) $rows->sum('quantity'), 4))->filter(fn ($q) => $q > 0);
    }

    /** The finished goods received by the run take the allocated cost: the receipt rows, then the warehouse stock average. */
    private function costStock(ProductionOrder $order, int $productId, float $costPerMt): void
    {
        $tenantId = (int) $order->tenant_id;
        $receipts = StockTransaction::where('tenant_id', $tenantId)->where('reference_type', 'Production Receipt')->where('reference_id', $order->id)
            ->where('product_id', $productId)->where('type', 'IN')->get();
        $product = Product::withoutGlobalScopes()->find($productId);

        foreach ($receipts->groupBy('warehouse_id') as $warehouseId => $rows) {
            $qty = (float) $rows->sum('quantity');
            foreach ($rows as $tx) {
                $tx->update(['unit_cost' => $costPerMt, 'total_value' => round((float) $tx->quantity * $costPerMt, 2)]);
            }
            $stock = ProductWarehouseStock::where('tenant_id', $tenantId)->where('product_id', $productId)->where('warehouse_id', $warehouseId)->lockForUpdate()->first();
            if (!$stock || (float) $stock->quantity <= 0) {
                continue;
            }
            if ($product?->inventory_valuation_method === 'FIFO') {
                $next = StockTransaction::where('tenant_id', $tenantId)->where('product_id', $productId)->where('warehouse_id', $warehouseId)
                    ->where('type', 'IN')->where('balance_qty', '>', 0)->orderBy('created_at')->first();
                $stock->update(['unit_cost' => (float) ($next?->unit_cost ?? $costPerMt)]);
            } else {
                // the receipts went in at cost 0, so quantity x average is exactly the value held before the run
                $before = (float) $stock->quantity * (float) $stock->unit_cost;
                $stock->update(['unit_cost' => round(($before + $qty * $costPerMt) / (float) $stock->quantity, 4)]);
            }
        }
    }

    private function account(int $tenantId, ?string $systemKey, string $code): ?ChartOfAccount
    {
        $q = ChartOfAccount::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('is_active', true);
        if ($systemKey) {
            $byKey = (clone $q)->where('system_key', $systemKey)->first();
            if ($byKey) {
                return $byKey;
            }
        }

        return (clone $q)->where('code', $code)->first();
    }

    private function shiftHours(string $start, string $end): float
    {
        [$sh, $sm] = array_map('intval', explode(':', substr($start, 0, 5)) + [0, 0]);
        [$eh, $em] = array_map('intval', explode(':', substr($end, 0, 5)) + [0, 0]);
        $minutes = ($eh * 60 + $em) - ($sh * 60 + $sm);
        if ($minutes <= 0) {
            $minutes += 24 * 60;
        }

        return round($minutes / 60, 4);
    }

    private function num(float $v): string
    {
        return rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.') ?: '0';
    }
}
