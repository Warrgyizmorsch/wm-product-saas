<?php

namespace App\Domains\Purchase\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Domains\Inventory\Models\Vendor;
use App\Domains\Purchase\Models\GoodsReceiptNote;
use App\Domains\Purchase\Models\PurchaseAdvancePayment;
use App\Domains\Purchase\Models\PurchaseOrder;
use App\Domains\Purchase\Models\PurchaseReturn;
use App\Domains\Purchase\Models\VendorBill;
use App\Domains\Purchase\Models\VendorPayment;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use App\Services\InterCompany\InterCompanyService;
use Illuminate\Validation\Rule;

class VendorApiController extends Controller
{
    private function resolveTenantContext(): array
    {
        $user = auth()->user();
        $tenantId = $user?->tenant_id ?? (tenant_id() ?? 1);
        $companyId = company_id() ?? $user?->company_id;
        $branchId = branch_id() ?? $user?->branch_id;

        return [(int) $tenantId, (int) $companyId, $branchId ? (int) $branchId : null];
    }

    /**
     * GET /api/purchase/vendors/meta
     */
    public function meta(): JsonResponse
    {
        $this->authorize('viewAny', Vendor::class);

        return response()->json([
            'success' => true,
            'data' => [
                'statuses' => ['active', 'inactive', 'blocked'],
                'gst_types' => ['Registered', 'Unregistered', 'Composition', 'Overseas', 'SEZ'],
                'payment_terms' => ['Immediate', 'Net 15', 'Net 30', 'Net 45', 'Net 60', 'Due on Receipt'],
            ],
        ]);
    }

    /**
     * GET /api/purchase/vendors
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Vendor::class);

        [$tenantId] = $this->resolveTenantContext();

        $query = Vendor::query()
            ->where('tenant_id', $tenantId)
            ->withCount(['purchaseOrders', 'bills', 'advancePayments']);

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('company_name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('gstin', 'like', "%{$search}%");
            });
        }

        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }

        // Sorting
        $sortBy = $request->input('sort_by', 'id');
        $sortDir = strtolower($request->input('sort_direction', 'desc')) === 'asc' ? 'asc' : 'desc';
        $allowedSorts = ['id', 'name', 'company_name', 'email', 'phone', 'created_at', 'status', 'opening_balance'];
        if (in_array($sortBy, $allowedSorts, true)) {
            $query->orderBy($sortBy, $sortDir);
        } else {
            $query->orderBy('id', 'desc');
        }

        $perPage = min((int) $request->input('per_page', 15), 100);
        $vendors = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => $vendors->items(),
            'meta' => [
                'current_page' => $vendors->currentPage(),
                'last_page' => $vendors->lastPage(),
                'per_page' => $vendors->perPage(),
                'total' => $vendors->total(),
            ],
        ]);
    }

    /**
     * POST /api/purchase/vendors
     */
    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', Vendor::class);

        [$tenantId, $companyId, $branchId] = $this->resolveTenantContext();
        $uniqueScope = $this->scopeUniqueVendor($tenantId, $companyId, $branchId);

        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:255', Rule::unique('vendors', 'name')->where($uniqueScope)],
            'company_name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255', Rule::unique('vendors', 'email')->where($uniqueScope)],
            'phone' => ['nullable', 'string', 'regex:/^[0-9]+$/', 'max:20'],
            'gstin' => ['nullable', 'string', 'max:50'],
            'pan' => ['nullable', 'string', 'max:50'],
            'status' => ['nullable', 'in:active,inactive,blocked'],
            'address' => ['nullable', 'string'],
            'billing_address' => ['nullable', 'string'],
            'shipping_address' => ['nullable', 'string'],
            'bank_name' => ['nullable', 'string', 'max:150'],
            'account_number' => ['nullable', 'string', 'regex:/^[0-9]+$/', 'max:50'],
            'ifsc_code' => ['nullable', 'string', 'max:30'],
            'opening_balance' => ['nullable', 'numeric'],
            'opening_balance_type' => ['nullable', 'in:debit,credit'],
            'payment_terms' => ['nullable', 'string'],
            'is_self_company' => ['nullable', 'boolean'],
            'self_company_id' => ['nullable', 'integer'],
        ], [
            'email.email' => 'The email field must be a valid email address.',
            'phone.regex' => 'Phone number must contain digits/numbers only (no special characters or letters).',
            'phone.max' => 'Phone number cannot exceed 20 digits.',
            'account_number.regex' => 'Bank account number must contain digits/numbers only.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        [$tenantId, $companyId, $branchId] = $this->resolveTenantContext();
        $validated = $validator->validated();

        $interCompany = app(InterCompanyService::class);
        $selfCompanyPrep = $interCompany->preparePartySelfCompanyData($tenantId, $validated);

        $vendor = Vendor::create([
            'tenant_id' => $tenantId,
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'name' => $validated['name'],
            'company_name' => $validated['company_name'] ?? null,
            'email' => $validated['email'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'gstin' => $validated['gstin'] ?? null,
            'pan' => $validated['pan'] ?? null,
            'status' => $validated['status'] ?? 'active',
            'address' => $validated['address'] ?? null,
            'billing_address' => $validated['billing_address'] ?? null,
            'shipping_address' => $validated['shipping_address'] ?? null,
            'bank_name' => $validated['bank_name'] ?? null,
            'account_number' => $validated['account_number'] ?? null,
            'ifsc_code' => $validated['ifsc_code'] ?? null,
            'opening_balance' => isset($validated['opening_balance']) ? convert_to_base((float) $validated['opening_balance']) : 0.00,
            'opening_balance_type' => $validated['opening_balance_type'] ?? 'credit',
            'payment_terms' => $validated['payment_terms'] ?? null,
            'is_self_company' => $selfCompanyPrep['attributes']['is_self_company'],
            'self_company_id' => $selfCompanyPrep['attributes']['self_company_id'],
        ]);

        $openingWarning = app(\App\Domains\Purchase\Services\VendorOpeningBalanceService::class)->trySync($vendor);
        $warning = $interCompany->combineWarnings($openingWarning, $selfCompanyPrep['warning']);

        return response()->json([
            'success' => true,
            'message' => 'Vendor created successfully',
            'warning' => $warning,
            'self_company_status' => $interCompany->resolvePartyStatus($vendor),
            'data' => $vendor,
        ], 201);
    }

    /**
     * GET /api/purchase/vendors/{id}
     */
    public function show(int $id): JsonResponse
    {
        [$tenantId] = $this->resolveTenantContext();

        $vendor = Vendor::where('tenant_id', $tenantId)
            ->with([
                'purchaseOrders' => fn($q) => $q->latest()->limit(5),
                'bills' => fn($q) => $q->latest()->limit(5),
                'payments' => fn($q) => $q->latest()->limit(5),
                'advancePayments' => fn($q) => $q->with('purchaseOrder')->latest()->limit(5),
            ])
            ->find($id);

        if (!$vendor) {
            return response()->json([
                'success' => false,
                'message' => 'Vendor not found',
            ], 404);
        }

        $this->authorize('view', $vendor);

        $bills = VendorBill::where('tenant_id', $tenantId)->where('vendor_id', $id)->get();
        $payments = VendorPayment::where('tenant_id', $tenantId)->where('vendor_id', $id)->get();
        $advances = \App\Domains\Purchase\Models\PurchaseAdvancePayment::where('tenant_id', $tenantId)->where('vendor_id', $id)->get();

        $totalPurchased = (float) PurchaseOrder::where('tenant_id', $tenantId)->where('vendor_id', $id)->sum('grand_total');
        $totalBilled = (float) $bills->where('status', '!=', 'cancelled')->sum('total_amount');
        $totalPaid = (float) $payments
            ->reject(fn ($p) => in_array(strtolower((string) $p->status), ['cancelled', 'void', 'draft', 'rejected'], true))
            ->sum('amount');
        $totalAdvancePaid = (float) $advances->where('status', '!=', 'cancelled')->sum('amount');
        $availableAdvance = app(\App\Domains\Purchase\Services\VendorBillService::class)->getAvailableVendorAdvance($id, $tenantId);

        $openingBalance = $vendor->signedOpeningBalance();
        $netOutstanding = $openingBalance + $totalBilled - $totalPaid;
        $balancePayable = max(0, $netOutstanding);
        $vendorAdvanceCredit = max($availableAdvance, $netOutstanding < 0 ? abs($netOutstanding) : 0);

        return response()->json([
            'success' => true,
            'data' => [
                'vendor' => $vendor,
                'stats' => [
                    'total_purchased' => round($totalPurchased, 2),
                    'total_billed' => round($totalBilled, 2),
                    'total_paid' => round($totalPaid, 2),
                    'total_advance_paid' => round($totalAdvancePaid, 2),
                    'available_advance' => round($availableAdvance, 2),
                    'vendor_advance_credit' => round($vendorAdvanceCredit, 2),
                    'net_outstanding' => round($netOutstanding, 2),
                    'balance_payable' => round($balancePayable, 2),
                ],
            ],
        ]);
    }

    /**
     * PUT/PATCH /api/purchase/vendors/{id}
     */
    public function update(Request $request, int $id): JsonResponse
    {
        [$tenantId] = $this->resolveTenantContext();
        $vendor = Vendor::where('tenant_id', $tenantId)->find($id);

        if (!$vendor) {
            return response()->json([
                'success' => false,
                'message' => 'Vendor not found',
            ], 404);
        }

        $this->authorize('update', $vendor);

        $targetCompanyId = $vendor->company_id ?? $companyId;
        $targetBranchId = $vendor->branch_id ?? $branchId;
        $uniqueScope = $this->scopeUniqueVendor($tenantId, $targetCompanyId, $targetBranchId);

        $validator = Validator::make($request->all(), [
            'name' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('vendors', 'name')->ignore($vendor->id)->where($uniqueScope)],
            'company_name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255', Rule::unique('vendors', 'email')->ignore($vendor->id)->where($uniqueScope)],
            'phone' => ['nullable', 'string', 'regex:/^[0-9]+$/', 'max:20'],
            'gstin' => ['nullable', 'string', 'max:50'],
            'pan' => ['nullable', 'string', 'max:50'],
            'status' => ['nullable', 'in:active,inactive,blocked'],
            'address' => ['nullable', 'string'],
            'billing_address' => ['nullable', 'string'],
            'shipping_address' => ['nullable', 'string'],
            'bank_name' => ['nullable', 'string', 'max:150'],
            'account_number' => ['nullable', 'string', 'regex:/^[0-9]+$/', 'max:50'],
            'ifsc_code' => ['nullable', 'string', 'max:30'],
            'opening_balance' => ['nullable', 'numeric'],
            'opening_balance_type' => ['nullable', 'in:debit,credit'],
            'payment_terms' => ['nullable', 'string'],
            'is_self_company' => ['nullable', 'boolean'],
            'self_company_id' => ['nullable', 'integer'],
        ], [
            'email.email' => 'The email field must be a valid email address.',
            'phone.regex' => 'Phone number must contain digits/numbers only (no special characters or letters).',
            'phone.max' => 'Phone number cannot exceed 20 digits.',
            'account_number.regex' => 'Bank account number must contain digits/numbers only.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = $validator->validated();
        if (array_key_exists('opening_balance', $data)) {
            $data['opening_balance'] = $data['opening_balance'] !== null
                ? convert_to_base((float) $data['opening_balance'])
                : 0.00;
        }
        $interCompany = app(InterCompanyService::class);
        $selfWarning = null;
        if (array_key_exists('is_self_company', $data) || array_key_exists('self_company_id', $data)) {
            $merged = array_merge([
                'is_self_company' => $vendor->is_self_company,
                'self_company_id' => $vendor->self_company_id,
                'company_name' => $vendor->company_name,
                'name' => $vendor->name,
                'gstin' => $vendor->gstin,
                'email' => $vendor->email,
            ], $data);
            $prep = $interCompany->preparePartySelfCompanyData($tenantId, $merged);
            $data = array_merge($data, $prep['attributes']);
            $selfWarning = $prep['warning'];
        }

        $vendor->update($data);
        $freshVendor = $vendor->fresh();

        $openingWarning = app(\App\Domains\Purchase\Services\VendorOpeningBalanceService::class)->trySync($freshVendor);
        $selfStatus = $interCompany->resolvePartyStatus($freshVendor);
        $warning = $interCompany->combineWarnings($openingWarning, $selfWarning ?? $selfStatus['warning']);

        return response()->json([
            'success' => true,
            'message' => 'Vendor updated successfully',
            'warning' => $warning,
            'self_company_status' => $selfStatus,
            'data' => $freshVendor,
        ]);
    }

    /**
     * DELETE /api/purchase/vendors/{id}
     */
    public function destroy(int $id): JsonResponse
    {
        [$tenantId] = $this->resolveTenantContext();
        $vendor = Vendor::where('tenant_id', $tenantId)->find($id);

        if (!$vendor) {
            return response()->json([
                'success' => false,
                'message' => 'Vendor not found',
            ], 404);
        }

        $this->authorize('delete', $vendor);

        $hasTransactions = PurchaseOrder::where('tenant_id', $tenantId)->where('vendor_id', $id)->exists()
            || VendorBill::where('tenant_id', $tenantId)->where('vendor_id', $id)->exists()
            || VendorPayment::where('tenant_id', $tenantId)->where('vendor_id', $id)->exists()
            || PurchaseAdvancePayment::where('tenant_id', $tenantId)->where('vendor_id', $id)->exists()
            || GoodsReceiptNote::where('tenant_id', $tenantId)->where('vendor_id', $id)->exists()
            || PurchaseReturn::where('tenant_id', $tenantId)->where('vendor_id', $id)->exists();
        if ($hasTransactions) {
            $vendor->update(['status' => 'inactive']);
            return response()->json([
                'success' => true,
                'message' => 'Vendor has transaction history; status set to inactive.',
            ]);
        }

        $vendor->delete();

        return response()->json([
            'success' => true,
            'message' => 'Vendor deleted successfully',
        ]);
    }

    /**
     * POST /api/purchase/vendors/quick-create
     */
    public function quickCreate(Request $request): JsonResponse
    {
        $this->authorize('create', Vendor::class);

        [$tenantId, $companyId, $branchId] = $this->resolveTenantContext();
        $uniqueScope = $this->scopeUniqueVendor($tenantId, $companyId, $branchId);

        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:255', Rule::unique('vendors', 'name')->where($uniqueScope)],
            'company_name' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'regex:/^[0-9]+$/', 'max:20'],
            'email' => ['nullable', 'email', 'max:255', Rule::unique('vendors', 'email')->where($uniqueScope)],
            'gstin' => ['nullable', 'string', 'max:50'],
            'is_self_company' => ['nullable', 'boolean'],
            'self_company_id' => ['nullable', 'integer'],
        ], [
            'email.email' => 'The email field must be a valid email address.',
            'phone.regex' => 'Phone number must contain digits/numbers only (no special characters or letters).',
            'phone.max' => 'Phone number cannot exceed 20 digits.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $validated = $validator->validated();
        $interCompany = app(InterCompanyService::class);
        $selfCompanyPrep = $interCompany->preparePartySelfCompanyData($tenantId, $validated);

        $vendor = Vendor::create([
            'tenant_id' => $tenantId,
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'name' => $validated['name'],
            'company_name' => $validated['company_name'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'email' => $validated['email'] ?? null,
            'gstin' => $validated['gstin'] ?? null,
            'status' => 'active',
            'is_self_company' => $selfCompanyPrep['attributes']['is_self_company'],
            'self_company_id' => $selfCompanyPrep['attributes']['self_company_id'],
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Vendor quick-created successfully',
            'warning' => $selfCompanyPrep['warning'],
            'self_company_status' => $interCompany->resolvePartyStatus($vendor),
            'data' => $vendor,
        ], 201);
    }

    /**
     * POST /api/purchase/vendors/{id}/toggle-status
     */
    public function toggleStatus(int $id): JsonResponse
    {
        [$tenantId] = $this->resolveTenantContext();
        $vendor = Vendor::where('tenant_id', $tenantId)->find($id);

        if (!$vendor) {
            return response()->json([
                'success' => false,
                'message' => 'Vendor not found',
            ], 404);
        }

        $this->authorize('update', $vendor);

        $vendor->status = $vendor->status === 'active' ? 'inactive' : 'active';
        $vendor->save();

        return response()->json([
            'success' => true,
            'message' => "Vendor status toggled to {$vendor->status}",
            'data' => $vendor,
        ]);
    }

    /**
     * GET /api/purchase/vendors/export
     */
    public function export(Request $request)
    {
        $this->authorize('viewAny', Vendor::class);

        [$tenantId] = $this->resolveTenantContext();

        return \Maatwebsite\Excel\Facades\Excel::download(
            new \App\Exports\VendorExport($tenantId, $request->all()),
            'vendors_export_' . date('Y-m-d_His') . '.xlsx'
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
}
