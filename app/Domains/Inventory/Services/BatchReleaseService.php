<?php

namespace App\Domains\Inventory\Services;

use App\Domains\Inventory\Models\Batch;
use App\Domains\Inventory\Models\StockTransaction;
use InvalidArgumentException;

/**
 * Release status of inventory batches (lab QC, VCI PDF 6.4): production output is received as QUARANTINE and becomes RELEASED when its
 * Certificate of Analysis is released. Every other batch is released by default. A dispatch may not take stock from a quarantined batch.
 */
class BatchReleaseService
{
    public const QUARANTINE = 'quarantine';
    public const RELEASED = 'released';

    public static function quarantine(int $tenantId, ?int $batchId): void
    {
        if ($batchId) {
            Batch::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('id', $batchId)->update(['release_status' => self::QUARANTINE, 'released_at' => null]);
        }
    }

    /** Release the batch(es) of this product with this batch number. Returns how many were released. */
    public static function releaseByNumber(int $tenantId, int $productId, string $batchNumber): int
    {
        return Batch::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('product_id', $productId)->where('batch_number', $batchNumber)
            ->update(['release_status' => self::RELEASED, 'released_at' => now()]);
    }

    /**
     * Dispatch guard: walk the stock the way the outflow will use it (oldest receipt first, inside the tank when one is given) and stop if
     * the quantity would come from a quarantined batch. Returns the batch numbers the quantity would be taken from, oldest first.
     *
     * @return list<string>
     */
    public static function assertDispatchable(int $tenantId, int $productId, int $warehouseId, float $quantity, ?int $tankId = null): array
    {
        $need = $quantity;
        $lots = [];
        $rows = StockTransaction::where('tenant_id', $tenantId)->where('product_id', $productId)->where('warehouse_id', $warehouseId)
            ->where('type', 'IN')->where('balance_qty', '>', 0)
            ->when($tankId, fn ($q) => $q->where('tank_id', $tankId))
            ->orderBy('created_at')->orderBy('id')->get(['id', 'batch_id', 'balance_qty']);

        foreach ($rows as $row) {
            if ($need <= 0.00005) {
                break;
            }
            if ($row->batch_id) {
                $batch = Batch::withoutGlobalScopes()->find($row->batch_id);
                if ($batch && $batch->release_status === self::QUARANTINE) {
                    throw new InvalidArgumentException("Dispatch blocked: batch {$batch->batch_number} is in quarantine (no released Certificate of Analysis yet).");
                }
                if ($batch && !in_array($batch->batch_number, $lots, true)) {
                    $lots[] = $batch->batch_number;
                }
            }
            $need -= (float) $row->balance_qty;
        }

        return $lots;
    }

    /**
     * Ticket guard (PDF 8.1: a ticket is created only for a QC-released batch): the same walk as the dispatch guard, but the stock must
     * also be enough, and every lot it touches must be released.
     *
     * @return list<string> the batch numbers the quantity comes from
     */
    public static function releasedLotsFor(int $tenantId, int $productId, int $warehouseId, float $quantity, ?int $tankId): array
    {
        $lots = self::assertDispatchable($tenantId, $productId, $warehouseId, $quantity, $tankId);

        $onHand = (float) StockTransaction::where('tenant_id', $tenantId)->where('product_id', $productId)->where('warehouse_id', $warehouseId)
            ->where('type', 'IN')->when($tankId, fn ($q) => $q->where('tank_id', $tankId))->sum('balance_qty');
        if (round($quantity, 4) > round($onHand, 4)) {
            throw new InvalidArgumentException('Only ' . rtrim(rtrim(number_format($onHand, 4, '.', ''), '0'), '.') . ' of released stock is left in this tank, the ticket needs ' . rtrim(rtrim(number_format($quantity, 4, '.', ''), '0'), '.') . '.');
        }
        if ($lots === []) {
            throw new InvalidArgumentException('No released batch holds this product in the chosen tank.');
        }

        return $lots;
    }
}
