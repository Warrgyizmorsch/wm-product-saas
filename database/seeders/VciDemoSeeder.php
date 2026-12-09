<?php

namespace Database\Seeders;

use App\Core\Tenant\TenantRunner;
use App\Domains\Accounting\Models\Journal;
use App\Domains\HRMS\Models\Branch;
use App\Domains\HRMS\Models\Company;
use App\Domains\Production\Services\QualityInspectionService;
use App\Domains\Purchase\Services\ThreeWayMatchSettings;
use App\Domains\Purchase\Services\VendorBillService;
use App\Domains\Production\Services\QualityPlanService;
use App\Domains\Weighbridge\Services\WeighbridgeService;
use App\Domains\Sales\Events\CustomerPaymentReceived;
use App\Domains\Sales\Models\CustomerPayment;
use App\Models\Access\Permission;
use App\Models\Access\Role;
use App\Models\Access\RolePermission;
use App\Models\Access\UserRole;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * VciDemoSeeder: the VCI Chemicals demo (scenario S1, run CT-2610-01, Oct 2026).
 *
 * WIPES THE WHOLE DATABASE (every table except `migrations`) and rebuilds it for one tenant:
 *
 *   Part 1 (this file)  permission names, tenant, company, branch, tenant_owner + 12 VCI roles, 13 users. Nothing else.
 *   Next parts          are added below as new private methods and called from run().
 *
 * Run:  php artisan db:seed --class=VciDemoSeeder
 * Local / testing only. Take a mysqldump first if anything in the DB matters.
 *
 * Logins: every user's password is `password`.
 */
class VciDemoSeeder extends Seeder
{
    private const TENANT_SLUG = 'vci';
    private const PASSWORD = 'password';

    /**
     * Quotation approval by discount (PDF 4.1): up to 1% sales executive (base role), above 1% up to 3% sales head, above 3% director.
     * Stored in the tenant settings as `quotation_approval_matrix` (read by QuotationApprovalService). Lowest tier first.
     */
    private const APPROVAL_MATRIX = [
        ['max_percent' => 1, 'role' => 'vci_sales_executive'],
        ['max_percent' => 3, 'role' => 'vci_sales_head'],
        ['max_percent' => null, 'role' => 'vci_director'],
    ];

    /**
     * Purchase order approval by value before GST (PDF 5.1): up to 25 lakh purchase manager (the Purchase Head role), up to 1 Cr plant head,
     * above 1 Cr CFO. Stored in the tenant settings as `purchase_order_approval_matrix` (read by PurchaseOrderApprovalService). Lowest tier first.
     */
    private const PO_APPROVAL_MATRIX = [
        ['max_amount' => 2500000, 'role' => 'vci_purchase_head'],
        ['max_amount' => 10000000, 'role' => 'vci_plant_head'],
        ['max_amount' => null, 'role' => 'vci_cfo'],
    ];

    /**
     * Permission names this demo uses (CRM, Sales, Purchase, GRN, Inventory, Production, Accounting, audit, access, tenant, dashboard).
     * Written here on purpose: no old seeder runs. module = first segment, action = last, entity = the middle segments
     * joined by `_` (or the module when there are none).
     */
    private const PERMISSIONS = [
        'access.permissions.manage', 'access.roles.manage', 'access.users.manage', 'accounting.approvals.configure',
        'accounting.bank_reconciliation.complete', 'accounting.bank_reconciliation.create',
        'accounting.bank_reconciliation.view', 'accounting.budgets.approve', 'accounting.budgets.create',
        'accounting.budgets.delete', 'accounting.budgets.update', 'accounting.budgets.view',
        'accounting.chart_of_accounts.create', 'accounting.chart_of_accounts.delete',
        'accounting.chart_of_accounts.update', 'accounting.chart_of_accounts.view', 'accounting.cost_centers.create',
        'accounting.cost_centers.delete', 'accounting.cost_centers.update', 'accounting.cost_centers.view',
        'accounting.exchange_rates.create', 'accounting.exchange_rates.delete', 'accounting.exchange_rates.update',
        'accounting.exchange_rates.view', 'accounting.fiscal_years.close', 'accounting.fiscal_years.create',
        'accounting.fiscal_years.reopen', 'accounting.fiscal_years.view', 'accounting.gst_returns.file',
        'accounting.gst_returns.view', 'accounting.integrations.manage', 'accounting.integrations.resolve',
        'accounting.integrations.sync', 'accounting.integrations.view', 'accounting.journals.approve',
        'accounting.journals.post', 'accounting.journals.reverse', 'accounting.journals.view',
        'accounting.ledger_groups.create', 'accounting.ledger_groups.delete', 'accounting.ledger_groups.update',
        'accounting.ledger_groups.view', 'accounting.periods.manage', 'accounting.periods.reopen',
        'accounting.periods.view', 'accounting.reports.view', 'accounting.tax_rates.create',
        'accounting.tax_rates.delete', 'accounting.tax_rates.update', 'accounting.tax_rates.view',
        'accounting.tds.challans.create', 'accounting.tds.configure', 'accounting.tds.returns.export',
        'accounting.tds.returns.view', 'accounting.tds.view', 'accounting.vouchers.contra.post',
        'accounting.vouchers.contra.reverse', 'accounting.vouchers.contra.view',
        'accounting.vouchers.credit_note.post', 'accounting.vouchers.credit_note.reverse',
        'accounting.vouchers.credit_note.view', 'accounting.vouchers.debit_note.post',
        'accounting.vouchers.debit_note.reverse', 'accounting.vouchers.debit_note.view',
        'accounting.vouchers.payment.post', 'accounting.vouchers.payment.reverse',
        'accounting.vouchers.payment.view', 'accounting.vouchers.purchase.post',
        'accounting.vouchers.purchase.reverse', 'accounting.vouchers.purchase.view',
        'accounting.vouchers.receipt.post', 'accounting.vouchers.receipt.reverse',
        'accounting.vouchers.receipt.view', 'accounting.vouchers.sales.post', 'accounting.vouchers.sales.reverse',
        'accounting.vouchers.sales.view', 'audit.logs.view', 'crm.customers.create', 'crm.customers.delete',
        'crm.customers.update', 'crm.customers.view', 'crm.deals.create', 'crm.deals.delete', 'crm.deals.update',
        'crm.deals.view', 'crm.leads.create', 'crm.leads.delete', 'crm.leads.update', 'crm.leads.view',
        'crm.masters.manage', 'crm.quotations.approve', 'crm.quotations.create', 'crm.quotations.delete',
        'crm.quotations.update', 'crm.quotations.view', 'crm.settings.manage', 'crm.webforms.manage',
        'dashboard.tenant.manage', 'grns.approve', 'grns.create', 'grns.delete', 'grns.update', 'grns.view',
        'inventory.adjustments.create', 'inventory.adjustments.manage', 'inventory.adjustments.view',
        'inventory.barcodes.manage', 'inventory.batches.manage', 'inventory.batches.view',
        'inventory.dispatches.create', 'inventory.dispatches.view', 'inventory.material_requirements.cancel',
        'inventory.material_requirements.create', 'inventory.material_requirements.ship',
        'inventory.material_requirements.view', 'inventory.products.create', 'inventory.products.delete',
        'inventory.products.update', 'inventory.products.view', 'inventory.reports.view',
        'inventory.market_prices.approve', 'inventory.market_prices.manage', 'inventory.market_prices.view',
        'inventory.reservations.manage', 'inventory.reservations.view', 'inventory.serials.manage',
        'inventory.serials.view', 'inventory.transactions.view', 'inventory.transfers.create',
        'inventory.transfers.manage', 'inventory.transfers.view', 'inventory.uoms.manage',
        'inventory.warehouses.manage', 'production.bom.approve', 'production.bom.create', 'production.bom.update',
        'production.cost_adjustment.create', 'production.cost_adjustment.update', 'production.intelligence.view',
        'production.machine.manage', 'production.mes.execute', 'production.mes.override_readiness',
        'production.order.cancel', 'production.order.create', 'production.order.update',
        'production.planning.approve', 'production.planning.cancel', 'production.planning.create',
        'production.planning.update', 'production.quality.approve', 'production.quality.manage',
        'production.routing.approve', 'production.routing.cancel', 'production.routing.create',
        'production.routing.update', 'production.schedule.manage', 'production.work_center.manage',
        'purchase.advances.create', 'purchase.advances.view', 'purchase.approvals.manage', 'purchase.bills.create',
        'purchase.bills.edit', 'purchase.bills.match_configure', 'purchase.bills.release_hold',
        'purchase.bills.view', 'purchase.landed_costs.create', 'purchase.landed_costs.delete',
        'purchase.landed_costs.post', 'purchase.landed_costs.view', 'purchase.orders.approve',
        'purchase.orders.create', 'purchase.orders.delete', 'purchase.orders.edit', 'purchase.orders.view',
        'purchase.payments.create', 'purchase.payments.delete', 'purchase.payments.edit', 'purchase.payments.view',
        'purchase.requisitions.approve', 'purchase.requisitions.create', 'purchase.requisitions.delete',
        'purchase.requisitions.edit', 'purchase.requisitions.view', 'purchase.returns.approve',
        'purchase.returns.create', 'purchase.returns.view', 'purchase.rfqs.create', 'purchase.rfqs.delete',
        'purchase.rfqs.edit', 'purchase.rfqs.view', 'purchase.vendors.create', 'purchase.vendors.edit',
        'purchase.vendors.view', 'sales.dispatches.create', 'sales.dispatches.view', 'sales.invoices.create',
        'sales.invoices.send', 'sales.invoices.view', 'sales.material_requirements.cancel',
        'sales.material_requirements.create', 'sales.material_requirements.ship', 'sales.material_requirements.view',
        'sales.orders.cancel', 'sales.orders.confirm', 'sales.orders.create', 'sales.orders.delete',
        'sales.orders.update', 'sales.orders.view', 'sales.payments.create', 'sales.payments.view',
        'sales.returns.complete', 'sales.returns.create', 'sales.returns.view', 'tenant.settings.manage',
        'tenant.subscription.manage',
        'weighbridge.returns.manage', 'weighbridge.tickets.approve', 'weighbridge.tickets.create',
        'weighbridge.tickets.inspect', 'weighbridge.tickets.view',
    ];

    /**
     * The 12 roles of PDF section 3.8, plus Sales Head and Director (user decision 2026-12-09, for the quotation discount matrix of PDF 4.1). Permissions are glob patterns over permission names (fnmatch), granted at tenant scope.
     * "Must not" items are simply not granted. Approval amount limits (25 lakh / 1 Cr) are NOT here: handled in code later.
     *
     * @return array<string, array{name: string, email: string, user: string, permissions: list<string>}>
     */
    private function roleDefinitions(): array
    {
        return [
            'vci_weighbridge_operator' => [
                'name' => 'Weighbridge Operator', 'email' => 'weighbridge@example.com', 'user' => 'Weighbridge Operator',
                // Weighbridge module (tracker 18). Can create a ticket and send a rejected tanker back. Must not: edit a saved ticket (no such screen), post GRN (no grns.*).
                'permissions' => ['weighbridge.tickets.view', 'weighbridge.tickets.create', 'weighbridge.returns.manage', 'inventory.transactions.view'],
            ],
            'vci_receipt_clerk' => [
                'name' => 'Receipt Clerk', 'email' => 'receipt.clerk@example.com', 'user' => 'Receipt Clerk',
                // Can post GRN. Must not: create PO, approve invoice.
                'permissions' => ['grns.create', 'grns.view', 'purchase.orders.view', 'inventory.products.view', 'weighbridge.tickets.view'],
            ],
            'vci_purchase_head' => [
                'name' => 'Purchase Head', 'email' => 'purchase.head@example.com', 'user' => 'Purchase Head',
                // Can PR, PO. Must not: post GRN, release payment.
                'permissions' => [
                    'purchase.requisitions.create', 'purchase.requisitions.edit', 'purchase.requisitions.approve', 'purchase.requisitions.view',
                    'purchase.orders.create', 'purchase.orders.edit', 'purchase.orders.approve', 'purchase.orders.view',
                    'purchase.rfqs.*', 'purchase.vendors.view', 'purchase.vendors.edit', 'grns.view', 'inventory.products.view',
                ],
            ],
            'vci_qc_analyst' => [
                'name' => 'QC Analyst', 'email' => 'qc.analyst@example.com', 'user' => 'QC Analyst',
                // Can enter results. Must not: release stock / usage decision.
                'permissions' => ['production.quality.manage', 'inventory.batches.view', 'weighbridge.tickets.view', 'weighbridge.tickets.inspect'],
            ],
            'vci_qc_head' => [
                'name' => 'QC Head', 'email' => 'qc.head@example.com', 'user' => 'QC Head',
                // Can usage decision, release. Must not: change specification master (BOM / routing).
                'permissions' => ['production.quality.manage', 'production.quality.approve', 'inventory.batches.view', 'inventory.batches.manage', 'weighbridge.tickets.view', 'weighbridge.tickets.inspect', 'weighbridge.tickets.approve'],
            ],
            'vci_production_supervisor' => [
                'name' => 'Production Supervisor', 'email' => 'prod.supervisor@example.com', 'user' => 'Production Supervisor',
                // Can confirm production. Must not: release stock, change standards (BOM / routing).
                'permissions' => ['production.mes.execute', 'production.order.update', 'production.schedule.manage', 'inventory.reservations.view', 'inventory.products.view'],
            ],
            'vci_sales_executive' => [
                'name' => 'Sales Executive', 'email' => 'sales.exec@example.com', 'user' => 'Sales Executive',
                // Can enquiry, quotation, SO. Must not: change credit limit (customer update).
                // crm.quotations.approve: the base role of the discount matrix (up to 1%), see APPROVAL_MATRIX.
                'permissions' => [
                    'crm.leads.*', 'crm.quotations.create', 'crm.quotations.update', 'crm.quotations.view', 'crm.quotations.approve',
                    'crm.customers.create', 'crm.customers.view',
                    'sales.orders.create', 'sales.orders.update', 'sales.orders.view', 'inventory.products.view',
                ],
            ],
            'vci_sales_head' => [
                'name' => 'Sales Head', 'email' => 'sales.head@example.com', 'user' => 'Sales Head',
                // Not one of the 12 roles of PDF 3.8: added for the quotation discount matrix (above 1% up to 3%, PDF 4.1).
                'permissions' => [
                    'crm.leads.*', 'crm.deals.*', 'crm.quotations.*', 'crm.customers.view',
                    'sales.orders.create', 'sales.orders.update', 'sales.orders.view', 'inventory.products.view',
                    'inventory.market_prices.view', 'inventory.market_prices.manage', // enters the weekly market price; the Director approves it
                ],
            ],
            'vci_director' => [
                'name' => 'Director', 'email' => 'director@example.com', 'user' => 'Director',
                // Not one of the 12 roles of PDF 3.8: added for the quotation discount matrix (above 3%, PDF 4.1).
                'permissions' => [
                    'crm.leads.view', 'crm.deals.view', 'crm.quotations.view', 'crm.quotations.approve', 'crm.customers.view',
                    'sales.*.view', 'inventory.products.view',
                    'inventory.market_prices.view', 'inventory.market_prices.approve', // the managing director approves the weekly market price (PDF red note)
                ],
            ],
            'vci_credit_controller' => [
                'name' => 'Credit Controller', 'email' => 'credit.controller@example.com', 'user' => 'Credit Controller',
                // Can set limit, release block. Must not: create SO.
                'permissions' => ['crm.customers.update', 'crm.customers.view', 'sales.orders.view', 'sales.invoices.view'],
            ],
            'vci_accountant' => [
                'name' => 'Accountant', 'email' => 'accountant@example.com', 'user' => 'Accountant',
                // Can invoices, payments. Must not: create vendor master.
                'permissions' => [
                    'sales.invoices.*', 'sales.payments.*', 'sales.orders.view',
                    'purchase.bills.*', 'purchase.payments.create', 'purchase.payments.view', 'purchase.vendors.view',
                    'accounting.vouchers.*.post', 'accounting.vouchers.*.view', 'accounting.journals.post', 'accounting.journals.view',
                    'accounting.reports.view', 'accounting.chart_of_accounts.view', 'inventory.products.view',
                ],
            ],
            'vci_master_data_admin' => [
                'name' => 'Master Data Admin', 'email' => 'master.data@example.com', 'user' => 'Master Data Admin',
                // Can vendor master. Must not: approve own bank-detail change (dual approval not built yet).
                'permissions' => [
                    'purchase.vendors.create', 'purchase.vendors.edit', 'purchase.vendors.view',
                    'inventory.products.*', 'inventory.uoms.manage', 'inventory.warehouses.manage', 'crm.customers.view',
                ],
            ],
            'vci_plant_head' => [
                'name' => 'Plant Head', 'email' => 'plant.head@example.com', 'user' => 'Plant Head',
                // Can approvals (up to 1 Cr: limit handled in code). Must not: close period.
                'permissions' => [
                    '*.approve', 'purchase.*.view', 'sales.*.view', 'crm.*.view', 'inventory.*.view',
                    'accounting.reports.view', 'accounting.periods.view',
                ],
            ],
            'vci_cfo' => [
                'name' => 'CFO', 'email' => 'cfo@example.com', 'user' => 'CFO',
                // Can approvals above 1 Cr, period close. Must not: create vendor master.
                'permissions' => [
                    '*.approve', 'purchase.*.view', 'sales.*.view', 'crm.*.view', 'inventory.*.view',
                    'accounting.reports.view', 'accounting.periods.*', 'accounting.fiscal_years.*', 'audit.logs.view',
                ],
            ],
        ];
    }

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->command?->error('VciDemoSeeder wipes the whole database and only runs in the local / testing environment.');

            return;
        }

        // No old seeder and no TenantProvisioner runs: only what is written in this file exists afterwards.
        $this->wipeEverything();
        $this->createPermissions();
        $this->createCurrencies();

        $tenant = $this->createTenant();

        app(TenantRunner::class)->run($tenant, function () use ($tenant): void {
            [$company, $branch] = $this->createOrganisation($tenant);
            $this->createUsersAndRoles($tenant, $company, $branch);
            $this->createBaseMasters($tenant, $company, $branch);
            $this->createPaymentTerms($tenant, $company, $branch);
            $this->createCostCentresAndGl($tenant, $company, $branch);
            $this->createPartners($tenant, $company, $branch);
            $this->createShifts($tenant, $company);
            $this->createUoms($tenant, $company, $branch);
            $this->createItems($tenant, $company, $branch);
            $this->createWarehouses($tenant, $company, $branch);
            $this->createTanks($tenant, $company, $branch);
            $this->createLeads($tenant, $company, $branch);
            $this->createEnquiryDealAndQuotation($tenant, $company, $branch);
            $this->createSampleRequestDeal($tenant, $company, $branch);
            $this->createSalesOrdersAndAdvances($tenant, $company, $branch);
            $this->createDealsForConvertedLeads($tenant, $company, $branch);
            $this->createDealSamples($tenant, $company, $branch);
            $this->createPurchaseOrders($tenant, $company, $branch);
            $this->createQualityPlans($tenant);
            $this->createMachines($tenant);
            $this->createChemicalStock($tenant);
            $this->createRouting($tenant);
            $this->createJointBom($tenant);
            $this->createReceipts($tenant);
            $this->createMaintenance($tenant);
            $this->createDcs($tenant);
            $this->createMarketPrices($tenant);
            $this->createProductionRun($tenant);
            $this->createLabQc($tenant);
            $this->createDispatches($tenant);
            // rows the services made without a company or branch (no request in a seeder) are invisible on the screens
            (new VciStampPlantScopeSeeder())->stamp((int) $tenant->id, (int) $company->id, (int) $branch->id);
            $this->fillReportGapsAndGenerateOctoberReports($tenant, $company);
        });

        $this->command?->info('VciDemoSeeder done. Login: admin@example.com / password (13 users, all password "password").');
    }

    /**
     * `currencies` is global ISO reference data (a migration fills it, the wipe empties it). PDF 3.1: INR base, USD for export.
     * The base currency itself is companies.currency (set in createOrganisation). Exchange rates: none yet (see exchange_rates).
     */
    private function createCurrencies(): void
    {
        $now = now();
        foreach ([['INR', 'Indian Rupee', '₹'], ['USD', 'US Dollar', '$']] as [$code, $name, $symbol]) {
            DB::table('currencies')->insert([
                'code' => $code, 'name' => $name, 'symbol' => $symbol, 'decimals' => 2,
                'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    /**
     * Base masters the app needs to work, written out here (migrations used to seed them and the wipe removed them):
     * CRM statuses, TDS 194C + 194Q, GST 5% / 18%, fiscal year Apr 2026 - Mar 2027 with 12 periods, forex and fixed-asset
     * accounts, and one USD->INR rate. Ledger links of tax rates / TDS sections stay empty until the GL part loads the accounts.
     */
    private function createBaseMasters(Tenant $tenant, Company $company, Branch $branch): void
    {
        $now = now();
        $scope = ['tenant_id' => $tenant->id, 'company_id' => $company->id, 'branch_id' => $branch->id];
        $stamp = ['created_at' => $now, 'updated_at' => $now];

        // CRM statuses
        // The app's 5 protected statuses (LeadStatus::PROTECTED_STATUSES) + the 2 words of the PDF 4.1 the app has no status for (Converted, Open).
        // No "Duplicate" status: the app already has its own Duplicates tab (leads sharing GSTIN, email or phone), LD-008 is flagged by that.
        $leadStatuses = [
            ['New', 'bg-primary', true], ['Open', 'bg-secondary', false], ['Qualified', 'bg-teal', true], ['Dealing', 'bg-info', true],
            ['Converted', 'bg-success', false], ['Won', 'bg-success', true], ['Lost', 'bg-danger', true],
        ];
        foreach ($leadStatuses as $i => [$name, $color, $protected]) {
            DB::table('lead_statuses')->insert($scope + $stamp + ['name' => $name, 'sort_order' => $i + 1, 'color' => $color, 'is_protected' => $protected, 'is_active' => true]);
        }
        $dealStatuses = [
            ['Qualification', 'bg-primary', 10, false], ['Needs Analysis', 'bg-info', 30, false], ['Proposal', 'bg-warning', 60, false],
            ['Negotiation', 'bg-dark', 80, false], ['Won', 'bg-success', 100, true], ['Lost', 'bg-danger', 0, true],
        ];
        foreach ($dealStatuses as $i => [$name, $color, $probability, $protected]) {
            DB::table('deal_statuses')->insert($scope + $stamp + ['name' => $name, 'sort_order' => $i + 1, 'color' => $color, 'probability' => $probability, 'is_protected' => $protected, 'is_active' => true]);
        }

        // TDS sections (PDF 3.7: 194Q goods 0.1%, 194C freight 1%)
        DB::table('tds_sections')->insert([
            ['tenant_id' => $tenant->id, 'code' => '194C', 'name' => 'Contractors', 'nature_of_payment' => 'Payment to contractors / sub-contractors (freight)',
                'rate_individual' => 1, 'rate_other' => 2, 'rate_no_pan' => 20, 'single_threshold' => 30000, 'aggregate_threshold' => 100000,
                'threshold_period' => 'annual', 'deduct_on_excess_only' => false, 'is_active' => true] + $stamp,
            ['tenant_id' => $tenant->id, 'code' => '194Q', 'name' => 'Purchase of goods', 'nature_of_payment' => 'Purchase of goods above Rs 50 lakh a year',
                'rate_individual' => 0.1, 'rate_other' => 0.1, 'rate_no_pan' => 20, 'single_threshold' => null, 'aggregate_threshold' => 5000000,
                // PDF 3.7: "threshold assumed crossed", and STA-04 taxes the whole basic value (V-01 11,200,000 gives 11,200), so once the
                // 50 lakh limit is crossed the whole bill is taxed, not only the excess (tracker item 22).
                'threshold_period' => 'annual', 'deduct_on_excess_only' => false, 'is_active' => true] + $stamp,
        ]);

        // GST rates (PDF 3.7: 18% goods, 5% freight reverse charge)
        foreach ([5, 18] as $rate) {
            DB::table('accounting_tax_rates')->insert($scope + $stamp + ['name' => "GST {$rate}%", 'type' => 'gst', 'rate' => $rate, 'is_compound' => false, 'is_active' => true]);
        }

        // Fiscal year (India: 1 Apr - 31 Mar) + monthly periods
        $fyId = DB::table('accounting_fiscal_years')->insertGetId($scope + $stamp + [
            'name' => 'FY 2026-2027', 'start_date' => '2026-04-01', 'end_date' => '2027-03-31', 'status' => 'open',
        ]);
        for ($m = 0; $m < 12; $m++) {
            $start = \Illuminate\Support\Carbon::create(2026, 4, 1)->addMonthsNoOverflow($m);
            DB::table('accounting_periods')->insert($scope + $stamp + [
                'fiscal_year_id' => $fyId, 'name' => $start->format('F Y'),
                'start_date' => $start->toDateString(), 'end_date' => $start->copy()->endOfMonth()->toDateString(), 'status' => 'open',
            ]);
        }

        // Forex + fixed-asset accounts (code, system_key, name, type, subtype, normal balance)
        $accounts = [
            ['1500', 'fixed_assets', 'Fixed Assets', 'asset', 'fixed_asset', 'debit'],
            ['1510', 'accumulated_depreciation', 'Accumulated Depreciation', 'asset', 'fixed_asset', 'credit'],
            ['3200', 'revaluation_reserve', 'Revaluation Reserve', 'equity', 'reserves_surplus', 'credit'],
            ['4930', 'foreign_exchange_gain', 'Foreign Exchange Gain', 'income', 'indirect_income', 'credit'],
            ['4940', 'gain_on_sale_of_fixed_assets', 'Gain on Sale of Fixed Assets', 'income', 'indirect_income', 'credit'],
            ['5400', 'depreciation_expense', 'Depreciation Expense', 'expense', 'indirect_expense', 'debit'],
            ['5740', 'foreign_exchange_loss', 'Foreign Exchange Loss', 'expense', 'indirect_expense', 'debit'],
            ['5910', 'loss_on_sale_of_fixed_assets', 'Loss on Sale of Fixed Assets', 'expense', 'indirect_expense', 'debit'],
            ['5920', 'impairment_loss', 'Impairment Loss', 'expense', 'indirect_expense', 'debit'],
        ];
        $headers = $this->createAccountHeaders($scope + $stamp);
        foreach ($accounts as [$code, $key, $name, $type, $subtype, $balance]) {
            DB::table('chart_of_accounts')->insert($scope + $stamp + [
                'parent_id' => $headers[$type],
                'code' => $code, 'system_key' => $key, 'name' => $name, 'type' => $type, 'subtype' => $subtype,
                'normal_balance' => $balance, 'is_system' => true, 'is_active' => true,
            ]);
        }

        // Exchange rate kept as an option only: 1 USD = 100 INR (tenant-wide, effective from the fiscal year start)
        DB::table('exchange_rates')->insert($stamp + [
            'tenant_id' => $tenant->id, 'from_currency' => 'USD', 'to_currency' => 'INR', 'rate' => 100,
            'effective_date' => '2026-04-01', 'source' => 'manual',
        ]);
    }

    /**
     * PDF 3.1: 8 cost centres and the key GL accounts. GL codes are the PDF's 6 digits cut to 4: first two digits + last two
     * (110010 -> 1110, 130020 -> 1320, 520070 -> 5270), which keeps every code unique. Ranges in the PDF are spelled out
     * (140010-30 = CGST/SGST/IGST, 520010-70 = the 7 named expense heads).
     * System keys are set on the accounts the app posts to by key; the tax rates and TDS sections are linked to their ledgers.
     */
    private function createCostCentresAndGl(Tenant $tenant, Company $company, Branch $branch): void
    {
        $now = now();
        $scope = ['tenant_id' => $tenant->id, 'company_id' => $company->id, 'branch_id' => $branch->id];
        $stamp = ['created_at' => $now, 'updated_at' => $now];

        $costCentres = [
            'CC-100' => 'Receiving and tank farm', 'CC-200' => 'Distillation', 'CC-300' => 'Utilities (steam, power, cooling)',
            'CC-400' => 'QC laboratory', 'CC-500' => 'Maintenance', 'CC-600' => 'Dispatch and weighbridge',
            'CC-700' => 'Administration', 'CC-800' => 'Head Office',
        ];
        foreach ($costCentres as $code => $name) {
            DB::table('cost_centers')->insert($scope + $stamp + ['code' => $code, 'name' => $name, 'is_active' => true]);
        }

        // code, name, type, subtype, normal balance, system_key, flags (bank / bill-wise)
        $A = ['asset', 'current_asset', 'debit'];
        $TAXA = ['asset', 'duties_taxes', 'debit'];
        $L = ['liability', 'current_liability', 'credit'];
        $TAXL = ['liability', 'duties_taxes', 'credit'];
        $I = ['income', 'direct_income', 'credit'];
        $X = ['expense', 'operating_expense', 'debit'];
        $accounts = [
            ['1110', 'Bank, main account', $A, 'bank_account', 'bank'],
            ['1210', 'Trade receivables', $A, 'accounts_receivable', 'bill'],
            ['1310', 'Inventory, raw material', $A, 'inventory'],
            ['1320', 'Inventory, WIP', $A, 'work_in_progress'],
            ['1330', 'Inventory, finished goods', $A],
            ['1340', 'Stores and spares', $A],
            ['1410', 'GST input CGST', $TAXA, 'input_cgst'],
            ['1420', 'GST input SGST', $TAXA, 'input_sgst'],
            ['1430', 'GST input IGST', $TAXA, 'input_igst'],
            ['2110', 'Trade payables', $L, 'accounts_payable', 'bill'],
            ['2120', 'GR/IR clearing', $L],
            ['2130', 'Freight payable', $L, null, 'bill'], // bill-wise: the transporter's freight bill is kept bill by bill (tracker 21)
            // Not in the PDF chart (tracker 27): the maintenance work order journal looks these two up by system key.
            ['2150', 'Creditors for expenses', $L, 'creditors_for_expenses'],
            ['2160', 'Outstanding expenses', $L, 'outstanding_expenses'],
            ['2140', 'Customer advances', $L, 'advance_from_customers', 'bill'],
            ['2210', 'GST output CGST', $TAXL, 'output_cgst'],
            ['2220', 'GST output SGST', $TAXL, 'output_sgst'],
            ['2230', 'GST output IGST', $TAXL, 'output_igst'],
            ['2240', 'TDS payable', $TAXL, 'tds_payable'],
            ['2250', 'GST reverse-charge payable', $TAXL],
            ['4110', 'Sales, domestic', $I, 'sales_revenue'],
            ['4120', 'Sales, export', $I],
            ['4130', 'Job-work income', $I],
            ['5110', 'Cost of goods sold', ['expense', 'cogs', 'debit'], 'cost_of_goods_sold'],
            ['5120', 'Abnormal process loss', $X],
            ['5130', 'Conversion cost absorbed (credit)', ['expense', 'operating_expense', 'credit']],
            ['5210', 'Fuel', $X],
            ['5220', 'Power', $X],
            ['5230', 'Labour', $X],
            ['5240', 'Chemicals', $X],
            ['5250', 'Repairs and maintenance', $X, 'repairs_and_maintenance'], // system key: the maintenance work order journal debits it (tracker 27)
            ['5260', 'Depreciation', $X],
            ['5270', 'Lab and miscellaneous', $X],
            ['5310', 'Inventory adjustment (tank variance)', $X],
            ['5320', 'Forex gain/loss', $X],
            ['5330', 'Purchase price variance', $X],
            // Not in the PDF chart (tracker item 22): where the reverse-charge GST on freight goes, since the PDF allows no input credit
            ['5340', 'GST on reverse charge (no input credit)', $X],
        ];

        $headers = DB::table('chart_of_accounts')->where('tenant_id', $tenant->id)->whereIn('system_key', ['assets', 'liabilities', 'equity', 'income', 'expenses'])
            ->pluck('id', 'type')->all();
        $ids = [];
        foreach ($accounts as $row) {
            [$code, $name, [$type, $subtype, $balance]] = $row;
            $ids[$code] = DB::table('chart_of_accounts')->insertGetId($scope + $stamp + [
                'parent_id' => $headers[$type],
                'code' => $code, 'name' => $name, 'type' => $type, 'subtype' => $subtype, 'normal_balance' => $balance,
                'system_key' => $row[3] ?? null,
                'is_cash_or_bank' => ($row[4] ?? null) === 'bank',
                'bill_wise' => ($row[4] ?? null) === 'bill',
                'is_system' => isset($row[3]), 'is_active' => true,
            ]);
        }

        // Ledger links left empty in createBaseMasters.
        DB::table('accounting_tax_rates')->where('tenant_id', $tenant->id)->update(['tax_payable_account_id' => $ids['2230']]);
        DB::table('tds_sections')->where('tenant_id', $tenant->id)->update(['payable_account_id' => $ids['2240']]);
    }

    /**
     * Payment terms master (the dropdown on sales orders and the vendor / invoice screens). The wipe empties it, so the terms of PDF 3.4
     * are created here: vendors Net 30 Days (V-01, V-02) and Net 15 Days (V-03); customers 30 days (C-01, C-04), 20 days (C-02),
     * "20% advance, balance 15 days" (C-03) and "Advance" (C-05, 100% before dispatch, PDF 8.2). Names follow the app's own wording
     * ("Net 30 Days"); the sales orders store the master's name. due_days = the credit days (0 for the pure advance).
     */
    private function createPaymentTerms(Tenant $tenant, Company $company, Branch $branch): void
    {
        $scope = ['tenant_id' => $tenant->id, 'company_id' => $company->id, 'branch_id' => $branch->id];
        $now = now();

        // [name, code, due days, description]
        $terms = [
            ['Net 15 Days', 'NET15', 15, 'Payment due within 15 days (vendor V-03).'],
            ['Net 20 Days', 'NET20', 20, 'Payment due within 20 days (customer C-02).'],
            ['Net 30 Days', 'NET30', 30, 'Payment due within 30 days (vendors V-01, V-02; customers C-01, C-04).'],
            ['20% Advance, Balance 15 Days', 'ADV20_NET15', 15, '20% in advance, the balance within 15 days (customer C-03).'],
            ['100% Advance', 'ADV100', 0, 'Full payment in advance, before dispatch (customer C-05).'],
        ];
        foreach ($terms as [$name, $code, $dueDays, $description]) {
            DB::table('payment_terms')->insert($scope + [
                'name' => $name, 'code' => $code, 'due_days' => $dueDays, 'discount_days' => 0, 'discount_percentage' => 0,
                'description' => $description, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    /**
     * PDF 3.4 business partners, S1 only: vendors V-01..V-03 and customers C-01..C-05 (overlay partners C-06..C-08 are left out).
     * From the PDF: name, role, terms, state, the 1.5 Cr limit of C-01, TDS 194Q on crude tar (3.7), 194C 1% on freight (3.7).
     * NOT in the PDF, generated here as dummy values: GSTIN (state code from the PDF state + a valid check digit), PAN, city and
     * address, phone, email, vendor bank details. The customers table has no code column, so the code C-xx is the CRM account number.
     * MSME (V-01) has no field on these tables, so it is not stored; customer terms (C-01..C-05) have none either and go on their sales orders.
     */
    private function createPartners(Tenant $tenant, Company $company, Branch $branch): void
    {
        $now = now();
        $scope = ['tenant_id' => $tenant->id, 'company_id' => $company->id, 'branch_id' => $branch->id];
        $stamp = ['created_at' => $now, 'updated_at' => $now];
        $tds = DB::table('tds_sections')->where('tenant_id', $tenant->id)->pluck('id', 'code');
        $stateCode = ['Odisha' => '21', 'Madhya Pradesh' => '23', 'Gujarat' => '24', 'Maharashtra' => '27'];

        // [code, name, email domain, PAN, state, city, PIN, phone, terms, TDS section, deductee type, bank, IFSC, account number]
        $vendors = [
            ['V-01', 'Gangetic Coke & Chemicals', 'gangeticcoke.example', 'AABCG1234F', 'Odisha', 'Angul', '759122', '9437000101', 'Net 30 Days', '194Q', 'company', 'State Bank of India', 'SBIN0004321', '30112233441'],
            ['V-02', 'Vindhya Steel By-Products', 'vindhyasteel.example', 'AABCV2345K', 'Madhya Pradesh', 'Katni', '483501', '9425000102', 'Net 30 Days', '194Q', 'company', 'HDFC Bank', 'HDFC0001234', '50100234567890'],
            ['V-03', 'Sri Balaji Roadways', 'sribalajiroadways.example', 'ABCPS3456L', 'Odisha', 'Jajpur', '755001', '9861000103', 'Net 15 Days', '194C', 'individual', 'ICICI Bank', 'ICIC0002345', '234501000345'],
        ];
        foreach ($vendors as [$code, $name, $domain, $pan, $state, $city, $pin, $phone, $terms, $section, $deductee, $bank, $ifsc, $account]) {
            $address = "{$city}, {$state} {$pin}";
            DB::table('vendors')->insert($scope + $stamp + [
                'name' => $name, 'company_name' => $name, 'code' => $code,
                'gstin' => $this->dummyGstin($stateCode[$state], $pan), 'pan' => $pan,
                'email' => "accounts@{$domain}", 'phone' => $phone,
                'address' => $address, 'billing_address' => $address, 'shipping_address' => $address,
                'bank_name' => $bank, 'account_number' => $account, 'ifsc_code' => $ifsc,
                'payment_terms' => $terms, 'opening_balance' => 0, 'opening_balance_type' => 'credit', 'status' => 'active',
                'tds_applicable' => true, 'tds_section_id' => $tds[$section], 'deductee_type' => $deductee,
            ]);
        }

        // [code, name, email domain, PAN, state, city, PIN, phone, credit limit]
        $customers = [
            ['C-01', 'Eastern Carbon Products', 'easterncarbon.example', 'AAACE4567M', 'Odisha', 'Rourkela', '769001', '9437000201', 15000000],
            ['C-02', 'Northern Phthalates', 'northernphthalates.example', 'AABCN5678Q', 'Gujarat', 'Ankleshwar', '393002', '9825000202', 0],
            ['C-03', 'Deccan Carbon Black', 'deccancarbon.example', 'AABCD6789R', 'Maharashtra', 'Pune', '411019', '9822000203', 0],
            ['C-04', 'Shakti Industrial Oils', 'shaktioils.example', 'AAAFS7890T', 'Odisha', 'Cuttack', '753001', '9861000204', 0],
            ['C-05', 'Mehta Solvents', 'mehtasolvents.example', 'ABCPM8901U', 'Odisha', 'Bhubaneswar', '751010', '9437000205', 0],
        ];
        foreach ($customers as [$code, $name, $domain, $pan, $state, $city, $pin, $phone, $limit]) {
            $gstin = $this->dummyGstin($stateCode[$state], $pan);
            $address = "{$city}, {$state} {$pin}";
            $customerId = DB::table('customers')->insertGetId($scope + $stamp + [
                'name' => $name, 'company_name' => $name, 'email' => "accounts@{$domain}", 'phone' => $phone, 'gstin' => $gstin,
                'billing_address' => $address, 'shipping_address' => $address,
                'status' => 'active', 'opening_balance' => 0, 'opening_balance_type' => 'debit',
            ]);
            DB::table('crm_accounts')->insert($scope + $stamp + [
                'customer_id' => $customerId, 'account_number' => $code, 'name' => $name, 'gstin' => $gstin,
                'email' => "accounts@{$domain}", 'phone' => $phone, 'industry_type' => 'Chemicals',
                'credit_limit' => $limit, 'city' => $city, 'state' => $state, 'country' => 'India', 'zip_code' => $pin,
                'status' => 'active',
            ]);
        }
    }

    /**
     * PDF section 1: a production day is split into three 8-hour shifts, C 00:00-08:00, A 08:00-16:00, B 16:00-24:00.
     * Shift B ends at 24:00, stored as 00:00:00 (SchedulingService adds a day when the end is not after the start).
     * The PDF gives no break time or overtime rule, so 0 break and no overtime.
     */
    private function createShifts(Tenant $tenant, Company $company): void
    {
        $now = now();
        foreach ([['C', 'Shift C', '00:00:00', '08:00:00'], ['A', 'Shift A', '08:00:00', '16:00:00'], ['B', 'Shift B', '16:00:00', '00:00:00']] as [$code, $name, $start, $end]) {
            DB::table('production_shifts')->insert([
                'tenant_id' => $tenant->id, 'company_id' => $company->id, 'code' => $code, 'name' => $name,
                'start_time' => $start, 'end_time' => $end, 'break_minutes' => 0, 'overtime_allowed' => false, 'active' => true,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    /**
     * Units the PDF uses for items: MT (every product, PDF 3.2), kg (weighbridge gross, tare and net kg, 2 kg sample), set (furnace tube
     * gasket set), nos (P-101 seal kit, nozzles). Drum (SO-105: 15 drums of 200 kg) is left out on the user's decision. Fuel (CBM or furnace
     * oil), power (kWh) and tank volume (m3) are NOT created: the PDF leaves the fuel unit open and gives no power or water quantities.
     */
    private function createUoms(Tenant $tenant, Company $company, Branch $branch): void
    {
        $now = now();
        foreach ([['Metric Ton', 'MT'], ['Kilogram', 'KG'], ['Set', 'SET'], ['Numbers', 'NOS']] as [$name, $code]) {
            DB::table('uoms')->insert([
                'tenant_id' => $tenant->id, 'company_id' => $company->id, 'branch_id' => $branch->id,
                'name' => $name, 'code' => $code, 'category' => 'Goods', 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    /**
     * Items from PDF 3.2 (the list the user pasted on 2026-12-05). type: raw_material exists; joint_product and normal_loss are NOT in the
     * app's type dropdown yet (code change later, tracker 3.13). supplier_method: trade = bought (RM-001), manufacture = made.
     * Standard yield goes into the internal notes (products.description) for now. No accounts. RM-001 market price = cost price,
     * joint products' market price = selling price. HSN and 18% GST come from PDF 3.7 (loss items have none). Valuation method left at the
     * table default (FIFO), no opening stock, no warehouse link.
     */
    private function createItems(Tenant $tenant, Company $company, Branch $branch): void
    {
        $now = now();
        $mt = DB::table('uoms')->where('tenant_id', $tenant->id)->where('code', 'MT')->value('id');

        // [sku, name, type, supplier_method, batch, hsn, gst, selling, cost, notes, density d20, density k per C, operating C]
        // Density, k and operating temperature are the PDF 3.3 table (liquids only; the loss items have none).
        $items = [
            ['RM-001', 'Crude Coal Tar', 'raw_material', 'trade', 1, '270600', 18, 0, 28000, 'Standard yield: 100% (input).', 1.185, 0.00046, 70],
            ['FG-LO', 'Light Oil', 'joint_product', 'manufacture', 1, '270700', 18, 58000, 0, 'Standard yield: 0.6% of crude coal tar input.', 0.880, 0.0011, 30],
            ['FG-NO', 'Naphthalene Oil', 'joint_product', 'manufacture', 1, '270700', 18, 45000, 0, 'Standard yield: 11.5% of crude coal tar input.', 1.030, 0.0007, 85],
            ['FG-WO', 'Wash Oil', 'joint_product', 'manufacture', 1, '270700', 18, 38000, 0, 'Standard yield: 7.0% of crude coal tar input.', 1.040, 0.0007, 40],
            ['FG-AO', 'Anthracene Oil', 'joint_product', 'manufacture', 1, '270700', 18, 35000, 0, 'Standard yield: 17.0% of crude coal tar input.', 1.118, 0.0007, 80],
            ['FG-CTP', 'Coal Tar Pitch (medium-temp)', 'joint_product', 'manufacture', 1, '270800', 18, 36000, 0, 'Standard yield: 59.9% of crude coal tar input.', 1.250, 0.0005, 190],
            ['BP-H2O', 'Process water', 'normal_loss', 'manufacture', 0, null, null, 0, 0, 'Normal loss, non-valued. Standard: 2.5% of crude coal tar input.', null, null, null],
            ['PROC-LOSS', 'Process loss', 'normal_loss', 'manufacture', 0, null, null, 0, 0, 'Normal loss. Standard: 1.5% of crude coal tar input. (Code chosen by the seeder: the PDF gives none.)', null, null, null],
            // NOT a PDF item (tracker 26): the PDF costs "chemicals 60,000" for the 600 MT run without naming an item. Created so the
            // chemicals are a real stocked material issued to the run: 1 MT per 100 MT of tar x 600 MT = 6 MT x 10,000 = 60,000.
            ['RM-CHEM', 'Process chemicals', 'raw_material', 'trade', 0, null, 18, 0, 10000, 'Process chemicals for the distillation. Added for the cost demo: 1 MT per 100 MT of crude coal tar.', null, null, null],
        ];

        foreach ($items as [$sku, $name, $type, $method, $batch, $hsn, $gst, $selling, $cost, $notes, $d20, $k, $opTemp]) {
            DB::table('products')->insert([
                'tenant_id' => $tenant->id, 'company_id' => $company->id, 'branch_id' => $branch->id,
                'sku' => $sku, 'name' => $name, 'type' => $type, 'item_type' => 'Goods', 'supplier_method' => $method,
                'uom_id' => $mt, 'status' => 'active', 'track_batch' => $batch,
                'hsn_sac' => $hsn, 'gst_rate' => $gst, 'selling_price' => $selling, 'cost_price' => $cost,
                'density_d20' => $d20, 'density_k' => $k, 'operating_temperature' => $opTemp,
                'description' => $notes, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        // Stock ledgers: tar and chemicals sit in Inventory, raw material (1310); the five products in Inventory, finished goods (1330).
        // Without this every product resolved to the one default inventory ledger and the run's output went into raw material.
        $ledger = fn (string $code) => DB::table('chart_of_accounts')->where('tenant_id', $tenant->id)->where('code', $code)->value('id');
        DB::table('products')->where('tenant_id', $tenant->id)->whereIn('sku', ['RM-001', 'RM-CHEM'])->update(['inventory_account' => $ledger('1310')]);
        DB::table('products')->where('tenant_id', $tenant->id)->whereIn('sku', ['FG-LO', 'FG-NO', 'FG-WO', 'FG-AO', 'FG-CTP'])->update(['inventory_account' => $ledger('1330')]);
    }

    /**
     * Weekly market prices (PDF red note, tracker 33): the split-off sales value the joint cost allocation uses (PDF 7.3). Entered by the
     * Sales Head and approved by the Director. PDF 7.3 prices: light oil 58,000, naphthalene oil 45,000, wash oil 38,000, anthracene oil
     * 35,000, pitch 36,000 per MT. Week of 19 Oct 2026 (the run closes 22 Oct) and week of 7 Dec 2026 (the hand-made life cycle of today).
     */
    private function createMarketPrices(Tenant $tenant): void
    {
        $service = app(\App\Domains\Inventory\Services\MarketPriceService::class);
        $sku = fn (string $code): int => (int) DB::table('products')->where('tenant_id', $tenant->id)->where('sku', $code)->value('id');
        $user = fn (string $email): int => (int) DB::table('users')->where('tenant_id', $tenant->id)->where('email', $email)->value('id');
        $prices = [$sku('FG-LO') => 58000, $sku('FG-NO') => 45000, $sku('FG-WO') => 38000, $sku('FG-AO') => 35000, $sku('FG-CTP') => 36000];

        try {
            foreach (['2026-10-19', '2026-12-07'] as $week) {
                $service->save($tenant->id, $week, $prices, $user('sales.head@example.com'), 'PDF 7.3 split-off prices');
                $service->decide($tenant->id, $week, true, $user('director@example.com'), null);
            }
            $this->command?->line('  Weekly market prices: weeks of 19 Oct and 7 Dec 2026, approved by the Director.');
        } catch (\Throwable $e) {
            $this->command?->error('Weekly market prices failed: ' . $e->getMessage());
        }
    }

    /**
     * PDF 3.3: two warehouses, Raw Material Yard and Tank Farm. Codes RM-1 and TF-1 are the ones the user created by hand (read from the
     * database on 2026-12-07); Raw Material Yard is the default. No address (the PDF gives none).
     */
    private function createWarehouses(Tenant $tenant, Company $company, Branch $branch): void
    {
        $now = now();
        foreach ([['Raw Material Yard', 'RM-1', 1], ['Tank Farm', 'TF-1', 0]] as [$name, $code, $default]) {
            DB::table('warehouses')->insert([
                'tenant_id' => $tenant->id, 'company_id' => $company->id, 'branch_id' => $branch->id,
                'name' => $name, 'code' => $code, 'type' => 'standard', 'status' => 'active', 'is_default' => $default,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    /**
     * PDF 3.3 tanks. The PDF does not say which warehouse holds them; all eight go in Tank Farm (the name says so, change if wrong).
     * Name = code. Content, licence limit and the PDF's notes go in `notes`. Tanks start empty (product_id null: the first receipt sets it).
     * Temperatures are the PDF's typical temperatures, T-201 is "Ambient". Strapping 0.083133 m3/mm, min dip 518 mm and high-level alarm
     * 6,230 mm exist only for T-101 and T-102 (PDF + client reply); T-103 levels come later, the finished-product tanks need none now.
     * Which note belongs to which tank was read from a garbled PDF table: check T-101 / T-102 notes.
     */
    private function createTanks(Tenant $tenant, Company $company, Branch $branch): void
    {
        $now = now();
        $farm = DB::table('warehouses')->where('tenant_id', $tenant->id)->where('code', 'TF-1')->value('id');

        $incoming = ' Incoming raw material tank: minimum level 50 MT buffer = 518 mm dip; high-level alarm 6,230 mm.';
        // [code, capacity MT, typical temperature, strapping m3/mm, min dip mm, max dip mm, notes]
        $tanks = [
            ['T-101', 600, '70', 0.083133, 518, 6230, 'Content: Crude tar (Vendor A). Dip + strapping chart.' . $incoming],
            ['T-102', 600, '70', 0.083133, 518, 6230, 'Content: Crude tar (Vendor B). Quarantine-capable.' . $incoming],
            ['T-103', 100, '95', null, null, null, 'Content: Dehydrated tar day tank. Feed to furnace. Receives input feed from T-101. Levels to be set at a later stage.'],
            ['T-201', 20, 'Ambient', null, null, null, 'Content: Light oil. Flammable, drum filling. Licensed 20 MT, alert at 90% (18 MT).'],
            ['T-202', 150, '85', null, null, null, 'Content: Naphthalene oil. Heated, solidifies if cold.'],
            ['T-203', 100, '40', null, null, null, 'Content: Wash oil.'],
            ['T-204', 200, '80', null, null, null, 'Content: Anthracene oil.'],
            ['PT-301', 400, '190', null, null, null, 'Content: Hot pitch tank. Composite batch tank.'],
        ];

        foreach ($tanks as [$code, $capacity, $temp, $factor, $min, $max, $notes]) {
            DB::table('tanks')->insert([
                'tenant_id' => $tenant->id, 'company_id' => $company->id, 'branch_id' => $branch->id, 'warehouse_id' => $farm,
                'code' => $code, 'name' => $code, 'capacity_mt' => $capacity, 'typical_temperature' => $temp,
                'strapping_factor' => $factor, 'min_dip_mm' => $min, 'max_dip_mm' => $max, 'product_id' => null, 'notes' => $notes,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    /**
     * Leads LD-001..LD-008 from PDF 4.1 (all created 1 Oct 2026). Lead number = the PDF code. Source and notes keep the PDF's exact wording
     * (Trade fair, Web enquiry, Trade portal, Web form were added to the app's source dropdown, Lead::SOURCES; "Cold call" is written as the
     * app's existing option "Cold Call", only the capital letter differs).
     * Status is the PDF word (Converted is a hand-set status, see the lead status list). Converted leads are linked to the CRM account of
     * their customer, with is_customer on and converted_at = 9 Oct (sales order date). Contact, owner, phone, email, address and expected
     * amount are not in the PDF and stay empty. LD-006's loss goes to the lead's own loss fields (reason "Lost to Competitor", the competitor's
     * 35,200 in the note; the PDF gives no date, so lost_at stays empty). User decision 2026-12-07: leads are never merged, a duplicate is only
     * flagged: LD-008 is a plain New lead, and the app's own Duplicates tab picks it up because it shares LD-001's company email. That email
     * is NOT in the PDF, it is a made-up placeholder on the reserved .example domain, set only so the duplicate check has something to match.
     * Sample note stays in custom_fields. LD-001 also gets its enquiry, deal and quotation in createEnquiryDealAndQuotation(); LD-007 is
     * converted to a deal in createSampleRequestDeal() (so its final status is Dealing, not the PDF's Open).
     */
    private function createLeads(Tenant $tenant, Company $company, Branch $branch): void
    {
        $created = '2026-10-01 00:00:00';
        $converted = '2026-10-09 00:00:00';
        $product = fn (string $sku) => (int) DB::table('products')->where('tenant_id', $tenant->id)->where('sku', $sku)->value('id');
        $account = fn (string $code) => (int) DB::table('crm_accounts')->where('tenant_id', $tenant->id)->where('account_number', $code)->value('id');

        // [number, company, source, requirement, status, [sku, qty] or null, customer code or null, custom fields, extra lead columns]
        $sharedEmail = ['company_email' => 'purchase@easterncarbon.example']; // placeholder, see the docblock
        $leads = [
            ['LD-001', 'Eastern Carbon Products', 'Trade fair', 'Pitch 250 MT/month', 'Converted', ['FG-CTP', 250], 'C-01', [], $sharedEmail],
            ['LD-002', 'Northern Phthalates', 'Referral', 'Naphthalene oil 60 MT', 'Converted', ['FG-NO', 60], 'C-02', ['note' => 'Converted, SO-102 after sample pass'], []],
            ['LD-003', 'Deccan Carbon Black', 'Web enquiry', 'Anthracene oil 90 MT', 'Converted', ['FG-AO', 90], 'C-03', [], []],
            ['LD-004', 'Shakti Industrial Oils', 'Cold Call', 'Wash oil 40 MT', 'Converted', ['FG-WO', 40], 'C-04', [], []],
            ['LD-005', 'Mehta Solvents', 'Trade portal', 'Light oil 3 MT', 'Converted', ['FG-LO', 3], 'C-05', [], []],
            ['LD-006', 'Bharat Refractories', 'Trade fair', 'Pitch 100 MT', 'Lost', ['FG-CTP', 100], null, [],
                ['lost_reason' => 'Lost to Competitor', 'lost_notes' => 'Lost to competitor at 35,200']],
            ['LD-007', 'Himalaya Anodes', 'Email', 'Pitch 300 MT/month', 'Open', ['FG-CTP', 300], null, ['note' => 'Open, sample requested'], []],
            ['LD-008', 'Eastern Carbon Products', 'Web form', null, 'New', null, null, [], $sharedEmail],
        ];

        foreach ($leads as [$number, $name, $source, $requirement, $status, $item, $customer, $custom, $extra]) {
            $isCustomer = $customer !== null;
            DB::table('leads')->insert($extra + [
                'tenant_id' => $tenant->id, 'company_id' => $company->id, 'branch_id' => $branch->id,
                'lead_number' => $number, 'lead_type' => 'b2b', 'company_name' => $name, 'source' => $source,
                'requirement' => $requirement, 'status' => $status, 'call_date' => $created,
                'crm_account_id' => $isCustomer ? $account($customer) : null,
                'is_customer' => $isCustomer ? 1 : 0, 'converted_at' => $isCustomer ? $converted : null,
                'product_ids' => $item ? json_encode([$product($item[0])]) : null,
                'product_items' => $item ? json_encode([['product_id' => $product($item[0]), 'quantity' => $item[1]]]) : null,
                'custom_fields' => $custom ? json_encode($custom) : null,
                'created_at' => $created, 'updated_at' => $isCustomer ? $converted : $created,
            ]);
        }

        // Raw inserts bypass the model events that clear these, so a re-run would keep showing the old status tabs and duplicate marks.
        foreach (["tenant_{$tenant->id}_dup_graph_v2", "lead_ordered_statuses_{$tenant->id}", 'lead_ordered_statuses_0'] as $cacheKey) {
            \Illuminate\Support\Facades\Cache::forget($cacheKey);
        }
    }

    /**
     * PDF 2.1 / 4.1, 3-5 Oct: enquiry ENQ-101, the deal and quotation QT-101 (v1, v2) of lead LD-001 (C-01).
     * User decision 2026-12-07: the enquiry IS the lead (every enquiry is for a lead), so there is no separate enquiry record: the
     * ENQ-101 text goes into LD-001's custom_fields. The lead is converted into a deal (leads.crm_deal_id); both quotation versions
     * belong to that lead, deal and account. Final state as the app leaves it once SO-101 is made from QT-101 v2 (SalesOrderService):
     * quotation Converted, deal Won / 100% / value = SO total, lead Converted. v1 is Sent and no longer current.
     * Numbers are stored the way the app stores them: quotation 101 / 101-R1 (shown QT-101 / QT-101-R1), deal DL-2026-00001.
     * From the PDF: 5 Oct, 250 MT at 36,500 (v1) then 36,000 (v2), 18% GST, 30-day credit, validity 7 days, discount 1.37%.
     * User decision 2026-12-08: v2 must carry the customer discount. Both versions quote 36,500 per MT; v2 has an order discount of
     * 125,000 (1.37% of 9,125,000, so 9,000,000 = 36,000 per MT), GST 18% on the amount after discount: total 10,620,000 (PDF C-01 invoice).
     * Not in the PDF (set here): C-01 is in Odisha like the company, so CGST + SGST. Approval (user decision 2026-12-09): the role that
     * must approve follows the discount (APPROVAL_MATRIX): v1 no discount = base role (Sales Executive), v2 1.37% = Sales Head, who
     * approved it on 5 Oct (the PDF says "approval by sales head").
     * Owner / sales person stay empty, like the leads.
     */
    private function createEnquiryDealAndQuotation(Tenant $tenant, Company $company, Branch $branch): void
    {
        $scope = ['tenant_id' => $tenant->id, 'company_id' => $company->id, 'branch_id' => $branch->id];
        $lead = DB::table('leads')->where('tenant_id', $tenant->id)->where('lead_number', 'LD-001')->first();
        $account = DB::table('crm_accounts')->where('tenant_id', $tenant->id)->where('account_number', 'C-01')->first();
        $pitch = DB::table('products')->where('tenant_id', $tenant->id)->where('sku', 'FG-CTP')->first();

        $enquiredOn = '2026-10-03 00:00:00';
        $quotedOn = '2026-10-05 00:00:00';
        $wonOn = '2026-10-09 00:00:00';

        // Lead -> deal. Value = SO-101 total (what the app writes when the order is made).
        $dealId = DB::table('crm_deals')->insertGetId($scope + [
            'crm_account_id' => $account->id, 'deal_number' => 'DL-2026-00001', 'title' => $lead->requirement,
            'estimated_value' => 10620000, 'stage' => 'Won', 'probability' => 100, 'closing_date' => '2026-10-09',
            'lead_source' => $lead->source,
            'product_ids' => json_encode([$pitch->id]), 'product_items' => json_encode([['product_id' => $pitch->id, 'quantity' => 250]]),
            'created_at' => $enquiredOn, 'updated_at' => $wonOn,
        ]);
        DB::table('leads')->where('id', $lead->id)->update([
            'crm_deal_id' => $dealId,
            'custom_fields' => json_encode(['enquiry' => 'ENQ-101, 3 Oct 2026: 250 MT medium-temp pitch, SP 105-110 °C, monthly for 3 months.']),
        ]);

        // v1 and v2: [number, parent, revision, current, status, rate, order discount, notes]. Both quote 36,500 per MT; v2 carries the
        // customer's discount of 125,000 (1.37% of 9,125,000), which brings it to 9,000,000 = 36,000 per MT.
        $versions = [
            ['101', null, 0, false, 'Sent', 36500, 0, null],
            ['101-R1', 'v1', 1, true, 'Converted', 36500, 125000, 'Revised after the customer asked for a discount: 125,000 off the 9,125,000 order (1.37%), i.e. 36,500 becomes 36,000 per MT. Sales head approval needed (above 1% up to 3%).'],
        ];
        $firstId = null;
        $salesHeadId = DB::table('users')->where('tenant_id', $tenant->id)->where('email', 'sales.head@example.com')->value('id');
        foreach ($versions as [$number, $parent, $revision, $current, $status, $rate, $discount, $notes]) {
            $subtotal = 250 * $rate;
            $tax = round(($subtotal - $discount) * 0.18, 2); // GST is on the amount after the discount, as the quotation screen does

            // Approval by discount (QuotationApprovalService): the role comes from the matrix, v2 (1.37%) needs the sales head,
            // who approved it on 5 Oct (the PDF expects "approval by sales head"). v1 has no discount: base role, no approval record.
            $percent = round($discount / $subtotal * 100, 4);
            $approvalRole = collect(self::APPROVAL_MATRIX)->first(fn ($tier) => $tier['max_percent'] === null || $percent <= $tier['max_percent'])['role'];
            $approvedBy = $percent > 1 ? $salesHeadId : null;
            $quotationId = DB::table('quotations')->insertGetId($scope + [
                'lead_id' => $lead->id, 'crm_account_id' => $account->id, 'crm_deal_id' => $dealId,
                'parent_id' => $parent ? $firstId : null, 'revision_number' => $revision, 'is_current' => $current,
                'quotation_number' => $number, 'quotation_date' => '2026-10-05', 'expiry_date' => '2026-10-12', 'status' => $status,
                'approval_role' => $approvalRole, 'approval_discount_percent' => $percent,
                'approved_by' => $approvedBy, 'approved_at' => $approvedBy ? '2026-10-05 15:00:00' : null,
                'tax_mode' => 'exclusive', 'tax_type' => 'intra_state', 'discount_type' => 'order_wise',
                'subtotal' => $subtotal, 'tax' => $tax, 'cgst' => $tax / 2, 'sgst' => $tax / 2, 'igst' => 0, 'discount' => $discount,
                'total_amount' => $subtotal - $discount + $tax,
                'terms_conditions' => 'Payment: 30 days credit. Quotation valid for 7 days.', 'notes' => $notes,
                'created_at' => $quotedOn, 'updated_at' => $current ? $wonOn : $quotedOn,
            ]);
            $firstId ??= $quotationId;

            DB::table('quotation_items')->insert([
                'tenant_id' => $tenant->id, 'quotation_id' => $quotationId, 'product_id' => $pitch->id, 'item_name' => $pitch->name,
                'quantity' => 250, 'unit_price' => $rate, 'tax_rate' => 18, 'discount' => $discount, 'amount' => $subtotal,
                'created_at' => $quotedOn, 'updated_at' => $quotedOn,
            ]);
        }
    }

    /**
     * PDF 4.1: LD-007 Himalaya Anodes is "Open, sample requested". User decision 2026-12-08: a lead that asks for a sample is converted
     * to a deal first (samples live on the deal), so LD-007 gets a deal as the Convert to Deal button (LeadRepository::qualifyLead)
     * leaves it: lead status Dealing (the PDF says Open, the app's own conversion changes it), deal at stage Qualification, title =
     * requirement, items copied from the lead, closing date = conversion date + 30 days. Deal number follows the lead number
     * (user decision 2026-12-08): LD-007 -> DL-2026-00007. Probability is the Qualification value of the deal status master (10; the
     * button itself writes 40 but the deal screens show the master's value). The PDF gives no date for the request, so the conversion
     * is dated 1 Oct (the lead's creation date). The customer is not one of C-01..C-05, so the deal has no CRM account. Owner empty.
     * Its sample is added in createDealSamples().
     */
    private function createSampleRequestDeal(Tenant $tenant, Company $company, Branch $branch): void
    {
        $scope = ['tenant_id' => $tenant->id, 'company_id' => $company->id, 'branch_id' => $branch->id];
        $lead = DB::table('leads')->where('tenant_id', $tenant->id)->where('lead_number', 'LD-007')->first();
        $convertedOn = '2026-10-01 00:00:00';

        $dealId = DB::table('crm_deals')->insertGetId($scope + [
            'crm_account_id' => null, 'deal_number' => 'DL-2026-00007', 'title' => $lead->requirement,
            'estimated_value' => 0, 'stage' => 'Qualification', 'probability' => 10, 'closing_date' => '2026-10-31',
            'lead_source' => $lead->source, 'product_ids' => $lead->product_ids, 'product_items' => $lead->product_items,
            'created_at' => $convertedOn, 'updated_at' => $convertedOn,
        ]);
        DB::table('leads')->where('id', $lead->id)->update([
            'status' => 'Dealing', 'crm_deal_id' => $dealId, 'updated_at' => $convertedOn,
        ]);
    }

    /**
     * PDF 4.2, 9 Oct: sales orders SO-101..SO-105 (GST 18% on every line) and the two advances of 8.2.
     * Numbers are stored without the prefix (101, shown SO-101). Status Confirmed. SO-101 is made from QT-101 v2 and the deal; the other
     * four have no quotation (only LD-001 has one in the PDF) but get their deal in createDealsForConvertedLeads(). GST split as in PDF 8.2: Odisha parties (C-01, C-04,
     * C-05) CGST + SGST, Gujarat and Maharashtra (C-02, C-03) IGST. Payment terms are the PDF 3.4 customer terms; the dispatch plan
     * (PDF 4.2 last column) goes into the order notes. Freight terms stay at the table default ("To Pay"), no warehouse on the lines,
     * no sales person. Payment terms are the names of the Payment Terms master (createPaymentTerms). Each line carries the Tank Farm
     * warehouse and each order has its Pending Material Requirement, as the Confirm button leaves them (user decision 2026-12-08).
     * Advances (PDF 8.2): C-03 pays 20% of SO-103 incl. GST = 743,400, C-05 pays 100% of SO-105 = 205,320. Recorded the way the Payments
     * screen does "Sales order advance": a Posted receipt (bank ledger 1110, Bank Transfer) plus an allocation to the order with no
     * invoice, then CustomerPaymentReceived is fired so Accounting posts Dr Bank / Cr Customer advances. The PDF gives no payment date
     * for C-05 (9 Oct taken from the timeline), no payment method and no bank reference.
     */
    private function createSalesOrdersAndAdvances(Tenant $tenant, Company $company, Branch $branch): void
    {
        $scope = ['tenant_id' => $tenant->id, 'company_id' => $company->id, 'branch_id' => $branch->id];
        $orderedOn = '2026-10-09 00:00:00';
        $stamp = ['created_at' => $orderedOn, 'updated_at' => $orderedOn];

        $quotation = DB::table('quotations')->where('tenant_id', $tenant->id)->where('quotation_number', '101-R1')->first();

        // [number, customer code, sku, qty MT, rate per MT, payment terms (name in the Payment Terms master), dispatch plan]
        $orders = [
            ['101', 'C-01', 'FG-CTP', 250, 36000, 'Net 30 Days', '10 tankers x 25 MT'],
            ['102', 'C-02', 'FG-NO', 60, 45000, 'Net 20 Days', '3 x 20 MT'],
            ['103', 'C-03', 'FG-AO', 90, 35000, '20% Advance, Balance 15 Days', '5 x 18 MT'],
            ['104', 'C-04', 'FG-WO', 40, 38000, 'Net 30 Days', '2 x 20 MT'],
            ['105', 'C-05', 'FG-LO', 3, 58000, '100% Advance', '15 drums of 200 kg'],
        ];

        // The goods are dispatched from the tanks, so every line carries the Tank Farm warehouse (PDF 3.3).
        $tankFarm = DB::table('warehouses')->where('tenant_id', $tenant->id)->where('code', 'TF-1')->value('id');
        $requirementNo = 0;

        $placed = [];
        foreach ($orders as [$number, $code, $sku, $qty, $rate, $terms, $dispatch]) {
            $account = DB::table('crm_accounts')->where('tenant_id', $tenant->id)->where('account_number', $code)->first();
            $customer = DB::table('customers')->where('id', $account->customer_id)->first();
            $product = DB::table('products')->where('tenant_id', $tenant->id)->where('sku', $sku)->first();
            $subtotal = $qty * $rate;
            $tax = round($subtotal * 0.18, 2);
            $fromQuotation = $number === '101';

            $orderId = DB::table('sales_orders')->insertGetId($scope + $stamp + [
                'customer_id' => $customer->id,
                'quotation_id' => $fromQuotation ? $quotation->id : null, 'crm_deal_id' => $fromQuotation ? $quotation->crm_deal_id : null,
                'sales_order_number' => $number, 'order_date' => '2026-10-09', 'status' => 'Confirmed',
                'billing_address' => $customer->billing_address, 'shipping_address' => $customer->shipping_address,
                'payment_terms' => $terms,
                'discount_type' => 'without_discount', 'tax_mode' => 'exclusive', 'tax_type' => 'item_wise_tax',
                'gst_type' => $account->state === 'Odisha' ? 'cgst_sgst' : 'igst',
                'subtotal' => $subtotal, 'tax' => $tax, 'discount' => 0, 'total_amount' => $subtotal + $tax,
                'notes' => "Dispatch plan: {$dispatch}.",
            ]);
            $itemId = DB::table('sales_order_items')->insertGetId($scope + $stamp + [
                'sales_order_id' => $orderId, 'product_id' => $product->id, 'warehouse_id' => $tankFarm, 'item_name' => $product->name,
                'quantity' => $qty, 'unit_price' => $rate, 'tax_rate' => 18, 'discount' => 0, 'amount' => $subtotal, 'status' => 'Pending',
            ]);

            // What the Confirm button leaves behind (SalesOrderRepository::confirmOrder): a Pending Material Requirement with one line per
            // item. The dispatch screen starts from it. Numbered MR-2026-0001.. in order, dated with the order.
            $requirementId = DB::table('material_requirements')->insertGetId($scope + $stamp + [
                'sales_order_id' => $orderId, 'requirement_number' => sprintf('MR-2026-%04d', ++$requirementNo),
                'requirement_date' => '2026-10-09', 'status' => 'Pending',
            ]);
            DB::table('material_requirement_items')->insert($scope + $stamp + [
                'material_requirement_id' => $requirementId, 'sales_order_item_id' => $itemId, 'product_id' => $product->id,
                'warehouse_id' => $tankFarm, 'quantity' => $qty, 'quantity_ordered' => $qty, 'quantity_reserved' => 0, 'status' => 'Pending',
            ]);

            $placed[$number] = ['id' => $orderId, 'customer_id' => $customer->id, 'total' => $subtotal + $tax];
        }

        // Advances. [order number, payment number, share of the order total incl. GST, note]
        $bank = DB::table('chart_of_accounts')->where('tenant_id', $tenant->id)->where('code', '1110')->value('id');
        $advances = [
            ['103', 'PAY-0001', 0.20, 'Advance against SO-103: 20% of 3,717,000 incl. GST.'],
            ['105', 'PAY-0002', 1.00, 'Advance against SO-105: 100% of 205,320 incl. GST, paid before dispatch.'],
        ];
        foreach ($advances as [$number, $paymentNumber, $share, $note]) {
            $order = $placed[$number];
            $amount = round($order['total'] * $share, 2);

            $paymentId = DB::table('customer_payments')->insertGetId($scope + $stamp + [
                'customer_id' => $order['customer_id'], 'payment_number' => $paymentNumber, 'payment_date' => '2026-10-09',
                'amount' => $amount, 'payment_method' => 'Bank Transfer', 'bank_account_id' => $bank, 'status' => 'Posted', 'notes' => $note,
            ]);
            DB::table('payment_allocations')->insert($scope + $stamp + [
                'customer_payment_id' => $paymentId, 'sales_order_id' => $order['id'], 'invoice_id' => null, 'allocated_amount' => $amount,
            ]);

            // Same event the Payments screen fires; Accounting posts Dr Bank / Cr Customer advances. The listener swallows its own errors, so check.
            event(new CustomerPaymentReceived(CustomerPayment::findOrFail($paymentId)));
            if (! Journal::withoutGlobalScopes()->where('reference_type', 'customer_payment')->where('reference_id', $paymentId)->exists()) {
                $this->command?->warn("No journal was posted for {$paymentNumber} (advance on SO-{$number}): see the posting failures log.");
            }
        }
    }

    /**
     * User decision 2026-12-08: a lead cannot become a sales order without a deal, so every converted lead has one, and the deal number
     * follows the lead number (LD-002 -> DL-2026-00002 ... LD-005 -> DL-2026-00005; LD-001 is DL-2026-00001, LD-007 is DL-2026-00007;
     * LD-006 is lost on the lead and LD-008 is a duplicate, so neither has a deal and 00006 / 00008 stay unused).
     * Each deal is left as the app leaves it once its sales order is made: stage Won, 100%, value = the sales order total (incl. GST),
     * account of the customer, items of the lead, sales order linked to the deal. The PDF has no quotation for these four, so none is made.
     * Dates (not in the PDF): deal created 1 Oct with the lead, won 9 Oct (the sales order date). Owner empty, like the leads.
     */
    private function createDealsForConvertedLeads(Tenant $tenant, Company $company, Branch $branch): void
    {
        $scope = ['tenant_id' => $tenant->id, 'company_id' => $company->id, 'branch_id' => $branch->id];

        // [lead, deal number, sales order number]
        foreach ([['LD-002', 'DL-2026-00002', '102'], ['LD-003', 'DL-2026-00003', '103'], ['LD-004', 'DL-2026-00004', '104'], ['LD-005', 'DL-2026-00005', '105']] as [$leadNumber, $dealNumber, $orderNumber]) {
            $lead = DB::table('leads')->where('tenant_id', $tenant->id)->where('lead_number', $leadNumber)->first();
            $order = DB::table('sales_orders')->where('tenant_id', $tenant->id)->where('sales_order_number', $orderNumber)->first();

            $dealId = DB::table('crm_deals')->insertGetId($scope + [
                'crm_account_id' => $lead->crm_account_id, 'deal_number' => $dealNumber, 'title' => $lead->requirement,
                'estimated_value' => $order->total_amount, 'stage' => 'Won', 'probability' => 100, 'closing_date' => '2026-10-09',
                'lead_source' => $lead->source, 'product_ids' => $lead->product_ids, 'product_items' => $lead->product_items,
                'created_at' => '2026-10-01 00:00:00', 'updated_at' => '2026-10-09 00:00:00',
            ]);
            DB::table('leads')->where('id', $lead->id)->update(['crm_deal_id' => $dealId]);
            DB::table('sales_orders')->where('id', $order->id)->update(['crm_deal_id' => $dealId]);
        }
    }

    /**
     * Samples of PDF 4.1, recorded on the deal (user decision 2026-12-08: flow Requested -> Sent -> Accepted / Rejected, and a won deal
     * accepts its samples by itself). Raw inserts do not fire that rule, so the status is set here the way the app would leave it:
     * - DL-2026-00001 (LD-001, C-01): "free 2 kg pitch sample with a CoA", Accepted (deal Won, SO-101). No date in the PDF: 5 Oct, the quotation date.
     * - DL-2026-00002 (LD-002, C-02): "Converted, SO-102 after sample pass", naphthalene oil, Accepted (the sample passed, deal Won).
     * - DL-2026-00007 (LD-007): "Open, sample requested", pitch, Requested.
     * The PDF gives no quantity, unit, CoA or date for the LD-002 and LD-007 samples, so quantity and unit stay empty (shown as a dash),
     * CoA is off, and the date is 1 Oct (the lead's creation date). Sent date is empty everywhere (the PDF has none).
     */
    private function createDealSamples(Tenant $tenant, Company $company, Branch $branch): void
    {
        $scope = ['tenant_id' => $tenant->id, 'company_id' => $company->id, 'branch_id' => $branch->id];
        $deal = fn (string $number) => (int) DB::table('crm_deals')->where('tenant_id', $tenant->id)->where('deal_number', $number)->value('id');
        $product = fn (string $sku) => (int) DB::table('products')->where('tenant_id', $tenant->id)->where('sku', $sku)->value('id');
        $kg = DB::table('uoms')->where('tenant_id', $tenant->id)->where('code', 'KG')->value('id');

        // [deal number, sku, quantity, unit, CoA, status, requested on, notes]
        $samples = [
            ['DL-2026-00001', 'FG-CTP', 2, $kg, 1, 'Accepted', '2026-10-05', 'Free pitch sample with a CoA (PDF 4.1). Accepted when the deal was won (SO-101).'],
            ['DL-2026-00002', 'FG-NO', null, null, 0, 'Accepted', '2026-10-01', 'Converted after the sample passed (PDF 4.1, SO-102). Quantity not in the PDF.'],
            ['DL-2026-00007', 'FG-CTP', null, null, 0, 'Requested', '2026-10-01', 'Sample requested (PDF 4.1: "Open, sample requested"). Quantity not in the PDF.'],
        ];

        foreach ($samples as [$dealNumber, $sku, $quantity, $uom, $coa, $status, $requestedOn, $notes]) {
            DB::table('deal_samples')->insert($scope + [
                'crm_deal_id' => $deal($dealNumber), 'product_id' => $product($sku), 'quantity' => $quantity, 'uom_id' => $uom,
                'requires_coa' => $coa, 'status' => $status, 'requested_on' => $requestedOn, 'notes' => $notes,
                'created_at' => "{$requestedOn} 00:00:00", 'updated_at' => "{$requestedOn} 00:00:00",
            ]);
        }
    }

    /**
     * PDF 2.1 and 5.1: the 11 Oct MRP run buys 700 MT of crude tar (600 MT run + 50 buffer + 50 reject allowance) as PO-A (V-01, 400 MT,
     * to T-101) and PO-B (V-02, 300 MT, to T-102), both 28,000/MT, GST 18%: V-01 is Odisha (CGST + SGST), V-02 is Madhya Pradesh (IGST).
     * Number = the PDF label (the PO screens show the stored number as it is). Status Approved, approved on the PO date by the role the value
     * needs (PurchaseOrderApprovalService, matrix PO_APPROVAL_MATRIX): PO-A 1.12 Cr before GST = CFO, PO-B 84 lakh = Plant Head.
     * Freight 800/MT is paid to V-03, not billed by the vendor, so terms are to_pay: the amount is stored on the PO but not added to its total.
     * created_by = the Purchase Head user (PDF 3.8: PR, PO). Nothing is received yet: the 13-17 Oct GRNs come later. NOT in the PDF, left
     * empty: delivery date. No requisition (the PDF says the PR flow is still "to be incorporated"). The PO has no payment terms column, so
     * the 30 days of the vendor master is repeated in the notes.
     */
    private function createPurchaseOrders(Tenant $tenant, Company $company, Branch $branch): void
    {
        $scope = ['tenant_id' => $tenant->id, 'company_id' => $company->id, 'branch_id' => $branch->id];
        $stamp = ['created_at' => '2026-10-11 00:00:00', 'updated_at' => '2026-10-11 00:00:00'];

        $product = DB::table('products')->where('tenant_id', $tenant->id)->where('sku', 'RM-001')->first();
        $buyer = DB::table('users')->where('tenant_id', $tenant->id)->where('email', 'purchase.head@example.com')->value('id');

        // [number, vendor code, GST type, qty MT, rate per MT, tank, approver]
        $orders = [
            ['PO-A', 'V-01', 'cgst_sgst', 400, 28000, 'T-101', 'CFO (above 1 Cr)', 'vci_cfo', 'cfo@example.com'],
            ['PO-B', 'V-02', 'igst', 300, 28000, 'T-102', 'Plant Head (25 lakh to 1 Cr)', 'vci_plant_head', 'plant.head@example.com'],
        ];

        foreach ($orders as [$number, $vendorCode, $gstType, $qty, $rate, $tank, $approver, $approvalRole, $approverEmail]) {
            $approverId = DB::table('users')->where('tenant_id', $tenant->id)->where('email', $approverEmail)->value('id');
            $vendor =DB::table('vendors')->where('tenant_id', $tenant->id)->where('code', $vendorCode)->first();
            $subtotal = $qty * $rate;
            $tax = round($subtotal * 0.18, 2);
            $intra = $gstType === 'cgst_sgst';

            $orderId = DB::table('purchase_orders')->insertGetId($scope + $stamp + [
                'purchase_order_number' => $number, 'vendor_id' => $vendor->id, 'location' => 'Tank Farm', 'date' => '2026-10-11',
                'source_type' => 'direct', 'discount_type' => 'without_discount', 'tax_type' => 'item_wise_tax', 'gst_type' => $gstType,
                'freight_terms' => 'to_pay', 'freight_amount' => $qty * 800,
                'subtotal' => $subtotal, 'discount_amount' => 0,
                'cgst_amount' => $intra ? $tax / 2 : 0, 'sgst_amount' => $intra ? $tax / 2 : 0, 'igst_amount' => $intra ? 0 : $tax,
                'tax_amount' => $tax, 'grand_total' => $subtotal + $tax,
                'status' => 'Approved', 'created_by' => $buyer,
                'approval_role' => $approvalRole, 'approval_amount' => $subtotal, 'approved_by' => $approverId, 'approved_at' => '2026-10-11 00:00:00',
                'notes' => "Crude tar PO of 700 MT in total: 600 MT run + 50 MT buffer + 50 MT reject allowance. {$qty} MT goes to {$tank}. "
                    . "Freight 800/MT paid to V-03 Sri Balaji Roadways (landed cost 28,800/MT). Terms: 30 days. Approval needed: {$approver}.",
            ]);

            DB::table('purchase_order_items')->insert($scope + $stamp + [
                'purchase_order_id' => $orderId, 'product_id' => $product->id, 'line_type' => 'stock',
                'quantity' => $qty, 'received_qty' => 0, 'rate' => $rate, 'amount' => $subtotal,
                'discount_percent' => 0, 'discount_amount' => 0, 'tax_percent' => 18,
                'cgst_percent' => $intra ? 9 : 0, 'sgst_percent' => $intra ? 9 : 0, 'igst_percent' => $intra ? 0 : 18,
                'cgst_amount' => $intra ? $tax / 2 : 0, 'sgst_amount' => $intra ? $tax / 2 : 0, 'igst_amount' => $intra ? 0 : $tax,
                'tax_amount' => $tax, 'total_amount' => $subtotal + $tax,
            ]);
        }
    }

    /**
     * PDF 3.6 QC specifications: one quality plan per product (scope "product"; the app lets a product hold only one plan). Crude tar, pitch,
     * naphthalene oil, wash oil, anthracene oil and light oil are items in this seeder. Soft pitch (S3, softening point 95-100) is NOT an item
     * here, so it gets no plan: create the item first, then its plan. Plans for S2+ items are fine even though S1 does not use them.
     * Parameter names keep the PDF wording with the unit in the name ("Water %"); no unit master row is linked (the UoM list has no % or °C).
     * Limits: a range is min and max. For water, toluene insolubles, ash, coking value, naphthalene % and light-oil water the PDF prints ONE
     * number and not which side; read from the PDF's own results (water 3.1-3.8 accepted and 6.8 rejected, ash 0.21 released, coking 58.2
     * and naphthalene 52.0 released, light-oil water 0.2 released) they are a maximum, except coking value and naphthalene % (a minimum).
     * Built through the app's QualityPlanService (create, submit, approve) so QP numbers, approval log and version family are the real ones.
     * Admin creates and approves (the PDF names no owner for plans); status Approved, so the plans can be used for inspections.
     */
    private function createQualityPlans(Tenant $tenant): void
    {
        $service = app(QualityPlanService::class);
        $admin = (int) DB::table('users')->where('tenant_id', $tenant->id)->where('email', 'admin@example.com')->value('id');

        // [item SKU, plan name, [[parameter, min, max], ...]]
        $plans = [
            ['RM-001', 'Crude tar QC plan', [['Water %', null, 4.0], ['Density @ 20°C', 1.17, 1.20], ['Toluene insolubles %', null, 6.0], ['Ash %', null, 0.3]]],
            ['FG-CTP', 'Pitch QC plan', [['Softening point °C', 105, 115], ['Quinoline insolubles %', 6, 12], ['Coking value %', 56, null], ['Ash %', null, 0.3]]],
            ['FG-NO', 'Naphthalene oil QC plan', [['Naphthalene %', 45, null]]],
            ['FG-WO', 'Wash oil QC plan', [['Distillation range °C', 230, 300]]],
            ['FG-AO', 'Anthracene oil QC plan', [['Density @ 20°C', 1.10, 1.13]]],
            ['FG-LO', 'Light oil QC plan', [['Water %', null, 0.5]]],
        ];

        foreach ($plans as [$sku, $name, $parameters]) {
            $plan = $service->create($tenant->id, [
                'name' => $name, 'type' => 'product',
                'product_id' => DB::table('products')->where('tenant_id', $tenant->id)->where('sku', $sku)->value('id'),
                'parameters' => array_map(fn (array $p) => ['name' => $p[0], 'type' => 'numeric', 'min_value' => $p[1], 'max_value' => $p[2], 'is_mandatory' => true], $parameters),
            ], $admin);
            $service->approve($service->submit($plan, $admin), $admin, 'Seeded from PDF 3.6 QC specifications.');
        }
    }

    /**
     * PDF 3.5 equipment list, loaded as machines (user decision 2026-12-07). The PDF table text puts its "Asset" header one row below the
     * "Description" header, so codes and descriptions are read in order (F-101 tubular furnace ... LT-xxx tank level transmitters).
     * One machine per physical unit named in the list: P-101A/B is two pumps, "FT-101, FT-201 to FT-205" is six flow meters. The PDF's "LT-xxx" placeholder is replaced by the DCS tags of PDF 6.3
     * (LT-201 to LT-204, PT-301) and TI-201, TI-301, PI-101 are added (tracker 25). Name = the PDF description (plus the code where one description
     * covers several machines); machine type = the PDF description. Status active. NOT in the PDF, left at the table defaults or empty:
     * capacity (the PDF gives plant capacity 130 MT/day, not per machine), energy source (table default electricity, the furnace fuel is
     * still open), cost per hour (0), manufacturer, model, installation date, asset link,
     * maintenance dates (the PDF's work orders come with the maintenance part).
     */
    private function createMachines(Tenant $tenant): void
    {
        $now = now();

        // Work centre and section (user decision 2026-12-10, tracker 25): ONE work centre WC-DIST for the whole distillation plant with ONE
        // section SEC-DIST holding every plant machine, instruments included (they are loaded as machines on purpose, the routing simply
        // does not pick them). The section runs the three PDF shifts. NOT in the PDF, left at the table defaults: overhead cost, calendar.
        $workCenterId = DB::table('production_work_centers')->insertGetId([
            'tenant_id' => $tenant->id, 'code' => 'WC-DIST', 'name' => 'Tar Distillation Plant', 'work_center_type' => 'Distillation',
            'description' => 'Continuous crude coal tar distillation (PDF 6.1): feed, heating, column and product collection. 120 MT/day run rate against 130 MT/day plant capacity.',
            'location' => 'Jakhpura Odisha Works', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $shiftIds = DB::table('production_shifts')->where('tenant_id', $tenant->id)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        // Running cost of the section (user decision 2026-12-12, tracker 26). The PDF costs the 600 MT run (120 hours at 5.0 MT/h) as
        // maintenance 120,000 + depreciation 150,000 + lab and misc 50,000, so per hour: 1,000 + 1,250 + 416.6667 (x 120 h = 50,000.00).
        $sectionId = DB::table('production_work_center_sections')->insertGetId([
            'tenant_id' => $tenant->id, 'work_center_id' => $workCenterId, 'code' => 'SEC-DIST', 'name' => 'Distillation Plant',
            'description' => 'All plant machines and instruments of the distillation line (one section, user decision).',
            'status' => 'active', 'assigned_shifts' => json_encode($shiftIds),
            'maintenance_cost_per_hour' => 1000, 'depreciation_cost_per_hour' => 1250, 'lab_misc_cost_per_hour' => 416.6667,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        // Labour (PDF: labour 220,000 for the 120 hour run = 44,000 per day) as two contractor pay grades with WHOLE rates and WHOLE
        // headcounts (user decision 2026-12-12). A shift is 8 hours, so workers x rate summed over the three shifts must be 5,500:
        // 4 senior operators x 250 on every shift = 3,000 + helpers x 100 on 9, 8 and 8 per shift (25 helper-shifts) = 2,500.
        // Per day 8 x 5,500 = 44,000, per run 5 days = 220,000 exactly. (The 1,833.33 per hour is only the 24 hour average.)
        $labour = [
            ['OP-SR', 'Senior plant operator', 250, [4, 4, 4]],
            ['OP-HLP', 'Plant helper', 100, [9, 8, 8]],
        ];
        foreach ($labour as [$gradeCode, $gradeName, $hourlyRate, $crew]) {
            $gradeId = DB::table('production_external_worker_pay_grades')->insertGetId([
                'tenant_id' => $tenant->id, 'code' => $gradeCode, 'name' => $gradeName, 'hourly_rate' => $hourlyRate,
                'description' => 'VCI demo labour cost (tracker 26).', 'active' => 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
            foreach (array_values($shiftIds) as $i => $shiftId) {
                DB::table('production_external_worker_allocations')->insert([
                    'tenant_id' => $tenant->id, 'section_id' => $sectionId, 'shift_id' => $shiftId, 'pay_grade_id' => $gradeId,
                    'number_of_external_workers' => $crew[$i] ?? end($crew), 'active' => 1, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        // [code, name, machine type, goes into the section]
        // PDF 3.5 equipment list plus the DCS tags of PDF 6.3 (TI-201, TI-301, PI-101, LT-201 to LT-204 and the PT-301 level, which the PDF
        // writes as "LT-201 to 204, PT-301"). The placeholder "LT-xxx" of the first load is replaced by these. WB-1 is NOT in the section:
        // it belongs to the weighbridge module (which finds it by its name) and is not a plant machine.
        $machines = [
            ['F-101', 'Tubular furnace', 'Tubular furnace', true],
            ['C-101', 'Distillation column', 'Distillation column', true],
            ['P-101A', 'Feed pump P-101A', 'Feed pumps (running/standby)', true],
            ['P-101B', 'Feed pump P-101B', 'Feed pumps (running/standby)', true],
            ['P-301', 'Hot pitch pump', 'Hot pitch pump', true],
            ['E-101', 'Heat exchangers', 'Heat exchangers', true],
            ['WB-1', '80 MT weighbridge', '80 MT weighbridge', false],
            ['FT-101', 'Flow meter FT-101', 'Flow meters', true],
            ['FT-201', 'Flow meter FT-201', 'Flow meters', true],
            ['FT-202', 'Flow meter FT-202', 'Flow meters', true],
            ['FT-203', 'Flow meter FT-203', 'Flow meters', true],
            ['FT-204', 'Flow meter FT-204', 'Flow meters', true],
            ['FT-205', 'Flow meter FT-205', 'Flow meters', true],
            ['TI-201', 'Furnace outlet temperature TI-201', 'Temperature indicator', true],
            ['TI-301', 'Column top temperature TI-301', 'Temperature indicator', true],
            ['PI-101', 'Column pressure PI-101', 'Pressure indicator', true],
            ['LT-201', 'Level transmitter LT-201 (T-201)', 'Tank level transmitters', true],
            ['LT-202', 'Level transmitter LT-202 (T-202)', 'Tank level transmitters', true],
            ['LT-203', 'Level transmitter LT-203 (T-203)', 'Tank level transmitters', true],
            ['LT-204', 'Level transmitter LT-204 (T-204)', 'Tank level transmitters', true],
            ['PT-301', 'Level transmitter PT-301 (hot pitch tank)', 'Tank level transmitters', true],
        ];

        // Energy cost (user decision 2026-12-12, tracker 26): the PDF costs the 120 hour run as fuel 650,000 (5,416.6667 per hour) and
        // power 250,000 (2,083.3333 per hour). Fuel on two machines at the same price 10 per unit: F-101 500 units/h = 5,000 and E-101
        // 41.6667 units/h = 416.667. Power on two machines at the same price 10 per unit: P-101A 150 units/h = 1,500 and P-301
        // 58.3333 units/h = 583.333. Fuel is "others" (the PDF leaves the fuel type open), power is electricity. The units are an assumption.
        // C-101 carries the run rate: 5.0 MT/h (PDF 6.1: 120 MT/day), so the section capacity is 120 MT/day.
        $energy = [
            'F-101'  => ['others', 500, 10],
            'E-101'  => ['others', 41.6667, 10],
            'P-101A' => ['electricity', 150, 10],
            'P-301'  => ['electricity', 58.3333, 10],
        ];

        foreach ($machines as [$code, $name, $type, $inSection]) {
            $row = [
                'tenant_id' => $tenant->id, 'code' => $code, 'name' => $name, 'machine_type' => $type, 'status' => 'active',
                'section_id' => $inSection ? $sectionId : null, 'created_at' => $now, 'updated_at' => $now,
            ];
            if (isset($energy[$code])) {
                [$row['energy_source'], $row['consumption_per_hour'], $row['energy_rate_per_unit']] = $energy[$code];
            }
            if ($code === 'C-101') {
                $row['capacity'] = 5;
            }
            // PDF 6.6 / MNT-04: WB-1 calibration done 12 Oct 2026 (WO-2610-0003), every 6 months. The weighbridge blocks tickets once it is overdue.
            if ($code === 'WB-1') {
                $row['last_maintenance_date'] = '2026-10-12';
                $row['next_maintenance_due_date'] = '2027-04-12';
            }
            DB::table('production_machines')->insert($row);
        }
    }

    /**
     * Opening stock of the process chemicals (tracker 26): 10 MT at 10,000 in Raw Material Yard on 1 Oct 2026, through the app's own
     * opening-stock path (stock row + the journal Dr Inventory / Cr opening balance equity 100,000). The 600 MT run needs 6 MT (60,000).
     * NOT in the PDF: the PDF has no chemicals stock, this only lets the demo issue the chemicals to the run from the inventory.
     */
    private function createChemicalStock(Tenant $tenant): void
    {
        $productId = (int) DB::table('products')->where('tenant_id', $tenant->id)->where('sku', 'RM-CHEM')->value('id');
        $yardId = (int) DB::table('warehouses')->where('tenant_id', $tenant->id)->where('code', 'RM-1')->value('id');
        $admin = User::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('email', 'admin@example.com')->firstOrFail();

        try {
            Carbon::setTestNow(Carbon::parse('2026-10-01 10:00:00'));
            Auth::setUser($admin);
            \App\Domains\Inventory\Services\StockService::recordInflow($tenant->id, $productId, $yardId, 10.0, 10000.0, 'Opening Stock');
        } catch (\Throwable $e) {
            $this->command?->error('Process chemicals opening stock failed: ' . $e->getMessage());
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * Routing RT-CT-DIST (tracker 26, user decision 2026-12-12): ONE routing for the whole distillation section, ONE operation that points
     * only to the section (no machine, no manual batch). Run time = 12 minutes per MT (the PDF run rate 5.0 MT/h). The cost figures stay 0:
     * the run is costed from the section's cost per hour x the run hours (option B), not from the routing. Status active so the BOM can be approved.
     * Setup, wait and the other fields are not in the PDF and stay at the table defaults.
     */
    private function createRouting(Tenant $tenant): void
    {
        $now = now();
        $admin = (int) User::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('email', 'admin@example.com')->value('id');
        $workCenterId = (int) DB::table('production_work_centers')->where('tenant_id', $tenant->id)->where('code', 'WC-DIST')->value('id');
        $sectionId = (int) DB::table('production_work_center_sections')->where('tenant_id', $tenant->id)->where('code', 'SEC-DIST')->value('id');

        $routingId = DB::table('routings')->insertGetId([
            'tenant_id' => $tenant->id, 'routing_number' => 'RT-CT-DIST', 'name' => 'Crude coal tar distillation', 'version' => '1.0.0',
            'revision' => 1, 'is_default' => 1, 'effective_from' => '2026-10-01', 'status' => 'active',
            'description' => 'One operation for the whole distillation section (PDF 6.1): 5.0 MT/h, 120 MT/day.',
            'created_by' => $admin, 'approved_by' => $admin, 'approved_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);

        DB::table('production_routing_operations')->insert([
            'tenant_id' => $tenant->id, 'routing_id' => $routingId, 'sequence' => 10, 'operation_number' => 'OP-010',
            'name' => 'Distil crude tar', 'operation_type' => 'manufacturing',
            'work_center_id' => $workCenterId, 'section_id' => $sectionId, 'machine_id' => null, 'section_manual_production_id' => null,
            'processing_time_minutes' => 12, 'expected_yield_percentage' => 100, 'is_external' => 0,
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /**
     * The ONE combined joint BOM (tracker 26, user decisions 2026-12-12): header product = Crude Coal Tar, base 100 MT, routing RT-CT-DIST
     * (compulsory) with no material allocated per operation. Inputs: 100 MT crude tar + 1 MT process chemicals. Outputs by yield % of the tar
     * (PDF 6.1 standard yields, total exactly 100): Light oil 0.6, Naphthalene oil 11.5, Wash oil 7.0, Anthracene oil 17.0, Coal tar pitch 59.9,
     * Process water 2.5 and Process loss 1.5 (the last two are normal loss, never stocked). Status approved (the routing is active).
     */
    private function createJointBom(Tenant $tenant): void
    {
        $now = now();
        $admin = (int) User::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('email', 'admin@example.com')->value('id');
        $mt = (int) DB::table('uoms')->where('tenant_id', $tenant->id)->where('code', 'MT')->value('id');
        $sku = fn (string $code): int => (int) DB::table('products')->where('tenant_id', $tenant->id)->where('sku', $code)->value('id');
        $routingId = (int) DB::table('routings')->where('tenant_id', $tenant->id)->where('routing_number', 'RT-CT-DIST')->value('id');

        $bomId = DB::table('production_boms')->insertGetId([
            'tenant_id' => $tenant->id, 'bom_number' => 'BOM-CT-DIST', 'bom_name' => 'Crude coal tar distillation (joint BOM)',
            'bom_structure' => 'joint', 'bom_type' => 'manufacturing', 'usage_context' => 'manufacturing',
            'product_id' => $sku('RM-001'), 'routing_id' => $routingId, 'base_quantity' => 100, 'base_uom_id' => $mt,
            'version' => '1.0', 'revision' => 0, 'effective_date' => '2026-10-01', 'status' => 'approved',
            'notes' => 'PDF 6.1 standard yields. Joint BOM: one input run, several outputs by yield %.',
            'created_by' => $admin, 'approved_by' => $admin, 'approved_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);

        foreach ([['RM-001', 100], ['RM-CHEM', 1]] as [$code, $qty]) {
            DB::table('production_bom_items')->insert([
                'tenant_id' => $tenant->id, 'bom_id' => $bomId, 'material_id' => $sku($code), 'quantity' => $qty,
                'gross_quantity' => $qty, 'alternative_quantity' => 0, 'uom_id' => $mt, 'allocation_role' => 'primary',
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        foreach ([['FG-LO', 0.6], ['FG-NO', 11.5], ['FG-WO', 7.0], ['FG-AO', 17.0], ['FG-CTP', 59.9], ['BP-H2O', 2.5], ['PROC-LOSS', 1.5]] as $i => [$code, $yield]) {
            DB::table('production_bom_outputs')->insert([
                'tenant_id' => $tenant->id, 'bom_id' => $bomId, 'product_id' => $sku($code), 'yield_percentage' => $yield,
                'sequence' => $i + 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    /**
     * Maintenance (tracker 27, user decision 2026-12-13, PDF 6.6): the two spare items with their opening stock, the PM plan, and the three
     * work orders, all through the app's own services (create, schedule, start, spare issue, complete) with the test clock at the PDF time, so the
     * logs, downtime and the completion journal (Dr 5250 / Cr 1340, 2150, 2160) are the app's own. Work order numbers are set by hand (the PDF's
     * WO-2610-xxxx). Spare codes, uom, warehouse, the contractor's hours and rate, the number WO-2610-0005 and the 21 day PM interval are mine.
     * A failure in one step prints a red line and the rest goes on.
     */
    private function createMaintenance(Tenant $tenant): void
    {
        $admin = User::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('email', 'admin@example.com')->firstOrFail();
        $adminId = (int) $admin->id;
        $now = now();
        $yardId = (int) DB::table('warehouses')->where('tenant_id', $tenant->id)->where('code', 'RM-1')->value('id');
        $storesLedger = (string) DB::table('chart_of_accounts')->where('tenant_id', $tenant->id)->where('code', '1340')->value('id');
        $uomId = fn (string $code) => DB::table('uoms')->where('tenant_id', $tenant->id)->where('code', $code)->value('id');
        $machineId = fn (string $code): int => (int) DB::table('production_machines')->where('tenant_id', $tenant->id)->where('code', $code)->value('id');
        $clock = function (string $at) use ($admin): void {
            Carbon::setTestNow(Carbon::parse($at));
            Auth::setUser($admin);
        };

        // [sku, name, uom, price, min (= reorder point), max, on hand on 1 Oct]
        $spares = [
            ['SP-SEAL', 'P-101 seal kit', 'NOS', 38500, 1, 3, 2],
            ['SP-GASKET', 'Furnace tube gasket set', 'SET', 22000, 2, 4, 4],
        ];
        foreach ($spares as [$sku, $name, $uomCode, $price, $min, $max, $onHand]) {
            DB::table('products')->insert([
                'tenant_id' => $tenant->id, 'company_id' => $admin->company_id, 'branch_id' => $admin->branch_id,
                'sku' => $sku, 'name' => $name, 'type' => 'component', 'item_type' => 'Goods', 'supplier_method' => 'trade',
                'uom_id' => $uomId($uomCode), 'status' => 'active', 'track_batch' => 0, 'selling_price' => 0, 'cost_price' => $price,
                'reorder_point' => $min, 'inventory_account' => $storesLedger,
                'description' => "Maintenance spare (PDF 6.6). Minimum {$min}, maximum {$max}. Codes are the seeder's: the PDF gives none.",
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        try {
            $clock('2026-10-01 10:00:00');
            foreach ($spares as [$sku, , , $price, , , $onHand]) {
                $productId = (int) DB::table('products')->where('tenant_id', $tenant->id)->where('sku', $sku)->value('id');
                \App\Domains\Inventory\Services\StockService::recordInflow($tenant->id, $productId, $yardId, (float) $onHand, (float) $price, 'Opening Stock');
            }
        } catch (\Throwable $e) {
            $this->command?->error('Spare parts opening stock failed: ' . $e->getMessage());
        }

        // PM plan (PDF 6.6). "Every 500 run-hours" has no unit in the app (days, weeks, months only): 21 days = 500 h / 24 h.
        // Next due dates are counted from go-live (1 Oct 2026) and are replaced by the app when a work order linked to the schedule completes.
        $plan = [
            ['P-101A', 'P-101A lubrication and alignment (every 500 run-hours)', 'preventive', 'days', 21, 2, 'high'],
            ['P-101B', 'P-101B lubrication and alignment (every 500 run-hours)', 'preventive', 'days', 21, 2, 'high'],
            ['F-101', 'F-101 burner inspection (monthly)', 'preventive', 'months', 1, 4, 'high'],
            ['WB-1', 'WB-1 weighbridge calibration (every 6 months)', 'calibration', 'months', 6, 2, 'high'],
            ['FT-101', 'Flow meter FT-101 calibration (every 6 months)', 'calibration', 'months', 6, 2, 'medium'],
            ['FT-201', 'Flow meter FT-201 calibration (every 6 months)', 'calibration', 'months', 6, 2, 'medium'],
            ['FT-202', 'Flow meter FT-202 calibration (every 6 months)', 'calibration', 'months', 6, 2, 'medium'],
            ['FT-203', 'Flow meter FT-203 calibration (every 6 months)', 'calibration', 'months', 6, 2, 'medium'],
            ['FT-204', 'Flow meter FT-204 calibration (every 6 months)', 'calibration', 'months', 6, 2, 'medium'],
            ['FT-205', 'Flow meter FT-205 calibration (every 6 months)', 'calibration', 'months', 6, 2, 'medium'],
        ];
        $scheduleIds = [];
        try {
            $clock('2026-10-01 10:30:00');
            foreach ($plan as [$code, $name, $type, $freq, $every, $hours, $priority]) {
                $schedule = app(\App\Domains\Production\Services\PmScheduleService::class)->createSchedule($tenant->id, [
                    'machine_id' => $machineId($code), 'name' => $name, 'maintenance_type' => $type, 'frequency_type' => $freq,
                    'frequency_value' => $every, 'estimated_duration_hours' => $hours, 'priority' => $priority,
                ]);
                $scheduleIds[$code] = (int) $schedule->id;
            }
        } catch (\Throwable $e) {
            $this->command?->error('PM schedules failed: ' . $e->getMessage());
        }

        // Work orders. [number, machine, type, priority, PM schedule, problem, work done, created at, planned window (or null), started at,
        // spare issue at (or null), completed at, [worker name, hours, rate per hour], additional cost, additional cost is bought-in parts]
        $events = [
            ['WO-2610-0003', 'WB-1', 'calibration', 'medium', $scheduleIds['WB-1'] ?? null,
                'WB-1 weighbridge calibration (6 monthly). Certificate attached; the weighbridge is blocked if the calibration expires.',
                'WB-1 calibrated, certificate attached.',
                '2026-10-12 09:00:00', ['2026-10-12 10:00:00', '2026-10-12 11:00:00'], '2026-10-12 10:00:00', null, '2026-10-12 11:00:00',
                ['Calibration agency', 1, 6000], 0, false],
            ['WO-2610-0005', 'F-101', 'preventive', 'high', $scheduleIds['F-101'] ?? null,
                'F-101 furnace preventive maintenance (monthly burner inspection) before the run.',
                'Burner inspected, PM consumables used.',
                '2026-10-16 08:00:00', ['2026-10-16 08:00:00', '2026-10-16 12:00:00'], '2026-10-16 08:00:00', null, '2026-10-16 12:00:00',
                ['Maintenance contractor', 4, 0], 36500, true],
            ['WO-2610-0007', 'P-101A', 'breakdown', 'high', null,
                'P-101A seal leak (failure code SEAL-LEAK). Standby pump P-101B takes over, production loss nil.',
                'P-101A mechanical seal replaced with a seal kit from stores. Contractor labour includes the other PM visits in the run.',
                '2026-10-20 14:10:00', null, '2026-10-20 14:10:00', '2026-10-20 14:20:00', '2026-10-20 16:40:00',
                ['Maintenance contractor', 30, 1500], 0, false],
        ];

        $workOrders = app(\App\Domains\Production\Services\MaintenanceWorkOrderService::class);
        $spareService = app(\App\Domains\Production\Services\MaintenanceSpareService::class);
        $sealId = (int) DB::table('products')->where('tenant_id', $tenant->id)->where('sku', 'SP-SEAL')->value('id');

        try {
            foreach ($events as [$number, $machine, $type, $priority, $scheduleId, $problem, $work, $createdAt, $window, $startedAt, $spareAt, $completedAt, $worker, $additional, $boughtIn]) {
                try {
                    $clock($createdAt);
                    // db:seed runs seeders unguarded; the work order insert would then try to write the
                    // 'assignments' array as a column. The app itself is guarded, so guard for this call.
                    $wasUnguarded = \Illuminate\Database\Eloquent\Model::isUnguarded();
                    \Illuminate\Database\Eloquent\Model::reguard();
                    try {
                        $wo = $workOrders->createWorkOrder($tenant->id, [
                            'work_order_number' => $number, 'machine_id' => $machineId($machine), 'pm_schedule_id' => $scheduleId,
                            'type' => $type, 'priority' => $priority, 'problem_description' => $problem,
                            'company_id' => $admin->company_id, 'branch_id' => $admin->branch_id,
                            'assignments' => [[
                                'assignment_type' => 'external', 'technician_name' => $worker[0],
                                'expected_work_hours' => $worker[1], 'hourly_rate' => $worker[2],
                            ]],
                        ], $adminId);
                    } finally {
                        if ($wasUnguarded) {
                            \Illuminate\Database\Eloquent\Model::unguard();
                        }
                    }
                    $assignmentId = (int) $wo->assignments->first()->id;

                    if ($window !== null) {
                        $workOrders->scheduleWorkOrder($wo->id, $tenant->id, $window[0], $window[1], null, $adminId);
                    }

                    $clock($startedAt);
                    $workOrders->startWorkOrder($wo->id, $tenant->id, $adminId);

                    if ($spareAt !== null) {
                        $clock($spareAt);
                        $request = $spareService->addSpareRequest($wo->id, $tenant->id, $sealId, $yardId, 1.0);
                        $spareService->issueSparePart($request->id, $tenant->id, 1.0, $adminId);
                    }

                    $clock($completedAt);
                    $workOrders->completeWorkOrder(
                        id: $wo->id, tenantId: $tenant->id, userId: $adminId, workPerformed: $work, completedAt: $completedAt,
                        additionalCost: (float) $additional, externalPartsPurchased: $boughtIn,
                        assignmentsData: [['id' => $assignmentId, 'worked_hours' => $worker[1], 'hourly_rate' => $worker[2]]],
                    );
                } catch (\Throwable $e) {
                    $this->command?->error("Maintenance work order {$number} failed: " . $e->getMessage());
                }
            }
        } finally {
            Carbon::setTestNow();
            if (method_exists(Auth::guard(), 'forgetUser')) {
                Auth::guard()->forgetUser();
            }
        }
    }

    /**
     * The production run CT-2610-01 (tracker 29, PDF 6.1, 6.2, 6.5, S14): 600 MT of crude tar through the joint-run service, step by step with
     * the test clock at the PDF times, so the order, the material requests and issues, the tank movements, receipts, batches and the genealogy
     * are the app's own records. 15 shifts of 40 MT (C 00-08, A 08-16, B 16-24, 18-22 Oct): the first 10 shifts draw from T-101 (lot A, 400 MT),
     * the last 5 from T-102 (lot B1, 200 MT, 50 MT stays). Each shift is posted at its end. The shift split of 18 Oct is the PDF's; the PDF gives
     * only daily figures for the other days, so those are split evenly in tenths (my assumption, daily totals are the PDF's exactly) and the loss
     * of a shift is what is left of its 40 MT. The run is closed on 22 Oct 23:50 (the last shift B ends 23:45; the composite is released the same night): the pitch batches PT301-L01 (days 1-3) and PT301-L02 (days 4-5)
     * merge into PT301-COMP, and the yield variance (abnormal loss 5.4 MT) is left PENDING approval, as the PDF says. Nothing is posted to Accounting.
     * A failure prints a red line and the seeding goes on.
     */
    private function createProductionRun(Tenant $tenant): void
    {
        $admin = User::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('email', 'admin@example.com')->firstOrFail();
        $adminId = (int) $admin->id;
        $service = app(\App\Domains\Production\Services\JointProductionService::class);
        $sku = fn (string $code): int => (int) DB::table('products')->where('tenant_id', $tenant->id)->where('sku', $code)->value('id');
        $tank = fn (string $code): int => (int) DB::table('tanks')->where('tenant_id', $tenant->id)->where('code', $code)->value('id');
        $clock = function (string $at) use ($admin): void {
            Carbon::setTestNow(Carbon::parse($at));
            Auth::setUser($admin);
        };

        // light oil, naphthalene oil, wash oil, anthracene oil, pitch per day; water and loss per day (PDF 6.2, loss is only checked)
        $days = [
            '2026-10-18' => ['FG-LO' => 0.7, 'FG-NO' => 13.0, 'FG-WO' => 8.4, 'FG-AO' => 21.0, 'FG-CTP' => 70.8, 'water' => 3.0, 'loss' => 3.1],
            '2026-10-19' => ['FG-LO' => 0.7, 'FG-NO' => 13.2, 'FG-WO' => 8.4, 'FG-AO' => 21.0, 'FG-CTP' => 70.8, 'water' => 3.0, 'loss' => 2.9],
            '2026-10-20' => ['FG-LO' => 0.8, 'FG-NO' => 13.4, 'FG-WO' => 8.4, 'FG-AO' => 21.0, 'FG-CTP' => 70.8, 'water' => 3.0, 'loss' => 2.6],
            '2026-10-21' => ['FG-LO' => 0.7, 'FG-NO' => 13.3, 'FG-WO' => 8.4, 'FG-AO' => 21.0, 'FG-CTP' => 70.8, 'water' => 3.0, 'loss' => 2.8],
            '2026-10-22' => ['FG-LO' => 0.7, 'FG-NO' => 13.1, 'FG-WO' => 8.4, 'FG-AO' => 21.0, 'FG-CTP' => 70.8, 'water' => 3.0, 'loss' => 3.0],
        ];
        // the PDF's own split of 18 Oct (light oil, naphthalene oil per shift C, A, B; the others are equal)
        $pdfSplit = ['FG-LO' => [0.2, 0.3, 0.2], 'FG-NO' => [4.3, 4.3, 4.4]];
        // [shift code, start, end]
        $shifts = [['C', '00:00:00', '08:00:00'], ['A', '08:00:00', '16:00:00'], ['B', '16:00:00', '23:45:00']];

        try {
            $clock('2026-10-17 18:00:00');
            $bomId = (int) DB::table('production_boms')->where('tenant_id', $tenant->id)->where('bom_number', 'BOM-CT-DIST')->value('id');
            $order = $service->createRun($tenant->id, $adminId, [
                'bom_id' => $bomId, 'quantity' => 600, 'order_number' => 'CT-2610-01', 'start_date' => '2026-10-18', 'end_date' => '2026-10-22',
            ]);
            $this->command?->line("  Run {$order->order_number}: 600 MT, joint BOM BOM-CT-DIST");

            $shiftNo = 0;
            $dayNo = 0;
            foreach ($days as $date => $day) {
                $dayNo++;
                // split the day's product totals into 3 shifts in tenths (the PDF's split on day 1)
                $parts = [];
                foreach (['FG-LO', 'FG-NO', 'FG-WO', 'FG-AO', 'FG-CTP', 'water'] as $key) {
                    if ($dayNo === 1 && isset($pdfSplit[$key])) {
                        $parts[$key] = $pdfSplit[$key];
                        continue;
                    }
                    $tenths = (int) round($day[$key] * 10);
                    $base = intdiv($tenths, 3);
                    $extra = $tenths - $base * 3;
                    $parts[$key] = [];
                    for ($i = 0; $i < 3; $i++) {
                        // the extra tenths go to the last shifts, so the first shifts make the least
                        $parts[$key][] = ($base + ($i >= 3 - $extra ? 1 : 0)) / 10;
                    }
                }

                foreach ($shifts as $i => [$code, $start, $end]) {
                    $shiftNo++;
                    $tankCode = $shiftNo <= 10 ? 'T-101' : 'T-102';

                    $clock("{$date} {$start}");
                    $log = $service->chargeShift($order, $date, $code, $tank($tankCode), 40.0, $adminId);

                    $clock("{$date} {$end}");
                    $outputs = [];
                    foreach (['FG-LO', 'FG-NO', 'FG-WO', 'FG-AO', 'FG-CTP'] as $key) {
                        $outputs[$sku($key)] = $parts[$key][$i];
                    }
                    $water = $parts['water'][$i];
                    $loss = round(40.0 - array_sum($outputs) - $water, 4);
                    $service->postShiftOutput($log, $outputs, $water, $loss, $adminId);
                }
                $this->command?->line("  Run {$order->order_number}: {$date} shifts C, A, B charged and posted");
            }

            $clock('2026-10-22 23:50:00');
            $run = $service->closeRun($order->fresh(), $adminId); // hours = 15 shifts x 8 h = 120
            $this->command?->line("  Run {$order->order_number} closed: abnormal loss {$run->abnormal_loss_qty} MT, approval {$run->variance_status}");
            // PDF J6 carries the 5.4 MT abnormal loss (169,020): approved here so the finished goods have their cost (the user approves it by hand in a new run)
            if ($run->variance_status === \App\Domains\Production\Models\ProductionJointRun::VARIANCE_PENDING) {
                $clock('2026-10-23 09:00:00');
                $run = $service->decideVariance($order->fresh(), true, null, $adminId);
                $this->command?->line("  Abnormal loss approved: {$run->abnormal_loss_value}; costing {$run->costing_status}, total cost {$run->total_cost}, average per MT {$run->avg_cost_per_mt}");
            }
        } catch (\Throwable $e) {
            $this->command?->error('Production run failed: ' . $e->getMessage());
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * Laboratory QC of the run (tracker 30, PDF 6.4, QC-02, QC-03): through the lab service with the test clock at the PDF dates.
     *  - The softening-point apparatus SP-APP (a laboratory machine) with its 6 monthly calibration schedule, next due 15 Dec 2026: result entry
     *    on a sample that uses it blocks once that date has passed. The PDF names the apparatus but gives no code (SP-APP is mine).
     *  - In-process pitch samples: 19 Oct days 1-3 (212.4 MT, batch PT301-L01) SP 108 pass; 21 Oct days 4-5 (141.6 MT, batch PT301-L02) SP 103,
     *    out of spec: alert in the event log, the batch stays in quarantine.
     *  - Release samples on 22 Oct and their Certificates of Analysis, numbered by the app CoA-2610-001..005: the pitch composite PT301-COMP
     *    (SP 106.0 = weighted average of the two parent batches, worked out by the app; QI 8.4, coking value 58.2, ash 0.21 are the PDF's),
     *    naphthalene oil 52.0, wash oil IBP 232 / FBP 296, anthracene oil 1.118, light oil water 0.2. Releasing a CoA moves the batch from
     *    quarantine to released (the composite releases PT301-L01 and PT301-L02, the stock batches it was merged from).
     * The PDF gives no hour for the samples (mine: 10:00 in-process, 23:55 onward on 22 Oct) and no sample numbers (LS-yymm-nnn is mine).
     * A failure prints a red line and the seeding goes on.
     */
    private function createLabQc(Tenant $tenant): void
    {
        $admin = User::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('email', 'admin@example.com')->firstOrFail();
        $adminId = (int) $admin->id;
        $lab = app(\App\Domains\Production\Services\LabQcService::class);
        $clock = function (string $at) use ($admin): void {
            Carbon::setTestNow(Carbon::parse($at));
            Auth::setUser($admin);
        };

        try {
            $clock('2026-10-01 10:45:00');
            $apparatus = DB::table('production_machines')->insertGetId([
                'tenant_id' => $tenant->id, 'code' => 'SP-APP', 'name' => 'Softening-point apparatus', 'machine_type' => 'Laboratory instrument',
                'status' => 'active', 'next_maintenance_due_date' => '2026-12-15', 'created_at' => now(), 'updated_at' => now(),
            ]);
            app(\App\Domains\Production\Services\PmScheduleService::class)->createSchedule($tenant->id, [
                'machine_id' => $apparatus, 'name' => 'Softening-point apparatus calibration (every 6 months)', 'maintenance_type' => 'calibration',
                'frequency_type' => 'months', 'frequency_value' => 6, 'estimated_duration_hours' => 2, 'priority' => 'medium', 'next_due_date' => '2026-12-15',
            ]);
        } catch (\Throwable $e) {
            $this->command?->error('Softening-point apparatus failed: ' . $e->getMessage());

            return;
        }

        $batch = fn (string $number) => \App\Domains\Production\Models\ProductionBatch::where('tenant_id', $tenant->id)->where('batch_number', $number)->first();
        $param = function (int $productId, string $name) use ($lab, $tenant) {
            return $lab->planFor($tenant->id, $productId)?->parameters->firstWhere('name', $name);
        };

        try {
            // in-process pitch samples (softening point only)
            foreach ([['2026-10-19 10:00:00', 'PT301-L01', 212.4, 108.0], ['2026-10-21 10:00:00', 'PT301-L02', 141.6, 103.0]] as [$at, $number, $qty, $sp]) {
                $clock($at);
                $b = $batch($number);
                $sample = $lab->registerSample($tenant->id, [
                    'sample_type' => 'in_process', 'production_batch_id' => $b->id, 'quantity_mt' => $qty, 'machine_id' => $apparatus,
                ], $adminId);
                $lab->enterResults($sample, [['parameter_id' => $param($b->product_id, 'Softening point °C')->id, 'value' => $sp]], $adminId);
                $this->command?->line("  Lab sample {$sample->sample_number} {$number}: SP {$sp} -> " . ($sp >= 105 ? 'pass' : 'OUT OF SPEC, alert'));
            }

            // release samples and CoAs: [time, batch number, [[parameter, label, value]...], instrument]
            $pitchId = (int) DB::table('products')->where('tenant_id', $tenant->id)->where('sku', 'FG-CTP')->value('id');
            $releases = [
                ['2026-10-22 23:55:00', 'PT301-COMP', [['Softening point °C', null, 'avg'], ['Quinoline insolubles %', null, 8.4], ['Coking value %', null, 58.2], ['Ash %', null, 0.21]], $apparatus],
                ['2026-10-22 23:56:00', 'FG-NO-CT-2610-01', [['Naphthalene %', null, 52.0]], null],
                ['2026-10-22 23:57:00', 'FG-WO-CT-2610-01', [['Distillation range °C', 'IBP', 232.0], ['Distillation range °C', 'FBP', 296.0]], null],
                ['2026-10-22 23:58:00', 'FG-AO-CT-2610-01', [['Density @ 20°C', null, 1.118]], null],
                ['2026-10-22 23:59:00', 'FG-LO-CT-2610-01', [['Water %', null, 0.2]], null],
            ];
            foreach ($releases as [$at, $number, $readings, $instrument]) {
                $clock($at);
                $b = $batch($number);
                $sample = $lab->registerSample($tenant->id, ['sample_type' => 'release', 'production_batch_id' => $b->id, 'quantity_mt' => (float) $b->actual_quantity, 'machine_id' => $instrument], $adminId);
                $rows = [];
                foreach ($readings as [$name, $label, $value]) {
                    $p = $param($b->product_id, $name);
                    $calculated = $value === 'avg';
                    if ($calculated) {
                        $value = $lab->weightedAverageFromParents($b, (int) $p->id);
                    }
                    $rows[] = ['parameter_id' => $p->id, 'label' => $label, 'value' => $value, 'calculated' => $calculated];
                }
                $sample = $lab->enterResults($sample, $rows, $adminId);
                $coa = $lab->issueCoa($sample, $adminId);
                $this->command?->line("  {$coa->coa_number} {$number}: released");
            }
        } catch (\Throwable $e) {
            $this->command?->error('Lab QC failed: ' . $e->getMessage());
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * PDF 8.1 dispatch plan: 21 vehicles, tickets D-0001 to D-0021 in date order, one invoice per vehicle (PDF 8.2), the D-0005 short unloading
     * (24.88 of 25.00 MT, credit note 0.12 MT = 4,320 + GST = 5,097.60) and the C-01 receipt of 12 Nov (10,620,000 less that credit note).
     *  - PDF: dates and product mix (24 Oct 3, 25 Oct 5, 26 Oct 4, 28 Oct 6, 30 Oct 2, 31 Oct 1), net MT per vehicle (pitch 25, naphthalene oil 20,
     *    anthracene oil 18, wash oil 20, light oil 3), D-0001/D-0003/D-0005/D-0006 gross and tare, the D-0005 unloaded 24.88, the C-01 receipt.
     *  - Mine (the PDF lists only four tickets): the order of products inside a day, the vehicle numbers, the driver names, the gross and tare of
     *    every ticket except those four (tare 14.10 MT, 14.20 MT for naphthalene oil, 14.05 for anthracene oil, light oil on a small truck
     *    gross 11.00 / tare 8.00), the 26 Oct unloading date of D-0005. Ticket and invoice amounts are exact (net MT x rate + 18% GST).
     *  - Collections of C-02..C-05 are NOT seeded: the PDF gives no date or amount for them (open question to the user).
     * Every ticket goes through the real service (blocks, dispatch order, ship, COGS, invoice, advance, sandbox IRN and e-way bill); a refused
     * ticket is reported, not hidden.
     */
    private function createDispatches(Tenant $tenant): void
    {
        $admin = User::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('email', 'admin@example.com')->firstOrFail();
        $service = app(\App\Domains\Weighbridge\Services\DispatchTicketService::class);

        // [date, SO number, product sku, gross MT, tare MT]
        $ct = ['FG-CTP', 25.0, 14.10]; $no = ['FG-NO', 20.0, 14.20]; $ao = ['FG-AO', 18.0, 14.05]; $wo = ['FG-WO', 20.0, 14.10]; $lo = ['FG-LO', 3.0, 8.0];
        $plan = [
            ['2026-10-24', '101', $ct, 39.10, 14.10], ['2026-10-24', '101', $ct], ['2026-10-24', '102', $no, 34.20, 14.20],
            ['2026-10-25', '101', $ct], ['2026-10-25', '101', $ct, 39.05, 14.05], ['2026-10-25', '103', $ao, 32.05, 14.05], ['2026-10-25', '103', $ao], ['2026-10-25', '104', $wo],
            ['2026-10-26', '101', $ct], ['2026-10-26', '101', $ct], ['2026-10-26', '102', $no], ['2026-10-26', '103', $ao],
            ['2026-10-28', '101', $ct], ['2026-10-28', '101', $ct], ['2026-10-28', '103', $ao], ['2026-10-28', '103', $ao], ['2026-10-28', '104', $wo], ['2026-10-28', '105', $lo],
            ['2026-10-30', '101', $ct], ['2026-10-30', '102', $no],
            ['2026-10-31', '101', $ct],
        ];

        $made = 0;
        // db:seed runs seeders unguarded; DispatchOrderService::createDispatchOrder updates 'status' on
        // DispatchOrderItem (which has no 'status' column and relies on $fillable guarding in app code).
        $wasUnguarded = \Illuminate\Database\Eloquent\Model::isUnguarded();
        \Illuminate\Database\Eloquent\Model::reguard();
        try {
            foreach ($plan as $i => $row) {
                [$date, $soNumber, [$sku, $netMt, $defaultTare]] = $row;
                $tare = $row[4] ?? $defaultTare;
                $gross = $row[3] ?? round($tare + $netMt, 2);

                Carbon::setTestNow(Carbon::parse($date . ' ' . sprintf('%02d:%02d:00', 9 + intdiv($i % 6, 2), ($i % 2) * 30)));
                Auth::setUser($admin);

                $orderId = DB::table('sales_orders')->where('tenant_id', $tenant->id)->where('sales_order_number', $soNumber)->value('id');
                $productId = DB::table('products')->where('tenant_id', $tenant->id)->where('sku', $sku)->value('id');
                $tankId = DB::table('tanks')->where('tenant_id', $tenant->id)->where('product_id', $productId)->orderBy('code')->value('id');

                try {
                    $ticket = $service->createTicket((int) $tenant->id, [
                        'ticket_date' => $date,
                        'vehicle_number' => sprintf('OD02 AB %04d', 1001 + $i),
                        'driver_name' => 'Driver ' . ($i + 1),
                        'sales_order_id' => (int) $orderId,
                        'product_id' => (int) $productId,
                        'tank_id' => (int) $tankId,
                        'gross_kg' => $gross * 1000,
                        'tare_kg' => $tare * 1000,
                        'vehicle_capacity_kg' => 26000,
                        'in_time' => Carbon::now()->subMinutes(20)->toDateTimeString(),
                    ], (int) $admin->id);
                    $service->ship($ticket, (int) $admin->id);
                    $made++;

                    // PDF 8.3: C-01 on D-0005 dispatched 25.00, customer unloaded 24.88
                    if ($ticket->ticket_number === 'D-0005') {
                        $service->recordUnloading($ticket->refresh(), 24.88, (int) $admin->id, '2026-10-26');
                    }
                } catch (\Throwable $e) {
                    $this->command?->error('Dispatch ' . ($i + 1) . " ({$date} SO-{$soNumber}) failed: " . $e->getMessage());
                }
            }

            // Collections the PDF dates (S17 / 8.3): each RTGS settles every open invoice of that customer's order, net of advance and credit note.
            //  C-01 12 Nov: 10,620,000 less the 5,097.60 credit note = 10,614,902.40 (10 invoices).
            //  C-02 14 Nov: PDF line is "net of S5 credit note" (S5 is an overlay, not in this build), so the full 3,186,000 of its 3 invoices is received.
            //  C-03 20 Nov: 2,973,600, the balance after the 743,400 advance (5 invoices).
            //  C-04 and C-05: the PDF has no collection (C-04 stays open on 1 Dec; C-05 is nil after its advance).
            // User 2026-12-09: collections skipped for now (PDF 8.4 has no collection journal, only J9 advances). Add rows back to seed them:
            //   ['101', '2026-11-12', 10, 'C-01 ...'], ['102', '2026-11-14', 3, 'C-02 ...'], ['103', '2026-11-20', 5, 'C-03 ...']
            $collections = [];
            foreach ($collections as [$soNumber, $payDate, $expected, $note]) {
                Carbon::setTestNow(Carbon::parse($payDate . ' 11:00:00'));
                $order = DB::table('sales_orders')->where('tenant_id', $tenant->id)->where('sales_order_number', $soNumber)->first();
                $invoices = \App\Domains\Sales\Models\Invoice::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('sales_order_id', $order->id)
                    ->where('balance_due', '>', 0)->orderBy('id')->get();
                $allocations = $invoices->mapWithKeys(fn ($inv) => [$inv->id => (float) $inv->balance_due])->all();
                if (count($allocations) !== $expected) {
                    $this->command?->error("SO-{$soNumber} receipt not made: expected {$expected} open invoices, found " . count($allocations) . '.');
                    continue;
                }
                $received = round(array_sum($allocations), 2);
                app(\App\Domains\Sales\Services\CustomerPaymentService::class)->receive([
                    'tenant_id' => $tenant->id, 'company_id' => $order->company_id, 'branch_id' => $order->branch_id, 'customer_id' => $order->customer_id,
                    'payment_date' => $payDate, 'payment_method' => 'Bank Transfer', 'amount' => $received,
                    'bank_account_id' => DB::table('chart_of_accounts')->where('tenant_id', $tenant->id)->where('code', '1110')->value('id'),
                    'reference_no' => 'RTGS ' . Carbon::parse($payDate)->format('j M'), 'notes' => 'RTGS from ' . $note . '.',
                    'allocations' => $allocations,
                ]);
                $this->command?->info("  Receipt SO-{$soNumber} {$payDate}: " . number_format($received, 2) . ' against ' . count($allocations) . ' invoices');
            }
            $this->command?->info("Dispatches: {$made} of " . count($plan) . ' vehicles shipped and invoiced.');
        } finally {
            if ($wasUnguarded) {
                \Illuminate\Database\Eloquent\Model::unguard();
            }
            Carbon::setTestNow();
        }
    }
    /**
     * DCS / SCADA data of the run CT-2610-01 (PDF 6.3, 11, S14, PRD-04; tracker 28). The tag list, 120 hourly records (18 Oct 00:00 to 22 Oct 23:00)
     * of the five tags of the PDF hourly table, the FT-101 totalizer, the 20 Oct data gap and the 21 Oct alarm.
     *  - PDF: the five hourly rows of 18 Oct 08:00-12:00, FT-101 totalizer 118,420.0 and 119,021.2 (601.2 MT), the 20 Oct 11:00 and 12:00 gap
     *    filled at 5.0 MT/h with reason COMM-LOSS and approval, the TI-201 alarm of 372 C for 2 minutes on 21 Oct 03:20, the 0.998 calibration
     *    factor of FT-101 from 24 Oct, pitch 2.95 MT/h (70.8 MT/day).
     *  - Mine (the PDF gives only the five rows): every other hourly value is generated around the normal value inside the normal band, and the
     *    generated FT-101 hours add up to the totalizer (601.2) and the FT-205 hours to the pitch 354.0 MT, so the reconciliation shows the PDF's
     *    0.20% for FT-101. The normal bands, the 370 C alarm limit, the 4.9 to 5.1 band of FT-101 and the substitution of FT-205 (same missing
     *    record, 2.95 MT/h) are assumptions. TI-201, TI-301 and PI-101 stay Bad on the gap hours (a temperature is never "substituted" by
     *    the charge rule), so the gap can be filled live on the Hourly Sheet.
     */
    private function createDcs(Tenant $tenant): void
    {
        $admin = User::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('email', 'admin@example.com')->firstOrFail();
        $now = now();
        $run = 'CT-2610-01';
        $machineId = fn (string $code) => DB::table('production_machines')->where('tenant_id', $tenant->id)->where('code', $code)->value('id');
        $productId = fn (string $sku) => DB::table('products')->where('tenant_id', $tenant->id)->where('sku', $sku)->value('id');

        // [code, name, parameter, unit, normal min, normal max, alarm low, alarm high, product sku, in hourly sheet, ERP use]
        $tags = [
            ['FT-101', 'Feed flow', 'feed_flow', 'MT/h', 4.9, 5.1, null, null, 'RM-001', true, 'Totalizer gives the backflush charge quantity'],
            ['TI-201', 'Furnace outlet temperature', 'temperature', '°C', 350, 365, null, 370, null, true, 'Process parameter log'],
            ['TI-301', 'Column top temperature', 'temperature', '°C', 210, 220, null, null, null, true, 'Log'],
            ['PI-101', 'Column pressure', 'pressure', 'bar', 0.10, 0.20, null, null, null, true, 'Log'],
            ['FT-201', 'Light oil flow', 'product_flow', 'MT/h', null, null, null, null, 'FG-LO', false, 'Shift-wise output posting'],
            ['FT-202', 'Naphthalene oil flow', 'product_flow', 'MT/h', null, null, null, null, 'FG-NO', false, 'Shift-wise output posting'],
            ['FT-203', 'Wash oil flow', 'product_flow', 'MT/h', null, null, null, null, 'FG-WO', false, 'Shift-wise output posting'],
            ['FT-204', 'Anthracene oil flow', 'product_flow', 'MT/h', null, null, null, null, 'FG-AO', false, 'Shift-wise output posting'],
            ['FT-205', 'Pitch flow', 'product_flow', 'MT/h', 2.8, 3.1, null, null, 'FG-CTP', true, 'Shift-wise output posting'],
            ['LT-201', 'Tank level T-201 (light oil)', 'level', 'mm', null, null, null, null, null, false, 'Dip reconciliation'],
            ['LT-202', 'Tank level T-202', 'level', 'mm', null, null, null, null, null, false, 'Dip reconciliation'],
            ['LT-203', 'Tank level T-203', 'level', 'mm', null, null, null, null, null, false, 'Dip reconciliation'],
            ['LT-204', 'Tank level T-204', 'level', 'mm', null, null, null, null, null, false, 'Dip reconciliation'],
            ['PT-301', 'Hot pitch tank level', 'level', 'mm', null, null, null, null, null, false, 'Dip reconciliation'],
        ];
        $tagIds = [];
        foreach ($tags as $i => [$code, $name, $parameter, $unit, $min, $max, $low, $high, $sku, $sheet, $erpUse]) {
            $tagIds[$code] = DB::table('production_dcs_tags')->insertGetId([
                'tenant_id' => $tenant->id, 'machine_id' => $machineId($code), 'product_id' => $sku ? $productId($sku) : null,
                'code' => $code, 'name' => $name, 'parameter' => $parameter, 'unit' => $unit, 'normal_min' => $min, 'normal_max' => $max,
                'alarm_low' => $low, 'alarm_high' => $high, 'is_flow' => in_array($parameter, ['feed_flow', 'product_flow'], true) ? 1 : 0,
                'in_hourly_sheet' => $sheet ? 1 : 0, 'sort_order' => $i + 1,
                // PDF S15: FT-101 is calibrated with +0.20% error during the 23 Oct shutdown, factor 0.998 effective 24 Oct.
                'correction_factor' => $code === 'FT-101' ? 0.998 : 1, 'correction_effective_from' => $code === 'FT-101' ? '2026-10-24' : null,
                'erp_use' => $erpUse, 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        // Hourly series in whole ticks (flows and pressure 1/100, temperatures 1/1). index = hours since 18 Oct 00:00.
        $series = function (array $fixed, int $avg, array $pattern, ?int $target = null): array {
            $vals = [];
            for ($i = 0; $i < 120; $i++) {
                $vals[$i] = $fixed[$i] ?? $avg + $pattern[$i % count($pattern)];
            }
            if ($target !== null) {
                $free = array_values(array_diff(range(0, 119), array_keys($fixed)));
                $residual = $target - array_sum($vals);
                for ($k = 0; $residual !== 0; $k++) {
                    $idx = $free[($k * 17) % count($free)];
                    $step = $residual > 0 ? 1 : -1;
                    $vals[$idx] += $step;
                    $residual -= $step;
                }
            }

            return $vals;
        };
        $gapA = 2 * 24 + 11; // 20 Oct 11:00
        $gapB = 2 * 24 + 12; // 20 Oct 12:00
        $plan = [
            // tag => [ticks per unit, series]
            'FT-101' => [100, $series([8 => 502, 9 => 498, 10 => 501, 11 => 500, 12 => 499, $gapA => 500, $gapB => 500], 501, [1, -1, 0, 2, -2, 0], 60120)],
            'TI-201' => [1, $series([8 => 358, 9 => 359, 10 => 357, 11 => 360, 12 => 358], 358, [0, 1, -1, 2, -2, 1, -1, 0])],
            'TI-301' => [1, $series([8 => 214, 9 => 215, 10 => 214, 11 => 216, 12 => 214], 215, [0, -1, 1, 0, 1, -1])],
            'PI-101' => [100, $series([8 => 14, 9 => 15, 10 => 15, 11 => 14, 12 => 14], 15, [0, 0, 1, -1, 0, 0, 1, -1])],
            'FT-205' => [100, $series([8 => 296, 9 => 294, 10 => 295, 11 => 295, 12 => 295, $gapA => 295, $gapB => 295], 295, [1, -1, 0, 0, 1, -1], 35400)],
        ];

        $start = Carbon::parse('2026-10-18 00:00:00');
        $rows = [];
        $substitutedIds = [];
        foreach ($plan as $code => [$scale, $vals]) {
            foreach ($vals as $i => $ticks) {
                $at = $start->copy()->addHours($i)->format('Y-m-d H:00:00');
                $isGap = $i === $gapA || $i === $gapB;
                $substituted = $isGap && in_array($code, ['FT-101', 'FT-205'], true);
                $rows[] = [
                    'tenant_id' => $tenant->id, 'tag_id' => $tagIds[$code], 'run_reference' => $run, 'reading_at' => $at,
                    'value' => ($isGap && !$substituted) ? null : round($ticks / $scale, 4),
                    'quality' => $substituted ? 'substituted' : ($isGap ? 'bad' : 'good'),
                    'source' => $substituted ? 'substituted' : 'manual',
                    'original_quality' => $substituted ? 'bad' : null,
                    'reason_code' => $substituted ? 'COMM-LOSS' : null,
                    'remarks' => $isGap ? 'DCS to ERP link down, hourly record missing (PDF 6.3).' . ($substituted ? ' Filled at the normal rate.' : '') : null,
                    'entered_by' => $admin->id, 'created_at' => $now, 'updated_at' => $now,
                ];
            }
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('production_dcs_readings')->insert($chunk);
        }

        // FT-101 totalizer (PDF 6.3): 118,420.0 on 18 Oct 00:00 and 119,021.2 on 23 Oct 00:00 = 601.2 MT against 600.0 charged.
        foreach ([['2026-10-18 00:00:00', 118420.0], ['2026-10-23 00:00:00', 119021.2]] as [$at, $value]) {
            DB::table('production_dcs_totalizers')->insert([
                'tenant_id' => $tenant->id, 'tag_id' => $tagIds['FT-101'], 'run_reference' => $run, 'reading_at' => $at, 'value' => $value,
                'remarks' => 'PDF 6.3', 'entered_by' => $admin->id, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $service = app(\App\Domains\Production\Services\DcsDataService::class);
        try {
            // The supervisor approves the substituted hours (event log entry written by the service), then the alarm is logged.
            Carbon::setTestNow(Carbon::parse('2026-10-20 18:00:00'));
            Auth::setUser($admin);
            $ids = DB::table('production_dcs_readings')->where('tenant_id', $tenant->id)->where('quality', 'substituted')->pluck('id')->all();
            $service->approveSubstitutions($tenant->id, (int) $admin->id, $ids);

            Carbon::setTestNow(Carbon::parse('2026-10-21 03:30:00'));
            $service->logAlarm(
                $tenant->id, (int) $admin->id, $tagIds['TI-201'], Carbon::parse('2026-10-21 03:20:00'), 2, 'high', 372.0, null, 'warning', $run, null,
                'Furnace outlet temperature high alarm (PDF 6.3). Event log only, no effect on posting.'
            );
        } catch (\Throwable $e) {
            $this->command?->error('DCS approval or alarm failed: ' . $e->getMessage());
        } finally {
            Carbon::setTestNow();
            if (method_exists(Auth::guard(), 'forgetUser')) {
                Auth::guard()->forgetUser();
            }
        }
    }

    /**
     * PDF 5.2 to 5.4 (tracker items 18 and 19): the 28 crude tar tankers received 13-17 Oct 2026, run through the app's own services in the
     * real order and as the real users, with the clock (Carbon test time) set to the receipt day, so numbers and dates look like a live receipt:
     * Weighbridge Operator makes the ticket, QC Analyst opens the incoming inspection and enters the 4 results, QC Head approves it (a fail raises
     * the NCR), the decision is read from it, a rejected tanker is sent back (return challan + gate pass) and leaves, then the Receipt Clerk posts
     * one GRN per PO into Tank Farm. WB-0001..0016 are PO-A (V-01), WB-0017..0028 are PO-B (V-02), 25.00 MT net each; WB-0017 and WB-0018 fail
     * on water (6.8 against max 4.0). Weights, vehicles and lab rows marked PDF come from the PDF (5.3, 5.4, QC-01); everything else is dummy.
     * NOT seeded: the debit note (its GST needs a vendor bill with a tax rate, see tracker 19) and the exception lines of the demo script.
     * A failure in one tanker prints a red line and the loop goes on, so the rest of the demo data is never lost.
     */
    private function createReceipts(Tenant $tenant): void
    {
        $weighbridge = app(WeighbridgeService::class);
        $inspections = app(QualityInspectionService::class);

        $user = fn (string $email): User => User::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('email', $email)->firstOrFail();
        $operator = $user('weighbridge@example.com');
        $analyst = $user('qc.analyst@example.com');
        $head = $user('qc.head@example.com');
        $clerk = $user('receipt.clerk@example.com');
        $cfo = $user('cfo@example.com');
        // The services run as Admin: a role user only sees the rows the data scope allows (the operator cannot see POs made by the Purchase Head).
        // Who did each step is still stored by id (operator, analyst, head); only the GRN and bill creator fields show Admin.
        $admin = $user('admin@example.com');

        $productId = (int) DB::table('products')->where('tenant_id', $tenant->id)->where('sku', 'RM-001')->value('id');
        $farmId = (int) DB::table('warehouses')->where('tenant_id', $tenant->id)->where('code', 'TF-1')->value('id');
        $poIds = [
            'A' => (int) DB::table('purchase_orders')->where('tenant_id', $tenant->id)->where('purchase_order_number', 'PO-A')->value('id'),
            'B' => (int) DB::table('purchase_orders')->where('tenant_id', $tenant->id)->where('purchase_order_number', 'PO-B')->value('id'),
        ];

        // Lab rows per ticket: [water %, density @ 20 C, toluene insolubles %, ash %]. PDF: 1, 9, 16, 17, 18, 19, 28. The rest is dummy, inside the PDF ranges.
        $lab = [
            1 => [3.1, 1.186, 4.9, 0.18], 2 => [3.3, 1.187, 5.0, 0.19], 3 => [3.6, 1.184, 5.1, 0.20], 4 => [3.2, 1.189, 4.9, 0.18],
            5 => [3.7, 1.183, 5.3, 0.21], 6 => [3.4, 1.186, 5.0, 0.19], 7 => [3.5, 1.188, 5.2, 0.20], 8 => [3.3, 1.185, 5.1, 0.19],
            9 => [3.5, 1.188, 5.2, 0.20], 10 => [3.6, 1.187, 5.3, 0.21], 11 => [3.2, 1.186, 5.0, 0.18], 12 => [3.7, 1.189, 5.4, 0.22],
            13 => [3.4, 1.184, 5.1, 0.20], 14 => [3.3, 1.187, 5.2, 0.19], 15 => [3.6, 1.185, 5.3, 0.21], 16 => [3.8, 1.190, 5.4, 0.22],
            17 => [6.8, 1.175, 5.2, 0.20], 18 => [6.8, 1.176, 5.3, 0.21], 19 => [3.4, 1.181, 5.1, 0.21], 20 => [3.5, 1.183, 5.2, 0.22],
            21 => [3.7, 1.185, 5.4, 0.23], 22 => [3.6, 1.186, 5.3, 0.22], 23 => [3.8, 1.188, 5.5, 0.24], 24 => [3.5, 1.187, 5.4, 0.23],
            25 => [3.9, 1.190, 5.6, 0.25], 26 => [3.6, 1.189, 5.5, 0.24], 27 => [3.7, 1.191, 5.7, 0.26], 28 => [3.9, 1.192, 5.8, 0.27],
        ];
        $parameterColumn = ['Water %' => 0, 'Density @ 20°C' => 1, 'Toluene insolubles %' => 2, 'Ash %' => 3];

        // Ticket day and slot (position in that day): 13 Oct = 1-6, 14 Oct = 7-12, 15 Oct = 13-16, 16 Oct = 17-22, 17 Oct = 23-28
        $dayOf = fn (int $n): array => match (true) {
            $n <= 6 => ['2026-10-13', $n - 1],
            $n <= 12 => ['2026-10-14', $n - 7],
            $n <= 16 => ['2026-10-15', $n - 13],
            $n <= 22 => ['2026-10-16', $n - 17],
            default => ['2026-10-17', $n - 23],
        };

        $decided = ['A' => [], 'B' => []];
        $grns = [];

        // 3-way match mode of the VCI tenant = Hold (user, 2026-12-09): a bill that bills more than was accepted is kept out of the ledger
        app(ThreeWayMatchSettings::class)->update($tenant->id, ['mode' => 'hold']);

        try {
            for ($n = 1; $n <= 28; $n++) {
                $number = 'WB-' . str_pad((string) $n, 4, '0', STR_PAD_LEFT);
                $po = $n <= 16 ? 'A' : 'B';

                // Vehicle and tare in kg: PDF for 1, 2 and 17, dummy for the rest (tare 13.50 to 13.77 MT, every vehicle once)
                [$vehicle, $tare] = match ($n) {
                    1 => ['UP70-AT-4412', 13620],
                    2 => ['UP70-BT-9081', 13550],
                    17 => ['MP20-HC-3375', 13700],
                    default => [
                        $po === 'A'
                            ? sprintf('UP70-%s-%04d', ['AT', 'BT', 'CT', 'DT'][$n % 4], 2000 + $n * 173)
                            : sprintf('MP20-HC-%04d', 3100 + $n * 29),
                        13500 + (($n * 47) % 28) * 10,
                    ],
                };

                [$date, $slot] = $dayOf($n);
                $in = Carbon::parse($date . ' 08:00:00')->addMinutes($slot * 50);

                try {
                    Carbon::setTestNow($in);
                    Auth::setUser($admin);
                    $ticket = $weighbridge->createTicket($tenant->id, [
                        'ticket_number' => $number, 'ticket_date' => $date, 'vehicle_number' => $vehicle,
                        'purchase_order_id' => $poIds[$po], 'product_id' => $productId,
                        'gross_kg' => $tare + 25000, 'tare_kg' => $tare,
                        'in_time' => $in->toDateTimeString(), 'out_time' => $in->copy()->addMinutes(45)->toDateTimeString(), 'mode' => 'auto',
                        // Papers (vendor rating, PDF 5.1 documents 10 -> 8 for V-02): V-01 brings all five; V-02 never brings its own test certificate,
                        // so 12 of its 60 documents are missing = 8.0. The PDF gives only the score; the document list and this story are mine.
                        'documents_received' => array_merge(
                            array_fill_keys(array_keys(\App\Domains\Weighbridge\Models\WeighbridgeTicket::DOCUMENTS), true),
                            $po === 'B' ? ['certificate' => false] : []
                        ),
                    ], $operator->id);

                    Carbon::setTestNow($in->copy()->addMinutes(60));
                    Auth::setUser($admin);
                    $inspection = $weighbridge->openInspection($ticket, $analyst->id);
                    $inspection->load('results.parameter');
                    $rows = [];
                    foreach ($inspection->results as $result) {
                        $rows[] = ['parameter_id' => $result->parameter->id, 'value_numeric' => $lab[$n][$parameterColumn[$result->parameter->name]]];
                    }
                    $inspections->recordResults($inspection->id, $rows, $tenant->id);

                    Carbon::setTestNow($in->copy()->addMinutes(90));
                    Auth::setUser($admin);
                    $inspections->approveInspection($inspection->id, $head->id, 'seeded', $tenant->id);
                    $ticket = $weighbridge->refreshDecision($ticket->fresh());

                    if ($ticket->disposition === 'rejected') {
                        Carbon::setTestNow($in->copy()->addMinutes(100));
                        Auth::setUser($admin);
                        $weighbridge->sendBack($ticket, $operator->id);
                        Carbon::setTestNow($in->copy()->addMinutes(130));
                        $pass = \App\Domains\Weighbridge\Models\GatePass::where('weighbridge_ticket_id', $ticket->id)->firstOrFail();
                        $weighbridge->markExited($pass, $operator->id);
                    }

                    if ($ticket->disposition !== null) {
                        $decided[$po][] = $ticket->id;
                    }
                } catch (\Throwable $e) {
                    $this->command?->error("Receipt {$number} failed: " . $e->getMessage());
                }
            }

            // One GRN per PO, posted by the Receipt Clerk into Tank Farm
            foreach ([['A', '2026-10-15 17:00:00'], ['B', '2026-10-17 17:00:00']] as [$po, $when]) {
                try {
                    Carbon::setTestNow(Carbon::parse($when));
                    Auth::setUser($admin);
                    // The accepted tar is unloaded into its tank and keeps its vendor lot (PDF 6.5): PO-A (Vendor A) -> T-101, lot A; PO-B (Vendor B) -> T-102,
                    // lot B1. The PDF names the lots and the tanks but not these batch codes (LOT-A, LOT-B1 are mine).
                    $tankCode = $po === 'A' ? 'T-101' : 'T-102';
                    $tankId = (int) DB::table('tanks')->where('tenant_id', $tenant->id)->where('code', $tankCode)->value('id');
                    $grn = $weighbridge->receiveIntoGrn($tenant->id, $poIds[$po], $decided[$po], $farmId, $clerk->id, $tankId, $po === 'A' ? 'LOT-A' : 'LOT-B1');
                    $grns[$po] = $grn;
                    $this->command?->line("  GRN {$grn->grn_number} for PO-{$po}: " . count($decided[$po]) . ' tickets');
                } catch (\Throwable $e) {
                    $this->command?->error("GRN for PO-{$po} failed: " . $e->getMessage());
                }
            }

            // Inward freight (PDF J2, tracker 21): V-03 Sri Balaji Roadways carries the tankers at 800/MT; 650 MT accepted = 520,000. One Landed
            // Cost Voucher over both GRNs, spread over the ACCEPTED quantity (A 320,000, B 200,000), posted as Dr Inventory RM / Cr Freight payable
            // (2130) with the transporter as party and a bill-wise reference due in 15 days. The stock rate becomes 28,800/MT.
            // Tracker item 22: 5% reverse-charge GST on the freight (PDF 3.7 / 8.5) = 26,000 (13,000 CGST + 13,000 SGST), self-assessed to GST
            // reverse-charge payable (2250) with NO input credit (debit to 5340), and 194C TDS 1% = 5,200 taken from the vendor master:
            // Freight payable is credited 514,800 and TDS payable 5,200.
            $voucher = null;
            if (isset($grns['A'], $grns['B'])) {
                try {
                    Carbon::setTestNow(Carbon::parse('2026-10-17 17:30:00'));
                    Auth::setUser($admin);
                    $transporterId = (int) DB::table('vendors')->where('tenant_id', $tenant->id)->where('name', 'Sri Balaji Roadways')->value('id');
                    $freightPayableId = (int) DB::table('chart_of_accounts')->where('tenant_id', $tenant->id)->where('code', '2130')->value('id');
                    $landed = app(\App\Domains\Purchase\Services\LandedCostService::class);
                    $voucher = $landed->createVoucher($tenant->id, [
                        'voucher_date' => '2026-10-17',
                        'grn_ids' => [$grns['A']->id, $grns['B']->id],
                        'expenses' => [[
                            'cost_head' => 'Freight & Transport',
                            'vendor_id' => $transporterId,
                            'payable_account_id' => $freightPayableId,
                            'amount' => convert_from_base(520000),
                            'tax_rate' => 5,
                            'gst_type' => 'rcm_cgst_sgst',
                            'allocation_basis' => 'by_qty',
                            'description' => 'Inward freight 800/MT on 650 MT accepted (PO terms: To Pay, paid to V-03). GST 5% reverse charge, no input credit.',
                        ]],
                        'notes' => 'PDF J2: inward freight on the 650 MT accepted. The PO holds the agreed 800/MT on the ordered 700 MT; the freight of the 50 MT rejected is not capitalised.',
                    ]);
                    $voucher = $landed->postVoucher($tenant->id, $voucher->id);
                    $this->command?->line("  Freight voucher {$voucher->voucher_number}: " . number_format((float) $voucher->total_expenses, 2) . " to V-03, {$voucher->status}");
                } catch (\Throwable $e) {
                    $this->command?->error('Freight voucher failed: ' . $e->getMessage());
                }
            }

            // Vendor bills (tracker 20): one bill per GRN for the RECEIVED quantity (the vendor's whole invoice, 400 and 300 MT) through the
            // normal bill service. Vendor invoice numbers and dates are dummy (not in the PDF); due date = 30 days (vendor terms).
            // V-02's bill is for 300 MT against 250 accepted, so the 3-way match (Hold mode, set above) puts it On Hold; V-01's 400 = 400 posts.
            $invoices = ['A' => ['GCC/26-27/0412', '2026-10-15'], 'B' => ['VSB/26-27/0187', '2026-10-17']];
            $bills = [];
            foreach (['A', 'B'] as $po) {
                if (!isset($grns[$po])) {
                    continue;
                }
                try {
                    Carbon::setTestNow(Carbon::parse($invoices[$po][1] . ' 18:00:00'));
                    Auth::setUser($admin);
                    $bills[$po] = app(VendorBillService::class)->createBillFromGrn($grns[$po], $tenant->id, $invoices[$po][0], $invoices[$po][1]);
                    $this->command?->line("  Bill {$bills[$po]->bill_number} for GRN {$grns[$po]->grn_number}: {$bills[$po]->status}, " . number_format((float) $bills[$po]->grand_total, 2));
                } catch (\Throwable $e) {
                    $this->command?->error("Bill for PO-{$po} failed: " . $e->getMessage());
                }
            }

            // Debit note for the two returned tankers (50 MT = 1,400,000 + GST 252,000), from the return challans. The held V-02 bill is
            // released by the CFO (the held 50 MT is the returned quantity, so the bill is explained), then the debit note is approved:
            // no stock is taken out (stock_effect = false), the bill due drops to 8,260,000 (250 MT), the return journal is posted.
            $return = null;
            try {
                $challanIds = DB::table('return_challans')->where('tenant_id', $tenant->id)->pluck('id')->all();
                if ($challanIds !== []) {
                    Carbon::setTestNow(Carbon::parse('2026-10-18 10:00:00'));
                    Auth::setUser($admin);
                    $return = $weighbridge->raiseDebitNote($tenant->id, $challanIds, $admin->id);
                    $this->command?->line("  Debit note {$return->return_number}: " . number_format((float) $return->total_refund_amount, 2));

                    if (isset($bills['B']) && $bills['B']->fresh()->isOnHold()) {
                        Carbon::setTestNow(Carbon::parse('2026-10-18 11:00:00'));
                        app(\App\Domains\Purchase\Services\ThreeWayMatchService::class)->release(
                            $bills['B']->fresh(), $cfo->id,
                            "50 MT of this invoice were rejected at the gate and are returned on debit note {$return->return_number}; the rest matches the accepted quantity."
                        );
                    }

                    Carbon::setTestNow(Carbon::parse('2026-10-18 12:00:00'));
                    Auth::setUser($admin);
                    app(\App\Domains\Purchase\Controllers\PurchaseReturnController::class)->approve($return->id);
                }
            } catch (\Throwable $e) {
                $this->command?->error('Debit note failed: ' . $e->getMessage());
            }

            // Each journal is posted by the app per document, the PDF (8.4) shows some of them as one entry. The memo of every such
            // journal says so (tracker 21): the app keeps its own entries, nothing is netted.
            $pdfJ1 = 'PDF J1 posts both GRNs as one entry (650 MT accepted x 28,000 = 18,200,000). The app posts one entry per GRN, same total.';
            foreach (['A', 'B'] as $po) {
                if (isset($grns[$po])) {
                    $this->noteJournal($tenant->id, 'goods_receipt_note', (int) $grns[$po]->id, $pdfJ1);
                }
            }
            if ($voucher) {
                $this->noteJournal($tenant->id, 'landed_cost_voucher', (int) $voucher->id,
                    'PDF J2: inward freight 520,000 on the 650 MT accepted (800/MT), to V-03. Posted by the Landed Cost Voucher. The PO holds the agreed 800/MT on 700 MT (560,000); the freight of the 50 MT rejected is not capitalised. '
                    . 'GST 5% reverse charge 26,000 (13,000 CGST + 13,000 SGST) is self-assessed to GST reverse-charge payable, expensed with no input credit (PDF 8.5), paid in cash later. '
                    . 'TDS 194C 1% = 5,200 is deducted here (the PDF deducts when it pays): Freight payable 514,800 + TDS payable 5,200 = the PDF freight payable 520,000.');
            }
            $pdfJ3 = 'PDF J3 shows the two vendor invoices and the debit note as one net entry (GR/IR 18,200,000, GST input 3,276,000, Trade payables 21,476,000). The app posts each document separately; the balances are the same. '
                . 'TDS 194Q 0.1% is deducted by the app when the bill is booked (the PDF deducts it when paying on 12 Nov): Trade payables + TDS payable = the PDF figure, and the vendors are paid the PDF amounts (V-01 13,204,800, V-02 8,253,000).';
            foreach (['A', 'B'] as $po) {
                if (isset($bills[$po])) {
                    $this->noteJournal($tenant->id, 'vendor_bill', (int) $bills[$po]->id, $pdfJ3);
                }
            }
            if ($return) {
                $this->noteJournal($tenant->id, 'purchase_return', (int) $return->id,
                    $pdfJ3 . ' This debit note is for the 50 MT rejected at the gate: it never entered stock, so it clears GR/IR, not Inventory. The TDS 194Q of the returned 1,400,000 (1,400) is taken back, so the TDS register shows V-02 on 7,000,000 = 7,000 (PDF STA-04).');
            }

            // 12 Nov payments (PDF S17 and FIN-04 "Payment on 12 Nov"; tracker 23): the two material bills are paid in full from the
            // bank through the normal vendor payment service. Because the app deducts TDS when the bill is booked, the bill due IS the PDF
            // amount (V-01 13,204,800 after TDS 11,200; V-02 8,253,000 after the debit note and TDS 7,000). The freight bill to V-03 is NOT
            // paid here (the PDF names no payment date for it). The vendor invoice dates are 15 and 17 Oct, due 30 days later, so 12 Nov is early.
            $bankId = (int) DB::table('chart_of_accounts')->where('tenant_id', $tenant->id)->where('code', '1110')->value('id');
            $paymentRefs = ['A' => 'NEFT/12NOV/V01', 'B' => 'NEFT/12NOV/V02'];
            foreach (['A', 'B'] as $po) {
                if (!isset($bills[$po])) {
                    continue;
                }
                try {
                    Carbon::setTestNow(Carbon::parse('2026-11-12 11:00:00'));
                    Auth::setUser($admin);
                    $bill = $bills[$po]->fresh();
                    $due = (float) $bill->due_amount;
                    $payment = app(\App\Domains\Purchase\Services\VendorPaymentService::class)->payBills([
                        'tenant_id' => $tenant->id, 'vendor_id' => $bill->vendor_id, 'payment_date' => '2026-11-12',
                        'payment_method' => 'Bank Transfer', 'bank_account_id' => $bankId, 'amount' => $due,
                        'reference_number' => $paymentRefs[$po], 'allocations' => [$bill->id => $due],
                    ]);
                    $this->command?->line("  Payment {$payment->payment_number} for {$bill->bill_number}: " . number_format($due, 2));
                } catch (\Throwable $e) {
                    $this->command?->error("Payment for PO-{$po} failed: " . $e->getMessage());
                }
            }

            // TDS deposit: all TDS deducted in October (194Q on both bills 11,200 + 7,000, 194C on the freight 5,200 = 23,400) goes to the
            // government on one challan, paid from the bank. The challan number, BSR code and CIN are NOT in the PDF (challan number is a dummy,
            // BSR and CIN left empty). Deposit date = 12 Nov, no interest (the PDF names no date and no interest).
            try {
                Carbon::setTestNow(Carbon::parse('2026-11-12 12:00:00'));
                Auth::setUser($admin);
                $deductionIds = \App\Domains\Accounting\Models\TdsDeduction::query()->withoutGlobalScopes()
                    ->where('tenant_id', $tenant->id)->undeposited()->pluck('id')->all();
                if ($deductionIds !== []) {
                    $challan = app(\App\Domains\Accounting\Services\Tds\TdsChallanService::class)->deposit([
                        'tenant_id' => $tenant->id, 'challan_number' => 'CHL-2026-001', 'deposit_date' => '2026-11-12',
                        'period_month' => '2026-10', 'bank_account_id' => $bankId, 'deduction_ids' => $deductionIds,
                        'notes' => 'TDS of October 2026 (194Q on the two crude tar bills, 194C on the freight). Challan number is a placeholder.',
                        'created_by' => $admin->id,
                    ]);
                    $this->command?->line("  TDS challan {$challan->challan_number}: " . number_format((float) $challan->tax_amount, 2) . ' (' . count($deductionIds) . ' deductions)');
                }
            } catch (\Throwable $e) {
                $this->command?->error('TDS challan failed: ' . $e->getMessage());
            }

            // GST on the freight, paid in cash (PDF FIN-06 / CA-08): reverse-charge GST 26,000 (13,000 CGST + 13,000 SGST) is cleared from
            // "GST reverse-charge payable" (2250) to the bank by a Payment voucher. No input credit (it was expensed when the freight was booked).
            // The rest of the October GST (output against input credit) belongs to the sales part and is not posted here.
            try {
                Carbon::setTestNow(Carbon::parse('2026-11-12 13:00:00'));
                Auth::setUser($admin);
                $rcmPayable = (int) DB::table('chart_of_accounts')->where('tenant_id', $tenant->id)->where('code', '2250')->value('id');
                app(\App\Domains\Accounting\Services\VoucherService::class)->post(\App\Domains\Accounting\Support\VoucherType::PAYMENT, [
                    ['chart_of_account_id' => $rcmPayable, 'debit' => 26000, 'credit' => 0, 'description' => 'GST on freight, reverse charge (13,000 CGST + 13,000 SGST), October 2026'],
                    ['chart_of_account_id' => $bankId, 'debit' => 0, 'credit' => 26000, 'description' => 'Paid through the electronic cash ledger'],
                ], [
                    'tenant_id' => $tenant->id, 'journal_date' => '2026-11-12', 'payment_method' => 'Bank Transfer',
                    'reference_no' => 'GST-CASH-OCT-2026', 'party_name' => 'Government (GST)', 'posted_by' => $admin->id,
                    'memo' => 'PDF FIN-06 / CA-08: reverse-charge GST on the inward freight (5% of 520,000 = 26,000) paid in cash, no input credit.',
                ]);
                $this->command?->line('  GST reverse-charge cash payment: 26,000.00');
            } catch (\Throwable $e) {
                $this->command?->error('GST cash payment failed: ' . $e->getMessage());
            }
        } finally {
            Carbon::setTestNow();
            if (method_exists(Auth::guard(), 'forgetUser')) {
                Auth::guard()->forgetUser();
            }
        }

        // Vendor rating of October (PDF 5.1, PUR-03; tracker 32): the monthly automatic run, dated 1 Nov 2026. Expected: V-01 100 (A);
        // V-02 33.3333 + 25 + 20 + 8 = 86.3333 (B) with a CAPA record. The PDF prints 33.3 and 86.3; the app does not round.
        try {
            Carbon::setTestNow(Carbon::parse('2026-11-01 01:30:00'));
            $ratings = app(\App\Domains\Purchase\Services\VendorRatingService::class)->rateMonth($tenant->id, Carbon::parse('2026-10-01'));
            foreach ($ratings as $rating) {
                $this->command?->line("  Vendor rating Oct 2026 {$rating->vendor?->name}: "
                    . \App\Domains\Purchase\Services\VendorRatingService::num($rating->total_score) . " grade {$rating->grade}" . ($rating->capa ? " (CAPA {$rating->capa->capa_number})" : ''));
            }
        } catch (\Throwable $e) {
            $this->command?->error('Vendor rating failed: ' . $e->getMessage());
        } finally {
            Carbon::setTestNow();
        }

        // Rows the services created without a company or branch (no request context in a seeder) get the plant's
        $scope = DB::table('users')->where('id', $operator->id)->first(['company_id', 'branch_id']);
        foreach (['vendor_payments', 'tds_challans', 'weighbridge_tickets','return_challans', 'gate_passes', 'goods_receipt_notes', 'production_quality_inspections', 'production_ncrs', 'vendor_bills'] as $table) {
            foreach (['company_id' => $scope->company_id, 'branch_id' => $scope->branch_id] as $column => $value) {
                if (Schema::hasTable($table) && Schema::hasColumn($table, $column)) {
                    DB::table($table)->where('tenant_id', $tenant->id)->whereNull($column)->update([$column => $value]);
                }
            }
        }

        $this->command?->info('Receipts: ' . count($decided['A']) . ' + ' . count($decided['B']) . ' of 28 tankers decided (PO-A + PO-B).');
    }

    /** Adds a line to the memo of the journal(s) a document posted (the memo is a text column). */
    private function noteJournal(int $tenantId, string $referenceType, int $referenceId, string $note): void
    {
        foreach (DB::table('journals')->where('tenant_id', $tenantId)->where('reference_type', $referenceType)->where('reference_id', $referenceId)->get(['id', 'memo']) as $journal) {
            DB::table('journals')->where('id', $journal->id)->update(['memo' => trim(($journal->memo ?? '') . ' | ' . $note, ' |')]);
        }
    }

    /** 15-character GSTIN: state code + PAN + entity 1 + Z + the standard mod-36 check character (dummy party, valid format). */
    private function dummyGstin(string $stateCode, string $pan): string
    {
        $body = $stateCode . $pan . '1Z';
        $chars = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $sum = 0;
        foreach (str_split($body) as $i => $char) {
            $value = strpos($chars, $char) * ($i % 2 === 0 ? 1 : 2);
            $sum += intdiv($value, 36) + $value % 36;
        }

        return $body . $chars[(36 - $sum % 36) % 36];
    }

    /** The 5 top groups of the chart (Assets, Liabilities, Equity, Income, Expenses). Every account sits under one. @return array<string,int> type => id */
    private function createAccountHeaders(array $base): array
    {
        $ids = [];
        foreach ([
            ['1000', 'assets', 'Assets', 'asset', 'debit'], ['2000', 'liabilities', 'Liabilities', 'liability', 'credit'],
            ['3000', 'equity', 'Equity', 'equity', 'credit'], ['4000', 'income', 'Income', 'income', 'credit'],
            ['5000', 'expenses', 'Expenses', 'expense', 'debit'],
        ] as [$code, $key, $name, $type, $balance]) {
            $ids[$type] = DB::table('chart_of_accounts')->insertGetId($base + [
                'code' => $code, 'system_key' => $key, 'name' => $name, 'type' => $type, 'normal_balance' => $balance,
                'is_system' => true, 'is_active' => true,
            ]);
        }

        return $ids;
    }

    private function createPermissions(): void
    {
        foreach (self::PERMISSIONS as $name) {
            $parts = explode('.', $name);
            $module = array_shift($parts);
            $action = array_pop($parts);

            Permission::query()->create([
                'name' => $name,
                'module' => $module,
                'entity' => $parts ? implode('_', $parts) : $module,
                'action' => $action,
                'is_system' => true,
            ]);
        }
    }

    /** Empty every table except `migrations`. */
    private function wipeEverything(): void
    {
        Schema::disableForeignKeyConstraints();
        try {
            $database = DB::connection()->getDatabaseName();

            foreach (Schema::getTables() as $table) {
                // getTables() can list tables of other schemas on the same server (e.g. an `admin` table); only touch ours.
                if ($table['name'] === 'migrations' || (isset($table['schema']) && $table['schema'] !== null && $table['schema'] !== $database)) {
                    continue;
                }
                DB::table($table['name'])->truncate();
            }
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }

    private function createTenant(): Tenant
    {
        $name = 'VCI Chemicals Industries Limited';

        $tenant = new Tenant([
            'name' => $name,
            'slug' => self::TENANT_SLUG,
            'domain' => null,
            'status' => Tenant::STATUS_ACTIVE,
            'plan' => Tenant::PLAN_ENTERPRISE,
            'subscription_status' => Tenant::SUBSCRIPTION_ACTIVE,
            'max_users' => 100,
            'max_storage_mb' => 10240,
            'plan_started_at' => now(),
            'timezone' => 'Asia/Kolkata',
            'locale' => 'en',
            'settings' => [
                'display_name' => $name,
                'branch' => 'Jakhpura Odisha Works',
                'currency' => 'INR',
                'financial_year' => 'FY 2026',
                'quotation_approval_matrix' => self::APPROVAL_MATRIX,
                'purchase_order_approval_matrix' => self::PO_APPROVAL_MATRIX,
            ],
        ]);
        $tenant->save(); // no plans table rows: a tenant without plan_id has every module allowed

        return $tenant;
    }

    /** Company = VCI; branch = Jakhpura Odisha Works (plant 1010, profit centre PC-TAR). No business unit. */
    private function createOrganisation(Tenant $tenant): array
    {
        $company = new Company([
            'company_name' => 'VCI Chemicals Industries Limited',
            'legal_name' => 'VCI Chemicals Industries Limited',
            'currency' => 'INR',
            'timezone' => 'Asia/Kolkata',
            'country' => 'India',
            'status' => true,
        ]);
        $company->forceFill(['tenant_id' => $tenant->id, 'is_default' => true])->save();

        $branch = new Branch([
            'company_id' => $company->id,
            'business_unit_id' => null,
            'name' => 'Jakhpura Odisha Works',
            'code' => '1010',
            'city' => 'Jakhpura',
            'state' => 'Odisha',
            'country' => 'India',
            'timezone' => 'Asia/Kolkata',
            'status' => true,
        ]);
        $branch->forceFill(['tenant_id' => $tenant->id, 'is_default' => true])->save();

        return [$company, $branch];
    }

    private function createUsersAndRoles(Tenant $tenant, Company $company, Branch $branch): void
    {
        $allPermissions = Permission::query()->pluck('id', 'name')->all();

        // Admin = super_admin only: AccessService lets a global, system super_admin role pass every check and open the /admin console.
        $super = Role::query()->create([
            'tenant_id' => null, 'slug' => 'super_admin', 'name' => 'Super Admin', 'level' => 1, 'is_system' => true,
        ]);
        $admin = $this->makeUser($tenant, $company, $branch, 'Admin', 'admin@example.com', $super, 'super_admin');
        $tenant->forceFill(['owner_user_id' => $admin->id])->save();

        foreach ($this->roleDefinitions() as $slug => $def) {
            $role = Role::query()->create([
                'tenant_id' => $tenant->id,
                'slug' => $slug,
                'name' => $def['name'],
                'level' => 50,
                'is_system' => false,
                'description' => 'VCI demo role (PDF section 3.8)',
            ]);

            $granted = [];
            foreach ($def['permissions'] as $pattern) {
                $matches = array_filter(array_keys($allPermissions), fn (string $name) => fnmatch($pattern, $name));
                if ($matches === []) {
                    $this->command?->warn("[{$slug}] no permission matches '{$pattern}'");
                }
                foreach ($matches as $name) {
                    $granted[$allPermissions[$name]] = true;
                }
            }
            foreach (array_keys($granted) as $permissionId) {
                RolePermission::query()->create([
                    'role_id' => $role->id,
                    'permission_id' => $permissionId,
                    'scope' => RolePermission::SCOPE_TENANT,
                ]);
            }

            $this->makeUser($tenant, $company, $branch, $def['user'], $def['email'], $role, null);
            $this->command?->line(sprintf('  %-26s %-32s %d permissions', $def['name'], $def['email'], count($granted)));
        }
    }

    private function makeUser(Tenant $tenant, Company $company, Branch $branch, string $name, string $email, Role $role, ?string $roleText): User
    {
        $user = new User([
            'name' => $name,
            'email' => $email,
            'password' => self::PASSWORD,
            'role' => $roleText,
            'role_id' => $role->id,
            'company_id' => $company->id,
            'branch_id' => $branch->id,
        ]);
        $user->forceFill(['tenant_id' => $tenant->id, 'email_verified_at' => now()])->save();

        UserRole::query()->create(['user_id' => $user->id, 'role_id' => $role->id, 'tenant_id' => $tenant->id]);

        return $user;
    }

    /**
     * Fills minor header/link gaps for reporting and generates & saves all 10 October (2026-10)
     * database-matched PDF reports by default whenever VciDemoSeeder runs.
     */
    private function fillReportGapsAndGenerateOctoberReports(Tenant $tenant, Company $company): void
    {
        DB::table('companies')->where('id', $company->id)->update([
            'gst_number' => $company->gst_number ?: $this->dummyGstin('21', 'AABCV1234A'),
            'pan_number' => $company->pan_number ?: 'AABCV1234A',
        ]);

        $t101 = DB::table('tanks')->where('tenant_id', $tenant->id)->where('code', 'T-101')->value('id');
        $t102 = DB::table('tanks')->where('tenant_id', $tenant->id)->where('code', 'T-102')->value('id');
        $v1 = DB::table('vendors')->where('tenant_id', $tenant->id)->where('code', 'V-01')->value('id');
        $v2 = DB::table('vendors')->where('tenant_id', $tenant->id)->where('code', 'V-02')->value('id');

        if ($t101 && $v1) {
            DB::table('weighbridge_tickets')
                ->where('tenant_id', $tenant->id)->where('direction', 'inbound')
                ->where('vendor_id', $v1)->where('disposition', 'accepted')->whereNull('tank_id')
                ->update(['tank_id' => $t101]);
        }
        if ($t102 && $v2) {
            DB::table('weighbridge_tickets')
                ->where('tenant_id', $tenant->id)->where('direction', 'inbound')
                ->where('vendor_id', $v2)->where('disposition', 'accepted')->whereNull('tank_id')
                ->update(['tank_id' => $t102]);
        }

        $inspIds = DB::table('production_quality_inspections')
            ->where('tenant_id', $tenant->id)
            ->where(fn ($q) => $q->whereNull('inspection_number')->orWhere('inspection_number', ''))
            ->orderBy('id')
            ->pluck('id');
        foreach ($inspIds as $idx => $inspId) {
            DB::table('production_quality_inspections')
                ->where('id', $inspId)
                ->update(['inspection_number' => sprintf('IQC-2610-%04d', $idx + 1)]);
        }

        $salesHeadId = DB::table('users as u')
            ->join('roles as r', 'r.id', '=', 'u.role_id')
            ->where('u.tenant_id', $tenant->id)->where('r.slug', 'vci_sales_head')
            ->value('u.id');
        if ($salesHeadId) {
            DB::table('quotations')
                ->where('tenant_id', $tenant->id)->where('quotation_number', '101-R1')->whereNull('approved_by')
                ->update(['approved_by' => $salesHeadId]);
        }

        $saved = app(\App\Services\Reports\VciReportService::class)->generateAndSaveAll((int) $tenant->id, '2026-10', 'Admin');
        $this->command?->info('Generated & saved ' . count($saved) . ' default October (2026-10) VCI reports.');
    }
}
