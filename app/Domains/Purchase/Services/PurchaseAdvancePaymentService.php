<?php

namespace App\Domains\Purchase\Services;

use App\Domains\Purchase\Models\PurchaseAdvancePayment;
use App\Domains\Purchase\Repositories\PurchaseAdvancePaymentRepository;
use App\Domains\Accounting\Services\JournalService;
use App\Domains\Accounting\Repositories\ChartOfAccountRepositoryInterface;
use App\Domains\Accounting\Models\Journal;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;

class PurchaseAdvancePaymentService
{
    public function __construct(
        protected PurchaseAdvancePaymentRepository $advanceRepo,
        protected JournalService $journalService,
        protected ChartOfAccountRepositoryInterface $accountRepo
    ) {
    }

    public function recordAdvancePayment(array $validated, int $tenantId): PurchaseAdvancePayment
    {
        return DB::transaction(function () use ($validated, $tenantId) {
            $advanceNumber = $this->advanceRepo->getNextAdvanceNumber($tenantId);

            $baseAmount = convert_to_base((float) $validated['amount']);

            $advance = $this->advanceRepo->create([
                'tenant_id' => $tenantId,
                'payment_number' => $advanceNumber,
                'payment_date' => $validated['payment_date'],
                'vendor_id' => $validated['vendor_id'],
                'purchase_order_id' => $validated['purchase_order_id'] ?? null,
                'amount' => $baseAmount,
                'payment_method' => $validated['payment_method'],
                'bank_account_id' => $validated['bank_account_id'] ?? null,
                'reference_number' => $validated['reference_number'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'status' => 'Posted',
                'created_by' => auth()->id() ?: 1,
            ]);

            \App\Domains\Purchase\Models\VendorPayment::updateOrCreate(
                [
                    'tenant_id' => $tenantId,
                    'payment_number' => $advanceNumber,
                ],
                [
                    'company_id' => $advance->company_id,
                    'branch_id' => $advance->branch_id,
                    'vendor_id' => $advance->vendor_id,
                    'purchase_order_id' => $advance->purchase_order_id,
                    'payment_type' => 'Advance',
                    'payment_method' => $advance->payment_method,
                    'bank_account_id' => $advance->bank_account_id,
                    'payment_date' => $advance->payment_date,
                    'amount' => $advance->amount,
                    'reference_number' => $advance->reference_number,
                    'status' => 'Posted',
                    'notes' => $advance->notes,
                    'created_by' => $advance->created_by,
                ]
            );

            // Post Double-Entry Journal to Accounting Module
            $this->postAccountingJournal($advance, $tenantId);

            return $advance;
        });
    }

    protected function postAccountingJournal(PurchaseAdvancePayment $advance, int $tenantId): void
    {
        try {
            // Find Asset / Cash / Bank account based on user selection or payment method fallback
            if ($advance->bank_account_id) {
                $paymentAccount = \App\Domains\Accounting\Models\ChartOfAccount::withoutGlobalScope('tenant')
                    ->where('tenant_id', $tenantId)
                    ->whereKey($advance->bank_account_id)
                    ->first();
            } else {
                $bankCode = ($advance->payment_method === 'Cash') ? '1010' : '1020';
                $paymentAccount = $this->accountRepo->findByCode($bankCode, $tenantId);
                if (!$paymentAccount) {
                    $paymentAccount = $this->accountRepo->getByType('asset')->first();
                }
            }

            // Find Advance to Vendor / Accounts Payable liability or asset account
            $advanceAccount = $this->accountRepo->findByCode('1400', $tenantId)
                ?? $this->accountRepo->findByCode('2100', $tenantId)
                ?? $this->accountRepo->getByType('liability')->first()
                ?? $this->accountRepo->getByType('asset')->last();

            if ($paymentAccount && $advanceAccount) {
                $memo = "Vendor Advance Payment {$advance->advance_number}";
                if ($advance->purchaseOrder) {
                    $memo .= " for PO {$advance->purchaseOrder->purchase_order_number}";
                }

                $lines = [
                    [
                        'chart_of_account_id' => $advanceAccount->id,
                        'party_type' => \App\Domains\Accounting\Models\JournalEntry::PARTY_VENDOR,
                        'party_id' => $advance->vendor_id,
                        'debit' => (float) $advance->amount,
                        'description' => "Advance to Vendor (" . ($advance->vendor?->name ?? 'Vendor #' . $advance->vendor_id) . ")",
                    ],
                    [
                        'chart_of_account_id' => $paymentAccount->id,
                        'credit' => (float) $advance->amount,
                        'description' => "Paid via {$advance->payment_method}" . ($advance->reference_number ? " Ref: {$advance->reference_number}" : ""),
                    ],
                ];

                $this->journalService->post($lines, [
                    'tenant_id' => $tenantId,
                    'journal_date' => $advance->payment_date,
                    'source' => Journal::SOURCE_PURCHASE,
                    'reference_type' => 'vendor_advance_payment',
                    'reference_id' => $advance->id,
                    'memo' => $memo,
                    'posted_by' => auth()->id(),
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('PurchaseAdvancePaymentService: Failed to auto-post accounting journal', [
                'advance_id' => $advance->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function updateAdvancePayment(PurchaseAdvancePayment $advance, array $validated): PurchaseAdvancePayment
    {
        return DB::transaction(function () use ($advance, $validated) {
            $lockedAdvance = PurchaseAdvancePayment::where('id', $advance->id)
                ->lockForUpdate()
                ->firstOrFail();

            $tenantId = (int) $lockedAdvance->tenant_id;

            $vendorPayment = \App\Domains\Purchase\Models\VendorPayment::where('tenant_id', $tenantId)
                ->where('payment_number', $lockedAdvance->payment_number)
                ->with('allocations')
                ->first();

            $hasAllocations = $vendorPayment && $vendorPayment->allocations->isNotEmpty();
            $newAmount = isset($validated['amount'])
                ? convert_to_base((float) $validated['amount'])
                : (float) $lockedAdvance->amount;
            $amountChanged = abs($newAmount - (float) $lockedAdvance->amount) > 0.0001;

            if ($hasAllocations && $amountChanged) {
                throw new \InvalidArgumentException('Cannot change the amount of an advance payment that has already been allocated to bills.');
            }

            $updateData = [
                'payment_date' => $validated['payment_date'] ?? $lockedAdvance->payment_date,
                'amount' => $newAmount,
                'payment_method' => $validated['payment_method'] ?? $lockedAdvance->payment_method,
                'bank_account_id' => array_key_exists('bank_account_id', $validated) ? $validated['bank_account_id'] : $lockedAdvance->bank_account_id,
                'reference_number' => array_key_exists('reference_number', $validated) ? $validated['reference_number'] : $lockedAdvance->reference_number,
                'notes' => array_key_exists('notes', $validated) ? $validated['notes'] : $lockedAdvance->notes,
            ];

            $lockedAdvance->update($updateData);

            if ($vendorPayment) {
                $vendorPayment->update($updateData);
            }

            if ($amountChanged) {
                $journals = Journal::where('tenant_id', $tenantId)
                    ->where('reference_type', 'vendor_advance_payment')
                    ->where('reference_id', $lockedAdvance->id)
                    ->where('status', Journal::STATUS_POSTED)
                    ->get();

                foreach ($journals as $journal) {
                    $this->journalService->reverse(
                        $journal->id,
                        "Advance payment {$lockedAdvance->payment_number} updated",
                        auth()->id()
                    );
                }

                $this->postAccountingJournal($lockedAdvance->fresh(), $tenantId);
            }

            return $lockedAdvance->fresh();
        });
    }

    public function deleteAdvancePayment(PurchaseAdvancePayment $advance): void
    {
        DB::transaction(function () use ($advance) {
            $lockedAdvance = PurchaseAdvancePayment::where('id', $advance->id)
                ->lockForUpdate()
                ->firstOrFail();

            $tenantId = (int) $lockedAdvance->tenant_id;

            $vendorPayment = \App\Domains\Purchase\Models\VendorPayment::where('tenant_id', $tenantId)
                ->where('payment_number', $lockedAdvance->payment_number)
                ->with('allocations')
                ->first();

            if ($vendorPayment && $vendorPayment->allocations->isNotEmpty()) {
                throw new \InvalidArgumentException('Cannot delete an advance payment that has already been allocated to bills.');
            }

            $journals = Journal::where('tenant_id', $tenantId)
                ->where('reference_type', 'vendor_advance_payment')
                ->where('reference_id', $lockedAdvance->id)
                ->where('status', Journal::STATUS_POSTED)
                ->get();

            foreach ($journals as $journal) {
                $this->journalService->reverse(
                    $journal->id,
                    "Advance payment {$lockedAdvance->payment_number} deleted",
                    auth()->id()
                );
            }

            if ($vendorPayment) {
                $vendorPayment->delete();
            }

            $lockedAdvance->delete();
        });
    }
}
