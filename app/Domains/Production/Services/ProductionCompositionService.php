<?php

namespace App\Domains\Production\Services;

use App\Domains\Inventory\Models\Product;
use App\Domains\Production\Models\ProductionOrder;
use App\Domains\Production\Models\ProductionOrderComposition;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * P2-01 — a one-time composition for ONE production order (the BOM is not touched).
 *
 *   submit  → the order waits in "composition_pending" with no material plan (nothing can be requested yet)
 *   approve → the order becomes a draft and its material list (reservations) is the composition
 *   reject  → the order stays pending; the user Revises (submit again = the next version, the quantity may change)
 *
 * Percentage mode: kg of a line = percentage x (quantity x weight of the product made); a line's own quantity = kg / its weight (bags).
 * Manual mode: the user types the quantity of each line in its own unit (bags, kg ...).
 */
class ProductionCompositionService
{
    public function __construct(private readonly ProductionOrderService $orderService) {}

    /**
     * @param array{mode?: string, reason?: string, quantity?: float|string, items?: array<int, array{material_id: int|string, percentage?: float|string|null, quantity?: float|string|null}>} $payload
     */
    public function submit(ProductionOrder $order, array $payload, ?int $userId = null): ProductionOrderComposition
    {
        return DB::transaction(function () use ($order, $payload, $userId) {
            $order = ProductionOrder::where('tenant_id', $order->tenant_id)->lockForUpdate()->findOrFail($order->id);

            $hasVersions = ProductionOrderComposition::where('production_order_id', $order->id)->exists();
            if ($hasVersions && ! $order->compositionRejected()) {
                throw new InvalidArgumentException('A composition can be submitted again only after it was rejected.');
            }
            if (! $hasVersions && ! $order->isDraft()) {
                throw new InvalidArgumentException('A one-time composition can only be asked for a new draft order.');
            }
            if ($order->isPacking()) {
                throw new InvalidArgumentException('A packing order has no composition.');
            }

            $mode = ($payload['mode'] ?? '') === ProductionOrderComposition::MODE_PERCENTAGE
                ? ProductionOrderComposition::MODE_PERCENTAGE
                : ProductionOrderComposition::MODE_MANUAL;
            $reason = trim((string) ($payload['reason'] ?? ''));
            if ($reason === '') {
                throw new InvalidArgumentException('Give the reason for not using the template (BOM).');
            }
            $quantity = (float) ($payload['quantity'] ?? $order->quantity_ordered);
            if ($quantity <= 0) {
                throw new InvalidArgumentException('The quantity to produce must be more than zero.');
            }

            // the quantity may change in a new version: the operations are built again for it
            if ($hasVersions) {
                $this->orderService->rebuildPlanForQuantity($order, $quantity, $userId);
                $order->refresh();
            } elseif (abs($quantity - (float) $order->quantity_ordered) > 0.00005) {
                throw new InvalidArgumentException('The quantity of the composition does not match the order quantity.');
            }

            $lines = $this->buildLines($order, $mode, $quantity, (array) ($payload['items'] ?? []));

            $version = (int) ProductionOrderComposition::where('production_order_id', $order->id)->max('version') + 1;
            $composition = ProductionOrderComposition::create([
                'tenant_id' => $order->tenant_id,
                'production_order_id' => $order->id,
                'version' => $version,
                'status' => ProductionOrderComposition::STATUS_PENDING,
                'entry_mode' => $mode,
                'quantity' => $quantity,
                'reason' => $reason,
                'submitted_by' => $userId,
                'submitted_at' => now(),
            ]);
            foreach ($lines as $line) {
                $composition->items()->create($line + ['tenant_id' => $order->tenant_id]);
            }

            // nothing can be requested until the composition is approved: the BOM's material plan made on Add goes
            $this->orderService->applyCompositionReservations($order, []);
            $order->status = ProductionOrder::STATUS_COMPOSITION_PENDING;
            $order->has_custom_composition = true;
            $order->current_composition_id = $composition->id;
            $order->save();

            $this->event($order, 'Composition Submitted', "One-time composition v{$version} submitted for approval. Reason: {$reason}", $userId);

            return $composition;
        });
    }

    public function approve(ProductionOrderComposition $composition, ?int $userId = null, ?string $note = null): ProductionOrder
    {
        return DB::transaction(function () use ($composition, $userId, $note) {
            [$order, $composition] = $this->lockPending($composition);

            $composition->update([
                'status' => ProductionOrderComposition::STATUS_APPROVED,
                'decided_by' => $userId,
                'decided_at' => now(),
                'decision_note' => $note ?: null,
            ]);

            // the composition is now the material list of the order (the plan the store requests, issues and readiness read)
            $this->orderService->applyCompositionReservations($order, $composition->items()->get());
            $order->status = ProductionOrder::STATUS_DRAFT;
            $order->save();

            $this->event($order, 'Composition Approved', "One-time composition v{$composition->version} approved. The order is a draft now: request the materials.", $userId);

            return $order->fresh();
        });
    }

    public function reject(ProductionOrderComposition $composition, ?int $userId = null, ?string $note = null): ProductionOrder
    {
        $note = trim((string) $note);
        if ($note === '') {
            throw new InvalidArgumentException('Give the reason for rejecting the composition.');
        }

        return DB::transaction(function () use ($composition, $userId, $note) {
            [$order, $composition] = $this->lockPending($composition);

            $composition->update([
                'status' => ProductionOrderComposition::STATUS_REJECTED,
                'decided_by' => $userId,
                'decided_at' => now(),
                'decision_note' => $note,
            ]);

            $this->event($order, 'Composition Rejected', "One-time composition v{$composition->version} rejected: {$note}", $userId);

            return $order->fresh();
        });
    }

    /** @return array{0: ProductionOrder, 1: ProductionOrderComposition} */
    private function lockPending(ProductionOrderComposition $composition): array
    {
        $composition = ProductionOrderComposition::where('tenant_id', $composition->tenant_id)->lockForUpdate()->findOrFail($composition->id);
        $order = ProductionOrder::where('tenant_id', $composition->tenant_id)->lockForUpdate()->findOrFail($composition->production_order_id);

        if (! $composition->isPending() || (int) $order->current_composition_id !== (int) $composition->id || ! $order->isCompositionPending()) {
            throw new InvalidArgumentException('This composition is no longer waiting for a decision.');
        }

        return [$order, $composition];
    }

    /**
     * The validated lines with their quantity (own unit) and kg.
     *
     * @return array<int, array{material_id: int, uom_id: int|null, percentage: float|null, quantity: float, weight_kg: float}>
     */
    private function buildLines(ProductionOrder $order, string $mode, float $quantity, array $items): array
    {
        $items = array_values(array_filter($items, fn ($i) => ! empty($i['material_id'])));
        if ($items === []) {
            throw new InvalidArgumentException('Add at least one component to the composition.');
        }

        $target = Product::withoutGlobalScopes()->where('tenant_id', $order->tenant_id)->findOrFail($order->product_id);
        $targetWeight = (float) $target->weight;
        $totalKg = $quantity * ($targetWeight > 0 ? $targetWeight : 1.0);

        $seen = [];
        $lines = [];
        $totalPct = 0.0;
        foreach ($items as $i => $item) {
            $materialId = (int) $item['material_id'];
            $row = $i + 1;
            if (isset($seen[$materialId])) {
                throw new InvalidArgumentException("Component line {$row}: the same product is listed twice.");
            }
            $seen[$materialId] = true;
            if ($materialId === (int) $order->product_id) {
                throw new InvalidArgumentException("Component line {$row}: the product being made cannot be its own component.");
            }
            // the product picker only offers this branch's products — Product::query() carries the branch scope
            $material = Product::query()->where('tenant_id', $order->tenant_id)->find($materialId);
            if (! $material) {
                throw new InvalidArgumentException("Component line {$row}: the product was not found in this branch.");
            }
            $weight = (float) $material->weight;

            if ($mode === ProductionOrderComposition::MODE_PERCENTAGE) {
                $pct = (float) ($item['percentage'] ?? 0);
                if ($pct <= 0) {
                    throw new InvalidArgumentException("Component line {$row}: the percentage must be more than zero.");
                }
                $totalPct += $pct;
                $kg = $pct / 100 * $totalKg;
                $qty = $weight > 0 ? $kg / $weight : $kg;
            } else {
                $pct = null;
                $qty = (float) ($item['quantity'] ?? 0);
                if ($qty <= 0) {
                    throw new InvalidArgumentException("Component line {$row}: the quantity must be more than zero.");
                }
                $kg = $weight > 0 ? $qty * $weight : $qty;
            }

            $lines[] = [
                'material_id' => $materialId,
                'uom_id' => $material->uom_id ? (int) $material->uom_id : null,
                'percentage' => $pct === null ? null : round($pct, 4),
                'quantity' => round($qty, 4),
                'weight_kg' => round($kg, 4),
            ];
        }

        if ($mode === ProductionOrderComposition::MODE_PERCENTAGE && abs($totalPct - 100.0) > 0.0001) {
            throw new InvalidArgumentException('In percentage mode the components must add up to exactly 100% (now ' . rtrim(rtrim(number_format($totalPct, 4, '.', ''), '0'), '.') . '%).');
        }

        return $lines;
    }

    private function event(ProductionOrder $order, string $type, string $description, ?int $userId): void
    {
        app(ProductionEventService::class)->writeEvent($order->tenant_id, [
            'production_order_id' => $order->id,
            'event_type' => $type,
            'title' => $type,
            'description' => $description,
            'severity' => 'info',
            'event_source' => 'ProductionCompositionService',
            'triggered_by' => $userId,
        ]);
    }
}
