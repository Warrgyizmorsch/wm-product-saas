<?php

namespace Database\Seeders;

use App\Core\Branch\BranchContext;
use App\Core\Company\CompanyContext;
use App\Core\Tenant\TenantContext;
use App\Domains\Accounting\Models\ChartOfAccount;
use App\Domains\Accounting\Services\JournalService;
use App\Domains\CRM\Models\Customer;
use App\Domains\HRMS\Models\Branch;
use App\Domains\HRMS\Models\Company;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\Vendor;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Purchase\Models\VendorBill;
use App\Domains\Purchase\Services\VendorBillService;
use App\Domains\Sales\Models\DispatchOrder;
use App\Domains\Sales\Models\SalesOrder;
use App\Domains\Sales\Services\DispatchOrderService;
use App\Models\Tenant;
use Illuminate\Database\Seeder;

class MineralTransactionDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->error('MineralTransactionDemoSeeder refuses to run in production.');

            return;
        }

        $tenant = Tenant::query()
            ->where('slug', config('tenancy.local_fallback_slug') ?: 'demo')
            ->first() ?? Tenant::query()->first();

        if (! $tenant) {
            $this->command?->error('No tenant found. Run DatabaseSeeder / MineralBasicSetupSeeder first.');

            return;
        }

        app(TenantContext::class)->set($tenant);

        $rcm = Company::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('company_name', 'RCM')->firstOrFail();
        $colorX = Company::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('company_name', 'ColorX')->firstOrFail();

        if (SalesOrder::withoutGlobalScopes()->where('company_id', $rcm->id)->exists()
            || VendorBill::withoutGlobalScopes()->where('company_id', $rcm->id)->exists()) {
            $this->command?->info('RCM & ColorX demo transactions already exist — skipping MineralTransactionDemoSeeder.');

            return;
        }

        $rcmDef = Branch::withoutGlobalScopes()->where('company_id', $rcm->id)->where('code', 'RCM-DEF')->firstOrFail();
        $cxB1 = Branch::withoutGlobalScopes()->where('company_id', $colorX->id)->where('code', 'CX-B1')->firstOrFail();
        $cxB2 = Branch::withoutGlobalScopes()->where('company_id', $colorX->id)->where('code', 'CX-B2')->firstOrFail();

        $whRcm = Warehouse::withoutGlobalScopes()->where('branch_id', $rcmDef->id)->firstOrFail();
        $whCx1 = Warehouse::withoutGlobalScopes()->where('branch_id', $cxB1->id)->firstOrFail();
        $whCx2 = Warehouse::withoutGlobalScopes()->where('branch_id', $cxB2->id)->firstOrFail();

        // ------------------------------------------------------------------
        // 1. Branch-wise Customers & Vendors (External + Self-Company)
        // ------------------------------------------------------------------
        $custApex = $this->createCustomer($tenant->id, $rcm->id, $rcmDef->id, [
            'name' => 'Apex Tiles & Ceramics Pvt Ltd',
            'company_name' => 'Apex Tiles & Ceramics Pvt Ltd',
            'gstin' => '24AABCA1234F1Z5',
            'email' => 'accounts@apextiles.test',
            'phone' => '9825011122',
            'billing_address' => 'Morbi Industrial Estate, Gujarat',
        ]);
        $custGanesh = $this->createCustomer($tenant->id, $rcm->id, $rcmDef->id, [
            'name' => 'Shree Ganesh Marble & Stone',
            'company_name' => 'Shree Ganesh Marble & Stone',
            'gstin' => '08AABCG5544K1Z2',
            'email' => 'billing@ganeshmarble.test',
            'phone' => '9829022233',
            'billing_address' => 'Kishangarh Marble Zone, Rajasthan',
        ]);
        $custColorXFromRcm = $this->createCustomer($tenant->id, $rcm->id, $rcmDef->id, [
            'name' => 'ColorX',
            'company_name' => 'ColorX Pigments & Minerals Pvt Ltd',
            'is_self_company' => true,
            'self_company_id' => $colorX->id,
            'billing_address' => 'ColorX Head Office, Udaipur',
        ]);

        $vendUdaipur = $this->createVendor($tenant->id, $rcm->id, $rcmDef->id, [
            'name' => 'Udaipur Mineral Mines',
            'company_name' => 'Udaipur Mineral Mines Pvt Ltd',
            'code' => 'VEND-RCM-01',
            'gstin' => '08AAACU1122M1Z9',
            'email' => 'dispatch@udaipurmines.test',
        ]);
        $vendRajPack = $this->createVendor($tenant->id, $rcm->id, $rcmDef->id, [
            'name' => 'Rajasthan Packaging Co.',
            'company_name' => 'Rajasthan Packaging Co.',
            'code' => 'VEND-RCM-02',
            'gstin' => '08AAACR3344P1Z1',
            'email' => 'sales@rajpack.test',
        ]);

        // ColorX Branch 1 Parties
        $custDeccan = $this->createCustomer($tenant->id, $colorX->id, $cxB1->id, [
            'name' => 'Deccan Paints & Coatings',
            'company_name' => 'Deccan Paints & Coatings Ltd',
            'gstin' => '36AABCD8899Q1Z4',
            'email' => 'ap@deccanpaints.test',
            'billing_address' => 'Jeedimetla IDA, Hyderabad',
        ]);
        $vendAlwar = $this->createVendor($tenant->id, $colorX->id, $cxB1->id, [
            'name' => 'Alwar Quartz Quarry',
            'company_name' => 'Alwar Quartz Quarry',
            'code' => 'VEND-CX1-01',
            'gstin' => '08AAACA7766Q1Z8',
        ]);

        // ColorX Branch 2 Parties
        $custMetro = $this->createCustomer($tenant->id, $colorX->id, $cxB2->id, [
            'name' => 'Metro Construction Chemicals',
            'company_name' => 'Metro Construction Chemicals',
            'gstin' => '27AABCM9900R1Z3',
            'email' => 'purchase@metrochem.test',
            'billing_address' => 'Taloja MIDC, Navi Mumbai',
        ]);
        $vendBikaner = $this->createVendor($tenant->id, $colorX->id, $cxB2->id, [
            'name' => 'Bikaner Gypsum Suppliers',
            'company_name' => 'Bikaner Gypsum Suppliers',
            'code' => 'VEND-CX2-01',
            'gstin' => '08AAACB4455G1Z6',
        ]);
        $vendRcmFromCx2 = $this->createVendor($tenant->id, $colorX->id, $cxB2->id, [
            'name' => 'RCM',
            'company_name' => 'RCM Minerals Pvt Ltd',
            'code' => 'VEND-CX2-IC',
            'is_self_company' => true,
            'self_company_id' => $rcm->id,
        ]);

        $vendorBillService = app(VendorBillService::class);
        $dispatchService = app(DispatchOrderService::class);
        $journalService = app(JournalService::class);

        // ------------------------------------------------------------------
        // 2. PURCHASE INVOICES (Branch-wise Stock Inflow + AP/Inventory GL)
        // ------------------------------------------------------------------
        $this->inBranch($rcm, $rcmDef, function () use ($tenant, $rcmDef, $whRcm, $vendUdaipur, $vendRajPack, $vendorBillService) {
            $rm1 = $this->product($rcmDef->id, 'Raw Material 1');
            $rm2 = $this->product($rcmDef->id, 'Raw Material 2');
            $bag25 = $this->product($rcmDef->id, 'Empty 25 kg Bag');
            $bag50 = $this->product($rcmDef->id, 'Empty 50 kg Bag');

            $vendorBillService->storeBill([
                'vendor_id' => $vendUdaipur->id,
                'warehouse_id' => $whRcm->id,
                'vendor_invoice_number' => 'UMM-26-101',
                'bill_date' => now()->subDays(5)->toDateString(),
                'due_date' => now()->addDays(25)->toDateString(),
                'discount_type' => 'without_discount',
                'tax_type' => 'item_wise_tax',
                'gst_type' => 'cgst_sgst',
                'items' => [
                    ['product_id' => $rm1->id, 'warehouse_id' => $whRcm->id, 'quantity' => 15, 'unit_price' => 1800, 'tax_rate' => 5],
                    ['product_id' => $rm2->id, 'warehouse_id' => $whRcm->id, 'quantity' => 10, 'unit_price' => 2100, 'tax_rate' => 5],
                ],
            ], $tenant->id);

            $vendorBillService->storeBill([
                'vendor_id' => $vendRajPack->id,
                'warehouse_id' => $whRcm->id,
                'vendor_invoice_number' => 'RPC-26-204',
                'bill_date' => now()->subDays(4)->toDateString(),
                'due_date' => now()->addDays(26)->toDateString(),
                'discount_type' => 'without_discount',
                'tax_type' => 'item_wise_tax',
                'gst_type' => 'cgst_sgst',
                'items' => [
                    ['product_id' => $bag25->id, 'warehouse_id' => $whRcm->id, 'quantity' => 500, 'unit_price' => 12, 'tax_rate' => 18],
                    ['product_id' => $bag50->id, 'warehouse_id' => $whRcm->id, 'quantity' => 400, 'unit_price' => 18, 'tax_rate' => 18],
                ],
            ], $tenant->id);
        });

        $this->inBranch($colorX, $cxB1, function () use ($tenant, $cxB1, $whCx1, $vendAlwar, $vendorBillService) {
            $rm1 = $this->product($cxB1->id, 'Raw Material 1');
            $rm3 = $this->product($cxB1->id, 'Raw Material 3');

            $vendorBillService->storeBill([
                'vendor_id' => $vendAlwar->id,
                'warehouse_id' => $whCx1->id,
                'vendor_invoice_number' => 'AQQ-26-088',
                'bill_date' => now()->subDays(3)->toDateString(),
                'due_date' => now()->addDays(27)->toDateString(),
                'discount_type' => 'without_discount',
                'tax_type' => 'item_wise_tax',
                'gst_type' => 'cgst_sgst',
                'items' => [
                    ['product_id' => $rm1->id, 'warehouse_id' => $whCx1->id, 'quantity' => 12, 'unit_price' => 1850, 'tax_rate' => 5],
                    ['product_id' => $rm3->id, 'warehouse_id' => $whCx1->id, 'quantity' => 8, 'unit_price' => 2300, 'tax_rate' => 5],
                ],
            ], $tenant->id);
        });

        $this->inBranch($colorX, $cxB2, function () use ($tenant, $cxB2, $whCx2, $vendBikaner, $vendRcmFromCx2, $rcmDef, $vendorBillService) {
            $rm2 = $this->product($cxB2->id, 'Raw Material 2');
            $bag500 = $this->product($cxB2->id, 'Empty 500 kg Jumbo Bag');
            $fg1Pack50 = $this->product($cxB2->id, 'Finished Good 1 (Weight: 50 kg)');

            $vendorBillService->storeBill([
                'vendor_id' => $vendBikaner->id,
                'warehouse_id' => $whCx2->id,
                'vendor_invoice_number' => 'BGS-26-041',
                'bill_date' => now()->subDays(3)->toDateString(),
                'due_date' => now()->addDays(27)->toDateString(),
                'discount_type' => 'without_discount',
                'tax_type' => 'item_wise_tax',
                'gst_type' => 'cgst_sgst',
                'items' => [
                    ['product_id' => $rm2->id, 'warehouse_id' => $whCx2->id, 'quantity' => 10, 'unit_price' => 2050, 'tax_rate' => 5],
                    ['product_id' => $bag500->id, 'warehouse_id' => $whCx2->id, 'quantity' => 50, 'unit_price' => 180, 'tax_rate' => 18],
                ],
            ], $tenant->id);

            // Inter-company Direction 2: ColorX B2 buys from RCM -> auto-posts Sales Invoice in RCM (pending DO)
            $vendorBillService->storeBill([
                'vendor_id' => $vendRcmFromCx2->id,
                'warehouse_id' => $whCx2->id,
                'inter_company_target_branch_id' => $rcmDef->id,
                'vendor_invoice_number' => 'IC-RCM-26-001',
                'bill_date' => now()->subDay()->toDateString(),
                'due_date' => now()->addDays(29)->toDateString(),
                'discount_type' => 'without_discount',
                'tax_type' => 'item_wise_tax',
                'gst_type' => 'igst',
                'items' => [
                    ['product_id' => $fg1Pack50->id, 'warehouse_id' => $whCx2->id, 'quantity' => 0.500, 'unit_price' => 4500, 'tax_rate' => 18],
                ],
            ], $tenant->id);
        });

        // ------------------------------------------------------------------
        // 3. SALES ORDERS -> DISPATCH ORDERS -> AUTO-POSTED SALES INVOICES
        // ------------------------------------------------------------------
        $this->inBranch($rcm, $rcmDef, function () use ($tenant, $rcm, $rcmDef, $whRcm, $custApex, $custGanesh, $custColorXFromRcm, $cxB1, $dispatchService) {
            $fg1Pack50 = $this->product($rcmDef->id, 'Finished Good 1 (Weight: 50 kg)');
            $fg2Pack25 = $this->product($rcmDef->id, 'Finished Good 2 (Weight: 25 kg)');
            $fg3Pack500 = $this->product($rcmDef->id, 'Finished Good 3 (Weight: 500 kg)');

            $this->shipOrder($tenant->id, $rcm->id, $rcmDef->id, $whRcm->id, $custApex->id, 'SO-RCM-001', 'DO-RCM-001', $fg1Pack50, 0.500, 4800, null, $dispatchService);

            // Open SO (not yet dispatched) so user also sees an open Sales Order in RCM
            $this->createSalesOrder($tenant->id, $rcm->id, $rcmDef->id, $custGanesh->id, 'SO-RCM-002', $fg3Pack500, 0.500, 5100);

            // Inter-company Direction 1: RCM sells to ColorX (Branch 1) -> DO ships -> auto-creates Posted Invoice + ColorX B1 Purchase Invoice
            $this->shipOrder($tenant->id, $rcm->id, $rcmDef->id, $whRcm->id, $custColorXFromRcm->id, 'SO-RCM-IC-003', 'DO-RCM-IC-003', $fg2Pack25, 0.500, 5200, $cxB1->id, $dispatchService);
        });

        $this->inBranch($colorX, $cxB1, function () use ($tenant, $colorX, $cxB1, $whCx1, $custDeccan, $dispatchService) {
            $fg1Pack50 = $this->product($cxB1->id, 'Finished Good 1 (Weight: 50 kg)');
            $this->shipOrder($tenant->id, $colorX->id, $cxB1->id, $whCx1->id, $custDeccan->id, 'SO-CX1-001', 'DO-CX1-001', $fg1Pack50, 0.500, 4950, null, $dispatchService);
        });

        $this->inBranch($colorX, $cxB2, function () use ($tenant, $colorX, $cxB2, $whCx2, $custMetro, $dispatchService) {
            $fg3Pack500 = $this->product($cxB2->id, 'Finished Good 3 (Weight: 500 kg)');
            $this->shipOrder($tenant->id, $colorX->id, $cxB2->id, $whCx2->id, $custMetro->id, 'SO-CX2-001', 'DO-CX2-001', $fg3Pack500, 0.500, 5050, null, $dispatchService);
        });

        // ------------------------------------------------------------------
        // 4. ACCOUNTING EXPENSE / BANK JOURNALS (Branch-wise)
        // ------------------------------------------------------------------
        $this->postExpenseJournal($tenant->id, $rcm, $rcmDef, $journalService, 'Plant Electricity & Power Bill - RCM', 14500.00);
        $this->postExpenseJournal($tenant->id, $colorX, $cxB1, $journalService, 'Plant Freight & Diesel Expense - ColorX B1', 8200.00);
        $this->postExpenseJournal($tenant->id, $colorX, $cxB2, $journalService, 'Plant Maintenance & Spares - ColorX B2', 6400.00);

        $this->command?->info('Seeded MineralTransactionDemoSeeder: branch-wise Customers, Vendors, Purchase Invoices, SOs, DOs, Sales Invoices, Inter-Company Pending-DO & Synced Invoices, and Expense Journals.');
    }

    private function inBranch(Company $company, Branch $branch, callable $callback): void
    {
        app(CompanyContext::class)->set($company);
        app(BranchContext::class)->set($branch);

        $callback();
    }

    private function product(int $branchId, string $name): Product
    {
        return Product::withoutGlobalScopes()
            ->where('branch_id', $branchId)
            ->where('name', $name)
            ->firstOrFail();
    }

    private function createCustomer(int $tenantId, int $companyId, int $branchId, array $attrs): Customer
    {
        return Customer::withoutGlobalScopes()->firstOrCreate(
            [
                'tenant_id' => $tenantId,
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'name' => $attrs['name'],
            ],
            array_merge([
                'status' => 'active',
                'is_self_company' => false,
            ], $attrs)
        );
    }

    private function createVendor(int $tenantId, int $companyId, int $branchId, array $attrs): Vendor
    {
        return Vendor::withoutGlobalScopes()->firstOrCreate(
            [
                'tenant_id' => $tenantId,
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'name' => $attrs['name'],
            ],
            array_merge([
                'status' => 'active',
                'is_self_company' => false,
            ], $attrs)
        );
    }

    private function createSalesOrder(
        int $tenantId,
        int $companyId,
        int $branchId,
        int $customerId,
        string $soNumber,
        Product $product,
        float $qty,
        float $unitPrice
    ): SalesOrder {
        $subtotal = round($qty * $unitPrice, 2);
        $tax = round($subtotal * 0.18, 2);
        $so = SalesOrder::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'sales_order_number' => $soNumber,
            'customer_id' => $customerId,
            'order_date' => now()->subDays(2)->toDateString(),
            'status' => 'Confirmed',
            'tax_type' => 'item_wise_tax',
            'discount_type' => 'without_discount',
            'gst_type' => 'cgst_sgst',
            'subtotal' => $subtotal,
            'tax' => $tax,
            'total_amount' => $subtotal + $tax,
        ]);

        $so->items()->create([
            'tenant_id' => $tenantId,
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'product_id' => $product->id,
            'item_name' => $product->name,
            'quantity' => $qty,
            'unit_price' => $unitPrice,
            'tax_rate' => 18,
            'amount' => $subtotal + $tax,
        ]);

        return $so->load('items');
    }

    private function shipOrder(
        int $tenantId,
        int $companyId,
        int $branchId,
        int $warehouseId,
        int $customerId,
        string $soNumber,
        string $doNumber,
        Product $product,
        float $qty,
        float $unitPrice,
        ?int $targetBranchId,
        DispatchOrderService $dispatchService
    ): DispatchOrder {
        $so = $this->createSalesOrder($tenantId, $companyId, $branchId, $customerId, $soNumber, $product, $qty, $unitPrice);

        $dispatch = DispatchOrder::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'dispatch_number' => $doNumber,
            'sales_order_id' => $so->id,
            'inter_company_target_branch_id' => $targetBranchId,
            'dispatch_date' => now()->subDay()->toDateString(),
            'status' => 'Confirmed',
        ]);

        $dispatch->items()->create([
            'tenant_id' => $tenantId,
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'sales_order_item_id' => $so->items->first()->id,
            'product_id' => $product->id,
            'warehouse_id' => $warehouseId,
            'quantity_dispatched' => $qty,
        ]);

        return $dispatchService->shipDispatchOrder($dispatch);
    }

    private function postExpenseJournal(
        int $tenantId,
        Company $company,
        Branch $branch,
        JournalService $journalService,
        string $narration,
        float $amount
    ): void {
        $this->inBranch($company, $branch, function () use ($tenantId, $journalService, $narration, $amount) {
            $parentIds = ChartOfAccount::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereNotNull('parent_id')
                ->pluck('parent_id')
                ->unique()
                ->all();

            $expenseAcc = ChartOfAccount::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereNotIn('id', $parentIds)
                ->whereIn('code', ['5030', '5020', '5540', '5100', '5200'])
                ->first()
                ?? ChartOfAccount::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->whereNotIn('id', $parentIds)
                    ->where('type', 'Expense')
                    ->first();

            $bankOrCash = ChartOfAccount::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereNotIn('id', $parentIds)
                ->whereIn('code', ['1020', '1010', '1110', '1120'])
                ->first()
                ?? ChartOfAccount::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->whereNotIn('id', $parentIds)
                    ->where('type', 'Asset')
                    ->first();

            if (! $expenseAcc || ! $bankOrCash) {
                return;
            }

            $journalService->post([
                ['chart_of_account_id' => $expenseAcc->id, 'debit' => $amount, 'credit' => 0, 'description' => $narration],
                ['chart_of_account_id' => $bankOrCash->id, 'debit' => 0, 'credit' => $amount, 'description' => $narration],
            ], [
                'entry_date' => now()->toDateString(),
                'description' => $narration,
                'reference_type' => 'DemoExpense',
            ]);
        });
    }
}
