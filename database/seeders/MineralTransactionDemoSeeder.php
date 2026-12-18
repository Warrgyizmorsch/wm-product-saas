<?php

namespace Database\Seeders;

use App\Core\Branch\BranchContext;
use App\Core\Company\CompanyContext;
use App\Core\Tenant\TenantContext;
use App\Domains\Accounting\Models\ChartOfAccount;
use App\Domains\Accounting\Models\Journal;
use App\Domains\Accounting\Services\JournalService;
use App\Domains\CRM\Models\Customer;
use App\Domains\HRMS\Models\Branch;
use App\Domains\HRMS\Models\Company;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\Vendor;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Platform\Models\Transporter;
use App\Domains\Production\Models\Machine;
use App\Domains\Production\Models\PlantProductionEntry;
use App\Domains\Production\Models\ProductionShift;
use App\Domains\Production\Services\PlantProductionLogService;
use App\Domains\Purchase\Models\VendorBill;
use App\Domains\Purchase\Services\VendorBillService;
use App\Domains\Purchase\Services\VendorPaymentService;
use App\Domains\QC\Models\QcLog;
use App\Domains\QC\Models\QcLogRow;
use App\Domains\QC\Models\QcLogValue;
use App\Domains\QC\Models\QcParameter;
use App\Domains\Sales\Events\CustomerPaymentReceived;
use App\Domains\Sales\Models\CustomerPayment;
use App\Domains\Sales\Models\DispatchOrder;
use App\Domains\Sales\Models\Invoice;
use App\Domains\Sales\Models\PaymentAllocation;
use App\Domains\Sales\Models\SalesOrder;
use App\Domains\Sales\Services\DispatchOrderService;
use App\Models\Tenant;
use App\Models\User;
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

        $adminId = User::withoutGlobalScopes()->where('tenant_id', $tenant->id)->orderBy('id')->value('id');

        $rcmDef = Branch::withoutGlobalScopes()->where('company_id', $rcm->id)->where('code', 'RCM-DEF')->firstOrFail();
        $cxB1 = Branch::withoutGlobalScopes()->where('company_id', $colorX->id)->where('code', 'CX-B1')->firstOrFail();
        $cxB2 = Branch::withoutGlobalScopes()->where('company_id', $colorX->id)->where('code', 'CX-B2')->firstOrFail();

        $whRcm = Warehouse::withoutGlobalScopes()->where('branch_id', $rcmDef->id)->firstOrFail();
        $whCx1 = Warehouse::withoutGlobalScopes()->where('branch_id', $cxB1->id)->firstOrFail();
        $whCx2 = Warehouse::withoutGlobalScopes()->where('branch_id', $cxB2->id)->firstOrFail();

        $plantRcm1 = Machine::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('code', 'RCM-PLT-1')->firstOrFail();
        $plantRcm2 = Machine::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('code', 'RCM-PLT-2')->firstOrFail();
        $plantCx1 = Machine::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('code', 'CX1-PLT-1')->firstOrFail();
        $plantCx2 = Machine::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('code', 'CX2-PLT-1')->firstOrFail();

        $dayShift = ProductionShift::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('code', 'DAY')->first();
        $nightShift = ProductionShift::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('code', 'NIGHT')->first();

        $vendorBillService = app(VendorBillService::class);
        $vendorPaymentService = app(VendorPaymentService::class);
        $dispatchService = app(DispatchOrderService::class);
        $journalService = app(JournalService::class);
        $productionLogService = app(PlantProductionLogService::class);

        // ------------------------------------------------------------------
        // 0. OPENING BANK & CASH BALANCES (2026-11-01) — Keep Bank/Cash Positive
        // ------------------------------------------------------------------
        $bankAcc = $this->leafAccount($tenant->id, '1020');
        $cashAcc = $this->leafAccount($tenant->id, '1010');
        $capitalAcc = $this->leafAccount($tenant->id, '3010');

        $this->postOpeningLiquidity($tenant->id, $rcm, $rcmDef, $journalService, $bankAcc, $cashAcc, $capitalAcc, 500000.00, 50000.00, '2026-11-01');
        $this->postOpeningLiquidity($tenant->id, $colorX, $cxB1, $journalService, $bankAcc, $cashAcc, $capitalAcc, 400000.00, 40000.00, '2026-11-01');
        $this->postOpeningLiquidity($tenant->id, $colorX, $cxB2, $journalService, $bankAcc, $cashAcc, $capitalAcc, 350000.00, 30000.00, '2026-11-01');

        // ------------------------------------------------------------------
        // 1. TRANSPORTERS MASTER
        // ------------------------------------------------------------------
        $trpMarwar = Transporter::withoutGlobalScopes()->firstOrCreate(
            ['tenant_id' => $tenant->id, 'code' => 'TRP-0001'],
            [
                'company_id' => $rcm->id,
                'branch_id' => $rcmDef->id,
                'name' => 'Marwar Roadlines',
                'transporter_id' => '08AABCM1122T1Z5',
                'gstin' => '08AABCM1122T1Z5',
                'phone' => '9829100011',
                'city' => 'Udaipur',
                'state' => 'Rajasthan',
                'status' => 'active',
                'transport_mode' => 'Road',
            ]
        );
        $trpAravalli = Transporter::withoutGlobalScopes()->firstOrCreate(
            ['tenant_id' => $tenant->id, 'code' => 'TRP-0002'],
            [
                'company_id' => $colorX->id,
                'branch_id' => $cxB1->id,
                'name' => 'Aravalli Freight Carriers',
                'transporter_id' => '08AAACA3344F1Z2',
                'gstin' => '08AAACA3344F1Z2',
                'phone' => '9829100022',
                'city' => 'Jaipur',
                'state' => 'Rajasthan',
                'status' => 'active',
                'transport_mode' => 'Road',
            ]
        );

        // ------------------------------------------------------------------
        // 2. BRANCH-WISE CUSTOMERS & VENDORS (External + Self-Company)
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

        // ------------------------------------------------------------------
        // 3. NOVEMBER PURCHASE INVOICES & VENDOR PAYMENTS (2026-11-03 .. 2026-11-15)
        // ------------------------------------------------------------------
        $this->inBranch($rcm, $rcmDef, function () use ($tenant, $rcmDef, $whRcm, $vendUdaipur, $vendRajPack, $bankAcc, $vendorBillService, $vendorPaymentService) {
            $rm1 = $this->product($rcmDef->id, 'Raw Material 1');
            $rm2 = $this->product($rcmDef->id, 'Raw Material 2');
            $bag25 = $this->product($rcmDef->id, 'Empty 25 kg Bag');
            $bag50 = $this->product($rcmDef->id, 'Empty 50 kg Bag');

            $bill1 = $vendorBillService->storeBill([
                'vendor_id' => $vendUdaipur->id,
                'warehouse_id' => $whRcm->id,
                'vendor_invoice_number' => 'UMM-NOV-101',
                'bill_date' => '2026-11-03',
                'due_date' => '2026-12-03',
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
                'vendor_invoice_number' => 'RPC-NOV-204',
                'bill_date' => '2026-11-04',
                'due_date' => '2026-12-04',
                'discount_type' => 'without_discount',
                'tax_type' => 'item_wise_tax',
                'gst_type' => 'cgst_sgst',
                'items' => [
                    ['product_id' => $bag25->id, 'warehouse_id' => $whRcm->id, 'quantity' => 500, 'unit_price' => 12, 'tax_rate' => 18],
                    ['product_id' => $bag50->id, 'warehouse_id' => $whRcm->id, 'quantity' => 400, 'unit_price' => 18, 'tax_rate' => 18],
                ],
            ], $tenant->id);

            $vendorPaymentService->recordPayment([
                'vendor_id' => $vendUdaipur->id,
                'vendor_bill_id' => $bill1->id,
                'payment_date' => '2026-11-12',
                'amount' => 30000,
                'payment_method' => 'Bank Transfer',
                'bank_account_id' => $bankAcc?->id,
                'reference_number' => 'NEFT-RCM-1112',
            ], $tenant->id);
        });

        $this->inBranch($colorX, $cxB1, function () use ($tenant, $cxB1, $whCx1, $vendAlwar, $bankAcc, $vendorBillService, $vendorPaymentService) {
            $rm1 = $this->product($cxB1->id, 'Raw Material 1');
            $rm3 = $this->product($cxB1->id, 'Raw Material 3');

            $billCx1 = $vendorBillService->storeBill([
                'vendor_id' => $vendAlwar->id,
                'warehouse_id' => $whCx1->id,
                'vendor_invoice_number' => 'AQQ-NOV-088',
                'bill_date' => '2026-11-05',
                'due_date' => '2026-12-05',
                'discount_type' => 'without_discount',
                'tax_type' => 'item_wise_tax',
                'gst_type' => 'cgst_sgst',
                'items' => [
                    ['product_id' => $rm1->id, 'warehouse_id' => $whCx1->id, 'quantity' => 12, 'unit_price' => 1850, 'tax_rate' => 5],
                    ['product_id' => $rm3->id, 'warehouse_id' => $whCx1->id, 'quantity' => 8, 'unit_price' => 2300, 'tax_rate' => 5],
                ],
            ], $tenant->id);

            $vendorPaymentService->recordPayment([
                'vendor_id' => $vendAlwar->id,
                'vendor_bill_id' => $billCx1->id,
                'payment_date' => '2026-11-14',
                'amount' => 20000,
                'payment_method' => 'Bank Transfer',
                'bank_account_id' => $bankAcc?->id,
                'reference_number' => 'NEFT-CX1-1114',
            ], $tenant->id);
        });

        $this->inBranch($colorX, $cxB2, function () use ($tenant, $cxB2, $whCx2, $vendBikaner, $bankAcc, $vendorBillService, $vendorPaymentService) {
            $rm2 = $this->product($cxB2->id, 'Raw Material 2');
            $bag500 = $this->product($cxB2->id, 'Empty 500 kg Jumbo Bag');

            $billCx2 = $vendorBillService->storeBill([
                'vendor_id' => $vendBikaner->id,
                'warehouse_id' => $whCx2->id,
                'vendor_invoice_number' => 'BGS-NOV-041',
                'bill_date' => '2026-11-05',
                'due_date' => '2026-12-05',
                'discount_type' => 'without_discount',
                'tax_type' => 'item_wise_tax',
                'gst_type' => 'cgst_sgst',
                'items' => [
                    ['product_id' => $rm2->id, 'warehouse_id' => $whCx2->id, 'quantity' => 10, 'unit_price' => 2050, 'tax_rate' => 5],
                    ['product_id' => $bag500->id, 'warehouse_id' => $whCx2->id, 'quantity' => 50, 'unit_price' => 180, 'tax_rate' => 18],
                ],
            ], $tenant->id);

            $vendorPaymentService->recordPayment([
                'vendor_id' => $vendBikaner->id,
                'vendor_bill_id' => $billCx2->id,
                'payment_date' => '2026-11-15',
                'amount' => 15000,
                'payment_method' => 'Bank Transfer',
                'bank_account_id' => $bankAcc?->id,
                'reference_number' => 'NEFT-CX2-1115',
            ], $tenant->id);
        });

        // ------------------------------------------------------------------
        // 4. NOVEMBER SALES ORDERS -> PRODUCTION LOGS (BATCHES) -> DISPATCH -> INVOICE -> RECEIPTS
        // ------------------------------------------------------------------
        $rcmBatchEntry1 = null;
        $cx1BatchEntry = null;
        $fg3Cx2 = null;

        $this->inBranch($rcm, $rcmDef, function () use (
            $tenant,
            $adminId,
            $rcm,
            $rcmDef,
            $whRcm,
            $plantRcm1,
            $plantRcm2,
            $dayShift,
            $nightShift,
            $custApex,
            $custGanesh,
            $custColorXFromRcm,
            $cxB1,
            $trpMarwar,
            $bankAcc,
            $productionLogService,
            $dispatchService,
            &$rcmBatchEntry1
        ) {
            $rm1 = $this->product($rcmDef->id, 'Raw Material 1');
            $rm2 = $this->product($rcmDef->id, 'Raw Material 2');
            $bag25 = $this->product($rcmDef->id, 'Empty 25 kg Bag');
            $bag50 = $this->product($rcmDef->id, 'Empty 50 kg Bag');
            $fg1Pack50 = $this->product($rcmDef->id, 'Finished Good 1 (Weight: 50 kg)');
            $fg2Pack25 = $this->product($rcmDef->id, 'Finished Good 2 (Weight: 25 kg)');
            $fg3Pack500 = $this->product($rcmDef->id, 'Finished Good 3 (Weight: 500 kg)');

            // SO 1 (Nov 08) -> Produced Nov 10 -> Dispatched Nov 15 -> Customer Receipt Nov 20
            $so1 = $this->createSalesOrder($tenant->id, $rcm->id, $rcmDef->id, $custApex->id, 'SO-RCM-NOV-001', $fg1Pack50, 1.000, 4800, '2026-11-08');

            $log1 = $productionLogService->createLog([
                'company_id' => $rcm->id,
                'branch_id' => $rcmDef->id,
                'plant_id' => $plantRcm1->id,
                'log_date' => '2026-11-10',
                'log_mode' => 'shift',
                'shift_id' => $dayShift?->id,
                'warehouse_id' => $whRcm->id,
                'notes' => 'November Batch 1 pulverizing & 50 kg packing.',
                'entries' => [
                    [
                        'sales_order_id' => $so1->id,
                        'sales_order_item_id' => $so1->items->first()->id,
                        'product_id' => $fg1Pack50->id,
                        'batch_number' => 'B-NOV-RCM-01',
                        'warehouse_id' => $whRcm->id,
                        'supervisor_name' => 'Ramesh Rathore',
                        'running_hours' => 8.0,
                        'units_consumed' => 110.0,
                        'labor_type' => PlantProductionEntry::LABOR_COST,
                        'labor_value' => 850.00,
                        'produced_qty_mt' => 2.000,
                        'packing_type' => 'Manual',
                        'bag_size_kg' => 50,
                        'bag_product_id' => $bag50->id,
                        'rm_input_mode' => 'percentage',
                        'raw_materials' => [
                            ['product_id' => $rm1->id, 'input_value' => 100],
                        ],
                    ],
                ],
            ], $tenant->id, $adminId);
            $rcmBatchEntry1 = $log1->entries->first();

            // Production Log 2 (Nov 12, Night Shift, Direct Stock)
            $productionLogService->createLog([
                'company_id' => $rcm->id,
                'branch_id' => $rcmDef->id,
                'plant_id' => $plantRcm2->id,
                'log_date' => '2026-11-12',
                'log_mode' => 'shift',
                'shift_id' => $nightShift?->id,
                'warehouse_id' => $whRcm->id,
                'notes' => 'November blended grind for 25 kg stock.',
                'entries' => [
                    [
                        'product_id' => $fg2Pack25->id,
                        'batch_number' => 'B-NOV-RCM-02',
                        'warehouse_id' => $whRcm->id,
                        'supervisor_name' => 'Mahendra Singh',
                        'running_hours' => 7.5,
                        'units_consumed' => 120.0,
                        'labor_type' => PlantProductionEntry::LABOR_COST,
                        'labor_value' => 900.00,
                        'produced_qty_mt' => 1.500,
                        'packing_type' => 'Manual',
                        'bag_size_kg' => 25,
                        'bag_product_id' => $bag25->id,
                        'rm_input_mode' => 'percentage',
                        'raw_materials' => [
                            ['product_id' => $rm1->id, 'input_value' => 60],
                            ['product_id' => $rm2->id, 'input_value' => 40],
                        ],
                    ],
                ],
            ], $tenant->id, $adminId);

            // Dispatch SO 1 + Record Customer Receipt
            $do1 = $this->shipExistingOrder($tenant->id, $rcm->id, $rcmDef->id, $whRcm->id, $so1, 'DO-RCM-NOV-001', '2026-11-15', null, $trpMarwar->id, 'RJ-27-GA-4511', $dispatchService);
            $this->recordCustomerReceiptForDispatch($tenant->id, $rcm->id, $rcmDef->id, $do1, 'PAY-RCM-NOV-01', '2026-11-20', $bankAcc?->id);

            // Open SO (Nov 18) waiting in Production Queue
            $this->createSalesOrder($tenant->id, $rcm->id, $rcmDef->id, $custGanesh->id, 'SO-RCM-NOV-002', $fg3Pack500, 0.500, 5100, '2026-11-18');

            // Inter-company Direction 1 (Nov 22 -> Nov 23): RCM sells to ColorX Branch 1
            $soIc = $this->createSalesOrder($tenant->id, $rcm->id, $rcmDef->id, $custColorXFromRcm->id, 'SO-RCM-IC-NOV-003', $fg2Pack25, 0.500, 5200, '2026-11-22');
            $this->shipExistingOrder($tenant->id, $rcm->id, $rcmDef->id, $whRcm->id, $soIc, 'DO-RCM-IC-NOV-003', '2026-11-23', $cxB1->id, $trpMarwar->id, 'RJ-27-GA-4511', $dispatchService);
        });

        $this->inBranch($colorX, $cxB1, function () use (
            $tenant,
            $adminId,
            $colorX,
            $cxB1,
            $whCx1,
            $plantCx1,
            $dayShift,
            $custDeccan,
            $trpAravalli,
            $bankAcc,
            $productionLogService,
            $dispatchService,
            &$cx1BatchEntry
        ) {
            $rm1 = $this->product($cxB1->id, 'Raw Material 1');
            $rm3 = $this->product($cxB1->id, 'Raw Material 3');
            $bag50 = $this->product($cxB1->id, 'Empty 50 kg Bag');
            $fg1Pack50 = $this->product($cxB1->id, 'Finished Good 1 (Weight: 50 kg)');

            $soCx1 = $this->createSalesOrder($tenant->id, $colorX->id, $cxB1->id, $custDeccan->id, 'SO-CX1-NOV-001', $fg1Pack50, 1.000, 4950, '2026-11-09');

            $logCx1 = $productionLogService->createLog([
                'company_id' => $colorX->id,
                'branch_id' => $cxB1->id,
                'plant_id' => $plantCx1->id,
                'log_date' => '2026-11-11',
                'log_mode' => 'shift',
                'shift_id' => $dayShift?->id,
                'warehouse_id' => $whCx1->id,
                'notes' => 'ColorX Branch 1 November batch.',
                'entries' => [
                    [
                        'sales_order_id' => $soCx1->id,
                        'sales_order_item_id' => $soCx1->items->first()->id,
                        'product_id' => $fg1Pack50->id,
                        'batch_number' => 'B-NOV-CX1-01',
                        'warehouse_id' => $whCx1->id,
                        'supervisor_name' => 'Suresh Sharma',
                        'running_hours' => 8.0,
                        'units_consumed' => 95.0,
                        'labor_type' => PlantProductionEntry::LABOR_COST,
                        'labor_value' => 750.00,
                        'produced_qty_mt' => 1.500,
                        'packing_type' => 'Manual',
                        'bag_size_kg' => 50,
                        'bag_product_id' => $bag50->id,
                        'rm_input_mode' => 'percentage',
                        'raw_materials' => [
                            ['product_id' => $rm1->id, 'input_value' => 70],
                            ['product_id' => $rm3->id, 'input_value' => 30],
                        ],
                    ],
                ],
            ], $tenant->id, $adminId);
            $cx1BatchEntry = $logCx1->entries->first();

            $doCx1 = $this->shipExistingOrder($tenant->id, $colorX->id, $cxB1->id, $whCx1->id, $soCx1, 'DO-CX1-NOV-001', '2026-11-16', null, $trpAravalli->id, 'RJ-14-GB-8820', $dispatchService);
            $this->recordCustomerReceiptForDispatch($tenant->id, $colorX->id, $cxB1->id, $doCx1, 'PAY-CX1-NOV-01', '2026-11-24', $bankAcc?->id);
        });

        $this->inBranch($colorX, $cxB2, function () use (
            $tenant,
            $adminId,
            $colorX,
            $cxB2,
            $whCx2,
            $plantCx2,
            $custMetro,
            $vendRcmFromCx2,
            $rcmDef,
            $trpMarwar,
            $bankAcc,
            $vendorBillService,
            $productionLogService,
            $dispatchService,
            &$fg3Cx2
        ) {
            $rm2 = $this->product($cxB2->id, 'Raw Material 2');
            $bag500 = $this->product($cxB2->id, 'Empty 500 kg Jumbo Bag');
            $fg1Pack50 = $this->product($cxB2->id, 'Finished Good 1 (Weight: 50 kg)');
            $fg3Pack500 = $this->product($cxB2->id, 'Finished Good 3 (Weight: 500 kg)');
            $fg3Cx2 = $fg3Pack500;

            $soCx2 = $this->createSalesOrder($tenant->id, $colorX->id, $cxB2->id, $custMetro->id, 'SO-CX2-NOV-001', $fg3Pack500, 1.000, 5050, '2026-11-10');

            $productionLogService->createLog([
                'company_id' => $colorX->id,
                'branch_id' => $cxB2->id,
                'plant_id' => $plantCx2->id,
                'log_date' => '2026-11-12',
                'log_mode' => 'daily',
                'warehouse_id' => $whCx2->id,
                'notes' => 'ColorX Branch 2 whole-day jumbo bag run.',
                'entries' => [
                    [
                        'sales_order_id' => $soCx2->id,
                        'sales_order_item_id' => $soCx2->items->first()->id,
                        'product_id' => $fg3Pack500->id,
                        'batch_number' => 'B-NOV-CX2-01',
                        'warehouse_id' => $whCx2->id,
                        'supervisor_name' => 'Vikram Joshi',
                        'running_hours' => 8.0,
                        'units_consumed' => 140.0,
                        'labor_type' => PlantProductionEntry::LABOR_COUNT,
                        'labor_value' => 4,
                        'produced_qty_mt' => 2.000,
                        'packing_type' => 'Machine',
                        'bag_size_kg' => 500,
                        'bag_product_id' => $bag500->id,
                        'rm_input_mode' => 'percentage',
                        'raw_materials' => [
                            ['product_id' => $rm2->id, 'input_value' => 100],
                        ],
                    ],
                ],
            ], $tenant->id, $adminId);

            $doCx2 = $this->shipExistingOrder($tenant->id, $colorX->id, $cxB2->id, $whCx2->id, $soCx2, 'DO-CX2-NOV-001', '2026-11-19', null, $trpMarwar->id, 'RJ-27-GA-4511', $dispatchService);
            $this->recordCustomerReceiptForDispatch($tenant->id, $colorX->id, $cxB2->id, $doCx2, 'PAY-CX2-NOV-01', '2026-11-25', $bankAcc?->id);

            // Inter-company Direction 2 (Nov 26): ColorX B2 buys from RCM -> auto-posts Sales Invoice in RCM (pending DO)
            $vendorBillService->storeBill([
                'vendor_id' => $vendRcmFromCx2->id,
                'warehouse_id' => $whCx2->id,
                'inter_company_target_branch_id' => $rcmDef->id,
                'vendor_invoice_number' => 'IC-RCM-NOV-001',
                'bill_date' => '2026-11-26',
                'due_date' => '2026-12-26',
                'discount_type' => 'without_discount',
                'tax_type' => 'item_wise_tax',
                'gst_type' => 'igst',
                'items' => [
                    ['product_id' => $fg1Pack50->id, 'warehouse_id' => $whCx2->id, 'quantity' => 0.500, 'unit_price' => 4500, 'tax_rate' => 18],
                ],
            ], $tenant->id);
        });

        // ------------------------------------------------------------------
        // 5. QC PARAMETERS (8 STANDALONE) & NOVEMBER QC EXCEL LOGS
        // ------------------------------------------------------------------
        $qcParams = $this->seedQcParameters($tenant->id);

        if ($rcmBatchEntry1) {
            $this->createQcLog(
                tenantId: $tenant->id,
                companyId: $rcm->id,
                branchId: $rcmDef->id,
                testDate: '2026-11-10',
                sourceType: QcLog::SOURCE_BATCH,
                entry: $rcmBatchEntry1,
                productId: $rcmBatchEntry1->product_id,
                plantId: $plantRcm1->id,
                batchNumber: $rcmBatchEntry1->batch_number,
                entryMode: QcLog::MODE_HOURLY,
                paramIds: [$qcParams['whiteness']->id, $qcParams['mesh']->id, $qcParams['moisture']->id, $qcParams['texture']->id],
                inspectorName: 'Kiran Patel',
                remarks: 'Hourly QC check on B-NOV-RCM-01',
                createdBy: $adminId,
                rowsData: [
                    [
                        'slot_label' => '10:00 AM',
                        'shift_id' => null,
                        'remarks' => 'Sample OK',
                        'values' => [
                            $qcParams['whiteness']->id => '95.4',
                            $qcParams['mesh']->id => '400',
                            $qcParams['moisture']->id => '0.25',
                            $qcParams['texture']->id => 'Pass',
                        ],
                    ],
                    [
                        'slot_label' => '12:00 PM',
                        'shift_id' => null,
                        'remarks' => 'Slight whiteness drop',
                        'values' => [
                            $qcParams['whiteness']->id => '91.8',
                            $qcParams['mesh']->id => '410',
                            $qcParams['moisture']->id => '0.32',
                            $qcParams['texture']->id => 'Pass',
                        ],
                    ],
                ],
                paramsMap: $qcParams
            );
        }

        if ($cx1BatchEntry) {
            $this->createQcLog(
                tenantId: $tenant->id,
                companyId: $colorX->id,
                branchId: $cxB1->id,
                testDate: '2026-11-11',
                sourceType: QcLog::SOURCE_BATCH,
                entry: $cx1BatchEntry,
                productId: $cx1BatchEntry->product_id,
                plantId: $plantCx1->id,
                batchNumber: $cx1BatchEntry->batch_number,
                entryMode: QcLog::MODE_SHIFT,
                paramIds: [$qcParams['whiteness']->id, $qcParams['brightness']->id, $qcParams['mesh']->id, $qcParams['contamination']->id],
                inspectorName: 'Deepak Nair',
                remarks: 'Day shift composite sample',
                createdBy: $adminId,
                rowsData: [
                    [
                        'slot_label' => $dayShift?->name ?? 'Day Shift',
                        'shift_id' => $dayShift?->id,
                        'remarks' => 'Approved shift lot',
                        'values' => [
                            $qcParams['whiteness']->id => '96.1',
                            $qcParams['brightness']->id => '93.5',
                            $qcParams['mesh']->id => '450',
                            $qcParams['contamination']->id => 'Pass',
                        ],
                    ],
                ],
                paramsMap: $qcParams
            );
        }

        if ($fg3Cx2) {
            $this->createQcLog(
                tenantId: $tenant->id,
                companyId: $colorX->id,
                branchId: $cxB2->id,
                testDate: '2026-11-12',
                sourceType: QcLog::SOURCE_IN_PRODUCTION,
                entry: null,
                productId: $fg3Cx2->id,
                plantId: $plantCx2->id,
                batchNumber: 'B-NOV-CX2-01',
                entryMode: QcLog::MODE_DAILY,
                paramIds: [$qcParams['bulk_density']->id, $qcParams['residue']->id, $qcParams['moisture']->id, $qcParams['texture']->id],
                inspectorName: 'Neha Verma',
                remarks: 'End of day quality inspection',
                createdBy: $adminId,
                rowsData: [
                    [
                        'slot_label' => 'End of Day',
                        'shift_id' => null,
                        'remarks' => 'Clean powder sample',
                        'values' => [
                            $qcParams['bulk_density']->id => '0.94',
                            $qcParams['residue']->id => '0.04',
                            $qcParams['moisture']->id => '0.28',
                            $qcParams['texture']->id => 'Pass',
                        ],
                    ],
                ],
                paramsMap: $qcParams
            );
        }

        // ------------------------------------------------------------------
        // 6. NOVEMBER ACCOUNTING EXPENSE JOURNALS (2026-11-28, Branch-wise)
        // ------------------------------------------------------------------
        $this->postExpenseJournal($tenant->id, $rcm, $rcmDef, $journalService, 'Plant Electricity & Power Bill - RCM (Nov)', 14500.00, '2026-11-28');
        $this->postExpenseJournal($tenant->id, $colorX, $cxB1, $journalService, 'Plant Freight & Diesel Expense - ColorX B1 (Nov)', 8200.00, '2026-11-28');
        $this->postExpenseJournal($tenant->id, $colorX, $cxB2, $journalService, 'Plant Maintenance & Spares - ColorX B2 (Nov)', 6400.00, '2026-11-28');

        $this->command?->info('Seeded MineralTransactionDemoSeeder: Complete November 2026 cycle (Opening Bank/Cash, Transporters, Purchases & Payments, Production Batches, 8 QC Parameters & Sheets, Sales/Dispatches/Invoices/Receipts, Inter-Company Invoices, Expense Journals) across RCM, ColorX B1 & ColorX B2.');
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

    private function leafAccount(int $tenantId, string $preferredCode): ?ChartOfAccount
    {
        $parentIds = ChartOfAccount::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereNotNull('parent_id')
            ->pluck('parent_id')
            ->unique()
            ->all();

        return ChartOfAccount::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('code', $preferredCode)
            ->whereNotIn('id', $parentIds)
            ->first()
            ?? ChartOfAccount::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereNotIn('id', $parentIds)
                ->first();
    }

    private function postOpeningLiquidity(
        int $tenantId,
        Company $company,
        Branch $branch,
        JournalService $journalService,
        ?ChartOfAccount $bankAcc,
        ?ChartOfAccount $cashAcc,
        ?ChartOfAccount $capitalAcc,
        float $bankAmount,
        float $cashAmount,
        string $date
    ): void {
        if (! $bankAcc || ! $cashAcc || ! $capitalAcc) {
            return;
        }

        $this->inBranch($company, $branch, function () use ($tenantId, $company, $branch, $journalService, $bankAcc, $cashAcc, $capitalAcc, $bankAmount, $cashAmount, $date) {
            $total = round($bankAmount + $cashAmount, 2);
            $journalService->post([
                ['chart_of_account_id' => $bankAcc->id, 'debit' => $bankAmount, 'credit' => 0, 'description' => "Opening Bank Balance - {$company->company_name} {$branch->name}"],
                ['chart_of_account_id' => $cashAcc->id, 'debit' => $cashAmount, 'credit' => 0, 'description' => "Opening Cash Balance - {$company->company_name} {$branch->name}"],
                ['chart_of_account_id' => $capitalAcc->id, 'debit' => 0, 'credit' => $total, 'description' => "Capital Introduced - {$company->company_name} {$branch->name}"],
            ], [
                'tenant_id' => $tenantId,
                'company_id' => $company->id,
                'branch_id' => $branch->id,
                'journal_date' => $date,
                'source' => Journal::SOURCE_MANUAL,
                'memo' => "November Opening Bank & Cash - {$company->company_name} ({$branch->code})",
                'reference_type' => 'DemoOpeningLiquidity',
            ]);
        });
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
        float $unitPrice,
        string $orderDate
    ): SalesOrder {
        $subtotal = round($qty * $unitPrice, 2);
        $tax = round($subtotal * 0.18, 2);
        $so = SalesOrder::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'sales_order_number' => $soNumber,
            'customer_id' => $customerId,
            'order_date' => $orderDate,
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

    private function shipExistingOrder(
        int $tenantId,
        int $companyId,
        int $branchId,
        int $warehouseId,
        SalesOrder $so,
        string $doNumber,
        string $dispatchDate,
        ?int $targetBranchId,
        ?int $transporterId,
        ?string $vehicleNumber,
        DispatchOrderService $dispatchService
    ): DispatchOrder {
        $soItem = $so->items->first();

        $dispatch = DispatchOrder::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'dispatch_number' => $doNumber,
            'sales_order_id' => $so->id,
            'customer_id' => $so->customer_id,
            'transporter_id' => $transporterId,
            'vehicle_number' => $vehicleNumber,
            'inter_company_target_branch_id' => $targetBranchId,
            'dispatch_date' => $dispatchDate,
            'status' => 'Confirmed',
        ]);

        $dispatch->items()->create([
            'tenant_id' => $tenantId,
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'sales_order_item_id' => $soItem->id,
            'product_id' => $soItem->product_id,
            'warehouse_id' => $warehouseId,
            'quantity_dispatched' => (float) $soItem->quantity,
        ]);

        return $dispatchService->shipDispatchOrder($dispatch);
    }

    private function recordCustomerReceiptForDispatch(
        int $tenantId,
        int $companyId,
        int $branchId,
        DispatchOrder $dispatch,
        string $paymentNumber,
        string $paymentDate,
        ?int $bankAccountId
    ): void {
        $dispatch->refresh();
        $invoice = ($dispatch->invoice_id
            ? Invoice::withoutGlobalScopes()->where('tenant_id', $tenantId)->find($dispatch->invoice_id)
            : null)
            ?? ($dispatch->sales_order_id
                ? Invoice::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('sales_order_id', $dispatch->sales_order_id)->latest('id')->first()
                : null);

        if (! $invoice || (float) $invoice->balance_due <= 0) {
            return;
        }

        $amt = round((float) $invoice->balance_due, 2);
        $payment = CustomerPayment::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'customer_id' => $invoice->customer_id ?? $dispatch->salesOrder?->customer_id,
            'payment_number' => $paymentNumber,
            'payment_date' => $paymentDate,
            'amount' => $amt,
            'payment_method' => 'Bank Transfer',
            'bank_account_id' => $bankAccountId,
            'reference_no' => "UTR-{$paymentNumber}",
            'status' => 'Posted',
            'notes' => "Receipt against {$invoice->invoice_number}",
        ]);

        PaymentAllocation::create([
            'tenant_id' => $tenantId,
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'customer_payment_id' => $payment->id,
            'sales_order_id' => $invoice->sales_order_id,
            'invoice_id' => $invoice->id,
            'allocated_amount' => $amt,
        ]);

        $invoice->update([
            'amount_paid' => $amt,
            'balance_due' => 0.0,
            'status' => 'Paid',
        ]);

        event(new CustomerPaymentReceived($payment));
    }

    /**
     * @return array<string, QcParameter>
     */
    private function seedQcParameters(int $tenantId): array
    {
        $specs = [
            'whiteness'     => ['name' => 'Whiteness',           'type' => QcParameter::TYPE_RANGE,     'unit' => '%',    'min' => 93.0, 'max' => 97.0,  'order' => 10],
            'brightness'    => ['name' => 'Brightness',          'type' => QcParameter::TYPE_RANGE,     'unit' => '%',    'min' => 90.0, 'max' => 95.0,  'order' => 20],
            'mesh'          => ['name' => 'Mesh / Fineness',     'type' => QcParameter::TYPE_RANGE,     'unit' => 'Mesh', 'min' => 300,  'max' => 500,   'order' => 30],
            'moisture'      => ['name' => 'Moisture',            'type' => QcParameter::TYPE_RANGE,     'unit' => '%',    'min' => 0.0,  'max' => 0.5,   'order' => 40],
            'residue'       => ['name' => 'Sieve Residue (325#)','type' => QcParameter::TYPE_RANGE,     'unit' => '%',    'min' => 0.0,  'max' => 0.1,   'order' => 50],
            'bulk_density'  => ['name' => 'Bulk Density',        'type' => QcParameter::TYPE_RANGE,     'unit' => 'g/cc', 'min' => 0.8,  'max' => 1.1,   'order' => 60],
            'texture'       => ['name' => 'Texture Check',       'type' => QcParameter::TYPE_PASS_FAIL, 'unit' => null,   'min' => null, 'max' => null,  'order' => 70],
            'contamination' => ['name' => 'Contamination Check', 'type' => QcParameter::TYPE_PASS_FAIL, 'unit' => null,   'min' => null, 'max' => null,  'order' => 80],
        ];

        $result = [];
        foreach ($specs as $key => $s) {
            $result[$key] = QcParameter::withoutGlobalScopes()->firstOrCreate(
                ['tenant_id' => $tenantId, 'name' => $s['name']],
                [
                    'type' => $s['type'],
                    'unit' => $s['unit'],
                    'min_value' => $s['min'],
                    'max_value' => $s['max'],
                    'sort_order' => $s['order'],
                    'is_active' => true,
                ]
            );
        }

        return $result;
    }

    private function createQcLog(
        int $tenantId,
        int $companyId,
        int $branchId,
        string $testDate,
        string $sourceType,
        ?PlantProductionEntry $entry,
        ?int $productId,
        ?int $plantId,
        ?string $batchNumber,
        string $entryMode,
        array $paramIds,
        string $inspectorName,
        string $remarks,
        ?int $createdBy,
        array $rowsData,
        array $paramsMap
    ): QcLog {
        $paramsById = collect($paramsMap)->keyBy('id');

        $log = QcLog::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'test_date' => $testDate,
            'source_type' => $sourceType,
            'plant_production_entry_id' => $entry?->id,
            'batch_number' => $batchNumber,
            'product_id' => $productId,
            'plant_id' => $plantId,
            'entry_mode' => $entryMode,
            'parameter_ids' => array_values($paramIds),
            'inspector_name' => $inspectorName,
            'remarks' => $remarks,
            'created_by' => $createdBy,
        ]);

        foreach ($rowsData as $idx => $r) {
            $row = QcLogRow::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'qc_log_id' => $log->id,
                'row_order' => $idx,
                'slot_label' => $r['slot_label'],
                'shift_id' => $r['shift_id'],
                'remarks' => $r['remarks'],
            ]);

            foreach ($r['values'] as $pId => $val) {
                $param = $paramsById->get((int) $pId);
                QcLogValue::withoutGlobalScopes()->create([
                    'tenant_id' => $tenantId,
                    'qc_log_row_id' => $row->id,
                    'qc_parameter_id' => (int) $pId,
                    'value' => (string) $val,
                    'is_passed' => $param ? $param->evaluateValue((string) $val) : null,
                ]);
            }
        }

        return $log;
    }

    private function postExpenseJournal(
        int $tenantId,
        Company $company,
        Branch $branch,
        JournalService $journalService,
        string $narration,
        float $amount,
        string $date
    ): void {
        $this->inBranch($company, $branch, function () use ($tenantId, $company, $branch, $journalService, $narration, $amount, $date) {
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
                'tenant_id' => $tenantId,
                'company_id' => $company->id,
                'branch_id' => $branch->id,
                'journal_date' => $date,
                'source' => Journal::SOURCE_MANUAL,
                'memo' => $narration,
                'reference_type' => 'DemoExpense',
            ]);
        });
    }
}
