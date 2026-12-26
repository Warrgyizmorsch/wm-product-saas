<?php

namespace App\Domains\Accounting\Services;

use App\Domains\Accounting\Models\Journal;
use App\Domains\Accounting\Support\SystemAccount;
use App\Domains\Inventory\Models\InventoryRemnant;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\ScrapDisposal;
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
}
