<?php

namespace Database\Seeders;

use App\Core\Tenant\TenantContext;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\ProductFamily;
use App\Domains\Inventory\Models\Uom;
use App\Models\Tenant;
use Database\Seeders\Support\MineralCatalog;
use Database\Seeders\Support\MineralOrg;
use Illuminate\Database\Seeder;

/**
 * Anand Plaza Mineral demo: products per company and branch. A product belongs to one company AND one branch, so each
 * branch gets its own rows (same names, SKU ends with the branch code). Same data in both companies.
 *
 * Every product is a bag (unit Bag, weight = kg per bag). A variant comes in four sizes (25, 50, 500, 1000 kg bag), see
 * MineralCatalog: product numbers 1-4 are variant 1, 5-8 variant 2, 9-12 variant 3, 13-16 variant 4, 17-20 variant 5.
 *
 *   Branch A (head office)  numbers 1-8   : 2 variants of Raw Material, Finished Goods, Final Finished Goods = 24
 *   Branch B                numbers 9-16  : 2 other variants of each                                          = 24
 *   Branch C                numbers 1-16  : Raw Material and Final Finished Goods only (no Finished Goods)  = 32
 *   Anand Plaza Infra, branch A, extra: variant 5 (numbers 17-20) of all three groups                        = 12
 *
 *   Mineral Raw Material N (x kg bag)        raw_material
 *   Mineral Finished Goods N (x kg bag)      semi_finished
 *   Mineral Final Finished Goods N (x kg bag) finished_good
 * Also per branch (for packing): one unpacked kg product per Finished Goods / Final Finished Goods variant (SKU MIN-UFG-n / MIN-UFFG-n,
 * unit Kg, supplier method manufacture) and 5 empty packing bags (SKU MIN-PB-*, 1 universal + 25 / 50 / 500 / 1000 kg, trade).
 * Every product carries a family key (RM-1, FG-1, FFG-1, PB) shared by the pack sizes of one material.
 * No opening stock. Safe to run again (matched on SKU). Run through MineralDemoSeeder.
 */
class MineralInventorySeeder extends Seeder
{
    private const GROUPS = [
        'RM' => ['raw_material', '2517'],
        'FG' => ['semi_finished', '2520'],
        'FFG' => ['finished_good', '6810'],
    ];

    public function run(): void
    {
        $tenant = Tenant::where('slug', config('tenancy.local_fallback_slug', 'demo'))->first() ?? Tenant::first();
        if (! $tenant) {
            $this->command?->error('No tenant found.');

            return;
        }
        app(TenantContext::class)->set($tenant);

        $bag = $this->uom($tenant->id, 'BAG', 'Bags');
        $kg = $this->uom($tenant->id, 'KG', 'Kilogram');

        $families = [ProductFamily::BAG_CODE => 'Packing bags']; // code => name, filled while the products are made
        $count = 0;
        foreach (MineralOrg::load($tenant->id) as $org) {
            foreach ($org['branches'] as $branch) {
                $rows = $this->catalog($org['prefix'], $branch['slot']);
                foreach ($rows as [$group, $n]) {
                    [$type, $hsn] = self::GROUPS[$group];
                    $families[MineralCatalog::family($group, MineralCatalog::variant($n))] = MineralCatalog::familyName($group, MineralCatalog::variant($n));
                    [$cost, $sell] = MineralCatalog::prices($group, $n);

                    Product::updateOrCreate(
                        ['tenant_id' => $tenant->id, 'sku' => sprintf('MIN-%s-%02d-%s', $group, $n, $branch['code'])],
                        [
                            'company_id' => $org['company_id'],
                            'branch_id' => $branch['id'],
                            'family' => MineralCatalog::family($group, MineralCatalog::variant($n)),
                            'name' => MineralCatalog::name($group, $n),
                            'type' => $type,
                            'supplier_method' => $type === 'raw_material' ? 'trade' : 'both', // raw material is bought; the rest can be bought or made
                            'item_type' => 'Goods',
                            'variation_type' => 'Single',
                            'uom_id' => $bag->id,
                            'weight' => MineralCatalog::pack($n),
                            'weight_unit' => 'kg',
                            'status' => 'active',
                            'cost_price' => $cost,
                            'selling_price' => $sell,
                            'opening_stock' => 0,
                            'opening_stock_rate' => $cost,
                            'hsn_sac' => $hsn,
                            'gst_rate' => 18,
                        ]
                    );
                    $count++;
                }

                // Unpacked product (loose, in kg): one per variant, only for the made groups (Finished Goods, Final Finished Goods).
                $done = [];
                foreach ($rows as [$group, $n]) {
                    $variant = MineralCatalog::variant($n);
                    if ($group === 'RM' || isset($done[$group.$variant])) {
                        continue;
                    }
                    $done[$group.$variant] = true;
                    [$type, $hsn] = self::GROUPS[$group];
                    [$costKg, $sellKg] = MineralCatalog::perKg($group, $variant);

                    Product::updateOrCreate(
                        ['tenant_id' => $tenant->id, 'sku' => sprintf('MIN-U%s-%02d-%s', $group, $variant, $branch['code'])],
                        [
                            'company_id' => $org['company_id'],
                            'branch_id' => $branch['id'],
                            'family' => MineralCatalog::family($group, $variant),
                            'name' => MineralCatalog::unpackedName($group, $variant),
                            'type' => $type,
                            'supplier_method' => 'manufacture', // made only; packed into bags afterwards
                            'item_type' => 'Goods',
                            'variation_type' => 'Single',
                            'uom_id' => $kg->id,
                            'status' => 'active',
                            'cost_price' => $costKg,
                            'selling_price' => $sellKg,
                            'opening_stock' => 0,
                            'opening_stock_rate' => $costKg,
                            'hsn_sac' => $hsn,
                            'gst_rate' => 18,
                        ]
                    );
                    $count++;
                }

                // Empty packing bags: 1 universal (any size) + 4 sized. Bought, so supplier method trade.
                foreach (MineralCatalog::packingBags() as $key => [$name, $holds, $bagCost]) {
                    Product::updateOrCreate(
                        ['tenant_id' => $tenant->id, 'sku' => sprintf('MIN-PB-%s-%s', $key, $branch['code'])],
                        [
                            'company_id' => $org['company_id'],
                            'branch_id' => $branch['id'],
                            'family' => 'PB',
                            'name' => $name,
                            'type' => 'raw_material',
                            'supplier_method' => 'trade',
                            'item_type' => 'Goods',
                            'variation_type' => 'Single',
                            'uom_id' => $bag->id,
                            'weight' => $holds, // kg the bag holds; none for the universal bag
                            'weight_unit' => $holds ? 'kg' : null,
                            'status' => 'active',
                            'cost_price' => $bagCost,
                            'selling_price' => round($bagCost * 1.25, 2),
                            'opening_stock' => 0,
                            'opening_stock_rate' => $bagCost,
                            'hsn_sac' => '3923',
                            'gst_rate' => 18,
                        ]
                    );
                    $count++;
                }
            }
        }

        // The family list (Inventory > Product Families). firstOrCreate: a name the user changed later is kept.
        foreach ($families as $code => $name) {
            ProductFamily::firstOrCreate(['tenant_id' => $tenant->id, 'code' => $code], ['name' => $name]);
        }

        $this->command?->info("$count mineral products seeded (bags, unpacked kg products, packing bags; no opening stock).");
    }

    /** @return list<array{0:string,1:int}> [group, number] a branch carries */
    private function catalog(string $prefix, string $slot): array
    {
        $range = match ($slot) {
            'A' => range(1, 8),
            'B' => range(9, 16),
            default => range(1, 16),
        };
        $groups = $slot === 'C' ? ['RM', 'FFG'] : ['RM', 'FG', 'FFG'];

        $rows = [];
        foreach ($groups as $g) {
            foreach ($range as $n) {
                $rows[] = [$g, $n];
            }
        }
        if ($prefix === 'API' && $slot === 'A') {
            foreach (['RM', 'FG', 'FFG'] as $g) {
                foreach (range(17, 20) as $n) {
                    $rows[] = [$g, $n];
                }
            }
        }

        return $rows;
    }

    private function uom(int $tenantId, string $code, string $name): Uom
    {
        return Uom::withoutGlobalScopes()->where('tenant_id', $tenantId)->whereRaw('LOWER(code) = ?', [strtolower($code)])->first()
            ?? Uom::create(['tenant_id' => $tenantId, 'code' => $code, 'name' => $name, 'category' => 'Goods']);
    }
}
