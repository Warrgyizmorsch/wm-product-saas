<?php

namespace Database\Seeders;

use App\Core\Branch\BranchContext;
use App\Core\Company\CompanyContext;
use App\Core\Tenant\TenantContext;
use App\Core\Tenant\TenantRunner;
use App\Domains\HRMS\Models\Branch;
use App\Domains\HRMS\Models\Company;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\Uom;
use App\Domains\Inventory\Services\StockService;
use App\Domains\Production\Models\ProductionBom;
use App\Domains\Production\Models\ProductionBomApproval;
use App\Domains\Production\Models\ProductionBomItem;
use App\Domains\Production\Models\Routing;
use App\Domains\Production\Models\RoutingApproval;
use App\Domains\Production\Models\RoutingOperation;
use App\Domains\Production\Models\RoutingOperationMaterial;
use App\Domains\Production\Models\WorkCenter;
use App\Domains\Production\Models\WorkCenterSection;
use App\Domains\Production\Services\BomLifecycleService;
use App\Domains\Production\Services\CountdownCalculationEngine;
use App\Domains\Production\Services\RoutingLifecycleService;
use App\Domains\Production\Services\RoutingOperationCostCalculator;
use App\Domains\Production\Services\SectionCalculationService;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\Support\MineralCatalog;
use Database\Seeders\Support\MineralOrg;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Anand Plaza Mineral demo: production data (docs/mineral_production_plan_2026-12-11.md). Additive; safe to run again.
 * Run through MineralDemoSeeder (after the products exist).
 *
 *  - One WIP warehouse per branch (code WIP-<branch>), with opening stock of the unpacked kg products and the packing bags.
 *  - Work centres, sections and machines (tenant wide: the production masters carry no branch): Crushing & Grinding Hub,
 *    Mixing & Blending Hub, Packing Hall. Their calculation snapshots are made by the application's own engine.
 *  - Routings of 1-2 steps (crushing, grinding, mixing, packing) with alternative operations; each approved by the lifecycle service.
 *  - BOMs for the head office branch (A) of each company:
 *      unpacked kg products (Finished Goods / Final Finished Goods variants 1 and 2), BOM per 1000 kg, no packing step:
 *        P1 plain, P3 alternative operation (80/20 instead of 40/60), P5 two steps, P4 alternative operation with component alternatives
 *      sized packed products (the four bag sizes of the same variants), BOM per 1 bag, joint packing: a mixing step and a last
 *        Packing step that uses the universal bag (primary) or the matching sized bag (alternative); P2 component alternatives on variant 2
 *  - ONE generic packing BOM (type "packing") owned by the placeholder product "Packing (generic)": only the 5 empty bags
 *    (universal primary, 4 sized alternatives) and the one-step Packing routing. Packing orders use it.
 * Branches B and C and the extra Infra variant 5 get no BOM (the production masters are tenant wide, so they can be added the same way).
 */
class MineralProductionSeeder extends Seeder
{
    private int $tenantId;

    private int $userId;

    /** work centre code => [name, overhead cost per hour, sections] ; section code => [name, machines] */
    private const WORK_CENTERS = [
        'WC-MIN-01' => ['Crushing & Grinding Hub', 1200, ['SEC-MIN-CRU' => 'Crushing Section', 'SEC-MIN-GRI' => 'Grinding Section']],
        'WC-MIN-02' => ['Mixing & Blending Hub', 900, ['SEC-MIN-MIX' => 'Mixing & Blending Section']],
        'WC-MIN-03' => ['Packing Hall', 600, ['SEC-MIN-PAK' => 'Packing Section']],
    ];

    /** machine code => [section, name, type, capacity per hour, kWh per hour, operating cost per hour] */
    private const MACHINES = [
        'MAH-MIN-JAW' => ['SEC-MIN-CRU', 'Jaw Crusher', 'jaw_crusher', 2000, 55, 450],
        'MAH-MIN-CONE' => ['SEC-MIN-CRU', 'Cone Crusher', 'cone_crusher', 2500, 75, 520],
        'MAH-MIN-BALL' => ['SEC-MIN-GRI', 'Ball Mill', 'ball_mill', 1500, 90, 600],
        'MAH-MIN-ROLL' => ['SEC-MIN-GRI', 'Roller Mill', 'roller_mill', 1800, 70, 540],
        'MAH-MIN-RIBN' => ['SEC-MIN-MIX', 'Ribbon Blender (kg)', 'ribbon_blender', 3000, 30, 300],
        'MAH-MIN-RIBB' => ['SEC-MIN-MIX', 'Ribbon Blender (bags)', 'ribbon_blender', 40, 30, 300],
        'MAH-MIN-PACK' => ['SEC-MIN-PAK', 'Bagging Machine', 'packaging_line', 120, 6, 150],
    ];

    /**
     * routing number => [name, description, operations]; operation = [seq, name, section, machine, setup minutes, yield %, alt_of seq]
     * (an alternative operation replaces the primary of 'alt_of' and keeps its predecessor)
     */
    private const ROUTINGS = [
        'RTG-MIN-CRUSH' => ['Crushing', 'One step: crushing.', [
            [10, 'Crushing', 'SEC-MIN-CRU', 'MAH-MIN-JAW', 15, 98, null],
        ]],
        'RTG-MIN-CRUSH-ALT' => ['Crushing with alternative crusher', 'One step: jaw crusher, cone crusher as the alternative operation.', [
            [10, 'Crushing', 'SEC-MIN-CRU', 'MAH-MIN-JAW', 15, 98, null],
            [20, 'Crushing - cone crusher', 'SEC-MIN-CRU', 'MAH-MIN-CONE', 20, 98, 10],
        ]],
        'RTG-MIN-GRIND-MIX' => ['Grinding and Mixing', 'Two steps: grinding, then mixing / blending. No WIP between them.', [
            [10, 'Grinding', 'SEC-MIN-GRI', 'MAH-MIN-BALL', 20, 98, null],
            [20, 'Mixing / Blending', 'SEC-MIN-MIX', 'MAH-MIN-RIBN', 10, 100, null],
        ]],
        'RTG-MIN-GRIND-MIX-ALT' => ['Grinding and Mixing with alternative mill', 'Grinding (ball mill, roller mill as the alternative operation), then mixing / blending.', [
            [10, 'Grinding', 'SEC-MIN-GRI', 'MAH-MIN-BALL', 20, 98, null],
            [20, 'Grinding - roller mill', 'SEC-MIN-GRI', 'MAH-MIN-ROLL', 25, 98, 10],
            [30, 'Mixing / Blending', 'SEC-MIN-MIX', 'MAH-MIN-RIBN', 10, 100, null],
        ]],
        'RTG-MIN-MIX-PACK' => ['Mixing and Packing (joint packing)', 'Mixing / blending, then the last step Packing into the bag.', [
            [10, 'Mixing / Blending', 'SEC-MIN-MIX', 'MAH-MIN-RIBB', 10, 100, null],
            [20, 'Packing', 'SEC-MIN-PAK', 'MAH-MIN-PACK', 5, 98, null],
        ]],
        'RTG-MIN-PACKING' => ['Packing (generic)', 'One step: packing. Time, cost and scrap % of every packing order.', [
            [10, 'Packing', 'SEC-MIN-PAK', 'MAH-MIN-PACK', 5, 98, null],
        ]],
    ];

    /** @var array<string,int> */
    private array $productIds = [];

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

        $wip = $this->wipWarehouses($orgs);
        $this->masters($tenant);

        $routings = 0;
        foreach (self::ROUTINGS as $number => [$name, $description, $ops]) {
            $routings += $this->seedRouting($number, $name, $description, $ops) ? 1 : 0;
        }

        $boms = $this->seedGenericPackingBom($orgs[0]);
        foreach ($orgs as $org) {
            $boms += $this->seedProductBoms($org, $org['branches'][0]);
        }

        $stock = $this->wipStock($orgs, $wip);

        $this->command?->info("Mineral production: {$routings} routings, {$boms} BOMs, ".count($wip).' WIP warehouses, '.$stock.' WIP stock entries.');
    }

    // ─── WIP warehouses and their stock ──────────────────────────────────────────

    /** @return array<string,int> branch code => WIP warehouse id */
    private function wipWarehouses(array $orgs): array
    {
        $now = now();
        $ids = [];
        foreach ($orgs as $org) {
            foreach ($org['branches'] as $b) {
                $code = 'WIP-'.$b['code'];
                DB::table('warehouses')->updateOrInsert(['tenant_id' => $this->tenantId, 'code' => $code], [
                    'company_id' => $org['company_id'], 'branch_id' => $b['id'], 'name' => 'WIP Warehouse - '.$b['name'],
                    'type' => 'standard', 'status' => 'active', 'address' => $b['name'], 'is_default' => 0,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                $ids[$b['code']] = (int) DB::table('warehouses')->where('tenant_id', $this->tenantId)->where('code', $code)->value('id');
            }
        }

        return $ids;
    }

    /**
     * Opening stock in each WIP warehouse: the unpacked kg products (4000 kg), the universal bag (3000) and the sized bags (1500),
     * booked the way MineralOpeningStockSeeder books stock (reference "Opening Stock", so its purge removes them too).
     */
    private function wipStock(array $orgs, array $wip): int
    {
        $companyCtx = app(CompanyContext::class);
        $branchCtx = app(BranchContext::class);
        $prevCompany = $companyCtx->company();
        $prevBranch = $branchCtx->branch();
        $made = 0;

        try {
            foreach ($orgs as $org) {
                $companyCtx->set(Company::withoutGlobalScopes()->findOrFail($org['company_id']));
                foreach ($org['branches'] as $b) {
                    $branchCtx->set(Branch::withoutGlobalScopes()->findOrFail($b['id']));
                    $products = DB::table('products')->where('tenant_id', $this->tenantId)->where('company_id', $org['company_id'])
                        ->where('branch_id', $b['id'])->whereNull('deleted_at')
                        ->where(fn ($q) => $q->where('sku', 'like', 'MIN-UFG-%')->orWhere('sku', 'like', 'MIN-UFFG-%')->orWhere('sku', 'like', 'MIN-PB-%'))
                        ->get(['id', 'sku', 'cost_price']);

                    foreach ($products as $p) {
                        $qty = str_starts_with($p->sku, 'MIN-PB-U-') ? 3000 : (str_starts_with($p->sku, 'MIN-PB-') ? 1500 : 4000);
                        $already = DB::table('stock_transactions')->where('tenant_id', $this->tenantId)->where('product_id', $p->id)
                            ->where('warehouse_id', $wip[$b['code']])->where('reference_type', 'Opening Stock')->exists();
                        if ($already) {
                            continue;
                        }
                        StockService::recordInflow($this->tenantId, (int) $p->id, $wip[$b['code']], (float) $qty, (float) $p->cost_price, 'Opening Stock');
                        $made++;
                    }
                }
            }
        } finally {
            $companyCtx->set($prevCompany);
            $branchCtx->set($prevBranch);
        }

        return $made;
    }

    // ─── Work centres, sections, machines ────────────────────────────────────────

    private function masters(Tenant $tenant): void
    {
        $now = now();
        $shifts = DB::table('production_shifts')->where('tenant_id', $this->tenantId)->pluck('code')->all();
        $shift = in_array('DAY', $shifts, true) ? ['DAY'] : array_slice($shifts, 0, 1);

        foreach (self::WORK_CENTERS as $code => [$name, $overhead, $sections]) {
            DB::table('production_work_centers')->updateOrInsert(['tenant_id' => $this->tenantId, 'code' => $code], [
                'name' => $name, 'description' => $name.' (mineral demo)', 'status' => 'active', 'overhead_cost' => $overhead,
                'calculation_countdown_minutes' => 10, 'pending_calculation_section_ids' => '[]', 'is_calculation_running' => 0,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $workCenterId = (int) DB::table('production_work_centers')->where('tenant_id', $this->tenantId)->where('code', $code)->value('id');

            foreach ($sections as $sectionCode => $sectionName) {
                DB::table('production_work_center_sections')->updateOrInsert(['tenant_id' => $this->tenantId, 'code' => $sectionCode], [
                    'work_center_id' => $workCenterId, 'name' => $sectionName, 'status' => 'active',
                    'assigned_shifts' => json_encode($shift), 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        foreach (self::MACHINES as $code => [$sectionCode, $name, $type, $capacity, $kwh, $cost]) {
            $sectionId = DB::table('production_work_center_sections')->where('tenant_id', $this->tenantId)->where('code', $sectionCode)->value('id');
            DB::table('production_machines')->updateOrInsert(['tenant_id' => $this->tenantId, 'code' => $code], [
                'section_id' => $sectionId, 'name' => $name, 'machine_type' => $type, 'manufacturer' => 'Mineral demo plant',
                'capacity' => $capacity, 'energy_source' => 'electricity', 'consumption_per_hour' => $kwh, 'energy_rate_per_unit' => 10,
                'operating_cost_per_hour' => $cost, 'status' => 'active', 'installation_date' => '2025-04-01',
                'maintenance_status' => 'operational', 'current_state' => 'Idle', 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        // The calculation snapshots (speed and cost per unit of every machine) come from the application's own engine,
        // the same call as the "Recalculate" button. Only a work centre that has none yet is calculated.
        $engine = app(CountdownCalculationEngine::class);
        app(TenantRunner::class)->run($tenant, function () use ($engine) {
            foreach (array_keys(self::WORK_CENTERS) as $code) {
                $workCenter = WorkCenter::withoutGlobalScopes()->where('tenant_id', $this->tenantId)->where('code', $code)->firstOrFail();
                if (! $workCenter->calculations()->exists()) {
                    $engine->recalculateNow($workCenter, 'manual', CountdownCalculationEngine::SCOPE_ALL);
                }
            }
        });
    }

    // ─── Routings ────────────────────────────────────────────────────────────────

    private function seedRouting(string $number, string $name, string $description, array $operations): bool
    {
        if (Routing::withTrashed()->where('tenant_id', $this->tenantId)->where('routing_number', $number)->exists()) {
            return false;
        }

        return (bool) app(TenantRunner::class)->run(Tenant::findOrFail($this->tenantId), fn () => DB::transaction(function () use ($number, $name, $description, $operations) {
            $routing = Routing::create([
                'tenant_id' => $this->tenantId, 'routing_number' => $number, 'name' => $name, 'description' => $description,
                'version' => '1.0.0', 'revision' => 0, 'is_default' => true, 'effective_from' => now()->toDateString(),
                'status' => Routing::STATUS_DRAFT, 'created_by' => $this->userId,
            ]);
            $this->routingLog($routing, RoutingApproval::ACTION_CREATED, 'Initial routing draft created.');

            $calculator = app(RoutingOperationCostCalculator::class);
            $sectionService = app(SectionCalculationService::class);
            $created = [];
            $previousPrimary = null;

            foreach ($operations as [$seq, $opName, $sectionCode, $machineCode, $setup, $yield, $altOf]) {
                $primary = $altOf ? ($created[$altOf] ?? throw new RuntimeException("{$number} operation {$seq}: unknown primary {$altOf}.")) : null;
                $section = WorkCenterSection::withoutGlobalScopes()->where('tenant_id', $this->tenantId)->where('code', $sectionCode)->firstOrFail();
                $machineId = (int) DB::table('production_machines')->where('tenant_id', $this->tenantId)->where('code', $machineCode)->value('id');

                $op = [
                    'tenant_id' => $this->tenantId, 'routing_id' => $routing->id, 'sequence' => $seq,
                    'operation_number' => 'OP-'.str_pad((string) $seq, 3, '0', STR_PAD_LEFT), 'name' => $opName,
                    'operation_type' => RoutingOperation::TYPE_MANUFACTURING,
                    'work_center_id' => $section->work_center_id, 'section_id' => $section->id, 'machine_id' => $machineId,
                    'section_manual_production_id' => null,
                    'is_alternative' => $primary !== null, 'replaces_operation_id' => $primary?->id, 'priority' => 1,
                    'previous_operation_id' => $primary ? $primary->previous_operation_id : $previousPrimary?->id,
                    'setup_time_minutes' => (float) $setup, 'setup_time_per_piece_minutes' => 0, 'wait_time_minutes' => 0,
                    'expected_yield_percentage' => (float) $yield, 'quality_required' => false, 'is_external' => false,
                ];

                $resources = $sectionService->getSnapshotResourceCosts($section);
                if (! empty($resources['not_calculated']) || ! empty($resources['has_pending_changes'])) {
                    throw new RuntimeException("{$number} {$op['operation_number']}: section {$section->code} has no current calculation snapshot.");
                }
                $result = $calculator->calculate($op, $resources);
                if ($result['error'] !== null) {
                    throw new RuntimeException("{$number} {$op['operation_number']}: machine {$machineCode} is not in the latest snapshot of {$section->code}.");
                }
                foreach (RoutingOperationCostCalculator::FIELDS as $field) {
                    $op[$field] = $result['figures'][$field] ?? 0;
                }
                $op['resource_snapshot'] = $calculator->buildResourceSnapshot($op, $result['resource'], $resources);
                $op['section_calculation_id'] = $resources['section_calculation_id'] ?? null;
                $op['section_snapshot_number'] = $resources['snapshot_number'] ?? null;
                $op['work_center_calculation_id'] = $resources['work_center_calculation_id'] ?? null;
                $op['costs_calculated_at'] = now();

                $created[$seq] = RoutingOperation::create($op);
                if ($primary === null) {
                    $previousPrimary = $created[$seq];
                }
            }

            $routing->update(['status' => Routing::STATUS_PENDING_APPROVAL]);
            $this->routingLog($routing, RoutingApproval::ACTION_SUBMITTED, 'Submitted for approval.');
            app(RoutingLifecycleService::class)->transitionOnApproval($routing->fresh(), $this->userId);

            return true;
        }));
    }

    private function routingLog(Routing $routing, string $action, string $comments): void
    {
        RoutingApproval::create(['tenant_id' => $this->tenantId, 'routing_id' => $routing->id, 'user_id' => $this->userId, 'action' => $action, 'comments' => $comments]);
    }

    // ─── BOMs ────────────────────────────────────────────────────────────────────

    /** The generic packing BOM: owned by the placeholder product "Packing (generic)" of the first company's head office. */
    private function seedGenericPackingBom(array $org): int
    {
        $branch = $org['branches'][0];
        $uom = $this->uom('NOS', 'Nos');

        $placeholder = Product::updateOrCreate(
            ['tenant_id' => $this->tenantId, 'sku' => 'MIN-PACKING-GENERIC'],
            [
                'company_id' => $org['company_id'], 'branch_id' => $branch['id'], 'name' => 'Packing (generic)', 'family' => 'PB-GENERIC',
                'type' => 'service', 'supplier_method' => 'trade', 'item_type' => 'Service', 'variation_type' => 'Single',
                'uom_id' => $uom->id, 'status' => 'active', 'cost_price' => 0, 'selling_price' => 0,
                'opening_stock' => 0, 'opening_stock_rate' => 0, 'hsn_sac' => '998599', 'gst_rate' => 18,
            ]
        );
        $this->productIds['MIN-PACKING-GENERIC'] = (int) $placeholder->id;

        $code = $branch['code'];
        $materials = [['op' => 10, 'material' => "MIN-PB-U-{$code}", 'qty' => 1]];
        foreach (['25', '50', '500', '1000'] as $i => $size) {
            $materials[] = ['op' => 10, 'material' => "MIN-PB-{$size}-{$code}", 'qty' => 1, 'alt_of' => "MIN-PB-U-{$code}", 'priority' => $i + 1];
        }

        return $this->seedBom('BOM-MIN-PACKING', 'Packing (generic): the 5 empty bags', 'packing', 'MIN-PACKING-GENERIC', 'RTG-MIN-PACKING', 1, $materials) ? 1 : 0;
    }

    /** BOMs of the head office branch of one company (see the class comment). */
    private function seedProductBoms(array $org, array $branch): int
    {
        $c = $branch['code'];
        $rm = fn (int $n) => sprintf('MIN-RM-%02d-%s', $n, $c);
        $count = 0;

        // Unpacked kg products, per 1000 kg (bags of 50 kg: RM 1 = product 2, RM 2 = product 6)
        $unpacked = [
            ['UFG', 1, 'RTG-MIN-CRUSH', [
                ['op' => 10, 'material' => $rm(2), 'qty' => 8], ['op' => 10, 'material' => $rm(6), 'qty' => 12],
            ]],
            ['UFG', 2, 'RTG-MIN-CRUSH-ALT', [
                ['op' => 10, 'material' => $rm(2), 'qty' => 8], ['op' => 10, 'material' => $rm(6), 'qty' => 12],
                ['op' => 20, 'material' => $rm(2), 'qty' => 16], ['op' => 20, 'material' => $rm(6), 'qty' => 4],
            ]],
            ['UFFG', 1, 'RTG-MIN-GRIND-MIX', [
                ['op' => 10, 'material' => $rm(2), 'qty' => 10], ['op' => 20, 'material' => $rm(6), 'qty' => 10],
            ]],
            ['UFFG', 2, 'RTG-MIN-GRIND-MIX-ALT', [
                ['op' => 10, 'material' => $rm(2), 'qty' => 8],
                ['op' => 10, 'material' => $rm(6), 'qty' => 8, 'alt_of' => $rm(2), 'priority' => 1],
                ['op' => 20, 'material' => $rm(2), 'qty' => 8],
                ['op' => 20, 'material' => $rm(6), 'qty' => 8, 'alt_of' => $rm(2), 'priority' => 1],
                ['op' => 30, 'material' => $rm(6), 'qty' => 12],
            ]],
        ];
        foreach ($unpacked as [$group, $variant, $routing, $materials]) {
            $sku = sprintf('MIN-%s-%02d-%s', $group, $variant, $c);
            $count += $this->seedBom('BOM-'.$sku, $this->productName($sku), 'manufacturing', $sku, $routing, 1000, $materials) ? 1 : 0;
        }

        // Sized (packed) products, per 1 bag, joint packing: the same recipe in bags of the product's own size
        $recipe = ['FG' => [1 => [0.6, 0.4], 2 => [0.5, 0.5]], 'FFG' => [1 => [0.7, 0.3], 2 => [0.4, 0.6]]];
        foreach (['FG', 'FFG'] as $group) {
            foreach ([1, 2] as $variant) {
                foreach ([1, 2, 3, 4] as $k) {
                    $n = 4 * ($variant - 1) + $k;
                    $size = MineralCatalog::pack($n);
                    [$a, $b] = $recipe[$group][$variant];
                    $first = $rm($k);        // RM variant 1, same bag size
                    $second = $rm(4 + $k);   // RM variant 2, same bag size
                    $materials = [
                        ['op' => 10, 'material' => $first, 'qty' => $a],
                        ['op' => 10, 'material' => $second, 'qty' => $b],
                    ];
                    if ($variant === 2) { // P2: component alternative inside the same operation
                        $materials[] = ['op' => 10, 'material' => $first, 'qty' => $b, 'alt_of' => $second, 'priority' => 1];
                    }
                    $materials[] = ['op' => 20, 'material' => "MIN-PB-U-{$c}", 'qty' => 1];
                    $materials[] = ['op' => 20, 'material' => "MIN-PB-{$size}-{$c}", 'qty' => 1, 'alt_of' => "MIN-PB-U-{$c}", 'priority' => 1];

                    $sku = sprintf('MIN-%s-%02d-%s', $group, $n, $c);
                    $count += $this->seedBom('BOM-'.$sku, $this->productName($sku), 'manufacturing', $sku, 'RTG-MIN-MIX-PACK', 1, $materials) ? 1 : 0;
                }
            }
        }

        return $count;
    }

    /**
     * One BOM: header, operation allocations and the master rows derived from them exactly like ProductionBomService::persistBomItems
     * (see TestProductionEngineeringSeeder::seedAllocations), then approval through BomLifecycleService.
     *
     * @param  array<int, array{op:int, material:string, qty:float|int, alt_of?:string, priority?:int}>  $materials
     */
    private function seedBom(string $number, string $name, string $type, string $productSku, string $routingNumber, float $baseQty, array $materials): bool
    {
        if (ProductionBom::withTrashed()->where('tenant_id', $this->tenantId)->where('bom_number', $number)->exists()) {
            return false;
        }

        $productId = $this->productId($productSku);
        $routing = Routing::where('tenant_id', $this->tenantId)->where('routing_number', $routingNumber)->firstOrFail();

        return (bool) app(TenantRunner::class)->run(Tenant::findOrFail($this->tenantId), fn () => DB::transaction(function () use ($number, $name, $type, $productId, $routing, $baseQty, $materials) {
            $bom = ProductionBom::create([
                'tenant_id' => $this->tenantId, 'bom_number' => $number, 'bom_name' => $name, 'bom_type' => $type,
                'usage_context' => 'manufacturing', 'product_id' => $productId, 'routing_id' => $routing->id,
                'base_quantity' => $baseQty, 'base_uom_id' => $this->productUomId($productId), 'version' => '1.0.0', 'revision' => 0,
                'effective_date' => now()->toDateString(), 'status' => 'draft', 'has_warning' => false,
                'operation_input_flags' => RoutingOperation::where('routing_id', $routing->id)->orderBy('sequence')->get()
                    ->mapWithKeys(fn (RoutingOperation $op) => [(string) $op->id => ! empty($op->previous_operation_id) && ! $op->is_parallel])->all(),
                'operation_vendor_material_flags' => [], 'created_by' => $this->userId,
            ]);
            $this->bomLog($bom, 'Created', 'Initial BOM draft created.');

            $this->allocations($bom, $routing, $materials);

            $bom->update(['status' => 'pending_approval']);
            $this->bomLog($bom, 'Submitted', 'Submitted for approval.');
            app(BomLifecycleService::class)->transitionOnApproval($bom->fresh(), $this->userId);
            $this->bomLog($bom, 'Approved', 'BOM version approved and set active.');

            return true;
        }));
    }

    private function allocations(ProductionBom $bom, Routing $routing, array $materials): void
    {
        $ops = RoutingOperation::where('routing_id', $routing->id)->get()->keyBy('sequence');
        $rows = [];
        foreach ($materials as $m) {
            $op = $ops[$m['op']] ?? throw new RuntimeException("{$bom->bom_number}: routing {$routing->routing_number} has no operation {$m['op']}.");
            $materialId = $this->productId($m['material']);
            $rows[] = $m + ['material_id' => $materialId, 'operation' => $op, 'uom_id' => $this->productUomId($materialId), 'is_alternative' => isset($m['alt_of'])];
        }

        $items = [];
        foreach (collect($rows)->groupBy('material_id') as $materialId => $group) {
            $primary = $alternative = 0.0;
            foreach ($group as $row) {
                if ($row['is_alternative'] || $row['operation']->is_alternative) {
                    $alternative += (float) $row['qty'];
                } else {
                    $primary += (float) $row['qty'];
                }
            }
            $items[$materialId] = ProductionBomItem::create([
                'tenant_id' => $this->tenantId, 'bom_id' => $bom->id, 'material_id' => $materialId,
                'quantity' => $primary, 'alternative_quantity' => round($alternative, 6), 'gross_quantity' => round($primary, 6),
                'uom_id' => $group->first()['uom_id'],
                'allocation_role' => $primary > 0 && $alternative > 0 ? 'mixed' : ($alternative > 0 ? 'alternative' : 'primary'),
                'material_scrap_percentage' => 0.00,
            ]);
        }

        $primaryByOpAndMaterial = [];
        foreach ($rows as $i => $row) {
            $replaces = null;
            if ($row['is_alternative']) {
                $replaces = $primaryByOpAndMaterial[$row['operation']->id.':'.$this->productId($row['alt_of'])]
                    ?? throw new RuntimeException("{$bom->bom_number}: alternative {$row['material']} replaces {$row['alt_of']}, which is not a primary on the same operation (list the primary first).");
            }

            $allocation = RoutingOperationMaterial::create([
                'tenant_id' => $this->tenantId, 'bom_id' => $bom->id, 'bom_item_id' => $items[$row['material_id']]->id,
                'routing_operation_id' => $row['operation']->id, 'material_id' => $row['material_id'], 'child_bom_id' => null,
                'quantity' => (float) $row['qty'], 'gross_quantity' => RoutingOperationMaterial::calculateGrossQuantity((float) $row['qty'], 0.0),
                'uom_id' => $row['uom_id'], 'is_alternative' => $row['is_alternative'],
                'priority' => $row['is_alternative'] ? (int) ($row['priority'] ?? 1) : null,
                'replaces_routing_material_id' => $replaces?->id, 'material_scrap_percentage' => 0.0, 'sequence' => $i + 1,
            ]);

            if (! $row['is_alternative']) {
                $primaryByOpAndMaterial[$row['operation']->id.':'.$row['material_id']] = $allocation;
            }
        }
    }

    private function bomLog(ProductionBom $bom, string $action, string $comments): void
    {
        ProductionBomApproval::create(['tenant_id' => $this->tenantId, 'bom_id' => $bom->id, 'user_id' => $this->userId, 'action' => $action, 'comments' => $comments]);
    }

    // ─── Lookups ─────────────────────────────────────────────────────────────────

    private function productId(string $sku): int
    {
        return $this->productIds[$sku] ??= (int) (DB::table('products')->where('tenant_id', $this->tenantId)->where('sku', $sku)->whereNull('deleted_at')->value('id')
            ?: throw new RuntimeException("Product {$sku} not found. Run MineralInventorySeeder first."));
    }

    private function productName(string $sku): string
    {
        return (string) DB::table('products')->where('id', $this->productId($sku))->value('name');
    }

    private function productUomId(int $productId): int
    {
        return (int) (DB::table('products')->where('id', $productId)->value('uom_id') ?? throw new RuntimeException("Product {$productId} has no unit."));
    }

    private function uom(string $code, string $name): Uom
    {
        return Uom::withoutGlobalScopes()->where('tenant_id', $this->tenantId)->whereRaw('LOWER(code) = ?', [strtolower($code)])->first()
            ?? Uom::create(['tenant_id' => $this->tenantId, 'code' => $code, 'name' => $name, 'category' => 'Goods']);
    }
}
