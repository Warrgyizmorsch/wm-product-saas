<?php

namespace App\Domains\Inventory\Services;

use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\ScrapStock;
use Illuminate\Support\Facades\DB;

class ScrapStockService
{
    /**
     * Register a new pending scrap batch into the dedicated scrap_stocks pool.
     *
     * Each row represents 1 product, 1 UoM, 1 origin source.
     */
    public function register(int $tenantId, array $data): ScrapStock
    {
        $qty = round((float) ($data['quantity'] ?? 0), 4);
        if ($qty <= 0) {
            throw new \InvalidArgumentException('Scrap batch quantity must be greater than zero.');
        }

        $productId = (int) ($data['product_id'] ?? 0);
        if ($productId <= 0) {
            throw new \InvalidArgumentException('Product ID is required to register scrap stock.');
        }

        return DB::transaction(function () use ($tenantId, $data, $qty, $productId) {
            $product = Product::withoutGlobalScopes()->where('tenant_id', $tenantId)->find($productId);

            $costClass = ($data['cost_classification'] ?? ScrapStock::CLASS_ABNORMAL) === ScrapStock::CLASS_NORMAL
                ? ScrapStock::CLASS_NORMAL
                : ScrapStock::CLASS_ABNORMAL;

            $uomId = $data['uom_id'] ?? $product?->uom_id;
            // Normal (expected) scrap is tracked physically at ₹0 because its cost stays absorbed in FG/WIP.
            $fallbackProductCost = (float) ($product?->unit_cost ?? 0) > 0
                ? (float) $product->unit_cost
                : (float) ($product?->cost_price ?? $product?->standard_cost ?? 0);
            $unitCost = $costClass === ScrapStock::CLASS_NORMAL
                ? 0.0
                : (isset($data['unit_cost']) && $data['unit_cost'] !== null
                    ? round((float) $data['unit_cost'], 4)
                    : round($fallbackProductCost, 4));

            $scrapCode = $this->generateNextCode($tenantId);

            return ScrapStock::create([
                'tenant_id' => $tenantId,
                'company_id' => $data['company_id'] ?? company_id() ?? auth()->user()?->company_id,
                'branch_id' => $data['branch_id'] ?? branch_id() ?? auth()->user()?->branch_id,
                'scrap_code' => $scrapCode,
                'product_id' => $productId,
                'uom_id' => $uomId,
                'origin_type' => (string) ($data['origin_type'] ?? ScrapStock::ORIGIN_MES_PROCESS),
                'origin_id' => $data['origin_id'] ?? null,
                'origin_reference' => !empty($data['origin_reference']) ? mb_substr((string) $data['origin_reference'], 0, 120) : null,
                'cost_classification' => $costClass,
                'source_production_order_id' => $data['source_production_order_id'] ?? null,
                'source_warehouse_id' => $data['source_warehouse_id'] ?? null,
                'initial_qty' => $qty,
                'disposed_qty' => 0.0,
                'remaining_qty' => $qty,
                'unit_cost' => $unitCost,
                'reason' => !empty($data['reason']) ? mb_substr((string) $data['reason'], 0, 255) : null,
                'status' => ScrapStock::STATUS_PENDING,
                'recorded_by' => $data['recorded_by'] ?? auth()->id(),
                'recorded_at' => $data['recorded_at'] ?? now(),
            ]);
        });
    }

    public function generateNextCode(int $tenantId): string
    {
        $prefix = 'SCRAP-' . now()->format('Ym') . '-';
        $latest = ScrapStock::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('scrap_code', 'like', $prefix . '%')
            ->orderByDesc('id')
            ->value('scrap_code');

        $seq = 1;
        if ($latest && preg_match('/(\d+)$/', (string) $latest, $m)) {
            $seq = ((int) $m[1]) + 1;
        }

        do {
            $code = $prefix . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
            $seq++;
        } while (ScrapStock::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('scrap_code', $code)->exists());

        return $code;
    }
}
