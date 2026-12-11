<?php

namespace Database\Seeders;

use App\Core\Tenant\TenantContext;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\Uom;
use App\Models\Tenant;
use Database\Seeders\Support\MineralOrg;
use Illuminate\Database\Seeder;

/**
 * Anand Plaza Mineral demo: products per company and branch. A product belongs to one company AND one branch, so each
 * branch gets its own rows (same names, SKU ends with the branch code). Same data in both companies.
 *
 *   Branch A (head office)  numbers 1-5   : Raw Material, Finished Goods, Final Finished Goods  = 15
 *   Branch B                numbers 6-10  : Raw Material, Finished Goods, Final Finished Goods  = 15
 *   Branch C                numbers 1-10  : Raw Material and Final Finished Goods only (no Finished Goods) = 20
 *   Anand Plaza Infra, branch A, extra: Raw Material 11-12, Finished Goods 11-12, Final Finished Goods 11
 *
 *   Mineral Raw Material N        raw_material   Kg
 *   Mineral Finished Goods N      semi_finished  Kg or NOS
 *   Mineral Final Finished Goods  finished_good  NOS
 * No opening stock. Safe to run again (matched on SKU). Run through MineralDemoSeeder.
 */
class MineralInventorySeeder extends Seeder
{
    /** number => cost (selling = cost + 25%) */
    private const RM = [1 => 18, 2 => 24, 3 => 31, 4 => 42, 5 => 55, 6 => 20, 7 => 27, 8 => 34, 9 => 46, 10 => 60, 11 => 22, 12 => 36];

    /** number => [cost, selling, unit] */
    private const FG = [
        1 => [60, 85, 'Kg'], 2 => [75, 105, 'Kg'], 3 => [95, 130, 'Kg'], 4 => [420, 560, 'NOS'], 5 => [650, 860, 'NOS'],
        6 => [65, 90, 'Kg'], 7 => [80, 110, 'Kg'], 8 => [100, 140, 'Kg'], 9 => [450, 600, 'NOS'], 10 => [700, 920, 'NOS'],
        11 => [68, 95, 'Kg'], 12 => [480, 640, 'NOS'],
    ];

    /** number => [cost, selling] */
    private const FFG = [
        1 => [1200, 1650], 2 => [1850, 2450], 3 => [2600, 3400], 4 => [3500, 4600], 5 => [5200, 6800],
        6 => [1300, 1750], 7 => [1950, 2600], 8 => [2700, 3550], 9 => [3650, 4800], 10 => [5400, 7100],
        11 => [6000, 7900],
    ];

    public function run(): void
    {
        $tenant = Tenant::where('slug', config('tenancy.local_fallback_slug', 'demo'))->first() ?? Tenant::first();
        if (! $tenant) {
            $this->command?->error('No tenant found.');

            return;
        }
        app(TenantContext::class)->set($tenant);

        $kg = $this->uom($tenant->id, 'Kg', 'Kilograms');
        $nos = $this->uom($tenant->id, 'NOS', 'Numbers');

        $count = 0;
        foreach (MineralOrg::load($tenant->id) as $org) {
            foreach ($org['branches'] as $branch) {
                foreach ($this->catalog($org['prefix'], $branch['slot']) as [$group, $n]) {
                    [$name, $type, $uom, $cost, $sell, $hsn] = $this->spec($group, $n, $kg, $nos);

                    Product::updateOrCreate(
                        ['tenant_id' => $tenant->id, 'sku' => sprintf('MIN-%s-%02d-%s', $group, $n, $branch['code'])],
                        [
                            'company_id' => $org['company_id'],
                            'branch_id' => $branch['id'],
                            'name' => $name,
                            'type' => $type,
                            'supplier_method' => $type === 'raw_material' ? 'trade' : 'manufacture',
                            'item_type' => 'Goods',
                            'variation_type' => 'Single',
                            'uom_id' => $uom->id,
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

        $this->command?->info("$count mineral products seeded (no opening stock).");
    }

    /** @return list<array{0:string,1:int}> [group, number] a branch carries */
    private function catalog(string $prefix, string $slot): array
    {
        $range = match ($slot) {
            'A' => range(1, 5),
            'B' => range(6, 10),
            default => range(1, 10),
        };
        $groups = $slot === 'C' ? ['RM', 'FFG'] : ['RM', 'FG', 'FFG'];

        $rows = [];
        foreach ($groups as $g) {
            foreach ($range as $n) {
                $rows[] = [$g, $n];
            }
        }
        if ($prefix === 'API' && $slot === 'A') {
            array_push($rows, ['RM', 11], ['RM', 12], ['FG', 11], ['FG', 12], ['FFG', 11]);
        }

        return $rows;
    }

    private function spec(string $group, int $n, Uom $kg, Uom $nos): array
    {
        return match ($group) {
            'RM' => ["Mineral Raw Material $n", 'raw_material', $kg, self::RM[$n], self::RM[$n] * 1.25, '2517'],
            'FG' => ["Mineral Finished Goods $n", 'semi_finished', self::FG[$n][2] === 'Kg' ? $kg : $nos, self::FG[$n][0], self::FG[$n][1], '2520'],
            default => ["Mineral Final Finished Goods $n", 'finished_good', $nos, self::FFG[$n][0], self::FFG[$n][1], '6810'],
        };
    }

    private function uom(int $tenantId, string $code, string $name): Uom
    {
        return Uom::withoutGlobalScopes()->where('tenant_id', $tenantId)->whereRaw('LOWER(code) = ?', [strtolower($code)])->first()
            ?? Uom::create(['tenant_id' => $tenantId, 'code' => $code, 'name' => $name, 'category' => 'Goods']);
    }
}
