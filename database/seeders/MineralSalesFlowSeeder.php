<?php

namespace Database\Seeders;

use App\Core\Branch\BranchContext;
use App\Core\Company\CompanyContext;
use App\Core\Tenant\TenantContext;
use App\Domains\Accounting\Models\Journal;
use App\Domains\HRMS\Models\Branch;
use App\Domains\HRMS\Models\Company;
use App\Domains\Inventory\Services\StockService;
use App\Domains\Sales\Events\InvoicePosted;
use App\Domains\Sales\Models\CustomerPayment;
use App\Domains\Sales\Models\DispatchOrder;
use App\Domains\Sales\Models\Invoice;
use App\Domains\Sales\Models\MaterialRequirement;
use App\Domains\Sales\Models\SalesOrder;
use App\Domains\Sales\Repositories\SalesOrderRepository;
use App\Domains\Sales\Services\CustomerPaymentService;
use App\Domains\Sales\Services\DispatchOrderService;
use App\Domains\Sales\Services\MaterialRequirementService;
use App\Domains\Sales\Services\SalesInvoiceCreationService;
use App\Models\Tenant;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\Support\MineralOrg;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Anand Plaza Mineral demo: takes the 'order' sales orders that MineralCrmSalesSeeder made (Confirmed, no documents yet) through the
 * rest of the sales flow with the app's own services, all in the last five weeks (never before 2026-11-05, never after today):
 *
 *   issue slip (material requirement) -> release -> dispatch order (create, confirm, ship) -> invoice (journal posted) -> customer payment
 *
 * Every sales order ends at a different stage (see scenarios()). Which order gets which scenario is decided at run time: orders are
 * taken alternately from the two companies, branches A and B first; an order whose branch warehouse does not hold the stock for all its
 * lines is skipped and stays Confirmed (nothing is created for it). Inter-company orders are never touched.
 *
 * Needs MineralOrg companies, MineralCrmSalesSeeder and the opening stock (MineralOpeningStockSeeder) first. Run through MineralDemoSeeder.
 * Not one big transaction: each service call is its own transaction, each order has its own try/catch (a failed order is reported and the
 * next one goes on). Safe to re-run: an order that already has a dispatch order or invoice is left alone. purge() removes everything
 * this seeder creates (call it before the opening stock purge and before the sales orders / customers are deleted).
 */
class MineralSalesFlowSeeder extends Seeder
{
    /** No document is dated before this day (the demo window is the last five weeks). */
    private const WINDOW_START = '2026-11-05';

    private const SO_TAIL_STATUSES = ['In Fulfillment', 'Processing', 'Partially Shipped', 'Shipped', 'Completed', 'Partially Delivered', 'Delivered'];

    /** Payment method => bank / cash ledger code (chart_of_accounts.code, is_cash_or_bank). null result = the app's default bank account. */
    private const BANK_CODES = ['Bank Transfer' => '1021', 'Cheque' => '1022', 'Cash' => '1010', 'UPI / QR' => '1023'];

    private int $tenantId;

    private int $adminId;

    private Carbon $today;

    private SalesOrderRepository $orders;

    private MaterialRequirementService $requirements;

    private DispatchOrderService $dispatches;

    private SalesInvoiceCreationService $invoices;

    private CustomerPaymentService $payments;

    /** Problems found while running (missing journals, failed orders): printed at the end. */
    private array $issues = [];

    public function run(): void
    {
        $tenant = Tenant::where('slug', config('tenancy.local_fallback_slug', 'demo'))->first() ?? Tenant::first();
        if (! $tenant) {
            $this->command?->error('No tenant found.');

            return;
        }
        app(TenantContext::class)->set($tenant);
        $this->tenantId = $tenant->id;
        $this->today = Carbon::today();
        $this->adminId = (int) (User::where('email', 'admin@example.com')->value('id') ?: User::value('id'));

        $this->orders = app(SalesOrderRepository::class);
        $this->requirements = app(MaterialRequirementService::class);
        $this->dispatches = app(DispatchOrderService::class);
        $this->invoices = app(SalesInvoiceCreationService::class);
        $this->payments = app(CustomerPaymentService::class);

        $orgs = MineralOrg::load($tenant->id);
        $branches = [];
        foreach ($orgs as $org) {
            foreach ($org['branches'] as $b) {
                $branches[$b['id']] = ['prefix' => $org['prefix'], 'company_id' => $org['company_id']] + $b;
            }
        }

        $queue = $this->orderQueue($orgs, $branches);
        if ($queue->isEmpty()) {
            $this->command?->warn('No Confirmed mineral sales orders found. Run MineralCrmSalesSeeder first.');

            return;
        }

        $company = app(CompanyContext::class);
        $branch = app(BranchContext::class);
        $savedCompany = $company->company();
        $savedBranch = $branch->branch();

        $scenarios = self::scenarios();
        $rows = [];
        try {
            foreach ($queue as $soRow) {
                $b = $branches[$soRow->branch_id];
                // StockService / journals / numbering read the company and branch from these contexts.
                $company->set(Company::withoutGlobalScopes()->find($soRow->company_id));
                $branch->set(Branch::withoutGlobalScopes()->find($soRow->branch_id));

                $res = ['so' => $soRow->sales_order_number, 'where' => $b['prefix'].' / '.$b['code'], 'stage' => '', 'invoices' => '', 'paid' => '', 'due' => '', 'note' => ''];
                try {
                    $this->process($soRow, $scenarios, $res);
                } catch (Throwable $e) {
                    $res['stage'] = 'FAILED after: '.($res['stage'] ?: 'start');
                    $res['note'] = $this->short($e->getMessage());
                    $this->issues[] = "SO {$soRow->sales_order_number}: {$e->getMessage()}";
                    $this->command?->warn("SO {$soRow->sales_order_number} failed: ".$this->short($e->getMessage(), 200));
                }
                $rows[] = $this->summaryRow($soRow->id, $res);
            }
        } finally {
            $company->set($savedCompany);
            $branch->set($savedBranch);
        }

        $this->command?->info('Sales flow for mineral sales orders:');
        $this->command?->table(['Sales order', 'Company / branch', 'Stage reached', 'Invoices', 'Paid', 'Due', 'Note'], $rows);
        if ($this->issues) {
            $this->command?->warn(count($this->issues).' problem(s):');
            foreach ($this->issues as $issue) {
                $this->command?->line(' - '.$issue);
            }
        }
    }

    /**
     * Scenarios in priority order: the first order that can be served gets the first scenario, and so on (orders are alternated
     * between the two companies, so each company gets a spread). When there are more orders than scenarios the rest stay untouched.
     *
     * pay: per invoice (in shipment order) a list of receipts [method, share of the invoice total (null = what is left), cap in rupees].
     */
    private static function scenarios(): array
    {
        return [
            ['key' => 'paid', 'ship' => 'full', 'credit' => 30, 'payGap' => 6, 'pay' => [[['Bank Transfer', null, null]]]],
            ['key' => 'two_shipments', 'ship' => 'two', 'credit' => 30, 'payGap' => 5, 'pay' => [[['Bank Transfer', null, null]], [['Cash', 0.4, 150000]]]],
            ['key' => 'overdue', 'ship' => 'full', 'credit' => 7, 'early' => true, 'pay' => []],
            ['key' => 'paid', 'ship' => 'full', 'credit' => 30, 'payGap' => 8, 'pay' => [[['UPI / QR', null, 100000], ['Bank Transfer', null, null]]]],
            ['key' => 'released', 'ship' => 'none'],
            ['key' => 'dispatch_confirmed', 'ship' => 'confirm'],
            ['key' => 'credit', 'ship' => 'full', 'credit' => 30, 'late' => true, 'pay' => [], 'onAccount' => ['Bank Transfer', 0.1]],
            ['key' => 'paid', 'ship' => 'full', 'credit' => 30, 'payGap' => 10, 'pay' => [[['Cheque', null, null]]]],
            ['key' => 'partially_shipped', 'ship' => 'first', 'credit' => 30, 'payGap' => 4, 'pay' => [[['Cheque', 0.5, null]]]],
            ['key' => 'two_shipments', 'ship' => 'two', 'credit' => 30, 'payGap' => 7, 'pay' => [[['Cheque', null, null]], []]],
            ['key' => 'paid', 'ship' => 'full', 'credit' => 30, 'payGap' => 5, 'pay' => [[['Bank Transfer', null, null]]]],
        ];
    }

    /**
     * Confirmed, non inter-company sales orders of the two mineral companies (customers with a mineral-demo.test e-mail) that have
     * no dispatch order and no invoice yet; orders whose branch warehouse can cover every line come first, alternating between the
     * companies and in branch order A, B, C; the others (no stock) follow so they are reported as skipped.
     */
    private function orderQueue(array $orgs, array $branches)
    {
        $rows = DB::table('sales_orders as s')
            ->join('customers as c', 'c.id', '=', 's.customer_id')
            ->where('s.tenant_id', $this->tenantId)
            ->whereIn('s.company_id', array_column($orgs, 'company_id'))
            ->where('s.is_inter_company', 0)
            ->where('s.status', 'Confirmed')
            ->where('c.email', 'like', '%mineral-demo.test')
            ->whereNull('s.deleted_at')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('dispatch_orders as d')->whereColumn('d.sales_order_id', 's.id'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('invoices as i')->whereColumn('i.sales_order_id', 's.id'))
            ->orderBy('s.id')
            ->get(['s.id', 's.sales_order_number', 's.company_id', 's.branch_id', 's.order_date', 's.sales_person_id']);

        $slotOrder = ['A' => 0, 'B' => 1, 'C' => 2];
        $stocked = $rows->filter(fn ($r) => $this->hasStockFor($r->id))->values();
        $unstocked = $rows->reject(fn ($r) => $this->hasStockFor($r->id))->values();

        // Alternate companies: nth order of company 1, nth order of company 2, ...
        $rank = function ($coll) use ($branches, $slotOrder) {
            $nth = [];
            $out = [];
            foreach ($coll->sortBy(fn ($r) => [$slotOrder[$branches[$r->branch_id]['slot']], $r->id])->values() as $r) {
                $out[] = [$nth[$r->company_id] = ($nth[$r->company_id] ?? -1) + 1, $r->company_id, $r];
            }
            usort($out, fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

            return collect($out)->map(fn ($x) => $x[2]);
        };

        return $rank($stocked)->concat($rank($unstocked))->values();
    }

    /** Plain read of the stock tables (no model scopes): does the SO line's warehouse hold the quantity? */
    private function hasStockFor(int $salesOrderId): bool
    {
        $lines = DB::table('sales_order_items')->where('sales_order_id', $salesOrderId)->get(['product_id', 'warehouse_id', 'quantity']);
        foreach ($lines as $l) {
            $stock = DB::table('product_warehouse_stocks')
                ->where('tenant_id', $this->tenantId)->where('product_id', $l->product_id)->where('warehouse_id', $l->warehouse_id)
                ->first(['quantity', 'reserved_qty']);
            $avail = $stock ? (float) $stock->quantity - (float) $stock->reserved_qty : 0.0;
            if ($avail + 0.0001 < (float) $l->quantity) {
                return false;
            }
        }

        return $lines->isNotEmpty();
    }

    // -----------------------------------------------------------------------------------------------------------------
    // One sales order
    // -----------------------------------------------------------------------------------------------------------------

    private $scenarioQueue;

    private function nextScenario(array $scenarios): ?array
    {
        $this->scenarioQueue ??= $scenarios;

        return array_shift($this->scenarioQueue);
    }

    private function process(object $soRow, array $scenarios, array &$res): void
    {
        $so = SalesOrder::with('items')->find($soRow->id);
        if (! $so) {
            throw new RuntimeException('Sales order not visible in its company / branch scope.');
        }

        // Real stock check through the app's own reader (same scoping the services use).
        $short = [];
        foreach ($so->items as $item) {
            if ($item->isService()) {
                continue;
            }
            $avail = StockService::getAvailableStock((int) $item->product_id, (int) $item->warehouse_id);
            if ($avail + 0.0001 < (float) $item->quantity) {
                $short[] = "{$item->item_name}: need ".$this->num($item->quantity).', have '.$this->num($avail);
            }
        }
        if ($short) {
            $res['stage'] = 'Skipped, no stock (stays Confirmed)';
            $res['note'] = $this->short(implode('; ', $short), 140);
            $this->issues[] = "SO {$so->sales_order_number} not processed, short of stock: ".implode('; ', $short);

            return;
        }

        $sc = $this->nextScenario($scenarios);
        if ($sc === null) {
            $res['stage'] = 'Untouched (Confirmed)';

            return;
        }

        $userId = (int) ($so->sales_person_id ?: $this->adminId);
        $base = Carbon::parse(max((string) $soRow->order_date, self::WINDOW_START))->startOfDay();
        if ($base->gt($this->today)) {
            $base = $this->today->copy();
        }
        $sc['early'] ??= false;

        // 1. Issue slip (material requirement)
        $existingMr = DB::table('material_requirements')->where('sales_order_id', $so->id)->whereNull('deleted_at')->exists();
        $mr = $this->orders->confirmOrder($so, $this->nextRequirementNumber());
        if (! $mr) {
            throw new RuntimeException('No material requirement was generated (service only order?).');
        }
        $dMr = $this->step($base, 1);
        if (! $existingMr) {
            DB::table('material_requirements')->where('id', $mr->id)->update(['requirement_date' => $dMr->toDateString(), 'created_at' => $this->stamp($dMr), 'updated_at' => $this->stamp($dMr)]);
        }
        $res['stage'] = 'Issue slip '.$mr->requirement_number;

        // 2. Release
        $mr->load('items');
        $allReleased = $mr->items->every(fn ($i) => (float) $i->quantity_released >= (float) ($i->quantity_ordered > 0 ? $i->quantity_ordered : $i->quantity));
        if (! $allReleased) {
            $this->requirements->releaseForDispatch($mr);
        }
        $dRelease = $this->step($dMr, 1);
        $res['stage'] = 'Released';
        if ($sc['ship'] === 'none') {
            return;
        }

        // 3. Shipments (+ invoice + payments per shipment)
        $mr->load('items');
        $full = $mr->items->mapWithKeys(fn ($i) => [$i->sales_order_item_id => (float) $i->quantity_released])->all();
        $first = [];
        $rest = [];
        foreach ($full as $soItemId => $qty) {
            $part = floor($qty * 0.6);
            $part = ($part <= 0 || $part >= $qty) ? $qty : $part;
            $first[$soItemId] = $part;
            $rest[$soItemId] = $qty - $part;
        }
        $shipments = match ($sc['ship']) {
            'two' => [$first, array_filter($rest, fn ($q) => $q > 0)],
            'first' => [$first],
            default => [$full], // 'full' and 'confirm'
        };

        $dShip = $this->step($dRelease, $sc['early'] ? 0 : 1);
        $onlyConfirm = $sc['ship'] === 'confirm';
        $invoiceNumbers = [];
        foreach ($shipments as $n => $qtys) {
            if ($n > 0) {
                $dShip = $this->step($dShip, 5);
            }
            $dispatch = $this->shipment($so, $mr, $qtys, $dShip, $userId, $n, $onlyConfirm);
            if ($onlyConfirm) {
                $res['stage'] = 'Dispatch '.$dispatch->dispatch_number.' confirmed, not shipped';

                return;
            }
            $res['stage'] = match (true) {
                $sc['ship'] === 'first' => 'Partially shipped (first lot only)',
                $sc['ship'] === 'two' => $n === 0 ? 'Partially shipped (lot 1 of 2)' : 'Shipped in 2 lots',
                default => 'Shipped',
            };

            // 4. Invoice for this shipment, dated the day it left
            $dInvoice = $dShip->copy();
            if (! empty($sc['late'])) {
                $dInvoice = $this->step($dShip, 8);
            }
            $invoice = $this->invoice($so, $dispatch, $dInvoice, $sc);
            $invoiceNumbers[] = $invoice->invoice_number;
            $res['stage'] = $res['stage'].', invoiced';

            // 5. Payments
            $dPay = $dInvoice->copy();
            foreach ($sc['pay'][$n] ?? [] as $k => [$method, $share, $cap]) {
                $dPay = $this->step($dPay, $k === 0 ? ($sc['payGap'] ?? 5) : 4);
                $invoice->refresh();
                $amount = (float) $invoice->balance_due;
                if ($share !== null) {
                    $amount = min($amount, (float) $invoice->total_amount * $share);
                }
                if ($cap !== null) {
                    $amount = min($amount, (float) $cap);
                }
                $amount = round($amount, 2);
                if ($amount > 0) {
                    $this->receive($so, $invoice, $amount, $method, $dPay);
                }
            }
            if (! empty($sc['onAccount'])) {
                [$method, $share] = $sc['onAccount'];
                $amount = max(100.0, floor((float) $invoice->total_amount * $share / 100) * 100);
                $this->receive($so, null, $amount, $method, $this->step($dInvoice, 4), true);
            }
        }

        $this->refreshOrder($so);
    }

    // -----------------------------------------------------------------------------------------------------------------
    // Steps
    // -----------------------------------------------------------------------------------------------------------------

    /** Dispatch order for the given quantities (sales order item id => qty): create, confirm and (unless $onlyConfirm) ship. */
    private function shipment(SalesOrder $so, MaterialRequirement $mr, array $qtys, Carbon $date, int $userId, int $n, bool $onlyConfirm): DispatchOrder
    {
        $mr->load('items');
        $items = [];
        foreach ($mr->items as $mi) {
            $qty = (float) ($qtys[$mi->sales_order_item_id] ?? 0);
            if ($qty <= 0) {
                continue;
            }
            $items[] = [
                'product_id' => $mi->product_id,
                'warehouse_id' => $mi->warehouse_id,
                'quantity' => $qty,
                'sales_order_item_id' => $mi->sales_order_item_id,
                'material_requirement_item_id' => $mi->id,
            ];
        }
        if (! $items) {
            throw new RuntimeException('Nothing left to dispatch.');
        }

        $carriers = ['Rajdhani Roadways', 'VRL Logistics', 'Gati Transport', 'Safexpress'];
        $state = ($so->company_id && DB::table('companies')->where('id', $so->company_id)->value('state') === 'Maharashtra') ? 'MH12' : 'RJ14';
        $seq = ($so->id * 7 + $n * 3) % 90 + 10;

        $dispatch = $this->dispatches->createDispatchOrder([
            'sales_order_id' => $so->id,
            'material_requirement_id' => $mr->id,
            'dispatch_date' => $date->toDateString(),
            'carrier' => $carriers[$so->id % count($carriers)],
            'vehicle_number' => sprintf('%s-%s-%04d', $state, ['AB', 'CD', 'EF', 'GH'][$so->id % 4], 1000 + $seq * 37),
            'driver_name' => ['Ramesh Yadav', 'Sukhdev Singh', 'Imran Khan', 'Prakash Patil'][$so->id % 4],
            'driver_phone' => '98'.sprintf('%08d', 10000000 + $so->id * 7919),
            'lr_number' => 'LR'.$date->format('ymd').sprintf('%03d', $seq),
            'lr_date' => $date->toDateString(),
            'items' => $items,
        ], $userId);

        $dispatch = $this->dispatches->confirmDispatchOrder($dispatch->fresh('items'));
        if (! $onlyConfirm) {
            $dispatch = $this->dispatches->shipDispatchOrder($dispatch->fresh('items'));
        }

        DB::table('dispatch_orders')->where('id', $dispatch->id)->update(['created_at' => $this->stamp($date), 'updated_at' => $this->stamp($date)]);
        if (! $onlyConfirm) {
            $this->alignOutflowDates($dispatch, $date);
            if (! $this->journalExists('DispatchOrder', $dispatch->id)) {
                $this->issues[] = "SO {$so->sales_order_number}: shipped {$dispatch->dispatch_number} but no COGS journal was posted (the service swallows the error).";
            }
        }

        return $dispatch->fresh('items');
    }

    /** Invoice for what the dispatch shipped; same steps as InvoiceController::store: create, link the dispatch, refresh the order, post. */
    private function invoice(SalesOrder $so, DispatchOrder $dispatch, Carbon $date, array $sc): Invoice
    {
        $so->load('items');
        $soItems = $so->items->keyBy('id');
        $lines = [];
        foreach ($dispatch->items as $di) {
            $soItem = $soItems[$di->sales_order_item_id] ?? null;
            if (! $soItem) {
                throw new RuntimeException("Dispatch line of product {$di->product_id} has no sales order line.");
            }
            $lines[] = [
                'product_id' => $di->product_id,
                'item_name' => $soItem->item_name,
                'quantity' => (float) $di->quantity_dispatched,
                // The service converts from the display currency to base; our price is already base.
                'unit_price' => convert_from_base((float) $soItem->unit_price),
                'tax_rate' => (float) $soItem->tax_rate,
                'sales_order_item_id' => $soItem->id,
                'material_requirement_item_id' => $di->material_requirement_item_id,
                'warehouse_id' => $di->warehouse_id,
            ];
        }

        $credit = (int) ($sc['credit'] ?? 30);
        $due = $date->copy()->addDays($credit);
        if (! empty($sc['early']) && ! $due->lt($this->today)) {
            $due = $this->today->copy()->subDay();           // overdue on purpose
            if ($due->lt($date)) {
                $due = $date->copy();
            }
        }

        $invoice = $this->invoices->createDraftInvoice([
            'tenant_id' => $this->tenantId,
            'company_id' => $so->company_id,
            'branch_id' => $so->branch_id,
            'customer_id' => $so->customer_id,
            'sales_order_id' => $so->id,
            'invoice_number' => $this->nextInvoiceNumber(),
            'invoice_date' => $date->toDateString(),
            'due_date' => $due->toDateString(),
            'payment_terms' => $so->payment_terms,
            'gst_type' => $so->gst_type ?: 'cgst_sgst',
            'tax_type' => $so->tax_type ?: 'item_wise_tax',
            'tax_mode' => $so->effective_tax_mode,
            'discount_type' => 'without_discount',
            'notes' => "Against dispatch {$dispatch->dispatch_number}",
            'items' => $lines,
        ]);

        // Link the dispatch to the invoice (order, then line by line) like the invoice screen does.
        DB::table('dispatch_orders')->where('id', $dispatch->id)->update(['invoice_id' => $invoice->id]);
        foreach ($invoice->items as $ii) {
            DB::table('dispatch_order_items')->where('dispatch_order_id', $dispatch->id)->where('product_id', $ii->product_id)->update(['invoice_item_id' => $ii->id]);
        }
        foreach ($so->items as $soItem) {
            $soItem->refreshStatus();
        }
        $so->refresh()->refreshFulfillmentStatus();

        // Posting the journal flips Draft to Posted (the listener does both, synchronously).
        event(new InvoicePosted($invoice));

        $invoice = Invoice::find($invoice->id);
        DB::table('invoices')->where('id', $invoice->id)->update(['created_at' => $this->stamp($date), 'updated_at' => $this->stamp($date)]);
        if (! $this->journalExists('Invoice', $invoice->id) || $invoice->status === 'Draft') {
            $this->issues[] = "SO {$so->sales_order_number}: invoice {$invoice->invoice_number} has no journal / stayed {$invoice->status} (see accounting_posting_failures).";
        }

        return $invoice;
    }

    /** Customer receipt: against the invoice, or on account (no invoice) when $invoice is null. */
    private function receive(SalesOrder $so, ?Invoice $invoice, float $amount, string $method, Carbon $date, bool $onAccount = false): void
    {
        $bankId = DB::table('chart_of_accounts')->where('tenant_id', $this->tenantId)->where('code', self::BANK_CODES[$method] ?? '')
            ->where('is_cash_or_bank', 1)->whereNull('deleted_at')->value('id');
        $ref = match ($method) {
            'Bank Transfer' => 'UTR'.strtoupper(substr(md5($so->id.$amount.$date), 0, 12)),
            'Cheque' => 'CHQ-'.str_pad((string) (100000 + ($so->id * 131 + (int) $amount) % 899999), 6, '0', STR_PAD_LEFT),
            'UPI / QR' => 'UPI'.str_pad((string) abs(crc32($so->id.$amount.$date)), 12, '4'),
            default => null,
        };

        $payment = $this->payments->receive([
            'tenant_id' => $this->tenantId,
            'company_id' => $so->company_id,
            'branch_id' => $so->branch_id,
            'customer_id' => $so->customer_id,
            'payment_date' => $date->toDateString(),
            'payment_method' => $method,
            'amount' => $amount,
            'bank_account_id' => $bankId,
            'reference_no' => $ref,
            'notes' => $onAccount ? 'Advance received on account' : "Against {$invoice?->invoice_number}",
            'allocations' => $invoice ? [$invoice->id => $amount] : [],
        ]);
        DB::table('customer_payments')->where('id', $payment->id)->update(['created_at' => $this->stamp($date), 'updated_at' => $this->stamp($date)]);

        if (! $this->journalExists('customer_payment', $payment->id)) {
            $this->issues[] = "SO {$so->sales_order_number}: payment {$payment->payment_number} has no journal (see accounting_posting_failures).";
        }
    }

    private function refreshOrder(SalesOrder $so): void
    {
        $so->refresh();
        foreach ($so->items()->get() as $item) {
            $item->refreshStatus();
        }
        $so->refreshFulfillmentStatus();
    }

    // -----------------------------------------------------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------------------------------------------------

    /** $prev plus $days, never after today (documents never get a future date) and never before $prev. */
    private function step(Carbon $prev, int $days): Carbon
    {
        $d = $prev->copy()->addDays(max(0, $days));

        return $d->gt($this->today) ? $this->today->copy() : $d;
    }

    private function stamp(Carbon $date): string
    {
        $t = $date->copy()->setTime(11, 0);

        return ($t->gt(now()) ? now() : $t)->toDateTimeString();
    }

    /** Next MR number over every company and branch (the service's own generator only sees the current branch). */
    private function nextRequirementNumber(): string
    {
        $prefix = 'MR-'.now()->format('Y').'-';
        $max = 0;
        foreach (DB::table('material_requirements')->where('requirement_number', 'like', $prefix.'%')->pluck('requirement_number') as $n) {
            $max = max($max, (int) substr($n, strlen($prefix)));
        }

        return $prefix.str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
    }

    /** Next invoice number over the whole tenant: the service's generator only looks inside the current company / branch scope. */
    private function nextInvoiceNumber(): string
    {
        $max = 0;
        foreach (DB::table('invoices')->where('tenant_id', $this->tenantId)->where('invoice_number', 'like', 'INV-%')->pluck('invoice_number') as $n) {
            $max = max($max, (int) preg_replace('/\D/', '', $n));
        }

        return 'INV-'.str_pad((string) ($max + 1), 5, '0', STR_PAD_LEFT);
    }

    private function journalExists(string $referenceType, int $referenceId): bool
    {
        return DB::table('journals')->where('tenant_id', $this->tenantId)->where('reference_type', $referenceType)
            ->where('reference_id', $referenceId)->whereNull('deleted_at')->exists();
    }

    /**
     * The stock ledger rows of the shipment get the dispatch date, but never earlier than the first stock-in of that product and
     * warehouse (so the ledger never reads as an outflow before the opening stock).
     */
    private function alignOutflowDates(DispatchOrder $dispatch, Carbon $date): void
    {
        $out = DB::table('stock_transactions')->where('tenant_id', $this->tenantId)->where('type', 'OUT')
            ->where('reference_type', 'DispatchOrder')->where('reference_id', $dispatch->id)->get(['id', 'product_id', 'warehouse_id']);
        foreach ($out as $tx) {
            $firstIn = DB::table('stock_transactions')->where('tenant_id', $this->tenantId)->where('type', 'IN')
                ->where('product_id', $tx->product_id)->where('warehouse_id', $tx->warehouse_id)->min('created_at');
            $at = Carbon::parse($this->stamp($date));
            if ($firstIn && $at->lte(Carbon::parse($firstIn))) {
                $at = Carbon::parse($firstIn)->addMinute();
                if ($at->gt(now())) {
                    $at = now();
                }
            }
            DB::table('stock_transactions')->where('id', $tx->id)->update(['created_at' => $at->toDateTimeString(), 'updated_at' => $at->toDateTimeString()]);
        }
    }

    private function summaryRow(int $soId, array $res): array
    {
        $inv = DB::table('invoices')->where('sales_order_id', $soId)->orderBy('id')->get(['invoice_number', 'status', 'due_date', 'amount_paid', 'balance_due', 'total_amount']);
        $paid = (float) $inv->sum('amount_paid');
        $due = (float) $inv->sum('balance_due');
        $onAccount = (float) DB::table('customer_payments as p')->where('p.customer_id', DB::table('sales_orders')->where('id', $soId)->value('customer_id'))
            ->where('p.notes', 'Advance received on account')->sum('amount');

        // Name the end state when the flow ran through to the invoice.
        if ($inv->isNotEmpty() && ! str_starts_with($res['stage'], 'FAILED')) {
            $label = match (true) {
                $due <= 0.004 => 'Paid',
                $paid > 0 => 'Part-paid',
                $inv->contains(fn ($i) => $i->due_date < $this->today->toDateString()) => 'Invoiced, unpaid (overdue)',
                default => 'Invoiced, unpaid',
            };
            $res['stage'] = $label.' | '.$res['stage'];
        }
        if ($onAccount > 0) {
            $res['note'] = trim($res['note'].' On-account receipt '.$this->num($onAccount));
        }

        return [
            $res['so'], $res['where'], $res['stage'],
            $inv->pluck('invoice_number')->implode(', '),
            $inv->isEmpty() ? '' : $this->num($paid),
            $inv->isEmpty() ? '' : $this->num($due),
            $res['note'],
        ];
    }

    private function num(float|int|string $v): string
    {
        $s = number_format((float) $v, 4, '.', '');

        return str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s;
    }

    private function short(string $s, int $len = 90): string
    {
        $s = preg_replace('/\s+/', ' ', $s);

        return mb_strlen($s) > $len ? mb_substr($s, 0, $len - 1).'…' : $s;
    }

    // -----------------------------------------------------------------------------------------------------------------
    // Purge
    // -----------------------------------------------------------------------------------------------------------------

    /**
     * Removes everything this seeder created for the two mineral companies (or for customers with a mineral-demo.test e-mail), in
     * foreign key order: payments and allocations, the journals / bill register / audit rows / posting failures of the invoices,
     * dispatch orders and payments, stock outflows and reservations of the dispatch orders (stock on hand is given back), dispatch
     * orders, invoices, issue slips. The sales orders go back to Confirmed / Pending so they can be deleted or processed again.
     * Never touches the original company. Call it BEFORE the opening stock purge and before the sales orders / customers are deleted.
     */
    public static function purge(int $tenantId): void
    {
        $names = array_map(fn ($d) => $d['company']['company_name'], MineralOrg::COMPANIES);
        $companyIds = DB::table('companies')->where('tenant_id', $tenantId)->whereIn('company_name', $names)->pluck('id')->all();
        $customerIds = DB::table('customers')->where('tenant_id', $tenantId)->where('email', 'like', '%mineral-demo.test')->pluck('id')->all();
        if (! $companyIds && ! $customerIds) {
            return;
        }

        $mine = fn ($q, string $companyCol = 'company_id', ?string $customerCol = null) => $q->where('tenant_id', $tenantId)
            ->where(function ($w) use ($companyIds, $customerIds, $companyCol, $customerCol) {
                $w->whereIn($companyCol, $companyIds ?: [0]);
                if ($customerCol !== null) {
                    $w->orWhereIn($customerCol, $customerIds ?: [0]);
                }
            });

        DB::transaction(function () use ($tenantId, $companyIds, $customerIds, $mine) {
            $soIds = $mine(DB::table('sales_orders'), 'company_id', 'customer_id')->pluck('id')->all();

            $invoiceIds = DB::table('invoices')->where('tenant_id', $tenantId)->where(function ($w) use ($companyIds, $customerIds, $soIds) {
                $w->whereIn('company_id', $companyIds ?: [0])->orWhereIn('customer_id', $customerIds ?: [0])->orWhereIn('sales_order_id', $soIds ?: [0]);
            })->pluck('id')->all();
            $paymentIds = $mine(DB::table('customer_payments'), 'company_id', 'customer_id')->pluck('id')->all();
            $dispatchIds = DB::table('dispatch_orders')->where('tenant_id', $tenantId)->where(function ($w) use ($companyIds, $soIds) {
                $w->whereIn('company_id', $companyIds ?: [0])->orWhereIn('sales_order_id', $soIds ?: [0]);
            })->pluck('id')->all();
            $mrIds = DB::table('material_requirements')->where('tenant_id', $tenantId)->where(function ($w) use ($companyIds, $soIds) {
                $w->whereIn('company_id', $companyIds ?: [0])->orWhereIn('sales_order_id', $soIds ?: [0]);
            })->pluck('id')->all();

            // 1. Payments
            DB::table('payment_allocations')->where(function ($w) use ($paymentIds, $invoiceIds) {
                $w->whereIn('customer_payment_id', $paymentIds ?: [0])->orWhereIn('invoice_id', $invoiceIds ?: [0]);
            })->delete();

            // 2. Journals of these documents, with their lines, bill register rows, audit rows and posting failures
            $journalIds = DB::table('journals')->where('tenant_id', $tenantId)->where(function ($w) use ($invoiceIds, $dispatchIds, $paymentIds) {
                $w->where(fn ($x) => $x->where('reference_type', 'Invoice')->whereIn('reference_id', $invoiceIds ?: [0]))
                    ->orWhere(fn ($x) => $x->where('reference_type', 'DispatchOrder')->whereIn('reference_id', $dispatchIds ?: [0]))
                    ->orWhere(fn ($x) => $x->where('reference_type', 'customer_payment')->whereIn('reference_id', $paymentIds ?: [0]));
            })->pluck('id')->all();
            if ($journalIds) {
                $entryIds = DB::table('journal_entries')->whereIn('journal_id', $journalIds)->pluck('id')->all();
                if ($entryIds) {
                    DB::table('bill_allocations')->whereIn('journal_entry_id', $entryIds)->delete();
                }
                DB::table('accounting_audit_logs')->where('tenant_id', $tenantId)->where('subject_type', Journal::class)->whereIn('subject_id', $journalIds)->delete();
                DB::table('journal_entries')->whereIn('journal_id', $journalIds)->delete();
                DB::table('journals')->whereIn('id', $journalIds)->delete();
            }
            if ($invoiceIds) {
                DB::table('bill_allocations')->whereIn('bill_reference_id', DB::table('bill_references')->where('tenant_id', $tenantId)->where('source_type', 'Invoice')->whereIn('source_id', $invoiceIds)->select('id'))->delete();
                DB::table('bill_references')->where('tenant_id', $tenantId)->where('source_type', 'Invoice')->whereIn('source_id', $invoiceIds)->delete();
            }
            DB::table('accounting_posting_failures')->where('tenant_id', $tenantId)->where(function ($w) use ($invoiceIds, $paymentIds, $dispatchIds) {
                $w->where(fn ($x) => $x->where('model_class', Invoice::class)->whereIn('model_id', $invoiceIds ?: [0]))
                    ->orWhere(fn ($x) => $x->where('model_class', CustomerPayment::class)->whereIn('model_id', $paymentIds ?: [0]))
                    ->orWhere(fn ($x) => $x->where('model_class', DispatchOrder::class)->whereIn('model_id', $dispatchIds ?: [0]));
            })->delete();

            DB::table('customer_payments')->whereIn('id', $paymentIds ?: [0])->delete();

            // 3. Stock: give back reservations and outflows of these dispatch orders, then remove their rows
            if ($dispatchIds) {
                $reservations = DB::table('stock_reservations')->where('tenant_id', $tenantId)->where('reference_type', 'DispatchOrder')
                    ->whereIn('reference_id', $dispatchIds)->where('status', 'Active')->get(['product_id', 'warehouse_id', 'reserved_qty']);
                foreach ($reservations as $r) {
                    DB::table('product_warehouse_stocks')->where('tenant_id', $tenantId)->where('product_id', $r->product_id)->where('warehouse_id', $r->warehouse_id)
                        ->update(['reserved_qty' => DB::raw('GREATEST(reserved_qty - '.(float) $r->reserved_qty.', 0)')]);
                }
                $outflows = DB::table('stock_transactions')->where('tenant_id', $tenantId)->where('type', 'OUT')->where('reference_type', 'DispatchOrder')
                    ->whereIn('reference_id', $dispatchIds)->get(['id', 'product_id', 'warehouse_id', 'quantity']);
                foreach ($outflows as $o) {
                    DB::table('product_warehouse_stocks')->where('tenant_id', $tenantId)->where('product_id', $o->product_id)->where('warehouse_id', $o->warehouse_id)
                        ->update(['quantity' => DB::raw('quantity + '.(float) $o->quantity)]);
                }
                foreach ($outflows->unique(fn ($o) => $o->product_id.'-'.$o->warehouse_id) as $o) {
                    DB::table('product_warehouse_stocks')->where('tenant_id', $tenantId)->where('product_id', $o->product_id)->where('warehouse_id', $o->warehouse_id)
                        ->update(['available_qty' => DB::raw('GREATEST(quantity - reserved_qty, 0)')]);
                }
                if ($outflows->isNotEmpty()) {
                    DB::table('serial_numbers')->whereIn('stock_transaction_id_out', $outflows->pluck('id'))->update(['stock_transaction_id_out' => null]);
                    DB::table('stock_transactions')->whereIn('id', $outflows->pluck('id'))->delete();
                }
                DB::table('stock_reservations')->where('tenant_id', $tenantId)->where('reference_type', 'DispatchOrder')->whereIn('reference_id', $dispatchIds)->delete();
            }
            if ($mrIds) {
                DB::table('stock_reservations')->where('tenant_id', $tenantId)->whereIn('reference_type', ['DeliveryOrder', 'MaterialRequirement'])->whereIn('reference_id', $mrIds)->delete();
            }

            // 4. Dispatch orders (lines first: they point at invoice lines), then invoices
            DB::table('dispatch_order_items')->whereIn('dispatch_order_id', $dispatchIds ?: [0])->delete();
            DB::table('dispatch_orders')->whereIn('id', $dispatchIds ?: [0])->delete();
            DB::table('invoice_items')->whereIn('invoice_id', $invoiceIds ?: [0])->delete();
            DB::table('invoices')->whereIn('id', $invoiceIds ?: [0])->delete();

            // 5. Issue slips
            if ($mrIds) {
                $mrItemIds = DB::table('material_requirement_items')->whereIn('material_requirement_id', $mrIds)->pluck('id')->all();
                if ($mrItemIds) {
                    DB::table('serial_numbers')->whereIn('material_requirement_item_id', $mrItemIds)->update(['material_requirement_item_id' => null]);
                    DB::table('material_requirement_items')->whereIn('id', $mrItemIds)->delete();
                }
                DB::table('material_requirements')->whereIn('id', $mrIds)->delete();
            }

            // 6. Sales orders back to Confirmed / Pending (the cleanup deletes them afterwards, or this seeder can run again)
            if ($soIds) {
                DB::table('sales_order_items')->whereIn('sales_order_id', $soIds)->update(['allocated_qty' => 0, 'dispatched_qty' => 0, 'invoiced_qty' => 0, 'status' => 'Pending']);
                DB::table('sales_orders')->whereIn('id', $soIds)->where('is_inter_company', 0)->whereIn('status', self::SO_TAIL_STATUSES)->update(['status' => 'Confirmed']);
            }
        });
    }
}
