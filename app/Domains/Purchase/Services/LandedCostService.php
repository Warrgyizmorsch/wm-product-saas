<?php

namespace App\Domains\Purchase\Services;

use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\ProductWarehouseStock;
use App\Domains\Inventory\Models\StockTransaction;
use App\Domains\Purchase\Models\GoodsReceiptNote;
use App\Domains\Purchase\Models\GoodsReceiptNoteItem;
use App\Domains\Purchase\Models\LandedCostVoucher;
use App\Domains\Purchase\Models\LandedCostReceipt;
use App\Domains\Purchase\Models\LandedCostExpense;
use App\Domains\Purchase\Models\LandedCostItem;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class LandedCostService
{
    public function createVoucher(int $tenantId, array $data): LandedCostVoucher
    {
        return DB::transaction(function () use ($tenantId, $data) {
            $grnIds = $data['grn_ids'] ?? [];
            if (empty($grnIds)) {
                throw new InvalidArgumentException('Please select at least one Goods Receipt Note (GRN).');
            }

            $expensesData = $data['expenses'] ?? [];
            if (empty($expensesData)) {
                throw new InvalidArgumentException('Please add at least one expense line.');
            }

            // Generate Unique Voucher Number (Collision-Proof across all companies/branches/trashed rows)
            $year = now()->format('Y');
            $prefix = "LCV-{$year}-";

            $allNumbers = DB::table('landed_cost_vouchers')
                ->where('voucher_number', 'like', "{$prefix}%")
                ->pluck('voucher_number');

            $maxNum = 0;
            foreach ($allNumbers as $vNum) {
                $numStr = str_replace($prefix, '', $vNum);
                $n = (int) $numStr;
                if ($n > $maxNum) {
                    $maxNum = $n;
                }
            }

            $nextNum = $maxNum + 1;
            do {
                $voucherNumber = $prefix . str_pad($nextNum, 6, '0', STR_PAD_LEFT);
                $exists = DB::table('landed_cost_vouchers')->where('voucher_number', $voucherNumber)->exists();
                if ($exists) {
                    $nextNum++;
                }
            } while ($exists);

            $voucher = LandedCostVoucher::create([
                'tenant_id'       => $tenantId,
                'voucher_number'  => $voucherNumber,
                'voucher_date'    => $data['voucher_date'] ?? now()->toDateString(),
                'status'          => 'Draft',
                'total_expenses'  => 0.0000,
                'notes'           => $data['notes'] ?? null,
                'created_by'      => auth()->id() ?: 1,
            ]);

            // Save Receipt links
            foreach ($grnIds as $grnId) {
                LandedCostReceipt::create([
                    'tenant_id'              => $tenantId,
                    'landed_cost_voucher_id' => $voucher->id,
                    'goods_receipt_note_id'  => (int) $grnId,
                ]);
            }

            // Save Expense lines & sum total
            $totalExpenses = 0.0;
            foreach ($expensesData as $exp) {
                $amt = convert_to_base((float) ($exp['amount'] ?? 0));
                if ($amt <= 0) continue;

                $taxRate = (float) ($exp['tax_rate'] ?? 0);
                $gstType = $exp['gst_type'] ?? 'cgst_sgst';
                $isRcm   = !empty($exp['is_rcm']) && ($exp['is_rcm'] === '1' || $exp['is_rcm'] === true || $exp['is_rcm'] === 'true');
                if (in_array($gstType, ['rcm', 'rcm_cgst_sgst', 'rcm_igst'])) {
                    $isRcm = true;
                }

                $taxAmount = 0.0;
                if ($taxRate > 0) {
                    $taxAmount = round($amt * ($taxRate / 100), 4);
                }

                // If FCM: total payable = base + tax amount. If RCM: vendor payable = base amount (tax paid to govt).
                $totalWithTax = $isRcm ? $amt : ($amt + $taxAmount);

                $totalExpenses += $amt;
                LandedCostExpense::create([
                    'tenant_id'              => $tenantId,
                    'company_id'             => $voucher->company_id,
                    'branch_id'              => $voucher->branch_id,
                    'landed_cost_voucher_id' => $voucher->id,
                    'cost_head'              => $exp['cost_head'] ?? 'Freight',
                    'vendor_id'              => !empty($exp['vendor_id']) ? (int) $exp['vendor_id'] : null,
                    'payable_account_id'     => !empty($exp['payable_account_id']) ? (int) $exp['payable_account_id'] : null,
                    'amount'                 => $amt,
                    'tax_rate'               => $taxRate,
                    'gst_type'               => $gstType,
                    'is_rcm'                 => $isRcm,
                    'tax_amount'             => $taxAmount,
                    'total_with_tax'         => $totalWithTax,
                    'allocation_basis'       => $exp['allocation_basis'] ?? 'by_qty',
                    'description'            => $exp['description'] ?? null,
                ]);
            }

            $voucher->total_expenses = $totalExpenses;
            $voucher->save();

            // Calculate and create allocated items
            $this->calculateAndCreateItems($voucher, $tenantId, $grnIds);

            return $voucher;
        });
    }

    public function postVoucher(int $tenantId, int $voucherId): LandedCostVoucher
    {
        return DB::transaction(function () use ($tenantId, $voucherId) {
            $voucher = LandedCostVoucher::where('tenant_id', $tenantId)
                ->with(['items.goodsReceiptNote', 'items.product', 'expenses'])
                ->findOrFail($voucherId);

            if ($voucher->status !== 'Draft') {
                throw new InvalidArgumentException("Voucher is already {$voucher->status}.");
            }

            // Track which product+warehouse pairs need warehouse summary recalculation
            $affectedProductWarehouse = [];

            foreach ($voucher->items as $item) {
                $grn = $item->goodsReceiptNote;
                if (!$grn) continue;

                $warehouseId        = $grn->warehouse_id;
                $productId          = $item->product_id;
                $grnId              = $item->goods_receipt_note_id;
                $allocatedCostTotal = (float) $item->allocated_cost; // total extra cost for this GRN item

                if ($allocatedCostTotal <= 0 || !$warehouseId) continue;

                // ── Step 1: Update ONLY the specific GRN's stock_transaction entry ──
                $stockTxn = StockTransaction::where('tenant_id', $tenantId)
                    ->where('product_id', $productId)
                    ->where('warehouse_id', $warehouseId)
                    ->where('type', 'IN')
                    ->where('reference_type', 'Purchase Receipt')
                    ->where('reference_id', $grnId)
                    ->first();

                if ($stockTxn) {
                    $batchQty      = (float) $stockTxn->quantity;
                    $perUnitExtra  = $batchQty > 0 ? ($allocatedCostTotal / $batchQty) : 0.0;
                    $newUnitCost   = (float) $stockTxn->unit_cost + $perUnitExtra;
                    $newTotalValue = $newUnitCost * $batchQty;

                    $stockTxn->unit_cost   = $newUnitCost;
                    $stockTxn->total_value = $newTotalValue;
                    $stockTxn->save();
                }

                // Track unique product+warehouse combinations for step 2
                $key = "{$productId}_{$warehouseId}";
                $affectedProductWarehouse[$key] = [
                    'product_id'   => $productId,
                    'warehouse_id' => $warehouseId,
                ];
            }

            // ── Step 2: Recalculate warehouse unit_cost as FIFO weighted average ──
            foreach ($affectedProductWarehouse as $pair) {
                $productId   = $pair['product_id'];
                $warehouseId = $pair['warehouse_id'];

                $inTxns = StockTransaction::where('tenant_id', $tenantId)
                    ->where('product_id', $productId)
                    ->where('warehouse_id', $warehouseId)
                    ->where('type', 'IN')
                    ->where('balance_qty', '>', 0)
                    ->get();

                $totalValue = $inTxns->sum(fn($t) => (float) $t->unit_cost * (float) $t->balance_qty);
                $totalQty   = $inTxns->sum(fn($t) => (float) $t->balance_qty);
                $newAvgCost = ($totalQty > 0) ? ($totalValue / $totalQty) : 0.0;

                // Update warehouse stock summary unit_cost
                $stock = ProductWarehouseStock::where('tenant_id', $tenantId)
                    ->where('product_id', $productId)
                    ->where('warehouse_id', $warehouseId)
                    ->first();

                if ($stock) {
                    $stock->unit_cost = $newAvgCost;
                    $stock->save();
                }

                // Preserve Product Master Base Purchase Cost benchmark
                $product = Product::find($productId);
                if ($product && !$product->cost_price) {
                    $product->cost_price = $newAvgCost;
                    $product->save();
                }
            }

            // ── Step 3: Auto-generate Vendor Bills for Transporters ──
            $billRepo = app(\App\Domains\Purchase\Repositories\VendorBillRepository::class);
            $vendorExpensesGrouped = $voucher->expenses->whereNotNull('vendor_id')->groupBy('vendor_id');
            $transporterBills = []; // vendor id => the bill made for it, used by the journal below

            foreach ($vendorExpensesGrouped as $vendorId => $expLines) {
                $billNumber = $billRepo->getNextBillNumber($tenantId);
                $subtotal   = (float) $expLines->sum('amount');
                $taxAmount  = (float) $expLines->sum('tax_amount');
                $grandTotal = (float) $expLines->sum('total_with_tax');

                $firstExp   = $expLines->first();
                $gstType    = $firstExp?->gst_type ?? 'cgst_sgst';
                $isRcm      = in_array($gstType, ['rcm', 'rcm_cgst_sgst', 'rcm_igst']);
                $isIgst     = in_array($gstType, ['igst', 'rcm_igst']);

                $cgstAmount = $isIgst ? 0 : round($taxAmount / 2, 4);
                $sgstAmount = $isIgst ? 0 : round($taxAmount - $cgstAmount, 4);
                $igstAmount = $isIgst ? round($taxAmount, 4) : 0;
                $grandTotal = $isRcm ? $subtotal : ($subtotal + $taxAmount);

                $bill = \App\Domains\Purchase\Models\VendorBill::create([
                    'tenant_id'             => $tenantId,
                    'company_id'            => $voucher->company_id,
                    'branch_id'             => $voucher->branch_id,
                    'bill_number'           => $billNumber,
                    'vendor_invoice_number' => "LCV-INV-{$voucher->voucher_number}",
                    'vendor_id'             => (int) $vendorId,
                    'bill_date'             => $voucher->voucher_date,
                    // the transporter's credit days (e.g. "Net 15 Days"), else due on the voucher date as before
                    'due_date'              => $this->dueDateForVendor($firstExp?->vendor, $voucher->voucher_date),
                    'status'                => 'Unpaid',
                    // the ledger chosen on the expense line (e.g. Freight payable); empty = Trade payables
                    'payable_account_id'    => $expLines->pluck('payable_account_id')->filter()->first(),
                    'gst_type'              => $gstType,
                    'subtotal'              => $subtotal,
                    'tax_amount'            => $taxAmount,
                    'cgst_amount'           => $cgstAmount,
                    'sgst_amount'           => $sgstAmount,
                    'igst_amount'           => $igstAmount,
                    'grand_total'           => $grandTotal,
                    'paid_amount'           => 0,
                    'due_amount'            => round($grandTotal, 4),
                    // The bill takes the transporter's TDS (e.g. 194C 1% on freight, on the amount without GST) from the vendor
                    // master like any bill. The bill's own journal is skipped (the voucher's journal below is its GL), so that
                    // journal carries the TDS line and writes the TDS register row (tracker item 22).
                    'tds_overridden'        => false,
                    'notes'                 => "Auto-generated Service Bill for Landed Cost Voucher {$voucher->voucher_number}",
                    'created_by'            => auth()->id() ?: 1,
                ]);

                foreach ($expLines as $expLine) {
                    $expLine->vendor_bill_id = $bill->id;
                    $expLine->save();

                    \App\Domains\Purchase\Models\VendorBillItem::create([
                        'tenant_id'      => $tenantId,
                        'vendor_bill_id' => $bill->id,
                        'quantity'       => 1,
                        'unit_rate'      => (float) $expLine->amount,
                        'tax_percentage' => (float) $expLine->tax_rate,
                        'total_amount'   => (float) $expLine->total_with_tax,
                    ]);
                }

                $transporterBills[(int) $vendorId] = $bill;

                // Dispatch BillPosted event to auto-post GL Journal Entry for the Transporter Bill
                event(new \App\Domains\Purchase\Events\BillPosted($bill));
                app(\App\Domains\Accounting\Listeners\PostPurchaseBillJournal::class)->handle(new \App\Domains\Purchase\Events\BillPosted($bill));
            }

            $voucher->status       = 'Posted';
            $voucher->posting_date = now()->toDateString();
            $voucher->posted_by    = auth()->id() ?: 1;
            $voucher->posted_at    = now();
            $voucher->save();

            // ── Step 4: Post GL Journal Entry for Landed Cost Revaluation & Transporter AP/GST ──
            try {
                // Ledgers are found by system key first (VCI renumbered them: Inventory RM 1310, Trade payables 2110, GST input 1410 to 1430),
                // then by the old fixed codes, so other charts behave as before.
                $systemAccounts = app(\App\Domains\Accounting\Services\SystemAccountService::class);
                $inventoryAcc = app(\App\Domains\Accounting\Services\AccountResolverService::class)->resolveInventoryAccount(null, $tenantId)
                    ?? \App\Domains\Accounting\Models\ChartOfAccount::where('tenant_id', $tenantId)->where('code', '1200')->first();
                $apAccount    = $systemAccounts->get(\App\Domains\Accounting\Support\SystemAccount::AP, $tenantId)
                    ?? \App\Domains\Accounting\Models\ChartOfAccount::where('tenant_id', $tenantId)->where('code', '2010')->first();
                $freightAcc   = \App\Domains\Accounting\Models\ChartOfAccount::where('tenant_id', $tenantId)->where('code', '5030')->first()
                    ?: (\App\Domains\Accounting\Models\ChartOfAccount::where('tenant_id', $tenantId)->where('code', '5900')->first());

                $inputCgstAcc = $systemAccounts->get(\App\Domains\Accounting\Support\SystemAccount::INPUT_CGST, $tenantId)
                    ?: \App\Domains\Accounting\Models\ChartOfAccount::where('tenant_id', $tenantId)->where('code', '1610')->first()
                    ?: \App\Domains\Accounting\Models\ChartOfAccount::where('tenant_id', $tenantId)->where('code', '1600')->first();
                $inputSgstAcc = $systemAccounts->get(\App\Domains\Accounting\Support\SystemAccount::INPUT_SGST, $tenantId)
                    ?: \App\Domains\Accounting\Models\ChartOfAccount::where('tenant_id', $tenantId)->where('code', '1620')->first()
                    ?: \App\Domains\Accounting\Models\ChartOfAccount::where('tenant_id', $tenantId)->where('code', '1600')->first();
                $inputIgstAcc = $systemAccounts->get(\App\Domains\Accounting\Support\SystemAccount::INPUT_IGST, $tenantId)
                    ?: \App\Domains\Accounting\Models\ChartOfAccount::where('tenant_id', $tenantId)->where('code', '1630')->first()
                    ?: \App\Domains\Accounting\Models\ChartOfAccount::where('tenant_id', $tenantId)->where('code', '1600')->first();

                // RCM input tax credit accounts are distinct from regular Input
                // GST — a reverse-charge purchase self-assesses tax it never paid
                // the vendor, so it can't share the same ledger accounts as
                // ordinary purchase ITC. Fall back to the regular Input accounts
                // only if the tenant hasn't provisioned dedicated RCM accounts.
                $rcmInputCgstAcc = \App\Domains\Accounting\Models\ChartOfAccount::where('tenant_id', $tenantId)->where('code', '1631')->first() ?: $inputCgstAcc;
                $rcmInputSgstAcc = \App\Domains\Accounting\Models\ChartOfAccount::where('tenant_id', $tenantId)->where('code', '1632')->first() ?: $inputSgstAcc;
                $rcmInputIgstAcc = \App\Domains\Accounting\Models\ChartOfAccount::where('tenant_id', $tenantId)->where('code', '1633')->first() ?: $inputIgstAcc;

                // RCM payable accounts (2085/2086/2087) — the self-assessed
                // liability paid in cash, NOT the same as Statutory Dues Payable
                // (2080) or the generic Output Duties header (2100), which the
                // previous lookup incorrectly fell back to.
                // A single ledger named "GST reverse-charge payable" (VCI 2250) is used for all heads when the tenant has one.
                $accountResolver = app(\App\Domains\Accounting\Services\AccountResolverService::class);
                $rcmPayableOne     = $accountResolver->resolveRcmPayableAccount($tenantId);
                $rcmPayableCgstAcc = $rcmPayableOne ?: \App\Domains\Accounting\Models\ChartOfAccount::where('tenant_id', $tenantId)->where('code', '2086')->first();
                $rcmPayableSgstAcc = $rcmPayableOne ?: \App\Domains\Accounting\Models\ChartOfAccount::where('tenant_id', $tenantId)->where('code', '2087')->first();
                $rcmPayableIgstAcc = $rcmPayableOne ?: \App\Domains\Accounting\Models\ChartOfAccount::where('tenant_id', $tenantId)->where('code', '2085')->first();

                // A tenant with a "GST on reverse charge (no input credit)" ledger (VCI, PDF 8.5) books the reverse-charge GST as
                // an expense paid in cash, with no input credit; other tenants take the input credit as before (tracker item 22).
                $rcmNoCreditAcc = $accountResolver->resolveRcmNoCreditAccount($tenantId);
                if ($rcmNoCreditAcc) {
                    $rcmInputCgstAcc = $rcmInputSgstAcc = $rcmInputIgstAcc = $rcmNoCreditAcc;
                }
                $rcmDebitLabel = $rcmNoCreditAcc ? 'RCM GST expense (no input credit)' : 'RCM Input';

                $journalLines = [];

                // 1. Debit Inventory for base freight amount allocated to stock
                if ($inventoryAcc && (float)$voucher->total_expenses > 0) {
                    $journalLines[] = [
                        'chart_of_account_id' => $inventoryAcc->id,
                        'debit'               => round((float)$voucher->total_expenses, 2),
                        'credit'              => 0,
                        'description'         => "Landed Cost Revaluation (Inventory) - Voucher {$voucher->voucher_number}",
                    ];
                }

                // 2. Process GST Debits & AP Credits per expense line
                $totalVendorPayable = 0.0;
                $nonVendorExpenseTotal = 0.0;

                foreach ($voucher->expenses as $exp) {
                    $taxAmt = (float) $exp->tax_amount;
                    $isRcm  = (bool) $exp->is_rcm || str_starts_with((string) $exp->gst_type, 'rcm');
                    $gstType = $exp->gst_type;
                    $isIgstType = str_contains((string) $gstType, 'igst');

                    $debitCgstAcc = $isRcm ? $rcmInputCgstAcc : $inputCgstAcc;
                    $debitSgstAcc = $isRcm ? $rcmInputSgstAcc : $inputSgstAcc;
                    $debitIgstAcc = $isRcm ? $rcmInputIgstAcc : $inputIgstAcc;

                    if ($taxAmt > 0) {
                        if ($isIgstType) {
                            if ($debitIgstAcc) {
                                $journalLines[] = [
                                    'chart_of_account_id' => $debitIgstAcc->id,
                                    'debit'               => round($taxAmt, 2),
                                    'credit'              => 0,
                                    'description'         => ($isRcm ? "{$rcmDebitLabel} IGST" : "Input IGST") . " for {$exp->cost_head} ({$voucher->voucher_number})",
                                ];
                            }
                        } else {
                            // cgst_sgst (regular or RCM) split
                            $halfTax = round($taxAmt / 2, 2);
                            if ($debitCgstAcc) {
                                $journalLines[] = [
                                    'chart_of_account_id' => $debitCgstAcc->id,
                                    'debit'               => $halfTax,
                                    'credit'              => 0,
                                    'description'         => ($isRcm ? "{$rcmDebitLabel} CGST" : "Input CGST") . " for {$exp->cost_head} ({$voucher->voucher_number})",
                                ];
                            }
                            if ($debitSgstAcc) {
                                $journalLines[] = [
                                    'chart_of_account_id' => $debitSgstAcc->id,
                                    'debit'               => round($taxAmt - $halfTax, 2),
                                    'credit'              => 0,
                                    'description'         => ($isRcm ? "{$rcmDebitLabel} SGST" : "Input SGST") . " for {$exp->cost_head} ({$voucher->voucher_number})",
                                ];
                            }
                        }

                        // RCM: the buyer self-assesses this tax as a liability
                        // (paid in cash, not to the vendor) rather than crediting
                        // it toward Accounts Payable like normal purchase tax.
                        if ($isRcm) {
                            if ($isIgstType && $rcmPayableIgstAcc) {
                                $journalLines[] = [
                                    'chart_of_account_id' => $rcmPayableIgstAcc->id,
                                    'debit'               => 0,
                                    'credit'              => round($taxAmt, 2),
                                    'description'         => "RCM IGST Payable for {$exp->cost_head} ({$voucher->voucher_number})",
                                ];
                            } elseif (!$isIgstType) {
                                $halfTax = round($taxAmt / 2, 2);
                                if ($rcmPayableCgstAcc) {
                                    $journalLines[] = [
                                        'chart_of_account_id' => $rcmPayableCgstAcc->id,
                                        'debit'               => 0,
                                        'credit'              => $halfTax,
                                        'description'         => "RCM CGST Payable for {$exp->cost_head} ({$voucher->voucher_number})",
                                    ];
                                }
                                if ($rcmPayableSgstAcc) {
                                    $journalLines[] = [
                                        'chart_of_account_id' => $rcmPayableSgstAcc->id,
                                        'debit'               => 0,
                                        'credit'              => round($taxAmt - $halfTax, 2),
                                        'description'         => "RCM SGST Payable for {$exp->cost_head} ({$voucher->voucher_number})",
                                    ];
                                }
                            }
                        }
                    }

                    if (!empty($exp->vendor_id)) {
                        $totalVendorPayable += (float) $exp->total_with_tax;
                    } else {
                        $nonVendorExpenseTotal += (float) $exp->amount;
                    }
                }

                // 3. Credit the transporter: the ledger chosen on the expense line (VCI: Freight payable), else Trade payables.
                // One line per transporter with the vendor as party, and its bill as the bill-wise reference, so the freight
                // shows in the vendor's payables and can be paid from the normal payment screen (tracker item 21).
                $billAllocations = [];
                $tdsBills = []; // transporter bills with a TDS section: their TDS register rows are written after the journal
                foreach ($voucher->expenses->whereNotNull('vendor_id')->groupBy('vendor_id') as $vendorId => $expLines) {
                    $linePayable = (float) $expLines->sum('total_with_tax');
                    if ($linePayable <= 0) {
                        continue;
                    }
                    $transporterBill = $transporterBills[(int) $vendorId] ?? null;
                    $ledgerId = $expLines->pluck('payable_account_id')->filter()->first();
                    $payableAccount = $ledgerId
                        ? \App\Domains\Accounting\Models\ChartOfAccount::withoutGlobalScopes()->where('tenant_id', $tenantId)->whereKey($ledgerId)->first()
                        : null;
                    $payableAccount ??= $apAccount;
                    if (!$payableAccount) {
                        continue;
                    }
                    // TDS the transporter bill took (e.g. 194C 1% on freight): the transporter is owed the bill less the TDS, the
                    // rest is owed to the government on the section's TDS payable ledger (tracker item 22).
                    $tdsOnBill = $transporterBill ? round((float) ($transporterBill->tds_amount ?? 0), 2) : 0.0;
                    $tdsSection = $tdsOnBill > 0 && $transporterBill->tds_section_id
                        ? \App\Domains\Accounting\Models\TdsSection::query()->withoutGlobalScopes()->where('tenant_id', $tenantId)->find($transporterBill->tds_section_id)
                        : null;
                    $tdsAccount = $tdsSection ? app(\App\Domains\Accounting\Services\Tds\TdsSectionService::class)->payableAccount($tdsSection) : null;
                    if ($tdsAccount === null) {
                        $tdsOnBill = 0.0;
                    }

                    $journalLines[] = [
                        'chart_of_account_id' => $payableAccount->id,
                        'debit'               => 0,
                        'credit'              => round($linePayable - $tdsOnBill, 2),
                        'description'         => "Transporter payable - Voucher {$voucher->voucher_number}",
                        'party_type'          => \App\Domains\Accounting\Models\JournalEntry::PARTY_VENDOR,
                        'party_id'            => (int) $vendorId,
                    ];
                    if ($tdsOnBill > 0) {
                        $journalLines[] = [
                            'chart_of_account_id' => $tdsAccount->id,
                            'debit'               => 0,
                            'credit'              => $tdsOnBill,
                            'description'         => "TDS {$tdsSection->code} @ {$transporterBill->tds_rate}% - Bill {$transporterBill->bill_number}",
                        ];
                    }
                    if ($transporterBill && $transporterBill->tds_section_id) {
                        $tdsBills[] = $transporterBill;
                    }
                    if ($transporterBill) {
                        $billAllocations[] = \App\Domains\Accounting\Services\BillWise\BillAllocationService::newRef(
                            'payable', (string) $transporterBill->bill_number, $transporterBill->bill_date, $transporterBill->due_date, 'vendor_bill', (int) $transporterBill->id,
                        ) + ['party_type' => \App\Domains\Accounting\Models\JournalEntry::PARTY_VENDOR, 'party_id' => (int) $vendorId];
                    }
                }

                // 4. Credit Freight Expense Clearing for non-vendor expenses
                if ($freightAcc && $nonVendorExpenseTotal > 0) {
                    $journalLines[] = [
                        'chart_of_account_id' => $freightAcc->id,
                        'debit'               => 0,
                        'credit'              => round($nonVendorExpenseTotal, 2),
                        'description'         => "Freight Expense Allocation - Voucher {$voucher->voucher_number}",
                    ];
                }

                if (!empty($journalLines)) {
                    $journalService = app(\App\Domains\Accounting\Services\JournalService::class);
                    $postedJournal = $journalService->post($journalLines, [
                        'tenant_id'      => $tenantId,
                        'journal_date'   => $voucher->voucher_date,
                        'source'         => \App\Domains\Accounting\Models\Journal::SOURCE_PURCHASE,
                        'reference_type' => 'landed_cost_voucher',
                        'reference_id'   => $voucher->id,
                        'memo'           => "Landed Cost Allocation & Transporter AP Voucher {$voucher->voucher_number}",
                        'bill_allocations' => $billAllocations,
                    ]);

                    // The transporter bill's line in the TDS register (also below threshold, so the year's total is right).
                    foreach ($tdsBills as $tBill) {
                        $tVendor = $tBill->vendor()->withoutGlobalScopes()->first();
                        $tAmount = round((float) $tBill->tds_amount, 2);
                        app(\App\Domains\Accounting\Services\Tds\TdsDeductionRecorder::class)->record([
                            'tenant_id'      => $tenantId,
                            'company_id'     => $tBill->company_id,
                            'branch_id'      => $tBill->branch_id,
                            'tds_section_id' => (int) $tBill->tds_section_id,
                            'party_id'       => (int) $tBill->vendor_id,
                            'party_name'     => $tVendor?->name,
                            'pan'            => $tVendor?->pan,
                            'deductee_type'  => $tVendor?->deductee_type,
                            'source_type'    => \App\Domains\Accounting\Models\TdsDeduction::SOURCE_VENDOR_BILL,
                            'source_id'      => (int) $tBill->id,
                            'source_number'  => (string) $tBill->bill_number,
                            'journal_id'     => $postedJournal->id,
                            'deduction_date' => $tBill->bill_date,
                            'base_amount'    => (float) $tBill->tds_base_amount,
                            'catchup_base'   => (float) ($tBill->tds_catchup_base ?? 0),
                            'rate'           => (float) $tBill->tds_rate,
                            'tds_amount'     => $tAmount,
                            'reason'         => $tBill->tds_reason
                                ?? ($tAmount > 0 ? \App\Domains\Accounting\Models\TdsDeduction::REASON_NORMAL : \App\Domains\Accounting\Models\TdsDeduction::REASON_BELOW_THRESHOLD),
                        ]);
                    }
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("LandedCostService: GL posting failed for voucher {$voucher->voucher_number}: " . $e->getMessage());
            }

            return $voucher;
        });
    }

    public function cancelVoucher(int $tenantId, int $voucherId): LandedCostVoucher
    {
        return DB::transaction(function () use ($tenantId, $voucherId) {
            $voucher = LandedCostVoucher::where('tenant_id', $tenantId)
                ->with(['items.goodsReceiptNote', 'items.product'])
                ->findOrFail($voucherId);

            if ($voucher->status === 'Cancelled') {
                throw new InvalidArgumentException("Voucher is already Cancelled.");
            }

            if ($voucher->status === 'Posted') {
                // Track affected pairs
                $affectedProductWarehouse = [];

                foreach ($voucher->items as $item) {
                    $grn = $item->goodsReceiptNote;
                    if (!$grn) continue;

                    $warehouseId        = $grn->warehouse_id;
                    $productId          = $item->product_id;
                    $grnId              = $item->goods_receipt_note_id;
                    $allocatedCostTotal = (float) $item->allocated_cost;

                    if ($allocatedCostTotal <= 0 || !$warehouseId) continue;

                    // ── Revert: Remove landed cost from the specific GRN stock_transaction entry ──
                    $stockTxn = StockTransaction::where('tenant_id', $tenantId)
                        ->where('product_id', $productId)
                        ->where('warehouse_id', $warehouseId)
                        ->where('type', 'IN')
                        ->where('reference_type', 'Purchase Receipt')
                        ->where('reference_id', $grnId)
                        ->first();

                    if ($stockTxn) {
                        $batchQty     = (float) $stockTxn->quantity;
                        $perUnitExtra = $batchQty > 0 ? ($allocatedCostTotal / $batchQty) : 0.0;
                        $revertedCost = max(0.0, (float) $stockTxn->unit_cost - $perUnitExtra);

                        $stockTxn->unit_cost   = $revertedCost;
                        $stockTxn->total_value = $revertedCost * $batchQty;
                        $stockTxn->save();
                    }

                    $key = "{$productId}_{$warehouseId}";
                    $affectedProductWarehouse[$key] = [
                        'product_id'   => $productId,
                        'warehouse_id' => $warehouseId,
                    ];
                }

                // Recalculate warehouse weighted average after revert
                foreach ($affectedProductWarehouse as $pair) {
                    $productId   = $pair['product_id'];
                    $warehouseId = $pair['warehouse_id'];

                    $inTxns = StockTransaction::where('tenant_id', $tenantId)
                        ->where('product_id', $productId)
                        ->where('warehouse_id', $warehouseId)
                        ->where('type', 'IN')
                        ->where('balance_qty', '>', 0)
                        ->get();

                    $totalValue = $inTxns->sum(fn($t) => (float) $t->unit_cost * (float) $t->balance_qty);
                    $totalQty   = $inTxns->sum(fn($t) => (float) $t->balance_qty);
                    $newAvgCost = ($totalQty > 0) ? ($totalValue / $totalQty) : 0.0;

                    $stock = ProductWarehouseStock::where('tenant_id', $tenantId)
                        ->where('product_id', $productId)
                        ->where('warehouse_id', $warehouseId)
                        ->first();

                    if ($stock) {
                        $stock->unit_cost = $newAvgCost;
                        $stock->save();
                    }

                    $product = Product::find($productId);
                    if ($product) {
                        $product->unit_cost  = $newAvgCost;
                        $product->cost_price = $newAvgCost;
                        $product->save();
                    }
                }
            }

            $voucher->status = 'Cancelled';
            $voucher->save();

            return $voucher;
        });
    }

    private function calculateAndCreateItems(LandedCostVoucher $voucher, int $tenantId, array $grnIds): void
    {
        $grnItems = GoodsReceiptNoteItem::whereIn('goods_receipt_note_id', $grnIds)
            ->with(['goodsReceiptNote', 'product'])
            ->get();

        if ($grnItems->isEmpty()) {
            return;
        }

        // The cost is spread over the ACCEPTED quantity: only that went into stock (and the stock rate below is raised on it).
        // The freight of goods rejected at the gate is not capitalised (tracker item 21).
        $totalQty    = (float) $grnItems->sum('accepted_qty');
        $totalAmount = (float) $grnItems->sum(fn ($i) => (float) $i->accepted_qty * (float) $i->unit_rate);

        $expenses = $voucher->expenses;

        foreach ($grnItems as $item) {
            $qty       = (float) $item->accepted_qty;
            $unitRate  = (float) $item->unit_rate;
            $baseTotal = $qty * $unitRate;

            $allocatedCost = 0.0;

            foreach ($expenses as $exp) {
                $expAmount = (float) $exp->amount;
                $basis     = $exp->allocation_basis;

                if ($basis === 'by_amount' && $totalAmount > 0) {
                    $allocatedCost += ($baseTotal / $totalAmount) * $expAmount;
                } elseif ($basis === 'equal' && count($grnItems) > 0) {
                    $allocatedCost += $expAmount / count($grnItems);
                } else {
                    // Default: by_qty
                    if ($totalQty > 0) {
                        $allocatedCost += ($qty / $totalQty) * $expAmount;
                    }
                }
            }

            $newTotalAmount    = $baseTotal + $allocatedCost;
            $newLandedUnitCost = $qty > 0 ? ($newTotalAmount / $qty) : $unitRate;

            LandedCostItem::create([
                'tenant_id'                   => $tenantId,
                'landed_cost_voucher_id'      => $voucher->id,
                'goods_receipt_note_id'       => $item->goods_receipt_note_id,
                'goods_receipt_note_item_id'  => $item->id,
                'product_id'                  => $item->product_id,
                'quantity'                    => $qty,
                'base_unit_rate'              => $unitRate,
                'base_total_amount'           => $baseTotal,
                'allocated_cost'              => $allocatedCost,
                'new_landed_unit_cost'        => $newLandedUnitCost,
                'new_total_amount'            => $newTotalAmount,
            ]);
        }
    }

    /** Voucher date plus the days named in the transporter's payment terms ("Net 15 Days" gives 15); the voucher date when none. */
    private function dueDateForVendor($vendor, $voucherDate): string
    {
        $date = \Carbon\Carbon::parse($voucherDate);
        if ($vendor && preg_match_all('/(\d+)\s*days?/i', (string) $vendor->payment_terms, $m) && !empty($m[1])) {
            $date = $date->copy()->addDays((int) end($m[1]));
        }

        return $date->toDateString();
    }

    /**
     * The freight the PO agreed to pay separately (To Pay terms), for a GRN's accepted quantity:
     * PO freight x accepted qty / quantity ordered on the PO. Zero when the PO has no To Pay freight.
     */
    public function poFreightShare(?GoodsReceiptNote $grn, float $acceptedQty): float
    {
        $po = $grn?->purchase_order_id
            ? \App\Domains\Purchase\Models\PurchaseOrder::withoutRbacScope()->with('items')->find($grn->purchase_order_id)
            : null;
        if (!$po || strtolower((string) $po->freight_terms) !== 'to_pay' || (float) $po->freight_amount <= 0) {
            return 0.0;
        }
        $ordered = (float) $po->items->sum('quantity');

        return $ordered > 0 ? round((float) $po->freight_amount * $acceptedQty / $ordered, 2) : 0.0;
    }

    public function previewGrnItems(int $tenantId, array $grnIds): array
    {
        $grnItems = GoodsReceiptNoteItem::whereIn('goods_receipt_note_id', $grnIds)
            ->with(['goodsReceiptNote', 'product.uom'])
            ->get();

        $items = [];
        foreach ($grnItems as $item) {
            $accepted = (float) $item->accepted_qty;
            $items[] = [
                'grn_id'       => $item->goods_receipt_note_id,
                'grn_number'   => $item->goodsReceiptNote?->grn_number ?? '—',
                'product_id'   => $item->product_id,
                'product_name' => $item->product?->name ?? ($item->description ?? 'Product #' . $item->product_id),
                'sku'          => $item->product?->sku ?: 'No SKU',
                'uom'          => $item->product?->uom?->code ?? 'PCS',
                'received_qty' => (float) $item->received_qty,
                // the cost is spread over this (accepted) quantity, see calculateAndCreateItems
                'accepted_qty' => $accepted,
                'unit_rate'    => (float) $item->unit_rate,
                'total_amount' => $accepted * (float) $item->unit_rate,
                // the freight agreed on the PO (To Pay terms) for this line's accepted share, to prefill the expense amount
                'po_freight_share' => $this->poFreightShare($item->goodsReceiptNote, $accepted),
            ];
        }

        return $items;
    }
}
