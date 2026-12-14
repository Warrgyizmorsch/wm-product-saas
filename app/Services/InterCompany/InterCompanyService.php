<?php

namespace App\Services\InterCompany;

use App\Core\Branch\BranchContext;
use App\Core\Company\CompanyContext;
use App\Domains\CRM\Models\Customer;
use App\Domains\HRMS\Models\Branch;
use App\Domains\HRMS\Models\Company;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\Vendor;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Purchase\Models\PurchaseOrder;
use App\Domains\Purchase\Models\VendorBill;
use App\Domains\Purchase\Services\PurchaseNotificationService;
use App\Domains\Purchase\Services\PurchaseOrderService;
use App\Domains\Purchase\Services\VendorBillService;
use App\Domains\Sales\Events\InvoicePosted;
use App\Domains\Sales\Models\DispatchOrder;
use App\Domains\Sales\Models\Invoice;
use App\Domains\Sales\Models\SalesOrder;
use App\Domains\Sales\Services\SalesInvoiceCreationService;
use App\Domains\Sales\Services\SalesNotificationService;
use App\Domains\Sales\Services\SalesOrderService;
use App\Models\User;
use App\Support\Branching;
use App\Support\Companying;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Resolves tenant-scoped "Self Company" counterparties and replicates
 * Sales Orders <-> Purchase Orders across companies within the same tenant.
 */
class InterCompanyService
{
    private static bool $isReplicating = false;

    public function isReplicating(): bool
    {
        return self::$isReplicating;
    }

    public function combineWarnings(?string ...$warnings): ?string
    {
        $filtered = array_values(array_unique(array_filter(array_map(
            fn (?string $w) => $w !== null ? trim($w) : '',
            $warnings
        ))));

        return $filtered !== [] ? implode(' | ', $filtered) : null;
    }

    /**
     * List all active/existing (non-deleted) companies belonging to the tenant.
     *
     * @return Collection<int, Company>
     */
    public function tenantCompanies(int $tenantId, ?int $excludeCompanyId = null): Collection
    {
        return Company::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->when($excludeCompanyId !== null, fn ($q) => $q->where('id', '!=', $excludeCompanyId))
            ->orderBy('company_name')
            ->get();
    }

    /**
     * Resolve whether a Customer, CrmAccount, or Vendor points to an existing
     * company in the tenant's companies table.
     *
     * @return array{is_self_company: bool, found: bool, company: ?Company, status: ?string, warning: ?string, target_name: ?string}
     */
    public function resolvePartyStatus(object $party, ?Collection $prefetchedCompanies = null): array
    {
        $isSelf = (bool) ($party->is_self_company ?? false);
        if (! $isSelf) {
            return [
                'is_self_company' => false,
                'found' => false,
                'company' => null,
                'status' => null,
                'warning' => null,
                'target_name' => null,
            ];
        }

        $tenantId = (int) ($party->tenant_id ?? current_tenant_id() ?? 0);
        $targetLabel = trim((string) ($party->company_name ?: $party->name ?: 'Selected Company'));

        $matched = $this->resolveCompanyForAttributes(
            tenantId: $tenantId,
            selfCompanyId: ! empty($party->self_company_id) ? (int) $party->self_company_id : null,
            companyName: $party->company_name ?? null,
            name: $party->name ?? null,
            gstin: $party->gstin ?? null,
            email: $party->email ?? null,
            prefetchedCompanies: $prefetchedCompanies,
        );

        if ($matched !== null) {
            return [
                'is_self_company' => true,
                'found' => true,
                'company' => $matched,
                'status' => 'found',
                'warning' => null,
                'target_name' => $matched->company_name,
            ];
        }

        return [
            'is_self_company' => true,
            'found' => false,
            'company' => null,
            'status' => 'not_found',
            'warning' => "Self company '{$targetLabel}' was not found in the database.",
            'target_name' => $targetLabel,
        ];
    }

    /**
     * Batch-resolve self-company statuses for a collection of parties in one query.
     *
     * @return array<int, array{is_self_company: bool, found: bool, company: ?Company, status: ?string, warning: ?string, target_name: ?string}>
     */
    public function resolveStatusesForCollection(iterable $parties, int $tenantId): array
    {
        $companies = $this->tenantCompanies($tenantId);
        $results = [];

        foreach ($parties as $party) {
            if (! empty($party->id)) {
                $results[(int) $party->id] = $this->resolvePartyStatus($party, $companies);
            }
        }

        return $results;
    }

    /**
     * Live check against the tenant's companies database from form input or API.
     *
     * @return array{is_self_company: bool, found: bool, company: ?array<string, mixed>, warning: ?string}
     */
    public function checkSelfCompanyInput(int $tenantId, array $input): array
    {
        $isSelf = filter_var($input['is_self_company'] ?? true, FILTER_VALIDATE_BOOLEAN);
        if (! $isSelf) {
            return [
                'is_self_company' => false,
                'found' => false,
                'company' => null,
                'warning' => null,
            ];
        }

        $selfCompanyId = ! empty($input['self_company_id']) ? (int) $input['self_company_id'] : null;
        $companyName = $input['company_name'] ?? null;
        $name = $input['name'] ?? null;
        $gstin = $input['gstin'] ?? null;
        $email = $input['email'] ?? null;

        $matched = $this->resolveCompanyForAttributes(
            tenantId: $tenantId,
            selfCompanyId: $selfCompanyId,
            companyName: is_string($companyName) ? $companyName : null,
            name: is_string($name) ? $name : null,
            gstin: is_string($gstin) ? $gstin : null,
            email: is_string($email) ? $email : null,
        );

        if ($matched !== null) {
            return [
                'is_self_company' => true,
                'found' => true,
                'company' => [
                    'id' => $matched->id,
                    'company_name' => $matched->company_name,
                    'legal_name' => $matched->legal_name,
                    'gst_number' => $matched->gst_number,
                    'email' => $matched->email,
                    'phone' => $matched->phone,
                    'address' => $matched->address,
                ],
                'warning' => null,
            ];
        }

        $label = trim((string) ($companyName ?: $name ?: $gstin ?: $email ?: 'Company'));

        return [
            'is_self_company' => true,
            'found' => false,
            'company' => null,
            'warning' => "Company '{$label}' was not found in the database. You can still save it, and a warning badge will be shown.",
        ];
    }

    /**
     * Prepare `is_self_company` and `self_company_id` fields when saving a party,
     * and return a warning string if ticked as self-company but not found in DB.
     *
     * @return array{attributes: array{is_self_company: bool, self_company_id: ?int}, warning: ?string, company: ?Company}
     */
    public function preparePartySelfCompanyData(int $tenantId, array $input): array
    {
        $isSelf = filter_var($input['is_self_company'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if (! $isSelf) {
            return [
                'attributes' => [
                    'is_self_company' => false,
                    'self_company_id' => null,
                ],
                'warning' => null,
                'company' => null,
            ];
        }

        $check = $this->checkSelfCompanyInput($tenantId, $input + ['is_self_company' => true]);
        $matchedId = $check['company']['id'] ?? null;
        $company = $matchedId ? Company::withoutGlobalScopes()->where('tenant_id', $tenantId)->find($matchedId) : null;

        return [
            'attributes' => [
                'is_self_company' => true,
                'self_company_id' => $company?->id,
            ],
            'warning' => $check['warning'],
            'company' => $company,
        ];
    }

    /**
     * Match a counterparty against the tenant's companies table.
     */
    public function resolveCompanyForAttributes(
        int $tenantId,
        ?int $selfCompanyId = null,
        ?string $companyName = null,
        ?string $name = null,
        ?string $gstin = null,
        ?string $email = null,
        ?Collection $prefetchedCompanies = null,
    ): ?Company {
        if ($tenantId <= 0) {
            return null;
        }

        $companies = $prefetchedCompanies ?? $this->tenantCompanies($tenantId);
        if ($companies->isEmpty()) {
            return null;
        }

        // 1. Explicit linked ID (returns null immediately if that ID was deleted).
        if ($selfCompanyId !== null && $selfCompanyId > 0) {
            return $companies->firstWhere('id', $selfCompanyId);
        }

        // 2. Normalized GSTIN match.
        $cleanGstin = $this->normalizeTaxId($gstin);
        if ($cleanGstin !== '') {
            $byGstin = $companies->first(function (Company $c) use ($cleanGstin) {
                return $this->normalizeTaxId($c->gst_number) === $cleanGstin;
            });
            if ($byGstin !== null) {
                return $byGstin;
            }
        }

        // 3. Case-insensitive company_name / legal_name match.
        $candidates = array_values(array_unique(array_filter([
            $this->normalizeText($companyName),
            $this->normalizeText($name),
        ])));

        if ($candidates !== []) {
            $byName = $companies->first(function (Company $c) use ($candidates) {
                $compName = $this->normalizeText($c->company_name);
                $legalName = $this->normalizeText($c->legal_name);

                return ($compName !== '' && in_array($compName, $candidates, true))
                    || ($legalName !== '' && in_array($legalName, $candidates, true));
            });

            if ($byName !== null) {
                return $byName;
            }

            // User explicitly provided a name that did not match any company — do not falsely match by email.
            return null;
        }

        // 4. Fallback email match when no name was provided.
        $cleanEmail = $this->normalizeText($email);
        if ($cleanEmail !== '') {
            return $companies->first(fn (Company $c) => $this->normalizeText($c->email) === $cleanEmail);
        }

        return null;
    }

    /**
     * Invoice-level Inter-Company Mirroring (Direction 1):
     * Posted Sales Invoice in Company A -> auto-create Posted Purchase Invoice (VendorBill)
     * in Company B (with stock inflow into Target Branch's warehouse & AP journal).
     *
     * @return array{status: string, warning: ?string, linked_bill: ?VendorBill}|null
     */
    public function handleSalesInvoicePosted(Invoice $invoice, ?int $requestedTargetBranchId = null): ?array
    {
        if (self::$isReplicating || $invoice->is_inter_company || $invoice->inter_company_linked_order_id) {
            return null;
        }

        if ($invoice->status !== 'Posted') {
            return null;
        }

        $invoice->loadMissing(['customer', 'items.product']);
        $customer = $invoice->customer;
        if (! $customer || ! $customer->is_self_company) {
            return null;
        }

        $tenantId = (int) $invoice->tenant_id;
        $sourceCompany = $this->resolveSourceCompany($tenantId, $invoice->company_id);

        $resolution = $this->resolvePartyStatus($customer);
        $targetCompany = $resolution['company'];
        $targetLabel = $resolution['target_name'] ?: ($customer->company_name ?: $customer->name);

        if ($targetCompany === null) {
            $warning = "Company '{$targetLabel}' not found. Sales Invoice {$invoice->invoice_number} saved without creating an inter-company Purchase Invoice.";
            $invoice->forceFill([
                'is_inter_company' => true,
                'inter_company_direction' => 'outbound',
                'inter_company_target_company_name' => $targetLabel,
                'inter_company_status' => 'company_not_found',
                'inter_company_warning' => $warning,
            ])->save();

            return ['status' => 'company_not_found', 'warning' => $warning, 'linked_bill' => null];
        }

        if ($sourceCompany !== null && $targetCompany->id === $sourceCompany->id) {
            $warning = "Target company '{$targetCompany->company_name}' matches the issuing company. Automated Purchase Invoice skipped.";
            $invoice->forceFill([
                'is_inter_company' => true,
                'inter_company_direction' => 'outbound',
                'inter_company_target_company_id' => $targetCompany->id,
                'inter_company_target_company_name' => $targetCompany->company_name,
                'inter_company_status' => 'company_not_found',
                'inter_company_warning' => $warning,
            ])->save();

            return ['status' => 'company_not_found', 'warning' => $warning, 'linked_bill' => null];
        }

        $targetBranch = $this->resolveTargetBranch(
            $targetCompany->id,
            $requestedTargetBranchId ?: ($invoice->inter_company_target_branch_id ? (int) $invoice->inter_company_target_branch_id : null)
        );

        $bill = $this->runInCompanyContext($targetCompany, $targetBranch, function () use (
            $invoice,
            $sourceCompany,
            $targetCompany,
            $targetBranch,
            $tenantId
        ): VendorBill {
            self::$isReplicating = true;

            try {
                return DB::transaction(function () use (
                    $invoice,
                    $sourceCompany,
                    $targetCompany,
                    $targetBranch,
                    $tenantId
                ): VendorBill {
                    $vendor = $this->findOrCreateCounterpartyVendor($tenantId, $sourceCompany, $targetCompany, $targetBranch);
                    $warehouse = $this->resolveBranchWarehouse($tenantId, $targetCompany->id, $targetBranch?->id);

                    $isInclusive = ($invoice->tax_mode === 'inclusive');
                    $taxType = $this->normalizeOrderTaxType($invoice->tax_type);
                    $discountType = $this->normalizeOrderDiscountType($invoice->discount_type);

                    $itemsPayload = [];
                    $unmatchedNames = [];
                    foreach ($invoice->items as $item) {
                        $taxRate = ($taxType === 'item_wise_tax')
                            ? (float) ($item->cgst_percent + $item->sgst_percent + $item->igst_percent)
                            : 0.0;
                        if ($taxRate <= 0 && isset($item->tax_rate)) {
                            $taxRate = (float) $item->tax_rate;
                        }

                        $qty = (float) ($item->quantity ?? 0);
                        $unitBase = (float) ($item->unit_price ?? 0);
                        $discTotalBase = ($discountType === 'item_wise') ? (float) ($item->discount_amount ?? $item->discount ?? 0) : 0.0;

                        if ($isInclusive && $taxRate > 0) {
                            $factor = 1 + ($taxRate / 100);
                            $unitBase = round($unitBase / $factor, 4);
                            $discTotalBase = round($discTotalBase / $factor, 4);
                        }

                        $targetProductId = $item->product_id
                            ? $this->resolveProductForCompany($tenantId, $targetCompany->id, $targetBranch?->id, $this->sourceProduct($item))
                            : null;
                        $sourceName = $this->sourceLineName($item);
                        $unmatched = $item->product_id && $targetProductId === null;
                        if ($unmatched) {
                            $unmatchedNames[] = $sourceName;
                        }

                        $discPct = ($qty > 0 && $unitBase > 0 && $discTotalBase > 0)
                            ? round(($discTotalBase / ($qty * $unitBase)) * 100, 4)
                            : 0.0;

                        $itemsPayload[] = [
                            'line_type' => $targetProductId ? 'stock' : 'expense',
                            'product_id' => $targetProductId,
                            'description' => $unmatched ? "{$sourceName}" : ($item->description ?: $sourceName),
                            'warehouse_id' => $warehouse?->id,
                            'quantity' => $qty,
                            'unit_price' => convert_from_base($unitBase),
                            'discount_percent' => $discPct,
                            'tax_rate' => $taxRate,
                        ];
                    }

                    $productWarning = $this->productWarning($unmatchedNames);
                    $sourceName = $sourceCompany?->company_name ?: 'Sister Company';
                    $billDate = $invoice->invoice_date
                        ? (\Carbon\Carbon::parse($invoice->invoice_date)->toDateString())
                        : now()->toDateString();
                    $dueDate = $invoice->due_date
                        ? (\Carbon\Carbon::parse($invoice->due_date)->toDateString())
                        : $billDate;

                    $bill = app(VendorBillService::class)->storeBill([
                        'company_id' => $targetCompany->id,
                        'branch_id' => $targetBranch?->id,
                        'warehouse_id' => $warehouse?->id,
                        'vendor_id' => $vendor->id,
                        'vendor_invoice_number' => $invoice->invoice_number,
                        'bill_date' => $billDate,
                        'due_date' => $dueDate,
                        'discount_type' => $discountType,
                        'discount_amount' => $discountType === 'order_wise' ? convert_from_base((float) ($invoice->discount_amount ?? 0)) : 0,
                        'tax_type' => $taxType,
                        'gst_type' => $invoice->gst_type ?: 'cgst_sgst',
                        'order_tax_percent' => (float) ($invoice->order_tax_rate ?? 0),
                        'freight_terms' => $this->toPurchaseFreightTerms($invoice->freight_terms),
                        'freight_amount' => convert_from_base((float) ($invoice->freight_amount ?? 0)),
                        'adjustment' => convert_from_base((float) ($invoice->adjustment ?? 0)),
                        'notes' => trim("Auto-generated from Inter-Company Sales Invoice {$invoice->invoice_number} ({$sourceName})."),
                        'items' => $itemsPayload,
                    ], $tenantId);

                    $bill->forceFill([
                        'company_id' => $targetCompany->id,
                        'branch_id' => $targetBranch?->id,
                        'is_inter_company' => true,
                        'inter_company_direction' => 'inbound',
                        'inter_company_source_type' => 'Invoice',
                        'inter_company_source_id' => $invoice->id,
                        'inter_company_target_company_id' => $sourceCompany?->id,
                        'inter_company_target_company_name' => $sourceName,
                        'inter_company_target_branch_id' => $invoice->branch_id,
                        'inter_company_linked_order_id' => $invoice->id,
                        'inter_company_linked_order_number' => $invoice->invoice_number,
                        'inter_company_status' => $productWarning ? 'product_unmatched' : 'synced',
                        'inter_company_warning' => $productWarning,
                    ])->save();

                    $invoice->forceFill([
                        'is_inter_company' => true,
                        'inter_company_direction' => 'outbound',
                        'inter_company_source_type' => 'Invoice',
                        'inter_company_source_id' => $invoice->id,
                        'inter_company_target_company_id' => $targetCompany->id,
                        'inter_company_target_company_name' => $targetCompany->company_name,
                        'inter_company_target_branch_id' => $targetBranch?->id,
                        'inter_company_linked_order_id' => $bill->id,
                        'inter_company_linked_order_number' => $bill->bill_number,
                        'inter_company_status' => $productWarning ? 'product_unmatched' : 'synced',
                        'inter_company_warning' => $productWarning,
                    ])->save();

                    return $bill;
                });
            } finally {
                self::$isReplicating = false;
            }
        });

        return [
            'status' => $invoice->inter_company_status ?: 'synced',
            'warning' => $invoice->inter_company_warning,
            'linked_bill' => $bill,
        ];
    }

    /**
     * Invoice-level Inter-Company Mirroring (Direction 2):
     * Posted Purchase Invoice (VendorBill) in Company B -> auto-create Posted Sales Invoice
     * in Company A WITHOUT deducting Company A stock until a Dispatch Order is created.
     *
     * @return array{status: string, warning: ?string, linked_invoice: ?Invoice}|null
     */
    public function handleVendorBillPosted(VendorBill $bill, ?int $requestedTargetBranchId = null): ?array
    {
        if (self::$isReplicating || $bill->is_inter_company || $bill->inter_company_linked_order_id) {
            return null;
        }

        if (in_array($bill->status, ['Draft', VendorBill::STATUS_ON_HOLD, 'Cancelled'], true)) {
            return null;
        }

        $bill->loadMissing(['vendor', 'items.product']);
        $vendor = $bill->vendor;
        if (! $vendor || ! $vendor->is_self_company) {
            return null;
        }

        $tenantId = (int) $bill->tenant_id;
        $sourceCompany = $this->resolveSourceCompany($tenantId, $bill->company_id);

        $resolution = $this->resolvePartyStatus($vendor);
        $targetCompany = $resolution['company'];
        $targetLabel = $resolution['target_name'] ?: ($vendor->company_name ?: $vendor->name);

        if ($targetCompany === null) {
            $warning = "Company '{$targetLabel}' not found. Purchase Invoice {$bill->bill_number} saved without creating an inter-company Sales Invoice.";
            $bill->forceFill([
                'is_inter_company' => true,
                'inter_company_direction' => 'outbound',
                'inter_company_target_company_name' => $targetLabel,
                'inter_company_status' => 'company_not_found',
                'inter_company_warning' => $warning,
            ])->save();

            return ['status' => 'company_not_found', 'warning' => $warning, 'linked_invoice' => null];
        }

        if ($sourceCompany !== null && $targetCompany->id === $sourceCompany->id) {
            $warning = "Target company '{$targetCompany->company_name}' matches the issuing company. Automated Sales Invoice skipped.";
            $bill->forceFill([
                'is_inter_company' => true,
                'inter_company_direction' => 'outbound',
                'inter_company_target_company_id' => $targetCompany->id,
                'inter_company_target_company_name' => $targetCompany->company_name,
                'inter_company_status' => 'company_not_found',
                'inter_company_warning' => $warning,
            ])->save();

            return ['status' => 'company_not_found', 'warning' => $warning, 'linked_invoice' => null];
        }

        $targetBranch = $this->resolveTargetBranch(
            $targetCompany->id,
            $requestedTargetBranchId ?: ($bill->inter_company_target_branch_id ? (int) $bill->inter_company_target_branch_id : null)
        );

        $invoice = $this->runInCompanyContext($targetCompany, $targetBranch, function () use (
            $bill,
            $sourceCompany,
            $targetCompany,
            $targetBranch,
            $tenantId
        ): Invoice {
            self::$isReplicating = true;

            try {
                return DB::transaction(function () use (
                    $bill,
                    $sourceCompany,
                    $targetCompany,
                    $targetBranch,
                    $tenantId
                ): Invoice {
                    $customer = $this->findOrCreateCounterpartyCustomer($tenantId, $sourceCompany, $targetCompany, $targetBranch);
                    $warehouse = $this->resolveBranchWarehouse($tenantId, $targetCompany->id, $targetBranch?->id);

                    $taxType = $this->normalizeOrderTaxType($bill->tax_type);
                    $discountType = $this->normalizeOrderDiscountType($bill->discount_type);

                    $itemsPayload = [];
                    $unmatchedNames = [];
                    foreach ($bill->items as $item) {
                        $sourceProduct = $this->sourceProduct($item);
                        $targetProductId = $item->product_id
                            ? $this->resolveProductForCompany($tenantId, $targetCompany->id, $targetBranch?->id, $sourceProduct)
                            : null;
                        $sourceName = $sourceProduct?->name ?: ($item->description ?: 'Item');
                        if ($item->product_id && $targetProductId === null) {
                            $unmatchedNames[] = $sourceName;
                        }

                        $itemsPayload[] = [
                            'product_id' => $targetProductId,
                            'warehouse_id' => $warehouse?->id,
                            'item_name' => $sourceName,
                            'description' => $item->description ?: $sourceName,
                            'quantity' => (float) ($item->quantity ?? 0),
                            'unit_price' => convert_from_base((float) ($item->unit_rate ?? 0)),
                            'discount' => 0.0,
                            'tax_rate' => ($taxType === 'item_wise_tax') ? (float) ($item->tax_percentage ?? 0) : 0.0,
                        ];
                    }

                    $buyerName = $sourceCompany?->company_name ?: 'Sister Company';
                    $billDate = $bill->bill_date
                        ? \Carbon\Carbon::parse($bill->bill_date)->toDateString()
                        : now()->toDateString();
                    $dueDate = $bill->due_date
                        ? \Carbon\Carbon::parse($bill->due_date)->toDateString()
                        : $billDate;

                    // Create Sales Invoice & Post AR/Revenue journal WITHOUT deducting stock
                    $invoice = app(SalesInvoiceCreationService::class)->createDraftInvoice([
                        'tenant_id' => $tenantId,
                        'company_id' => $targetCompany->id,
                        'branch_id' => $targetBranch?->id,
                        'customer_id' => $customer->id,
                        'invoice_date' => $billDate,
                        'due_date' => $dueDate,
                        'payment_terms' => 'Net 30',
                        'tax_type' => $taxType,
                        'discount_type' => $discountType,
                        'tax_mode' => 'exclusive',
                        'gst_type' => $bill->gst_type ?: 'cgst_sgst',
                        'freight_terms' => $this->toSalesFreightTerms($bill->freight_terms),
                        'freight_amount' => convert_from_base((float) ($bill->freight_amount ?? 0)),
                        'adjustment' => convert_from_base((float) ($bill->adjustment ?? 0)),
                        'notes' => trim("Auto-generated from Inter-Company Purchase Invoice {$bill->bill_number} ({$buyerName}). Dispatch Order needed to deduct stock."),
                        'items' => $itemsPayload,
                    ]);

                    $invoice->update(['status' => 'Posted']);

                    $branchHint = $targetBranch ? " (Branch: {$targetBranch->name})" : '';
                    $pendingMsg = "Dispatch Order needed: Auto-generated from {$buyerName} Purchase Invoice {$bill->bill_number}{$branchHint}. Stock has NOT been deducted yet — create a Dispatch Order in the selling branch to deduct inventory.";
                    $productWarning = $this->productWarning($unmatchedNames);
                    $combinedWarning = $this->combineWarnings($pendingMsg, $productWarning);

                    $invoice->forceFill([
                        'company_id' => $targetCompany->id,
                        'branch_id' => $targetBranch?->id,
                        'is_inter_company' => true,
                        'inter_company_direction' => 'inbound',
                        'inter_company_source_type' => 'VendorBill',
                        'inter_company_source_id' => $bill->id,
                        'inter_company_target_company_id' => $sourceCompany?->id,
                        'inter_company_target_company_name' => $buyerName,
                        'inter_company_target_branch_id' => $bill->branch_id,
                        'inter_company_linked_order_id' => $bill->id,
                        'inter_company_linked_order_number' => $bill->bill_number,
                        'inter_company_status' => 'pending_dispatch',
                        'inter_company_warning' => $combinedWarning,
                    ])->save();

                    try {
                        event(new InvoicePosted($invoice));
                    } catch (\Throwable) {
                        // Keep invoice creation resilient if ledger listener encounters partial COA setup
                    }

                    $billWarning = "Sales Invoice {$invoice->invoice_number} auto-created in {$targetCompany->company_name}{$branchHint}; awaiting Dispatch Order to deduct stock.";
                    $bill->forceFill([
                        'is_inter_company' => true,
                        'inter_company_direction' => 'outbound',
                        'inter_company_source_type' => 'VendorBill',
                        'inter_company_source_id' => $bill->id,
                        'inter_company_target_company_id' => $targetCompany->id,
                        'inter_company_target_company_name' => $targetCompany->company_name,
                        'inter_company_target_branch_id' => $targetBranch?->id,
                        'inter_company_linked_order_id' => $invoice->id,
                        'inter_company_linked_order_number' => $invoice->invoice_number,
                        'inter_company_status' => 'pending_dispatch',
                        'inter_company_warning' => $this->combineWarnings($billWarning, $productWarning),
                    ])->save();

                    return $invoice;
                });
            } finally {
                self::$isReplicating = false;
            }
        });

        return [
            'status' => 'pending_dispatch',
            'warning' => $invoice->inter_company_warning,
            'linked_invoice' => $invoice,
        ];
    }

    /**
     * When a Dispatch Order ships against a pre-existing inter-company Sales Invoice,
     * mark both sides as synced and clear the pending-dispatch warning.
     */
    public function markDispatchCompletedForInvoice(DispatchOrder $dispatch): void
    {
        if (! $dispatch->invoice_id) {
            return;
        }

        $invoice = Invoice::withoutGlobalScopes()->find($dispatch->invoice_id);
        if (! $invoice || $invoice->inter_company_status !== 'pending_dispatch') {
            return;
        }

        $invoice->forceFill([
            'inter_company_status' => 'synced',
            'inter_company_warning' => null,
        ])->save();

        if ($invoice->inter_company_linked_order_id) {
            $bill = VendorBill::withoutGlobalScopes()->find($invoice->inter_company_linked_order_id);
            if ($bill && $bill->inter_company_status === 'pending_dispatch') {
                $bill->forceFill([
                    'inter_company_status' => 'synced',
                    'inter_company_warning' => null,
                ])->save();
            }
        }
    }

    /**
     * Handle Sales Order creation in Company A (legacy SO/PO flow — kept for backward compatibility).
     * If customer is a self-company, hold/mark SO and check Company B in DB.
     * - If Company B exists: replicate a Draft Purchase Order in Company B.
     * - If Company B does not exist: keep SO in Company A with a warning flag.
     *
     * @return array{status: string, warning: ?string, linked_order: ?PurchaseOrder}|null
     */
    public function handleSalesOrderCreated(SalesOrder $salesOrder): ?array
    {
        if (self::$isReplicating || $salesOrder->is_inter_company) {
            return null;
        }

        $salesOrder->loadMissing(['customer', 'items.product']);
        $customer = $salesOrder->customer;

        if (! $customer) {
            return null;
        }

        $isSelf = (bool) $customer->is_self_company;
        if (! $isSelf) {
            return null;
        }

        $tenantId = (int) $salesOrder->tenant_id;
        $sourceCompany = $this->resolveSourceCompany($tenantId, $salesOrder->company_id);

        $partyForLookup = (object) [
            'tenant_id' => $tenantId,
            'is_self_company' => true,
            'self_company_id' => $customer->self_company_id,
            'company_name' => $customer->company_name ?: $customer->name,
            'name' => $customer->name,
            'gstin' => $customer->gstin,
            'email' => $customer->email,
        ];

        $resolution = $this->resolvePartyStatus($partyForLookup);
        $targetCompany = $resolution['company'];
        $targetLabel = $resolution['target_name'] ?: ($customer->company_name ?: $customer->name);

        if ($targetCompany === null) {
            $warning = "Company '{$targetLabel}' not found in the database. Sales Order {$salesOrder->sales_order_number} was saved with a warning, and no automated Purchase Order was generated.";
            $this->markOrderCompanyNotFound($salesOrder, $targetLabel, $warning);

            return [
                'status' => 'company_not_found',
                'warning' => $warning,
                'linked_order' => null,
            ];
        }

        if ($sourceCompany !== null && $targetCompany->id === $sourceCompany->id) {
            $warning = "Target company '{$targetCompany->company_name}' matches the issuing company. Automated Purchase Order was skipped.";
            $this->markOrderCompanyNotFound($salesOrder, $targetCompany->company_name, $warning);

            return [
                'status' => 'company_not_found',
                'warning' => $warning,
                'linked_order' => null,
            ];
        }

        // Hold Sales Order for approval as part of inter-company workflow.
        if ($salesOrder->status !== 'Draft') {
            $salesOrder->update(['status' => 'Draft']);
        }

        $replicatedPo = $this->replicateSalesOrderToPurchaseOrder($salesOrder, $sourceCompany, $targetCompany);

        return [
            'status' => 'synced',
            'warning' => null,
            'linked_order' => $replicatedPo,
        ];
    }

    /**
     * Handle Purchase Order creation in Company A:
     * If vendor is a self-company, check Company B in DB.
     * - If Company B exists: replicate a Draft Sales Order in Company B.
     * - If Company B does not exist: keep PO in Company A with a warning flag.
     *
     * @return array{status: string, warning: ?string, linked_order: ?SalesOrder}|null
     */
    public function handlePurchaseOrderCreated(PurchaseOrder $purchaseOrder): ?array
    {
        if (self::$isReplicating || $purchaseOrder->is_inter_company) {
            return null;
        }

        $purchaseOrder->loadMissing(['vendor', 'items.product']);
        $vendor = $purchaseOrder->vendor;

        if (! $vendor || ! $vendor->is_self_company) {
            return null;
        }

        $tenantId = (int) $purchaseOrder->tenant_id;
        $sourceCompany = $this->resolveSourceCompany($tenantId, $purchaseOrder->company_id);

        $resolution = $this->resolvePartyStatus($vendor);
        $targetCompany = $resolution['company'];
        $targetLabel = $resolution['target_name'] ?: ($vendor->company_name ?: $vendor->name);

        if ($targetCompany === null) {
            $warning = "Company '{$targetLabel}' not found in the database. Purchase Order {$purchaseOrder->purchase_order_number} was saved with a warning, and no automated Sales Order was generated.";
            $this->markOrderCompanyNotFound($purchaseOrder, $targetLabel, $warning);

            return [
                'status' => 'company_not_found',
                'warning' => $warning,
                'linked_order' => null,
            ];
        }

        if ($sourceCompany !== null && $targetCompany->id === $sourceCompany->id) {
            $warning = "Target company '{$targetCompany->company_name}' matches the issuing company. Automated Sales Order was skipped.";
            $this->markOrderCompanyNotFound($purchaseOrder, $targetCompany->company_name, $warning);

            return [
                'status' => 'company_not_found',
                'warning' => $warning,
                'linked_order' => null,
            ];
        }

        if ($purchaseOrder->status !== 'Draft') {
            $purchaseOrder->update(['status' => 'Draft']);
        }

        $replicatedSo = $this->replicatePurchaseOrderToSalesOrder($purchaseOrder, $sourceCompany, $targetCompany);

        return [
            'status' => 'synced',
            'warning' => null,
            'linked_order' => $replicatedSo,
        ];
    }

    /**
     * Re-evaluate an outgoing Draft Sales Order on update when it has not yet been
     * replicated to a counterpart order.
     */
    public function handleSalesOrderUpdated(SalesOrder $salesOrder): ?array
    {
        $this->refreshProductWarning($salesOrder);

        if (self::$isReplicating || $salesOrder->inter_company_linked_order_id) {
            return null;
        }

        $salesOrder->loadMissing(['customer']);
        $isSelf = (bool) $salesOrder->customer?->is_self_company;

        if (! $isSelf) {
            if ($salesOrder->is_inter_company) {
                $this->clearInterCompanyFields($salesOrder);
            }

            return null;
        }

        $salesOrder->is_inter_company = false;

        return $this->handleSalesOrderCreated($salesOrder);
    }

    /**
     * Re-evaluate an outgoing Draft Purchase Order on update when it has not yet been
     * replicated to a counterpart order.
     */
    public function handlePurchaseOrderUpdated(PurchaseOrder $purchaseOrder): ?array
    {
        $this->refreshProductWarning($purchaseOrder);

        if (self::$isReplicating || $purchaseOrder->inter_company_linked_order_id) {
            return null;
        }

        $purchaseOrder->loadMissing(['vendor']);
        $isSelf = (bool) ($purchaseOrder->vendor?->is_self_company);

        if (! $isSelf) {
            if ($purchaseOrder->is_inter_company) {
                $this->clearInterCompanyFields($purchaseOrder);
            }

            return null;
        }

        $purchaseOrder->is_inter_company = false;

        return $this->handlePurchaseOrderCreated($purchaseOrder);
    }

    /**
     * An auto-created (incoming) order carries a "product not found" warning while some of its lines still have no product.
     * After the user edits the order, rebuild the warning from the lines that are still without a product, or clear it.
     */
    private function refreshProductWarning(SalesOrder|PurchaseOrder $order): void
    {
        if (! $order->is_inter_company
            || $order->inter_company_direction !== 'incoming'
            || $order->inter_company_status !== 'synced'
            || empty($order->inter_company_warning)) {
            return;
        }

        $names = [];
        foreach ($order->items()->get() as $item) {
            if (empty($item->product_id)) {
                $names[] = trim((string) ($item->description ?: $item->getAttribute('item_name')));
            }
        }

        $warning = $this->productWarning($names);
        $order->newQueryWithoutScopes()->where('id', $order->id)->update(['inter_company_warning' => $warning]);
        $order->forceFill(['inter_company_warning' => $warning]);
    }

    /** Text of the "product not found" flag on an auto-created order, or null when every line has its product. */
    private function productWarning(array $names): ?string
    {
        $names = array_values(array_unique(array_filter($names)));
        if ($names === []) {
            return null;
        }

        return 'Product not found for: '.implode('; ', $names).'. These lines were created without a product; the name the sending company used is in each line\'s description. Edit this order and select the matching product on each line.';
    }

    /** The product name the sending company used on a line (the line text when that product is not visible to it). */
    private function sourceLineName(object $item): string
    {
        return trim((string) ($this->sourceProduct($item)?->name ?: ($item->getAttribute('item_name') ?: $item->description)));
    }

    /** The line's product as the sending company sees it (looked up without the active company/branch filter). */
    private function sourceProduct(object $item): ?Product
    {
        return $item->product_id ? Product::withoutGlobalScopes()->find($item->product_id) : null;
    }

    private function clearInterCompanyFields(SalesOrder|PurchaseOrder $order): void
    {
        $attributes = [
            'is_inter_company' => false,
            'inter_company_direction' => null,
            'inter_company_source_type' => null,
            'inter_company_source_id' => null,
            'inter_company_target_company_id' => null,
            'inter_company_target_company_name' => null,
            'inter_company_linked_order_id' => null,
            'inter_company_linked_order_number' => null,
            'inter_company_status' => null,
            'inter_company_warning' => null,
        ];

        $order->newQueryWithoutScopes()->where('id', $order->id)->update($attributes);
        $order->forceFill($attributes);
    }

    /**
     * Replicate Company A's Sales Order into Company B as a Draft Purchase Order.
     */
    private function replicateSalesOrderToPurchaseOrder(
        SalesOrder $salesOrder,
        ?Company $sourceCompany,
        Company $targetCompany
    ): PurchaseOrder {
        $tenantId = (int) $salesOrder->tenant_id;
        $targetBranch = $this->resolveDefaultBranch($targetCompany->id);

        return $this->runInCompanyContext($targetCompany, $targetBranch, function () use (
            $salesOrder,
            $sourceCompany,
            $targetCompany,
            $targetBranch,
            $tenantId
        ): PurchaseOrder {
            self::$isReplicating = true;

            try {
                return DB::transaction(function () use (
                    $salesOrder,
                    $sourceCompany,
                    $targetCompany,
                    $targetBranch,
                    $tenantId
                ): PurchaseOrder {
                    $vendor = $this->findOrCreateCounterpartyVendor($tenantId, $sourceCompany, $targetCompany, $targetBranch);
                    $warehouse = $this->resolveCompanyWarehouse($tenantId, $targetCompany->id);

                    $isInclusive = ($salesOrder->effective_tax_mode === 'inclusive');
                    $taxType = $this->normalizeOrderTaxType($salesOrder->tax_type);
                    $discountType = $this->normalizeOrderDiscountType($salesOrder->discount_type);

                    $itemsPayload = [];
                    $unmatchedNames = [];
                    foreach ($salesOrder->items as $item) {
                        $taxRate = ($taxType === 'item_wise_tax') ? (float) ($item->tax_rate ?? 0) : 0.0;
                        $unitBase = (float) ($item->unit_price ?? 0);
                        $discBase = ($discountType === 'item_wise') ? (float) ($item->discount ?? 0) : 0.0;

                        if ($isInclusive && $taxRate > 0) {
                            $factor = 1 + ($taxRate / 100);
                            $unitBase = round($unitBase / $factor, 4);
                            $discBase = round($discBase / $factor, 4);
                        }

                        $targetProductId = $item->product_id
                            ? $this->resolveProductForCompany($tenantId, $targetCompany->id, $targetBranch?->id, $this->sourceProduct($item))
                            : null;
                        $sourceName = $this->sourceLineName($item);
                        $unmatched = $item->product_id && $targetProductId === null;
                        if ($unmatched) {
                            $unmatchedNames[] = $sourceName;
                        }
                        // No description -> show the product name the sending company used. A line left without a product always names it.
                        $description = $unmatched
                            ? ($item->description ? "{$sourceName} - {$item->description}" : $sourceName)
                            : ($item->description ?: $sourceName);

                        $itemsPayload[] = [
                            'line_type' => $targetProductId ? 'stock' : 'expense',
                            'product_id' => $targetProductId,
                            'description' => $description,
                            'warehouse_id' => $warehouse?->id,
                            'quantity' => (float) $item->quantity,
                            'rate' => convert_from_base($unitBase),
                            'discount_amount' => convert_from_base($discBase),
                            'tax_percent' => $taxRate,
                        ];
                    }

                    $orderDiscountBase = ($discountType === 'order_wise') ? (float) ($salesOrder->discount ?? 0) : 0.0;
                    if ($isInclusive && $discountType === 'order_wise' && $taxType === 'order_wise_tax' && (float) ($salesOrder->order_tax_rate ?? 0) > 0) {
                        $orderDiscountBase = round($orderDiscountBase / (1 + ((float) $salesOrder->order_tax_rate / 100)), 4);
                    }

                    $productWarning = $this->productWarning($unmatchedNames);
                    $sourceName = $sourceCompany?->company_name ?: 'Sister Company';
                    $poNotes = trim(implode("\n", array_filter([
                        "Auto-generated from Inter-Company Sales Order {$salesOrder->sales_order_number} ({$sourceName}). Held for approval.",
                        $salesOrder->notes ? strip_tags((string) $salesOrder->notes) : null,
                    ])));

                    $poPayload = [
                        'company_id' => $targetCompany->id,
                        'branch_id' => $targetBranch?->id,
                        'vendor_id' => $vendor->id,
                        'location' => $warehouse?->name,
                        'reference' => $salesOrder->sales_order_number,
                        'date' => $salesOrder->order_date?->toDateString() ?? now()->toDateString(),
                        'delivery_date' => $salesOrder->shipment_date?->toDateString(),
                        'payment_terms' => $salesOrder->payment_terms,
                        'discount_type' => $discountType,
                        'discount_amount' => convert_from_base($orderDiscountBase),
                        'tax_type' => $taxType,
                        'tax_amount' => convert_from_base((float) ($salesOrder->tax ?? 0)),
                        'freight_terms' => $this->toPurchaseFreightTerms($salesOrder->freight_terms),
                        'freight_amount' => convert_from_base((float) ($salesOrder->freight_amount ?? 0)),
                        'notes' => $poNotes,
                        'items' => $itemsPayload,
                        'skip_inter_company_replication' => true,
                    ];

                    /** @var PurchaseOrderService $poService */
                    $poService = app(PurchaseOrderService::class);
                    $po = $poService->storeOrder($poPayload, $tenantId);

                    $po->update([
                        'status' => 'Draft',
                        'is_inter_company' => true,
                        'inter_company_direction' => 'incoming',
                        'inter_company_source_type' => 'sales_order',
                        'inter_company_source_id' => $salesOrder->id,
                        'inter_company_target_company_id' => $sourceCompany?->id,
                        'inter_company_target_company_name' => $sourceName,
                        'inter_company_linked_order_id' => $salesOrder->id,
                        'inter_company_linked_order_number' => $salesOrder->sales_order_number,
                        'inter_company_status' => 'synced',
                        'inter_company_warning' => $productWarning,
                    ]);

                    SalesOrder::withoutGlobalScopes()
                        ->where('id', $salesOrder->id)
                        ->update([
                            'is_inter_company' => true,
                            'inter_company_direction' => 'outgoing',
                            'inter_company_target_company_id' => $targetCompany->id,
                            'inter_company_target_company_name' => $targetCompany->company_name,
                            'inter_company_linked_order_id' => $po->id,
                            'inter_company_linked_order_number' => $po->purchase_order_number,
                            'inter_company_status' => 'synced',
                            'inter_company_warning' => null,
                        ]);

                    $salesOrder->forceFill([
                        'is_inter_company' => true,
                        'inter_company_direction' => 'outgoing',
                        'inter_company_target_company_id' => $targetCompany->id,
                        'inter_company_target_company_name' => $targetCompany->company_name,
                        'inter_company_linked_order_id' => $po->id,
                        'inter_company_linked_order_number' => $po->purchase_order_number,
                        'inter_company_status' => 'synced',
                        'inter_company_warning' => null,
                    ]);

                    PurchaseNotificationService::notifyOrderCreated($po);

                    return $po->fresh(['items', 'vendor']);
                });
            } finally {
                self::$isReplicating = false;
            }
        });
    }

    /**
     * Replicate Company A's Purchase Order into Company B as a Draft Sales Order.
     */
    private function replicatePurchaseOrderToSalesOrder(
        PurchaseOrder $purchaseOrder,
        ?Company $sourceCompany,
        Company $targetCompany
    ): SalesOrder {
        $tenantId = (int) $purchaseOrder->tenant_id;
        $targetBranch = $this->resolveDefaultBranch($targetCompany->id);

        return $this->runInCompanyContext($targetCompany, $targetBranch, function () use (
            $purchaseOrder,
            $sourceCompany,
            $targetCompany,
            $targetBranch,
            $tenantId
        ): SalesOrder {
            self::$isReplicating = true;

            try {
                return DB::transaction(function () use (
                    $purchaseOrder,
                    $sourceCompany,
                    $targetCompany,
                    $targetBranch,
                    $tenantId
                ): SalesOrder {
                    $customer = $this->findOrCreateCounterpartyCustomer($tenantId, $sourceCompany, $targetCompany, $targetBranch);
                    $warehouse = $this->resolveCompanyWarehouse($tenantId, $targetCompany->id);

                    $taxType = $this->normalizeOrderTaxType($purchaseOrder->tax_type);
                    $discountType = $this->normalizeOrderDiscountType($purchaseOrder->discount_type);

                    $itemsPayload = [];
                    $unmatchedNames = [];
                    foreach ($purchaseOrder->items as $item) {
                        $targetProductId = $item->product_id
                            ? $this->resolveProductForCompany($tenantId, $targetCompany->id, $targetBranch?->id, $this->sourceProduct($item))
                            : null;
                        $itemName = $this->sourceLineName($item) ?: 'Item';
                        $unmatched = $item->product_id && $targetProductId === null;
                        if ($unmatched) {
                            $unmatchedNames[] = $itemName;
                        }
                        // No description -> show the product name the sending company used. A line left without a product always names it.
                        $description = $unmatched
                            ? ($item->description ? "{$itemName} - {$item->description}" : $itemName)
                            : ($item->description ?: $itemName);

                        $itemsPayload[] = [
                            'product_id' => $targetProductId,
                            'warehouse_id' => $warehouse?->id,
                            'item_name' => $itemName,
                            'description' => $description,
                            'quantity' => max(1, (int) round((float) $item->quantity)),
                            'unit_price' => convert_from_base((float) ($item->rate ?? 0)),
                            'tax_rate' => ($taxType === 'item_wise_tax') ? (float) ($item->tax_percent ?? 0) : 0.0,
                            'discount' => ($discountType === 'item_wise') ? convert_from_base((float) ($item->discount_amount ?? 0)) : 0.0,
                        ];
                    }

                    $orderTaxRate = 0.0;
                    if ($taxType === 'order_wise_tax') {
                        $taxableBase = max(0.0, (float) ($purchaseOrder->subtotal ?? 0) - (float) ($purchaseOrder->discount_amount ?? 0));
                        if ($taxableBase > 0 && (float) ($purchaseOrder->tax_amount ?? 0) > 0) {
                            $orderTaxRate = round(((float) $purchaseOrder->tax_amount / $taxableBase) * 100, 4);
                        }
                    }

                    $productWarning = $this->productWarning($unmatchedNames);
                    $sourceName = $sourceCompany?->company_name ?: 'Sister Company';
                    $soNotes = trim(implode("\n", array_filter([
                        "Auto-generated from Inter-Company Purchase Order {$purchaseOrder->purchase_order_number} ({$sourceName}). Held for approval.",
                        $purchaseOrder->notes ? strip_tags((string) $purchaseOrder->notes) : null,
                    ])));

                    $soData = [
                        'tenant_id' => $tenantId,
                        'company_id' => $targetCompany->id,
                        'branch_id' => $targetBranch?->id,
                        'customer_id' => $customer->id,
                        'order_date' => $purchaseOrder->date?->toDateString() ?? now()->toDateString(),
                        'shipment_date' => $purchaseOrder->delivery_date?->toDateString(),
                        'status' => 'Draft',
                        'billing_address' => $customer->billing_address,
                        'shipping_address' => $customer->shipping_address,
                        'payment_terms' => $purchaseOrder->payment_terms ?? null,
                        'discount_type' => $discountType,
                        'discount' => ($discountType === 'order_wise') ? convert_from_base((float) ($purchaseOrder->discount_amount ?? 0)) : 0,
                        'tax_mode' => 'exclusive',
                        'tax_type' => $taxType,
                        'order_tax_rate' => $orderTaxRate,
                        'freight_terms' => $this->toSalesFreightTerms($purchaseOrder->freight_terms),
                        'freight_amount' => convert_from_base((float) ($purchaseOrder->freight_amount ?? 0)),
                        'notes' => $soNotes,
                        'skip_inter_company_replication' => true,
                    ];

                    /** @var SalesOrderService $soService */
                    $soService = app(SalesOrderService::class);
                    $so = $soService->create($soData, $itemsPayload);

                    $so->update([
                        'status' => 'Draft',
                        'is_inter_company' => true,
                        'inter_company_direction' => 'incoming',
                        'inter_company_source_type' => 'purchase_order',
                        'inter_company_source_id' => $purchaseOrder->id,
                        'inter_company_target_company_id' => $sourceCompany?->id,
                        'inter_company_target_company_name' => $sourceName,
                        'inter_company_linked_order_id' => $purchaseOrder->id,
                        'inter_company_linked_order_number' => $purchaseOrder->purchase_order_number,
                        'inter_company_status' => 'synced',
                        'inter_company_warning' => $productWarning,
                    ]);

                    PurchaseOrder::withoutGlobalScopes()
                        ->where('id', $purchaseOrder->id)
                        ->update([
                            'is_inter_company' => true,
                            'inter_company_direction' => 'outgoing',
                            'inter_company_target_company_id' => $targetCompany->id,
                            'inter_company_target_company_name' => $targetCompany->company_name,
                            'inter_company_linked_order_id' => $so->id,
                            'inter_company_linked_order_number' => $so->sales_order_number,
                            'inter_company_status' => 'synced',
                            'inter_company_warning' => null,
                        ]);

                    $purchaseOrder->forceFill([
                        'is_inter_company' => true,
                        'inter_company_direction' => 'outgoing',
                        'inter_company_target_company_id' => $targetCompany->id,
                        'inter_company_target_company_name' => $targetCompany->company_name,
                        'inter_company_linked_order_id' => $so->id,
                        'inter_company_linked_order_number' => $so->sales_order_number,
                        'inter_company_status' => 'synced',
                        'inter_company_warning' => null,
                    ]);

                    SalesNotificationService::notifyOrderCreated($so);

                    return $so->fresh(['items', 'customer']);
                });
            } finally {
                self::$isReplicating = false;
            }
        });
    }

    private function markOrderCompanyNotFound(SalesOrder|PurchaseOrder $order, string $targetLabel, string $warning): void
    {
        $attributes = [
            'is_inter_company' => true,
            'inter_company_direction' => 'outgoing',
            'inter_company_target_company_id' => null,
            'inter_company_target_company_name' => $targetLabel,
            'inter_company_linked_order_id' => null,
            'inter_company_linked_order_number' => null,
            'inter_company_status' => 'company_not_found',
            'inter_company_warning' => $warning,
        ];

        $order->newQueryWithoutScopes()
            ->where('id', $order->id)
            ->update($attributes);

        $order->forceFill($attributes);
    }

    private function resolveSourceCompany(int $tenantId, ?int $companyId): ?Company
    {
        $id = $companyId ?: company_id() ?: current_company_id();
        if ($id) {
            $company = Company::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereNull('deleted_at')
                ->find($id);
            if ($company !== null) {
                return $company;
            }
        }

        return Company::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->first();
    }

    private function resolveTargetBranch(int $companyId, ?int $requestedBranchId = null): ?Branch
    {
        if ($requestedBranchId) {
            $explicit = Branch::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->find($requestedBranchId);
            if ($explicit) {
                return $explicit;
            }
        }

        return $this->resolveDefaultBranch($companyId);
    }

    private function resolveBranchWarehouse(int $tenantId, int $companyId, ?int $branchId = null): ?Warehouse
    {
        if ($branchId) {
            $branchWh = Warehouse::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('company_id', $companyId)
                ->where('branch_id', $branchId)
                ->orderByDesc('is_default')
                ->orderBy('id')
                ->first();
            if ($branchWh) {
                return $branchWh;
            }
        }

        return $this->resolveCompanyWarehouse($tenantId, $companyId);
    }

    private function resolveDefaultBranch(int $companyId): ?Branch
    {
        return Branch::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->first();
    }

    private function resolveCompanyWarehouse(int $tenantId, int $companyId): ?Warehouse
    {
        return Warehouse::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where(fn ($q) => $q->where('company_id', $companyId)->orWhereNull('company_id'))
            ->orderByRaw('CASE WHEN company_id = ? THEN 0 ELSE 1 END', [$companyId])
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->first();
    }

    /**
     * The product of the target company (in the target branch, where the new order lands) that matches the sender's product:
     * the same product when it is shared, else the same SKU, else the same name (ignoring case and spacing).
     * Returns null when there is none. It never falls back to the sender's own product: that one belongs to another
     * company / branch, which the target company cannot see.
     */
    private function resolveProductForCompany(int $tenantId, int $companyId, ?int $branchId, ?Product $sourceProduct): ?int
    {
        if (! $sourceProduct) {
            return null;
        }

        $name = mb_strtolower(trim((string) $sourceProduct->name));
        $candidates = Product::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->where(fn ($q) => $q->where('status', 'active')->orWhereNull('status'))
            ->where(fn ($q) => $q->where('company_id', $companyId)->orWhereNull('company_id'))
            ->when($branchId, fn ($q) => $q->where(fn ($b) => $b->where('branch_id', $branchId)->orWhereNull('branch_id')))
            ->where(function ($q) use ($sourceProduct, $name) {
                $q->where('id', $sourceProduct->id);
                if (! empty($sourceProduct->sku)) {
                    $q->orWhere('sku', $sourceProduct->sku);
                }
                if ($name !== '') {
                    $q->orWhereRaw('LOWER(TRIM(name)) = ?', [$name]);
                }
            })
            ->orderBy('id')
            ->get();

        $match = $candidates->firstWhere('id', $sourceProduct->id)
            ?? (! empty($sourceProduct->sku) ? $candidates->firstWhere('sku', $sourceProduct->sku) : null)
            ?? $candidates->first(fn ($p) => mb_strtolower(trim((string) $p->name)) === $name);

        return $match?->id;
    }

    private function findOrCreateCounterpartyVendor(
        int $tenantId,
        ?Company $sourceCompany,
        Company $targetCompany,
        ?Branch $targetBranch
    ): Vendor {
        $sourceId = $sourceCompany?->id;
        $sourceName = trim((string) ($sourceCompany?->company_name ?: 'Sister Company'));

        $existing = Vendor::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('company_id', $targetCompany->id)
            ->where(function ($q) use ($sourceId, $sourceName) {
                if ($sourceId) {
                    $q->where('self_company_id', $sourceId);
                }
                $q->orWhere(function ($sub) use ($sourceName) {
                    $sub->where('is_self_company', true)
                        ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($sourceName)]);
                });
            })
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $candidateName = $sourceName;
        $suffix = 1;
        while (Vendor::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('company_id', $targetCompany->id)
            ->when($targetBranch, fn ($q) => $q->where('branch_id', $targetBranch->id), fn ($q) => $q->whereNull('branch_id'))
            ->where('name', $candidateName)
            ->exists()) {
            $candidateName = "{$sourceName} (Internal" . ($suffix > 1 ? " {$suffix}" : '') . ')';
            $suffix++;
        }

        $latestCode = Vendor::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('code', 'like', 'VEND-%')
            ->orderByDesc('id')
            ->value('code');
        $counter = $latestCode ? ((int) str_replace('VEND-', '', (string) $latestCode)) + 1 : 1;
        $code = 'VEND-' . str_pad((string) $counter, 4, '0', STR_PAD_LEFT);
        while (Vendor::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('code', $code)->exists()) {
            $counter++;
            $code = 'VEND-' . str_pad((string) $counter, 4, '0', STR_PAD_LEFT);
        }

        $digitsPhone = preg_replace('/[^0-9]/', '', (string) ($sourceCompany?->phone ?? ''));

        return Vendor::create([
            'tenant_id' => $tenantId,
            'company_id' => $targetCompany->id,
            'branch_id' => $targetBranch?->id,
            'name' => $candidateName,
            'company_name' => $sourceCompany?->legal_name ?: $sourceName,
            'code' => $code,
            'email' => $sourceCompany?->email ?: null,
            'phone' => $digitsPhone !== '' ? substr($digitsPhone, 0, 20) : null,
            'gstin' => $sourceCompany?->gst_number ?: null,
            'pan' => $sourceCompany?->pan_number ?: null,
            'address' => $sourceCompany?->address ?: null,
            'billing_address' => $sourceCompany?->address ?: null,
            'shipping_address' => $sourceCompany?->address ?: null,
            'status' => 'active',
            'is_self_company' => true,
            'self_company_id' => $sourceId,
        ]);
    }

    private function findOrCreateCounterpartyCustomer(
        int $tenantId,
        ?Company $sourceCompany,
        Company $targetCompany,
        ?Branch $targetBranch
    ): Customer {
        $sourceId = $sourceCompany?->id;
        $sourceName = trim((string) ($sourceCompany?->company_name ?: 'Sister Company'));

        $existing = Customer::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('company_id', $targetCompany->id)
            ->where(function ($q) use ($sourceId, $sourceName) {
                if ($sourceId) {
                    $q->where('self_company_id', $sourceId);
                }
                $q->orWhere(function ($sub) use ($sourceName) {
                    $sub->where('is_self_company', true)
                        ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($sourceName)]);
                });
            })
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $digitsPhone = preg_replace('/[^0-9]/', '', (string) ($sourceCompany?->phone ?? ''));
        $fallbackEmail = 'intercompany-' . ($sourceId ?: 'party') . '@internal.local';
        $ownerFallback = auth()->id() ?? User::withoutGlobalScopes()->where('tenant_id', $tenantId)->value('id') ?? 1;

        $customer = Customer::create([
            'tenant_id' => $tenantId,
            'company_id' => $targetCompany->id,
            'branch_id' => $targetBranch?->id,
            'name' => $sourceName,
            'company_name' => $sourceCompany?->legal_name ?: $sourceName,
            'email' => $sourceCompany?->email ?: $fallbackEmail,
            'phone' => $digitsPhone !== '' ? substr($digitsPhone, 0, 20) : null,
            'gstin' => $sourceCompany?->gst_number ?: null,
            'billing_address' => $sourceCompany?->address ?: null,
            'shipping_address' => $sourceCompany?->address ?: null,
            'status' => 'active',
            'is_self_company' => true,
            'self_company_id' => $sourceId,
        ]);

        return $customer;
    }

    /**
     * Temporarily switch CompanyContext & BranchContext to the target company,
     * execute callback, and restore the original contexts cleanly.
     */
    private function runInCompanyContext(Company $targetCompany, ?Branch $targetBranch, callable $callback): mixed
    {
        $companyContext = app(CompanyContext::class);
        $companying = app(Companying::class);
        $branchContext = app(BranchContext::class);
        $branching = app(Branching::class);

        $prevCompany = $companyContext->company();
        $prevCompanying = $companying->company();
        $prevBranch = $branchContext->branch();
        $prevBranching = $branching->branch();

        $companyContext->set($targetCompany);
        $companying->set($targetCompany);
        $branchContext->set($targetBranch);
        $branching->set($targetBranch);

        try {
            return $callback();
        } finally {
            $companyContext->set($prevCompany);
            $companying->set($prevCompanying);
            $branchContext->set($prevBranch);
            $branching->set($prevBranching);
        }
    }

    /**
     * Map of self-company Customer IDs -> target company & branches for Target Branch selector.
     *
     * @return array<int, array{company_id: int, company_name: string, branches: list<array{id: int, name: string, code: string}>}>
     */
    public function selfCompanyBranchesForCustomers(int $tenantId): array
    {
        $customers = Customer::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('is_self_company', true)
            ->get();

        return $this->buildSelfCompanyBranchesMap($tenantId, $customers);
    }

    /**
     * Map of self-company Vendor IDs -> target company & branches for Target Branch selector.
     *
     * @return array<int, array{company_id: int, company_name: string, branches: list<array{id: int, name: string, code: string}>}>
     */
    public function selfCompanyBranchesForVendors(int $tenantId): array
    {
        $vendors = Vendor::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('is_self_company', true)
            ->get();

        return $this->buildSelfCompanyBranchesMap($tenantId, $vendors);
    }

    public function validateTargetBranchRequired(?object $party, ?int $targetBranchId): ?string
    {
        if (! $party || ! ($party->is_self_company ?? false)) {
            return null;
        }

        $resolution = $this->resolvePartyStatus($party);
        $targetCompany = $resolution['company'];
        if (! $targetCompany) {
            return null;
        }

        $branches = Branch::withoutGlobalScopes()
            ->where('company_id', $targetCompany->id)
            ->pluck('id');

        if ($branches->isEmpty()) {
            return null;
        }

        if (! $targetBranchId || ! $branches->contains($targetBranchId)) {
            return "Target Branch is required for self-company '{$targetCompany->company_name}'.";
        }

        return null;
    }

    public function pendingDispatchInvoices(int $tenantId, ?int $companyId = null): Collection
    {
        return Invoice::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
            ->where('is_inter_company', true)
            ->where('inter_company_status', 'pending_dispatch')
            ->where('status', '!=', 'Cancelled')
            ->with(['company:id,company_name', 'branch:id,name', 'customer:id,name'])
            ->latest('id')
            ->get();
    }

    private function buildSelfCompanyBranchesMap(int $tenantId, iterable $parties): array
    {
        $companies = $this->tenantCompanies($tenantId);
        $branchesByCompany = Branch::withoutGlobalScopes()
            ->whereIn('company_id', $companies->pluck('id'))
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get(['id', 'company_id', 'name', 'code'])
            ->groupBy('company_id');

        $map = [];
        foreach ($parties as $party) {
            $res = $this->resolvePartyStatus($party, $companies);
            $company = $res['company'];
            if (! $company) {
                continue;
            }
            $branches = $branchesByCompany->get($company->id, collect());
            if ($branches->isEmpty()) {
                continue;
            }
            $map[(int) $party->id] = [
                'company_id' => (int) $company->id,
                'company_name' => $company->company_name,
                'branches' => $branches->map(fn ($b) => [
                    'id' => (int) $b->id,
                    'name' => $b->name,
                    'code' => $b->code ?? '',
                ])->values()->all(),
            ];
        }

        return $map;
    }

    private function normalizeOrderDiscountType(?string $type): string
    {
        return match ($type) {
            'item_wise', 'order_wise', 'without_discount' => $type,
            'percentage' => 'item_wise',
            'fixed' => 'order_wise',
            default => 'without_discount',
        };
    }

    private function normalizeOrderTaxType(?string $type): string
    {
        return match ($type) {
            'without_tax', 'item_wise_tax', 'order_wise_tax' => $type,
            'exclusive', 'inclusive' => 'item_wise_tax',
            default => 'without_tax',
        };
    }

    private function toPurchaseFreightTerms(?string $salesFreight): string
    {
        return match ($salesFreight) {
            'To Be Billed' => 'to_be_billed',
            'Prepaid' => 'prepaid',
            'Customer Pickup' => 'customer_pickup',
            default => 'to_pay',
        };
    }

    private function toSalesFreightTerms(?string $purchaseFreight): string
    {
        return match ($purchaseFreight) {
            'to_be_billed' => 'To Be Billed',
            'prepaid' => 'Prepaid',
            'customer_pickup' => 'Customer Pickup',
            default => 'To Pay',
        };
    }

    private function normalizeText(?string $value): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/', ' ', (string) $value)));
    }

    private function normalizeTaxId(?string $value): string
    {
        return strtoupper((string) preg_replace('/[^0-9A-Za-z]/', '', (string) $value));
    }
}
