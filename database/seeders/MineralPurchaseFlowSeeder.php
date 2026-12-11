<?php

namespace Database\Seeders;

use App\Core\Branch\BranchContext;
use App\Core\Company\CompanyContext;
use App\Core\Tenant\TenantContext;
use App\Domains\HRMS\Models\Branch;
use App\Domains\HRMS\Models\Company;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\Vendor;
use App\Domains\Purchase\Models\VendorBill;
use App\Domains\Purchase\Models\VendorPayment;
use App\Domains\Purchase\Services\GoodsReceiptNoteService;
use App\Domains\Purchase\Services\PurchaseOrderService;
use App\Domains\Purchase\Services\VendorBillService;
use App\Domains\Purchase\Services\VendorPaymentService;
use App\Models\Tenant;
use Database\Seeders\Support\MineralCatalog;
use Database\Seeders\Support\MineralOrg;
use Illuminate\Database\QueryException;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * Anand Plaza Mineral demo: the PURCHASE flow, 5 purchase orders in each of the two new companies (10 in all), taken as far as
 * the story needs: order -> approval -> goods receipt (GRN) -> vendor bill -> vendor payment. Everything goes through the app's own
 * services (PurchaseOrderService, GoodsReceiptNoteService, VendorBillService, VendorPaymentService), so numbers, stock, bill
 * totals and the accounting journals (bill: Dr Inventory + Input GST / Cr Accounts Payable; payment: Dr Accounts Payable / Cr Bank
 * or Cash) are what the screens would produce. Needs MineralCompaniesSeeder and MineralInventorySeeder first. Run through
 * MineralDemoSeeder (or alone; it skips an order it has already made).
 *
 * Vendors: three normal vendors per company, one in each branch (vendors are branch-scoped, so a vendor must sit in the branch of the
 * orders it supplies). Orders buy only products of their own branch, at the product's cost price (a few orders at +/- a few percent,
 * whole rupees), 18% GST: intra-state vendors give CGST + SGST, the out-of-state vendor IGST.
 *
 * Story per company (dates 4 Nov - 10 Dec 2026, every document on or after the one before it):
 *   APM  1 Head Office   received in full, billed, paid in full (Bank Transfer)
 *        2 Udaipur       approved, partly received in two GRNs, a bill for each, part payment (UPI) on the first
 *        3 Kishangarh    received in full, billed, left unpaid, due date already past (overdue); out-of-state vendor (IGST)
 *        4 Head Office   approved, nothing received yet
 *        5 Udaipur       Draft only
 *   API  1 Head Office   received in full, billed, paid in full (UPI)
 *        2 Nagpur        received in full with a rejected quantity on one line, bill for the accepted quantity, paid (Cheque)
 *        3 Mumbai        approved, partly received (one GRN), bill, part payment (Bank Transfer); out-of-state vendor (IGST)
 *        4 Head Office   received in full, billed, unpaid, not yet due
 *        5 Mumbai        received in full, billed, paid in full (Cash)
 *        + an advance payment (no bill) to the Nagpur vendor
 *
 * purge($tenantId) removes everything this seeder made (see its docblock). No user is logged in (RBAC scope would hide rows);
 * the services record created_by = 1 themselves.
 */
class MineralPurchaseFlowSeeder extends Seeder
{
    private const SKIP_FLAG = 'skip_inter_company_replication';

    private int $tenantId;

    private PurchaseOrderService $orders;

    private GoodsReceiptNoteService $grns;

    private VendorBillService $bills;

    private VendorPaymentService $payments;

    /** @var array<string, int> chart_of_accounts code => id (shared accounts, company_id null) */
    private array $accountIds = [];

    private array $rows = [];

    private array $failed = [];

    public function run(): void
    {
        $tenant = Tenant::where('slug', config('tenancy.local_fallback_slug', 'demo'))->first() ?? Tenant::first();
        if (! $tenant) {
            $this->command?->error('No tenant found.');

            return;
        }
        app(TenantContext::class)->set($tenant);
        $this->tenantId = $tenant->id;

        $this->orders = app(PurchaseOrderService::class);
        $this->grns = app(GoodsReceiptNoteService::class);
        $this->bills = app(VendorBillService::class);
        $this->payments = app(VendorPaymentService::class);

        $this->preflight();

        $orgs = collect(MineralOrg::load($tenant->id))->keyBy('prefix');
        $vendors = [];
        $products = [];
        foreach ($orgs as $prefix => $org) {
            foreach ($org['branches'] as $b) {
                $vendors[$prefix][$b['slot']] = $this->vendor($org, $b);
                $products[$prefix][$b['slot']] = Product::withoutGlobalScopes()
                    ->where('tenant_id', $this->tenantId)->where('company_id', $org['company_id'])->where('branch_id', $b['id'])->where('sku', 'like', 'MIN-%')->get()
                    ->keyBy(fn ($p) => preg_replace('/^MIN-([A-Z]+)-0*(\d+)-.*$/', '$1$2', $p->sku));
                if ($products[$prefix][$b['slot']]->isEmpty()) {
                    throw new RuntimeException("No mineral products in {$b['code']}. Run MineralInventorySeeder first.");
                }
            }
        }

        foreach ($this->scenarios() as $s) {
            $org = $orgs[$s['org']];
            $branch = collect($org['branches'])->firstWhere('slot', $s['slot']);
            $this->runScenario($s, $org, $branch, $vendors[$s['org']][$s['slot']], $products[$s['org']][$s['slot']]);
        }

        // An advance to a vendor without any bill (posts Dr Advance to Suppliers / Cr Bank), last so it is not auto-applied to a bill.
        $advOrg = $orgs['API'];
        $advBranch = collect($advOrg['branches'])->firstWhere('slot', 'B');
        $this->withContext($advOrg, $advBranch, function () use ($vendors, $advBranch) {
            $vendor = $vendors['API']['B'];
            $this->advance($vendor, $advBranch, '2026-12-09', 25000, 'Bank Transfer', 'UTR-ADV-20261209-01');
        });

        $this->report();
    }

    // ------------------------------------------------------------------ set-up

    /** Read-only check that the accounts the flow posts to and an open period exist; warns, never stops. */
    private function preflight(): void
    {
        $codes = ['2010', '1200', '1600', '1610', '1620', '1630', '1010', '1020', '1410'];
        $found = DB::table('chart_of_accounts')->where('tenant_id', $this->tenantId)->whereIn('code', $codes)->whereNull('deleted_at')->get(['id', 'code', 'is_active']);
        foreach ($found as $a) {
            $this->accountIds[$a->code] = (int) $a->id;
            if (! $a->is_active) {
                $this->command?->warn("Account {$a->code} is inactive; postings to it will fail.");
            }
        }
        foreach (array_diff($codes, array_keys($this->accountIds)) as $code) {
            $this->command?->warn("Chart of accounts: account {$code} is missing. Bill/payment journals that need it will fail.");
        }

        foreach (['2026-11-04', '2026-12-10'] as $date) {
            $open = DB::table('accounting_periods')->where('tenant_id', $this->tenantId)
                ->where('start_date', '<=', $date)->where('end_date', '>=', $date)->where('status', 'open')->exists();
            if (! $open) {
                $this->command?->warn("No open accounting period covers {$date}; vendor bills dated then will be refused.");
            }
        }
    }

    /** Vendor definitions: three per company, one per branch slot. */
    private function vendorDefs(): array
    {
        return [
            'APM' => [
                'A' => ['n' => '01', 'name' => 'Marwar Mineral Traders', 'legal' => 'Marwar Mineral Traders Pvt Ltd', 'email' => 'accounts.marwar@mineral-demo.test', 'gstin' => '08AAHCM5521K1Z3', 'pan' => 'AAHCM5521K', 'phone' => '9414100001', 'address' => '21, Transport Nagar, Jaipur, Rajasthan 302013'],
                'B' => ['n' => '02', 'name' => 'Mewar Stone and Quarry Co', 'legal' => 'Mewar Stone and Quarry Company', 'email' => 'accounts.mewar@mineral-demo.test', 'gstin' => '08AACFM9034H1Z8', 'pan' => 'AACFM9034H', 'phone' => '9414100002', 'address' => 'Quarry Road, Rajsamand, Rajasthan 313324'],
                'C' => ['n' => '03', 'name' => 'Gujarat Bulk Minerals Pvt Ltd', 'legal' => 'Gujarat Bulk Minerals Private Limited', 'email' => 'accounts.gbm@mineral-demo.test', 'gstin' => '24AABCG7710R1Z9', 'pan' => 'AABCG7710R', 'phone' => '9879100003', 'address' => '7, GIDC Estate, Palanpur, Gujarat 385001'],
            ],
            'API' => [
                'A' => ['n' => '01', 'name' => 'Deccan Industrial Minerals', 'legal' => 'Deccan Industrial Minerals Pvt Ltd', 'email' => 'accounts.deccan@mineral-demo.test', 'gstin' => '27AAECD3390F1Z5', 'pan' => 'AAECD3390F', 'phone' => '9822100001', 'address' => 'Plot 14, MIDC Bhosari, Pune, Maharashtra 411026'],
                'B' => ['n' => '02', 'name' => 'Vidarbha Quarry Supplies', 'legal' => 'Vidarbha Quarry Supplies Pvt Ltd', 'email' => 'accounts.vidarbha@mineral-demo.test', 'gstin' => '27AABCV6204L1Z1', 'pan' => 'AABCV6204L', 'phone' => '9822100002', 'address' => 'Kamptee Road, Nagpur, Maharashtra 440026'],
                'C' => ['n' => '03', 'name' => 'Karnataka Stone Exports', 'legal' => 'Karnataka Stone Exports Pvt Ltd', 'email' => 'accounts.kse@mineral-demo.test', 'gstin' => '29AAGCS8815P1Z7', 'pan' => 'AAGCS8815P', 'phone' => '9845100003', 'address' => '3rd Cross, Peenya Industrial Area, Bengaluru, Karnataka 560058'],
            ],
        ];
    }

    private function vendor(array $org, array $branch): Vendor
    {
        $d = $this->vendorDefs()[$org['prefix']][$branch['slot']];
        $existing = Vendor::withoutGlobalScopes()->where('tenant_id', $this->tenantId)->where('company_id', $org['company_id'])
            ->where('branch_id', $branch['id'])->where('name', $d['name'])->first();
        if ($existing) {
            return $existing;
        }

        return Vendor::create([
            'tenant_id' => $this->tenantId, 'company_id' => $org['company_id'], 'branch_id' => $branch['id'],
            'name' => $d['name'], 'company_name' => $d['legal'], 'code' => 'VEND-MIN-'.$org['prefix'].'-'.$d['n'],
            'email' => $d['email'], 'phone' => $d['phone'], 'gstin' => $d['gstin'], 'pan' => $d['pan'],
            'address' => $d['address'], 'billing_address' => $d['address'], 'shipping_address' => $d['address'],
            'payment_terms' => 'Net 30 Days', 'status' => 'active', 'is_self_company' => false,
        ]);
    }

    // ------------------------------------------------------------------ scenarios

    /**
     * lines: [group, number, quantity in Kg (pieces for FFG), turned into bags] (RM raw material, FG finished goods, FFG final finished goods); adj = rate change in percent
     * on the product's cost price (rounded to whole rupees); stage = draft | approved | (default) goes on to the receipts.
     * receipts: date; frac (share of each ordered quantity) or rest (everything still open); reject = [product key => rejected bags];
     * bill = [date, days (credit days, due = bill date + days), pay = [[date, method, pct, ref]]].
     */
    private function scenarios(): array
    {
        return [
            // ---- Anand Plaza Minerals ----
            ['key' => 'MPF-APM-1', 'org' => 'APM', 'slot' => 'A', 'date' => '2026-11-04', 'adj' => 0,
                'note' => 'Purchase demo: received in full, billed and paid in full.',
                'lines' => [['RM', 1, 5000], ['RM', 3, 2000], ['FG', 1, 600]],
                'receipts' => [['date' => '2026-11-09', 'rest' => true, 'challan' => 'MMT/CH/2411', 'vehicle' => 'RJ14GA4521',
                    'bill' => ['date' => '2026-11-10', 'days' => 30, 'invoice' => 'MMT/26-27/0412',
                        'pay' => [['2026-11-25', 'Bank Transfer', 100, 'UTR-APM-20261125-01']]]]]],
            ['key' => 'MPF-APM-2', 'org' => 'APM', 'slot' => 'B', 'date' => '2026-11-11', 'adj' => 2,
                'note' => 'Purchase demo: partly received in two goods receipts, a bill for each, part payment on the first.',
                'lines' => [['RM', 9, 3000], ['RM', 11, 1500], ['FFG', 9, 20]],
                'receipts' => [
                    ['date' => '2026-11-18', 'frac' => 0.6, 'challan' => 'MSQ/DC/771', 'vehicle' => 'RJ27GB1180',
                        'bill' => ['date' => '2026-11-19', 'days' => 30, 'invoice' => 'MSQ/2026/311',
                            'pay' => [['2026-12-04', 'UPI', 50, 'UPI-APM-20261204-02']]]],
                    ['date' => '2026-11-27', 'frac' => 0.25, 'challan' => 'MSQ/DC/793', 'vehicle' => 'RJ27GB1180',
                        'bill' => ['date' => '2026-11-28', 'days' => 30, 'invoice' => 'MSQ/2026/338', 'pay' => []]],
                ]],
            ['key' => 'MPF-APM-3', 'org' => 'APM', 'slot' => 'C', 'date' => '2026-11-16', 'adj' => -3,
                'note' => 'Purchase demo: received in full and billed; the bill is unpaid and already overdue (out-of-state vendor, IGST).',
                'lines' => [['RM', 2, 4000], ['RM', 5, 1500], ['FFG', 3, 10]],
                'receipts' => [['date' => '2026-11-23', 'rest' => true, 'challan' => 'GBM/DC/5530', 'vehicle' => 'GJ08AX7712',
                    'bill' => ['date' => '2026-11-24', 'days' => 10, 'invoice' => 'GBM/26-27/1905', 'pay' => []]]]],
            ['key' => 'MPF-APM-4', 'org' => 'APM', 'slot' => 'A', 'date' => '2026-12-02', 'adj' => 0, 'stage' => 'approved',
                'note' => 'Purchase demo: approved, nothing received yet.',
                'lines' => [['FG', 2, 800], ['RM', 4, 3000]], 'receipts' => []],
            ['key' => 'MPF-APM-5', 'org' => 'APM', 'slot' => 'B', 'date' => '2026-12-07', 'adj' => 0, 'stage' => 'draft',
                'note' => 'Purchase demo: Draft, not yet approved.',
                'lines' => [['RM', 12, 2000], ['RM', 13, 1000]], 'receipts' => []],

            // ---- Anand Plaza Infra ----
            ['key' => 'MPF-API-1', 'org' => 'API', 'slot' => 'A', 'date' => '2026-11-05', 'adj' => 0,
                'note' => 'Purchase demo: received in full, billed and paid in full.',
                'lines' => [['RM', 2, 6000], ['RM', 4, 2500], ['FG', 1, 1000]],
                'receipts' => [['date' => '2026-11-09', 'rest' => true, 'challan' => 'DIM/CH/1182', 'vehicle' => 'MH12QR3345',
                    'bill' => ['date' => '2026-11-10', 'days' => 30, 'invoice' => 'DIM/26-27/0877',
                        'pay' => [['2026-11-30', 'UPI', 100, 'UPI-API-20261130-01']]]]]],
            ['key' => 'MPF-API-2', 'org' => 'API', 'slot' => 'B', 'date' => '2026-11-12', 'adj' => 2,
                'note' => 'Purchase demo: received in full with 5 bags (250 Kg) of one raw material rejected; billed for the accepted quantity and paid.',
                'lines' => [['RM', 10, 4000], ['RM', 12, 1200], ['FFG', 10, 12]],
                'receipts' => [['date' => '2026-11-17', 'rest' => true, 'reject' => ['RM10' => 5], 'challan' => 'VQS/DC/2204', 'vehicle' => 'MH31CN9086',
                    'bill' => ['date' => '2026-11-18', 'days' => 30, 'invoice' => 'VQS/2026/0640',
                        'pay' => [['2026-12-02', 'Cheque', 100, 'CHQ-004512']]]]]],
            ['key' => 'MPF-API-3', 'org' => 'API', 'slot' => 'C', 'date' => '2026-11-20', 'adj' => 0,
                'note' => 'Purchase demo: partly received in one goods receipt, billed for it, part payment (out-of-state vendor, IGST).',
                'lines' => [['RM', 1, 5000], ['RM', 9, 2000], ['FFG', 2, 10]],
                'receipts' => [['date' => '2026-12-01', 'frac' => 0.6, 'challan' => 'KSE/DC/3391', 'vehicle' => 'KA05MN2210',
                    'bill' => ['date' => '2026-12-02', 'days' => 30, 'invoice' => 'KSE/26-27/0415',
                        'pay' => [['2026-12-08', 'Bank Transfer', 40, 'UTR-API-20261208-03']]]]]],
            ['key' => 'MPF-API-4', 'org' => 'API', 'slot' => 'A', 'date' => '2026-11-24', 'adj' => 3,
                'note' => 'Purchase demo: received in full and billed; the bill is unpaid but not yet due.',
                'lines' => [['RM', 17, 3000], ['RM', 18, 1000], ['FFG', 17, 5]],
                'receipts' => [['date' => '2026-12-02', 'rest' => true, 'challan' => 'DIM/CH/1215', 'vehicle' => 'MH12QR3345',
                    'bill' => ['date' => '2026-12-03', 'days' => 30, 'invoice' => 'DIM/26-27/0931', 'pay' => []]]]],
            ['key' => 'MPF-API-5', 'org' => 'API', 'slot' => 'C', 'date' => '2026-12-03', 'adj' => 0,
                'note' => 'Purchase demo: small order, received, billed and paid in cash.',
                'lines' => [['RM', 3, 800], ['RM', 11, 600]],
                'receipts' => [['date' => '2026-12-05', 'rest' => true, 'challan' => 'KSE/DC/3420', 'vehicle' => 'KA05MN2210',
                    'bill' => ['date' => '2026-12-06', 'days' => 0, 'invoice' => 'KSE/26-27/0447',
                        'pay' => [['2026-12-06', 'Cash', 100, 'CASH-API-20261206-05']]]]]],
        ];
    }

    // ------------------------------------------------------------------ flow

    private function runScenario(array $s, array $org, array $branch, Vendor $vendor, $products): void
    {
        $exists = DB::table('purchase_orders')->where('tenant_id', $this->tenantId)->where('company_id', $org['company_id'])
            ->where('notes', 'like', '%['.$s['key'].']%')->exists();
        if ($exists) {
            $this->command?->info("{$s['key']} already seeded; skipped.");

            return;
        }

        try {
            // One transaction per order: a failure leaves nothing half-made (the services open nested transactions inside it).
            $this->withContext($org, $branch, fn () => DB::transaction(fn () => $this->flow($s, $org, $branch, $vendor, $products)));
        } catch (Throwable $e) {
            $this->failed[] = $s['key'];
            $this->command?->warn("{$s['key']} failed and was rolled back: ".$e->getMessage());
        }
    }

    /** Sets the company and branch context for the services (stock rows and journals read it), and restores it afterwards. */
    private function withContext(array $org, array $branch, \Closure $fn): mixed
    {
        $companies = app(CompanyContext::class);
        $branches = app(BranchContext::class);
        $prevCompany = $companies->company();
        $prevBranch = $branches->branch();
        $companies->set(Company::withoutGlobalScopes()->findOrFail($org['company_id']));
        $branches->set(Branch::withoutGlobalScopes()->findOrFail($branch['id']));

        try {
            return $fn();
        } finally {
            $companies->set($prevCompany);
            $branches->set($prevBranch);
        }
    }

    private function flow(array $s, array $org, array $branch, Vendor $vendor, $products): void
    {
        $companyGst = (string) DB::table('companies')->where('id', $org['company_id'])->value('gst_number');
        $gstType = substr((string) $vendor->gstin, 0, 2) === substr($companyGst, 0, 2) ? 'cgst_sgst' : 'igst';
        $date = $s['date'];

        $items = [];
        $keyOf = [];
        foreach ($s['lines'] as [$group, $n, $qty]) {
            $p = $products[$group.$n] ?? throw new RuntimeException("{$branch['code']} has no product {$group} {$n}.");
            $rate = round((float) $p->cost_price * (1 + $s['adj'] / 100)); // whole rupees keep every GST amount at 2 decimals
            $keyOf[$p->id] = $group.$n;
            $items[] = ['line_type' => 'stock', 'product_id' => $p->id, 'description' => $p->name, 'quantity' => MineralCatalog::bags($group, $n, $qty), 'rate' => $rate, 'tax_rate' => (float) ($p->gst_rate ?: 18)];
        }

        $po = $this->orders->storeOrder([
            'company_id' => $org['company_id'], 'branch_id' => $branch['id'], 'vendor_id' => $vendor->id,
            'date' => $date, 'delivery_date' => date('Y-m-d', strtotime($date.' +10 days')),
            'notes' => '['.$s['key'].'] '.$s['note'],
            'tax_type' => 'item_wise_tax', 'gst_type' => $gstType, 'discount_type' => 'without_discount',
            self::SKIP_FLAG => true,
            'items' => $items,
        ], $this->tenantId);

        $row = ['po' => $po->purchase_order_number, 'where' => $org['prefix'].' / '.$branch['code'], 'vendor' => $vendor->name,
            'grns' => [], 'bills' => [], 'billTotal' => 0.0, 'paid' => 0.0, 'due' => 0.0, 'poId' => $po->id, 'billIds' => []];

        if (($s['stage'] ?? null) !== 'draft') {
            $this->orders->confirmOrder($po); // the PO has no approved_by / approved_at columns, status only
        }

        $received = []; // purchase_order_item_id => quantity received so far
        foreach ($s['receipts'] as $r) {
            $po->load('items');
            $lines = [];
            foreach ($po->items as $pi) {
                $ordered = (float) $pi->quantity;
                $left = $ordered - ($received[$pi->id] ?? 0.0);
                $qty = isset($r['rest']) ? $left : min($left, max(1.0, round($ordered * $r['frac']))); // whole bags
                if ($qty <= 0) {
                    continue;
                }
                $received[$pi->id] = ($received[$pi->id] ?? 0.0) + $qty;
                $lines[] = [
                    'purchase_order_item_id' => $pi->id, 'product_id' => $pi->product_id, 'received_qty' => $qty,
                    'rejected_qty' => (float) ($r['reject'][$keyOf[$pi->product_id] ?? ''] ?? 0), 'unit_rate' => (float) $pi->rate,
                    'remarks' => isset($r['reject'][$keyOf[$pi->product_id] ?? '']) ? 'Rejected: off-grade lumps, returned to vendor' : null,
                ];
            }

            $grn = $this->grns->storeGrn([
                'purchase_order_id' => $po->id, 'vendor_id' => $vendor->id, 'warehouse_id' => $branch['warehouse_id'],
                'received_date' => $r['date'], 'challan_number' => $r['challan'] ?? null, 'challan_date' => $r['date'], 'vehicle_number' => $r['vehicle'] ?? null,
                'notes' => 'Purchase demo receipt.', 'items' => $lines,
            ], $this->tenantId);
            $grn->load('items');
            $row['grns'][] = $grn->grn_number;

            if (empty($r['bill'])) {
                continue;
            }
            $b = $r['bill'];
            $billItems = [];
            foreach ($grn->items as $gi) {
                $accepted = (float) $gi->accepted_qty;
                $pi = $po->items->firstWhere('id', $gi->purchase_order_item_id);
                if ($accepted <= 0 || ! $pi) {
                    continue;
                }
                $billItems[] = [
                    'product_id' => $gi->product_id, 'quantity' => $accepted, 'unit_price' => (float) $pi->rate, 'tax_rate' => (float) $pi->tax_percent,
                    'purchase_order_item_id' => $pi->id, 'goods_receipt_note_item_id' => $gi->id,
                ];
            }

            $bill = $this->bills->storeBill([
                'bill_date' => $b['date'], 'due_date' => date('Y-m-d', strtotime($b['date'].' +'.$b['days'].' days')),
                'vendor_id' => $vendor->id, 'purchase_order_id' => $po->id, 'goods_receipt_note_id' => $grn->id,
                'vendor_invoice_number' => $b['invoice'], 'tax_type' => 'item_wise_tax', 'gst_type' => $gstType, 'discount_type' => 'without_discount',
                'notes' => 'Purchase demo bill for '.$grn->grn_number.'.', 'items' => $billItems,
            ], $this->tenantId);
            $bill->refresh();
            $this->assertPosted($bill, $s['key']);

            foreach ($b['pay'] as [$payDate, $method, $pct, $ref]) {
                $due = (float) $bill->fresh()->due_amount;
                $amount = $pct >= 100 ? $due : round($due * $pct / 100, 2);
                $payment = $this->payments->recordPayment([
                    'vendor_id' => $vendor->id, 'vendor_bill_id' => $bill->id, 'payment_date' => $payDate, 'amount' => $amount,
                    'payment_method' => $method, 'bank_account_id' => $this->accountIds[$method === 'Cash' ? '1010' : '1020'] ?? null,
                    'reference_number' => $ref, 'notes' => 'Purchase demo payment for '.$bill->bill_number.'.',
                    'auto_apply_advance' => false,
                ], $this->tenantId);
                $this->assertPaymentPosted($payment, $s['key']);
            }

            $row['billIds'][] = $bill->id;
        }

        $this->rows[] = $row;
    }

    private function advance(Vendor $vendor, array $branch, string $date, float $amount, string $method, string $ref): void
    {
        $key = 'MPF-API-ADV';
        if (DB::table('vendor_payments')->where('tenant_id', $this->tenantId)->where('vendor_id', $vendor->id)->where('reference_number', $ref)->exists()) {
            return;
        }

        try {
            DB::transaction(function () use ($vendor, $branch, $date, $amount, $method, $ref, $key) {
                $payment = $this->payments->recordPayment([
                    'vendor_id' => $vendor->id, 'payment_date' => $date, 'amount' => $amount, 'payment_method' => $method,
                    'bank_account_id' => $this->accountIds['1020'] ?? null, 'reference_number' => $ref,
                    'notes' => 'Purchase demo: advance to vendor, no bill yet.',
                ], $this->tenantId);
                $this->assertPaymentPosted($payment, $key);
                $this->rows[] = ['po' => '(advance)', 'where' => 'API / '.$branch['code'], 'vendor' => $vendor->name, 'grns' => [], 'bills' => [],
                    'billTotal' => 0.0, 'paid' => $amount, 'due' => 0.0, 'poId' => null, 'billIds' => [], 'advance' => $payment->payment_number];
            });
        } catch (Throwable $e) {
            $this->failed[] = $key;
            $this->command?->warn("{$key} (advance payment) failed and was rolled back: ".$e->getMessage());
        }
    }

    private function assertPosted(VendorBill $bill, string $key): void
    {
        if ($bill->status === VendorBill::STATUS_ON_HOLD) {
            $this->command?->warn("{$key}: bill {$bill->bill_number} is On Hold (3-way match), so it was not posted to the ledger.");

            return;
        }
        $journal = DB::table('journals')->where('tenant_id', $this->tenantId)->where('reference_type', 'vendor_bill')->where('reference_id', $bill->id)->first();
        if (! $journal) {
            $this->command?->warn("{$key}: no journal was posted for bill {$bill->bill_number} (see Accounting > posting failures).");
        } elseif (abs((float) $journal->total_debit - (float) $journal->total_credit) > 0.005) {
            $this->command?->warn("{$key}: the journal of bill {$bill->bill_number} is not balanced.");
        }
    }

    private function assertPaymentPosted(VendorPayment $payment, string $key): void
    {
        $exists = DB::table('journals')->where('tenant_id', $this->tenantId)->where('reference_type', 'vendor_payment')->where('reference_id', $payment->id)->exists();
        if (! $exists) {
            $this->command?->warn("{$key}: no journal was posted for payment {$payment->payment_number} (see Accounting > posting failures).");
        }
    }

    // ------------------------------------------------------------------ report

    private function report(): void
    {
        $today = date('Y-m-d');
        $table = [];
        foreach ($this->rows as $r) {
            $stage = '-';
            $billNos = [];
            $total = $paid = $due = 0.0;
            if ($r['poId']) {
                $stage = (string) DB::table('purchase_orders')->where('id', $r['poId'])->value('status');
                foreach (DB::table('vendor_bills')->where('purchase_order_id', $r['poId'])->orderBy('id')->get() as $b) {
                    $overdue = (float) $b->due_amount > 0 && $b->due_date < $today ? ', overdue' : '';
                    $billNos[] = $b->bill_number.' ('.$b->status.$overdue.')';
                    $total += (float) $b->grand_total;
                    $paid += (float) $b->paid_amount;
                    $due += (float) $b->due_amount;
                }
            } else {
                $stage = 'Advance '.$r['advance'];
                $paid = $r['paid'];
            }
            $table[] = [
                $r['po'], $r['where'], $r['vendor'], $stage, implode(', ', $r['grns']) ?: '-', implode(', ', $billNos) ?: '-',
                number_format($total, 2), number_format($paid, 2), number_format($due, 2),
            ];
        }

        $this->command?->table(['PO', 'Company / branch', 'Vendor', 'Stage', 'GRN', 'Bill', 'Bill total', 'Paid', 'Due'], $table);
        $this->command?->info(count($this->rows).' purchase documents seeded'.($this->failed ? '; FAILED: '.implode(', ', $this->failed) : '').'.');
    }

    // ------------------------------------------------------------------ purge

    /**
     * Removes everything this seeder made, in both mineral companies: non-inter-company purchase orders and their goods receipts, the
     * stock they put in (stock_transactions 'Purchase Receipt' and the matching product_warehouse_stocks quantity), vendor bills and
     * payments with allocations, their journals (+ entries, bill-wise allocations / references) and posting failures, and the demo
     * vendors (e-mail *@mineral-demo.test, not self-company). Raw deletes in FK-safe order, inside one transaction.
     * Not covered: purchase returns, landed cost vouchers and bank-statement matches made by hand on these documents.
     */
    public static function purge(int $tenantId): void
    {
        $companyIds = DB::table('companies')->where('tenant_id', $tenantId)
            ->whereIn('company_name', array_map(fn ($d) => $d['company']['company_name'], MineralOrg::COMPANIES))->pluck('id')->all();
        if (! $companyIds) {
            return;
        }

        DB::transaction(function () use ($tenantId, $companyIds) {
            $vendorIds = DB::table('vendors')->where('tenant_id', $tenantId)->whereIn('company_id', $companyIds)
                ->where('is_self_company', 0)->where('email', 'like', '%mineral-demo.test')->pluck('id')->all();
            $poIds = DB::table('purchase_orders')->where('tenant_id', $tenantId)->whereIn('company_id', $companyIds)
                ->where(fn ($q) => $q->where('is_inter_company', 0)->orWhereNull('is_inter_company'))->pluck('id')->all();
            $grnIds = DB::table('goods_receipt_notes')->where('tenant_id', $tenantId)
                ->where(fn ($q) => $q->whereIn('purchase_order_id', $poIds)->orWhereIn('vendor_id', $vendorIds))->pluck('id')->all();
            $billIds = DB::table('vendor_bills')->where('tenant_id', $tenantId)
                ->where(fn ($q) => $q->whereIn('purchase_order_id', $poIds)->orWhereIn('goods_receipt_note_id', $grnIds)->orWhereIn('vendor_id', $vendorIds))->pluck('id')->all();
            $paymentIds = DB::table('vendor_payments')->where('tenant_id', $tenantId)
                ->where(fn ($q) => $q->whereIn('vendor_id', $vendorIds)->orWhereIn('purchase_order_id', $poIds)
                    ->orWhereIn('id', DB::table('vendor_payment_allocations')->whereIn('vendor_bill_id', $billIds)->select('vendor_payment_id')))->pluck('id')->all();

            // Journals (a bill, a payment, an advance settlement), their entries and the bill-wise register rows.
            $journalIds = DB::table('journals')->where('tenant_id', $tenantId)->where(function ($q) use ($billIds, $paymentIds) {
                $q->where(fn ($w) => $w->where('reference_type', 'vendor_bill')->whereIn('reference_id', $billIds))
                    ->orWhere(fn ($w) => $w->where('reference_type', 'vendor_payment')->whereIn('reference_id', $paymentIds))
                    ->orWhere(fn ($w) => $w->where('reference_type', 'vendor_bill_advance_settlement')->whereIn('reference_id', $billIds));
            })->pluck('id')->all();
            $journalIds = array_values(array_unique(array_merge($journalIds, DB::table('journals')->whereIn('reversed_journal_id', $journalIds)->pluck('id')->all())));
            foreach (array_chunk($journalIds, 500) as $chunk) {
                $entryIds = DB::table('journal_entries')->whereIn('journal_id', $chunk)->pluck('id')->all();
                foreach (array_chunk($entryIds, 500) as $entries) {
                    DB::table('bill_allocations')->whereIn('journal_entry_id', $entries)->delete();
                }
                DB::table('journals')->whereIn('id', $chunk)->update(['reversed_journal_id' => null]);
                DB::table('journal_entries')->whereIn('journal_id', $chunk)->delete();
                DB::table('journals')->whereIn('id', $chunk)->delete();
            }
            DB::table('bill_references')->where('tenant_id', $tenantId)->where('source_type', 'vendor_bill')->whereIn('source_id', $billIds)->delete();

            DB::table('accounting_posting_failures')->where('tenant_id', $tenantId)->where(function ($q) use ($billIds, $paymentIds) {
                $q->where(fn ($w) => $w->where('model_class', VendorBill::class)->whereIn('model_id', $billIds))
                    ->orWhere(fn ($w) => $w->where('model_class', VendorPayment::class)->whereIn('model_id', $paymentIds));
            })->delete();

            // Payments, then bills.
            DB::table('vendor_payment_allocations')->where(fn ($q) => $q->whereIn('vendor_payment_id', $paymentIds)->orWhereIn('vendor_bill_id', $billIds))->delete();
            DB::table('vendor_payments')->whereIn('id', $paymentIds)->delete();
            DB::table('vendor_bill_items')->whereIn('vendor_bill_id', $billIds)->delete();
            DB::table('vendor_bills')->whereIn('id', $billIds)->delete();

            // Stock the receipts put in: take the quantity back off the warehouse totals, then remove the ledger rows.
            $inflows = DB::table('stock_transactions')->where('tenant_id', $tenantId)->where('reference_type', 'Purchase Receipt')
                ->where('type', 'IN')->whereIn('reference_id', $grnIds)->get(['product_id', 'warehouse_id', 'quantity']);
            foreach ($inflows as $t) {
                $qty = (float) $t->quantity;
                DB::table('product_warehouse_stocks')->where('tenant_id', $tenantId)->where('product_id', $t->product_id)->where('warehouse_id', $t->warehouse_id)
                    ->update(['quantity' => DB::raw("GREATEST(quantity - {$qty}, 0)"), 'available_qty' => DB::raw("GREATEST(available_qty - {$qty}, 0)")]);
            }
            DB::table('stock_transactions')->where('tenant_id', $tenantId)->where('reference_type', 'Purchase Receipt')->whereIn('reference_id', $grnIds)->delete();

            DB::table('goods_receipt_note_items')->whereIn('goods_receipt_note_id', $grnIds)->delete();
            DB::table('goods_receipt_notes')->whereIn('id', $grnIds)->delete();

            if (Schema::hasTable('purchase_advance_payments')) {
                DB::table('purchase_advance_payments')->where('tenant_id', $tenantId)->where(fn ($q) => $q->whereIn('purchase_order_id', $poIds)->orWhereIn('vendor_id', $vendorIds))->delete();
            }
            DB::table('purchase_order_items')->whereIn('purchase_order_id', $poIds)->delete();
            DB::table('purchase_orders')->whereIn('id', $poIds)->delete();

            // Vendors last; one still referenced by something else (a manual return, say) is left in place.
            foreach ($vendorIds as $vendorId) {
                try {
                    DB::table('vendors')->where('id', $vendorId)->delete();
                } catch (QueryException) {
                    // still in use
                }
            }
        });
    }
}
