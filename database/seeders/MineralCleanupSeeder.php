<?php

namespace Database\Seeders;

use App\Models\Tenant;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Anand Plaza Mineral demo, runs first: removes what earlier runs of the mineral seeders made, so every run starts clean
 * and the original company is left with its own data only.
 *  - the part 2 production data (orders, compositions, stock corrections, demo quality plans, maintenance), before anything else
 *  - leads, deals, quotations, sales orders, customers and CRM accounts of the demo (found by the mineral-demo.test e-mail domain)
 *  - products whose SKU starts with MIN-, with every row that still points at them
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
        // Production goes before all of them: its orders issued and received the stock the later purges delete.
        MineralProductionOrderSeeder::purge($tenantId);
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

            // Products last: the lines above no longer point at them. Whatever else still does (production rows with a restrict
            // key, say) goes first, row by row, so one blocking key cannot fail the whole delete.
            $productIds = DB::table('products')->where('tenant_id', $tenantId)->where('sku', 'like', 'MIN-%')->pluck('id')->all();
            self::removeWithDependents('products', $productIds);
        });

        $this->command?->info('Earlier mineral demo data removed.');
    }

    /** @var array<string, list<array{0: string, 1: string}>>|null parent table => [[child table, child column]] */
    private static ?array $links = null;

    /** @var array<string, bool> */
    private static array $hasId = [];

    /**
     * Deletes the rows $ids of $table and, before them, every row that points at them through a foreign key (cascade or
     * restrict; the database clears "set null" links itself). Raw deletes, children before parents. Called inside the caller's
     * transaction. MySQL only (reads the key list from information_schema).
     *
     * @param  list<int>  $ids
     */
    public static function removeWithDependents(string $table, array $ids): void
    {
        foreach (self::dependents($table, $ids) as [$name, $column, $rowIds]) {
            foreach (array_chunk($rowIds, 500) as $chunk) {
                DB::table($name)->whereIn($column, $chunk)->delete();
            }
        }
    }

    /**
     * What removeWithDependents() would delete, in delete order, as [table, column, ids]. Read only, so it can be looked at first.
     * A key from a table to itself, or back to a table already on the path, is left to the database.
     *
     * @param  list<int>  $ids
     * @param  list<string>  $path
     * @return list<array{0: string, 1: string, 2: list<int>}>
     */
    public static function dependents(string $table, array $ids, array $path = []): array
    {
        if (! $ids) {
            return [];
        }
        self::$links ??= self::loadLinks();

        $plan = [];
        foreach (self::$links[$table] ?? [] as [$child, $column]) {
            if ($child === $table || in_array($child, $path, true)) {
                continue;
            }
            self::$hasId[$child] ??= Schema::hasColumn($child, 'id');
            foreach (array_chunk($ids, 500) as $chunk) {
                if (self::$hasId[$child]) {
                    $childIds = DB::table($child)->whereIn($column, $chunk)->pluck('id')->all();
                    array_push($plan, ...self::dependents($child, $childIds, [...$path, $table]));
                } elseif (DB::table($child)->whereIn($column, $chunk)->exists()) {
                    $plan[] = [$child, $column, $chunk]; // a link table without an id column: delete by the key itself
                }
            }
        }
        $plan[] = [$table, 'id', $ids];

        return $plan;
    }

    /** @return array<string, list<array{0: string, 1: string}>> */
    private static function loadLinks(): array
    {
        $links = [];
        $rows = DB::select(
            "select k.REFERENCED_TABLE_NAME as parent_table, k.TABLE_NAME as child_table, k.COLUMN_NAME as child_column
             from information_schema.KEY_COLUMN_USAGE k
             join information_schema.REFERENTIAL_CONSTRAINTS r
               on r.CONSTRAINT_SCHEMA = k.TABLE_SCHEMA and r.TABLE_NAME = k.TABLE_NAME and r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
             where k.TABLE_SCHEMA = database() and k.REFERENCED_COLUMN_NAME = 'id' and r.DELETE_RULE <> 'SET NULL'"
        );
        foreach ($rows as $r) {
            $links[$r->parent_table][] = [$r->child_table, $r->child_column];
        }

        return $links;
    }
}
