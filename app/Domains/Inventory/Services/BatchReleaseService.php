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
     * Dispatch guard: walk the stock the way the outflow will use it (oldest receipt first) and stop if the quantity would come from a
     * quarantined batch.
     */
    public static function assertDispatchable(int $tenantId, int $productId, int $warehouseId, float $quantity): void
    {
        $need = $quantity;
        $rows = StockTransaction::where('tenant_id', $tenantId)->where('product_id', $productId)->where('warehouse_id', $warehouseId)
            ->where('type', 'IN')->where('balance_qty', '>', 0)->orderBy('created_at')->orderBy('id')->get(['id', 'batch_id', 'balance_qty']);

        foreach ($rows as $row) {
            if ($need <= 0.00005) {
                return;
            }
            if ($row->batch_id) {
                $batch = Batch::withoutGlobalScopes()->find($row->batch_id);
                if ($batch && $batch->release_status === self::QUARANTINE) {
                    throw new InvalidArgumentException("Dispatch blocked: batch {$batch->batch_number} is in quarantine (no released Certificate of Analysis yet).");
                }
            }
            $need -= (float) $row->balance_qty;
        }
    }
}
