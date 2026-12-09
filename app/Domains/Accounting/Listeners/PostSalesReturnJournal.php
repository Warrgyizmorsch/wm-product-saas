<?php

namespace App\Domains\Accounting\Listeners;

use App\Domains\Accounting\Models\Journal;
use App\Domains\Accounting\Models\VoucherDetail;
use App\Domains\Accounting\Repositories\ChartOfAccountRepositoryInterface;
use App\Domains\Accounting\Services\AccountResolverService;
use App\Domains\Accounting\Services\JournalService;
use App\Domains\Accounting\Services\PostingFailureRecorder;
use App\Domains\Accounting\Support\VoucherType;
use App\Domains\Sales\Events\SalesReturnApproved;
use Illuminate\Support\Facades\Log;

class PostSalesReturnJournal
{
    public function __construct(
        private readonly JournalService $journals,
        private readonly ChartOfAccountRepositoryInterface $accounts,
        private readonly PostingFailureRecorder $failures,
        private readonly AccountResolverService $accountResolver,
    ) {
    }

    public function handle(SalesReturnApproved $event): void
    {
        $salesReturn = $event->salesReturn;

        if ($this->journals->activePosting((int) ($salesReturn->tenant_id ?: tenant_id()), 'sales_return', $salesReturn->id) !== null) {
            return;
        }

        $tenantId = $salesReturn->tenant_id ?: (tenant_id() ?? 1);

        try {
            $salesReturn->loadMissing('items.product');

            $itemTaxableSubtotal = (float) $salesReturn->items->sum(fn($i) => (float)$i->quantity * (float)$i->unit_price);
            if ($itemTaxableSubtotal <= 0) {
                $itemTaxableSubtotal = (float) ($salesReturn->total_refund_amount > 0 ? $salesReturn->total_refund_amount : $salesReturn->total_amount);
            }

            if ($itemTaxableSubtotal <= 0) {
                return;
            }

            // Accounts Receivable (1100) - Asset Account
            $accountsReceivable = $this->accounts->findByCode('1100', $tenantId);
            // Sales Returns & Allowances (4030), falling back to Sales Revenue (4010)
            $salesReturnAccount = $this->accounts->findByCode('4030', $tenantId)
                ?? $this->accountResolver->resolveSalesAccount(null, $tenantId);

            // Output GST Accounts
            // by system key: a chart may number the output GST accounts differently (VCI: 2210-2230; 2110-2130 are payables there)
            $systemAccounts = app(\App\Domains\Accounting\Services\SystemAccountService::class);
            $cgstAccount = $systemAccounts->get(\App\Domains\Accounting\Support\SystemAccount::OUTPUT_CGST, $tenantId);
            $sgstAccount = $systemAccounts->get(\App\Domains\Accounting\Support\SystemAccount::OUTPUT_SGST, $tenantId);
            $igstAccount = $systemAccounts->get(\App\Domains\Accounting\Support\SystemAccount::OUTPUT_IGST, $tenantId);

            if (!$accountsReceivable || !$salesReturnAccount) {
                $message = 'Missing chart of accounts (Accounts Receivable/Sales Returns/Sales Revenue), skipping auto-post';
                Log::warning("PostSalesReturnJournal: {$message}", [
                    'sales_return_id' => $salesReturn->id,
                    'tenant_id'       => $tenantId,
                ]);
                $this->failures->record($tenantId, SalesReturnApproved::class, $salesReturn, $message);
                return;
            }

            // Determine Item GST Tax (Freight Charges and Freight GST are strictly excluded)
            $taxRate = 18.0; // Standard GST 18% (9% CGST + 9% SGST)
            $isInterState = false;

            $invoice = null;
            if ($salesReturn->invoice_id) {
                $invoice = \App\Domains\Sales\Models\Invoice::find($salesReturn->invoice_id);
            } elseif ($salesReturn->sales_order_id) {
                $invoice = \App\Domains\Sales\Models\Invoice::where('sales_order_id', $salesReturn->sales_order_id)
                    ->where('status', '!=', 'Cancelled')
                    ->latest()
                    ->first();
            }

            if ($invoice) {
                if ($invoice->tax_type === 'without_tax') {
                    $taxRate = 0.0;
                } elseif ($invoice->tax_type === 'order_wise_tax') {
                    $taxRate = (float)($invoice->order_tax_rate ?: 18.0);
                } else {
                    $invItemsSubtotal = (float)$invoice->items->sum(fn($i) => max(0, ((float)$i->quantity * (float)$i->unit_price) - (float)$i->discount));
                    $invItemsTax = (float)$invoice->items->sum(fn($i) => (float)$i->tax_amount);
                    if ($invItemsSubtotal > 0 && $invItemsTax > 0) {
                        $taxRate = round(($invItemsTax / $invItemsSubtotal) * 100, 2);
                    } else {
                        $taxRate = 18.0;
                    }
                }
                $isInterState = ((float)$invoice->igst_amount > 0) || (strtolower((string)($invoice->gst_type ?? '')) === 'igst');
            }

            $cgstAmount = 0.0;
            $sgstAmount = 0.0;
            $igstAmount = 0.0;

            if ($taxRate > 0) {
                $totalTax = round($itemTaxableSubtotal * ($taxRate / 100), 2);
                if ($isInterState) {
                    $igstAmount = $totalTax;
                } else {
                    $cgstAmount = round($totalTax / 2, 2);
                    $sgstAmount = round($totalTax / 2, 2);
                }
            }

            $totalCreditNoteRefund = $itemTaxableSubtotal + $cgstAmount + $sgstAmount + $igstAmount;

            // 1. Credit Note Financial Journal (Income & Tax Reversal vs Customer Receivable)
            $lines = [
                [
                    'chart_of_account_id' => $salesReturnAccount->id,
                    'debit'               => $itemTaxableSubtotal,
                    'description'         => "Sales Return Taxable Value {$salesReturn->return_number}",
                ],
            ];

            if ($cgstAmount > 0 && $cgstAccount) {
                $lines[] = [
                    'chart_of_account_id' => $cgstAccount->id,
                    'debit'               => $cgstAmount,
                    'description'         => "CGST Reversal {$salesReturn->return_number}",
                ];
            }

            if ($sgstAmount > 0 && $sgstAccount) {
                $lines[] = [
                    'chart_of_account_id' => $sgstAccount->id,
                    'debit'               => $sgstAmount,
                    'description'         => "SGST Reversal {$salesReturn->return_number}",
                ];
            }

            if ($igstAmount > 0 && $igstAccount) {
                $lines[] = [
                    'chart_of_account_id' => $igstAccount->id,
                    'debit'               => $igstAmount,
                    'description'         => "IGST Reversal {$salesReturn->return_number}",
                ];
            }

            $lines[] = [
                'chart_of_account_id' => $accountsReceivable->id,
                'credit'              => $totalCreditNoteRefund,
                'description'         => "Credit Note Total Refund {$salesReturn->return_number}",
                'party_type'          => \App\Domains\Accounting\Models\JournalEntry::PARTY_CUSTOMER,
                'party_id'            => $salesReturn->customer_id,
            ];

            $creditNoteJournal = $this->journals->postOnce($lines, [
                'tenant_id'              => $tenantId,
                'journal_date'           => $salesReturn->return_date ?: now(),
                'source'                 => Journal::SOURCE_SALES,
                'reference_type'         => 'sales_return',
                'reference_id'           => $salesReturn->id,
                'memo'                   => "Sales Return / Credit Note {$salesReturn->return_number}",
                'voucher_type'           => VoucherType::CREDIT_NOTE,
                'journal_number_prefix'  => VoucherType::prefix(VoucherType::CREDIT_NOTE),
                // Reduces the returned invoice's bill; unlinked returns stay On Account.
                'bill_allocations'       => $salesReturn->invoice_id
                    ? [\App\Domains\Accounting\Services\BillWise\BillAllocationService::againstRef('receivable', 'Invoice', (int) $salesReturn->invoice_id)]
                    : [],
            ]);

            VoucherDetail::create([
                'tenant_id'    => $tenantId,
                'journal_id'   => $creditNoteJournal->id,
                'voucher_type' => VoucherType::CREDIT_NOTE,
                'party_type'   => 'customer',
                'party_id'     => $salesReturn->customer_id,
                'party_name'   => $salesReturn->customer?->name,
                'reference_no' => $salesReturn->return_number,
            ]);

            // A short unloading (customer received less than we shipped) is a credit note only: nothing came back, so there is no stock
            // to restore and no COGS to reverse.
            if (($salesReturn->return_kind ?? 'return') === 'short_unloading') {
                Log::info("PostSalesReturnJournal: Credit Note journal posted for short unloading {$salesReturn->return_number}");
                return;
            }

            // 2. COGS & Inventory Asset Restocking Journal
            $inventoryBuckets = []; // inv_account_id => amount
            $cogsBuckets = [];      // cogs_account_id => amount

            foreach ($salesReturn->items as $item) {
                $unitCost = 0.0;
                if ($salesReturn->sales_order_id) {
                    $soOutTx = \App\Domains\Inventory\Models\StockTransaction::where('tenant_id', $tenantId)
                        ->where('product_id', $item->product_id)
                        ->where('reference_type', 'SalesOrder')
                        ->where('reference_id', $salesReturn->sales_order_id)
                        ->first();

                    if ($soOutTx && (float)$soOutTx->unit_cost > 0) {
                        $unitCost = (float)$soOutTx->unit_cost;
                    }
                }

                if ($unitCost <= 0) {
                    $product = $item->product ?? \App\Domains\Inventory\Models\Product::find($item->product_id);
                    if ($product) {
                        $unitCost = (float)($product->opening_stock_rate ?: ($product->cost_price ?: $product->unit_cost));
                    }
                }

                if ($unitCost <= 0) {
                    $unitCost = (float)$item->unit_price;
                }

                $lineCost = (float)$item->quantity * $unitCost;
                if ($lineCost <= 0) continue;

                $invAcc  = $this->accountResolver->resolveInventoryAccount($item->product ?? $item->product_id, $tenantId);
                $cogsAcc = $this->accountResolver->resolveCogsAccount($item->product ?? $item->product_id, $tenantId);

                if ($invAcc && $cogsAcc) {
                    $inventoryBuckets[$invAcc->id] = ($inventoryBuckets[$invAcc->id] ?? 0.0) + $lineCost;
                    $cogsBuckets[$cogsAcc->id] = ($cogsBuckets[$cogsAcc->id] ?? 0.0) + $lineCost;
                }
            }

            if (!empty($inventoryBuckets) && !empty($cogsBuckets)) {
                $cogsLines = [];
                foreach ($inventoryBuckets as $invAccId => $amount) {
                    if ($amount > 0) {
                        $cogsLines[] = [
                            'chart_of_account_id' => $invAccId,
                            'debit'               => round($amount, 2),
                            'description'         => "Restock Inventory Asset {$salesReturn->return_number}",
                        ];
                    }
                }
                foreach ($cogsBuckets as $cogsAccId => $amount) {
                    if ($amount > 0) {
                        $cogsLines[] = [
                            'chart_of_account_id' => $cogsAccId,
                            'credit'              => round($amount, 2),
                            'description'         => "COGS Expense Reversal {$salesReturn->return_number}",
                        ];
                    }
                }

                $this->journals->postOnce($cogsLines, [
                    'tenant_id'      => $tenantId,
                    'journal_date'   => $salesReturn->return_date ?: now(),
                    'source'         => Journal::SOURCE_INVENTORY,
                    'reference_type' => 'sales_return_cogs',
                    'reference_id'   => $salesReturn->id,
                    'memo'           => "Sales Return Inventory Restock COGS Reversal {$salesReturn->return_number}",
                ]);
            }

            Log::info("PostSalesReturnJournal: Credit Note & COGS Journals posted for Sales Return {$salesReturn->return_number}");
        } catch (\Throwable $e) {
            Log::warning('PostSalesReturnJournal: failed to auto-post journal', [
                'sales_return_id' => $salesReturn->id,
                'error'           => $e->getMessage(),
            ]);
            $this->failures->record($tenantId, SalesReturnApproved::class, $salesReturn, $e->getMessage());
        }
    }
}
