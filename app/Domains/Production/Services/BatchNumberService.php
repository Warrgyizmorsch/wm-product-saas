<?php

namespace App\Domains\Production\Services;

use App\Domains\Production\Models\ProductionBatch;

class BatchNumberService
{
    /**
     * Generate the next internal WIP batch number:
     * - Per-OP WIP batch: WIP-{ORDER_CLEAN}-{OP_CLEAN} (e.g. WIP-ORD2026000018-OP10)
     * - Split child WIP batch: {PARENT_WIP}-01, -02, ...
     */
    public function generateNextNumber(
        int $tenantId,
        mixed $order = null,
        ?int $productId = null,
        ?string $opLabel = null,
        ?string $parentBatchNumber = null
    ): string {
        if ($parentBatchNumber) {
            $base = str_starts_with(strtoupper($parentBatchNumber), 'WIP-')
                ? $parentBatchNumber
                : ('WIP-' . $parentBatchNumber);
            $prefix = $base . '-';
            $nextVal = ProductionBatch::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('batch_number', 'like', "{$prefix}%")
                ->count() + 1;
            $num = $prefix . str_pad((string) $nextVal, 2, '0', STR_PAD_LEFT);
            while (ProductionBatch::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('batch_number', $num)->exists()) {
                $nextVal++;
                $num = $prefix . str_pad((string) $nextVal, 2, '0', STR_PAD_LEFT);
            }
            return $num;
        }

        if ($order) {
            $orderModel = null;
            if (is_object($order) && isset($order->order_number)) {
                $orderModel = $order;
            } elseif (is_numeric($order)) {
                $orderModel = ProductionBatch::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->find($order)?->order;
                if (!$orderModel) {
                    $orderModel = \App\Domains\Production\Models\ProductionOrder::withoutGlobalScopes()->find($order);
                }
            }

            if ($orderModel && $orderModel->order_number) {
                $orderClean = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $orderModel->order_number));
                $opClean = $opLabel ? strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $opLabel)) : null;
                if ($opClean) {
                    $candidate = "WIP-{$orderClean}-{$opClean}";
                    if (!ProductionBatch::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('batch_number', $candidate)->exists()) {
                        return $candidate;
                    }
                    $prefix = $candidate . '-';
                } else {
                    $prefix = "WIP-{$orderClean}-";
                }

                $count = ProductionBatch::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('batch_number', 'like', "{$prefix}%")
                    ->count();

                $nextVal = $count + 1;
                $num = $prefix . str_pad((string) $nextVal, 2, '0', STR_PAD_LEFT);

                while (ProductionBatch::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('batch_number', $num)
                    ->exists()
                ) {
                    $nextVal++;
                    $num = $prefix . str_pad((string) $nextVal, 2, '0', STR_PAD_LEFT);
                }

                return $num;
            }
        }

        $year   = date('Y');
        $prefix = "WIP-{$year}-";

        $latest = ProductionBatch::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('batch_number', 'like', "{$prefix}%")
            ->orderBy('id', 'desc')
            ->lockForUpdate()
            ->first();

        if (!$latest) {
            $num = $prefix . str_pad('1', 6, '0', STR_PAD_LEFT);
        } else {
            $numericPart = substr($latest->batch_number, strlen($prefix));

            if (is_numeric($numericPart)) {
                $nextVal = (int) $numericPart + 1;
                $len     = max(6, strlen($numericPart));
                $num     = $prefix . str_pad((string) $nextVal, $len, '0', STR_PAD_LEFT);
            } else {
                $num = $prefix . mt_rand(100000, 999999);
            }
        }

        while (ProductionBatch::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('batch_number', $num)
            ->exists()
        ) {
            $numericPart = substr($num, strlen($prefix));
            if (is_numeric($numericPart)) {
                $nextVal = (int) $numericPart + 1;
                $len     = max(6, strlen($numericPart));
                $num     = $prefix . str_pad((string) $nextVal, $len, '0', STR_PAD_LEFT);
            } else {
                $num = $prefix . mt_rand(100000, 999999);
            }
        }

        return $num;
    }

    /**
     * Generate Finished Goods inventory batch number matching Purchase/GRN format:
     * BAT-{SKU_CLEAN}-{01} (e.g. BAT-GAFGBS01-01).
     */
    public function generateFgInventoryBatchNumber(int $tenantId, ?\App\Domains\Inventory\Models\Product $product): string
    {
        $code = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) ($product?->sku ?: 'LOT')));
        if ($code === '') {
            $code = 'LOT';
        }
        $prefix = "BAT-{$code}-";
        $nextVal = \App\Domains\Inventory\Models\Batch::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('batch_number', 'like', "{$prefix}%")
            ->count() + 1;
        $num = $prefix . str_pad((string) $nextVal, 2, '0', STR_PAD_LEFT);
        while (\App\Domains\Inventory\Models\Batch::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('batch_number', $num)
            ->exists()
        ) {
            $nextVal++;
            $num = $prefix . str_pad((string) $nextVal, 2, '0', STR_PAD_LEFT);
        }
        return $num;
    }
}
