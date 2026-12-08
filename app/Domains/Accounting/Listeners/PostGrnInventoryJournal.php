<?php

namespace App\Domains\Accounting\Listeners;

use App\Domains\Accounting\Models\Journal;
use App\Domains\Accounting\Services\AccountResolverService;
use App\Domains\Accounting\Services\JournalService;
use App\Domains\Accounting\Services\PostingFailureRecorder;
use App\Domains\Purchase\Events\GoodsReceiptNoteApproved;
use App\Domains\Purchase\Models\PurchaseOrderItem;
use App\Domains\Purchase\Services\GoodsReceiptNoteService;
use Illuminate\Support\Facades\Log;

/**
 * A goods receipt puts the ACCEPTED quantity into stock, so the books take it in at that moment:
 * Dr Inventory / Cr GR/IR clearing (VCI journal J1). The vendor bill later clears GR/IR (PostPurchaseBillJournal).
 *
 * Only for a tenant that has a "GR/IR clearing" ledger (tracker item 21). Any other tenant keeps the older way,
 * where the bill debits Inventory, so nothing posts here for them.
 */
class PostGrnInventoryJournal
{
    public function __construct(
        private readonly JournalService $journals,
        private readonly AccountResolverService $accountResolver,
        private readonly PostingFailureRecorder $failures,
    ) {
    }

    public function handle(GoodsReceiptNoteApproved $event): void
    {
        $grn = $event->grn;
        $tenantId = (int) $grn->tenant_id;

        $grir = $this->accountResolver->resolveGrirAccount($tenantId);
        if (!$grir) {
            return;
        }

        // A subcontract receipt records the receipt only, never stock
        if ($grn->source_type === GoodsReceiptNoteService::SOURCE_SUBCONTRACT_RECEIPT) {
            return;
        }

        if ($this->journals->activePosting($tenantId, 'goods_receipt_note', (int) $grn->id) !== null) {
            return;
        }

        try {
            $grn->loadMissing('items.product', 'vendor');

            $buckets = []; // inventory ledger id => value
            foreach ($grn->items as $item) {
                $accepted = (float) $item->accepted_qty;
                if ($accepted <= 0) {
                    continue;
                }
                // Only stock lines: assets and expenses are billed to their own ledgers, services never enter stock
                if ($item->line_type && $item->line_type !== PurchaseOrderItem::LINE_TYPE_STOCK) {
                    continue;
                }
                $product = $item->product;
                if ($product && (strtolower((string) $product->item_type) === 'service' || strtolower((string) $product->type) === 'service')) {
                    continue;
                }
                if (!empty($item->production_order_operation_id)) {
                    continue;
                }

                $inventory = $this->accountResolver->resolveInventoryAccount($product ?? $item->product_id, $tenantId);
                if (!$inventory) {
                    continue;
                }
                $buckets[$inventory->id] = ($buckets[$inventory->id] ?? 0.0) + round($accepted * (float) $item->unit_rate, 2);
            }

            $total = round(array_sum($buckets), 2);
            if ($total <= 0) {
                return;
            }

            $lines = [];
            foreach ($buckets as $accountId => $amount) {
                $lines[] = [
                    'chart_of_account_id' => $accountId,
                    'debit' => round($amount, 2),
                    'credit' => 0,
                    'description' => "GRN {$grn->grn_number} - accepted quantity taken into stock",
                ];
            }
            $lines[] = [
                'chart_of_account_id' => $grir->id,
                'debit' => 0,
                'credit' => $total,
                'description' => "GR/IR - goods received, not yet invoiced (GRN {$grn->grn_number})",
            ];

            $this->journals->postOnce($lines, [
                'tenant_id' => $tenantId,
                'company_id' => $grn->company_id,
                'branch_id' => $grn->branch_id,
                'journal_date' => $grn->receipt_date ?: now(),
                'source' => Journal::SOURCE_PURCHASE,
                'reference_type' => 'goods_receipt_note',
                'reference_id' => $grn->id,
                'memo' => "Goods Receipt {$grn->grn_number} ({$grn->vendor?->name})",
            ]);
        } catch (\Throwable $e) {
            Log::error('PostGrnInventoryJournal: failed to auto-post journal', [
                'grn_id' => $grn->id,
                'error' => $e->getMessage(),
            ]);
            $this->failures->record($tenantId, GoodsReceiptNoteApproved::class, $grn, $e->getMessage());
        }
    }
}
