<?php

namespace App\Domains\Purchase\Controllers;

use App\Core\Tenant\TenantContext;
use App\Domains\Inventory\Models\Vendor;
use App\Domains\Purchase\Models\VendorBill;
use App\Domains\Purchase\Models\VendorPayment;
use App\Domains\Purchase\Models\PurchaseOrder;
use App\Http\Controllers\Controller;
use App\Services\Access\AccessService;
use App\Exports\VendorExport;
use Maatwebsite\Excel\Facades\Excel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use App\Services\InterCompany\InterCompanyService;
use App\Services\TaxIdentityService;

class VendorController extends Controller
{
    /**
     * Export Vendors to Excel with custom columns and active query filters
     */
    public function export(Request $request)
    {
        $this->authorizePurchase('purchase.vendors.view');
        $tenantId = tenant_id() ?? app(TenantContext::class)->id() ?? auth()->user()?->tenant_id ?? 1;

        return Excel::download(
            new VendorExport($tenantId, $request->all()),
            'vendors_export_' . date('Y-m-d_His') . '.xlsx'
        );
    }

    public function index(Request $request): View
    {
        $this->authorizePurchase('purchase.vendors.view');

        $tenantId = tenant_id() ?? app(TenantContext::class)->id() ?? 1;

        $totalCount = Vendor::where('tenant_id', $tenantId)->count();
        $activeCount = Vendor::where('tenant_id', $tenantId)->whereIn('status', ['active', 'Active'])->count();
        $inactiveCount = Vendor::where('tenant_id', $tenantId)->whereIn('status', ['inactive', 'Inactive'])->count();

        // Calculate total outstanding payable across all vendors (normalized in base USD in DB, convert to active currency at fetch time)
        $rawOutstandingPayableUSD = (float) VendorBill::where('tenant_id', $tenantId)
            ->whereIn('status', ['posted', 'unpaid', 'partially_paid', 'approved'])
            ->sum('due_amount');

        // With Accounting, the books' figure: opening dues, credit purchases and
        // vouchers count too, so it adds up to the suppliers' own pages.
        $partyAccount = app(\App\Domains\Accounting\Services\PartyAccountService::class);
        if ($partyAccount->available()) {
            $rawOutstandingPayableUSD = $partyAccount->totalOutstanding('vendor');
        }

        $totalOutstandingPayable = function_exists('convert_from_base')
            ? convert_from_base($rawOutstandingPayableUSD)
            : $rawOutstandingPayableUSD;

        $query = Vendor::query()->where('tenant_id', $tenantId);

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('company_name', 'like', "%{$search}%")
                  ->orWhere('code', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('phone', 'like', "%{$search}%")
                  ->orWhere('gstin', 'like', "%{$search}%");
            });
        }

        $status = strtolower($request->input('status', 'all'));
        if ($status !== 'all') {
            $query->whereIn('status', [$status, ucfirst($status)]);
        }

        $allowedSorts = ['created_at', 'name', 'company_name', 'email', 'phone', 'status', 'opening_balance'];
        $sort = $request->input('sort_by', 'created_at');
        if (!is_string($sort) || !in_array($sort, $allowedSorts, true)) {
            $sort = 'created_at';
        }
        $direction = strtolower((string) $request->input('sort_order', 'desc')) === 'asc' ? 'asc' : 'desc';
        $query->orderBy($sort, $direction);

        $vendors = $query->paginate(15)->withQueryString();
        $selfCompanyStatuses = app(InterCompanyService::class)->resolveStatusesForCollection($vendors->items(), (int) $tenantId);

        return view('modules.purchase.vendors.index', compact(
            'vendors',
            'totalCount',
            'activeCount',
            'inactiveCount',
            'totalOutstandingPayable',
            'selfCompanyStatuses'
        ));
    }

    public function create(): View
    {
        $this->authorizePurchase('purchase.vendors.create');

        $tenantId = tenant_id() ?? app(TenantContext::class)->id() ?? 1;
        $autoCode = $this->nextAutoCode((int) $tenantId);
        $paymentTerms = \App\Domains\Platform\Models\PaymentTerm::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->orderBy('due_days', 'asc')
            ->get();
        $tenantCompanies = app(InterCompanyService::class)->tenantCompanies((int) $tenantId);

        return view('modules.purchase.vendors.create', compact('autoCode', 'paymentTerms', 'tenantCompanies'));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizePurchase('purchase.vendors.create');

        $tenantId = tenant_id() ?? app(TenantContext::class)->id();
        $companyId = company_id() ?? auth()->user()?->company_id;
        $branchId = branch_id() ?? auth()->user()?->branch_id;

        $uniqueScope = $this->scopeUniqueVendor((int) $tenantId, $companyId, $branchId);

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('vendors', 'name')->where($uniqueScope),
            ],
            'company_name' => ['nullable', 'string', 'max:255'],
            'code' => ['nullable', 'string', 'max:50'],
            'email' => [
                'nullable',
                'email',
                'max:255',
                Rule::unique('vendors', 'email')->where($uniqueScope),
            ],
            'phone' => ['nullable', 'string', 'regex:/^[0-9]+$/', 'max:20'],
            'address' => ['nullable', 'string'],
            'billing_address' => ['nullable', 'string'],
            'shipping_address' => ['nullable', 'string'],
            'gstin' => TaxIdentityService::gstinRules(false),
            'pan' => TaxIdentityService::panRules(false),
            'bank_name' => ['nullable', 'string', 'max:150'],
            'account_number' => ['nullable', 'string', 'regex:/^[0-9]+$/', 'max:50'],
            'ifsc_code' => ['nullable', 'string', 'max:30'],
            'payment_terms' => ['nullable', 'string', 'max:100'],
            'opening_balance' => ['nullable', 'numeric', 'min:0'],
            'opening_balance_type' => ['nullable', 'in:debit,credit'],
            'status' => ['required', 'string', 'in:active,inactive,Active,Inactive'],
            'is_self_company' => ['nullable', 'boolean'],
            'self_company_id' => ['nullable', 'integer'],
            ...\App\Domains\Purchase\Services\VendorBillTdsService::vendorRules(),
        ], [
            'email.email'          => 'The email field must be a valid email address.',
            'phone.regex'          => 'Phone number must contain digits/numbers only (no special characters or letters).',
            'phone.max'            => 'Phone number cannot exceed 20 digits.',
            'account_number.regex' => 'Bank account number must contain digits/numbers only.',
            'tds_section_id.required_if' => 'Pick the TDS section to deduct under.',
        ]);

        if (empty($validated['code'])) {
            $validated['code'] = $this->nextAutoCode((int) $tenantId);
        }

        $interCompany = app(InterCompanyService::class);
        $selfCompanyPrep = $interCompany->preparePartySelfCompanyData((int) $tenantId, $validated);

        $validated['tenant_id'] = $tenantId;
        $validated['company_id'] = $companyId;
        $validated['branch_id'] = $branchId;
        $validated['status'] = strtolower($validated['status']);
        $validated['opening_balance'] = isset($validated['opening_balance'])
            ? convert_to_base((float) $validated['opening_balance'])
            : 0.00;
        $validated = array_merge($validated, $selfCompanyPrep['attributes']);

        $vendor = Vendor::create($validated);

        $openingWarning = app(\App\Domains\Purchase\Services\VendorOpeningBalanceService::class)->trySync($vendor);
        $warning = $interCompany->combineWarnings($openingWarning, $selfCompanyPrep['warning']);

        return redirect()
            ->route('purchase.vendors.show', $vendor->id)
            ->with('success', "Vendor '{$vendor->name}' created successfully.")
            ->with('warning', $warning);
    }

    public function quickCreate(Request $request): JsonResponse
    {
        $this->authorizePurchase('purchase.vendors.create');

        $tenantId = tenant_id() ?? app(TenantContext::class)->id() ?? 1;
        $companyId = company_id() ?? auth()->user()?->company_id;
        $branchId = branch_id() ?? auth()->user()?->branch_id;

        $uniqueScope = $this->scopeUniqueVendor((int) $tenantId, $companyId, $branchId);

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('vendors', 'name')->where($uniqueScope),
            ],
            'email' => [
                'nullable',
                'email',
                'max:255',
                Rule::unique('vendors', 'email')->where($uniqueScope),
            ],
            'phone' => ['nullable', 'string', 'regex:/^[0-9]+$/', 'max:20'],
            'gstin' => TaxIdentityService::gstinRules(false),
            'address' => ['nullable', 'string'],
            'company_name' => ['nullable', 'string', 'max:255'],
            'is_self_company' => ['nullable', 'boolean'],
            'self_company_id' => ['nullable', 'integer'],
        ], [
            'email.email' => 'The email field must be a valid email address.',
            'phone.regex' => 'Phone number must contain digits/numbers only (no special characters or letters).',
            'phone.max'   => 'Phone number cannot exceed 20 digits.',
        ]);

        $interCompany = app(InterCompanyService::class);
        $selfCompanyPrep = $interCompany->preparePartySelfCompanyData((int) $tenantId, $validated);

        $validated['code'] = $this->nextAutoCode((int) $tenantId);
        $validated['tenant_id'] = $tenantId;
        $validated['company_id'] = $companyId;
        $validated['branch_id'] = $branchId;
        $validated['status'] = 'active';
        $validated = array_merge($validated, $selfCompanyPrep['attributes']);

        $vendor = Vendor::create($validated);
        $selfStatus = $interCompany->resolvePartyStatus($vendor);

        return response()->json([
            'id' => $vendor->id,
            'name' => $vendor->name . ($vendor->code ? " ({$vendor->code})" : ''),
            'code' => $vendor->code,
            'email' => $vendor->email,
            'phone' => $vendor->phone,
            'gstin' => $vendor->gstin,
            'address' => $vendor->address,
            'is_self_company' => (bool) $vendor->is_self_company,
            'self_company_id' => $vendor->self_company_id,
            'self_company_found' => $selfStatus['found'],
            'self_company_name' => $selfStatus['target_name'],
            'self_company_warning' => $selfStatus['warning'],
        ]);
    }

    public function show(Vendor $vendor): View
    {
        $this->authorizePurchase('purchase.vendors.view');

        $tenantId = tenant_id() ?? app(TenantContext::class)->id() ?? 1;

        $perPage = 25;
        $billsQuery = VendorBill::where('tenant_id', $tenantId)->where('vendor_id', $vendor->id);
        $paymentsQuery = VendorPayment::where('tenant_id', $tenantId)->where('vendor_id', $vendor->id);

        // Lists are paginated; the totals below stream one row at a time so memory does not grow with the document count.
        $bills = (clone $billsQuery)->latest()->paginate($perPage, ['*'], 'bills_page')->fragment('bills-pane');
        $payments = (clone $paymentsQuery)->with('allocations.bill')->latest()
            ->paginate($perPage, ['*'], 'payments_page')->fragment('payments-pane');
        $purchaseOrders = PurchaseOrder::where('tenant_id', $tenantId)
            ->where('vendor_id', $vendor->id)
            ->withCount('items')
            ->latest()
            ->paginate($perPage, ['*'], 'orders_page')->fragment('orders-pane');

        $openingBalance = $vendor->signedOpeningBalance();

        $partyAccount = app(\App\Domains\Accounting\Services\PartyAccountService::class);
        $hasStatement = $partyAccount->available();

        $totalBilled = 0.0;
        $overdueAmount = 0.0;
        $billCount = 0;
        $ledgerEntries = [];
        foreach ((clone $billsQuery)->cursor() as $bill) {
            $billCount++;
            if ($bill->status != 'cancelled') {
                $totalBilled += $bill->total_amount;
            }
            if (in_array($bill->status, ['posted', 'unpaid', 'partially_paid'])
                && $bill->due_date && \Carbon\Carbon::parse($bill->due_date)->isPast()) {
                $overdueAmount += $bill->balance_due;
            }
            if (!$hasStatement) {
                $ledgerEntries[] = [
                    'date' => $bill->bill_date ?? $bill->created_at,
                    'reference' => 'Bill #' . ($bill->bill_number ?? $bill->id),
                    'type' => 'Vendor Bill',
                    'description' => 'Challan/Inv #' . ($bill->vendor_invoice_number ?? 'N/A'),
                    'credit' => (float)$bill->total_amount, // Credit increases liability/payable
                    'debit' => 0.00,
                    'status' => $bill->status,
                    'entered_at' => $bill->created_at,
                    'url' => route('purchase.bills.show', $bill->id),
                ];
            }
        }

        // Every payment made, not just what was applied to bills: a payment
        // against the opening balance or on account has no bill to sit on.
        $totalPaid = 0.0;
        foreach ((clone $paymentsQuery)->cursor() as $pmt) {
            if (!in_array(strtolower((string) $pmt->status), ['cancelled', 'void', 'draft', 'rejected'], true)) {
                $totalPaid += (float) $pmt->amount;
            }
            if (!$hasStatement) {
                $ledgerEntries[] = [
                    'date' => $pmt->payment_date ?? $pmt->created_at,
                    'reference' => 'Payment #' . ($pmt->payment_number ?? $pmt->id),
                    'type' => 'Vendor Payment',
                    'description' => 'Payment Method: ' . ucfirst($pmt->payment_method ?? 'Bank/Cash'),
                    'credit' => 0.00,
                    'debit' => (float)$pmt->amount, // Debit decreases liability/payable
                    'status' => $pmt->status,
                    'entered_at' => $pmt->created_at,
                    'url' => route('purchase.payments.show', $pmt->id),
                ];
            }
        }

        // Net outstanding includes Opening Balance (historical dues owed to supplier)
        $netOutstanding = $openingBalance + $totalBilled - $totalPaid;
        $outstandingPayable = max(0, $netOutstanding);
        $vendorAdvanceCredit = $netOutstanding < 0 ? abs($netOutstanding) : 0;

        // Plain Purchase ledger (only when Accounting is off): sort once on a precomputed day key, then page it.
        $ledgerWithBalance = collect();
        if (!$hasStatement) {
            $ledgerWithBalance = collect($ledgerEntries)
                ->map(fn ($e) => $e + ['sort_day' => \Carbon\Carbon::parse($e['date'])->toDateString()])
                ->sortBy([['sort_day', 'asc'], ['entered_at', 'asc']])
                ->values();

            // Running Payable Balance over the full history, then show one page of it.
            $runningBalance = $openingBalance;
            $ledgerWithBalance = $this->paginateList(
                $ledgerWithBalance->map(function ($entry) use (&$runningBalance) {
                    $runningBalance += ($entry['credit'] - $entry['debit']);
                    $entry['running_balance'] = $runningBalance;
                    return $entry;
                }),
                $perPage,
                'ledger_page',
                'ledger-pane'
            );
        }

        $advancesQuery = \App\Domains\Purchase\Models\PurchaseAdvancePayment::where('tenant_id', $tenantId)
            ->where('vendor_id', $vendor->id);
        $advances = (clone $advancesQuery)->with(['purchaseOrder', 'bankAccount'])->latest()
            ->paginate($perPage, ['*'], 'advances_page')->fragment('advances-pane');

        $totalAdvancePaid = (float) (clone $advancesQuery)
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'cancelled'))
            ->sum('amount');
        $availableAdvance = app(\App\Domains\Purchase\Services\VendorBillService::class)->getAvailableVendorAdvance($vendor->id, $tenantId);

        // With Accounting, the figures come from the books, so this page agrees
        // with Party Ledger and Bill Settlement: assets bought on credit,
        // vouchers and settlements count, not only Purchase's own documents.
        $statement = null;
        if ($hasStatement) {
            $summary = $partyAccount->summary('vendor', (int) $vendor->id);
            $totalBilled = $summary['billed'];
            $totalPaid = max($totalPaid, (float) $summary['paid']);
            $billCount = $summary['bills'] ?: $billCount;
            $outstandingPayable = $summary['outstanding'];
            $vendorAdvanceCredit = max((float) $summary['advance'], $availableAdvance);
            $overdueAmount = $summary['overdue'];
            $statement = $partyAccount->statement('vendor', (int) $vendor->id);
            $statement['rows'] = $this->paginateList(collect($statement['rows']), $perPage * 2, 'ledger_page', 'ledger-pane');
        } else {
            $vendorAdvanceCredit = max($vendorAdvanceCredit, $availableAdvance);
        }

        $selfCompanyStatus = app(InterCompanyService::class)->resolvePartyStatus($vendor);

        return view('modules.purchase.vendors.show', compact(
            'billCount',
            'statement',
            'vendor',
            'bills',
            'payments',
            'advances',
            'purchaseOrders',
            'totalBilled',
            'totalPaid',
            'totalAdvancePaid',
            'availableAdvance',
            'outstandingPayable',
            'vendorAdvanceCredit',
            'overdueAmount',
            'ledgerWithBalance',
            'selfCompanyStatus'
        ));
    }

    /** Page an in-memory list (a ledger whose running balance needs the whole history first). */
    private function paginateList(\Illuminate\Support\Collection $items, int $perPage, string $pageName, string $fragment)
    {
        $page = \Illuminate\Pagination\Paginator::resolveCurrentPage($pageName);

        return (new \Illuminate\Pagination\LengthAwarePaginator(
            $items->forPage($page, $perPage)->values(),
            $items->count(),
            $perPage,
            $page,
            ['path' => request()->url(), 'query' => request()->query(), 'pageName' => $pageName]
        ))->fragment($fragment);
    }

    public function edit(Vendor $vendor): View
    {
        $this->authorizePurchase('purchase.vendors.edit');

        $tenantId = tenant_id() ?? app(TenantContext::class)->id() ?? 1;
        $paymentTerms = \App\Domains\Platform\Models\PaymentTerm::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->orderBy('due_days', 'asc')
            ->get();
        $interCompany = app(InterCompanyService::class);
        $tenantCompanies = $interCompany->tenantCompanies((int) $tenantId);
        $selfCompanyStatus = $interCompany->resolvePartyStatus($vendor, $tenantCompanies);

        return view('modules.purchase.vendors.edit', compact('vendor', 'paymentTerms', 'tenantCompanies', 'selfCompanyStatus'));
    }

    public function update(Request $request, Vendor $vendor): RedirectResponse
    {
        $this->authorizePurchase('purchase.vendors.edit');

        $tenantId = tenant_id() ?? app(TenantContext::class)->id();
        $companyId = $vendor->company_id ?? company_id() ?? auth()->user()?->company_id;
        $branchId = $vendor->branch_id ?? branch_id() ?? auth()->user()?->branch_id;

        $uniqueScope = $this->scopeUniqueVendor((int) $tenantId, $companyId, $branchId);

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('vendors', 'name')->ignore($vendor->id)->where($uniqueScope),
            ],
            'company_name' => ['nullable', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:50'],
            'email' => [
                'nullable',
                'email',
                'max:255',
                Rule::unique('vendors', 'email')->ignore($vendor->id)->where($uniqueScope),
            ],
            'phone' => ['nullable', 'string', 'regex:/^[0-9]+$/', 'max:20'],
            'address' => ['nullable', 'string'],
            'billing_address' => ['nullable', 'string'],
            'shipping_address' => ['nullable', 'string'],
            'gstin' => TaxIdentityService::gstinRules(false),
            'pan' => TaxIdentityService::panRules(false),
            'bank_name' => ['nullable', 'string', 'max:150'],
            'account_number' => ['nullable', 'string', 'regex:/^[0-9]+$/', 'max:50'],
            'ifsc_code' => ['nullable', 'string', 'max:30'],
            'payment_terms' => ['nullable', 'string', 'max:100'],
            'opening_balance' => ['nullable', 'numeric', 'min:0'],
            'opening_balance_type' => ['nullable', 'in:debit,credit'],
            'status' => ['required', 'string', 'in:active,inactive,Active,Inactive'],
            'is_self_company' => ['nullable', 'boolean'],
            'self_company_id' => ['nullable', 'integer'],
            ...\App\Domains\Purchase\Services\VendorBillTdsService::vendorRules(),
        ], [
            'email.email'          => 'The email field must be a valid email address.',
            'phone.regex'          => 'Phone number must contain digits/numbers only (no special characters or letters).',
            'phone.max'            => 'Phone number cannot exceed 20 digits.',
            'account_number.regex' => 'Bank account number must contain digits/numbers only.',
            'tds_section_id.required_if' => 'Pick the TDS section to deduct under.',
        ]);

        $validated['status'] = strtolower($validated['status']);
        if (array_key_exists('opening_balance', $validated)) {
            $validated['opening_balance'] = $validated['opening_balance'] !== null
                ? convert_to_base((float) $validated['opening_balance'])
                : 0.00;
        }
        $interCompany = app(InterCompanyService::class);
        $selfCompanyPrep = $interCompany->preparePartySelfCompanyData((int) $tenantId, $validated);
        $validated = array_merge($validated, $selfCompanyPrep['attributes']);

        $vendor->update($validated);

        $openingWarning = app(\App\Domains\Purchase\Services\VendorOpeningBalanceService::class)->trySync($vendor);
        $warning = $interCompany->combineWarnings($openingWarning, $selfCompanyPrep['warning']);

        return redirect()
            ->route('purchase.vendors.show', $vendor->id)
            ->with('success', "Vendor '{$vendor->name}' updated successfully.")
            ->with('warning', $warning);
    }

    public function toggleStatus(Request $request, Vendor $vendor): RedirectResponse
    {
        $this->authorizePurchase('purchase.vendors.edit');

        $newStatus = strtolower($vendor->status) === 'active' ? 'inactive' : 'active';
        $vendor->update(['status' => $newStatus]);

        $statusLabel = ucfirst($newStatus);

        return redirect()
            ->back()
            ->with('success', "Vendor '{$vendor->name}' marked as {$statusLabel} successfully.");
    }

    public function destroy(int $id)
    {
        $this->authorizePurchase('purchase.vendors.edit');

        $tenantId = require_tenant_id();
        $vendor = Vendor::where('tenant_id', $tenantId)->findOrFail($id);

        $hasTransactions = \App\Domains\Purchase\Models\PurchaseOrder::where('tenant_id', $tenantId)->where('vendor_id', $id)->exists()
            || \App\Domains\Purchase\Models\VendorBill::where('tenant_id', $tenantId)->where('vendor_id', $id)->exists()
            || \App\Domains\Purchase\Models\VendorPayment::where('tenant_id', $tenantId)->where('vendor_id', $id)->exists()
            || \App\Domains\Purchase\Models\PurchaseAdvancePayment::where('tenant_id', $tenantId)->where('vendor_id', $id)->exists()
            || \App\Domains\Purchase\Models\GoodsReceiptNote::where('tenant_id', $tenantId)->where('vendor_id', $id)->exists()
            || \App\Domains\Purchase\Models\PurchaseReturn::where('tenant_id', $tenantId)->where('vendor_id', $id)->exists();

        if ($hasTransactions) {
            $vendor->update(['status' => 'inactive']);
            return redirect()->route('purchase.vendors.index')
                ->with('success', 'Vendor has transaction history; status set to inactive.');
        }

        $vendor->delete();

        return redirect()->route('purchase.vendors.index')
            ->with('success', 'Vendor deleted successfully.');
    }

    private function authorizePurchase(string $permission): void
    {
        abort_unless(
            app(AccessService::class)->allows(auth()->user(), $permission, [
                'tenant_id' => auth()->user()?->tenant_id,
            ]),
            403
        );
    }

    private function scopeUniqueVendor(int $tenantId, ?int $companyId, ?int $branchId): \Closure
    {
        return function ($query) use ($tenantId, $companyId, $branchId) {
            $query->where('tenant_id', $tenantId);
            if ($companyId !== null) {
                $query->where('company_id', $companyId);
            } else {
                $query->whereNull('company_id');
            }
            if ($branchId !== null) {
                $query->where('branch_id', $branchId);
            } else {
                $query->whereNull('branch_id');
            }
            return $query;
        };
    }

    private function nextAutoCode(int $tenantId): string
    {
        $latest = Vendor::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('code', 'like', 'VEND-%')
            ->orderBy('id', 'desc')
            ->value('code');
        $counter = $latest ? ((int) str_replace('VEND-', '', $latest)) + 1 : 1;
        $candidateCode = 'VEND-' . str_pad((string) $counter, 4, '0', STR_PAD_LEFT);
        while (Vendor::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('code', $candidateCode)->exists()) {
            $counter++;
            $candidateCode = 'VEND-' . str_pad((string) $counter, 4, '0', STR_PAD_LEFT);
        }
        return $candidateCode;
    }
}
