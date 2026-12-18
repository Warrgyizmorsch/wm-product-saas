<?php

namespace App\Domains\StockCorrection\Services;

use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Services\StockService;
use App\Domains\Production\Models\PlantProductionLog;
use App\Domains\Production\Models\ProductionOrder;
use App\Domains\Purchase\Models\PurchaseOrder;
use App\Domains\Purchase\Models\VendorBill;
use App\Domains\Sales\Models\SalesOrder;
use App\Domains\StockCorrection\Models\StockCorrection;
use App\Domains\StockCorrection\Models\StockCorrectionProcessLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Stock Correction Service:
 *
 *   draft -> submitted -> approved -> (optional process) -> completed (moves stock)
 *            |-> rejected (editable, send again)
 *
 * Unified single-flow conversion between Raw Materials and Finished Good pack variants
 * with strict warehouse inventory validation (never allows quantity > available stock).
 */
class StockCorrectionService
{
    public function save(?StockCorrection $c, array $data, int $tenantId, ?int $userId): StockCorrection
    {
        if ($c && ! $c->isEditable()) {
            throw new InvalidArgumentException('Only a draft or rejected correction can be changed.');
        }

        return DB::transaction(function () use ($c, $data, $tenantId, $userId) {
            $fields = $this->validateAndPrepareFields($data, $tenantId);

            $cost = $data['extra_cost'] ?? null;
            $fields += [
                'type' => StockCorrection::TYPE_PRODUCT,
                'warehouse_id' => (int) $data['warehouse_id'],
                'extra_cost' => ($cost === null || $cost === '') ? null : max(0.0, (float) $cost),
                'reason' => trim((string) ($data['reason'] ?? '')) ?: null,
                'process_required' => ! empty($data['process_required']),
                'process_description' => ! empty($data['process_required']) ? (trim((string) ($data['process_description'] ?? '')) ?: null) : null,
            ];

            if (! empty($fields['process_required']) && empty($fields['process_description'])) {
                throw ValidationException::withMessages([
                    'process_description' => 'Please describe the process required.',
                ]);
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

            return $c->fresh();
        });
    }

    public function submit(StockCorrection $c): StockCorrection
    {
        if (! $c->isEditable()) {
            throw new InvalidArgumentException('Only a draft or rejected correction can be sent for approval.');
        }
        $this->assertInventoryAvailable($c);
        $c->update(['status' => StockCorrection::STATUS_SUBMITTED, 'submitted_at' => now()]);

        return $c->fresh();
    }

    public function approve(StockCorrection $c, ?int $userId, ?string $note = null): StockCorrection
    {
        if ($c->status !== StockCorrection::STATUS_SUBMITTED) {
            throw new InvalidArgumentException('Only a correction waiting for approval can be approved.');
        }
        $this->assertInventoryAvailable($c);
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
            'tenant_id' => $c->tenant_id,
            'stock_correction_id' => $c->id,
            'event' => $event,
            'entry' => $entry,
            'quantity' => $qty,
            'user_id' => $userId,
            'logged_at' => now(),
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

            $this->assertInventoryAvailable($c);

            [$outId, $inId] = $this->moveStock($c);
            $c->update([
                'status' => StockCorrection::STATUS_COMPLETED,
                'completed_by' => $userId,
                'completed_at' => now(),
                'stock_out_transaction_id' => $outId,
                'stock_in_transaction_id' => $inId,
            ]);

            return $c->fresh();
        });
    }

    /** @return array{0: int|null, 1: int|null} */
    private function moveStock(StockCorrection $c): array
    {
        $moveFrom = round((float) $c->from_quantity, 4);
        $moveTo = round((float) $c->to_quantity, 4);

        if ($moveFrom <= 0) {
            throw new InvalidArgumentException('Nothing to transfer.');
        }

        $out = StockService::recordOutflow($c->tenant_id, (int) $c->from_product_id, (int) $c->warehouse_id, $moveFrom, 'Stock Correction', $c->id);
        $value = (float) ($out->total_value ?? 0) + (float) ($c->extra_cost ?? 0);
        $in = StockService::recordInflow($c->tenant_id, (int) $c->to_product_id, (int) $c->warehouse_id, $moveTo, $moveTo > 0 ? $value / $moveTo : 0.0, 'Stock Correction', $c->id);

        return [$out->id, $in->id];
    }

    /** @return array<string, mixed> */
    private function validateAndPrepareFields(array $d, int $tenantId): array
    {
        $warehouseId = (int) ($d['warehouse_id'] ?? 0);
        $fromId = (int) ($d['from_product_id'] ?? 0);
        $toId = (int) ($d['to_product_id'] ?? 0);
        $qty = (float) ($d['from_quantity'] ?? 0);

        if ($qty <= 0) {
            throw ValidationException::withMessages(['from_quantity' => 'Quantity must be greater than zero.']);
        }

        $from = $this->product($fromId, $tenantId, 'from_product_id');
        $to = $this->product($toId, $tenantId, 'to_product_id');

        if ($from->id === $to->id) {
            throw ValidationException::withMessages(['to_product_id' => 'Target product must be different from the source product.']);
        }

        // Strict warehouse inventory validation
        $available = StockService::getAvailableStock($from->id, $warehouseId, $tenantId);
        $unitLabel = $from->uom?->code ?: 'MT';

        if ($available <= 0.00005) {
            throw ValidationException::withMessages([
                'from_quantity' => "No stock available for '{$from->name}' in the selected warehouse (Available: 0 {$unitLabel}).",
            ]);
        }
        if ($qty > $available + 0.00005) {
            throw ValidationException::withMessages([
                'from_quantity' => "Quantity exceeds available warehouse inventory. Available for '{$from->name}': {$this->n($available)} {$unitLabel} (Entered: {$this->n($qty)} {$unitLabel}).",
            ]);
        }

        // Optional reference check
        [$sourceType, $sourceId] = $this->resolveOptionalReference($d['source_type'] ?? null, $d['source_id'] ?? null, $tenantId);

        $fromUnitKg = $from->isKgUom() ? 1.0 : 1000.0;
        $toUnitKg = $to->isKgUom() ? 1.0 : 1000.0;
        $kg = $qty * $fromUnitKg;

        $toQty = (isset($d['to_quantity']) && (float) $d['to_quantity'] > 0)
            ? (float) $d['to_quantity']
            : ($kg / $toUnitKg);

        return [
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'from_product_id' => $from->id,
            'to_product_id' => $to->id,
            'from_quantity' => round($qty, 4),
            'to_quantity' => round($toQty, 4),
            'quantity_kg' => round($kg, 4),
        ];
    }

    /** @return array{0: string|null, 1: int|null} */
    private function resolveOptionalReference(?string $sourceType, $sourceId, int $tenantId): array
    {
        $sourceType = trim((string) $sourceType);
        $sourceId = (int) $sourceId;
        if ($sourceType === '' || $sourceId <= 0) {
            return [null, null];
        }

        $exists = match ($sourceType) {
            StockCorrection::SOURCE_SALES_ORDER => SalesOrder::where('tenant_id', $tenantId)->whereKey($sourceId)->exists(),
            StockCorrection::SOURCE_PLANT_LOG => PlantProductionLog::where('tenant_id', $tenantId)->whereKey($sourceId)->exists(),
            StockCorrection::SOURCE_VENDOR_BILL => VendorBill::where('tenant_id', $tenantId)->whereKey($sourceId)->exists(),
            StockCorrection::SOURCE_PRODUCTION_ORDER => Schema::hasTable('production_orders')
                && ProductionOrder::where('tenant_id', $tenantId)->whereKey($sourceId)->exists(),
            StockCorrection::SOURCE_PURCHASE_ORDER => Schema::hasTable('purchase_orders')
                && PurchaseOrder::where('tenant_id', $tenantId)->whereKey($sourceId)->exists(),
            default => false,
        };

        if (! $exists) {
            throw ValidationException::withMessages(['source_id' => 'Selected optional reference was not found.']);
        }

        return [$sourceType, $sourceId];
    }

    private function assertInventoryAvailable(StockCorrection $c): void
    {
        $from = $c->fromProduct ?? Product::withoutGlobalScopes()->with('uom')->find($c->from_product_id);
        $available = StockService::getAvailableStock((int) $c->from_product_id, (int) $c->warehouse_id, (int) $c->tenant_id);
        $unitLabel = $from?->uom?->code ?: 'MT';

        if ($available <= 0.00005 || (float) $c->from_quantity > $available + 0.00005) {
            throw ValidationException::withMessages([
                'from_quantity' => "Insufficient warehouse inventory for '{$from?->name}'. Available: {$this->n($available)} {$unitLabel}, Requested: {$this->n((float) $c->from_quantity)} {$unitLabel}.",
            ]);
        }
    }

    private function product(int $id, int $tenantId, string $field): Product
    {
        $p = Product::query()->with('uom')->where('tenant_id', $tenantId)->find($id);
        if (! $p) {
            throw ValidationException::withMessages([$field => 'Product not found in this branch.']);
        }
        if ($p->isHeadProduct()) {
            throw ValidationException::withMessages([
                $field => "Master/Head finished good '{$p->name}' cannot be selected directly; select a pack variant or raw material.",
            ]);
        }

        return $p;
    }

    private function n(float $v): string
    {
        return rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.') ?: '0';
    }
}
