<?php

namespace Database\Seeders;

use App\Core\Tenant\TenantContext;
use App\Domains\CRM\Models\CrmAccount;
use App\Domains\CRM\Models\Customer;
use App\Domains\CRM\Models\Lead;
use App\Domains\CRM\Models\Quotation;
use App\Domains\CRM\Repositories\LeadRepository;
use App\Domains\CRM\Services\LeadService;
use App\Domains\CRM\Services\QuotationService;
use App\Domains\Inventory\Models\Product;
use App\Domains\Sales\Services\SalesOrderService;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\Support\MineralCatalog;
use Database\Seeders\Support\MineralOrg;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Anand Plaza Mineral demo: leads -> deals -> quotations -> sales orders, 5 leads in every branch (30 in all, the same 15 leads
 * in both companies). Leads, deals, quotations, orders and customers carry the company and branch of the lead, and each lead only
 * uses products that exist in its own branch. Needs MineralCompaniesSeeder and MineralInventorySeeder first (MineralCleanupSeeder
 * clears earlier runs). Run through MineralDemoSeeder.
 *
 * It goes through the app's own services (qualifyLead, QuotationService, handleQuotationStatusChange, SalesOrderService) so
 * numbers, totals, deal stages and lead statuses are what the screens would produce.
 *
 * Outcome: new | qualified | draft | sent | rejected | accepted (no order yet) | order (accepted + sales order)
 *
 * Revisions: a few leads (see revisions()) get price-negotiation revisions of their quotation, made with QuotationService::update,
 * so the numbers run QT-2026-0001 -> QT-2026-0001-R1 -> ...-R2. Only the last revision is the current one and the one that is
 * sent / accepted / converted; the sales order links to it and uses its (negotiated) prices and quantities.
 */
class MineralCrmSalesSeeder extends Seeder
{
    private QuotationService $quotes;

    private SalesOrderService $orders;

    private LeadService $leadService;

    private LeadRepository $repo;

    private array $owners;

    private int $tenantId;

    private int $leadNo = 0;

    /** Leads whose quotation was revised, for the closing table. */
    private array $revised = [];

    public function run(): void
    {
        $tenant = Tenant::where('slug', config('tenancy.local_fallback_slug', 'demo'))->first() ?? Tenant::first();
        if (! $tenant) {
            $this->command?->error('No tenant found.');

            return;
        }
        app(TenantContext::class)->set($tenant);
        $this->tenantId = $tenant->id;

        // Existing employees as owners: sales manager and sales exec, else the first user.
        $this->owners = User::whereIn('email', ['sales.manager@warrg.com', 'sales.exec@warrg.com'])->pluck('id')->all() ?: [User::value('id')];
        $this->quotes = app(QuotationService::class);
        $this->orders = app(SalesOrderService::class);
        $this->leadService = app(LeadService::class);
        $this->repo = app(LeadRepository::class);

        $orgs = MineralOrg::load($tenant->id);
        DB::transaction(function () use ($orgs) {
            foreach ($orgs as $org) {
                foreach ($org['branches'] as $branch) {
                    $products = Product::where('company_id', $org['company_id'])->where('branch_id', $branch['id'])->where('sku', 'like', 'MIN-%')->get()
                        ->keyBy(fn ($p) => preg_replace('/^MIN-([A-Z]+)-0*(\d+)-.*$/', '$1$2', $p->sku));
                    if ($products->isEmpty()) {
                        throw new RuntimeException("No mineral products in {$branch['code']}. Run MineralInventorySeeder first.");
                    }
                    foreach ($this->leads()[$branch['slot']] as $d) {
                        $this->seedLead($org, $branch, $products, $d);
                    }
                }
            }
        });

        $this->command?->info($this->leadNo.' leads (with deals, quotations and sales orders) seeded across 6 branches.');
        $this->reportRevisions();
    }

    /** Prints each revised quotation chain with its current revision and status. */
    private function reportRevisions(): void
    {
        $rows = [];
        foreach ($this->revised as $r) {
            $chain = Quotation::withoutGlobalScopes()->where(fn ($q) => $q->where('id', $r['root'])->orWhere('parent_id', $r['root']))
                ->orderBy('revision_number')->get();
            $current = $chain->firstWhere('is_current', true) ?? $chain->last();
            $rows[] = [
                $r['company'].' ('.$r['prefix'].')', $r['branch'], $r['outcome'],
                $chain->pluck('quotation_number')->implode(' -> '), $current->quotation_number, $current->status,
            ];
        }
        $this->command?->info(count($rows).' quotations were revised (negotiation):');
        $this->command?->table(['Lead company', 'Branch', 'Outcome', 'Quotation chain', 'Current', 'Status'], $rows);
    }

    private function seedLead(array $org, array $branch, $products, array $d): void
    {
        [$slug, $company, $contact, $designation, $city, $state, $source, $priority, $segment, $industry, $requirement, $daysAgo, $outcome, $spec] = $d;

        $companyId = $org['company_id'];
        $branchId = $branch['id'];
        $this->leadNo++;
        $ownerId = $this->owners[$this->leadNo % count($this->owners)];
        $phone = '98200'.sprintf('%05d', $this->leadNo);
        $revisions = $this->revisions()[$slug.'@'.$org['prefix']] ?? [];
        $slug .= '-'.strtolower($org['prefix']); // keeps e-mails unique per company

        $items = collect($spec)->map(function ($line) use ($products, $branch) {
            [$group, $n, $qty] = $line;
            $p = $products[$group.$n] ?? throw new RuntimeException("{$branch['code']} has no product {$group} {$n}.");

            return ['p' => $p, 'group' => $group, 'n' => $n, 'qty' => MineralCatalog::bags($group, $n, $qty), 'price' => $p->selling_price];
        })->values();

        $lead = Lead::create([
            'tenant_id' => $this->tenantId, 'company_id' => $companyId, 'branch_id' => $branchId,
            'lead_owner_id' => $ownerId,
            'call_date' => now()->subDays($daysAgo),
            'company_name' => $company, 'company_email' => $slug.'@mineral-demo.test', 'company_phone' => $phone,
            'contact_person' => $contact, 'designation' => $designation,
            'email' => strtolower(str_replace(' ', '.', $contact)).'@'.$slug.'.mineral-demo.test',
            'phone' => $phone, 'lead_type' => 'b2b', 'requirement' => $requirement,
            'source' => $source, 'priority' => $priority, 'segment' => $segment, 'industry_type' => $industry,
            'country' => 'India', 'state' => $state, 'city' => $city,
            'product_ids' => $items->pluck('p.id')->all(),
            'product_items' => $items->map(fn ($l) => ['product_id' => $l['p']->id, 'quantity' => $l['qty']])->all(),
            'expected_amount' => $items->sum(fn ($l) => $l['qty'] * $l['p']->selling_price),
            'expected_sale_date' => now()->addDays(30),
            'status' => $outcome === 'qualified' ? 'Qualified' : 'New',
            'next_followup_date' => in_array($outcome, ['new', 'qualified'], true) ? now()->addDays(2) : null,
        ]);

        if (in_array($outcome, ['new', 'qualified'], true)) {
            return;
        }

        // Lead -> Deal (status Dealing, deal stage Qualification), exactly what the Convert to Deal button does.
        $this->repo->qualifyLead($lead);
        $lead->refresh();
        $deal = $lead->crmDeal;

        $quotedOn = now()->subDays(max($daysAgo - 3, 0));
        $quotation = $this->quotes->create([
            'tenant_id' => $this->tenantId, 'company_id' => $companyId, 'branch_id' => $branchId,
            'lead_id' => $lead->id, 'crm_deal_id' => $deal->id, 'sales_person_id' => $ownerId,
            'quotation_date' => $quotedOn->toDateString(), 'expiry_date' => $quotedOn->copy()->addDays(30)->toDateString(),
            'status' => 'Draft', 'phone' => $phone,
            'tax_mode' => 'exclusive', 'tax_type' => 'intra_state', 'discount_type' => 'without_discount',
            'terms_conditions' => 'Payment: 30 days from invoice. Delivery: ex-works. Prices valid for 30 days.',
        ], $items->map(fn ($l) => [
            'product_id' => $l['p']->id, 'quantity' => $l['qty'], 'unit_price' => $l['p']->selling_price, 'tax_rate' => 18,
        ])->all());

        if ($revisions) {
            $this->revised[] = ['company' => $company, 'prefix' => $org['prefix'], 'branch' => $branch['code'], 'outcome' => $outcome, 'root' => $quotation->id];
        }
        $rev = ['revisions' => $revisions, 'daysAgo' => $daysAgo, 'phone' => $phone, 'companyId' => $companyId, 'branchId' => $branchId, 'leadId' => $lead->id];

        if ($outcome === 'draft') {
            $this->reviseQuotation($quotation, $items, $rev, 'Draft');

            return;
        }

        $quotation->update(['status' => 'Sent']);
        $this->quotes->handleQuotationStatusChange($quotation, 'Sent', $lead->id); // deal -> Proposal

        // Price negotiation: each revision is a new quotation row (R1, R2 ...), sent again; the deal moves to Negotiation.
        [$quotation, $items] = $this->reviseQuotation($quotation, $items, $rev, 'Sent');

        if ($outcome === 'sent') {
            return;
        }

        if ($outcome === 'rejected') {
            $quotation->update(['status' => 'Rejected', 'rejection_reason' => 'Rate higher than a competing quote.']);
            $deal->update(['stage' => 'Lost', 'probability' => 0, 'close_reason' => 'Price']);
            $this->leadService->updateLeadStatus($lead->fresh(), 'Lost', true);

            return;
        }

        // accepted / order: customer first, then accept the quotation. The Customer created-hook writes billing/shipping
        // address into crm_accounts, which has no such columns on this branch, so skip the hook and create the account here.
        Customer::$skipAccountAutoCreate = true;
        try {
            $customer = Customer::create([
                'tenant_id' => $this->tenantId, 'company_id' => $companyId, 'branch_id' => $branchId,
                'name' => $company, 'company_name' => $company, 'email' => $lead->email, 'phone' => $lead->phone,
                'status' => 'active', 'billing_address' => $city.', '.$state.', India',
            ]);
        } finally {
            Customer::$skipAccountAutoCreate = false;
        }
        $accountId = CrmAccount::create([
            'tenant_id' => $this->tenantId, 'company_id' => $companyId, 'branch_id' => $branchId,
            'customer_id' => $customer->id, 'name' => $company, 'email' => $lead->email, 'phone' => $lead->phone,
            'industry_type' => $industry, 'city' => $city, 'state' => $state, 'country' => 'India',
            'status' => 'active', 'owner_id' => $ownerId,
        ])->id;
        $lead->update(['crm_account_id' => $accountId]);
        $deal->update(['crm_account_id' => $accountId]);
        $quotation->update(['status' => 'Accepted', 'crm_account_id' => $accountId]);
        $this->quotes->handleQuotationStatusChange($quotation, 'Accepted', $lead->id); // deal + lead -> Won

        if ($outcome === 'accepted') {
            return;
        }

        // Sales order from the accepted quotation. quotation_id is linked afterwards: passing it to create() makes
        // the service push the Won lead to 'Converted', which the Lead model refuses.
        $order = $this->orders->create([
            'skip_inter_company_replication' => true,
            'tenant_id' => $this->tenantId, 'company_id' => $companyId, 'branch_id' => $branchId,
            'customer_id' => $customer->id, 'sales_person_id' => $ownerId,
            'order_date' => now()->subDays(max($daysAgo - 8, 0))->toDateString(),
            'shipment_date' => now()->addDays(10)->toDateString(),
            'status' => 'Confirmed', 'payment_terms' => 'Net 30 Days',
            'billing_address' => $customer->billing_address, 'shipping_address' => $customer->billing_address,
            'tax_mode' => 'exclusive', 'tax_type' => 'item_wise_tax', 'discount_type' => 'without_discount',
            'gst_type' => 'cgst_sgst',
        ], $items->map(fn ($l) => [
            'product_id' => $l['p']->id, 'quantity' => $l['qty'], 'unit_price' => $l['price'], 'tax_rate' => 18,
            'warehouse_id' => $branch['warehouse_id'],
        ])->all());
        $order->update(['quotation_id' => $quotation->id]);
        $quotation->update(['status' => 'Converted']);
    }

    /**
     * Runs the negotiation rounds of one lead through QuotationService::update (each round = a new revision row, the old rows
     * keep their status). Returns [latest revision, lines as finally agreed]. Without revisions it returns the input untouched.
     * The service does not copy company / branch / phone to a revision, so they are set right after.
     */
    private function reviseQuotation(Quotation $quotation, $lines, array $rev, string $status): array
    {
        foreach ($rev['revisions'] as $k => [$discount, $qtyChanges]) {
            $lines = $lines->map(fn ($l, $i) => array_merge($l, [
                'qty' => isset($qtyChanges[$i]) ? MineralCatalog::bags($l['group'], $l['n'], $qtyChanges[$i]) : $l['qty'],
                'price' => round($l['p']->selling_price * (1 - $discount / 100), 2),
            ]))->values();

            $on = now()->subDays(max($rev['daysAgo'] - 3 - 2 * ($k + 1), 0));
            $quotation = $this->quotes->update($quotation, [
                'quotation_date' => $on->toDateString(), 'expiry_date' => $on->copy()->addDays(30)->toDateString(),
                'status' => $status,
                'terms_conditions' => 'Payment: 30 days from invoice. Delivery: ex-works. Prices valid for 30 days.',
                'notes' => 'Revised after price negotiation: '.$discount.'% off list rate'.($qtyChanges ? ', quantity changed.' : '.'),
            ], $lines->map(fn ($l) => [
                'product_id' => $l['p']->id, 'quantity' => $l['qty'], 'unit_price' => $l['price'], 'tax_rate' => 18,
            ])->all());
            $quotation->update(['company_id' => $rev['companyId'], 'branch_id' => $rev['branchId'], 'phone' => $rev['phone']]);

            if ($status === 'Sent') {
                $this->quotes->handleQuotationStatusChange($quotation, 'Sent', $rev['leadId']); // deal -> Negotiation (revision)
            }
        }

        return [$quotation, $lines];
    }

    /**
     * Quotation revisions per lead, keyed "slug@company prefix" (slug = first element of the lead row). Each revision is
     * [discount % off the list rate, [line index => new quantity]]; the discount is against the list rate each time (R2 is
     * the final rate, not a further cut on R1). Leads without an entry keep their single quotation.
     */
    private function revisions(): array
    {
        return [
            // Anand Plaza Minerals
            'anandplaza@APM' => [[4, []], [7, [0 => 220]]],   // order: two rounds, bigger quantity at the best rate
            'konark@APM' => [[5, [0 => 18000]]],              // accepted: one round, smaller raw material lot
            'narmada@APM' => [[3, []], [6, [1 => 3000]]],     // sent: two rounds, still open at R2
            'himalaya@APM' => [[3, []]],                      // draft: revised once, not sent yet
            // Anand Plaza Infra
            'deccan@API' => [[5, [0 => 4500]]],               // order: one round
            'sagar@API' => [[4, []]],                         // rejected after one round
            'coastal@API' => [[3, [1 => 6000]]],              // sent: one round
        ];
    }

    /**
     * 5 leads per branch slot. Items are [group, number, quantity]: RM raw material, FG finished goods (semi-finished),
     * FFG final finished goods. Quantities are written in Kg (pieces for FFG) and become bags. Numbers only use what the slot's branch carries (A 1-8, B 9-16, C raw material and final
     * finished goods 1-16). Row: slug, company, contact, designation, city, state, source, priority, segment, industry,
     * requirement, days ago, outcome, items.
     */
    private function leads(): array
    {
        return [
            'A' => [
                ['anandplaza', 'Anand Plaza Constructions Pvt Ltd', 'Anand Kulkarni', 'Purchase Head', 'Pune', 'Maharashtra', 'Direct Inquiry', 'High', 'Enterprise', 'Construction',
                    'Final finished mineral blocks for plaza project', 40, 'order', [['FFG', 1, 200], ['FFG', 2, 100]]],
                ['shreeganesh', 'Shree Ganesh Tiles & Marble', 'Ramesh Joshi', 'Director', 'Nashik', 'Maharashtra', 'Referral', 'Medium', 'SMB', 'Tiles & Marble',
                    'Mineral finished goods in bulk for tile manufacturing', 36, 'order', [['FG', 1, 5000], ['FG', 2, 3000]]],
                ['konark', 'Konark Cement Works', 'Suresh Mohanty', 'Procurement Manager', 'Bhubaneswar', 'Odisha', 'IndiaMART', 'High', 'Enterprise', 'Cement',
                    'Raw mineral supply for cement grinding, order awaiting PO', 28, 'accepted', [['RM', 1, 20000], ['RM', 3, 10000]]],
                ['narmada', 'Narmada Granite Exports', 'Hitesh Patel', 'Export Manager', 'Vadodara', 'Gujarat', 'Cold Call', 'Medium', 'Enterprise', 'Exports',
                    'Premium final finished goods plus finished goods for an export lot', 18, 'sent', [['FFG', 5, 60], ['FG', 3, 2500]]],
                ['bharat', 'Bharat Minerals Trading', 'Kavita Menon', 'Trader', 'Kochi', 'Kerala', 'Website Form', 'Medium', 'SMB', 'Trading',
                    'Enquiry for raw material and finished goods bags', 3, 'new', [['RM', 5, 6000], ['FG', 1, 2000]]],
            ],
            'B' => [
                ['vindhya', 'Vindhya Stone Crafts', 'Priyanka Tiwari', 'Owner', 'Jabalpur', 'Madhya Pradesh', 'Trade Show', 'Medium', 'SMB', 'Stone Crafts',
                    'Final finished mineral products for retail range', 33, 'order', [['FFG', 11, 150], ['FFG', 12, 80]]],
                ['deccan', 'Deccan Infra Projects', 'Venkat Reddy', 'Project Manager', 'Hyderabad', 'Telangana', 'Website Form', 'Urgent', 'Enterprise', 'Infrastructure',
                    'Mineral finished goods for highway project', 26, 'order', [['FG', 12, 4000], ['FG', 13, 2500]]],
                ['himalaya', 'Himalaya Build Mart', 'Deepak Sharma', 'Store Manager', 'Dehradun', 'Uttarakhand', 'Web Search', 'Low', 'SMB', 'Building Materials',
                    'Trial order of final finished goods, quotation being prepared', 12, 'draft', [['FFG', 9, 120]]],
                ['sagar', 'Sagar Ceramics Ltd', 'Nilesh Desai', 'Purchase Manager', 'Morbi', 'Gujarat', 'Referral', 'Medium', 'Enterprise', 'Ceramics',
                    'Raw mineral for ceramic body mix', 30, 'rejected', [['RM', 10, 8000], ['RM', 12, 4000]]],
                ['rajputana', 'Rajputana Stoneworks', 'Mahendra Singh', 'Proprietor', 'Jaipur', 'Rajasthan', 'Referral', 'High', 'SMB', 'Stone Crafts',
                    'Needs final finished goods bags for showroom, qualified on call', 6, 'qualified', [['FFG', 10, 50]]],
            ],
            'C' => [
                ['malwa', 'Malwa Glass Industries', 'Rakesh Jain', 'Purchase Head', 'Indore', 'Madhya Pradesh', 'IndiaMART', 'High', 'Enterprise', 'Glass',
                    'Raw minerals for glass batch', 38, 'order', [['RM', 2, 15000], ['RM', 11, 9000]]],
                ['easterntiles', 'Eastern Tiles Corporation', 'Soma Banerjee', 'Director', 'Kolkata', 'West Bengal', 'Trade Show', 'Medium', 'Mid-Market', 'Tiles',
                    'Final finished goods for showroom range', 31, 'order', [['FFG', 3, 90], ['FFG', 13, 40]]],
                ['coastal', 'Coastal Lime Products', 'Joseph Fernandes', 'Manager', 'Goa', 'Goa', 'Cold Call', 'Medium', 'SMB', 'Lime',
                    'Raw minerals for lime kiln', 15, 'sent', [['RM', 9, 12000], ['RM', 13, 5000]]],
                ['gujaratquartz', 'Gujarat Quartz Exports', 'Imran Shaikh', 'Export Head', 'Surat', 'Gujarat', 'Referral', 'Medium', 'Enterprise', 'Exports',
                    'Final finished goods for export, lost on rate', 25, 'rejected', [['FFG', 4, 70]]],
                ['telangana', 'Telangana Stone Mart', 'Lakshmi Rao', 'Owner', 'Warangal', 'Telangana', 'Website Form', 'Low', 'SMB', 'Stone Crafts',
                    'Enquiry for raw material and final finished goods bags', 2, 'new', [['RM', 4, 7000], ['FFG', 12, 30]]],
            ],
        ];
    }
}
