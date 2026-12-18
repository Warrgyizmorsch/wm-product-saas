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
 * 2. MineralTransactionDemoSeeder (Branch-wise Customers, Vendors, Purchase Invoices,
 *    Sales Orders, Dispatch Orders, Sales Invoices, Inter-Company Synced &
 *    Pending-DO Invoices, and Accounting Expense Journals)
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
