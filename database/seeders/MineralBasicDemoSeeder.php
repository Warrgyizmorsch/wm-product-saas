<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Single one-command demo seeder for the Mineral Basic Setup branch.
 *
 * Seeds everything in one run:
 * 1. DatabaseSeeder (Tenant, Super Admin, RBAC, COA, Payment Terms,
 *    RCM & ColorX Companies/Branches/Plants/Warehouses/Products/Opening Stock,
 *    and TenantProvisioner defaults)
 * 2. MineralTransactionDemoSeeder (November 2026 end-to-end cycle for RCM,
 *    ColorX Branch 1, and ColorX Branch 2: Opening Bank/Cash, Transporters,
 *    Customers, Vendors, Purchase Invoices & Payments, Production Logs with
 *    Batches, QC Parameters & Excel QC Sheets, Sales Orders, Dispatch Orders,
 *    Auto-Posted Sales Invoices & Receipts, Inter-Company Invoices, and
 *    Expense Journals)
 */
class MineralBasicDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->error('MineralBasicDemoSeeder refuses to run in production.');

            return;
        }

        $this->call([
            DatabaseSeeder::class,
            MineralTransactionDemoSeeder::class,
        ]);
    }
}
