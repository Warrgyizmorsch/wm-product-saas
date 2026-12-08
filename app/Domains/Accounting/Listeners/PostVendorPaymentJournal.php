<?php

namespace App\Domains\Accounting\Listeners;

use App\Domains\Accounting\Models\Journal;
use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Accounting\Repositories\ChartOfAccountRepositoryInterface;
use App\Domains\Accounting\Services\JournalService;
use App\Domains\Accounting\Services\PostingFailureRecorder;
use App\Domains\Accounting\Services\SystemAccountService;
use App\Domains\Accounting\Support\SystemAccount;
use App\Domains\Purchase\Events\VendorPaymentRecorded;
use Illuminate\Support\Facades\Log;

class PostVendorPaymentJournal
{
    public function __construct(
        private readonly JournalService $journals,
        private readonly ChartOfAccountRepositoryInterface $accounts,
        private readonly SystemAccountService $systemAccounts,
        private readonly PostingFailureRecorder $failures,
    ) {
    }

    public function handle(VendorPaymentRecorded $event): void
    {
        $payment = $event->payment;

        if ($this->journals->activePosting((int) $payment->tenant_id, 'vendor_payment', $payment->id) !== null) {
            return;
        }

        try {
            // The bank/cash ledger the money actually left from; older payments
            // without one fall back to 1010 Cash / 1020 Bank Account as before.
            if ($payment->bank_account_id) {
                $paymentAccount = \App\Domains\Accounting\Models\ChartOfAccount::withoutGlobalScope('tenant')->where('tenant_id', $payment->tenant_id)->whereKey($payment->bank_account_id)->first();
            } else {
                $bankKey = $payment->payment_method === 'Cash' ? SystemAccount::CASH : SystemAccount::BANK;
                $paymentAccount = $this->systemAccounts->get($bankKey, $payment->tenant_id);
            }

            $isAdvance = $payment->payment_type === 'Advance';
            $isOpeningBalance = $payment->payment_type === 'Opening Balance';
            $debitKey = $isAdvance ? SystemAccount::ADVANCE_TO_SUPPLIERS : SystemAccount::AP;
            $debitAccount = $this->systemAccounts->get($debitKey, $payment->tenant_id);

            if (!$paymentAccount || !$debitAccount) {
                $message = 'Missing chart of accounts (Bank/Cash/Accounts Payable/Advance to Suppliers), skipping auto-post';
                Log::warning("PostVendorPaymentJournal: {$message}", [
                    'payment_id' => $payment->id,
                    'tenant_id' => $payment->tenant_id,
                ]);
                $this->failures->record($payment->tenant_id, VendorPaymentRecorded::class, $payment, $message);
                return;
            }

            $vendorName = $payment->vendor?->name ?? ('Vendor #' . $payment->vendor_id);
            $memo = $isAdvance
                ? "Advance Payment to Vendor {$vendorName} ({$payment->payment_number})"
                : ($isOpeningBalance
                    ? "Vendor Payment {$payment->payment_number} for Opening Balance"
                    : "Vendor Payment {$payment->payment_number} for Bill");

            $lineDescription = $isAdvance
                ? "Advance to Vendor ({$vendorName})"
                : ($isOpeningBalance
                    ? "Opening Balance settled ({$vendorName})"
                    : "Accounts Payable settled ({$vendorName})");

            // A bill credited to another payable ledger (VCI: transporter freight on Freight payable, tracker item 21) is settled
            // on that same ledger: one debit line per ledger, the rest stays on Trade payables.
            $allocations = ($isAdvance || $isOpeningBalance) ? collect() : $payment->allocations()->get();
            $ledgerOfBill = $allocations->isEmpty() ? collect() : \App\Domains\Purchase\Models\VendorBill::withoutGlobalScopes()
                ->whereIn('id', $allocations->pluck('vendor_bill_id'))->pluck('payable_account_id', 'id');
            $otherLedgerAmounts = []; // ledger id => amount
            foreach ($allocations as $a) {
                $ledgerId = (int) ($ledgerOfBill[$a->vendor_bill_id] ?? 0);
                if ($ledgerId && $ledgerId !== (int) $debitAccount->id) {
                    $otherLedgerAmounts[$ledgerId] = ($otherLedgerAmounts[$ledgerId] ?? 0.0) + (float) $a->allocated_amount;
                }
            }
            $mainAmount = round((float) $payment->amount - array_sum($otherLedgerAmounts), 2);

            $journalLines = [];
            if ($mainAmount > 0 || empty($otherLedgerAmounts)) {
                $journalLines[] = [
                    'chart_of_account_id' => $debitAccount->id,
                    'debit' => empty($otherLedgerAmounts) ? (float) $payment->amount : $mainAmount,
                    'description' => $lineDescription,
                    'party_type' => JournalEntry::PARTY_VENDOR,
                    'party_id' => $payment->vendor_id,
                ];
            }
            foreach ($otherLedgerAmounts as $ledgerId => $amount) {
                $journalLines[] = [
                    'chart_of_account_id' => $ledgerId,
                    'debit' => round($amount, 2),
                    'description' => $lineDescription,
                    'party_type' => JournalEntry::PARTY_VENDOR,
                    'party_id' => $payment->vendor_id,
                ];
            }
            $journalLines[] = [
                'chart_of_account_id' => $paymentAccount->id,
                'credit' => (float) $payment->amount,
                'description' => "Paid via {$payment->payment_method}" . ($payment->reference_number ? " Ref: {$payment->reference_number}" : ''),
            ];

            $this->journals->postOnce($journalLines, [
                'tenant_id' => $payment->tenant_id,
                'company_id' => $payment->company_id,
                'branch_id' => $payment->branch_id,
                'journal_date' => $payment->payment_date,
                'source' => Journal::SOURCE_PURCHASE,
                'reference_type' => 'vendor_payment',
                'reference_id' => $payment->id,
                'memo' => $memo,
                // Agst Ref each bill it pays (or the vendor's opening due); the
                // rest stays On Account. Advances post to 1410, outside the register.
                'bill_allocations' => $isOpeningBalance
                    ? [\App\Domains\Accounting\Services\BillWise\BillAllocationService::againstRef('payable', 'vendor_opening_balance', (int) $payment->vendor_id)]
                    : $allocations
                        ->map(function ($a) use ($ledgerOfBill, $debitAccount) {
                            // the hint names the ledger line it settles, so each bill is found on its own ledger
                            return \App\Domains\Accounting\Services\BillWise\BillAllocationService::againstRef('payable', 'vendor_bill', (int) $a->vendor_bill_id, (float) $a->allocated_amount)
                                + ['account_id' => (int) (($ledgerOfBill[$a->vendor_bill_id] ?? 0) ?: $debitAccount->id)];
                        })
                        ->values()->all(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('PostVendorPaymentJournal: failed to auto-post journal', [
                'payment_id' => $payment->id,
                'error' => $e->getMessage(),
            ]);
            $this->failures->record($payment->tenant_id, VendorPaymentRecorded::class, $payment, $e->getMessage());
        }
    }
}
