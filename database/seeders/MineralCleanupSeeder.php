<?php

namespace Database\Seeders;

use App\Models\Tenant;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Anand Plaza Mineral demo, runs first: removes what earlier runs of the mineral seeders made, so every run starts clean
 * and the original company is left with its own data only.
 *  - leads, deals, quotations, sales orders, customers and CRM accounts of the demo (found by the mineral-demo.test e-mail domain)
 *  - products whose SKU starts with MIN-
 * Employees, departments, pay groups etc. are not removed: they are matched and updated in place by their seeder.
 */
class MineralCleanupSeeder extends Seeder
{
    public function run(): void
    {
        $tenant = Tenant::where('slug', config('tenancy.local_fallback_slug', 'demo'))->first() ?? Tenant::first();
        if (! $tenant) {
            return;
        }
        $tenantId = $tenant->id;

        // The flow seeders go first, newest document type first (payments before invoices before stock), because they hang
        // off the orders, vendors, customers and products removed below. Each purge is limited to the two mineral companies.
        MineralSalesFlowSeeder::purge($tenantId);
        MineralPurchaseFlowSeeder::purge($tenantId);
        MineralOpeningStockSeeder::purge($tenantId);

        DB::transaction(function () use ($tenantId) {
            $like = '%mineral-demo.test';
            $leadIds = DB::table('leads')->where('tenant_id', $tenantId)->where('company_email', 'like', $like)->pluck('id');
            $customerIds = DB::table('customers')->where('tenant_id', $tenantId)->where('email', 'like', $like)->pluck('id');
            $quoteIds = DB::table('quotations')->where('tenant_id', $tenantId)->whereIn('lead_id', $leadIds)->pluck('id');
            $dealIds = DB::table('leads')->whereIn('id', $leadIds)->whereNotNull('crm_deal_id')->pluck('crm_deal_id')
                ->merge(DB::table('quotations')->whereIn('id', $quoteIds)->whereNotNull('crm_deal_id')->pluck('crm_deal_id'))->unique();
            $orderIds = DB::table('sales_orders')->where('tenant_id', $tenantId)->whereIn('customer_id', $customerIds)->pluck('id');

            // Inter-company demo: vendors by the same e-mail rule (the vendors the app creates for a sister company carry that
            // company's e-mail, so they match too), and the purchase orders raised against them.
            $vendorIds = DB::table('vendors')->where('tenant_id', $tenantId)->where('email', 'like', $like)->pluck('id');
            $poIds = DB::table('purchase_orders')->where('tenant_id', $tenantId)->whereIn('vendor_id', $vendorIds)->pluck('id');
            DB::table('purchase_order_items')->whereIn('purchase_order_id', $poIds)->delete();
            DB::table('purchase_orders')->whereIn('id', $poIds)->delete();
            DB::table('vendors')->whereIn('id', $vendorIds)->delete();

            DB::table('sales_order_items')->whereIn('sales_order_id', $orderIds)->delete();
            DB::table('sales_orders')->whereIn('id', $orderIds)->delete();
            DB::table('quotation_items')->whereIn('quotation_id', $quoteIds)->delete();
            DB::table('quotations')->whereIn('id', $quoteIds)->delete();
            DB::table('lead_histories')->whereIn('lead_id', $leadIds)->delete();
            DB::table('lead_followups')->whereIn('lead_id', $leadIds)->delete();
            DB::table('leads')->whereIn('id', $leadIds)->delete();
            DB::table('crm_deals')->whereIn('id', $dealIds)->delete();
            DB::table('crm_accounts')->whereIn('customer_id', $customerIds)->delete();
            DB::table('customers')->whereIn('id', $customerIds)->delete();

            // Products last: the lines above no longer point at them.
            DB::table('products')->where('tenant_id', $tenantId)->where('sku', 'like', 'MIN-%')->delete();
        });

        $this->command?->info('Earlier mineral demo data removed.');
    }
}
