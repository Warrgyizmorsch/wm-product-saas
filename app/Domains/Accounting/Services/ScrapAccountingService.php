<?php

namespace App\Domains\Accounting\Services;

use App\Domains\Accounting\Models\Journal;
use App\Domains\Accounting\Support\SystemAccount;
use App\Domains\Inventory\Models\InventoryRemnant;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\ScrapDisposal;
use App\Domains\Inventory\Models\ScrapStock;
use App\Domains\Production\Models\ProductionOrderReceipt;
use Illuminate\Support\Facades\Log;

/**
 * Centralised GL posting helpers for the Scrap Inventory & Disposal lifecycle:
 *
 *  - Stage 1 (Remnant -> Scrap Inventory): Dr Scrap Inventory (1205) / Cr Inventory (product or 1200)
 *  - Stage 2 (Write-Off or Sale Invoice Posted): Dr Scrap & Spoilage Loss (5940) / Cr Scrap Inventory (1205)
 *
 * Normal scrap (cost_classification = 'normal', unit_cost = 0) naturally skips
 * asset-clearing entries because its cost stayed absorbed in Finished Goods / WIP.
 */
class ScrapAccountingService
{
    public function __construct(
        private readonly JournalService $journalService,
        private readonly SystemAccountService $systemAccounts,
        private readonly AccountResolverService $accountResolver,
        private readonly PostingFailureRecorder $failures,
    ) {}

    public function postRemnantRegisteredFromWip(InventoryRemnant $remnant, float $remnantValue): ?Journal
    {
        $amount = round($remnantValue, 2);
        if ($amount <= 0 || empty($remnant->source_production_order_id)) {
            return null;
        }

        $tenantId = (int) $remnant->tenant_id;
        if ($this->journalService->activePosting($tenantId, 'RemnantRegister', $remnant->id) !== null) {
            return null;
        }

        try {
            $product = $remnant->product ?? Product::withoutGlobalScopes()->find($remnant->product_id);
            $inventory = $this->accountResolver->resolveInventoryAccount($product, $tenantId);
            $wip = $this->accountResolver->resolveAccount(
                identifier: null,
                tenantId: $tenantId,
                fallbackCode: '1204',
                fallbackType: \App\Domains\Accounting\Models\ChartOfAccount::TYPE_ASSET,
            );

            if (!$inventory || !$wip) {
                $msg = 'Missing Inventory (1200) or Work-in-Progress (1204) account.';
                $this->failures->record($tenantId, 'RemnantRegister', $remnant, $msg);
                return null;
            }

            $companyId = $remnant->company_id ?? company_id() ?? auth()->user()?->company_id;
            $branchId = $remnant->branch_id ?? branch_id() ?? auth()->user()?->branch_id;

            return $this->journalService->postOnce([
                [
                    'chart_of_account_id' => $inventory->id,
                    'debit' => $amount,
                    'credit' => 0,
                    'description' => "Remnant returned to Inventory ({$remnant->remnant_code})",
                ],
                [
                    'chart_of_account_id' => $wip->id,
                    'debit' => 0,
                    'credit' => $amount,
                    'description' => "Remnant cost reduced from WIP (WO #{$remnant->source_production_order_id})",
                ],
            ], [
                'tenant_id' => $tenantId,
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'journal_date' => now(),
                'source' => Journal::SOURCE_PRODUCTION,
                'reference_type' => 'RemnantRegister',
                'reference_id' => $remnant->id,
                'memo' => "Remnant {$remnant->remnant_code} saved from WO #{$remnant->source_production_order_id}",
            ]);
        } catch (\Throwable $e) {
            Log::warning("ScrapAccountingService: remnant register journal failed: " . $e->getMessage(), [
                'remnant_id' => $remnant->id,
            ]);
            $this->failures->record($tenantId, 'RemnantRegister', $remnant, $e->getMessage());
            return null;
        }
    }

    public function postRemnantConsumedToWip(InventoryRemnant $remnant, float $consumedValue, ?int $orderId, int $consumptionId): ?Journal
    {
        $amount = round($consumedValue, 2);
        if ($amount <= 0) {
            return null;
        }

        $tenantId = (int) $remnant->tenant_id;
        if ($this->journalService->activePosting($tenantId, 'RemnantConsume', $consumptionId) !== null) {
            return null;
        }

        try {
            $product = $remnant->product ?? Product::withoutGlobalScopes()->find($remnant->product_id);
            $inventory = $this->accountResolver->resolveInventoryAccount($product, $tenantId);
            $wip = $this->accountResolver->resolveAccount(
                identifier: null,
                tenantId: $tenantId,
                fallbackCode: '1204',
                fallbackType: \App\Domains\Accounting\Models\ChartOfAccount::TYPE_ASSET,
            );

            if (!$inventory || !$wip) {
                $msg = 'Missing Inventory (1200) or Work-in-Progress (1204) account.';
                $this->failures->record($tenantId, 'RemnantConsume', $remnant, $msg);
                return null;
            }

            $companyId = $remnant->company_id ?? company_id() ?? auth()->user()?->company_id;
            $branchId = $remnant->branch_id ?? branch_id() ?? auth()->user()?->branch_id;

            return $this->journalService->postOnce([
                [
                    'chart_of_account_id' => $wip->id,
                    'debit' => $amount,
                    'credit' => 0,
                    'description' => "Remnant consumed in WIP ({$remnant->remnant_code}" . ($orderId ? ", WO #{$orderId}" : '') . ")",
                ],
                [
                    'chart_of_account_id' => $inventory->id,
                    'debit' => 0,
                    'credit' => $amount,
                    'description' => "Remnant issued from Inventory ({$remnant->remnant_code})",
                ],
            ], [
                'tenant_id' => $tenantId,
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'journal_date' => now(),
                'source' => Journal::SOURCE_PRODUCTION,
                'reference_type' => 'RemnantConsume',
                'reference_id' => $consumptionId,
                'memo' => "Remnant {$remnant->remnant_code} consumed" . ($orderId ? " for WO #{$orderId}" : ''),
            ]);
        } catch (\Throwable $e) {
            Log::warning("ScrapAccountingService: remnant consume journal failed: " . $e->getMessage(), [
                'remnant_id' => $remnant->id,
                'consumption_id' => $consumptionId,
            ]);
            $this->failures->record($tenantId, 'RemnantConsume', $remnant, $e->getMessage());
            return null;
        }
    }

    public function postRemnantScrapToInventory(InventoryRemnant $remnant, float $scrapCost): ?Journal
    {
        $amount = round($scrapCost, 2);
        if ($amount <= 0) {
            return null;
        }

        $tenantId = (int) $remnant->tenant_id;
        if ($this->journalService->activePosting($tenantId, 'RemnantScrap', $remnant->id) !== null) {
            return null;
        }

        try {
            $product = $remnant->product ?? Product::withoutGlobalScopes()->find($remnant->product_id);
            $scrapInventory = $this->systemAccounts->get(SystemAccount::SCRAP_INVENTORY, $tenantId);
            $inventory = $this->accountResolver->resolveInventoryAccount($product, $tenantId);

            if (!$scrapInventory || !$inventory) {
                $msg = 'Missing Scrap Inventory (1205) or Inventory (1200) account.';
                Log::warning("ScrapAccountingService: {$msg}", ['remnant_id' => $remnant->id]);
                $this->failures->record($tenantId, 'RemnantScrap', $remnant, $msg);
                return null;
            }

            $companyId = $remnant->company_id ?? company_id() ?? auth()->user()?->company_id;
            $branchId = $remnant->branch_id ?? branch_id() ?? auth()->user()?->branch_id;

            return $this->journalService->postOnce([
                [
                    'chart_of_account_id' => $scrapInventory->id,
                    'debit' => $amount,
                    'credit' => 0,
                    'description' => "Remnant scrapped to Scrap Inventory ({$remnant->remnant_code})",
                ],
                [
                    'chart_of_account_id' => $inventory->id,
                    'debit' => 0,
                    'credit' => $amount,
                    'description' => "Remnant removed from Inventory ({$remnant->remnant_code})",
                ],
            ], [
                'tenant_id' => $tenantId,
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'journal_date' => now(),
                'source' => Journal::SOURCE_INVENTORY,
                'reference_type' => 'RemnantScrap',
                'reference_id' => $remnant->id,
                'memo' => "Remnant {$remnant->remnant_code} moved to Scrap Inventory",
            ]);
        } catch (\Throwable $e) {
            Log::warning("ScrapAccountingService: remnant scrap journal failed: " . $e->getMessage(), [
                'remnant_id' => $remnant->id,
            ]);
            $this->failures->record($tenantId, 'RemnantScrap', $remnant, $e->getMessage());
            return null;
        }
    }

    public function postScrapDisposalClearing(ScrapDisposal $disposal, string $reasonNote = ''): ?Journal
    {
        $amount = round((float) $disposal->total_cost, 2);
        if ($amount <= 0) {
            // Normal scrap (₹0 face value) or zero-cost batches need no asset-clearing entry.
            return null;
        }

        $tenantId = (int) $disposal->tenant_id;
        if ($this->journalService->activePosting($tenantId, 'ScrapDisposal', $disposal->id) !== null) {
            return null;
        }

        try {
            $scrapLoss = $this->systemAccounts->get(SystemAccount::SCRAP_LOSS_EXPENSE, $tenantId)
                ?? $this->systemAccounts->get(SystemAccount::OTHER_EXPENSE, $tenantId);
            $scrapInventory = $this->systemAccounts->get(SystemAccount::SCRAP_INVENTORY, $tenantId);

            if (!$scrapLoss || !$scrapInventory) {
                $msg = 'Missing Scrap & Spoilage Loss (5940) or Scrap Inventory (1205) account.';
                Log::warning("ScrapAccountingService: {$msg}", ['scrap_disposal_id' => $disposal->id]);
                $this->failures->record($tenantId, 'ScrapDisposal', $disposal, $msg);
                return null;
            }

            $companyId = $disposal->company_id ?? company_id() ?? auth()->user()?->company_id;
            $branchId = $disposal->branch_id ?? branch_id() ?? auth()->user()?->branch_id;
            $label = $disposal->mode === ScrapDisposal::MODE_SOLD
                ? "Cost of scrap sold ({$disposal->disposal_number})"
                : "Scrap write-off ({$disposal->disposal_number})" . ($reasonNote ? " — {$reasonNote}" : '');

            return $this->journalService->postOnce([
                [
                    'chart_of_account_id' => $scrapLoss->id,
                    'debit' => $amount,
                    'credit' => 0,
                    'description' => $label,
                ],
                [
                    'chart_of_account_id' => $scrapInventory->id,
                    'debit' => 0,
                    'credit' => $amount,
                    'description' => "Cleared from Scrap Inventory ({$disposal->disposal_number})",
                ],
            ], [
                'tenant_id' => $tenantId,
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'journal_date' => $disposal->disposal_date ?? now(),
                'source' => Journal::SOURCE_INVENTORY,
                'reference_type' => 'ScrapDisposal',
                'reference_id' => $disposal->id,
                'memo' => $label,
            ]);
        } catch (\Throwable $e) {
            Log::warning("ScrapAccountingService: disposal clearing journal failed: " . $e->getMessage(), [
                'scrap_disposal_id' => $disposal->id,
            ]);
            $this->failures->record($tenantId, 'ScrapDisposal', $disposal, $e->getMessage());
            return null;
        }
    }

    public function reverseScrapDisposalClearing(ScrapDisposal $disposal, string $reasonNote = ''): ?Journal
    {
        $amount = round((float) $disposal->total_cost, 2);
        if ($amount <= 0) {
            return null;
        }

        $tenantId = (int) $disposal->tenant_id;
        // Only reverse if the forward clearing journal was actually posted.
        if ($this->journalService->activePosting($tenantId, 'ScrapDisposal', $disposal->id) === null) {
            return null;
        }
        if ($this->journalService->activePosting($tenantId, 'ScrapDisposalReversal', $disposal->id) !== null) {
            return null;
        }

        try {
            $scrapLoss = $this->systemAccounts->get(SystemAccount::SCRAP_LOSS_EXPENSE, $tenantId)
                ?? $this->systemAccounts->get(SystemAccount::OTHER_EXPENSE, $tenantId);
            $scrapInventory = $this->systemAccounts->get(SystemAccount::SCRAP_INVENTORY, $tenantId);

            if (!$scrapLoss || !$scrapInventory) {
                $msg = 'Missing Scrap & Spoilage Loss (5940) or Scrap Inventory (1205) account.';
                $this->failures->record($tenantId, 'ScrapDisposalReversal', $disposal, $msg);
                return null;
            }

            $companyId = $disposal->company_id ?? company_id() ?? auth()->user()?->company_id;
            $branchId = $disposal->branch_id ?? branch_id() ?? auth()->user()?->branch_id;
            $label = "Scrap disposal reversed ({$disposal->disposal_number})" . ($reasonNote ? " — {$reasonNote}" : '');

            return $this->journalService->postOnce([
                [
                    'chart_of_account_id' => $scrapInventory->id,
                    'debit' => $amount,
                    'credit' => 0,
                    'description' => "Restored to Scrap Inventory ({$disposal->disposal_number})",
                ],
                [
                    'chart_of_account_id' => $scrapLoss->id,
                    'debit' => 0,
                    'credit' => $amount,
                    'description' => $label,
                ],
            ], [
                'tenant_id' => $tenantId,
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'journal_date' => now(),
                'source' => Journal::SOURCE_INVENTORY,
                'reference_type' => 'ScrapDisposalReversal',
                'reference_id' => $disposal->id,
                'memo' => $label,
            ]);
        } catch (\Throwable $e) {
            Log::warning("ScrapAccountingService: disposal reversal journal failed: " . $e->getMessage(), [
                'scrap_disposal_id' => $disposal->id,
            ]);
            $this->failures->record($tenantId, 'ScrapDisposalReversal', $disposal, $e->getMessage());
            return null;
        }
    }

    public function postMaterialReturnToInventory(
        int $tenantId,
        ?int $companyId,
        ?int $branchId,
        int $productId,
        int $orderId,
        int $issueId,
        float $returnCost
    ): ?Journal {
        $amount = round($returnCost, 2);
        if ($amount <= 0) {
            return null;
        }

        if ($this->journalService->activePosting($tenantId, 'ProductionMaterialReturn', $issueId) !== null) {
            return null;
        }

        try {
            $product = Product::withoutGlobalScopes()->find($productId);
            $inventory = $this->accountResolver->resolveInventoryAccount($product, $tenantId);
            $wip = $this->accountResolver->resolveAccount(
                identifier: null,
                tenantId: $tenantId,
                fallbackCode: '1204',
                fallbackType: \App\Domains\Accounting\Models\ChartOfAccount::TYPE_ASSET,
            );

            if (!$inventory || !$wip) {
                Log::warning('ScrapAccountingService: missing Inventory/WIP account for material return', ['issue_id' => $issueId]);
                return null;
            }

            return $this->journalService->postOnce([
                [
                    'chart_of_account_id' => $inventory->id,
                    'debit' => $amount,
                    'credit' => 0,
                    'description' => "Material returned to Inventory from WO #{$orderId}",
                ],
                [
                    'chart_of_account_id' => $wip->id,
                    'debit' => 0,
                    'credit' => $amount,
                    'description' => "Material return reducing WIP (WO #{$orderId})",
                ],
            ], [
                'tenant_id' => $tenantId,
                'company_id' => $companyId ?? company_id() ?? auth()->user()?->company_id,
                'branch_id' => $branchId ?? branch_id() ?? auth()->user()?->branch_id,
                'journal_date' => now(),
                'source' => Journal::SOURCE_PRODUCTION,
                'reference_type' => 'ProductionMaterialReturn',
                'reference_id' => $issueId,
                'memo' => "Material returned from Production Order #{$orderId}",
            ]);
        } catch (\Throwable $e) {
            Log::warning('ScrapAccountingService: material return journal failed: ' . $e->getMessage(), ['issue_id' => $issueId]);
            return null;
        }
    }

    public function postProductionScrapFromWip(ScrapStock $scrapStock): ?Journal
    {
        if ($scrapStock->cost_classification === ScrapStock::CLASS_NORMAL) {
            return null;
        }

        $amount = round((float) $scrapStock->initial_qty * (float) $scrapStock->unit_cost, 2);
        if ($amount <= 0) {
            return null;
        }

        $tenantId = (int) $scrapStock->tenant_id;
        if ($this->journalService->activePosting($tenantId, 'ProductionScrapWip', $scrapStock->id) !== null) {
            return null;
        }

        try {
            $scrapInventory = $this->systemAccounts->get(SystemAccount::SCRAP_INVENTORY, $tenantId);
            $wip = $this->accountResolver->resolveAccount(
                identifier: null,
                tenantId: $tenantId,
                fallbackCode: '1204',
                fallbackType: \App\Domains\Accounting\Models\ChartOfAccount::TYPE_ASSET,
            );

            if (!$scrapInventory || !$wip) {
                $this->failures->record($tenantId, 'ProductionScrapWip', $scrapStock, 'Missing Scrap Inventory (1205) or WIP (1204) account.');
                return null;
            }

            return $this->journalService->postOnce([
                [
                    'chart_of_account_id' => $scrapInventory->id,
                    'debit' => $amount,
                    'credit' => 0,
                    'description' => "Abnormal production scrap ({$scrapStock->scrap_code})",
                ],
                [
                    'chart_of_account_id' => $wip->id,
                    'debit' => 0,
                    'credit' => $amount,
                    'description' => "Abnormal scrap removed from WIP ({$scrapStock->scrap_code})",
                ],
            ], [
                'tenant_id' => $tenantId,
                'company_id' => $scrapStock->company_id ?? company_id() ?? auth()->user()?->company_id,
                'branch_id' => $scrapStock->branch_id ?? branch_id() ?? auth()->user()?->branch_id,
                'journal_date' => now(),
                'source' => Journal::SOURCE_PRODUCTION,
                'reference_type' => 'ProductionScrapWip',
                'reference_id' => $scrapStock->id,
                'memo' => "Production scrap {$scrapStock->scrap_code} moved from WIP to Scrap Inventory",
            ]);
        } catch (\Throwable $e) {
            Log::warning('ScrapAccountingService: production scrap journal failed: ' . $e->getMessage(), ['scrap_stock_id' => $scrapStock->id]);
            $this->failures->record($tenantId, 'ProductionScrapWip', $scrapStock, $e->getMessage());
            return null;
        }
    }

    public function postFinishedGoodsReceiptFromWip(ProductionOrderReceipt $receipt, float $totalCost): ?Journal
    {
        $amount = round($totalCost, 2);
        if ($amount <= 0) {
            return null;
        }

        $tenantId = (int) $receipt->tenant_id;
        if ($this->journalService->activePosting($tenantId, 'ProductionFgReceipt', $receipt->id) !== null) {
            return null;
        }

        try {
            $product = Product::withoutGlobalScopes()->find($receipt->product_id);
            $fgAccount = $this->accountResolver->resolveInventoryAccount($product, $tenantId)
                ?? $this->accountResolver->resolveAccount(
                    identifier: null,
                    tenantId: $tenantId,
                    fallbackCode: '1201',
                    fallbackType: \App\Domains\Accounting\Models\ChartOfAccount::TYPE_ASSET,
                );
            $wip = $this->accountResolver->resolveAccount(
                identifier: null,
                tenantId: $tenantId,
                fallbackCode: '1204',
                fallbackType: \App\Domains\Accounting\Models\ChartOfAccount::TYPE_ASSET,
            );

            if (!$fgAccount || !$wip) {
                $this->failures->record($tenantId, 'ProductionFgReceipt', $receipt, 'Missing Finished Goods (1201) or WIP (1204) account.');
                return null;
            }

            return $this->journalService->postOnce([
                [
                    'chart_of_account_id' => $fgAccount->id,
                    'debit' => $amount,
                    'credit' => 0,
                    'description' => "Finished goods received from WO #{$receipt->production_order_id}",
                ],
                [
                    'chart_of_account_id' => $wip->id,
                    'debit' => 0,
                    'credit' => $amount,
                    'description' => "WIP cleared on FG receipt (WO #{$receipt->production_order_id})",
                ],
            ], [
                'tenant_id' => $tenantId,
                'company_id' => $receipt->company_id ?? company_id() ?? auth()->user()?->company_id,
                'branch_id' => $receipt->branch_id ?? branch_id() ?? auth()->user()?->branch_id,
                'journal_date' => now(),
                'source' => Journal::SOURCE_PRODUCTION,
                'reference_type' => 'ProductionFgReceipt',
                'reference_id' => $receipt->id,
                'memo' => "Finished goods receipt for Production Order #{$receipt->production_order_id}",
            ]);
        } catch (\Throwable $e) {
            Log::warning('ScrapAccountingService: FG receipt journal failed: ' . $e->getMessage(), ['receipt_id' => $receipt->id]);
            $this->failures->record($tenantId, 'ProductionFgReceipt', $receipt, $e->getMessage());
            return null;
        }
    }
}
