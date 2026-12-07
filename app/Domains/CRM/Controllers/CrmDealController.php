<?php

namespace App\Domains\CRM\Controllers;

use App\Http\Controllers\Controller;
use App\Domains\CRM\Models\CrmAccount;
use App\Domains\CRM\Models\CrmContact;
use App\Domains\CRM\Models\CrmDeal;
use App\Domains\CRM\Models\Customer;
use App\Domains\CRM\Models\Lead;
use App\Domains\CRM\Models\LeadHistory;
use App\Domains\CRM\Models\Quotation;
use App\Domains\CRM\Models\DealStatus;
use App\Domains\CRM\Services\DealHealthService;
use App\Exports\DealExport;
use Maatwebsite\Excel\Facades\Excel;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class CrmDealController extends Controller
{
    public function index(Request $request): mixed
    {
        $this->authorize('viewAny', CrmDeal::class);

        if ($redirect = app(\App\Domains\CRM\Services\GoogleCalendarIntegrationService::class)->handleAuthCallback($request)) {
            return $redirect;
        }

        $tenantId = require_tenant_id();
        $search = $request->input('search');
        $stage = $request->input('stage');
        $dateFrom = $request->input('date_from');
        $dateTo = $request->input('date_to');

        $dealStatuses = DealStatus::getOrderedStatuses($tenantId);

        // Source = the deal's own source or the source of the lead it came from.
        $source = trim((string) $request->input('source', ''));
        $ownerId = $request->input('owner_id');
        $applySourceAndOwner = function ($q) use ($source, $ownerId) {
            if ($source !== '') {
                $q->where(fn ($sq) => $sq->where('lead_source', $source)->orWhereHas('lead', fn ($lq) => $lq->where('source', $source)));
            }
            if (!empty($ownerId)) {
                $q->where('owner_id', $ownerId);
            }
        };

        $baseQuery = CrmDeal::where('tenant_id', $tenantId);
        $applySourceAndOwner($baseQuery);

        if ($search) {
            $baseQuery->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                  ->orWhere('deal_number', 'like', "%{$search}%")
                  ->orWhereHas('account', fn($aq) => $aq->where('name', 'like', "%{$search}%"))
                  ->orWhereHas('contact', fn($cq) => $cq->where('name', 'like', "%{$search}%"));
            });
        }

        if ($dateFrom) {
            $baseQuery->whereDate('created_at', '>=', $dateFrom);
        }
        if ($dateTo) {
            $baseQuery->whereDate('created_at', '<=', $dateTo);
        }

        // Calculate Stage Counts for Top Tabs dynamically from DealStatus master
        $stageCounts = [
            'all' => (clone $baseQuery)->count(),
        ];

        foreach ($dealStatuses as $st) {
            if ($st->name === 'Won') {
                $stageCounts[$st->name] = (clone $baseQuery)->whereIn('stage', ['Won', 'Closed Won'])->count();
            } elseif ($st->name === 'Lost') {
                $stageCounts[$st->name] = (clone $baseQuery)->whereIn('stage', ['Lost', 'Closed Lost'])->count();
            } else {
                $stageCounts[$st->name] = (clone $baseQuery)->where('stage', $st->name)->count();
            }
        }

        $query = CrmDeal::with(['account', 'contact', 'owner', 'quotations', 'lead', 'followups'])
            ->where('tenant_id', $tenantId);
        $applySourceAndOwner($query);

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                  ->orWhere('deal_number', 'like', "%{$search}%")
                  ->orWhereHas('account', fn($aq) => $aq->where('name', 'like', "%{$search}%"))
                  ->orWhereHas('contact', fn($cq) => $cq->where('name', 'like', "%{$search}%"))
                  ->orWhereHas('lead', fn($lq) => $lq->where('company_name', 'like', "%{$search}%")
                      ->orWhere('contact_person', 'like', "%{$search}%")
                      ->orWhere('email', 'like', "%{$search}%")
                      ->orWhere('company_email', 'like', "%{$search}%")
                      ->orWhere('phone', 'like', "%{$search}%")
                      ->orWhere('company_phone', 'like', "%{$search}%"));
            });
        }

        if ($dateFrom) {
            $query->whereDate('created_at', '>=', $dateFrom);
        }
        if ($dateTo) {
            $query->whereDate('created_at', '<=', $dateTo);
        }

        if ($stage) {
            if ($stage === 'Qualification') {
                $query->whereIn('stage', ['Qualification', 'New']);
            } elseif ($stage === 'Needs Analysis') {
                $query->whereIn('stage', ['Needs Analysis', 'Qualified']);
            } elseif ($stage === 'Won') {
                $query->whereIn('stage', ['Won', 'Closed Won']);
            } elseif ($stage === 'Lost') {
                $query->whereIn('stage', ['Lost', 'Closed Lost']);
            } else {
                $query->where('stage', $stage);
            }
        }

        $deals = $query->orderBy('id', 'desc')->paginate(10)->withQueryString();
        $users = \App\Models\User::orderBy('name')->get();

        return view('modules.crm.deals.index', compact('deals', 'users', 'search', 'stage', 'stageCounts', 'dateFrom', 'dateTo', 'dealStatuses'));
    }

    /** Cards rendered per kanban column; the rest are reachable from the list view. */
    private const KANBAN_CARDS_PER_COLUMN = 50;

    public function kanban(Request $request): View
    {
        $this->authorize('viewAny', CrmDeal::class);

        $tenantId = require_tenant_id();

        $dealStatuses = DealStatus::getOrderedStatuses($tenantId);

        $stages = [];
        foreach ($dealStatuses as $st) {
            $color = match(strtolower($st->name)) {
                'qualification' => 'primary',
                'needs analysis' => 'info',
                'proposal' => 'warning',
                'negotiation' => 'dark',
                'won', 'closed won' => 'success',
                'lost', 'closed lost' => 'danger',
                default => str_replace('bg-', '', $st->color ?: 'primary'),
            };
            $prob = $st->probability ?? match(strtolower($st->name)) {
                'qualification' => 10,
                'needs analysis' => 30,
                'proposal' => 60,
                'negotiation' => 80,
                'won', 'closed won' => 100,
                'lost', 'closed lost' => 0,
                default => 50,
            };
            $stages[$st->name] = [
                'label' => $st->name,
                'color' => $color,
                'prob'  => $prob,
            ];
        }

        // Each column loads only its most recent deals; counts and totals come
        // from one grouped query. Loading every deal (with a query per card) took
        // ~24 s and 35k queries at 1,000 deals.
        $perColumn = self::KANBAN_CARDS_PER_COLUMN;

        // Legacy stage names shown under their current column.
        $stageAliases = ['Closed Won' => 'Won', 'Closed Lost' => 'Lost', 'New' => 'Qualification', 'Qualified' => 'Needs Analysis'];
        $rawStagesFor = function (string $stageKey) use ($stageAliases): array {
            $raw = array_keys(array_filter($stageAliases, fn ($target) => $target === $stageKey));
            if (! array_key_exists($stageKey, $stageAliases)) {
                $raw[] = $stageKey;
            }

            return $raw;
        };

        $baseQuery = CrmDeal::query()->where('tenant_id', $tenantId);

        // SQL form of CrmDeal::getActualValueAttribute() (latest live sales order,
        // else latest accepted quotation, else the estimate), so neither the
        // totals nor the cards need two queries per deal.
        $dealValueSql = 'COALESCE('
            . "(SELECT NULLIF(so.total_amount, 0) FROM sales_orders so WHERE so.crm_deal_id = crm_deals.id AND so.status <> 'Cancelled' AND so.deleted_at IS NULL ORDER BY so.id DESC LIMIT 1), "
            . "(SELECT NULLIF(q.total_amount, 0) FROM quotations q WHERE q.crm_deal_id = crm_deals.id AND q.status IN ('Accepted', 'Converted', 'Won') AND q.deleted_at IS NULL ORDER BY q.id DESC LIMIT 1), "
            . 'estimated_value, 0)';

        $stageStats = (clone $baseQuery)
            ->selectRaw("stage, COUNT(*) as deal_count, SUM({$dealValueSql}) as deal_total")
            ->groupBy('stage')
            ->get()
            ->keyBy('stage');

        $kanbanData = [];
        foreach ($stages as $stageKey => $info) {
            $rawStages = $rawStagesFor($stageKey);

            $columnDeals = (clone $baseQuery)
                ->whereIn('stage', $rawStages)
                ->select('crm_deals.*')
                ->selectRaw("{$dealValueSql} as kanban_value")
                ->with(['account', 'contact', 'lead'])
                ->withExists(['quotations as has_accepted_quote' => fn ($q) => $q->where('status', 'Accepted')])
                ->orderBy('updated_at', 'desc')
                ->limit($perColumn)
                ->get();

            $stats = collect($rawStages)->map(fn ($raw) => $stageStats->get($raw))->filter();

            $kanbanData[$stageKey] = [
                'info'  => $info,
                'deals' => $columnDeals,
                'count' => (int) $stats->sum('deal_count'),
                'total' => (float) $stats->sum('deal_total'),
            ];
        }

        return view('modules.crm.deals.kanban', compact('stages', 'kanbanData', 'dealStatuses'));
    }

    /**
     * Load next batch of deal cards for a single Kanban column via AJAX.
     */
    public function kanbanMore(Request $request)
    {
        $this->authorize('viewAny', CrmDeal::class);
        $tenantId = require_tenant_id();

        $stageKey = (string)$request->input('stage', 'Qualification');
        $offset = max(0, (int)$request->input('offset', self::KANBAN_CARDS_PER_COLUMN));

        $stageAliases = ['Closed Won' => 'Won', 'Closed Lost' => 'Lost', 'New' => 'Qualification', 'Qualified' => 'Needs Analysis'];
        $rawStages = array_keys(array_filter($stageAliases, fn ($target) => $target === $stageKey));
        if (!array_key_exists($stageKey, $stageAliases)) {
            $rawStages[] = $stageKey;
        }

        $dealValueSql = 'COALESCE('
            . "(SELECT NULLIF(so.total_amount, 0) FROM sales_orders so WHERE so.crm_deal_id = crm_deals.id AND so.status <> 'Cancelled' AND so.deleted_at IS NULL ORDER BY so.id DESC LIMIT 1), "
            . "(SELECT NULLIF(q.total_amount, 0) FROM quotations q WHERE q.crm_deal_id = crm_deals.id AND q.status IN ('Accepted', 'Converted', 'Won') AND q.deleted_at IS NULL ORDER BY q.id DESC LIMIT 1), "
            . 'estimated_value, 0)';

        $baseQuery = CrmDeal::query()->where('tenant_id', $tenantId)->whereIn('stage', $rawStages);
        $total = (clone $baseQuery)->count();

        $deals = (clone $baseQuery)
            ->select('crm_deals.*')
            ->selectRaw("{$dealValueSql} as kanban_value")
            ->with(['account', 'contact', 'lead'])
            ->withExists(['quotations as has_accepted_quote' => fn ($q) => $q->where('status', 'Accepted')])
            ->orderBy('updated_at', 'desc')
            ->offset($offset)
            ->limit(self::KANBAN_CARDS_PER_COLUMN)
            ->get();

        $html = view('modules.crm.deals.partials.kanban-cards', compact('deals'))->render();
        $nextOffset = $offset + $deals->count();

        return response()->json([
            'html'       => $html,
            'loaded'     => $deals->count(),
            'remaining'  => max(0, $total - $nextOffset),
            'nextOffset' => $nextOffset,
        ]);
    }

    public function create(Request $request): View
    {
        $this->authorize('create', CrmDeal::class);

        $tenantId = require_tenant_id();
        $accounts = CrmAccount::where('tenant_id', $tenantId)->orderBy('name')->get();
        $selectedAccountId = $request->input('account_id') ?? $request->input('crm_account_id');
        $contacts = $selectedAccountId 
            ? CrmContact::where('crm_account_id', $selectedAccountId)->orderBy('name')->get()
            : collect();

        $products = \App\Domains\Inventory\Models\Product::sellable()->with('parent')->orderBy('name')->get();
        $users = \App\Models\User::orderBy('name')->get();
        $dealStatuses = DealStatus::getOrderedStatuses($tenantId);

        return view('modules.crm.deals.create', compact('accounts', 'contacts', 'selectedAccountId', 'products', 'users', 'dealStatuses'));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', CrmDeal::class);

        $tenantId = require_tenant_id();

        $dealStatuses = DealStatus::getOrderedStatuses($tenantId);
        $validStages = array_unique(array_merge(
            $dealStatuses->pluck('name')->toArray(),
            ['Qualification', 'Needs Analysis', 'Proposal', 'Negotiation', 'Won', 'Lost', 'Closed Won', 'Closed Lost', 'New', 'Qualified']
        ));

        $validated = $request->validate([
            'crm_account_id'  => ['required', tenant_exists('crm_accounts')],
            'crm_contact_id'  => ['nullable', tenant_exists('crm_contacts')],
            'title'           => 'required|string|max:255',
            'estimated_value' => 'required|numeric|min:0',
            'stage'           => 'nullable|string|in:' . implode(',', $validStages),
            'closing_date'    => 'nullable|date',
            'lead_source'     => 'nullable|string|max:100',
            'owner_id'        => ['nullable', tenant_exists('users')],
            'notes'           => 'nullable|string',
        ]);

        $stage = $validated['stage'] ?? ($dealStatuses->first()?->name ?: 'Qualification');
        if ($stage === 'Closed Won') $stage = 'Won';
        if ($stage === 'Closed Lost') $stage = 'Lost';
        if ($stage === 'New') $stage = 'Qualification';
        if ($stage === 'Qualified') $stage = 'Needs Analysis';

        if ($stage === 'Won') {
            return back()->withErrors(['stage' => 'Deal cannot be created in Won stage directly. Quotation must be created and Accepted first.'])->withInput();
        }

        $targetStatus = $dealStatuses->firstWhere('name', $stage);
        $prob = $targetStatus ? $targetStatus->probability : ($probMap[$stage] ?? 50);

        $rawItems = $request->input('items', []);
        $rawProductIds = $request->input('product_ids', []);
        $processed = app(\App\Domains\CRM\Services\LeadService::class)->processItems($rawItems, $rawProductIds);

        $deal = CrmDeal::create([
            'tenant_id'       => $tenantId,
            'crm_account_id'  => $validated['crm_account_id'],
            'crm_contact_id'  => $validated['crm_contact_id'] ?? null,
            'title'           => $validated['title'],
            'estimated_value' => convert_to_base((float) $validated['estimated_value']),
            'stage'           => $stage,
            'probability'     => $prob,
            'closing_date'    => $validated['closing_date'] ?? null,
            'lead_source'     => $validated['lead_source'] ?? null,
            'owner_id'        => $validated['owner_id'] ?? (auth()->id() ?: 1),
            'notes'           => $validated['notes'] ?? null,
            'product_ids'     => $processed['product_ids'],
            'product_items'   => $processed['product_items'],
        ]);

        // Process any additional contacts submitted in form
        $additional = $request->input('additional_contacts', []);
        if (is_array($additional) && !empty($validated['crm_account_id'])) {
            foreach ($additional as $add) {
                if (empty($add['name'])) continue;
                CrmContact::create([
                    'tenant_id'      => $tenantId,
                    'crm_account_id' => $validated['crm_account_id'],
                    'name'           => $add['name'],
                    'designation'    => $add['designation'] ?? null,
                    'role'           => 'Additional Contact',
                    'email'          => $add['email'] ?? null,
                    'phone'          => $add['phone'] ?? null,
                    'mobile'         => $add['phone'] ?? null,
                    'is_primary'     => false,
                    'status'         => 'active',
                ]);
            }
        }

        \App\Domains\CRM\Services\CrmNotificationService::notifyDealCreated($deal);

        return redirect()->route('crm.deals.show', $deal)->with('success', 'Deal created successfully.');
    }

    public function show(Request $request, CrmDeal $deal): mixed
    {
        $this->authorize('view', $deal);

        if ($redirect = app(\App\Domains\CRM\Services\GoogleCalendarIntegrationService::class)->handleAuthCallback($request)) {
            return $redirect;
        }

        if ($request->has('google_connected') || $request->has('connected')) {
            session(['google_calendar_connected' => true]);
        }

        $tenantId = require_tenant_id();
        $deal->load(['account.contacts', 'account.owner', 'contact', 'quotations.items.product', 'salesOrders', 'owner', 'samples.product', 'samples.uom', 'samples.requestedBy']);
        $nextQuotationNumber = app(\App\Domains\CRM\Services\QuotationService::class)->previewNextQuotationNumber();
        $products = \App\Domains\Inventory\Models\Product::sellable()->with('parent')->orderBy('name')->get();
        $uoms = \App\Domains\Inventory\Models\Uom::orderBy('name')->get();
        $users = \App\Models\User::orderBy('name')->get();
        $dealStatuses = DealStatus::getOrderedStatuses($tenantId);

        $prevDeal = CrmDeal::where('tenant_id', $tenantId)->where('id', '<', $deal->id)->orderBy('id', 'desc')->first();
        $nextDeal = CrmDeal::where('tenant_id', $tenantId)->where('id', '>', $deal->id)->orderBy('id', 'asc')->first();

        $activeQuotationId = $request->input('quotation_id');
        $activeQuotation = $activeQuotationId 
            ? $deal->quotations->where('id', $activeQuotationId)->first() 
            : $deal->quotations->where('is_current', true)->first();

        if (!$activeQuotation && $deal->quotations->isNotEmpty()) {
            $activeQuotation = $deal->quotations->first();
        }

        // Fetch linked lead for complete activity roll-up & document history (only if this deal was converted from a lead)
        $linkedLead = null;
        if (!empty($deal->lead_id)) {
            $linkedLead = \App\Domains\CRM\Models\Lead::with(['histories.user', 'leadDocuments', 'owner'])->find($deal->lead_id);
        }
        if (!$linkedLead) {
            $linkedLead = \App\Domains\CRM\Models\Lead::where('crm_deal_id', $deal->id)
                ->with(['histories.user', 'leadDocuments', 'owner'])
                ->first();
        }

        $followupsQuery = \App\Domains\CRM\Models\LeadFollowup::where('crm_deal_id', $deal->id);
        if ($linkedLead) {
            $followupsQuery->orWhere('lead_id', $linkedLead->id);
        }
        $followups = $followupsQuery->with(['taggedUser', 'rescheduledFrom', 'rescheduledTo'])->orderBy('followup_date', 'desc')->get();
        $histories = $linkedLead ? $linkedLead->histories : collect();
        $leadDocuments = $linkedLead ? $linkedLead->leadDocuments : collect();

        $prefilledDealItems = [];
        $rawItems = $deal->product_items ?: [];
        if (empty($rawItems) && !empty($deal->product_ids)) {
            foreach ($deal->product_ids as $pid) {
                $rawItems[] = ['product_id' => (int)$pid, 'quantity' => 1.0];
            }
        }
        if (empty($rawItems) && $linkedLead) {
            $rawItems = $linkedLead->product_items ?: [];
            if (empty($rawItems) && !empty($linkedLead->product_ids)) {
                foreach ($linkedLead->product_ids as $pid) {
                    $rawItems[] = ['product_id' => (int)$pid, 'quantity' => 1.0];
                }
            }
        }
        foreach ($rawItems as $it) {
            if (empty($it['product_id'])) continue;
            $productObj = \App\Domains\Inventory\Models\Product::find($it['product_id']);
            if ($productObj) {
                $prefilledDealItems[] = [
                    'product_id' => $productObj->id,
                    'quantity'   => floatval($it['quantity'] ?? 1),
                    'unit_price' => floatval(convert_from_base($productObj->selling_price ?: $productObj->unit_cost ?: 0)),
                    'tax_rate'   => floatval($productObj->gst_rate ?: 18),
                ];
            }
        }

        return view('modules.crm.deals.show', compact('deal', 'nextQuotationNumber', 'products', 'users', 'prevDeal', 'nextDeal', 'activeQuotation', 'linkedLead', 'followups', 'histories', 'leadDocuments', 'prefilledDealItems', 'dealStatuses', 'uoms'));
    }

    public function edit(CrmDeal $deal): View
    {
        $this->authorize('update', $deal);

        $tenantId = require_tenant_id();
        $accounts = CrmAccount::where('tenant_id', $tenantId)->orderBy('name')->get();
        $contacts = $deal->crm_account_id 
            ? CrmContact::where('crm_account_id', $deal->crm_account_id)->orderBy('name')->get()
            : collect();
        $products = \App\Domains\Inventory\Models\Product::sellable()->with('parent')->orderBy('name')->get();
        $users = \App\Models\User::orderBy('name')->get();
        $dealStatuses = DealStatus::getOrderedStatuses($tenantId);

        return view('modules.crm.deals.edit', compact('deal', 'accounts', 'contacts', 'products', 'users', 'dealStatuses'));
    }

    public function update(Request $request, CrmDeal $deal): RedirectResponse
    {
        $this->authorize('update', $deal);

        $tenantId = require_tenant_id();

        $dealStatuses = DealStatus::getOrderedStatuses($tenantId);
        $validStages = array_unique(array_merge(
            $dealStatuses->pluck('name')->toArray(),
            ['Qualification', 'Needs Analysis', 'Proposal', 'Negotiation', 'Won', 'Lost', 'Closed Won', 'Closed Lost', 'New', 'Qualified']
        ));

        $validated = $request->validate([
            'crm_account_id'  => ['required', tenant_exists('crm_accounts')],
            'crm_contact_id'  => ['nullable', tenant_exists('crm_contacts')],
            'title'           => 'required|string|max:255',
            'estimated_value' => 'required|numeric|min:0',
            'stage'           => 'required|string|in:' . implode(',', $validStages),
            'close_reason'    => 'nullable|string|max:255',
            'closing_date'    => 'nullable|date',
            'lead_source'     => 'nullable|string|max:100',
            'owner_id'        => ['nullable', tenant_exists('users')],
            'notes'           => 'nullable|string',
        ]);

        $stage = $validated['stage'];
        if ($stage === 'Closed Won') $stage = 'Won';
        if ($stage === 'Closed Lost') $stage = 'Lost';

        // Lock check: Once Won, a deal cannot be moved to any other stage
        $isCurrentlyWon = in_array(strtolower((string)$deal->stage), ['won', 'closed won']);
        if ($isCurrentlyWon && strtolower((string)$stage) !== 'won') {
            return back()->withErrors(['stage' => 'This deal is already Won and finalized. Its stage cannot be changed.'])->withInput();
        }

        if (!$isCurrentlyWon && $stage === 'Won') {
            $hasAcceptedQuote = $deal->quotations()->where('status', 'Accepted')->exists();
            if (!$hasAcceptedQuote) {
                return back()->withErrors(['stage' => 'Deal cannot be marked as Won directly. A Quotation must be created and Accepted first.'])->withInput();
            }

            $hasCustomer = !empty($deal->account?->customer_id);
            if (!$hasCustomer) {
                return back()->withErrors(['stage' => 'Customer conversion required! Please click "Convert to Customer" button first before marking Deal as Won.'])->withInput();
            }
        }

        $targetStatus = $dealStatuses->firstWhere('name', $stage);
        $prob = $targetStatus ? $targetStatus->probability : ($probMap[$stage] ?? $deal->probability);
        $validated['probability'] = $prob;

        $rawItems = $request->input('items', []);
        $rawProductIds = $request->input('product_ids', []);
        $processed = app(\App\Domains\CRM\Services\LeadService::class)->processItems($rawItems, $rawProductIds);

        $validated['product_ids'] = $processed['product_ids'];
        $validated['product_items'] = $processed['product_items'];
        $validated['estimated_value'] = convert_to_base((float) $validated['estimated_value']);

        $deal->update($validated);

        // Process any additional contacts submitted in form
        $additional = $request->input('additional_contacts', []);
        if (is_array($additional) && !empty($validated['crm_account_id'])) {
            foreach ($additional as $add) {
                if (empty($add['name'])) continue;
                CrmContact::create([
                    'tenant_id'      => $tenantId,
                    'crm_account_id' => $validated['crm_account_id'],
                    'name'           => $add['name'],
                    'role'           => 'Additional Contact',
                    'email'          => $add['email'] ?? null,
                    'phone'          => $add['phone'] ?? null,
                    'mobile'         => $add['phone'] ?? null,
                    'is_primary'     => false,
                    'status'         => 'active',
                ]);
            }
        }

        if (in_array($stage, ['Won', 'Closed Won'])) {
            \App\Domains\Platform\Services\NotificationRuleService::trigger('crm.deal.won', [
                'deal_title' => $deal->title,
                'customer_name' => $deal->account?->name ?? 'Customer',
                'amount' => number_format((float)($deal->estimated_value ?? $deal->amount ?? 0), 2),
                'won_by' => auth()->user()?->name ?? 'User',
            ], route('crm.deals.show', $deal->id), $deal);
        }

        return redirect()->route('crm.deals.show', $deal)->with('success', 'Deal updated successfully.');
    }

    public function updateStage(Request $request, CrmDeal $deal)
    {
        $this->authorize('update', $deal);

        $tenantId = require_tenant_id();

        $dealStatuses = DealStatus::getOrderedStatuses($tenantId);
        $validStages = array_unique(array_merge(
            $dealStatuses->pluck('name')->toArray(),
            ['Qualification', 'Needs Analysis', 'Proposal', 'Negotiation', 'Won', 'Lost', 'Closed Won', 'Closed Lost', 'New', 'Qualified']
        ));

        $validated = $request->validate([
            'stage'        => 'required|string|in:' . implode(',', $validStages),
            'close_reason' => 'nullable|string|max:255',
        ]);

        $stage = $validated['stage'];
        if ($stage === 'Closed Won') $stage = 'Won';
        if ($stage === 'Closed Lost') $stage = 'Lost';
        if ($stage === 'New') $stage = 'Qualification';
        if ($stage === 'Qualified') $stage = 'Needs Analysis';

        // Lock check: Once Won, a deal cannot be moved to any other stage
        $isCurrentlyWon = in_array(strtolower((string)$deal->stage), ['won', 'closed won']);
        if ($isCurrentlyWon) {
            if (strtolower((string)$stage) !== 'won') {
                $errMsg = 'This deal is already Won and finalized. Its stage cannot be changed.';
                if ($request->wantsJson() || $request->ajax() || $request->header('Accept') === 'application/json') {
                    return response()->json([
                        'success' => false,
                        'message' => $errMsg
                    ], 422);
                }
                return redirect()->back()->with('error', $errMsg);
            }

            if ($request->wantsJson() || $request->ajax() || $request->header('Accept') === 'application/json') {
                return response()->json([
                    'success' => true,
                    'message' => 'Deal is already Won.',
                    'stage' => $deal->stage
                ]);
            }
            return redirect()->back()->with('info', 'Deal is already Won.');
        }

        if ($stage === 'Won') {
            $hasAcceptedQuote = $deal->quotations()->where('status', 'Accepted')->exists();
            if (!$hasAcceptedQuote) {
                $errMsg = 'Deal cannot be marked as Won directly. A Quotation must be created and Accepted first.';
                if ($request->wantsJson() || $request->ajax() || $request->header('Accept') === 'application/json') {
                    return response()->json([
                        'success' => false,
                        'message' => $errMsg
                    ], 422);
                }
                return redirect()->back()->with('error', $errMsg);
            }

            $hasCustomer = !empty($deal->account?->customer_id);
            if (!$hasCustomer) {
                $errMsg = 'Customer conversion required! Please click "Convert to Customer" button first before marking Deal as Won.';
                if ($request->wantsJson() || $request->ajax() || $request->header('Accept') === 'application/json') {
                    return response()->json([
                        'success' => false,
                        'message' => $errMsg
                    ], 422);
                }
                return redirect()->back()->with('error', $errMsg);
            }
        }

        $targetStatus = $dealStatuses->firstWhere('name', $stage);
        $prob = $targetStatus ? $targetStatus->probability : ($probMap[$stage] ?? $deal->probability);

        $oldStage = $deal->stage ?: 'Qualification';
        $deal->update([
            'stage'        => $stage,
            'probability'  => $prob,
            'close_reason' => $validated['close_reason'] ?? $deal->close_reason,
        ]);

        \App\Domains\CRM\Services\CrmNotificationService::notifyDealStageUpdated($deal, $oldStage, $stage);

        $msg = "Deal stage updated to {$stage} successfully!";

        if ($request->wantsJson() || $request->ajax() || $request->header('Accept') === 'application/json') {
            return response()->json([
                'success' => true,
                'message' => $msg,
                'deal'    => $deal
            ]);
        }

        return redirect()->back()->with('success', $msg);
    }

    public function destroy(CrmDeal $deal): RedirectResponse
    {
        $this->authorize('delete', $deal);

        $deal->delete();
        return redirect()->route('crm.deals.index')->with('success', 'Deal deleted successfully.');
    }

    public function uploadDocuments(Request $request, CrmDeal $deal): RedirectResponse
    {
        $this->authorize('update', $deal);

        $request->validate(\App\Domains\CRM\Models\LeadDocument::uploadRules());

        $linkedLead = \App\Domains\CRM\Models\Lead::where('crm_deal_id', $deal->id)->first();

        if (!$linkedLead) {
            $tenantId = require_tenant_id();
            $linkedLead = \App\Domains\CRM\Models\Lead::create([
                'tenant_id'      => $tenantId,
                'company_name'   => $deal->account ? $deal->account->name : $deal->title,
                'contact_person' => $deal->contact ? $deal->contact->name : 'N/A',
                'phone'          => $deal->contact?->phone ?: $deal->account?->phone,
                'email'          => $deal->contact?->email ?: $deal->account?->email,
                'requirement'    => $deal->title,
                'crm_account_id' => $deal->crm_account_id,
                'crm_contact_id' => $deal->crm_contact_id,
                'crm_deal_id'    => $deal->id,
                'status'         => 'Qualified',
            ]);
        }

        app(\App\Domains\CRM\Services\LeadService::class)->uploadDocuments($linkedLead, $request->file('documents'));

        return redirect()->back()->with('success', 'Document uploaded successfully!');
    }

    public function updateRequirement(Request $request, CrmDeal $deal)
    {
        $this->authorize('update', $deal);

        $validated = $request->validate([
            'notes'       => 'nullable|string',
            'requirement' => 'nullable|string',
        ]);

        $notes = $validated['notes'] ?? $validated['requirement'] ?? null;
        $deal->notes = $notes;
        $deal->save();

        // Also update linked lead requirement if exists
        $linkedLead = \App\Domains\CRM\Models\Lead::where('crm_deal_id', $deal->id)->first();
        if ($linkedLead) {
            $linkedLead->requirement = $notes;
            $linkedLead->save();
        }

        if ($request->wantsJson() || $request->ajax() || $request->header('Accept') === 'application/json') {
            return response()->json([
                'success'     => true,
                'message'     => 'Requirements updated successfully!',
                'requirement' => $deal->notes,
                'notes'       => $deal->notes,
            ]);
        }

        return redirect()->back()->with('success', 'Deal requirements updated successfully!');
    }

    public function showConvertForm(CrmDeal $deal)
    {
        $this->authorize('update', $deal);

        $tenantId = $deal->tenant_id ?? require_tenant_id();
        $deal->load(['account.contacts', 'contact', 'lead']);

        $account = $deal->account;
        $contact = $deal->contact;
        $lead = $deal->lead;

        $gstin = trim((string)($account?->gstin ?: ($lead?->gstin ?: '')));
        $email = strtolower(trim((string)($account?->email ?: ($contact?->email ?: ($lead?->company_email ?: $lead?->email ?: '')))));
        $phone = trim((string)($account?->phone ?: ($contact?->phone ?: ($lead?->company_phone ?: $lead?->phone ?: ''))));
        $companyName = trim((string)($account?->name ?: ($lead?->company_name ?: ($lead?->contact_person ?: $deal->title))));
        $cleanPhone = preg_replace('/[^0-9]/', '', $phone);

        $matchedCustomers = collect();
        $matchReasons = [];

        // 1. Check by GSTIN
        if (!empty($gstin)) {
            $byGstin = Customer::where('tenant_id', $tenantId)->where('gstin', $gstin)->get();
            if ($byGstin->isNotEmpty()) {
                $matchedCustomers = $matchedCustomers->merge($byGstin);
                $matchReasons[] = "GSTIN ({$gstin})";
            }
        }

        // 2. Check by Email
        if (!empty($email)) {
            $byEmail = Customer::where('tenant_id', $tenantId)->whereRaw('LOWER(email) = ?', [$email])->get();
            if ($byEmail->isNotEmpty()) {
                $matchedCustomers = $matchedCustomers->merge($byEmail);
                $matchReasons[] = "Email ({$email})";
            }
        }

        // 3. Check by Phone
        if (!empty($phone) || (!empty($cleanPhone) && strlen($cleanPhone) >= 5)) {
            $byPhone = Customer::where('tenant_id', $tenantId)
                ->where(function ($q) use ($phone, $cleanPhone) {
                    if (!empty($phone)) $q->where('phone', 'like', "%{$phone}%");
                    if (!empty($cleanPhone) && strlen($cleanPhone) >= 5) {
                        $q->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '+', ''), '(', '') LIKE ?", ["%{$cleanPhone}%"]);
                    }
                })->get();
            if ($byPhone->isNotEmpty()) {
                $matchedCustomers = $matchedCustomers->merge($byPhone);
                $matchReasons[] = "Phone ({$phone})";
            }
        }

        // 4. Check by Name
        if (!empty($companyName) && strlen($companyName) >= 3 && !in_array($companyName, ['Client', 'New Client'], true)) {
            $cleanComp = trim(preg_replace('/(pvt|ltd|private|limited|inc|corp|co)/i', '', $companyName));
            if (!empty($cleanComp)) {
                $byName = Customer::where('tenant_id', $tenantId)
                    ->where('name', 'like', "%{$cleanComp}%")
                    ->get();
                if ($byName->isNotEmpty()) {
                    $matchedCustomers = $matchedCustomers->merge($byName);
                    $matchReasons[] = "Name ({$companyName})";
                }
            }
        }

        $matchedCustomers = $matchedCustomers->unique('id')->values();

        // IF NO DUPLICATE MATCHED: Directly convert Deal to Customer!
        if ($matchedCustomers->isEmpty()) {
            return $this->executeDealCustomerConversion($deal, null, 'create_new');
        }

        // IF DUPLICATES EXIST: Show Zoho CRM prompt
        $quotation = null;
        return view('modules.crm.leads.convert', compact('deal', 'lead', 'quotation', 'matchedCustomers', 'matchReasons'));
    }

    public function processConvert(Request $request, CrmDeal $deal): RedirectResponse|View
    {
        $this->authorize('update', $deal);

        $tenantId = $deal->tenant_id ?? require_tenant_id();

        $request->validate([
            'conversion_mode'      => 'required|string|in:existing,create_new',
            'existing_customer_id' => [
                'required_if:conversion_mode,existing',
                'nullable',
                'integer',
                Rule::exists('customers', 'id')->where('tenant_id', $tenantId),
            ],
        ]);

        $mode = $request->input('conversion_mode');
        $existingCustomerId = $request->input('existing_customer_id');

        return $this->executeDealCustomerConversion($deal, $existingCustomerId, $mode, skipDuplicateCheck: true);
    }

    private function executeDealCustomerConversion(CrmDeal $deal, ?int $existingCustomerId, string $mode, bool $skipDuplicateCheck = false): RedirectResponse|View
    {
        $tenantId = $deal->tenant_id ?? require_tenant_id();
        $deal->load(['account', 'contact', 'lead']);
        $account = $deal->account;

        $leadObj = null;
        if (!empty($deal->lead_id)) {
            $leadObj = Lead::find($deal->lead_id);
        }
        if (!$leadObj) {
            $leadObj = Lead::where('crm_deal_id', $deal->id)->first();
        }

        if ($mode === 'existing' && $existingCustomerId) {
            $customer = Customer::find($existingCustomerId);

            // Find existing account attached to this customer
            $targetAccount = CrmAccount::where('tenant_id', $tenantId)
                ->where('customer_id', $customer->id)
                ->first();

            if (!$targetAccount) {
                // If customer has no account yet, search by email/phone/name or create one
                $targetAccount = CrmAccount::where('tenant_id', $tenantId)
                    ->where(function($q) use ($customer) {
                        if (!empty($customer->email)) $q->orWhere('email', $customer->email);
                        if (!empty($customer->phone)) $q->orWhere('phone', $customer->phone);
                        if (!empty($customer->name)) $q->orWhere('name', $customer->name);
                    })->first();

                if (!$targetAccount) {
                    $targetAccount = CrmAccount::create([
                        'tenant_id'   => $tenantId,
                        'customer_id' => $customer->id,
                        'name'        => $customer->name,
                        'email'       => $customer->email,
                        'phone'       => $customer->phone,
                        'gstin'       => $customer->gstin,
                        'status'      => 'active',
                        'owner_id'    => auth()->id() ?: 1,
                    ]);
                } else {
                    $targetAccount->update([
                        'customer_id' => $customer->id,
                        'status'      => 'active',
                    ]);
                }
            }

            $oldAccount = $account; // The temporary lead account, if any
            $account = $targetAccount;

            $deal->update([
                'crm_account_id' => $account->id,
                'stage'          => 'Won',
                'probability'    => 100,
                'closing_date'   => now(),
            ]);

            if ($leadObj) {
                Lead::$allowWonTransition = true;
                try {
                    $oldLeadStatus = $leadObj->status;
                    $leadObj->update([
                        'status'         => 'Won',
                        'crm_account_id' => $account->id,
                        'is_customer'    => true,
                        'converted_at'   => now(),
                    ]);
                    LeadHistory::logEvent(
                        $leadObj,
                        'status_changed',
                        $oldLeadStatus,
                        'Won',
                        "Deal #{$deal->deal_number} marked as Won and linked to Customer '{$customer->name}'."
                    );
                } finally {
                    Lead::$allowWonTransition = false;
                }
            }

            // Sync all quotations linked to this deal or lead
            Quotation::where('crm_deal_id', $deal->id)
                ->orWhere(function($q) use ($leadObj) {
                    if ($leadObj) $q->where('lead_id', $leadObj->id);
                })
                ->update([
                    'crm_account_id' => $account->id,
                ]);

            // Sync lead contacts → existing account
            $this->syncLeadContactsToAccount($account, $leadObj, $tenantId);

            // Clean up temporary lead account if it is now orphaned
            if ($oldAccount && $oldAccount->id !== $account->id) {
                $hasDeals = CrmDeal::where('crm_account_id', $oldAccount->id)->exists();
                $hasQuotations = Quotation::where('crm_account_id', $oldAccount->id)->exists();
                if (!$hasDeals && !$hasQuotations) {
                    CrmContact::where('crm_account_id', $oldAccount->id)
                        ->update(['crm_account_id' => $account->id]);
                    $oldAccount->delete();
                }
            }

            return redirect()->route('crm.deals.show', $deal->id)
                ->with('success', "Deal #{$deal->deal_number} marked as Won and linked to existing customer '{$customer->name}'!");
        } else {
            // Mode: Create New Customer & Account
            $compName  = $account?->name  ?: ($deal->lead?->company_name  ?: ($deal->lead?->contact_person ?: $deal->title));
            $compEmail = $account?->email  ?: ($deal->contact?->email       ?: ($deal->lead?->company_email  ?: $deal->lead?->email));
            $compPhone = $account?->phone  ?: ($deal->contact?->phone       ?: ($deal->lead?->company_phone  ?: $deal->lead?->phone));
            $gstin     = $account?->gstin  ?: ($deal->lead?->gstin);
            $companyName = $compName;

            // Note: email unique constraint removed from customers table,
            // so we can safely store the email as-is even if another customer has the same one.

            // Create Customer — flag prevents boot hook from auto-creating a duplicate account
            Customer::$skipAccountAutoCreate = true;
            $customer = Customer::create([
                'tenant_id' => $tenantId,
                'name'      => $compName,
                'email'     => $compEmail ?: null,
                'phone'     => $compPhone,
                'gstin'     => $gstin,
                'status'    => 'active',
            ]);
            Customer::$skipAccountAutoCreate = false;

            // Create exactly ONE CrmAccount linked to this new customer
            $newAccount = CrmAccount::create([
                'tenant_id'   => $tenantId,
                'customer_id' => $customer->id,
                'name'        => $compName,
                'email'       => $compEmail ?: null,
                'phone'       => $compPhone,
                'gstin'       => $gstin,
                'status'      => 'active',
                'owner_id'    => auth()->id() ?: 1,
            ]);

            $deal->update([
                'crm_account_id' => $newAccount->id,
                'stage'          => 'Won',
                'probability'    => 100,
                'closing_date'   => now(),
            ]);

            if ($leadObj) {
                Lead::$allowWonTransition = true;
                try {
                    $oldLeadStatus = $leadObj->status;
                    $leadObj->update([
                        'status'         => 'Won',
                        'crm_account_id' => $newAccount->id,
                        'is_customer'    => true,
                        'converted_at'   => now(),
                    ]);
                    LeadHistory::logEvent(
                        $leadObj,
                        'status_changed',
                        $oldLeadStatus,
                        'Won',
                        "Deal #{$deal->deal_number} converted to new Customer & Account. Lead marked as Won."
                    );
                } finally {
                    Lead::$allowWonTransition = false;
                }
            }

            // Sync lead contacts → account
            $this->syncLeadContactsToAccount($newAccount, $leadObj, $tenantId);

            return redirect()->route('crm.deals.show', $deal->id)
                ->with('success', "Deal #{$deal->deal_number} marked as Won and converted to new Customer & Account!");
        }
    }

    /**
     * Create primary contact + additional contacts from Lead data into a CrmAccount.
     * Skips creation if a contact already exists to avoid duplicates.
     */
    private function syncLeadContactsToAccount(CrmAccount $account, ?Lead $lead, int $tenantId): void
    {
        if (!$lead) return;

        // --- Primary Contact (lead's contact_person field) ---
        $primaryName  = $lead->contact_person;
        $primaryEmail = $lead->email;       // personal email
        $primaryPhone = $lead->phone;       // personal phone
        $primaryDesg  = $lead->designation;

        if ($primaryName) {
            $alreadyExists = $account->contacts()->where('is_primary', true)->exists();

            if (!$alreadyExists) {
                CrmContact::create([
                    'tenant_id'      => $tenantId,
                    'company_id'     => $account->company_id,
                    'branch_id'      => $account->branch_id,
                    'crm_account_id' => $account->id,
                    'name'           => $primaryName,
                    'designation'    => $primaryDesg,
                    'email'          => $primaryEmail,
                    'phone'          => $primaryPhone,
                    'is_primary'     => true,
                    'status'         => 'active',
                ]);
            }
        }

        // --- Additional Contacts (from lead's additional_contacts JSON array) ---
        $additionalContacts = $lead->additional_contacts;
        if (!empty($additionalContacts) && is_array($additionalContacts)) {
            foreach ($additionalContacts as $extra) {
                $extraName  = $extra['name']  ?? $extra['contact_person'] ?? null;
                $extraEmail = $extra['email'] ?? null;
                $extraPhone = $extra['phone'] ?? null;
                $extraDesg  = $extra['designation'] ?? null;

                if (!$extraName) continue;

                // Skip if same email contact already exists in this account
                if ($extraEmail) {
                    $dup = $account->contacts()
                        ->whereRaw('LOWER(email) = ?', [strtolower(trim($extraEmail))])
                        ->exists();
                    if ($dup) continue;
                }

                CrmContact::create([
                    'tenant_id'      => $tenantId,
                    'company_id'     => $account->company_id,
                    'branch_id'      => $account->branch_id,
                    'crm_account_id' => $account->id,
                    'name'           => $extraName,
                    'designation'    => $extraDesg,
                    'email'          => $extraEmail,
                    'phone'          => $extraPhone,
                    'is_primary'     => false,
                    'status'         => 'active',
                ]);
            }
        }
    }

    /**
     * AJAX action to check Google OAuth Connection Status
     */
    public function checkGoogleAuth(DealHealthService $service): JsonResponse
    {
        // Always the signed-in user: the integration knows users only by this ID.
        $status = $service->checkAuthStatus((int) auth()->id());
        return response()->json($status);
    }

    /**
     * AJAX action to sync and persist Google OAuth connection from browser session
     */
    public function syncGoogleAuth(Request $request): JsonResponse
    {
        $isConnected = filter_var($request->input('is_connected', false), FILTER_VALIDATE_BOOLEAN);
        $email = $request->input('email');
        if ($isConnected) {
            session([
                'google_calendar_connected' => true,
                'google_connected_email' => $email ?: 'Connected',
            ]);
        }
        return response()->json([
            'success' => true,
            'is_connected' => $isConnected,
            'email' => $email
        ]);
    }

    /**
     * AJAX action to save health evaluation payload fetched by browser session
     */
    public function saveHealthEvaluation(Request $request, CrmDeal $deal): JsonResponse
    {
        $this->authorize('update', $deal);

        $payload = $request->input('evaluation', []);
        $rawScore = $payload['score'] ?? $request->input('health_score');
        $rawStatus = strtoupper((string)($payload['status'] ?? $request->input('risk_level', 'LOW')));

        $riskLevel = match($rawStatus) {
            'RISK', 'HIGH' => 'High',
            'NEUTRAL', 'MEDIUM' => 'Medium',
            'HEALTHY', 'LOW', 'POSITIVE' => 'Low',
            default => 'Low',
        };

        if (is_numeric($rawScore)) {
            $healthScore = ($rawScore <= 5) ? ($rawScore * 20) . '%' : $rawScore . '%';
        } else {
            $healthScore = $rawScore ? (string)$rawScore : ($riskLevel === 'High' ? '20%' : '80%');
        }

        $sentimentScore = match($rawStatus) {
            'RISK' => 'Negative / Risk Alert',
            'NEUTRAL' => 'Neutral',
            default => 'Positive',
        };

        $reasoning = $payload['reasoning'] ?? $request->input('reasoning', '');
        $nextStep = $payload['next_step'] ?? $request->input('next_step', '');
        $nextBestAction = trim($reasoning . ($nextStep ? " [Suggested Action: {$nextStep}]" : '')) ?: ($request->input('next_best_action') ?: 'No immediate risk detected.');

        $deal->update([
            'risk_level'       => ucfirst(strtolower((string) $riskLevel)),
            'health_score'     => (string) $healthScore,
            'sentiment_score'  => (string) $sentimentScore,
            'next_best_action' => $nextBestAction,
            'health_synced_at' => \Carbon\Carbon::now(),
        ]);

        return response()->json([
            'success'          => true,
            'auth_connected'   => true,
            'risk_level'       => $deal->risk_level,
            'health_score'     => $deal->health_score ?: 'N/A',
            'sentiment_score'  => $deal->sentiment_score,
            'next_best_action' => $deal->next_best_action,
            'health_synced_at' => $deal->health_synced_at->diffForHumans(),
            'message'          => 'Deal Health synced successfully via AI Engine.',
        ]);
    }

    /**
     * AJAX action to sync AI Deal Health
     */
    public function syncHealth(CrmDeal $deal, DealHealthService $service): JsonResponse
    {
        $this->authorize('update', $deal);

        $result = $service->syncDealHealth($deal);
        return response()->json($result);
    }

    /**
     * AJAX action to generate AI email draft reply with Multi-Tone support
     */
    public function generateDraftReply(Request $request, CrmDeal $deal, DealHealthService $service): JsonResponse
    {
        $this->authorize('view', $deal);

        $tone = $request->input('tone', 'professional');
        $result = $service->generateDraftReply($deal, $tone);
        return response()->json($result);
    }



    /**
     * Update deal owner and sync linked lead owner.
     */
    public function updateOwner(Request $request, CrmDeal $deal)
    {
        $this->authorize('update', $deal);

        $validated = $request->validate([
            'deal_owner_id' => ['nullable', tenant_exists('users')],
            'note' => 'nullable|string|max:500',
        ]);

        $ownerId = $validated['deal_owner_id'] ?? null;
        $deal->update(['owner_id' => $ownerId]);

        // Also sync linked Lead owner if lead exists
        $linkedLead = \App\Domains\CRM\Models\Lead::where('crm_deal_id', $deal->id)
            ->orWhere(function($q) use ($deal) {
                if ($deal->lead_id) {
                    $q->where('id', $deal->lead_id);
                }
            })
            ->first();

        if ($linkedLead) {
            $linkedLead->update(['lead_owner_id' => $ownerId]);
            if (!empty($validated['note'])) {
                \App\Domains\CRM\Models\LeadHistory::logEvent(
                    $linkedLead,
                    'note',
                    null,
                    $validated['note'],
                    "Deal Assignment Note: {$validated['note']}"
                );
            }
        }

        if ($ownerId) {
            \App\Domains\CRM\Services\CrmNotificationService::notifyDealAssigned($deal, $ownerId, auth()->id());
        }

        $targetUser = $ownerId ? \App\Models\User::find($ownerId) : null;
        $ownerName = $targetUser ? $targetUser->name : 'Unassigned';
        $message = "Deal owner successfully updated to {$ownerName}!";

        if ($request->wantsJson() || $request->ajax() || $request->header('Accept') === 'application/json') {
            return response()->json([
                'success' => true,
                'message' => $message,
                'deal_id' => $deal->id,
                'owner_id' => $ownerId,
                'owner_name' => $ownerName,
                'owner_email' => $targetUser?->email ?? '',
                'owner_initial' => strtoupper(substr($ownerName, 0, 1)),
            ]);
        }

        return redirect()->back()->with('success', $message);
    }

    /**
     * Bulk assign deals to a sales representative.
     */
    public function bulkAssign(Request $request)
    {
        $this->authorize('viewAny', CrmDeal::class);
        $validated = $request->validate([
            'deal_ids' => 'required|array|min:1',
            'deal_ids.*' => ['required', 'integer', tenant_exists('crm_deals')],
            'deal_owner_id' => ['nullable', tenant_exists('users')],
            'note' => 'nullable|string|max:500',
        ]);

        $tenantId = tenant_id() ?? app(\App\Core\Tenant\TenantContext::class)->id() ?? 1;
        $ownerId = $validated['deal_owner_id'] ?? null;
        $targetUser = $ownerId ? \App\Models\User::find($ownerId) : null;
        $ownerName = $targetUser ? $targetUser->name : 'Unassigned';

        $deals = CrmDeal::where('tenant_id', $tenantId)
            ->whereIn('id', $validated['deal_ids'])
            ->get();

        $updatedCount = 0;
        foreach ($deals as $deal) {
            $deal->update(['owner_id' => $ownerId]);

            // Sync linked lead
            $linkedLead = \App\Domains\CRM\Models\Lead::where('crm_deal_id', $deal->id)
                ->orWhere(function($q) use ($deal) {
                    if ($deal->lead_id) {
                        $q->where('id', $deal->lead_id);
                    }
                })
                ->first();

            if ($linkedLead) {
                $linkedLead->update(['lead_owner_id' => $ownerId]);
                if (!empty($validated['note'])) {
                    \App\Domains\CRM\Models\LeadHistory::logEvent(
                        $linkedLead,
                        'note',
                        null,
                        $validated['note'],
                        "Bulk Deal Assignment Note: {$validated['note']}"
                    );
                }
            }

            if ($ownerId) {
                \App\Domains\CRM\Services\CrmNotificationService::notifyDealAssigned($deal, $ownerId, auth()->id());
            }

            $updatedCount++;
        }

        $message = "Successfully assigned {$updatedCount} deal(s) to {$ownerName}!";

        if ($request->wantsJson() || $request->ajax() || $request->header('Accept') === 'application/json') {
            return response()->json([
                'success' => true,
                'message' => $message,
                'updated_count' => $updatedCount,
                'owner_id' => $ownerId,
                'owner_name' => $ownerName,
                'owner_email' => $targetUser?->email ?? '',
                'owner_initial' => strtoupper(substr($ownerName, 0, 1)),
            ]);
        }

        return redirect()->back()->with('success', $message);
    }
}
