<?php

namespace App\Domains\CRM\Controllers;

use App\Core\Tenant\TenantContext;
use App\Domains\CRM\Models\Customer;
use App\Domains\CRM\Services\CustomerService;
use App\Exports\CustomerExport;
use App\Services\InterCompany\InterCompanyService;
use Maatwebsite\Excel\Facades\Excel;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use App\Services\TaxIdentityService;

class CustomerController extends Controller
{
    public function __construct(
        private readonly CustomerService $customers,
    ) {
    }

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Customer::class);

        $tenantId = tenant_id() ?? app(TenantContext::class)->id() ?? 1;

        $countsQuery = Customer::where('tenant_id', $tenantId);

        $totalCount = (clone $countsQuery)->count();
        $activeCount = (clone $countsQuery)->whereIn('status', ['active', 'Active'])->count();
        $inactiveCount = (clone $countsQuery)->whereIn('status', ['inactive', 'Inactive'])->count();

        $query = Customer::query()->where('tenant_id', $tenantId)->with('crmAccount');

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('gstin', 'like', "%{$search}%");
            });
        }

        $status = strtolower($request->input('status', 'all'));
        if ($status !== 'all') {
            $query->whereIn('status', [$status, ucfirst($status)]);
        }

        // Only known columns and directions: anything else used to raise a SQL error (HTTP 500).
        $sort = in_array($request->input('sort_by'), ['name', 'email', 'status', 'created_at', 'updated_at', 'id'], true)
            ? $request->input('sort_by') : 'created_at';
        $direction = strtolower((string) $request->input('sort_order')) === 'asc' ? 'asc' : 'desc';
        $query->orderBy($sort, $direction);

        $customers = $query->paginate(10)->withQueryString();
        $selfCompanyStatuses = app(InterCompanyService::class)->resolveStatusesForCollection($customers->items(), (int) $tenantId);

        return view('modules.crm.customers.index', compact('customers', 'totalCount', 'activeCount', 'inactiveCount', 'selfCompanyStatuses'));
    }

    public function create(): View
    {
        $this->authorize('create', Customer::class);

        $tenantId = tenant_id() ?? app(TenantContext::class)->id() ?? 1;
        $tenantCompanies = app(InterCompanyService::class)->tenantCompanies((int) $tenantId);

        return view('modules.crm.customers.create', compact('tenantCompanies'));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', Customer::class);

        $tenantId = tenant_id() ?? app(TenantContext::class)->id() ?? 1;

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'company_name' => ['nullable', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'regex:/^[0-9]+$/', 'max:20'],
            'gstin' => TaxIdentityService::gstinRules(false),
            'billing_address' => ['nullable', 'string'],
            'shipping_address' => ['nullable', 'string'],
            'opening_balance' => ['nullable', 'numeric', 'min:0'],
            'opening_balance_type' => ['nullable', 'in:debit,credit'],
            'status' => ['required', 'string', 'in:active,inactive'],
            'is_self_company' => ['nullable', 'boolean'],
            'self_company_id' => ['nullable', 'integer'],
        ], [
            'phone.regex' => 'Phone number must contain digits/numbers only (no special characters or letters).',
            'phone.max' => 'Phone number cannot exceed 20 digits.',
        ]);

        $interCompany = app(InterCompanyService::class);
        $selfCompanyPrep = $interCompany->preparePartySelfCompanyData((int) $tenantId, $validated);

        $validated['opening_balance'] = isset($validated['opening_balance'])
            ? convert_to_base((float) $validated['opening_balance'])
            : 0.00;
        $validated['tenant_id'] = $tenantId;
        $validated = array_merge($validated, $selfCompanyPrep['attributes']);

        $customer = $this->customers->create($validated);

        $openingWarning = app(\App\Domains\CRM\Services\CustomerOpeningBalanceService::class)->trySync($customer);
        $warning = $interCompany->combineWarnings($openingWarning, $selfCompanyPrep['warning']);

        return redirect()
            ->route('crm.customers.index')
            ->with('success', 'Customer created successfully.')
            ->with('warning', $warning);
    }

    public function quickCreate(Request $request): JsonResponse
    {
        $this->authorize('create', Customer::class);
        $tenantId = tenant_id() ?? app(TenantContext::class)->id() ?? 1;

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'company_name' => ['nullable', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'regex:/^[0-9]+$/', 'max:20'],
            'gstin' => TaxIdentityService::gstinRules(false),
            'billing_address' => ['nullable', 'string'],
            'shipping_address' => ['nullable', 'string'],
            'is_self_company' => ['nullable', 'boolean'],
            'self_company_id' => ['nullable', 'integer'],
        ], [
            'phone.regex' => 'Phone number must contain digits/numbers only (no special characters or letters).',
            'phone.max' => 'Phone number cannot exceed 20 digits.',
        ]);

        $interCompany = app(InterCompanyService::class);
        $selfCompanyPrep = $interCompany->preparePartySelfCompanyData((int) $tenantId, $validated);

        $validated['tenant_id'] = $tenantId;
        $validated['status'] = 'active';
        $validated = array_merge($validated, $selfCompanyPrep['attributes']);
        $customer = $this->customers->create($validated);

        $selfStatus = $interCompany->resolvePartyStatus($customer);

        return response()->json([
            'id' => $customer->id,
            'name' => $customer->name . ($customer->email ? " ({$customer->email})" : ''),
            'email' => $customer->email,
            'phone' => $customer->phone,
            'billing_address' => $customer->billing_address,
            'shipping_address' => $customer->shipping_address,
            'is_self_company' => (bool) $customer->is_self_company,
            'self_company_id' => $customer->self_company_id,
            'self_company_found' => $selfStatus['found'],
            'self_company_name' => $selfStatus['target_name'],
            'self_company_warning' => $selfStatus['warning'],
        ]);
    }

    public function show(Customer $customer): View
    {
        $this->authorize('view', $customer);

        $customer->load(['crmAccount.contacts', 'crmAccount.owner']);

        $invoices = $customer->invoices()->with(['salesOrder.quotation.deal', 'customer'])->latest()->get();
        $payments = $customer->payments()->with(['allocations.invoice', 'allocations.salesOrder'])->latest()->get();
        $salesOrders = $customer->salesOrders()->with(['quotation.deal', 'items'])->latest()->get();
        $salesReturns = \App\Domains\Sales\Models\SalesReturn::where('customer_id', $customer->id)
            ->with(['salesOrder.quotation.deal'])
            ->latest()
            ->get();

        $totalBilled = $invoices->where('status', '!=', 'cancelled')->sum('total_amount');
        $totalPaid = $invoices->where('status', '!=', 'cancelled')->sum('amount_paid');
        if ($totalPaid == 0 && $payments->isNotEmpty()) {
            $totalPaid = $payments->where('status', 'completed')->sum('amount');
        }
        $totalReturns = $salesReturns->where('status', '!=', 'cancelled')->sum(function ($r) {
            return floatval($r->total_amount ?: $r->total_refund_amount);
        });

        $openingBalance = $customer->signedOpeningBalance();
        $netOutstanding = $openingBalance + $totalBilled - $totalPaid - $totalReturns;
        $outstandingBalance = max(0, $netOutstanding);
        $customerCreditBalance = $netOutstanding < 0 ? abs($netOutstanding) : 0;

        $overdueAmount = $invoices->where('status', 'unpaid')
            ->filter(function ($inv) {
                return $inv->due_date && \Carbon\Carbon::parse($inv->due_date)->isPast();
            })->sum('balance_due');

        // With Accounting, the figures come from the books, so this page agrees
        // with Party Ledger, ageing and Bill Settlement (opening dues, receipt
        // vouchers and settlements included, not only Sales documents).
        $partyAccount = app(\App\Domains\Accounting\Services\PartyAccountService::class);
        if ($partyAccount->available()) {
            $summary = $partyAccount->summary('customer', (int) $customer->id);
            $totalBilled = $summary['billed'];
            $outstandingBalance = $summary['outstanding'];
            $customerCreditBalance = $summary['advance'];
            $overdueAmount = $summary['overdue'];
        }

        $creditLimit = floatval($customer->crmAccount?->credit_limit ?? 0);
        $availableCredit = max(0, $creditLimit - $outstandingBalance);
        $selfCompanyStatus = app(InterCompanyService::class)->resolvePartyStatus($customer);

        return view('modules.crm.customers.show', compact(
            'customer',
            'invoices',
            'payments',
            'salesOrders',
            'salesReturns',
            'totalBilled',
            'totalPaid',
            'totalReturns',
            'outstandingBalance',
            'customerCreditBalance',
            'overdueAmount',
            'creditLimit',
            'availableCredit',
            'selfCompanyStatus'
        ));
    }

    public function edit(Customer $customer): View
    {
        $this->authorize('update', $customer);
        $customer->load('crmAccount');
        $tenantId = $customer->tenant_id ?? tenant_id() ?? app(TenantContext::class)->id() ?? 1;
        $interCompany = app(InterCompanyService::class);
        $tenantCompanies = $interCompany->tenantCompanies((int) $tenantId);
        $selfCompanyStatus = $interCompany->resolvePartyStatus($customer, $tenantCompanies);
        return view('modules.crm.customers.edit', compact('customer', 'tenantCompanies', 'selfCompanyStatus'));
    }

    public function update(Request $request, Customer $customer): RedirectResponse
    {
        $this->authorize('update', $customer);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'company_name' => ['nullable', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'regex:/^[0-9]+$/', 'max:20'],
            'gstin' => TaxIdentityService::gstinRules(false),
            'billing_address' => ['nullable', 'string'],
            'shipping_address' => ['nullable', 'string'],
            'opening_balance' => ['nullable', 'numeric', 'min:0'],
            'opening_balance_type' => ['nullable', 'in:debit,credit'],
            'status' => ['required', 'string', 'in:active,inactive'],
            'is_self_company' => ['nullable', 'boolean'],
            'self_company_id' => ['nullable', 'integer'],
        ], [
            'phone.regex' => 'Phone number must contain digits/numbers only (no special characters or letters).',
            'phone.max' => 'Phone number cannot exceed 20 digits.',
        ]);

        if (array_key_exists('opening_balance', $validated)) {
            $validated['opening_balance'] = $validated['opening_balance'] !== null
                ? convert_to_base((float) $validated['opening_balance'])
                : 0.00;
        }

        $tenantId = (int) ($customer->tenant_id ?? tenant_id() ?? app(TenantContext::class)->id() ?? 1);
        $interCompany = app(InterCompanyService::class);
        $selfCompanyPrep = $interCompany->preparePartySelfCompanyData($tenantId, $validated);
        $validated = array_merge($validated, $selfCompanyPrep['attributes']);

        $customer->update($validated);

        if ($customer->crmAccount) {
            $customer->crmAccount->update([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'phone' => $validated['phone'] ?? null,
                'gstin' => $validated['gstin'] ?? null,
                'status' => $validated['status'],
                'is_self_company' => $customer->is_self_company,
                'self_company_id' => $customer->self_company_id,
            ]);
        }

        $openingWarning = app(\App\Domains\CRM\Services\CustomerOpeningBalanceService::class)->trySync($customer);
        $warning = $interCompany->combineWarnings($openingWarning, $selfCompanyPrep['warning']);

        return redirect()
            ->route('crm.customers.show', $customer)
            ->with('success', 'Customer updated successfully.')
            ->with('warning', $warning);
    }

    public function updateStatus(Request $request, Customer $customer): RedirectResponse
    {
        $this->authorize('update', $customer);

        $validated = $request->validate([
            'status' => ['required', 'string', 'in:active,inactive,Active,Inactive'],
        ]);

        $customer->update([
            'status' => strtolower($validated['status']),
        ]);

        $statusLabel = strtolower($validated['status']) === 'active' ? 'Active' : 'Inactive';

        return redirect()
            ->back()
            ->with('success', "Customer '{$customer->name}' marked as {$statusLabel} successfully.");
    }

    public function toggleStatus(Request $request, Customer $customer): RedirectResponse
    {
        $this->authorize('update', $customer);

        $newStatus = strtolower($request->input('status', 'inactive'));
        if (!in_array($newStatus, ['active', 'inactive'])) {
            $newStatus = 'inactive';
        }

        $customer->update([
            'status' => $newStatus,
        ]);

        $statusLabel = $newStatus === 'active' ? 'Active' : 'Inactive';

        return redirect()
            ->back()
            ->with('success', "Customer '{$customer->name}' marked as {$statusLabel} successfully.");
    }

    /**
     * Export Customers to Excel with customizable columns and applied filters
     */
    public function export(Request $request)
    {
        $this->authorize('viewAny', Customer::class);
        $tenantId = tenant_id() ?? app(TenantContext::class)->id() ?? auth()->user()->tenant_id ?? 1;

        return Excel::download(
            new CustomerExport($tenantId, $request->all()),
            'customers_export_' . date('Y-m-d_His') . '.xlsx'
        );
    }
}
