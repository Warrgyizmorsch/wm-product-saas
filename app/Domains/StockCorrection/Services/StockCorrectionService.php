<?php

namespace App\Domains\StockCorrection\Services;

use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Services\StockService;
use App\Domains\Production\Models\ProductionOrder;
use App\Domains\Production\Models\ProductionQualityPlan;
use App\Domains\Production\Services\ProductionEventService;
use App\Domains\Production\Services\QualityInspectionService;
use App\Domains\Purchase\Models\PurchaseOrder;
use App\Domains\StockCorrection\Models\StockCorrection;
use App\Domains\StockCorrection\Models\StockCorrectionProcessLog;
use App\Domains\StockCorrection\Models\StockCorrectionQc;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * P2-04 — Stock Correction.
 *
 *   draft -> submitted -> approved -> (one-time process, QC after) -> completed   (stock moves on completed)
 *            |-> rejected (editable, send again)        |-> blocked when a QC failed (scrap it, or cancel)
 *
 * Product correction: stock of A becomes stock of B (linked to a production order or a purchase order, limited to that order's quantity).
 * Repack: the same kg in another pack size of the SAME product family.
 */
class StockCorrectionService
{
    /** Create (or, for a draft / rejected request, change) a correction. */
    public function save(?StockCorrection $c, array $data, int $tenantId, ?int $userId): StockCorrection
    {
        if ($c && ! $c->isEditable()) {
            throw new InvalidArgumentException('Only a draft or rejected correction can be changed.');
        }

        return DB::transaction(function () use ($c, $data, $tenantId, $userId) {
            $type = ($data['type'] ?? '') === StockCorrection::TYPE_REPACK ? StockCorrection::TYPE_REPACK : StockCorrection::TYPE_PRODUCT;
            $fields = $type === StockCorrection::TYPE_REPACK
                ? $this->repackFields($data, $tenantId)
                : $this->productFields($data, $tenantId);

            $cost = $data['extra_cost'] ?? null;
            $fields += [
                'type' => $type,
                'warehouse_id' => (int) $data['warehouse_id'],
                'extra_cost' => ($cost === null || $cost === '') ? null : max(0.0, (float) $cost),
                'reason' => trim((string) ($data['reason'] ?? '')) ?: null,
                'process_required' => ! empty($data['process_required']),
                'process_description' => ! empty($data['process_required']) ? (trim((string) ($data['process_description'] ?? '')) ?: null) : null,
            ];
            if (! empty($fields['process_required']) && empty($fields['process_description'])) {
                throw new InvalidArgumentException('Describe the process that is needed.');
            }

            if ($c) {
                $c->update($fields + ['status' => StockCorrection::STATUS_DRAFT, 'decision_note' => null]);
            } else {
                $c = StockCorrection::create($fields + [
                    'tenant_id' => $tenantId,
                    'status' => StockCorrection::STATUS_DRAFT,
                    'requested_by' => $userId,
                    'process_status' => 'none',
                ]);
                $c->update(['correction_number' => 'SC-' . str_pad((string) $c->id, 5, '0', STR_PAD_LEFT)]);
            }

            $this->syncQc($c, StockCorrectionQc::STAGE_BEFORE, $data['qc_before_plan_id'] ?? null);
            $this->syncQc($c, StockCorrectionQc::STAGE_AFTER, $data['qc_after_plan_id'] ?? null);

            return $c->fresh();
        });
    }

    public function submit(StockCorrection $c): StockCorrection
    {
        if (! $c->isEditable()) {
            throw new InvalidArgumentException('Only a draft or rejected correction can be sent for approval.');
        }
        $c->update(['status' => StockCorrection::STATUS_SUBMITTED, 'submitted_at' => now()]);

        return $c->fresh();
    }

    public function approve(StockCorrection $c, ?int $userId, ?string $note = null): StockCorrection
    {
        if ($c->status !== StockCorrection::STATUS_SUBMITTED) {
            throw new InvalidArgumentException('Only a correction waiting for approval can be approved.');
        }
        $this->assertQc($c, StockCorrectionQc::STAGE_BEFORE, 'before approval');

        $c->update(['status' => StockCorrection::STATUS_APPROVED, 'decided_by' => $userId, 'decided_at' => now(), 'decision_note' => $note ?: null]);

        return $c->fresh();
    }

    public function reject(StockCorrection $c, ?int $userId, ?string $note): StockCorrection
    {
        if ($c->status !== StockCorrection::STATUS_SUBMITTED) {
            throw new InvalidArgumentException('Only a correction waiting for approval can be rejected.');
        }
        if (! trim((string) $note)) {
            throw new InvalidArgumentException('Give the reason for rejecting the correction.');
        }
        $c->update(['status' => StockCorrection::STATUS_REJECTED, 'decided_by' => $userId, 'decided_at' => now(), 'decision_note' => trim((string) $note)]);

        return $c->fresh();
    }

    public function cancel(StockCorrection $c): StockCorrection
    {
        if ($c->isFinished()) {
            throw new InvalidArgumentException('This correction is already finished.');
        }
        if ($c->status === StockCorrection::STATUS_SUBMITTED) {
            throw new InvalidArgumentException('A correction waiting for approval cannot be cancelled until it is decided.');
        }
        $c->update(['status' => StockCorrection::STATUS_CANCELLED]);

        return $c->fresh();
    }

    // ── QC (the existing QC screens; the stage mapping is in stock_correction_qc) ────────────────────

    /** Make the inspection of a stage from its plan; the user performs it on the existing QC inspection screen. */
    public function createInspection(StockCorrection $c, string $stage): StockCorrectionQc
    {
        $qc = $c->qcStages()->where('stage', $stage)->first();
        if (! $qc) {
            throw new InvalidArgumentException('No QC plan was chosen for this stage.');
        }
        $allowed = $stage === StockCorrectionQc::STAGE_BEFORE
            ? [StockCorrection::STATUS_DRAFT, StockCorrection::STATUS_SUBMITTED, StockCorrection::STATUS_REJECTED]
            : [StockCorrection::STATUS_APPROVED];
        if (! in_array($c->status, $allowed, true)) {
            throw new InvalidArgumentException('The QC of this stage cannot be started in the status ' . $c->status . '.');
        }
        if ($qc->inspection_id && $qc->state() !== 'failed') {
            return $qc; // one inspection per stage; a failed one blocks the correction
        }

        $inspection = app(QualityInspectionService::class)->createInspection($c->tenant_id, [
            'quality_plan_id' => $qc->quality_plan_id,
            'stage' => $stage === StockCorrectionQc::STAGE_BEFORE ? 'incoming' : 'final',
        ]);
        $qc->update(['inspection_id' => $inspection->id]);

        return $qc->fresh();
    }

    /** A failed QC blocks the correction (stock does not move); the user can scrap or cancel it. */
    public function refreshBlock(StockCorrection $c): StockCorrection
    {
        if (in_array($c->status, [StockCorrection::STATUS_SUBMITTED, StockCorrection::STATUS_APPROVED], true)
            && $c->qcStages()->get()->contains(fn (StockCorrectionQc $q) => $q->state() === 'failed')) {
            $c->update(['status' => StockCorrection::STATUS_BLOCKED]);
        }

        return $c;
    }

    private function assertQc(StockCorrection $c, string $stage, string $label): void
    {
        $qc = $c->qcStages()->where('stage', $stage)->first();
        if (! $qc) {
            return;
        }
        $state = $qc->state();
        if ($state === 'failed') {
            $c->update(['status' => StockCorrection::STATUS_BLOCKED]);
            throw new InvalidArgumentException("The QC {$label} failed: the correction is blocked. Scrap it or cancel it.");
        }
        if ($state !== 'passed') {
            throw new InvalidArgumentException("The QC {$label} has not been done and passed yet.");
        }
    }

    // ── one-time process, logged on the correction screen ──────────────────────────────────────────

    public function startProcess(StockCorrection $c, ?int $userId): void
    {
        if ($c->status !== StockCorrection::STATUS_APPROVED || ! $c->process_required || $c->process_status !== 'none') {
            throw new InvalidArgumentException('The process cannot be started now.');
        }
        $c->update(['process_status' => 'running']);
        $this->log($c, 'start', $c->process_description, null, $userId);
    }

    public function logProcess(StockCorrection $c, string $entry, $quantity, ?int $userId): void
    {
        if ($c->process_status !== 'running') {
            throw new InvalidArgumentException('The process is not running.');
        }
        if (! trim($entry)) {
            throw new InvalidArgumentException('Write what was done.');
        }
        $this->log($c, 'note', trim($entry), ($quantity === null || $quantity === '') ? null : (float) $quantity, $userId);
    }

    public function finishProcess(StockCorrection $c, ?int $userId): void
    {
        if ($c->process_status !== 'running') {
            throw new InvalidArgumentException('The process is not running.');
        }
        $c->update(['process_status' => 'done']);
        $this->log($c, 'finish', null, null, $userId);
    }

    private function log(StockCorrection $c, string $event, ?string $entry, ?float $qty, ?int $userId): void
    {
        StockCorrectionProcessLog::create([
            'tenant_id' => $c->tenant_id, 'stock_correction_id' => $c->id, 'event' => $event,
            'entry' => $entry, 'quantity' => $qty, 'user_id' => $userId, 'logged_at' => now(),
        ]);
    }

    // ── the stock movement ─────────────────────────────────────────────────────────────────────────

    public function complete(StockCorrection $c, ?int $userId): StockCorrection
    {
        return DB::transaction(function () use ($c, $userId) {
            $c = StockCorrection::where('tenant_id', $c->tenant_id)->lockForUpdate()->findOrFail($c->id);
            if ($c->status !== StockCorrection::STATUS_APPROVED) {
                throw new InvalidArgumentException('Only an approved correction can be completed.');
            }
            if ($c->process_required && $c->process_status !== 'done') {
                throw new InvalidArgumentException('Finish the process first.');
            }
            $this->assertQc($c, StockCorrectionQc::STAGE_AFTER, 'after approval');

            [$outId, $inId] = $this->moveStock($c);
            $c->update([
                'status' => StockCorrection::STATUS_COMPLETED, 'completed_by' => $userId, 'completed_at' => now(),
                'stock_out_transaction_id' => $outId, 'stock_in_transaction_id' => $inId,
            ]);

            return $c->fresh();
        });
    }

    /** Blocked by a failed QC: the stock of the from product is written off. */
    public function scrap(StockCorrection $c, ?int $userId): StockCorrection
    {
        return DB::transaction(function () use ($c, $userId) {
            $c = StockCorrection::where('tenant_id', $c->tenant_id)->lockForUpdate()->findOrFail($c->id);
            if ($c->status !== StockCorrection::STATUS_BLOCKED) {
                throw new InvalidArgumentException('Only a blocked correction can be scrapped.');
            }
            $out = StockService::recordOutflow($c->tenant_id, (int) $c->from_product_id, (int) $c->warehouse_id, (float) $c->from_quantity, 'Stock Correction Scrap', $c->id);
            $c->update(['status' => StockCorrection::STATUS_SCRAPPED, 'completed_by' => $userId, 'completed_at' => now(), 'stock_out_transaction_id' => $out->id]);

            return $c->fresh();
        });
    }

    /** @return array{0: int|null, 1: int|null} stock out / stock in transaction ids */
    private function moveStock(StockCorrection $c): array
    {
        $moveFrom = (float) $c->from_quantity;
        $moveTo = (float) $c->to_quantity;
        $redirect = 0.0;

        if ($c->source_type === StockCorrection::SOURCE_PRODUCTION_ORDER) {
            // what the order already received is in stock and is moved; what it has not received yet is received as the other product
            $order = ProductionOrder::where('tenant_id', $c->tenant_id)->lockForUpdate()->findOrFail($c->source_id);
            $movable = min($moveFrom, $order->receivedFgQuantity());
            $redirect = $moveFrom - $movable;
            $moveTo = $moveFrom > 0 ? round($moveTo * $movable / $moveFrom, 4) : 0.0;
            $moveFrom = round($movable, 4);
        }

        $outId = $inId = null;
        if ($moveFrom > 0) {
            $out = StockService::recordOutflow($c->tenant_id, (int) $c->from_product_id, (int) $c->warehouse_id, $moveFrom, 'Stock Correction', $c->id);
            $value = (float) ($out->total_value ?? 0) + (float) ($c->extra_cost ?? 0);
            $in = StockService::recordInflow($c->tenant_id, (int) $c->to_product_id, (int) $c->warehouse_id, $moveTo, $moveTo > 0 ? $value / $moveTo : 0.0, 'Stock Correction', $c->id);
            $outId = $out->id;
            $inId = $in->id;
        } elseif ((float) ($c->extra_cost ?? 0) > 0) {
            throw new InvalidArgumentException('Nothing is in stock to move yet, so the cost has nowhere to go. Receive the finished goods first, or leave the cost empty.');
        }

        if ($redirect > 0.00005) {
            ProductionOrder::where('id', $c->source_id)->update(['output_product_id' => (int) $c->to_product_id]);
            app(ProductionEventService::class)->writeEvent($c->tenant_id, [
                'production_order_id' => (int) $c->source_id,
                'event_type' => 'Product Corrected',
                'title' => 'Product Corrected',
                'description' => "Stock correction {$c->correction_number}: the finished goods not received yet will be received as another product.",
                'severity' => 'info',
                'event_source' => 'StockCorrectionService',
                'triggered_by' => $c->completed_by ?? $c->requested_by,
            ]);
        }

        return [$outId, $inId];
    }

    // ── the two kinds ──────────────────────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function productFields(array $d, int $tenantId): array
    {
        $sourceType = $d['source_type'] ?? null;
        $sourceId = (int) ($d['source_id'] ?? 0);
        $qty = (float) ($d['from_quantity'] ?? 0);
        if ($qty <= 0) {
            throw new InvalidArgumentException('The quantity must be more than zero.');
        }

        if ($sourceType === StockCorrection::SOURCE_PRODUCTION_ORDER) {
            $order = ProductionOrder::where('tenant_id', $tenantId)->where('type', ProductionOrder::TYPE_PRODUCTION)->find($sourceId);
            if (! $order || $order->isCancelled() || $order->isCompositionPending()) {
                throw new InvalidArgumentException('Pick a production order that is not cancelled or waiting for a composition decision.');
            }
            $fromId = (int) $order->product_id;
            $cap = (float) $order->quantity_ordered;
        } elseif ($sourceType === StockCorrection::SOURCE_PURCHASE_ORDER) {
            $po = PurchaseOrder::where('tenant_id', $tenantId)->with('items')->find($sourceId);
            $fromId = (int) ($d['from_product_id'] ?? 0);
            $line = $po?->items->firstWhere('product_id', $fromId);
            if (! $po || ! $line) {
                throw new InvalidArgumentException('The product is not on this purchase order.');
            }
            if ((float) $line->received_qty <= 0) {
                throw new InvalidArgumentException('Nothing of this product was received (goods receipt) on this purchase order yet: correct it after the goods receipt.');
            }
            $cap = (float) $line->quantity;
        } else {
            throw new InvalidArgumentException('A product correction is linked to a production order or a purchase order.');
        }

        $toId = (int) ($d['to_product_id'] ?? 0);
        if ($toId === $fromId) {
            throw new InvalidArgumentException('Pick another product to correct to.');
        }
        if ($qty > $cap + 0.00005) {
            throw new InvalidArgumentException('The quantity is more than the order\'s quantity (' . $this->n($cap) . ').');
        }

        $from = $this->product($fromId, $tenantId);
        $to = $this->product($toId, $tenantId);
        $kg = $qty * ($from->weight > 0 ? (float) $from->weight : 1.0);
        $toQty = isset($d['to_quantity']) && (float) $d['to_quantity'] > 0
            ? (float) $d['to_quantity']
            : $kg / ($to->weight > 0 ? (float) $to->weight : 1.0);

        return [
            'source_type' => $sourceType, 'source_id' => $sourceId,
            'from_product_id' => $fromId, 'to_product_id' => $toId,
            'from_quantity' => round($qty, 4), 'to_quantity' => round($toQty, 4), 'quantity_kg' => round($kg, 4),
        ];
    }

    /** @return array<string, mixed> */
    private function repackFields(array $d, int $tenantId): array
    {
        $qty = (float) ($d['from_quantity'] ?? 0);
        if ($qty <= 0) {
            throw new InvalidArgumentException('The quantity must be more than zero.');
        }
        $from = $this->product((int) ($d['from_product_id'] ?? 0), $tenantId);
        $to = $this->product((int) ($d['to_product_id'] ?? 0), $tenantId);
        if ($from->id === $to->id) {
            throw new InvalidArgumentException('Pick another pack size to repack into.');
        }
        if (! $from->family || $from->family !== $to->family) {
            throw new InvalidArgumentException('A repack stays inside one product family. To change to another product do a product correction first, then repack — so the records show where the stock came from.');
        }

        $kg = $qty * ($from->weight > 0 ? (float) $from->weight : 1.0);
        $toQty = $kg / ($to->weight > 0 ? (float) $to->weight : 1.0);

        // the stock to repack is limited by what is in the chosen warehouse (calculated in the from product's own unit)
        $stock = StockService::getAvailableStock($from->id, (int) $d['warehouse_id'], $tenantId);
        if ($qty > $stock + 0.00005) {
            throw new InvalidArgumentException('Only ' . $this->n($stock) . ' of ' . $from->name . ' is in stock in this warehouse.');
        }

        return [
            'source_type' => null, 'source_id' => null,
            'from_product_id' => $from->id, 'to_product_id' => $to->id,
            'from_quantity' => round($qty, 4), 'to_quantity' => round($toQty, 4), 'quantity_kg' => round($kg, 4),
        ];
    }

    private function product(int $id, int $tenantId): Product
    {
        $p = Product::query()->where('tenant_id', $tenantId)->find($id);
        if (! $p) {
            throw new InvalidArgumentException('Product not found in this branch.');
        }

        return $p;
    }

    private function syncQc(StockCorrection $c, string $stage, $planId): void
    {
        $row = $c->qcStages()->where('stage', $stage)->first();
        if (! $planId) {
            $row?->delete();

            return;
        }
        $plan = ProductionQualityPlan::where('tenant_id', $c->tenant_id)->approved()->find((int) $planId);
        if (! $plan) {
            throw new InvalidArgumentException('Pick an approved quality plan.');
        }
        if ($row) {
            $row->update(['quality_plan_id' => $plan->id, 'inspection_id' => $row->quality_plan_id === $plan->id ? $row->inspection_id : null]);
        } else {
            StockCorrectionQc::create(['tenant_id' => $c->tenant_id, 'stock_correction_id' => $c->id, 'stage' => $stage, 'quality_plan_id' => $plan->id]);
        }
    }

    private function n(float $v): string
    {
        return rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.') ?: '0';
    }
}
