<?php

namespace App\Domains\Inventory\Services;

use App\Domains\Inventory\Models\MarketPrice;
use App\Domains\Inventory\Models\Product;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Weekly market prices of joint products. Entered per week (week_start = Monday), then approved by the managing director.
 * The latest APPROVED price on or before a date is the "sales value at split-off" for the joint cost allocation.
 * Every query names the tenant, so commands and seeders work without a tenant context.
 */
class MarketPriceService
{
    /** The Monday of the week the date falls in, as a Carbon at 00:00. */
    public static function monday(Carbon|string $date): Carbon
    {
        return Carbon::parse($date)->startOfDay()->startOfWeek(Carbon::MONDAY);
    }

    /** The latest approved price on or before the date: ['price' => float, 'week_start' => 'Y-m-d'], or null if there is none. */
    public function approvedPrice(int $tenantId, int $productId, Carbon|string $date): ?array
    {
        return $this->approvedPrices($tenantId, [$productId], $date)[$productId] ?? null;
    }

    /** productId => ['price' => float, 'week_start' => 'Y-m-d'] for the products that have an approved price on or before the date. */
    public function approvedPrices(int $tenantId, array $productIds, Carbon|string $date): array
    {
        $productIds = array_values(array_unique(array_map('intval', $productIds)));
        if ($productIds === []) {
            return [];
        }

        $rows = MarketPrice::where('tenant_id', $tenantId)
            ->whereIn('product_id', $productIds)
            ->where('status', MarketPrice::STATUS_APPROVED)
            ->where('week_start', '<=', Carbon::parse($date)->toDateString())
            ->orderByDesc('week_start')
            ->get(['product_id', 'week_start', 'price']);

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row->product_id] ??= [
                'price' => (float) $row->price,
                'week_start' => $row->week_start->toDateString(),
            ];
        }

        return $result;
    }

    /**
     * Save the prices of one week (productId => price). A blank price is skipped. Pending and rejected rows are
     * replaced (and become pending again); an approved row is never changed.
     *
     * @return int how many prices were saved
     */
    public function save(int $tenantId, string $weekStart, array $prices, ?int $userId, ?string $remarks): int
    {
        $week = self::monday($weekStart)->toDateString();
        $remarks = ($remarks = trim((string) $remarks)) === '' ? null : $remarks;

        $clean = [];
        foreach ($prices as $productId => $price) {
            if ($price === null || trim((string) $price) === '') {
                continue;
            }
            if (!is_numeric($price) || (float) $price <= 0) {
                throw new InvalidArgumentException('Every price must be a number greater than zero.');
            }
            $clean[(int) $productId] = (float) $price;
        }
        if ($clean === []) {
            throw new InvalidArgumentException('Enter at least one price.');
        }

        $products = Product::where('tenant_id', $tenantId)->where('type', 'joint_product')
            ->whereIn('id', array_keys($clean))->get()->keyBy('id');

        return DB::transaction(function () use ($tenantId, $week, $clean, $products, $userId, $remarks) {
            foreach ($clean as $productId => $price) {
                $product = $products->get($productId);
                if (!$product) {
                    throw new InvalidArgumentException('Only joint products can have a market price (product #' . $productId . ' is not one).');
                }

                $row = MarketPrice::where('tenant_id', $tenantId)->where('product_id', $productId)->where('week_start', $week)->first();
                if ($row && $row->status === MarketPrice::STATUS_APPROVED) {
                    throw new InvalidArgumentException("The price of {$product->name} for the week of {$week} is already approved and cannot be changed.");
                }

                $values = [
                    'price' => $price,
                    'status' => MarketPrice::STATUS_PENDING,
                    'remarks' => $remarks,
                    'entered_by' => $userId,
                    'approved_by' => null,
                    'approved_at' => null,
                ];

                if ($row) {
                    $row->update($values);
                } else {
                    MarketPrice::create($values + [
                        'tenant_id' => $tenantId,
                        'company_id' => $product->company_id,
                        'branch_id' => $product->branch_id,
                        'product_id' => $productId,
                        'week_start' => $week,
                    ]);
                }
            }

            return count($clean);
        });
    }

    /**
     * Approve or reject every PENDING price of the week. A rejection needs a reason (kept in the remarks).
     *
     * @return int how many prices were decided
     */
    public function decide(int $tenantId, string $weekStart, bool $approve, ?int $userId, ?string $reason): int
    {
        $week = self::monday($weekStart)->toDateString();
        $reason = trim((string) $reason);
        if (!$approve && $reason === '') {
            throw new InvalidArgumentException('Give a reason when rejecting the prices.');
        }

        $pending = MarketPrice::where('tenant_id', $tenantId)->where('week_start', $week)->where('status', MarketPrice::STATUS_PENDING);
        if (!$pending->exists()) {
            throw new InvalidArgumentException('There are no pending prices for the week of ' . $week . '.');
        }

        $values = [
            'status' => $approve ? MarketPrice::STATUS_APPROVED : MarketPrice::STATUS_REJECTED,
            'approved_by' => $userId,
            'approved_at' => now(),
        ];
        if (!$approve) {
            $values['remarks'] = $reason;
        }

        return $pending->update($values);
    }

    /**
     * Approved market prices keyed by product_id in display currency for form-side rate comparison.
     *
     * @param iterable<int, Product> $products
     * @return array<int, array{price: float, week_start: string, name: string}>
     */
    public function approvedMapForProducts(int $tenantId, iterable $products, Carbon|string $date): array
    {
        $byId = collect($products)->keyBy('id');
        if ($byId->isEmpty()) {
            return [];
        }

        $approved = $this->approvedPrices($tenantId, $byId->keys()->all(), $date);
        $map = [];
        foreach ($approved as $productId => $row) {
            $map[$productId] = [
                'price' => round((float) convert_from_base($row['price']), 2),
                'week_start' => $row['week_start'],
                'name' => (string) ($byId->get($productId)?->name ?? "Product #{$productId}"),
            ];
        }

        return $map;
    }

    /**
     * Return human-readable warning messages for any line whose unit price differs from the approved weekly market price.
     *
     * @param iterable<int, mixed> $items
     * @return list<string>
     */
    public function mismatchWarnings(int $tenantId, iterable $items, Carbon|string $date, bool $pricesInBase = true): array
    {
        $rows = collect($items)->values();
        $productIds = $rows->map(fn ($item) => (int) data_get($item, 'product_id'))->filter()->unique()->values()->all();
        if ($productIds === []) {
            return [];
        }

        $approved = $this->approvedPrices($tenantId, $productIds, $date);
        if ($approved === []) {
            return [];
        }

        $productNames = Product::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereIn('id', array_keys($approved))
            ->pluck('name', 'id');

        $warnings = [];
        foreach ($rows as $item) {
            $productId = (int) data_get($item, 'product_id');
            if (! $productId || ! isset($approved[$productId])) {
                continue;
            }

            $rawRate = (float) data_get($item, 'unit_price', 0);
            $enteredRate = $pricesInBase ? round((float) convert_from_base($rawRate), 2) : round($rawRate, 2);
            $marketRate = round((float) convert_from_base($approved[$productId]['price']), 2);

            if (abs($enteredRate - $marketRate) > 0.01) {
                $name = data_get($item, 'product.name')
                    ?: data_get($item, 'item_name')
                    ?: data_get($item, 'product_name')
                    ?: ($productNames[$productId] ?? "Product #{$productId}");

                $warnings[] = "{$name}: rate " . number_format($enteredRate, 2) . ' differs from approved market rate ' . number_format($marketRate, 2) . " (week of {$approved[$productId]['week_start']}).";
            }
        }

        return $warnings;
    }
}
