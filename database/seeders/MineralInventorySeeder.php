<?php

namespace Database\Seeders;

use App\Core\Tenant\TenantContext;
use App\Domains\Inventory\Models\Product;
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

        $count = 0;
        foreach (MineralOrg::load($tenant->id) as $org) {
            foreach ($org['branches'] as $branch) {
                foreach ($this->catalog($org['prefix'], $branch['slot']) as [$group, $n]) {
                    [$type, $hsn] = self::GROUPS[$group];
                    [$cost, $sell] = MineralCatalog::prices($group, $n);

                    Product::updateOrCreate(
                        ['tenant_id' => $tenant->id, 'sku' => sprintf('MIN-%s-%02d-%s', $group, $n, $branch['code'])],
                        [
                            'company_id' => $org['company_id'],
                            'branch_id' => $branch['id'],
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
            }
        }

        $this->command?->info("$count mineral products seeded (bags, no opening stock).");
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
