<?php

namespace Database\Seeders;

use App\Core\Branch\BranchContext;
use App\Core\Company\CompanyContext;
use App\Core\Tenant\TenantContext;
use App\Core\Tenant\TenantRunner;
use App\Domains\Accounting\Models\Journal;
use App\Domains\HRMS\Models\Branch;
use App\Domains\HRMS\Models\Company;
use App\Domains\Inventory\Models\Uom;
use App\Domains\Production\Models\ProductionMaintenanceWorkOrder;
use App\Domains\Production\Models\ProductionOrder;
use App\Domains\Production\Models\ProductionOrderOperation;
use App\Domains\Production\Models\ProductionQualityInspection;
use App\Domains\Production\Models\ProductionQualityPlan;
use App\Domains\Production\Models\ProductionQualityPlanParameter;
use App\Domains\Production\Models\ProductionSchedule;
use App\Domains\Production\Models\ProductionScheduleOperation;
use App\Domains\Production\Models\Routing;
use App\Domains\Production\Models\RoutingOperation;
use App\Domains\Production\Models\RoutingOperationQualityPlan;
use App\Domains\Production\Models\WorkCenter;
use App\Domains\Production\Services\CountdownCalculationEngine;
use App\Domains\Production\Services\MaintenanceWorkOrderService;
use App\Domains\Production\Services\MesExecutionService;
use App\Domains\Production\Services\PackingOrderService;
use App\Domains\Production\Services\ProductionCompositionService;
use App\Domains\Production\Services\ProductionExecutionService;
use App\Domains\Production\Services\ProductionOrderService;
use App\Domains\Production\Services\QualityInspectionService;
use App\Domains\Production\Services\QualityPlanService;
use App\Domains\Production\Services\SchedulingService;
use App\Domains\Sales\Services\MaterialRequestService;
use App\Domains\StockCorrection\Models\StockCorrection;
use App\Domains\StockCorrection\Services\StockCorrectionService;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\Support\MineralOrg;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Anand Plaza Mineral demo, Part 2 data (docs/mineral_production_plan_part2.md, P2-03). Additive, safe to run again (every
 * piece is found by its "Mineral demo <company>: <label>" marker and skipped when it exists). Run through MineralDemoSeeder,
 * after MineralProductionSeeder (routings, BOMs, WIP stock) and after the stock correction migration.
 *
 * Everything goes through the application's own services (order create / material request / issue / release / schedule /
 * MES log / receipt / complete, composition, stock correction, quality plan lifecycle, maintenance). Each piece is its own
 * transaction: when one fails it is reported on the console and the rest still runs.
 *
 * Per company, head office branch only:
 *  - 14 production orders: draft, material requested, issued + released, scheduled, running with units waiting for QC, running
 *    (output logged, not received), two completed and received, joint packing running / completed, a separate-packing order
 *    (unpacked kg completed into the WIP warehouse + three packing orders: completed, running, draft), one order waiting for the
 *    one-time composition decision and one with an approved composition (rejected once, approved as version 2).
 *  - 4 stock corrections: repack waiting for approval, repack completed, product correction completed (cost + process),
 *    product correction approved with the process running and a QC after approval planned.
 *  - Quality: 3 process plans (tenant wide, linked to the "-ALT" routings), 2 product plans per company, a passed and a failed
 *    product inspection and a passed process inspection per company.
 * Tenant wide: 11 more machines (18 in all) and the crusher maintenance data (breakdown with an open downtime, a completed and a
 * scheduled preventive work order).
 * Order QC: the process plans are linked BEFORE the orders are made so the operations of the "-ALT" routings carry them; the product
 * plans are made AFTER, so no demo order is held by a final QC.
 */
class MineralProductionOrderSeeder extends Seeder
{
    private int $tenantId;

    private int $userId;

    /** @var list<string> */
    private array $lines = [];

    /** @var list<string> */
    private array $failed = [];

    private int $skipped = 0;

    /** @var array<string,int> */
    private array $productIds = [];

    /** @var array<string,int> plan name => id */
    private array $planIds = [];

    /** machine code => [section, name, type, capacity per hour, kWh per hour, operating cost per hour] */
    private const MORE_MACHINES = [
        'MAH-MIN-JAW2' => ['SEC-MIN-CRU', 'Jaw Crusher 2', 'jaw_crusher', 2200, 55, 450],
        'MAH-MIN-CONE2' => ['SEC-MIN-CRU', 'Cone Crusher 2', 'cone_crusher', 2600, 75, 520],
        'MAH-MIN-BALL2' => ['SEC-MIN-GRI', 'Ball Mill 2', 'ball_mill', 1500, 90, 600],
        'MAH-MIN-BALL3' => ['SEC-MIN-GRI', 'Ball Mill 3', 'ball_mill', 1200, 80, 560],
        'MAH-MIN-ROLL2' => ['SEC-MIN-GRI', 'Roller Mill 2', 'roller_mill', 1800, 70, 540],
        'MAH-MIN-RIBN2' => ['SEC-MIN-MIX', 'Ribbon Blender 2 (kg)', 'ribbon_blender', 3000, 30, 300],
        'MAH-MIN-RIBN3' => ['SEC-MIN-MIX', 'Ribbon Blender 3 (kg)', 'ribbon_blender', 2500, 28, 280],
        'MAH-MIN-RIBB2' => ['SEC-MIN-MIX', 'Ribbon Blender 2 (bags)', 'ribbon_blender', 40, 30, 300],
        'MAH-MIN-PACK2' => ['SEC-MIN-PAK', 'Bagging Machine 2', 'packaging_line', 120, 6, 150],
        'MAH-MIN-PACK3' => ['SEC-MIN-PAK', 'Bagging Machine 3', 'packaging_line', 100, 6, 150],
        'MAH-MIN-PACK4' => ['SEC-MIN-PAK', 'Bagging Machine 4', 'packaging_line', 100, 6, 150],
    ];

    /** The three process plans (tenant wide). The product plans are found by their MIN- products. */
    private const PROCESS_PLANS = ['Crushing - output size check', 'Grinding - fineness check', 'Mixing - homogeneity check'];

    /**
     * Removes what this seeder made for the two mineral companies, so a full MineralDemoSeeder run starts clean (MineralCleanupSeeder
     * calls it first, before the stock is purged): production orders with everything under them, compositions, stock corrections,
     * the demo quality plans, maintenance work orders and downtimes with their journals, the extra machines. Rows tied by a foreign
     * key go through MineralCleanupSeeder::removeWithDependents; compositions, corrections and quality plans carry no key to what
     * they belong to, so they are cleared by hand. The original company's data is never touched.
     */
    public static function purge(int $tenantId): void
    {
        $companyIds = DB::table('companies')->where('tenant_id', $tenantId)
            ->whereIn('company_name', array_map(fn ($d) => $d['company']['company_name'], MineralOrg::COMPANIES))->pluck('id')->all();
        if (! $companyIds) {
            return;
        }

        DB::transaction(function () use ($tenantId, $companyIds) {
            $remove = fn (string $table, array $ids) => MineralCleanupSeeder::removeWithDependents($table, $ids);

            $orderIds = DB::table('production_orders')->where('tenant_id', $tenantId)->whereIn('company_id', $companyIds)->pluck('id')->all();
            $productIds = DB::table('products')->where('tenant_id', $tenantId)->whereIn('company_id', $companyIds)->where('sku', 'like', 'MIN-%')->pluck('id')->all();
            $machineIds = DB::table('production_machines')->where('tenant_id', $tenantId)->where('code', 'like', 'MAH-MIN-%')->pluck('id')->all();
            $extraMachineIds = DB::table('production_machines')->where('tenant_id', $tenantId)->whereIn('code', array_keys(self::MORE_MACHINES))->pluck('id')->all();
            $workOrderIds = DB::table('production_maintenance_work_orders')->where('tenant_id', $tenantId)
                ->where(fn ($q) => $q->whereIn('company_id', $companyIds)->orWhereIn('machine_id', $machineIds ?: [0]))->pluck('id')->all();
            $downtimeIds = DB::table('production_machine_downtimes')->whereIn('machine_id', $machineIds ?: [0])->pluck('id')->all();
            $historyIds = DB::table('production_machine_state_histories')->whereIn('machine_id', $machineIds ?: [0])->pluck('id')->all();
            $correctionIds = DB::table('stock_corrections')->where('tenant_id', $tenantId)->whereIn('company_id', $companyIds)->pluck('id')->all();
            $planIds = DB::table('production_quality_plans')->where('tenant_id', $tenantId)
                ->where(fn ($q) => $q->whereIn('product_id', $productIds ?: [0])->orWhereIn('name', self::PROCESS_PLANS))->pluck('id')->all();
            $compositionIds = DB::table('production_order_compositions')->whereIn('production_order_id', $orderIds ?: [0])->pluck('id')->all();
            $receiptIds = DB::table('production_subcontract_receipts')->whereIn('production_order_id', $orderIds ?: [0])->pluck('id')->all();

            // Journals of the stock moves and of the maintenance work orders (linked by type + id, no foreign key).
            $journalIds = DB::table('journals')->where('tenant_id', $tenantId)->where(function ($q) use ($companyIds, $workOrderIds) {
                $q->where(fn ($w) => $w->whereIn('company_id', $companyIds)->where('reference_type', 'stock_transaction'))
                    ->orWhere(fn ($w) => $w->where('reference_type', 'maintenance_work_order')->whereIn('reference_id', $workOrderIds ?: [0]));
            })->pluck('id')->all();
            if ($journalIds) {
                DB::table('accounting_audit_logs')->where('tenant_id', $tenantId)->where('subject_type', (new Journal)->getMorphClass())->whereIn('subject_id', $journalIds)->delete();
                $remove('journals', $journalIds);
            }
            DB::table('accounting_posting_failures')->where('tenant_id', $tenantId)->where('model_class', 'like', '%MaintenanceWorkOrder')->whereIn('model_id', $workOrderIds ?: [0])->delete();

            // Orders with everything under them (issues, receipts, schedules, operations, inspections, WIP ...).
            $remove('production_orders', $orderIds);
            $remove('production_subcontract_receipts', $receiptIds);
            DB::table('production_order_composition_items')->whereIn('composition_id', $compositionIds ?: [0])->delete();
            DB::table('production_order_compositions')->whereIn('id', $compositionIds ?: [0])->delete();

            // Stock corrections: no foreign keys at all.
            DB::table('stock_correction_process_logs')->whereIn('stock_correction_id', $correctionIds ?: [0])->delete();
            DB::table('stock_correction_qc')->whereIn('stock_correction_id', $correctionIds ?: [0])->delete();
            DB::table('stock_corrections')->whereIn('id', $correctionIds ?: [0])->delete();

            $remove('production_quality_plans', $planIds);

            // Maintenance and machines: the 11 extra machines go, the 7 base ones (made by MineralProductionSeeder) are put back to idle.
            $remove('production_maintenance_work_orders', $workOrderIds);
            $remove('production_machine_downtimes', $downtimeIds);
            $remove('production_machine_state_histories', $historyIds);
            $remove('production_machines', $extraMachineIds);
            DB::table('production_machines')->whereIn('id', $machineIds ?: [0])->update([
                'status' => 'active', 'current_state' => 'Idle', 'current_state_reason' => null, 'maintenance_status' => 'operational',
                'last_maintenance_date' => null, 'next_maintenance_due_date' => null,
            ]);
        });
    }

    public function run(): void
    {
        $tenant = Tenant::where('slug', config('tenancy.local_fallback_slug', 'demo'))->first() ?? Tenant::first();
        if (! $tenant) {
            $this->command?->error('No tenant found.');

            return;
        }
        app(TenantContext::class)->set($tenant);
        $this->tenantId = $tenant->id;
        $this->userId = (int) (User::where('email', 'admin@example.com')->value('id') ?: User::value('id'));
        $orgs = MineralOrg::load($tenant->id);

        app(TenantRunner::class)->run($tenant, function () use ($orgs, $tenant) {
            Auth::setUser(User::findOrFail($this->userId));

            // first: the spare machines are what an operation moves to when its planned machine is busy (see freeMachine)
            $this->step('More machines', fn () => $this->moreMachines());
            $this->step('Process quality plans', fn () => $this->processPlans());

            foreach ($orgs as $org) {
                $b = $org['branches'][0];
                $this->inBranch($org, $b, function () use ($org, $b) {
                    $this->seedOrders($org, $b);
                    $this->step("{$org['prefix']} product quality plans and inspections", fn () => $this->productPlans($org, $b));
                    $this->step("{$org['prefix']} stock corrections", fn () => $this->stockCorrections($org, $b));
                });
            }

            $first = $orgs[0];
            $this->inBranch($first, $first['branches'][0], fn () => $this->step('Crusher maintenance', fn () => $this->maintenance()));
            $this->step('Machine calculations', fn () => $this->recalculate($tenant));
        });

        $this->command?->info('Mineral production demo (part 2): '.count($this->lines).' pieces made, '.$this->skipped.' already there, '.count($this->failed).' failed.');
        foreach ($this->lines as $line) {
            $this->command?->line('  '.$line);
        }
        foreach ($this->failed as $line) {
            $this->command?->warn('  FAILED '.$line);
        }
    }

    /** One piece of the seed on its own: a failure is reported and the rest goes on. */
    private function step(string $label, callable $fn): void
    {
        try {
            DB::transaction($fn);
        } catch (Throwable $e) {
            $this->failed[] = $label.': '.$e->getMessage();
        }
    }

    private function inBranch(array $org, array $branch, callable $fn): void
    {
        $companyCtx = app(CompanyContext::class);
        $branchCtx = app(BranchContext::class);
        $prevCompany = $companyCtx->company();
        $prevBranch = $branchCtx->branch();
        $companyCtx->set(Company::withoutGlobalScopes()->findOrFail($org['company_id']));
        $branchCtx->set(Branch::withoutGlobalScopes()->findOrFail($branch['id']));
        try {
            $fn();
        } finally {
            $companyCtx->set($prevCompany);
            $branchCtx->set($prevBranch);
        }
    }

    // ─── Production orders ───────────────────────────────────────────────────────

    private function seedOrders(array $org, array $b): void
    {
        $c = $b['code'];
        $sku = fn (string $g, int $n) => sprintf('MIN-%s-%02d-%s', $g, $n, $c);
        $wip = (int) DB::table('warehouses')->where('tenant_id', $this->tenantId)->where('code', 'WIP-'.$c)->value('id');
        $store = (int) $b['warehouse_id'];

        $this->order($org, 'Draft order', fn ($d) => $this->create($org, $b, $sku('UFG', 1), 3000, 3, $d));

        $this->order($org, 'Material requested, not issued', function ($d) use ($org, $b, $sku) {
            $o = $this->create($org, $b, $sku('UFFG', 1), 1500, 2, $d);
            $this->requestAll($o);

            return $o;
        });

        $this->order($org, 'Issued and released, not scheduled', function ($d) use ($org, $b, $sku) {
            $o = $this->create($org, $b, $sku('UFG', 2), 2000, 1, $d);
            $this->requestAndIssueAll($o);
            app(ProductionOrderService::class)->release($o->id, $this->userId, true);

            return $o;
        });

        $this->order($org, 'Scheduled, not started', function ($d) use ($org, $b, $sku) {
            $o = $this->create($org, $b, $sku('UFFG', 2), 1200, 0, $d);
            $this->requestAndIssueAll($o);
            $this->schedule($o, 0);

            return $o;
        });

        $this->order($org, 'Running, units waiting for QC', function ($d) use ($org, $b, $sku) {
            $o = $this->create($org, $b, $sku('UFFG', 2), 1000, -2, $d);
            $this->requestAndIssueAll($o);
            $this->schedule($o, -2);
            $this->runOperation($o, 10, 1000); // the grinding operation carries a QC plan: the units wait in its open inspection

            return $o;
        });

        $this->order($org, 'Output logged, waiting for the receipt', function ($d) use ($org, $b, $sku) {
            $o = $this->create($org, $b, $sku('UFG', 1), 2500, -1, $d);
            $this->requestAndIssueAll($o);
            $this->schedule($o, -1);
            $this->runOperation($o, 10, 2500);

            return $o;
        });

        $this->order($org, 'Completed and received', function ($d) use ($org, $b, $sku, $store) {
            $o = $this->create($org, $b, $sku('UFG', 1), 2000, -9, $d);
            $this->requestAndIssueAll($o);
            $this->schedule($o, -9);
            $this->runOperation($o, 10, 2000);
            $this->finish($o, $store);

            return $o;
        });

        $this->order($org, 'Completed two-step order', function ($d) use ($org, $b, $sku, $store) {
            $o = $this->create($org, $b, $sku('UFFG', 1), 1000, -7, $d);
            $this->requestAndIssueAll($o);
            $this->schedule($o, -7);
            $this->runOperation($o, 10, 1000);
            $this->runOperation($o, 20, 1000);
            $this->finish($o, $store);

            return $o;
        });

        $this->order($org, 'Joint packing, running', function ($d) use ($org, $b, $sku) {
            $o = $this->create($org, $b, $sku('FG', 2), 200, -1, $d); // 200 bags of 50 kg
            $this->requestAndIssueAll($o);
            $this->schedule($o, -1);
            $this->runOperation($o, 10, 200);

            return $o;
        });

        $this->order($org, 'Joint packing, completed', function ($d) use ($org, $b, $sku, $store) {
            $o = $this->create($org, $b, $sku('FFG', 1), 120, -5, $d); // 120 bags of 25 kg
            $this->requestAndIssueAll($o);
            $this->schedule($o, -5);
            $this->runOperation($o, 10, 120);
            $this->runOperation($o, 20, 120);
            $this->finish($o, $store);

            return $o;
        });

        $this->order($org, 'Separate packing, unpacked order completed', function ($d) use ($org, $b, $sku, $store, $wip) {
            $source = $this->create($org, $b, $sku('UFG', 1), 3000, -12, $d);
            $this->requestAndIssueAll($source);
            $this->schedule($source, -12);
            $this->runOperation($source, 10, 3000);
            $this->finish($source, $wip); // the unpacked kg is received into the WIP warehouse

            $packing = app(PackingOrderService::class)->createForSource($source->fresh(), [
                ['product_id' => $this->productId($sku('FG', 1)), 'bags' => 80],   // 25 kg bags: completed
                ['product_id' => $this->productId($sku('FG', 2)), 'bags' => 40],   // 50 kg bags: running
                ['product_id' => $this->productId($sku('FG', 3)), 'bags' => 2],    // 500 kg bags: draft
            ], $wip, $this->userId);

            $this->schedule($packing[0], -4);
            $this->runOperation($packing[0], 10, 80);
            $this->finish($packing[0], $store);

            $this->schedule($packing[1], -1);
            $this->startOperation($packing[1], 10);

            foreach ($packing as $p) {
                $this->lines[] = sprintf('%-4s %-44s %s %s', $org['prefix'], '  packing order of the above', $p->order_number, $p->fresh()->status);
            }

            return $source;
        });

        $this->order($org, 'Composition waiting for approval', function ($d) use ($org, $b, $sku) {
            $o = $this->create($org, $b, $sku('UFG', 2), 1000, 2, $d);
            app(ProductionCompositionService::class)->submit($o, [
                'mode' => 'percentage', 'quantity' => 1000,
                'reason' => 'Trial batch with a higher share of raw material variant 2 than the standard recipe.',
                'items' => [
                    ['material_id' => $this->productId($sku('RM', 2)), 'percentage' => 35],
                    ['material_id' => $this->productId($sku('RM', 6)), 'percentage' => 65],
                ],
            ], $this->userId);

            return $o;
        });

        $this->order($org, 'Composition approved (version 2)', function ($d) use ($org, $b, $sku) {
            $o = $this->create($org, $b, $sku('UFG', 1), 1000, 3, $d);
            $service = app(ProductionCompositionService::class);
            $v1 = $service->submit($o, [
                'mode' => 'manual', 'quantity' => 1000,
                'reason' => 'Customer sample asked for an equal share of both raw materials.',
                'items' => [
                    ['material_id' => $this->productId($sku('RM', 2)), 'quantity' => 10],
                    ['material_id' => $this->productId($sku('RM', 6)), 'quantity' => 10],
                ],
            ], $this->userId);
            $service->reject($v1, $this->userId, 'Variant 2 share is too high for this grade. Keep it below 55 %.');
            $v2 = $service->submit($o->fresh(), [
                'mode' => 'percentage', 'quantity' => 1000,
                'reason' => 'Customer sample: 45 / 55 split, after the head asked for less of variant 2.',
                'items' => [
                    ['material_id' => $this->productId($sku('RM', 2)), 'percentage' => 45],
                    ['material_id' => $this->productId($sku('RM', 6)), 'percentage' => 55],
                ],
            ], $this->userId);
            $service->approve($v2, $this->userId, 'Approved for this batch only.');

            return $o;
        });
    }

    /** One order scenario: skipped when its marker is already on an order, otherwise made in its own transaction. */
    private function order(array $org, string $label, callable $fn): void
    {
        $marker = "Mineral demo {$org['prefix']}: {$label}";
        if (ProductionOrder::withoutGlobalScopes()->where('tenant_id', $this->tenantId)->where('description', $marker)->exists()) {
            $this->skipped++;

            return;
        }

        try {
            $order = DB::transaction(fn () => $fn($marker));
            $this->lines[] = sprintf('%-4s %-44s %s %s', $org['prefix'], $label, $order->order_number, $order->fresh()->status);
        } catch (Throwable $e) {
            $this->failed[] = "{$org['prefix']} {$label}: ".$e->getMessage();
        }
    }

    /** Production → Orders → Add (createDirect): the product's approved BOM and routing, dates from today. */
    private function create(array $org, array $b, string $sku, float $qty, int $startDays, string $description): ProductionOrder
    {
        $start = now()->addDays($startDays)->startOfDay();

        return app(ProductionOrderService::class)->createDirect([
            'product_id' => $this->productId($sku),
            'quantity_ordered' => $qty,
            'start_date' => $start->toDateString(),
            'end_date' => $start->copy()->addDays(5)->toDateString(),
            'company_id' => $org['company_id'],
            'branch_id' => $b['id'],
            'description' => $description,
        ], $this->tenantId, $this->userId);
    }

    /** Order → Materials → Send request: one request with every line still to request. */
    private function requestAll(ProductionOrder $order): ?\App\Domains\Production\Models\ProductionRequisitionSlip
    {
        $service = app(ProductionOrderService::class);
        $items = $service->materialRequestLines($order->fresh())
            ->filter(fn ($line) => $line['remaining'] > 0)
            ->map(fn ($line) => ['product_id' => $line['product_id'], 'quantity' => $line['remaining']])
            ->values()->all();
        if ($items === []) {
            return null;
        }

        return $service->sendMaterialRequest($order->fresh(), $items, $this->userId, 'Mineral demo material request');
    }

    /** …then the store reserves and issues every line from a warehouse that holds it. */
    private function requestAndIssueAll(ProductionOrder $order): void
    {
        $slip = $this->requestAll($order);
        if (! $slip) {
            return;
        }
        $store = app(MaterialRequestService::class);
        foreach ($slip->items()->get() as $item) {
            $qty = (float) $item->quantity_planned;
            if ($qty <= 0) {
                continue;
            }
            $warehouseId = $this->warehouseWithStock((int) $item->product_id, $qty);
            $store->reserve($this->tenantId, $item->id, $qty, $warehouseId);
            $store->issue($this->tenantId, $item->id, $qty, $warehouseId, 'Mineral demo issue');
        }
    }

    private function warehouseWithStock(int $productId, float $qty): int
    {
        $id = DB::table('product_warehouse_stocks')
            ->where('tenant_id', $this->tenantId)->where('product_id', $productId)
            ->whereRaw('(quantity - COALESCE(reserved_qty, 0)) >= ?', [$qty])
            ->orderByDesc(DB::raw('quantity - COALESCE(reserved_qty, 0)'))
            ->value('warehouse_id');
        if (! $id) {
            throw new RuntimeException("no warehouse holds {$qty} of product #{$productId}.");
        }

        return (int) $id;
    }

    /** Schedules → Generate (releases a draft / locked order) → Release to the shop floor. */
    private function schedule(ProductionOrder $order, int $startDays): ProductionSchedule
    {
        $order = $order->fresh();
        if ($order->isPreRelease()) {
            app(ProductionOrderService::class)->release($order->id, $this->userId, true);
        }
        $schedule = app(SchedulingService::class)->generateSchedule($order->fresh(), now()->addDays($startDays)->setTime(9, 0), ProductionSchedule::TYPE_FORWARD);
        $schedule->update(['status' => ProductionSchedule::STATUS_RELEASED, 'released_at' => now(), 'released_by' => $this->userId]);

        return $schedule->fresh();
    }

    /** The order's operation of that routing sequence (the primary, not an alternative). */
    private function scheduledOperation(ProductionOrder $order, int $sequence): ProductionScheduleOperation
    {
        $op = ProductionOrderOperation::where('production_order_id', $order->id)
            ->whereHas('routingOperation', fn ($q) => $q->where('sequence', $sequence))
            ->orderBy('id')->first()
            ?? throw new RuntimeException("order {$order->order_number} has no operation {$sequence}.");

        return ProductionScheduleOperation::where('production_order_operation_id', $op->id)->latest('id')->first()
            ?? throw new RuntimeException("operation {$op->operation_number} of {$order->order_number} is not scheduled.");
    }

    private function startOperation(ProductionOrder $order, int $sequence): ProductionScheduleOperation
    {
        $schedOp = $this->scheduledOperation($order, $sequence);
        if ($schedOp->fresh()->status !== ProductionScheduleOperation::STATUS_RUNNING) {
            app(MesExecutionService::class)->startOperation($schedOp->id, $this->freeMachine($schedOp), $this->userId);
        }

        return $schedOp;
    }

    /**
     * Machines are shared by the whole tenant and a machine runs one operation at a time. An order left running on purpose (units
     * waiting for QC, a packing order in progress) keeps its machine busy, so the next order moves to an idle machine of the same
     * section, type and size, exactly what the operator's "use another machine" does on the shop floor.
     */
    private function freeMachine(ProductionScheduleOperation $schedOp): ?int
    {
        if (! $schedOp->machine_id) {
            return null; // a manual batch operation: nothing to choose
        }
        $busy = fn (int $id) => ProductionScheduleOperation::withoutGlobalScopes()->where('tenant_id', $this->tenantId)
            ->where('machine_id', $id)->where('status', ProductionScheduleOperation::STATUS_RUNNING)->where('id', '!=', $schedOp->id)->exists();

        $planned = (int) $schedOp->machine_id;
        if (! $busy($planned)) {
            return $planned;
        }

        $m = DB::table('production_machines')->where('id', $planned)->first();
        $candidates = DB::table('production_machines')->where('tenant_id', $this->tenantId)->where('section_id', $m->section_id)
            ->where('machine_type', $m->machine_type)->where('status', 'active')->where('id', '!=', $planned)
            ->whereBetween('capacity', [(float) $m->capacity * 0.5, (float) $m->capacity * 1.5])->orderBy('id')->pluck('id');
        foreach ($candidates as $id) {
            if (! $busy((int) $id)) {
                return (int) $id;
            }
        }

        throw new RuntimeException("{$m->name} is busy and no idle machine of the same kind is free.");
    }

    /** MES: start the operation and complete it with the logged output. */
    private function runOperation(ProductionOrder $order, int $sequence, float $qty): void
    {
        $schedOp = $this->startOperation($order, $sequence);
        app(MesExecutionService::class)->completeOperation($schedOp->id, [
            'quantity_produced' => $qty, 'quantity_rejected' => 0, 'quantity_scrapped' => 0,
            'log_date' => now()->toDateString(), 'start_time' => '09:00', 'end_time' => '13:00',
            'operator_id' => $this->userId, 'remarks' => 'Mineral demo production log',
        ], $this->userId);
    }

    /** Finished-goods receipt of the whole order, then complete it. */
    private function finish(ProductionOrder $order, int $warehouseId): void
    {
        $order = $order->fresh();
        app(ProductionExecutionService::class)->receiveFinishedGoods(
            $order->id, (float) $order->quantity_ordered, 'passed', 'Mineral demo receipt', $this->userId, $warehouseId
        );
        $order = $order->fresh();
        if (! $order->isCompleted() && ! $order->isClosed()) {
            app(ProductionOrderService::class)->complete($order->id, $this->userId);
        }
    }

    // ─── Quality ─────────────────────────────────────────────────────────────────

    /** Three tenant-wide process plans, linked to the operations of the "-ALT" routings (used by the variant 2 products). */
    private function processPlans(): void
    {
        $crush = $this->plan('Crushing - output size check', ProductionQualityPlan::SCOPE_PROCESS, [
            $this->num('Output size (top size)', 0, 40, 'mm', 'Millimetre'),
            $this->num('Oversize material', 0, 3, 'pct', 'Percent (%)'),
            $this->passFail('Dust suppression working', 'Water spray / dust hood is on while crushing'),
        ]);
        $grind = $this->plan('Grinding - fineness check', ProductionQualityPlan::SCOPE_PROCESS, [
            $this->num('Residue on 200 mesh', 0, 8, 'pct', 'Percent (%)'),
            $this->num('Moisture content', 0, 1.5, 'pct', 'Percent (%)'),
            $this->passFail('Magnet trap clean', 'No metal particles on the magnet trap at the mill discharge'),
        ]);
        $mix = $this->plan('Mixing - homogeneity check', ProductionQualityPlan::SCOPE_PROCESS, [
            $this->num('Mixing time', 8, 15, 'min', 'Minute'),
            $this->num('Variation between 3 samples', 0, 2, 'pct', 'Percent (%)'),
            $this->passFail('No lumps in the blend', 'No lumps or colour streaks in the blend'),
        ]);

        foreach ([['RTG-MIN-CRUSH-ALT', 10, $crush], ['RTG-MIN-GRIND-MIX-ALT', 10, $grind], ['RTG-MIN-GRIND-MIX-ALT', 30, $mix]] as [$routingNumber, $sequence, $plan]) {
            $routing = Routing::where('tenant_id', $this->tenantId)->where('routing_number', $routingNumber)->first();
            $op = $routing ? RoutingOperation::where('routing_id', $routing->id)->where('sequence', $sequence)->first() : null;
            if (! $op) {
                throw new RuntimeException("Routing {$routingNumber} operation {$sequence} not found. Run MineralProductionSeeder first.");
            }
            RoutingOperationQualityPlan::firstOrCreate(
                ['tenant_id' => $this->tenantId, 'routing_operation_id' => $op->id, 'quality_plan_id' => $plan->id],
                ['is_mandatory' => true, 'sort_order' => 1]
            );
            RoutingOperation::withoutGlobalScopes()->whereKey($op->id)->update(['quality_required' => true]); // no model events on an approved routing
        }
    }

    /** Two product plans per company (50 kg Finished Goods bag, 25 kg Final Finished Goods bag) and their inspections. */
    private function productPlans(array $org, array $b): void
    {
        $c = $b['code'];
        $fg = $this->plan("Finished Goods 50 kg bag quality [{$org['prefix']}]", ProductionQualityPlan::SCOPE_PRODUCT, [
            $this->num('Moisture content', 0, 1.5, 'pct', 'Percent (%)'),
            $this->num('Fineness (passing 200 mesh)', 92, 100, 'pct', 'Percent (%)'),
            $this->num('Whiteness', 85, 100, 'pct', 'Percent (%)'),
            $this->num('Bag weight', 49.8, 50.5, 'kg', 'Kilogram'),
            $this->passFail('Bag stitching and label', 'Bag is stitched at both ends and carries the batch label'),
        ], $this->productId("MIN-FG-02-{$c}"));
        $ffg = $this->plan("Final Finished Goods 25 kg bag quality [{$org['prefix']}]", ProductionQualityPlan::SCOPE_PRODUCT, [
            $this->num('Moisture content', 0, 1.0, 'pct', 'Percent (%)'),
            $this->num('Purity (main mineral)', 96, 100, 'pct', 'Percent (%)'),
            $this->num('Particle size (passing 325 mesh)', 90, 100, 'pct', 'Percent (%)'),
            $this->num('Bag weight', 24.9, 25.2, 'kg', 'Kilogram'),
            $this->passFail('Foreign matter', 'No visible foreign matter in a spread sample'),
        ], $this->productId("MIN-FFG-01-{$c}"));

        $running = ProductionOrder::where('tenant_id', $this->tenantId)->where('description', "Mineral demo {$org['prefix']}: Joint packing, running")->value('id');
        $this->inspection($fg, 'final', true, $running);
        $this->inspection($ffg, 'final', false);
        $this->inspection($this->planByName('Grinding - fineness check'), 'in_process', true,
            ProductionOrder::where('tenant_id', $this->tenantId)->where('description', "Mineral demo {$org['prefix']}: Running, units waiting for QC")->value('id'));
    }

    private function inspection(ProductionQualityPlan $plan, string $stage, bool $pass, ?int $orderId = null): void
    {
        $exists = ProductionQualityInspection::withoutGlobalScopes()->where('tenant_id', $this->tenantId)->where('quality_plan_id', $plan->id)
            ->where('company_id', company_id())->exists();
        if ($exists) {
            $this->skipped++;

            return;
        }

        $qc = app(QualityInspectionService::class);
        $inspection = $qc->createInspection($this->tenantId, ['quality_plan_id' => $plan->id, 'stage' => $stage, 'production_order_id' => $orderId]);
        $rows = [];
        $spoilt = false;
        foreach ($plan->parameters as $p) {
            if ($p->type === ProductionQualityPlanParameter::TYPE_NUMERIC) {
                $value = ((float) $p->min_value + (float) $p->max_value) / 2;
                if (! $pass && ! $spoilt) { // the first check goes out of its limits
                    $value = (float) $p->max_value * 1.3 + 0.5;
                    $spoilt = true;
                }
                $rows[] = ['parameter_id' => $p->id, 'value_numeric' => round($value, 2)];
            } elseif ($p->type === ProductionQualityPlanParameter::TYPE_PASS_FAIL) {
                $rows[] = ['parameter_id' => $p->id, 'value_pass' => true];
            } else {
                $rows[] = ['parameter_id' => $p->id, 'value_text' => 'Seeded'];
            }
        }
        $qc->recordResults($inspection->id, $rows, $this->tenantId);
        $this->lines[] = sprintf('%-4s inspection of %s: %s', '', $plan->name, $pass ? 'passed' : 'failed');
    }

    private function plan(string $name, string $scope, array $parameters, ?int $productId = null): ProductionQualityPlan
    {
        $existing = ProductionQualityPlan::withTrashed()->where('tenant_id', $this->tenantId)->where('name', $name)->first();
        if ($existing) {
            $this->planIds[$name] = $existing->id;
            $this->skipped++;

            return $existing;
        }

        $service = app(QualityPlanService::class);
        $draft = $service->create($this->tenantId, ['name' => $name, 'type' => $scope, 'product_id' => $productId, 'parameters' => $parameters], $this->userId);
        $plan = $service->approve($service->submit($draft, $this->userId), $this->userId, 'Approved for the mineral demo.');
        $this->planIds[$name] = $plan->id;
        $this->lines[] = sprintf('%-4s quality plan %s %s', '', $plan->plan_number, $name);

        return $plan;
    }

    private function planByName(string $name): ProductionQualityPlan
    {
        return ProductionQualityPlan::where('tenant_id', $this->tenantId)->where('name', $name)->approved()->firstOrFail();
    }

    private function num(string $name, float $min, float $max, string $unitCode, string $unitName): array
    {
        return ['name' => $name, 'type' => ProductionQualityPlanParameter::TYPE_NUMERIC, 'min_value' => $min, 'max_value' => $max,
            'uom_id' => $this->unitId($unitCode, $unitName), 'is_mandatory' => true];
    }

    private function passFail(string $name, string $basis): array
    {
        return ['name' => $name, 'type' => ProductionQualityPlanParameter::TYPE_PASS_FAIL, 'basis' => $basis, 'is_mandatory' => true];
    }

    private function unitId(string $code, string $name): int
    {
        $uom = Uom::withoutGlobalScopes()->where('tenant_id', $this->tenantId)->whereRaw('LOWER(code) = ?', [strtolower($code)])->first()
            ?? Uom::create(['tenant_id' => $this->tenantId, 'code' => $code, 'name' => $name, 'category' => 'Goods']);

        return (int) $uom->id;
    }

    // ─── Stock corrections ───────────────────────────────────────────────────────

    private function stockCorrections(array $org, array $b): void
    {
        $c = $b['code'];
        $sku = fn (string $g, int $n) => sprintf('MIN-%s-%02d-%s', $g, $n, $c);
        $service = app(StockCorrectionService::class);
        $warehouse = (int) $b['warehouse_id'];
        $orderId = fn (string $label) => ProductionOrder::where('tenant_id', $this->tenantId)->where('description', "Mineral demo {$org['prefix']}: {$label}")->value('id');
        $mix = $this->planIds['Mixing - homogeneity check'] ?? null; // no QC after approval when the process plans could not be made

        $make = function (string $label, array $data, callable $then) use ($org, $service) {
            $reason = "Mineral demo {$org['prefix']}: {$label}";
            if (StockCorrection::where('tenant_id', $this->tenantId)->where('reason', $reason)->exists()) {
                $this->skipped++;

                return;
            }
            try {
                $sc = DB::transaction(function () use ($service, $data, $reason, $then) {
                    $sc = $service->save(null, $data + ['reason' => $reason], $this->tenantId, $this->userId);

                    return $then($sc) ?? $sc;
                });
                $this->lines[] = sprintf('%-4s %-44s %s %s', $org['prefix'], $label, $sc->correction_number, $sc->fresh()->status);
            } catch (Throwable $e) {
                $this->failed[] = "{$org['prefix']} {$label}: ".$e->getMessage();
            }
        };

        $make('Repack waiting for approval', [
            'type' => 'repack', 'from_product_id' => $this->productId($sku('FG', 1)), 'to_product_id' => $this->productId($sku('FG', 2)),
            'warehouse_id' => $warehouse, 'from_quantity' => 100,
        ], fn ($sc) => $service->submit($sc));

        $make('Repack completed', [
            'type' => 'repack', 'from_product_id' => $this->productId($sku('FFG', 1)), 'to_product_id' => $this->productId($sku('FFG', 2)),
            'warehouse_id' => $warehouse, 'from_quantity' => 80,
        ], function ($sc) use ($service) {
            $service->submit($sc);
            $service->approve($sc->fresh(), $this->userId, 'Approved: the 50 kg bag is needed for the next dispatch.');

            return $service->complete($sc->fresh(), $this->userId);
        });

        if ($source = $orderId('Completed and received')) {
            $make('Product correction completed (cost and process)', [
                'type' => 'product', 'source_type' => 'production_order', 'source_id' => $source,
                'to_product_id' => $this->productId($sku('UFG', 2)), 'warehouse_id' => $warehouse, 'from_quantity' => 300,
                'extra_cost' => 1200, 'process_required' => true, 'process_description' => 'Re-grind 300 kg to the finer grade of variant 2.',
            ], function ($sc) use ($service) {
                $service->submit($sc);
                $service->approve($sc->fresh(), $this->userId, 'Approved.');
                $service->startProcess($sc->fresh(), $this->userId);
                $service->logProcess($sc->fresh(), 'Ball mill 2 loaded with 300 kg; run for 2 hours.', 300, $this->userId);
                $service->finishProcess($sc->fresh(), $this->userId);

                return $service->complete($sc->fresh(), $this->userId);
            });
        }

        if ($source = $orderId('Completed two-step order')) {
            $make('Product correction approved, process running', [
                'type' => 'product', 'source_type' => 'production_order', 'source_id' => $source,
                'to_product_id' => $this->productId($sku('UFFG', 2)), 'warehouse_id' => $warehouse, 'from_quantity' => 200,
                'process_required' => true, 'process_description' => 'Re-mix 200 kg with 5 % more of raw material variant 2.',
                'qc_after_plan_id' => $mix,
            ], function ($sc) use ($service) {
                $service->submit($sc);
                $service->approve($sc->fresh(), $this->userId, 'Approved. Mix again and check the blend before the stock moves.');
                $service->startProcess($sc->fresh(), $this->userId);
                $service->logProcess($sc->fresh(), 'Blender loaded; first 60 kg mixed.', 60, $this->userId);

                return $sc->fresh();
            });
        }
    }

    // ─── Machines and maintenance ────────────────────────────────────────────────

    private function moreMachines(): void
    {
        $made = 0;
        $now = now();
        foreach (self::MORE_MACHINES as $code => [$sectionCode, $name, $type, $capacity, $kwh, $cost]) {
            $sectionId = DB::table('production_work_center_sections')->where('tenant_id', $this->tenantId)->where('code', $sectionCode)->value('id');
            if (! $sectionId) {
                throw new RuntimeException("Section {$sectionCode} not found. Run MineralProductionSeeder first.");
            }
            if (DB::table('production_machines')->where('tenant_id', $this->tenantId)->where('code', $code)->exists()) {
                continue; // never reset a machine that exists (the breakdown demo leaves Jaw Crusher 2 inactive)
            }
            DB::table('production_machines')->insert([
                'tenant_id' => $this->tenantId, 'code' => $code,
                'section_id' => $sectionId, 'name' => $name, 'machine_type' => $type, 'manufacturer' => 'Mineral demo plant',
                'capacity' => $capacity, 'energy_source' => 'electricity', 'consumption_per_hour' => $kwh, 'energy_rate_per_unit' => 10,
                'operating_cost_per_hour' => $cost, 'status' => 'active', 'installation_date' => '2025-09-01',
                'maintenance_status' => 'operational', 'current_state' => 'Idle', 'created_at' => $now, 'updated_at' => $now,
            ]);
            $made++;
        }
        $this->lines[] = sprintf('%-4s %d machines added (now %d)', '', $made, DB::table('production_machines')->where('tenant_id', $this->tenantId)->where('code', 'like', 'MAH-MIN-%')->count());
    }

    /** Crusher maintenance: a breakdown with an open downtime, a completed preventive work order and a scheduled one. */
    private function maintenance(): void
    {
        $service = app(MaintenanceWorkOrderService::class);
        $machine = fn (string $code) => (int) DB::table('production_machines')->where('tenant_id', $this->tenantId)->where('code', $code)->value('id');
        $done = fn (string $marker) => ProductionMaintenanceWorkOrder::withoutGlobalScopes()->where('tenant_id', $this->tenantId)->where('problem_description', 'like', $marker.'%')->exists();

        $try = function (string $label, callable $fn) {
            try {
                DB::transaction($fn);
                $this->lines[] = sprintf('%-4s maintenance: %s', '', $label);
            } catch (Throwable $e) {
                $this->failed[] = "maintenance {$label}: ".$e->getMessage();
            }
        };

        if (! $done('Mineral demo: Jaw Crusher 2 breakdown')) {
            $try('breakdown on Jaw Crusher 2 (open downtime)', fn () => $service->reportBreakdown(
                $this->tenantId, $machine('MAH-MIN-JAW2'), 'Mineral demo: Jaw Crusher 2 breakdown - jaw plate worn, strong vibration and low output.', $this->userId
            ));
        }

        if (! $done('Mineral demo: Cone Crusher 2 service')) {
            $try('completed preventive work order on Cone Crusher 2', function () use ($service, $machine) {
                $wo = $service->createWorkOrder($this->tenantId, [
                    'machine_id' => $machine('MAH-MIN-CONE2'), 'type' => ProductionMaintenanceWorkOrder::TYPE_PREVENTIVE,
                    'priority' => ProductionMaintenanceWorkOrder::PRIORITY_MEDIUM, 'assigned_technician_id' => $this->userId,
                    'problem_description' => 'Mineral demo: Cone Crusher 2 service - quarterly greasing, liner bolts and belt check.',
                    'planned_start' => now()->subDay(), 'planned_end' => now()->subDay()->addHours(4),
                ], $this->userId);
                $service->startWorkOrder($wo->id, $this->tenantId, $this->userId);
                $service->completeWorkOrder($wo->id, $this->tenantId, $this->userId, 'Bearings greased, liner bolts re-torqued, belt tension set.', 4.0, 'internal', 0.0, 1800.0, null, false, 0.0, null, null, 500.0);
            });
        }

        if (! $done('Mineral demo: Cone Crusher yearly overhaul')) {
            $try('scheduled preventive work order on the Cone Crusher', function () use ($service, $machine) {
                $wo = $service->createWorkOrder($this->tenantId, [
                    'machine_id' => $machine('MAH-MIN-CONE'), 'type' => ProductionMaintenanceWorkOrder::TYPE_PREVENTIVE,
                    'priority' => ProductionMaintenanceWorkOrder::PRIORITY_HIGH, 'assigned_technician_id' => $this->userId,
                    'problem_description' => 'Mineral demo: Cone Crusher yearly overhaul - mantle and concave inspection.',
                ], $this->userId);
                $service->scheduleWorkOrder(
                    $wo->id, $this->tenantId, now()->addDays(7)->setTime(9, 0)->toDateTimeString(), now()->addDays(7)->setTime(17, 0)->toDateTimeString(), $this->userId, $this->userId
                );
            });
        }
    }

    /** The new machines have no calculation snapshot yet: the same call as the work centre's Recalculate button. */
    private function recalculate(Tenant $tenant): void
    {
        $engine = app(CountdownCalculationEngine::class);
        foreach (['WC-MIN-01', 'WC-MIN-02', 'WC-MIN-03'] as $code) {
            $workCenter = WorkCenter::withoutGlobalScopes()->where('tenant_id', $this->tenantId)->where('code', $code)->first();
            if ($workCenter) {
                $engine->recalculateNow($workCenter, 'manual', CountdownCalculationEngine::SCOPE_ALL);
            }
        }
    }

    private function productId(string $sku): int
    {
        return $this->productIds[$sku] ??= (int) (DB::table('products')->where('tenant_id', $this->tenantId)->where('sku', $sku)->whereNull('deleted_at')->value('id')
            ?: throw new RuntimeException("Product {$sku} not found. Run MineralInventorySeeder first."));
    }
}
