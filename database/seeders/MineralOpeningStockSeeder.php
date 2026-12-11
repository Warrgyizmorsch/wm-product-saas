<?php

namespace Database\Seeders;

use App\Core\Branch\BranchContext;
use App\Core\Company\CompanyContext;
use App\Core\Tenant\TenantContext;
use App\Domains\Accounting\Models\Journal;
use App\Domains\HRMS\Models\Branch;
use App\Domains\HRMS\Models\Company;
use App\Domains\Inventory\Models\StockTransfer;
use App\Domains\Inventory\Models\StockTransferItem;
use App\Domains\Inventory\Services\StockService;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\Support\MineralCatalog;
use Database\Seeders\Support\MineralOrg;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Anand Plaza Mineral demo: opening stock for the mineral products, booked through the app's own
 * StockService::recordInflow (stock transaction + warehouse stock + the opening-stock journal Dr inventory / Cr equity 3020),
 * plus one stock transfer per company. Needs MineralCompaniesSeeder and MineralInventorySeeder first. Run through MineralDemoSeeder.
 *
 * Quantities (each product goes into its own branch's warehouse at its own cost price). The sales demo orders are sized so
 * that branches A and B can always be served and branch C cannot always:
 *   Branch A and B (both companies): every product, written in Kg and booked as bags: Raw Material 40000 Kg, Finished Goods 15000 Kg, Final Finished Goods 700 pieces of 25 Kg
 *   Branch C (both companies): only products 1-5, Raw Material 12000 Kg and Final Finished Goods 120 pieces of 25 Kg; products 6-16 get none
 *   Extra Infra head office products 17-20 (variant 5): no stock
 *
 * Transfer: per company, 3000 Kg of raw material (in bags) from the head office warehouse (branch A) to the branch C warehouse, made the
 * way the Stock Transfer screen does it (reserve, dispatch, receive), status Completed, dated early December.
 *
 * Safe to run twice (a product that already has an Opening Stock entry in its warehouse is skipped). purge() undoes everything:
 * MineralCleanupSeeder calls it before the data is rebuilt.
 */
class MineralOpeningStockSeeder extends Seeder
{
    private const TRANSFER_DATE = '2026-12-03';

    private const TRANSFER_PREFIX = 'TRF-MINERAL-';

    private int $tenantId;

    public function run(): void
    {
        $tenant = Tenant::where('slug', config('tenancy.local_fallback_slug', 'demo'))->first() ?? Tenant::first();
        if (! $tenant) {
            $this->command?->error('No tenant found.');

            return;
        }
        app(TenantContext::class)->set($tenant);
        $this->tenantId = $tenant->id;

        $companyCtx = app(CompanyContext::class);
        $branchCtx = app(BranchContext::class);
        $prevCompany = $companyCtx->company();
        $prevBranch = $branchCtx->branch();

        $rows = [];
        $made = 0;
        try {
            foreach (MineralOrg::load($tenant->id) as $org) {
                $company = Company::withoutGlobalScopes()->findOrFail($org['company_id']);
                $companyCtx->set($company);

                foreach ($org['branches'] as $b) {
                    // The journal and the stock rows take company and branch from these two contexts.
                    $branchCtx->set(Branch::withoutGlobalScopes()->findOrFail($b['id']));
                    [$done, $skipped, $noStock] = $this->stockBranch($org, $b);
                    $made += $done;
                    $rows[] = [$b['code'], $done, $skipped, $noStock];
                }

                $this->transfer($org, $companyCtx, $branchCtx);
            }
        } finally {
            $companyCtx->set($prevCompany);
            $branchCtx->set($prevBranch);
        }

        $this->command?->info($made.' opening stock entries booked.');
        $this->command?->table(['Branch', 'Stocked now', 'Already had stock', 'No stock (by rule)'], $rows);

        $productIds = self::productIdsFor($tenant->id);
        $journals = DB::table('journals')->where('tenant_id', $tenant->id)->where('reference_type', 'ProductOpeningStock')->whereIn('reference_id', $productIds)->count();
        $entries = DB::table('stock_transactions')->where('tenant_id', $tenant->id)->where('reference_type', 'Opening Stock')->whereIn('product_id', $productIds)->count();
        if ($journals < $entries) {
            $this->command?->warn("Only {$journals} opening-stock journals for {$entries} entries: StockService logs and skips a journal it cannot post (check storage/logs).");
        }
    }

    /**
     * Books the opening stock of one branch (its company and branch contexts are already set).
     *
     * @return array{0:int,1:int,2:int} stocked now, skipped (already stocked), left without stock
     */
    private function stockBranch(array $org, array $b): array
    {
        $products = DB::table('products')
            ->leftJoin('uoms', 'uoms.id', '=', 'products.uom_id')
            ->where('products.tenant_id', $this->tenantId)->where('products.company_id', $org['company_id'])->where('products.branch_id', $b['id'])
            ->where('products.sku', 'like', 'MIN-%')->whereNull('products.deleted_at')
            ->orderBy('products.sku')
            ->get(['products.id', 'products.sku', 'products.cost_price', 'uoms.code as uom']);
        if ($products->isEmpty()) {
            throw new RuntimeException("No mineral products in {$b['code']}. Run MineralInventorySeeder first.");
        }

        $done = $skipped = $noStock = 0;
        foreach ($products as $p) {
            if (! preg_match('/^MIN-([A-Z]+)-0*(\d+)-/', $p->sku, $m)) {
                continue;
            }
            $qty = $this->quantity($b['slot'], $m[1], (int) $m[2]);
            if ($qty === null) {
                $noStock++;

                continue;
            }

            $already = DB::table('stock_transactions')->where('tenant_id', $this->tenantId)->where('product_id', $p->id)
                ->where('warehouse_id', $b['warehouse_id'])->where('reference_type', 'Opening Stock')->exists();
            if ($already) {
                $skipped++;

                continue;
            }

            StockService::recordInflow($this->tenantId, (int) $p->id, (int) $b['warehouse_id'], $qty, (float) $p->cost_price, 'Opening Stock');
            // The product card shows its opening stock too; written straight to the table so no model hook fires a second time.
            DB::table('products')->where('id', $p->id)->update(['opening_stock' => $qty, 'opening_stock_rate' => $p->cost_price]);
            $done++;
        }

        return [$done, $skipped, $noStock];
    }

    /** Opening quantity (bags) of a product, or null when it gets none. Written in Kg (pieces for final finished goods), then turned into bags. */
    private function quantity(string $slot, string $group, int $number): ?float
    {
        if ($number > 16) {
            return null; // the extra Infra head office products (variant 5)
        }
        if ($slot === 'C') {
            if ($number > 5) {
                return null;
            }

            return match ($group) {
                'RM' => MineralCatalog::bags($group, $number, 12000),
                'FFG' => MineralCatalog::bags($group, $number, 120),
                default => null,
            };
        }

        return match ($group) {
            'RM' => MineralCatalog::bags($group, $number, 40000),
            'FG' => MineralCatalog::bags($group, $number, 15000),
            'FFG' => MineralCatalog::bags($group, $number, 700),
            default => null,
        };
    }

    /**
     * One transfer of raw material from the company's branch A warehouse to its branch C warehouse, done the way
     * StockTransferController does it: store (Draft + reservation), dispatch (outflow, In-Transit), receive (inflow, Completed).
     */
    private function transfer(array $org, CompanyContext $companyCtx, BranchContext $branchCtx): void
    {
        $from = collect($org['branches'])->firstWhere('slot', 'A');
        $to = collect($org['branches'])->firstWhere('slot', 'C');
        $number = self::TRANSFER_PREFIX.$org['prefix'].'-001';
        $n = $org['prefix'] === 'APM' ? 1 : 2;
        $qty = MineralCatalog::bags('RM', $n, 3000); // 3000 Kg of raw material, in bags

        if (StockTransfer::withoutGlobalScopes()->where('tenant_id', $this->tenantId)->where('transfer_number', $number)->exists()) {
            return;
        }

        $sku = sprintf('MIN-RM-%02d-%s', $n, $from['code']);
        $product = DB::table('products')->where('tenant_id', $this->tenantId)->where('sku', $sku)->whereNull('deleted_at')->first();
        $onHand = $product ? (float) DB::table('product_warehouse_stocks')->where('product_id', $product->id)->where('warehouse_id', $from['warehouse_id'])->value('quantity') : 0.0;
        if (! $product || $onHand < $qty) {
            $this->command?->warn("Transfer {$number} skipped: {$sku} has no stock of {$qty} bags in {$from['code']}.");

            return;
        }
        $userId = User::whereIn('email', ['sales.manager@warrg.com', 'sales.exec@warrg.com'])->value('id') ?: User::value('id');

        // Store: the transfer is made in the source branch.
        $branchCtx->set(Branch::withoutGlobalScopes()->findOrFail($from['id']));
        $transfer = StockTransfer::create([
            'tenant_id' => $this->tenantId, 'company_id' => $org['company_id'], 'branch_id' => $from['id'],
            'transfer_number' => $number, 'from_warehouse_id' => $from['warehouse_id'], 'to_warehouse_id' => $to['warehouse_id'],
            'transfer_date' => self::TRANSFER_DATE, 'status' => 'Draft', 'created_by' => $userId,
            'notes' => 'Raw material moved from head office to the plant warehouse.',
        ]);
        $item = StockTransferItem::create([
            'stock_transfer_id' => $transfer->id, 'product_id' => $product->id, 'quantity' => $qty, 'received_quantity' => 0,
        ]);
        StockService::reserveStock($this->tenantId, (int) $product->id, (int) $from['warehouse_id'], $qty, 'StockTransfer', $transfer->id, $item->id);

        // Dispatch: stock leaves the source warehouse.
        $out = StockService::recordOutflow($this->tenantId, (int) $product->id, (int) $from['warehouse_id'], $qty, 'StockTransfer', $transfer->id, []);
        $transfer->update(['status' => 'In-Transit', 'approved_by' => $userId]);

        // Receive: stock arrives in the destination branch's warehouse at the dispatch cost.
        $branchCtx->set(Branch::withoutGlobalScopes()->findOrFail($to['id']));
        StockService::recordInflow($this->tenantId, (int) $product->id, (int) $to['warehouse_id'], $qty, (float) $out->unit_cost, 'StockTransfer', $transfer->id);
        $item->update(['received_quantity' => $qty]);
        $transfer->update(['status' => 'Completed', 'received_by' => $userId]);

        $this->command?->info("Transfer {$number}: {$qty} bags of {$sku} {$from['code']} -> {$to['code']} (Completed).");
    }

    /** @return list<int> ids of the mineral products of the two demo companies */
    private static function productIdsFor(int $tenantId): array
    {
        $names = array_map(fn ($d) => $d['company']['company_name'], MineralOrg::COMPANIES);
        $companyIds = DB::table('companies')->where('tenant_id', $tenantId)->whereIn('company_name', $names)->pluck('id');
        if ($companyIds->isEmpty()) {
            return [];
        }

        return DB::table('products')->where('tenant_id', $tenantId)->whereIn('company_id', $companyIds)->where('sku', 'like', 'MIN-%')->pluck('id')->all();
    }

    /**
     * Removes everything stock-related that exists for the mineral products (SKU MIN-%) of the two demo companies: opening stock
     * and every later movement, reservations, batches / serials, warehouse stock, the transfers made by this seeder (or touching
     * these products) and the opening-stock journals. Other companies' data is never touched. Called by MineralCleanupSeeder.
     */
    public static function purge(int $tenantId): void
    {
        $productIds = self::productIdsFor($tenantId);
        if (! $productIds) {
            return;
        }

        DB::transaction(function () use ($tenantId, $productIds) {
            // Journals the opening-stock posting wrote (reference = the product), with lines and audit trail.
            $journalIds = DB::table('journals')->where('tenant_id', $tenantId)->where('reference_type', 'ProductOpeningStock')
                ->whereIn('reference_id', $productIds)->pluck('id')->all();
            foreach (array_chunk($journalIds, 500) as $ids) {
                DB::table('journals')->whereIn('reversed_journal_id', $ids)->update(['reversed_journal_id' => null]);
                $entryIds = DB::table('journal_entries')->whereIn('journal_id', $ids)->pluck('id')->all();
                if ($entryIds && Schema::hasTable('bill_allocations')) {
                    DB::table('bill_allocations')->whereIn('journal_entry_id', $entryIds)->delete();
                }
                DB::table('journal_entries')->whereIn('journal_id', $ids)->delete();
                if (Schema::hasTable('voucher_details')) {
                    DB::table('voucher_details')->whereIn('journal_id', $ids)->delete();
                }
                if (Schema::hasTable('accounting_audit_logs')) {
                    DB::table('accounting_audit_logs')->where('subject_type', (new Journal)->getMorphClass())->whereIn('subject_id', $ids)->delete();
                }
                DB::table('journals')->whereIn('id', $ids)->delete();
            }

            // Posting-failure rows left by stock movements of these products.
            foreach (array_chunk(DB::table('stock_transactions')->whereIn('product_id', $productIds)->pluck('id')->all(), 1000) as $ids) {
                DB::table('accounting_posting_failures')->where('tenant_id', $tenantId)->where('model_class', 'like', '%StockTransaction')->whereIn('model_id', $ids)->delete();
            }

            DB::table('serial_numbers')->whereIn('product_id', $productIds)->delete();

            // Transfers: ours (by number) and any that move these products. Items first.
            $transferIds = DB::table('stock_transfer_items')->whereIn('product_id', $productIds)->pluck('stock_transfer_id')
                ->merge(DB::table('stock_transfers')->where('tenant_id', $tenantId)->where('transfer_number', 'like', self::TRANSFER_PREFIX.'%')->pluck('id'))
                ->unique()->values()->all();
            foreach (array_chunk($transferIds, 500) as $ids) {
                DB::table('stock_transfer_items')->whereIn('stock_transfer_id', $ids)->delete();
                DB::table('stock_transfers')->whereIn('id', $ids)->delete();
            }

            DB::table('stock_reservations')->whereIn('product_id', $productIds)->delete();
            DB::table('stock_transactions')->whereIn('product_id', $productIds)->delete();
            DB::table('batches')->whereIn('product_id', $productIds)->delete();
            DB::table('product_warehouse_stocks')->whereIn('product_id', $productIds)->delete();

            // Back to what MineralInventorySeeder left: no opening stock, rate = cost.
            DB::table('products')->whereIn('id', $productIds)->update(['opening_stock' => 0, 'opening_stock_rate' => DB::raw('cost_price')]);
        });
    }
}
