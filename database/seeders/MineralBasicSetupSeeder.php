<?php

namespace Database\Seeders;

use App\Core\Branch\BranchContext;
use App\Core\Company\CompanyContext;
use App\Core\Tenant\TenantContext;
use App\Domains\Accounting\Models\CostCenter;
use App\Domains\HRMS\Models\Branch;
use App\Domains\HRMS\Models\BusinessUnit;
use App\Domains\HRMS\Models\Company;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\ProductWarehouseStock;
use App\Domains\Inventory\Models\Uom;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Inventory\Services\StockService;
use App\Domains\Production\Models\Machine;
use App\Domains\Production\Models\ProductionShift;
use App\Models\Access\Role;
use App\Models\Access\UserRole;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Clean Mineral Basic Setup seeder:
 * - 1 Super Admin account with all permissions
 * - 2 Companies: RCM (1 Default Branch -> 3 Plants) & ColorX (Branch 1 -> 4 Plants, Branch 2 -> 3 Plants)
 * - UOMs: MT (base), Kg, NOS (empty packing bags), Bag
 * - Per-branch catalog:
 *     - 4 flat Raw Materials (Marbles lumps, Stone, Dolomite Lumps, Marbles rubbles) in MT + light stock
 *     - 4 Empty Packing Bags (25 kg, 50 kg, 500 kg, 1000 kg) in NOS + light stock
 *     - 5 Finished Good Head Products (Arcka, Marble powder 10 microns, Marble powder 500 microns, Dolomite 500, Dolomite 10) in MT (dynamic child rollup, 0 direct stock)
 *     - 20 Finished Good Child Packs (5 x 4 sizes: 25/50/500/1000 kg) in MT + light stock
 * - Shifts (Day Shift, Night Shift) & Base Cost Centers
 * - Zero Sales Orders, Purchase Invoices, Dispatch Orders, Invoices, or Accounting Vouchers
 */
class MineralBasicSetupSeeder extends Seeder
{
    private const ORG_BLUEPRINT = [
        [
            'name' => 'RCM',
            'legal_name' => 'RCM Minerals Pvt Ltd',
            'is_default' => 1,
            'unit_code' => 'RCM-HO',
            'unit_name' => 'RCM Head Office',
            'branches' => [
                [
                    'code' => 'RCM-DEF',
                    'name' => 'Default Branch',
                    'is_default' => 1,
                    'warehouse_code' => 'WH-RCM-DEF',
                    'warehouse_name' => 'RCM Main Warehouse',
                    'plant_prefix' => 'RCM-PLT',
                    'plant_count' => 3,
                ],
            ],
        ],
        [
            'name' => 'ColorX',
            'legal_name' => 'ColorX Pigments & Minerals Pvt Ltd',
            'is_default' => 0,
            'unit_code' => 'CX-HO',
            'unit_name' => 'ColorX Head Office',
            'branches' => [
                [
                    'code' => 'CX-B1',
                    'name' => 'Branch 1',
                    'is_default' => 1,
                    'warehouse_code' => 'WH-CX-B1',
                    'warehouse_name' => 'ColorX Branch 1 Warehouse',
                    'plant_prefix' => 'CX1-PLT',
                    'plant_count' => 4,
                ],
                [
                    'code' => 'CX-B2',
                    'name' => 'Branch 2',
                    'is_default' => 0,
                    'warehouse_code' => 'WH-CX-B2',
                    'warehouse_name' => 'ColorX Branch 2 Warehouse',
                    'plant_prefix' => 'CX2-PLT',
                    'plant_count' => 3,
                ],
            ],
        ],
    ];

    private const BAG_PACK_SPECS = [
        25   => ['label' => '25 kg',   'bag_name' => 'Empty 25 kg Bag',         'bag_cost' => 12.00,  'bag_stock' => 1000.0, 'fg_stock_mt' => 0.500],
        50   => ['label' => '50 kg',   'bag_name' => 'Empty 50 kg Bag',         'bag_cost' => 18.00,  'bag_stock' => 800.0,  'fg_stock_mt' => 1.000],
        500  => ['label' => '500 kg',  'bag_name' => 'Empty 500 kg Jumbo Bag',  'bag_cost' => 180.00, 'bag_stock' => 150.0,  'fg_stock_mt' => 1.000],
        1000 => ['label' => '1000 kg', 'bag_name' => 'Empty 1000 kg Jumbo Bag', 'bag_cost' => 260.00, 'bag_stock' => 100.0,  'fg_stock_mt' => 1.000],
    ];

    public function run(): void
    {
        $tenant = Tenant::query()
            ->where('slug', config('tenancy.local_fallback_slug') ?: 'demo')
            ->first() ?? Tenant::query()->first();

        if (! $tenant) {
            $this->command?->error('No tenant found to seed MineralBasicSetupSeeder.');

            return;
        }

        $tenantCtx = app(TenantContext::class);
        $companyCtx = app(CompanyContext::class);
        $branchCtx = app(BranchContext::class);

        $prevTenant = $tenantCtx->tenant();
        $prevCompany = $companyCtx->company();
        $prevBranch = $branchCtx->branch();

        $tenantCtx->set($tenant);
        $companyCtx->clear();
        $branchCtx->clear();

        try {
            $this->ensureSuperAdminRoles($tenant);
            $uoms = $this->ensureUoms($tenant->id);
            $this->ensureShifts($tenant->id);
            $this->ensureBaseCostCenters($tenant->id);

            foreach (self::ORG_BLUEPRINT as $companySpec) {
                $company = Company::withoutGlobalScopes()->updateOrCreate(
                    ['tenant_id' => $tenant->id, 'company_name' => $companySpec['name']],
                    [
                        'legal_name' => $companySpec['legal_name'],
                        'currency' => 'INR',
                        'timezone' => 'Asia/Kolkata',
                        'status' => 1,
                    ]
                );
                $company->forceFill(['is_default' => $companySpec['is_default']])->save();

                $unit = BusinessUnit::withoutGlobalScopes()->updateOrCreate(
                    ['tenant_id' => $tenant->id, 'company_id' => $company->id, 'code' => $companySpec['unit_code']],
                    ['name' => $companySpec['unit_name'], 'status' => 1]
                );

                foreach ($companySpec['branches'] as $branchSpec) {
                    $branch = Branch::withoutGlobalScopes()->updateOrCreate(
                        ['tenant_id' => $tenant->id, 'code' => $branchSpec['code']],
                        [
                            'company_id' => $company->id,
                            'business_unit_id' => $unit->id,
                            'name' => $branchSpec['name'],
                            'country' => 'India',
                            'timezone' => 'Asia/Kolkata',
                            'status' => 1,
                        ]
                    );
                    $branch->forceFill(['is_default' => $branchSpec['is_default']])->save();

                    $companyCtx->set($company);
                    $branchCtx->set($branch);

                    $warehouse = Warehouse::withoutGlobalScopes()->updateOrCreate(
                        ['tenant_id' => $tenant->id, 'code' => $branchSpec['warehouse_code']],
                        [
                            'company_id' => $company->id,
                            'branch_id' => $branch->id,
                            'name' => $branchSpec['warehouse_name'],
                            'type' => 'standard',
                            'status' => 'active',
                            'is_default' => 1,
                        ]
                    );

                    // Seed Plants for this Branch
                    for ($p = 1; $p <= $branchSpec['plant_count']; $p++) {
                        Machine::withoutGlobalScopes()->updateOrCreate(
                            ['tenant_id' => $tenant->id, 'code' => "{$branchSpec['plant_prefix']}-{$p}"],
                            [
                                'company_id' => $company->id,
                                'branch_id' => $branch->id,
                                'default_warehouse_id' => $warehouse->id,
                                'name' => "Plant {$p}",
                                'machine_type' => 'Mineral Processing Plant',
                                'status' => Machine::STATUS_ACTIVE,
                            ]
                        );
                    }

                    // Seed Branch-Wise Products & Light Stock
                    $this->seedBranchCatalog($tenant->id, $company->id, $branch->id, $warehouse->id, $branchSpec['code'], $uoms);
                }
            }
        } finally {
            $companyCtx->set($prevCompany);
            $branchCtx->set($prevBranch);
            $tenantCtx->set($prevTenant);
        }

        $this->command?->info('Mineral basic data seeded: Super Admin, RCM (1 branch, 3 plants), ColorX (2 branches, 4+3 plants), 4 RMs, 4 NOS bags, 5 Head + 20 Child FGs with light stock.');
    }

    private function ensureSuperAdminRoles(Tenant $tenant): void
    {
        $user = User::query()->withoutGlobalScopes()->updateOrCreate(
            ['tenant_id' => $tenant->id, 'email' => 'admin@example.com'],
            [
                'name' => 'Super Admin',
                'role' => 'super_admin',
                'password' => env('DEMO_ADMIN_PASSWORD', 'password'),
            ]
        );

        $superAdminRole = Role::query()->whereNull('tenant_id')->where('slug', 'super_admin')->first();
        $tenantOwnerRole = Role::query()->whereNull('tenant_id')->where('slug', 'tenant_owner')->first();

        foreach (array_filter([$superAdminRole, $tenantOwnerRole]) as $role) {
            UserRole::query()->updateOrCreate([
                'user_id' => $user->id,
                'role_id' => $role->id,
                'tenant_id' => $tenant->id,
            ]);
        }

        if ($superAdminRole) {
            $user->forceFill(['role_id' => $superAdminRole->id])->save();
        }
    }

    /**
     * @return array{mt: Uom, kg: Uom, nos: Uom, bag: Uom}
     */
    private function ensureUoms(int $tenantId): array
    {
        $mt = $this->findOrCreateUom($tenantId, 'MT', 'Metric Tons', 'Goods');
        $kg = $this->findOrCreateUom($tenantId, 'Kg', 'Kilograms', 'Goods');
        $nos = $this->findOrCreateUom($tenantId, 'NOS', 'Numbers', 'Goods');
        $bag = $this->findOrCreateUom($tenantId, 'Bag', 'Bags', 'Goods');

        return ['mt' => $mt, 'kg' => $kg, 'nos' => $nos, 'bag' => $bag];
    }

    private function findOrCreateUom(int $tenantId, string $code, string $name, string $category): Uom
    {
        $existing = Uom::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereRaw('LOWER(code) = ?', [strtolower($code)])
            ->first();

        if ($existing) {
            return $existing;
        }

        return Uom::create([
            'tenant_id' => $tenantId,
            'code' => $code,
            'name' => $name,
            'category' => $category,
        ]);
    }

    private function ensureShifts(int $tenantId): void
    {
        foreach ([
            ['code' => 'DAY', 'name' => 'Day Shift', 'start_time' => '08:00', 'end_time' => '20:00', 'break_minutes' => 30],
            ['code' => 'NIGHT', 'name' => 'Night Shift', 'start_time' => '20:00', 'end_time' => '08:00', 'break_minutes' => 30],
        ] as $shift) {
            ProductionShift::withoutGlobalScopes()->updateOrCreate(
                ['tenant_id' => $tenantId, 'code' => $shift['code']],
                $shift + ['overtime_allowed' => true, 'active' => true]
            );
        }
    }

    private function ensureBaseCostCenters(int $tenantId): void
    {
        foreach ([
            ['code' => 'ADMIN', 'name' => 'Admin & General'],
            ['code' => 'PRODUCTION', 'name' => 'Plant Operations'],
            ['code' => 'SALES', 'name' => 'Sales & Dispatch'],
        ] as $cc) {
            CostCenter::withoutGlobalScopes()->firstOrCreate(
                ['tenant_id' => $tenantId, 'code' => $cc['code']],
                [
                    'company_id' => null,
                    'branch_id' => null,
                    'name' => $cc['name'],
                    'is_active' => true,
                ]
            );
        }
    }

    /**
     * @param array{mt: Uom, kg: Uom, nos: Uom, bag: Uom} $uoms
     */
    private function seedBranchCatalog(int $tenantId, int $companyId, int $branchId, int $warehouseId, string $branchCode, array $uoms): void
    {
        $rawSpecs = [
            1 => ['name' => 'Marbles lumps', 'cost' => 1200.00, 'stock' => 50.000],
            2 => ['name' => 'Stone', 'cost' => 1500.00, 'stock' => 40.000],
            3 => ['name' => 'Dolomite Lumps', 'cost' => 1800.00, 'stock' => 30.000],
            4 => ['name' => 'Marbles rubbles', 'cost' => 2000.00, 'stock' => 25.000],
        ];

        // 1. 4 Raw Materials (Flat, no family, UOM = MT)
        foreach ($rawSpecs as $idx => $spec) {
            $rm = Product::withoutGlobalScopes()->updateOrCreate(
                ['tenant_id' => $tenantId, 'sku' => "RM-{$idx}-{$branchCode}"],
                [
                    'company_id' => $companyId,
                    'branch_id' => $branchId,
                    'name' => $spec['name'],
                    'type' => 'raw_material',
                    'supplier_method' => 'trade',
                    'item_type' => 'Goods',
                    'variation_type' => 'Single',
                    'is_family_head' => false,
                    'uom_id' => $uoms['mt']->id,
                    'cost_price' => $spec['cost'],
                    'selling_price' => $spec['cost'] * 1.15,
                    'unit_cost' => $spec['cost'],
                    'opening_stock' => $spec['stock'],
                    'opening_stock_rate' => $spec['cost'],
                    'status' => 'active',
                ]
            );

            $this->seedLightStockIfEmpty($tenantId, $rm->id, $warehouseId, $spec['stock'], $spec['cost']);
        }

        // 2. Empty Packing Bags (UOM = NOS, weight = 25/50/500/1000 kg)
        $emptyBagsBySize = [];
        foreach (self::BAG_PACK_SPECS as $sizeKg => $pack) {
            $bag = Product::withoutGlobalScopes()->updateOrCreate(
                ['tenant_id' => $tenantId, 'sku' => "PB-{$sizeKg}-{$branchCode}"],
                [
                    'company_id' => $companyId,
                    'branch_id' => $branchId,
                    'name' => $pack['bag_name'],
                    'type' => 'raw_material',
                    'supplier_method' => 'trade',
                    'item_type' => 'Goods',
                    'variation_type' => 'Single',
                    'is_family_head' => false,
                    'weight' => (float) $sizeKg,
                    'weight_unit' => 'kg',
                    'uom_id' => $uoms['nos']->id,
                    'cost_price' => $pack['bag_cost'],
                    'selling_price' => $pack['bag_cost'] * 1.2,
                    'unit_cost' => $pack['bag_cost'],
                    'opening_stock' => $pack['bag_stock'],
                    'opening_stock_rate' => $pack['bag_cost'],
                    'status' => 'active',
                ]
            );

            $emptyBagsBySize[$sizeKg] = $bag;
            $this->seedLightStockIfEmpty($tenantId, $bag->id, $warehouseId, $pack['bag_stock'], $pack['bag_cost']);
        }

        // 3. 5 Finished Goods x 4 Weight Variations (25, 50, 500, 1000 kg) = 20 Child SKUs in MT
        $fgNames = [
            1 => 'Arcka',
            2 => 'Marble powder 10 microns',
            3 => 'Marble powder 500 microns',
            4 => 'Dolomite 500',
            5 => 'Dolomite 10',
        ];
        for ($fgIdx = 1; $fgIdx <= 5; $fgIdx++) {
            $fgName = $fgNames[$fgIdx];
            $baseCostMt = 3000.0 + ($fgIdx * 250.0);
            $baseSellMt = 4800.0 + ($fgIdx * 350.0);

            $head = Product::withoutGlobalScopes()->updateOrCreate(
                ['tenant_id' => $tenantId, 'sku' => "FG-{$fgIdx}-HEAD-{$branchCode}"],
                [
                    'company_id' => $companyId,
                    'branch_id' => $branchId,
                    'name' => $fgName,
                    'type' => 'finished_good',
                    'supplier_method' => 'manufacture',
                    'item_type' => 'Goods',
                    'variation_type' => 'Variant',
                    'is_family_head' => true,
                    'attributes_config' => [
                        ['name' => 'Weight', 'values' => ['25 kg', '50 kg', '500 kg', '1000 kg']],
                    ],
                    'uom_id' => $uoms['mt']->id,
                    'cost_price' => $baseCostMt,
                    'selling_price' => $baseSellMt,
                    'unit_cost' => $baseCostMt,
                    'gst_rate' => 18,
                    'status' => 'active',
                ]
            );

            foreach (self::BAG_PACK_SPECS as $sizeKg => $pack) {
                $bagRm = $emptyBagsBySize[$sizeKg];
                $attrLabel = "Weight: {$pack['label']}";
                $child = Product::withoutGlobalScopes()->updateOrCreate(
                    ['tenant_id' => $tenantId, 'sku' => "FG-{$fgIdx}-{$sizeKg}KG-{$branchCode}"],
                    [
                        'company_id' => $companyId,
                        'branch_id' => $branchId,
                        'parent_id' => $head->id,
                        'name' => "{$fgName} ({$attrLabel})",
                        'type' => 'finished_good',
                        'supplier_method' => 'both',
                        'item_type' => 'Goods',
                        'variation_type' => 'Single',
                        'is_family_head' => false,
                        'variant_values' => ['label' => $attrLabel],
                        'bag_size_kg' => (float) $sizeKg,
                        'weight' => (float) $sizeKg,
                        'weight_unit' => 'kg',
                        'bag_product_id' => $bagRm->id,
                        'uom_id' => $uoms['mt']->id,
                        'cost_price' => $baseCostMt,
                        'selling_price' => $baseSellMt,
                        'unit_cost' => $baseCostMt,
                        'opening_stock' => $pack['fg_stock_mt'],
                        'opening_stock_rate' => $baseCostMt,
                        'gst_rate' => 18,
                        'status' => 'active',
                    ]
                );

                $this->seedLightStockIfEmpty($tenantId, $child->id, $warehouseId, $pack['fg_stock_mt'], $baseCostMt);
            }
        }
    }

    private function seedLightStockIfEmpty(int $tenantId, int $productId, int $warehouseId, float $qty, float $unitCost): void
    {
        if ($qty <= 0) {
            return;
        }

        $exists = ProductWarehouseStock::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->exists();

        if (! $exists) {
            StockService::recordInflow($tenantId, $productId, $warehouseId, $qty, $unitCost, 'Seed Opening');
        }
    }
}
