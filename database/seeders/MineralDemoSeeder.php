<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Anand Plaza Mineral demo: one command runs every mineral seeder, in order.
 * Run: php artisan db:seed --class=MineralDemoSeeder
 * New mineral seeders: add them to the list below, after the ones they depend on.
 *
 * Result: 2 new companies, 3 branches each (a warehouse per branch). Products per branch, 4 employees per branch copied from
 * the original company, 5 leads per branch with deals, quotations and sales orders, and 14 inter-company orders between the two
 * companies (perfect, product-flagged and company-error cases), opening stock, sales and purchase flows through to payments
 * (with accounting entries), and November and December HR data (attendance, leaves, KRA / KPI), production masters (routings, BOMs, WIP stock)
 * and the part 2 production data (orders at every stage, compositions, stock corrections, quality plans, machines, maintenance). The original company's own data is not touched;
 * earlier mineral demo data (products and leads that sat on the original company) is removed first.
 */
class MineralDemoSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            MineralCleanupSeeder::class,
            MineralCompaniesSeeder::class,
            MineralEmployeesSeeder::class,
            MineralInventorySeeder::class,
            MineralOpeningStockSeeder::class,
            MineralCrmSalesSeeder::class,
            MineralInterCompanySeeder::class,
            MineralSalesFlowSeeder::class,
            MineralPurchaseFlowSeeder::class,
            MineralHrmsSeeder::class,
            MineralProductionSeeder::class,
            MineralProductionOrderSeeder::class,
        ]);
    }
}
