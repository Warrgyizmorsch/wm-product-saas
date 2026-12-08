<?php

namespace App\Domains\Accounting\Listeners;

use App\Domains\Accounting\Models\ChartOfAccount;
use App\Domains\Accounting\Models\Journal;
use App\Domains\Accounting\Models\VoucherDetail;
use App\Domains\Accounting\Repositories\ChartOfAccountRepositoryInterface;
use App\Domains\Accounting\Services\AccountResolverService;
use App\Domains\Accounting\Services\JournalService;
use App\Domains\Accounting\Services\PostingFailureRecorder;
use App\Domains\Accounting\Support\VoucherType;
use App\Domains\Purchase\Events\PurchaseReturnApproved;
use App\Domains\Purchase\Models\LandedCostItem;
use App\Domains\Purchase\Models\VendorBill;
use App\Domains\Purchase\Models\VendorBillItem;
use Illuminate\Support\Facades\Log;

class PostPurchaseReturnJournal
{
    public function __construct(
        private readonly JournalService $journals,
        private readonly ChartOfAccountRepositoryInterface $accounts,
        private readonly PostingFailureRecorder $failures,
        private readonly AccountResolverService $accountResolver,
        private readonly \App\Domains\Accounting\Services\SystemAccountService $systemAccounts,
    ) {
    }

    public function handle(PurchaseReturnApproved $event): void
    {
        $return = $event->purchaseReturn;

        if ($this->journals->activePosting((int) ($return->tenant_id ?: tenant_id()), 'purchase_return', $return->id) !== null) {
            return;
        }

        $tenantId = $return->tenant_id ?: (tenant_id() ?? 1);

        try {
            $return->loadMissing('items.product');

            // Chart of Account lookups
            // Trade payables and GST input are found by system key first (VCI renumbered them), then by the old fixed codes
            $accountsPayable = $this->systemAccounts->get(\App\Domains\Accounting\Support\SystemAccount::AP, $tenantId)
                ?? $this->accounts->findByCode('2010', $tenantId);
            $defaultInventory = $this->accountResolver->resolveInventoryAccount(null, $tenantId);
            $inputGst        = $this->accounts->findByCode('1600', $tenantId);
            $inputCgst       = $this->systemAccounts->get(\App\Domains\Accounting\Support\SystemAccount::INPUT_CGST, $tenantId)
                ?? $this->accounts->findByCode('1610', $tenantId)
                ?? $this->accounts->findByCode('1601', $tenantId)
                ?? (ChartOfAccount::where('tenant_id', $tenantId)->where('name', 'like', '%Input CGST%')->first() ?: $inputGst);
            $inputSgst       = $this->systemAccounts->get(\App\Domains\Accounting\Support\SystemAccount::INPUT_SGST, $tenantId)
                ?? $this->accounts->findByCode('1620', $tenantId)
                ?? $this->accounts->findByCode('1602', $tenantId)
                ?? (ChartOfAccount::where('tenant_id', $tenantId)->where('name', 'like', '%Input SGST%')->first() ?: $inputGst);
            $inputIgst       = $this->systemAccounts->get(\App\Domains\Accounting\Support\SystemAccount::INPUT_IGST, $tenantId)
                ?? $this->accounts->findByCode('1630', $tenantId)
                ?? $this->accounts->findByCode('1603', $tenantId)
                ?? (ChartOfAccount::where('tenant_id', $tenantId)->where('name', 'like', '%Input IGST%')->first() ?: $inputGst);

            // A return of goods that never entered stock (rejected at the gate, stock_effect = false) of a tenant with a
            // GR/IR clearing ledger: the goods were never debited to Inventory, so the credit goes to GR/IR (tracker item 21).
            $grir = $return->stock_effect === false ? $this->accountResolver->resolveGrirAccount((int) $tenantId) : null;
            $freightExpense  = $this->accounts->findByCode('5030', $tenantId) ?: $this->accounts->findByCode('5900', $tenantId);

            if (!$accountsPayable || !$defaultInventory) {
                Log::warning('PostPurchaseReturnJournal: missing Chart of Accounts (2010/1200), skipping auto-post', [
                    'purchase_return_id' => $return->id,
                    'tenant_id' => $tenantId,
                ]);
                $this->failures->record($tenantId, PurchaseReturnApproved::class, $return, 'Missing Chart of Accounts (2010/1200).');
                return;
            }

            $totalBaseAmount     = 0.0;
            $totalTaxAmount      = 0.0;
            $totalCgstAmount     = 0.0;
            $totalSgstAmount     = 0.0;
            $totalIgstAmount     = 0.0;
            $totalExtraFreight   = 0.0;
            $inventoryBuckets    = []; // inv_account_id => amount

            // Related Vendor Bill lookup for exact line item GST tax rates
            $bill = null;
            if ($return->vendor_bill_id) {
                $bill = VendorBill::with('items')->find($return->vendor_bill_id);
            } elseif ($return->goods_receipt_note_id) {
                $bill = VendorBill::with('items')->where('goods_receipt_note_id', $return->goods_receipt_note_id)->first();
            } elseif ($return->purchase_order_id) {
                $bill = VendorBill::with('items')->where('purchase_order_id', $return->purchase_order_id)->first();
            }

            foreach ($return->items as $item) {
                $itemQty   = (float) $item->quantity;
                $unitPrice = (float) $item->unit_price;
                $lineBase  = round($itemQty * $unitPrice, 2);
                $totalBaseAmount += $lineBase;

                $invAcc = $grir ?: ($this->accountResolver->resolveInventoryAccount($item->product ?? $item->product_id, $tenantId) ?: $defaultInventory);
                $inventoryBuckets[$invAcc->id] = ($inventoryBuckets[$invAcc->id] ?? 0.0) + $lineBase;

                // 1. Check if Landed Cost Voucher was posted for this GRN Item
                // (goods that never entered stock carry no freight)
                if ($return->goods_receipt_note_id && $return->stock_effect !== false) {
                    $landedItem = LandedCostItem::where('goods_receipt_note_id', $return->goods_receipt_note_id)
                        ->where('product_id', $item->product_id)
                        ->whereHas('landedCostVoucher', fn($q) => $q->where('status', 'Posted'))
                        ->first();

                    if ($landedItem && $landedItem->quantity > 0) {
                        $perUnitFreight = (float) $landedItem->allocated_cost / (float) $landedItem->quantity;
                        $lineFreight    = round($perUnitFreight * $itemQty, 2);
                        $totalExtraFreight += $lineFreight;
                    }
                }

                // 2. Check line item GST Tax rates from Vendor Bill
                if ($bill) {
                    $billItem = $bill->items->where('product_id', $item->product_id)->first();
                    $taxRate  = (float) ($billItem?->tax_percentage ?? $billItem?->tax_rate ?? 0);
                    if ($billItem && $taxRate > 0) {
                        $lineTax   = round(($lineBase * $taxRate) / 100, 2);
                        $totalTaxAmount += $lineTax;

                        if ($bill->igst_amount > 0) {
                            $totalIgstAmount += $lineTax;
                        } else {
                            $halfTax = round($lineTax / 2, 2);
                            $totalCgstAmount += $halfTax;
                            $totalSgstAmount += ($lineTax - $halfTax);
                        }
                    }
                }
            }

            if ($totalBaseAmount <= 0) {
                return;
            }

            $vendorRefundAmount   = round($totalBaseAmount + $totalTaxAmount, 2);

            // TDS the returned bill took is taken back in proportion to the goods returned (same rate, on the basic value
            // returned): the vendor was credited net of TDS, so the debit note is net of it too (tracker item 22; PDF STA-04
            // shows V-02 on 7,000,000 after the debit note). Only when the bill's TDS was really posted (its register row exists).
            $tdsReversal = 0.0;
            $tdsRow = null;
            $tdsReversalAccount = null;
            $tdsReversalSection = null;
            if ($bill && (float) $bill->tds_amount > 0 && $bill->tds_section_id && (float) $bill->tds_rate > 0) {
                $tdsRow = \App\Domains\Accounting\Models\TdsDeduction::query()->withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('source_type', \App\Domains\Accounting\Models\TdsDeduction::SOURCE_VENDOR_BILL)
                    ->where('source_id', $bill->id)
                    ->where('tds_section_id', $bill->tds_section_id)
                    ->first();
                $tdsReversalSection = $tdsRow
                    ? \App\Domains\Accounting\Models\TdsSection::query()->withoutGlobalScopes()->where('tenant_id', $tenantId)->find($bill->tds_section_id)
                    : null;
                $tdsReversalAccount = $tdsReversalSection
                    ? app(\App\Domains\Accounting\Services\Tds\TdsSectionService::class)->payableAccount($tdsReversalSection)
                    : null;
                if ($tdsReversalAccount) {
                    $tdsReversal = min((float) $tdsRow->tds_amount, round($totalBaseAmount * (float) $bill->tds_rate / 100, 2));
                }
            }

            $lines = [];

            // 1. Accounts Payable Vendor (Debit Note) - DEBIT (less the TDS taken back, which is its own line below)
            $lines[] = [
                'chart_of_account_id' => $accountsPayable->id,
                'debit'               => round($vendorRefundAmount - $tdsReversal, 2),
                'credit'              => 0,
                'description'         => "Purchase Return Debit Note {$return->return_number} - Vendor Refund",
                'party_type'          => \App\Domains\Accounting\Models\JournalEntry::PARTY_VENDOR,
                'party_id'            => $return->vendor_id,
            ];

            if ($tdsReversal > 0) {
                $lines[] = [
                    'chart_of_account_id' => $tdsReversalAccount->id,
                    'debit'               => $tdsReversal,
                    'credit'              => 0,
                    'description'         => "TDS {$tdsReversalSection->code} taken back on Purchase Return {$return->return_number} (Bill {$bill->bill_number})",
                ];
            }

            // 2. Freight Expense / Return Loss - DEBIT (If Landed Cost was previously added)
            if ($totalExtraFreight > 0 && $freightExpense) {
                $lines[] = [
                    'chart_of_account_id' => $freightExpense->id,
                    'debit'               => $totalExtraFreight,
                    'credit'              => 0,
                    'description'         => "Unrecovered Freight Expense on Purchase Return {$return->return_number}",
                ];
            }

            // 3. Inventory Asset Accounts - CREDIT (Full Landed Stock Value Cleared per resolved product account)
            foreach ($inventoryBuckets as $invAccountId => $baseAmt) {
                if ($baseAmt > 0) {
                    $lines[] = [
                        'chart_of_account_id' => $invAccountId,
                        'debit'               => 0,
                        'credit'              => round($baseAmt, 2),
                        'description'         => $grir
                            ? "Purchase Return {$return->return_number} - GR/IR cleared (rejected goods never entered stock)"
                            : "Purchase Return {$return->return_number} - Stock Asset Reduction",
                    ];
                }
            }

            // If extra freight was added, credit primary inventory asset
            if ($totalExtraFreight > 0) {
                $primaryInvId = !empty($inventoryBuckets) ? array_key_first($inventoryBuckets) : $defaultInventory->id;
                $lines[] = [
                    'chart_of_account_id' => $primaryInvId,
                    'debit'               => 0,
                    'credit'              => round($totalExtraFreight, 2),
                    'description'         => "Purchase Return {$return->return_number} - Freight Landed Cost Reduction",
                ];
            }

            // 4. Input GST Tax Credit Reversals - CREDIT
            if ($totalIgstAmount > 0 && $inputIgst) {
                $lines[] = [
                    'chart_of_account_id' => $inputIgst->id,
                    'debit'               => 0,
                    'credit'              => $totalIgstAmount,
                    'description'         => "Input IGST Reversal on Purchase Return {$return->return_number}",
                ];
            } else {
                if ($totalCgstAmount > 0 && $inputCgst) {
                    $lines[] = [
                        'chart_of_account_id' => $inputCgst->id,
                        'debit'               => 0,
                        'credit'              => $totalCgstAmount,
                        'description'         => "Input CGST Reversal on Purchase Return {$return->return_number}",
                    ];
                }
                if ($totalSgstAmount > 0 && $inputSgst) {
                    $lines[] = [
                        'chart_of_account_id' => $inputSgst->id,
                        'debit'               => 0,
                        'credit'              => $totalSgstAmount,
                        'description'         => "Input SGST Reversal on Purchase Return {$return->return_number}",
                    ];
                }
            }

            // Fallback for tax credit reversal if specific CGST/SGST accounts not mapped
            if ($totalTaxAmount > 0 && $totalCgstAmount == 0 && $totalIgstAmount == 0 && $inputGst) {
                $lines[] = [
                    'chart_of_account_id' => $inputGst->id,
                    'debit'               => 0,
                    'credit'              => $totalTaxAmount,
                    'description'         => "Input GST Tax Credit Reversal on Purchase Return {$return->return_number}",
                ];
            }

            // Post General Ledger Journal Entry
            $debitNoteJournal = $this->journals->postOnce($lines, [
                'tenant_id'             => $tenantId,
                'journal_date'          => $return->return_date ?: now(),
                'source'                => Journal::SOURCE_PURCHASE,
                'reference_type'        => 'purchase_return',
                'reference_id'          => $return->id,
                'memo'                  => "Purchase Return / Debit Note {$return->return_number} ({$return->vendor?->name})",
                'voucher_type'          => VoucherType::DEBIT_NOTE,
                'journal_number_prefix' => VoucherType::prefix(VoucherType::DEBIT_NOTE),
                // Reduces the returned vendor bill; unlinked returns stay On Account.
                'bill_allocations'      => $return->vendor_bill_id
                    ? [\App\Domains\Accounting\Services\BillWise\BillAllocationService::againstRef('payable', 'vendor_bill', (int) $return->vendor_bill_id)]
                    : [],
            ]);

            // The bill's TDS register row follows: less base, less TDS (STA-04 shows the value after the debit note).
            if ($tdsReversal > 0 && $tdsRow) {
                $tdsRow->forceFill([
                    'base_amount' => max(0.0, round((float) $tdsRow->base_amount - $totalBaseAmount, 2)),
                    'tds_amount'  => max(0.0, round((float) $tdsRow->tds_amount - $tdsReversal, 2)),
                ])->save();

                // The bill itself owes the vendor the bill less the TDS still held less the returns (VendorBill::netPayable), so
                // its TDS goes down by the same amount and what is due goes up by it (never above what is really still owed).
                $bill->forceFill([
                    'tds_base_amount' => max(0.0, round((float) $bill->tds_base_amount - $totalBaseAmount, 4)),
                    'tds_amount'      => max(0.0, round((float) $bill->tds_amount - $tdsReversal, 4)),
                ]);
                $bill->due_amount = min(round((float) $bill->due_amount + $tdsReversal, 4), $bill->dueAfterPaying((float) ($bill->paid_amount ?? 0)));
                $bill->save();
            }

            VoucherDetail::create([
                'tenant_id'    => $tenantId,
                'journal_id'   => $debitNoteJournal->id,
                'voucher_type' => VoucherType::DEBIT_NOTE,
                'party_type'   => 'vendor',
                'party_id'     => $return->vendor_id,
                'party_name'   => $return->vendor?->name,
                'reference_no' => $return->return_number,
            ]);

            Log::info("PostPurchaseReturnJournal: Successfully posted GL entry for Purchase Return {$return->return_number}", [
                'purchase_return_id' => $return->id,
                'vendor_refund'      => $vendorRefundAmount,
                'inventory_credit'   => round($totalBaseAmount + $totalExtraFreight, 2),
                'extra_freight'      => $totalExtraFreight,
            ]);
        } catch (\Throwable $e) {
            Log::error('PostPurchaseReturnJournal: failed to auto-post journal', [
                'purchase_return_id' => $return->id,
                'error'              => $e->getMessage(),
            ]);
            $this->failures->record($tenantId, PurchaseReturnApproved::class, $return, $e->getMessage());
        }
    }
}
