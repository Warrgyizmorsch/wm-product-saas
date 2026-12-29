<?php

namespace App\Domains\Inventory\Services;

use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\ProductWarehouseStock;
use App\Domains\Inventory\Models\StockTransaction;
use App\Domains\Inventory\Models\SerialNumber;
use App\Domains\Inventory\Models\Batch;
use App\Domains\Inventory\Models\StockReservation;
use App\Domains\Inventory\Events\StockOutflowRecorded;
use Illuminate\Support\Facades\DB;

class StockService
{
    /**
     * Get the net available stock for a product in a warehouse (quantity - reserved_qty).
     */
    public static function getAvailableStock(int $productId, int $warehouseId, ?int $tenantId = null): float
    {
        $tenantId = $tenantId ?? (tenant_id() ?? current_tenant_id() ?? auth()->user()?->tenant_id);
        $query = ProductWarehouseStock::query()
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId);

        if ($tenantId !== null) {
            $query->where('tenant_id', $tenantId);
        }

        $stock = $query->first();

        return $stock ? max(0.0, (float)$stock->available_qty) : 0.0;
    }

    public const CONTINUOUS_UOM_CODES = ['mtr', 'm', 'meter', 'meters', 'cm', 'mm', 'ft', 'feet', 'inch', 'in', 'kg', 'g', 'mg', 'ton', 'lbs', 'lb', 'ltr', 'l', 'ml', 'sqm', 'sqft'];

    /**
     * Whether a product uses a continuous UOM (length, area, weight, volume) for Option C4 serial sizing.
     */
    public static function isContinuousUom(?Product $product): bool
    {
        if (!$product) {
            return false;
        }
        $product->loadMissing('uom');
        $code = strtolower(trim((string) ($product->uom?->code ?? '')));
        $name = strtolower(trim((string) ($product->uom?->name ?? '')));
        return in_array($code, self::CONTINUOUS_UOM_CODES, true) || in_array($name, self::CONTINUOUS_UOM_CODES, true);
    }

    /**
     * Generate sequential serial numbers with per-serial quantities honoring Option C4 (Semi-Fixed vs Flexible).
     *
     * @return array<int, array{serial_number: string, quantity: float}>
     */
    public static function generateSerialAllocations(
        Product $product,
        float $quantity,
        ?float $baseQty = null,
        string $prefix = 'SN',
        ?int $tenantId = null
    ): array {
        $tenantId = $tenantId ?? (int) $product->tenant_id;
        $isContinuous = self::isContinuousUom($product);

        $chunkSize = 1.0;
        if ($isContinuous) {
            if (($product->serial_sizing_mode ?? 'flexible') === 'semi_fixed' && (float) ($product->qty_per_serial ?? 0) > 0) {
                $chunkSize = (float) $product->qty_per_serial;
            } elseif ($baseQty !== null && $baseQty > 0) {
                $chunkSize = (float) $baseQty;
            } else {
                $chunkSize = $quantity; // fallback: single serial holds full quantity
            }
        }

        // Start from the highest existing numeric suffix for this tenant+product+prefix
        $existing = SerialNumber::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('product_id', $product->id)
            ->where('serial_number', 'like', $prefix . '%')
            ->pluck('serial_number');
        $nextNum = 1;
        foreach ($existing as $sn) {
            if (preg_match('/(\d+)$/', (string) $sn, $m)) {
                $nextNum = max($nextNum, ((int) $m[1]) + 1);
            }
        }

        $out = [];
        $remaining = round($quantity, 4);
        while ($remaining > 0.00005) {
            $allocQty = $isContinuous
                ? round(min($chunkSize, $remaining), 4)
                : min(1.0, $remaining);
            $code = $prefix . str_pad((string) $nextNum, 5, '0', STR_PAD_LEFT);
            while (SerialNumber::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('product_id', $product->id)
                ->where('serial_number', $code)
                ->exists()) {
                $nextNum++;
                $code = $prefix . str_pad((string) $nextNum, 5, '0', STR_PAD_LEFT);
            }
            $out[] = ['serial_number' => $code, 'quantity' => $allocQty];
            $nextNum++;
            $remaining = round($remaining - $allocQty, 4);
        }

        return $out;
    }

    /**
     * Reserve stock for a future movement (e.g. Sales Order, Transfer Out, Manufacturing).
     */
    public static function reserveStock(
        int $tenantId,
        int $productId,
        int $warehouseId,
        float $qty,
        string $referenceType,
        int $referenceId,
        ?int $referenceItemId = null,
        ?string $expiresAt = null,
        array $selectedSerials = [],
        ?int $batchId = null
    ): StockReservation {
        return DB::transaction(function () use ($tenantId, $productId, $warehouseId, $qty, $referenceType, $referenceId, $referenceItemId, $expiresAt, $selectedSerials, $batchId) {
            // 0. Calculate actually available stock to reserve (only for physical serial/batch constraints)
            $stock = ProductWarehouseStock::query()
                ->where('tenant_id', $tenantId)
                ->where('product_id', $productId)
                ->where('warehouse_id', $warehouseId)
                ->lockForUpdate()
                ->first();

            $availableToReserve = 0.0;
            if ($stock) {
                $availableToReserve = max(0.0, (float)$stock->quantity - (float)$stock->reserved_qty);
            }

            if ($qty > $availableToReserve + 0.0001) {
                throw new \InvalidArgumentException("Cannot reserve {$qty}. Only {$availableToReserve} available stock on hand in this warehouse.");
            }

            $product = Product::withoutGlobalScopes()->find($productId);

            // 1. Mark matching serial numbers as 'Reserved' if tracked (must have sufficient available physical serials)
            $serials = collect();
            if ($product && $product->track_serial_number) {
                $isContinuous = self::isContinuousUom($product);
                $query = SerialNumber::query()
                    ->where('tenant_id', $tenantId)
                    ->where('product_id', $productId)
                    ->where('warehouse_id', $warehouseId)
                    ->where('status', 'Available')
                    ->orderBy('created_at', 'asc')
                    ->orderBy('id', 'asc')
                    ->lockForUpdate();

                if (!empty($selectedSerials)) {
                    $query->whereIn('serial_number', $selectedSerials);
                    $serials = $query->get();
                } elseif ($isContinuous) {
                    $candidates = $query->get();
                    $serials = collect();
                    $covered = 0.0;
                    foreach ($candidates as $sn) {
                        $serials->push($sn);
                        $covered += max(0.0, (float) ($sn->current_quantity ?? 1.0));
                        if ($covered >= $qty - 0.0001) break;
                    }
                } else {
                    $serials = $query->limit((int) ceil($qty))->get();
                }

                $availableCoverage = $isContinuous
                    ? (float) $serials->sum(fn ($s) => max(0.0, (float) ($s->current_quantity ?? 1.0)))
                    : (float) $serials->count();
                if ($availableCoverage + 0.0001 < ($isContinuous ? $qty : ceil($qty))) {
                    throw new \InvalidArgumentException("Cannot reserve {$qty} serial(s). Only {$availableCoverage} available serial capacity found in this warehouse.");
                }

                foreach ($serials as $serial) {
                    $serial->update([
                        'status' => 'Reserved',
                        'material_requirement_item_id' => ($referenceType === 'DeliveryOrder' || $referenceType === 'MaterialRequirement') ? $referenceItemId : $serial->material_requirement_item_id,
                    ]);
                }
            }

            // 2. Adjust batch availability if batch tracked (honor selected serials' batch / explicit $batchId before FIFO)
            if ($product && $product->track_batch) {
                $isContinuous = self::isContinuousUom($product);
                $remainingToReserve = $qty;

                // When specific serials were selected and carry batch_id, reserve those exact batches first
                if (!empty($selectedSerials) && $serials->isNotEmpty()) {
                    $byBatch = [];
                    foreach ($serials as $sn) {
                        if ($sn->batch_id) {
                            $byBatch[(int) $sn->batch_id] = ($byBatch[(int) $sn->batch_id] ?? 0.0) + ($isContinuous ? max(0.0, (float) ($sn->current_quantity ?? 1.0)) : 1.0);
                        }
                    }
                    foreach ($byBatch as $snBatchId => $snBatchQty) {
                        $take = min($snBatchQty, $remainingToReserve);
                        $b = Batch::query()->where('tenant_id', $tenantId)->where('id', $snBatchId)->lockForUpdate()->first();
                        if ($b) {
                            if ($take > (float) $b->available_qty + 0.0001) {
                                throw new \InvalidArgumentException("Cannot reserve {$take} from batch '{$b->batch_number}'. Only {$b->available_qty} available.");
                            }
                            $b->decrement('available_qty', $take);
                            $remainingToReserve = max(0.0, round($remainingToReserve - $take, 4));
                        }
                    }
                }

                if ($remainingToReserve > 0.0001) {
                    $batchQuery = Batch::query()
                        ->where('tenant_id', $tenantId)
                        ->where('product_id', $productId)
                        ->where('warehouse_id', $warehouseId)
                        ->where('available_qty', '>', 0);

                    if ($batchId) {
                        $batchQuery->where('id', $batchId);
                    }

                    $batches = $batchQuery
                        ->orderBy('created_at', 'asc')
                        ->orderBy('id', 'asc')
                        ->lockForUpdate()
                        ->get();

                    $totalBatchAvail = (float) $batches->sum('available_qty');
                    if ($remainingToReserve > $totalBatchAvail + 0.0001) {
                        throw new \InvalidArgumentException("Cannot reserve {$remainingToReserve} batch units. Only {$totalBatchAvail} available batch stock found in this warehouse.");
                    }

                    foreach ($batches as $batch) {
                        if ($remainingToReserve <= 0) break;
                        $avail = (float) $batch->available_qty;
                        if ($avail >= $remainingToReserve) {
                            $batch->decrement('available_qty', $remainingToReserve);
                            $remainingToReserve = 0;
                        } else {
                            $batch->update(['available_qty' => 0]);
                            $remainingToReserve -= $avail;
                        }
                    }
                }
            }

            $qtyToReserve = $qty;

            // 3. Create or update the active reservation record
            $reservation = StockReservation::query()
                ->where('tenant_id', $tenantId)
                ->where('product_id', $productId)
                ->where('warehouse_id', $warehouseId)
                ->where('reference_type', $referenceType)
                ->where('reference_id', $referenceId)
                ->when($referenceItemId, function ($q) use ($referenceItemId) {
                    return $q->where('reference_item_id', $referenceItemId);
                })
                ->where('status', 'Active')
                ->first();

            if ($reservation) {
                $reservation->increment('reserved_qty', $qtyToReserve);
            } else {
                $reservation = StockReservation::create([
                    'tenant_id' => $tenantId,
                    'product_id' => $productId,
                    'warehouse_id' => $warehouseId,
                    'reference_type' => $referenceType,
                    'reference_id' => $referenceId,
                    'reference_item_id' => $referenceItemId,
                    'reserved_qty' => $qtyToReserve,
                    'status' => 'Active',
                    'expires_at' => $expiresAt ? date('Y-m-d H:i:s', strtotime($expiresAt)) : null,
                ]);
            }

            // 4. Adjust warehouse stock reservations
            if ($stock) {
                $stock->increment('reserved_qty', $qtyToReserve);
                $stock->update([
                    'available_qty' => max(0.0, (float)$stock->quantity - (float)$stock->reserved_qty)
                ]);
            } else {
                ProductWarehouseStock::create([
                    'tenant_id' => $tenantId,
                    'product_id' => $productId,
                    'warehouse_id' => $warehouseId,
                    'quantity' => 0.0000,
                    'reserved_qty' => $qtyToReserve,
                    'available_qty' => 0.0000,
                    'unit_cost' => 0.0000,
                ]);
            }

            return $reservation;
        });
    }

    /**
     * Release reserved warehouse stock and mark active DispatchOrder reservations as Completed before outflow.
     */
    public static function releaseDispatchReservations(
        int $tenantId,
        int $productId,
        int $warehouseId,
        float $qty,
        int $dispatchOrderId,
        array $serialNumbers = [],
        ?int $batchId = null
    ): void {
        DB::transaction(function () use ($tenantId, $productId, $warehouseId, $qty, $dispatchOrderId, $serialNumbers, $batchId) {
            $whStock = ProductWarehouseStock::query()
                ->where('tenant_id', $tenantId)
                ->where('product_id', $productId)
                ->where('warehouse_id', $warehouseId)
                ->lockForUpdate()
                ->first();

            if ($whStock && (float) $whStock->reserved_qty > 0) {
                $consumeReserved = min($qty, (float) $whStock->reserved_qty);
                $newReserved = max(0.0, (float) $whStock->reserved_qty - $consumeReserved);
                $whStock->update([
                    'reserved_qty' => $newReserved,
                    'available_qty' => max(0.0, (float) $whStock->quantity - $newReserved),
                ]);
            }

            $product = Product::withoutGlobalScopes()->find($productId);
            if ($product && $product->track_serial_number) {
                $snQuery = SerialNumber::query()
                    ->where('tenant_id', $tenantId)
                    ->where('product_id', $productId)
                    ->where('warehouse_id', $warehouseId)
                    ->where('status', 'Reserved')
                    ->when(!empty($serialNumbers), fn ($q) => $q->whereIn('serial_number', $serialNumbers))
                    ->lockForUpdate();

                $reservedSerials = !empty($serialNumbers)
                    ? $snQuery->get()
                    : $snQuery->orderBy('created_at', 'asc')->limit((int) ceil($qty))->get();

                foreach ($reservedSerials as $sn) {
                    $sn->update(['status' => 'Available', 'material_requirement_item_id' => null]);
                }
            }

            if ($product && $product->track_batch) {
                $remainingRestore = $qty;
                $batchQuery = Batch::query()
                    ->where('tenant_id', $tenantId)
                    ->where('product_id', $productId)
                    ->where('warehouse_id', $warehouseId)
                    ->when($batchId, fn ($q) => $q->where('id', $batchId))
                    ->orderBy('created_at', 'asc')
                    ->orderBy('id', 'asc')
                    ->lockForUpdate();

                foreach ($batchQuery->get() as $batch) {
                    if ($remainingRestore <= 0) break;
                    $cap = max(0.0, (float) $batch->quantity - (float) $batch->available_qty);
                    if ($cap > 0) {
                        $restore = min($remainingRestore, $cap);
                        $batch->increment('available_qty', $restore);
                        $remainingRestore -= $restore;
                    }
                }
            }

            $reservations = StockReservation::query()
                ->where('tenant_id', $tenantId)
                ->where('product_id', $productId)
                ->where('reference_type', 'DispatchOrder')
                ->where('reference_id', $dispatchOrderId)
                ->where('status', 'Active')
                ->lockForUpdate()
                ->get();

            foreach ($reservations as $res) {
                $res->update([
                    'reserved_qty' => 0,
                    'status' => 'Completed',
                ]);
            }
        });
    }

    /**
     * Release previously reserved stock (e.g. order cancelled or fulfilled).
     */
    public static function releaseStock(
        int $tenantId,
        int $productId,
        int $warehouseId,
        float $qty,
        string $referenceType,
        int $referenceId,
        ?int $referenceItemId = null
    ): void {
        DB::transaction(function () use ($tenantId, $productId, $warehouseId, $qty, $referenceType, $referenceId, $referenceItemId) {
            $reservation = StockReservation::query()
                ->where('tenant_id', $tenantId)
                ->where('product_id', $productId)
                ->where('warehouse_id', $warehouseId)
                ->where('reference_type', $referenceType)
                ->where('reference_id', $referenceId)
                ->when($referenceItemId, function ($q) use ($referenceItemId) {
                    return $q->where('reference_item_id', $referenceItemId);
                })
                ->where('status', 'Active')
                ->first();

            if (!$reservation) return;

            $reservedQty = (float)$reservation->reserved_qty;
            $releaseQty = min($qty, $reservedQty);

            // Revert warehouse stocks
            $stock = ProductWarehouseStock::query()
                ->where('tenant_id', $tenantId)
                ->where('product_id', $productId)
                ->where('warehouse_id', $warehouseId)
                ->lockForUpdate()
                ->first();

            if ($stock) {
                $newReserved = max(0.0, (float)$stock->reserved_qty - $releaseQty);
                $stock->update([
                    'reserved_qty' => $newReserved,
                    'available_qty' => max(0.0, (float)$stock->quantity - $newReserved)
                ]);
            }

            // Revert reservation model status
            if ($reservedQty <= $releaseQty) {
                $reservation->update([
                    'reserved_qty' => 0,
                    'status' => 'Completed'
                ]);
            } else {
                $reservation->decrement('reserved_qty', $releaseQty);
            }

            // Restore serial statuses if tracked
            $product = Product::find($productId);
            if ($product && $product->track_serial_number) {
                $query = SerialNumber::query()
                    ->where('tenant_id', $tenantId)
                    ->where('product_id', $productId)
                    ->where('warehouse_id', $warehouseId)
                    ->where('status', 'Reserved');

                if ($referenceItemId && ($referenceType === 'DeliveryOrder' || $referenceType === 'MaterialRequirement')) {
                    $query->where('material_requirement_item_id', $referenceItemId);
                }

                $serials = $query->limit((int)$releaseQty)->get();

                foreach ($serials as $serial) {
                    $serial->update([
                        'status' => 'Available',
                        'material_requirement_item_id' => null,
                    ]);
                }
            }

            // Restore batch availability if tracked (FIFO order)
            if ($product && $product->track_batch) {
                $batches = Batch::query()
                    ->where('tenant_id', $tenantId)
                    ->where('product_id', $productId)
                    ->where('warehouse_id', $warehouseId)
                    ->orderBy('created_at', 'asc')
                    ->orderBy('id', 'asc')
                    ->get();

                $remainingToRestore = $releaseQty;
                foreach ($batches as $batch) {
                    if ($remainingToRestore <= 0) break;
                    $batchTotal = (float)$batch->quantity;
                    $batchAvail = (float)$batch->available_qty;
                    $capacity = $batchTotal - $batchAvail;

                    if ($capacity > 0) {
                        $restore = min($remainingToRestore, $capacity);
                        $batch->increment('available_qty', $restore);
                        $remainingToRestore -= $restore;
                    }
                }
            }
        });
    }

    /**
     * Record an incoming stock transaction (Inflow).
     */
    public static function recordInflow(
        int $tenantId,
        int $productId,
        int $warehouseId,
        float $quantity,
        float $unitCost,
        string $referenceType,
        ?int $referenceId = null,
        ?string $batchNumber = null,
        array $serialNumbers = [],
        ?string $mfgDate = null,
        ?string $expiryDate = null,
        array $serialMeta = [],
        ?float $serialBaseQty = null
    ): StockTransaction {
        return DB::transaction(function () use (
            $tenantId,
            $productId,
            $warehouseId,
            $quantity,
            $unitCost,
            $referenceType,
            $referenceId,
            $batchNumber,
            $serialNumbers,
            $mfgDate,
            $expiryDate,
            $serialMeta,
            $serialBaseQty
        ) {
            $product = Product::withoutGlobalScopes()->findOrFail($productId);
            $refLower = strtolower($referenceType);
            $isImport = str_contains($refLower, 'import') || str_contains($refLower, 'migration');

            // 1. Manage batch details if batch tracking is active (D1 / D1a)
            $batchId = null;
            $batch = null;
            if ($product->track_batch) {
                $batchNumber = trim((string) ($batchNumber ?? ''));
                if ($batchNumber === '') {
                    if ($isImport) {
                        $batchNumber = 'IMP-BAT-' . date('Ym') . '-' . strtoupper(substr(uniqid(), -5));
                    } else {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'batch_number' => "Product '{$product->name}' is batch-tracked and requires a batch number.",
                        ]);
                    }
                }

                $batch = Batch::query()->where('tenant_id', $tenantId)
                    ->where('product_id', $productId)
                    ->where('warehouse_id', $warehouseId)
                    ->where('batch_number', $batchNumber)
                    ->first();

                if ($batch) {
                    $batch->increment('quantity', $quantity);
                    $batch->increment('available_qty', $quantity);
                    if ($expiryDate && $product->track_expiry) {
                        $batch->update(['expiry_date' => \Carbon\Carbon::parse($expiryDate)]);
                    }
                    if ($mfgDate) {
                        $batch->update(['manufacturing_date' => \Carbon\Carbon::parse($mfgDate)]);
                    }
                } else {
                    $batch = Batch::create([
                        'tenant_id' => $tenantId,
                        'product_id' => $productId,
                        'warehouse_id' => $warehouseId,
                        'batch_number' => $batchNumber,
                        'quantity' => $quantity,
                        'available_qty' => $quantity,
                        'manufacturing_date' => $mfgDate ? \Carbon\Carbon::parse($mfgDate) : null,
                        'expiry_date' => ($product->track_expiry && $expiryDate) ? \Carbon\Carbon::parse($expiryDate) : null,
                    ]);
                }
                $batchId = $batch->id;
            }

            // 2. Create Inflow Ledger Record
            $transaction = StockTransaction::create([
                'tenant_id' => $tenantId,
                'product_id' => $productId,
                'warehouse_id' => $warehouseId,
                'batch_id' => $batchId,
                'type' => 'IN',
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'quantity' => $quantity,
                'unit_cost' => $unitCost,
                'total_value' => $quantity * $unitCost,
                'balance_qty' => $quantity,
            ]);

            // 3. Register Serial Numbers (D1: enforce on tracked products; D1a: IMP-SN- on imports; D1c: never auto-flip track_serial_number)
            $cleanSerials = array_values(array_filter(array_map(fn ($v) => trim((string) $v), $serialNumbers), fn ($v) => $v !== ''));
            $isContinuous = self::isContinuousUom($product);

            if ($product->track_serial_number && empty($cleanSerials)) {
                if ($isImport) {
                    $generated = self::generateSerialAllocations($product, $quantity, $serialBaseQty, 'IMP-SN-' . date('Ym') . '-', $tenantId);
                    foreach ($generated as $g) {
                        $cleanSerials[] = $g['serial_number'];
                        $serialMeta[$g['serial_number']] = array_merge($serialMeta[$g['serial_number']] ?? [], ['quantity' => $g['quantity']]);
                    }
                } else {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'serial_numbers' => "Product '{$product->name}' is serial-tracked and requires serial number(s).",
                    ]);
                }
            }

            if ($product->track_serial_number && !empty($cleanSerials)) {
                if (count($cleanSerials) !== count(array_unique($cleanSerials))) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'serial_numbers' => "Duplicate serial numbers provided for '{$product->name}'.",
                    ]);
                }
                if (!$isContinuous && count($cleanSerials) < (int) ceil($quantity)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'serial_numbers' => "Product '{$product->name}' requires " . ((int) ceil($quantity)) . " serial number(s) for quantity {$quantity}.",
                    ]);
                }
            }

            $createdSerials = [];
            if (!empty($cleanSerials)) {
                $defaultPerSerialQty = $isContinuous
                    ? (count($cleanSerials) === 1 ? $quantity : round($quantity / count($cleanSerials), 4))
                    : 1.0;

                foreach ($cleanSerials as $snString) {
                    $meta = $serialMeta[$snString] ?? [];
                    $snQty = isset($meta['quantity']) && (float) $meta['quantity'] > 0 ? (float) $meta['quantity'] : $defaultPerSerialQty;
                    $snMfg = $meta['manufacturing_date'] ?? $mfgDate ?? null;
                    $snExp = ($product->track_expiry) ? ($meta['expiry_date'] ?? $expiryDate ?? null) : null;

                    $existingSn = SerialNumber::query()
                        ->where('tenant_id', $tenantId)
                        ->where('product_id', $productId)
                        ->where('serial_number', $snString)
                        ->first();

                    $purchaseRate = ($existingSn && (float) $existingSn->purchase_rate > 0)
                        ? (float) $existingSn->purchase_rate
                        : $unitCost;

                    $createdSerials[] = SerialNumber::query()->updateOrCreate(
                        [
                            'tenant_id' => $tenantId,
                            'product_id' => $productId,
                            'serial_number' => $snString,
                        ],
                        [
                            'status' => 'Available',
                            'warehouse_id' => $warehouseId,
                            'batch_id' => $batchId,
                            'purchase_rate' => $purchaseRate,
                            'initial_quantity' => $snQty,
                            'current_quantity' => $snQty,
                            'manufacturing_date' => $snMfg ? \Carbon\Carbon::parse($snMfg) : null,
                            'expiry_date' => $snExp ? \Carbon\Carbon::parse($snExp) : null,
                            'stock_transaction_id_in' => $transaction->id,
                            'stock_transaction_id_out' => null,
                        ]
                    );
                }
            }

            // 4. Update core ProductWarehouseStock statistics
            $stock = ProductWarehouseStock::query()
                ->where('tenant_id', $tenantId)
                ->where('product_id', $productId)
                ->where('warehouse_id', $warehouseId)
                ->lockForUpdate()
                ->first();

            if ($stock) {
                $currentQty = (float)$stock->quantity;
                $currentCost = (float)$stock->unit_cost;
                $newQty = $currentQty + $quantity;

                // Weighted Average cost recalculation only for non-FIFO products
                if ($product->inventory_valuation_method === 'FIFO') {
                    $newCost = ($currentQty <= 0) ? $unitCost : ($currentCost > 0 ? $currentCost : $unitCost);
                } else {
                    $newCost = $newQty > 0 
                        ? (($currentQty * $currentCost) + ($quantity * $unitCost)) / $newQty 
                        : $unitCost;
                }

                $stock->update([
                    'quantity' => $newQty,
                    'available_qty' => max(0.0, $newQty - (float)$stock->reserved_qty),
                    'unit_cost' => $newCost,
                ]);
            } else {
                ProductWarehouseStock::create([
                    'tenant_id' => $tenantId,
                    'product_id' => $productId,
                    'warehouse_id' => $warehouseId,
                    'quantity' => $quantity,
                    'reserved_qty' => 0.0000,
                    'available_qty' => $quantity,
                    'unit_cost' => $unitCost,
                ]);
            }

            // Attach created objects to returned transaction
            $transaction->created_batch = $batch;
            $transaction->created_serials = $createdSerials;

            // 5. Post Accounting Journal Entry for Opening Stock
            if ($referenceType === 'Opening Stock' && ($quantity * $unitCost) > 0) {
                self::postOpeningStockAccountingJournal($tenantId, $productId, $quantity * $unitCost);
            }

            return $transaction;
        });
    }

    /**
     * Post Accounting Journal Entry for Opening Stock Inflow to General Ledger.
     */
    public static function postOpeningStockAccountingJournal(int $tenantId, int $productId, float $totalValue): void
    {
        try {
            if (abs($totalValue) < 0.005) {
                return;
            }

            $product = Product::withoutGlobalScopes()->find($productId);
            $productName = $product ? $product->name : "Product #{$productId}";

            /** @var \App\Domains\Accounting\Services\AccountResolverService $accountResolver */
            $accountResolver = app(\App\Domains\Accounting\Services\AccountResolverService::class);
            $inventoryAcc = $accountResolver->resolveInventoryAccount($product, $tenantId);

            $equityAcc = $accountResolver->resolveAccount(
                identifier: null,
                tenantId: $tenantId,
                fallbackCode: '3020',
                fallbackType: \App\Domains\Accounting\Models\ChartOfAccount::TYPE_EQUITY
            );

            if ($equityAcc && \App\Domains\Accounting\Models\ChartOfAccount::where('parent_id', $equityAcc->id)->exists()) {
                $equityAcc = \App\Domains\Accounting\Models\ChartOfAccount::where('parent_id', $equityAcc->id)
                    ->whereNotIn('id', function ($sub) use ($tenantId) {
                        $sub->select('parent_id')
                            ->from('chart_of_accounts')
                            ->where('tenant_id', $tenantId)
                            ->whereNotNull('parent_id');
                    })
                    ->first() ?? $equityAcc;
            }

            if (!$inventoryAcc || !$equityAcc) {
                return;
            }

            /** @var \App\Domains\Accounting\Services\JournalService $journalService */
            $journalService = app(\App\Domains\Accounting\Services\JournalService::class);

            $absVal = round(abs($totalValue), 2);
            if ($totalValue >= 0) {
                $lines = [
                    [
                        'chart_of_account_id' => $inventoryAcc->id,
                        'debit' => $absVal,
                        'credit' => 0,
                        'description' => "Opening Stock Valuation - {$inventoryAcc->name} ({$productName})",
                    ],
                    [
                        'chart_of_account_id' => $equityAcc->id,
                        'debit' => 0,
                        'credit' => $absVal,
                        'description' => "Opening Stock Valuation - Owner Equity / Capital ({$productName})",
                    ],
                ];
            } else {
                $lines = [
                    [
                        'chart_of_account_id' => $equityAcc->id,
                        'debit' => $absVal,
                        'credit' => 0,
                        'description' => "Opening Stock Revaluation - Owner Equity / Capital ({$productName})",
                    ],
                    [
                        'chart_of_account_id' => $inventoryAcc->id,
                        'debit' => 0,
                        'credit' => $absVal,
                        'description' => "Opening Stock Revaluation - {$inventoryAcc->name} ({$productName})",
                    ],
                ];
            }

            $meta = [
                'tenant_id' => $tenantId,
                'journal_date' => now(),
                'source' => \App\Domains\Accounting\Models\Journal::SOURCE_INVENTORY,
                'reference_type' => 'ProductOpeningStock',
                'reference_id' => $productId,
                'memo' => "Opening Stock Entry for {$productName}",
                'journal_number_prefix' => 'OP-JNL',
            ];

            $journalService->post($lines, $meta);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("StockService: Failed posting opening stock journal for product {$productId}: " . $e->getMessage());
        }
    }

    /**
     * Record an outgoing stock transaction (Outflow).
     */
    public static function recordOutflow(
        int $tenantId,
        int $productId,
        int $warehouseId,
        float $quantity,
        string $referenceType,
        ?int $referenceId = null,
        array $serialNumbers = [],
        ?int $batchId = null,
        ?int $referenceItemId = null,
        ?array $serialCutQuantities = null
    ): StockTransaction {
        return DB::transaction(function () use (
            $tenantId,
            $productId,
            $warehouseId,
            $quantity,
            $referenceType,
            $referenceId,
            $serialNumbers,
            $batchId,
            $referenceItemId,
            $serialCutQuantities
        ) {
            $product = Product::withoutGlobalScopes()->findOrFail($productId);
            $isContinuous = self::isContinuousUom($product);

            // 1. Consume reservation if one existed for this document
            if ($referenceId) {
                self::releaseStock($tenantId, $productId, $warehouseId, $quantity, $referenceType, $referenceId, $referenceItemId);
            }

            $stock = ProductWarehouseStock::query()
                ->where('tenant_id', $tenantId)
                ->where('product_id', $productId)
                ->where('warehouse_id', $warehouseId)
                ->lockForUpdate()
                ->first();

            $currentQty = $stock ? (float)$stock->quantity : 0.0;
            $reservedQty = $stock ? (float)($stock->reserved_qty ?? 0.0) : 0.0;
            $unreserved = max(0.0, $currentQty - $reservedQty);

            if (round($quantity, 4) > round($currentQty, 4)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'quantity' => "Insufficient stock on hand for product '{$product->name}'. Requested: {$quantity}, Available on hand: {$currentQty}."
                ]);
            }

            if (round($quantity, 4) > round($unreserved, 4)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'quantity' => "Insufficient unreserved stock for product '{$product->name}'. Requested: {$quantity}, Available unreserved: {$unreserved} (Total on hand: {$currentQty}, Reserved: {$reservedQty})."
                ]);
            }

            $providedSerials = array_values(array_filter(array_map(fn ($v) => trim((string) $v), $serialNumbers ?? []), fn ($v) => $v !== ''));
            if ($product->track_serial_number) {
                if (!$isContinuous && count($providedSerials) < (int) ceil($quantity)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'serial_numbers' => "Product '{$product->name}' is serial-tracked and requires selecting " . ((int) ceil($quantity)) . " serial number(s). Found: " . count($providedSerials) . "."
                    ]);
                }
                if ($isContinuous && empty($providedSerials) && !in_array($referenceType, ['Production Material Issue', 'Production Order', 'StockTransfer'], true)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'serial_numbers' => "Product '{$product->name}' is serial-tracked and requires selecting serial number(s) covering {$quantity}."
                    ]);
                }
            }

            // Explicit $batchId must ALWAYS be honored first (D2 / D2a)
            if ($batchId) {
                $chosenBatchCheck = Batch::query()
                    ->where('tenant_id', $tenantId)
                    ->where('product_id', $productId)
                    ->where('warehouse_id', $warehouseId)
                    ->lockForUpdate()
                    ->find($batchId);
                if (!$chosenBatchCheck) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'batch_id' => "Selected batch #{$batchId} does not exist in this warehouse for '{$product->name}'.",
                    ]);
                }
                if ((float) $chosenBatchCheck->available_qty + 0.0001 < $quantity) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'batch_id' => "Batch '{$chosenBatchCheck->batch_number}' only has {$chosenBatchCheck->available_qty} available ({$quantity} requested). Pick another batch, split across batches, or leave blank for automatic FIFO pick.",
                    ]);
                }
            }

            $currentCost = $stock ? (float)$stock->unit_cost : (float)$product->cost_price;

            $calculatedUnitCost = $currentCost;
            $totalCostValue = 0.0;
            $remainingToDeduct = $quantity;

            $allocations = [];
            $decrementedBatches = [];

            // 2. Valuation calculation (FIFO lot depletion vs Weighted Average cost pricing; explicit $batchId filters FIRST)
            $inLotsQuery = StockTransaction::query()
                ->where('tenant_id', $tenantId)
                ->where('product_id', $productId)
                ->where('warehouse_id', $warehouseId)
                ->where('type', 'IN')
                ->where('balance_qty', '>', 0)
                ->orderBy('created_at', 'asc')
                ->orderBy('id', 'asc');
            if ($batchId) {
                $inLotsQuery->where('batch_id', $batchId);
            }
            $inLots = $inLotsQuery->get();

            if ($product->inventory_valuation_method === 'FIFO') {

                foreach ($inLots as $lot) {
                    if ($remainingToDeduct <= 0) break;

                    $lotBalance = (float)$lot->balance_qty;
                    if ($lotBalance >= $remainingToDeduct) {
                        $qtyConsumed = $remainingToDeduct;
                        $totalCostValue += $remainingToDeduct * (float)$lot->unit_cost;
                        $lot->update(['balance_qty' => $lotBalance - $remainingToDeduct]);

                        // Reduce linked batch counts if tracked
                        if ($lot->batch_id) {
                            $batch = Batch::find($lot->batch_id);
                            if ($batch) {
                                $batch->decrement('quantity', $remainingToDeduct);
                                $batch->update([
                                    'available_qty' => max(0.0, (float)$batch->available_qty - $remainingToDeduct)
                                ]);
                                $decrementedBatches[$lot->batch_id] = ($decrementedBatches[$lot->batch_id] ?? 0.0) + $remainingToDeduct;
                            }
                        }

                        if ($lot->batch_id) {
                            $allocations[] = [
                                'batch_id' => $lot->batch_id,
                                'quantity_consumed' => $qtyConsumed,
                                'stock_transaction_id' => $lot->id,
                            ];
                        }

                        $remainingToDeduct = 0;
                    } else {
                        $qtyConsumed = $lotBalance;
                        $totalCostValue += $lotBalance * (float)$lot->unit_cost;
                        $lot->update(['balance_qty' => 0]);

                        // Reduce linked batch counts if tracked
                        if ($lot->batch_id) {
                            $batch = Batch::find($lot->batch_id);
                            if ($batch) {
                                $batch->decrement('quantity', $lotBalance);
                                $batch->update([
                                    'available_qty' => max(0.0, (float)$batch->available_qty - $lotBalance)
                                ]);
                                $decrementedBatches[$lot->batch_id] = ($decrementedBatches[$lot->batch_id] ?? 0.0) + $lotBalance;
                            }
                        }

                        if ($lot->batch_id) {
                            $allocations[] = [
                                'batch_id' => $lot->batch_id,
                                'quantity_consumed' => $qtyConsumed,
                                'stock_transaction_id' => $lot->id,
                            ];
                        }

                        $remainingToDeduct -= $lotBalance;
                    }
                }

                if ($remainingToDeduct > 0) {
                    $fallbackRate = (float)($product->cost_price ?: 0.0);
                    $totalCostValue += $remainingToDeduct * $fallbackRate;
                }

                $calculatedUnitCost = $quantity > 0 ? $totalCostValue / $quantity : $currentCost;
            } else {
                $calculatedUnitCost = $currentCost;
                $totalCostValue = $quantity * $calculatedUnitCost;

                // Weighted Average: reuse $inLots (already filtered to explicit $batchId if provided)

                foreach ($inLots as $lot) {
                    if ($remainingToDeduct <= 0) break;
                    $lotBalance = (float)$lot->balance_qty;
                    if ($lotBalance >= $remainingToDeduct) {
                        $qtyConsumed = $remainingToDeduct;
                        $lot->update(['balance_qty' => $lotBalance - $remainingToDeduct]);
                        if ($lot->batch_id) {
                            $batch = Batch::find($lot->batch_id);
                            if ($batch) {
                                $batch->decrement('quantity', $remainingToDeduct);
                                $batch->update([
                                    'available_qty' => max(0.0, (float)$batch->available_qty - $remainingToDeduct)
                                ]);
                                $decrementedBatches[$lot->batch_id] = ($decrementedBatches[$lot->batch_id] ?? 0.0) + $remainingToDeduct;
                            }
                        }
                        if ($lot->batch_id) {
                            $allocations[] = [
                                'batch_id' => $lot->batch_id,
                                'quantity_consumed' => $qtyConsumed,
                                'stock_transaction_id' => $lot->id,
                            ];
                        }
                        $remainingToDeduct = 0;
                    } else {
                        $qtyConsumed = $lotBalance;
                        $lot->update(['balance_qty' => 0]);
                        if ($lot->batch_id) {
                            $batch = Batch::find($lot->batch_id);
                            if ($batch) {
                                $batch->decrement('quantity', $lotBalance);
                                $batch->update([
                                    'available_qty' => max(0.0, (float)$batch->available_qty - $lotBalance)
                                ]);
                                $decrementedBatches[$lot->batch_id] = ($decrementedBatches[$lot->batch_id] ?? 0.0) + $lotBalance;
                            }
                        }
                        if ($lot->batch_id) {
                            $allocations[] = [
                                'batch_id' => $lot->batch_id,
                                'quantity_consumed' => $qtyConsumed,
                                'stock_transaction_id' => $lot->id,
                            ];
                        }
                        $remainingToDeduct -= $lotBalance;
                    }
                }
            }

            // 3. Create Outflow Ledger Record
            $outflowBatchId = $batchId;
            if (!$outflowBatchId && !empty($allocations)) {
                $outflowBatchId = $allocations[0]['batch_id'] ?? null;
            }

            if ($batchId) {
                $alreadyDecremented = (float)($decrementedBatches[$batchId] ?? 0.0);
                $remainingBatchDeduct = max(0.0, $quantity - $alreadyDecremented);
                if ($remainingBatchDeduct > 0.0001) {
                    $chosenBatch = Batch::find($batchId);
                    if ($chosenBatch) {
                        $deductQty = min((float)$chosenBatch->quantity, $remainingBatchDeduct);
                        $chosenBatch->decrement('quantity', $deductQty);
                        $chosenBatch->update([
                            'available_qty' => max(0.0, (float)$chosenBatch->available_qty - $remainingBatchDeduct)
                        ]);
                    }
                }
            }

            $transaction = StockTransaction::create([
                'tenant_id' => $tenantId,
                'product_id' => $productId,
                'warehouse_id' => $warehouseId,
                'batch_id' => $outflowBatchId,
                'type' => 'OUT',
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'quantity' => $quantity,
                'unit_cost' => $calculatedUnitCost,
                'total_value' => $totalCostValue,
                'balance_qty' => 0,
            ]);

            // 4. Update Serial Number Status & normalized partial cuts (serial_number_cuts)
            $serialIds = [];
            $cutCodes = [];
            $shouldHandleSerials = $product->track_serial_number || !empty($providedSerials); // D1c: honor optional serials if explicitly selected
            if ($shouldHandleSerials) {
                $statusOut = match ($referenceType) {
                    'StockTransfer' => 'In-Transit',
                    'StockAdjustment' => 'Unavailable',
                    'Production Material Issue', 'Production Order' => 'Consumed',
                    default => 'Sold',
                };

                $targetRecords = collect();
                if (!empty($providedSerials)) {
                    foreach ($providedSerials as $snString) {
                        $snRecord = SerialNumber::query()
                            ->where('tenant_id', $tenantId)
                            ->where('product_id', $productId)
                            ->where('serial_number', $snString)
                            ->whereIn('status', ['Available', 'Reserved', 'In-Transit'])
                            ->lockForUpdate()
                            ->first();

                        if (!$snRecord) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'serial_numbers' => "Serial number '{$snString}' does not exist or is not available for product '{$product->name}'.",
                            ]);
                        }
                        if ($batchId && $snRecord->batch_id && (int) $snRecord->batch_id !== (int) $batchId) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'serial_numbers' => "Serial number '{$snString}' does not belong to the selected batch.",
                            ]);
                        }
                        $targetRecords->push($snRecord);
                    }
                } elseif ($product->track_serial_number) {
                    // Auto-FIFO pick (only allowed for Production/Transfer auto-flows reached past guard above)
                    $snQuery = SerialNumber::query()
                        ->where('tenant_id', $tenantId)
                        ->where('product_id', $productId)
                        ->where('warehouse_id', $warehouseId)
                        ->where('status', 'Available')
                        ->when($batchId, fn ($q) => $q->where('batch_id', $batchId))
                        ->orderBy('created_at', 'asc')
                        ->orderBy('id', 'asc')
                        ->lockForUpdate();

                    if ($isContinuous) {
                        $covered = 0.0;
                        foreach ($snQuery->get() as $sn) {
                            $targetRecords->push($sn);
                            $covered += max(0.0, (float) ($sn->current_quantity ?? 1.0));
                            if ($covered >= $quantity - 0.0001) break;
                        }
                        if ($covered + 0.0001 < $quantity) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'serial_numbers' => "Insufficient available serial quantity ({$covered} available, {$quantity} required).",
                            ]);
                        }
                    } else {
                        $neededCount = (int) ceil($quantity);
                        $targetRecords = $snQuery->limit($neededCount)->get();
                        if ($targetRecords->count() < $neededCount) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'serial_numbers' => "Insufficient available serial numbers in warehouse ({$targetRecords->count()} available, {$neededCount} required).",
                            ]);
                        }
                    }
                }

                $remainingSnQty = round($quantity, 4);
                foreach ($targetRecords as $snRecord) {
                    $snAvail = max(0.0, (float) ($snRecord->current_quantity ?? 1.0));
                    if ($snAvail <= 0) {
                        $snAvail = 1.0; // legacy rows default
                    }
                    $explicitCut = is_array($serialCutQuantities) && isset($serialCutQuantities[$snRecord->serial_number])
                        ? (float) $serialCutQuantities[$snRecord->serial_number]
                        : null;
                    $takeQty = $isContinuous
                        ? round(min($explicitCut ?? $remainingSnQty, $snAvail), 4)
                        : $snAvail;

                    if ($takeQty <= 0.00005) continue;

                    if ($isContinuous && $takeQty < ($snAvail - 0.0001)) {
                        // Partial cut inside warehouse
                        if ($referenceType === 'StockTransfer') {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'serial_numbers' => "Partial serial transfer is not allowed for '{$snRecord->serial_number}' (roll has {$snAvail}, requested {$takeQty}). Transfer the whole piece instead.",
                            ]);
                        }

                        $nextSeq = \App\Domains\Inventory\Models\SerialNumberCut::withoutGlobalScopes()
                            ->where('tenant_id', $tenantId)
                            ->where('serial_number_id', $snRecord->id)
                            ->count() + 1;
                        $cutCode = $snRecord->serial_number . '-' . str_pad((string) $nextSeq, 2, '0', STR_PAD_LEFT);
                        while (\App\Domains\Inventory\Models\SerialNumberCut::withoutGlobalScopes()
                            ->where('tenant_id', $tenantId)
                            ->where('cut_code', $cutCode)
                            ->exists()) {
                            $nextSeq++;
                            $cutCode = $snRecord->serial_number . '-' . str_pad((string) $nextSeq, 2, '0', STR_PAD_LEFT);
                        }

                        \App\Domains\Inventory\Models\SerialNumberCut::create([
                            'tenant_id' => $tenantId,
                            'serial_number_id' => $snRecord->id,
                            'cut_code' => $cutCode,
                            'quantity' => $takeQty,
                            'reference_type' => $referenceType,
                            'reference_id' => (int) ($referenceId ?? 0),
                            'stock_transaction_id_out' => $transaction->id,
                            'status' => $statusOut,
                        ]);

                        $snRecord->update([
                            'current_quantity' => max(0.0, round($snAvail - $takeQty, 4)),
                            'status' => 'Available',
                        ]);
                        $cutCodes[] = $cutCode;
                    } else {
                        $snRecord->update([
                            'status' => $statusOut,
                            'current_quantity' => 0.0000,
                            'stock_transaction_id_out' => $transaction->id,
                        ]);
                    }

                    $serialIds[] = $snRecord->id;
                    $remainingSnQty = max(0.0, round($remainingSnQty - $takeQty, 4));
                }

                if ($isContinuous && $product->track_serial_number && $remainingSnQty > 0.0001) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'serial_numbers' => "Selected serial(s) do not cover {$quantity} for '{$product->name}' (short by {$remainingSnQty}).",
                    ]);
                }
            }

            // 5. Update Warehouse Stock totals
            if ($stock) {
                $newQty = max(0.0, $currentQty - $quantity);
                $updateData = [
                    'quantity' => $newQty,
                    'available_qty' => max(0.0, $newQty - (float)$stock->reserved_qty)
                ];

                if ($product && $product->inventory_valuation_method === 'FIFO') {
                    $nextLot = StockTransaction::where('tenant_id', $tenantId)
                        ->where('product_id', $productId)
                        ->where('warehouse_id', $warehouseId)
                        ->where('type', 'IN')
                        ->where('balance_qty', '>', 0)
                        ->orderBy('created_at', 'asc')
                        ->first();
                    if ($nextLot) {
                        $updateData['unit_cost'] = (float)$nextLot->unit_cost;
                    }
                }

                $stock->update($updateData);
            }

            // Attach details of allocations and serials consumed to transaction
            $transaction->consumed_allocations = $allocations;
            $transaction->consumed_serial_ids = $serialIds;
            $transaction->created_cut_codes = $cutCodes;

            event(new StockOutflowRecorded($transaction));

            // Check for low stock & out-of-stock triggers
            if ($product) {
                $totalStock = \App\Domains\Inventory\Models\ProductWarehouseStock::where('tenant_id', $tenantId)
                    ->where('product_id', $productId)
                    ->sum('quantity');

                $warehouseObj = \App\Domains\Inventory\Models\Warehouse::find($warehouseId);
                $whName = $warehouseObj?->name ?? 'Main Warehouse';

                if ($totalStock <= 0) {
                    \App\Domains\Inventory\Services\InventoryNotificationService::notifyOutOfStock(
                        product: $product,
                        warehouseName: $whName
                    );
                }

                if ((float)($product->reorder_point ?? 0) > 0 && $totalStock <= (float)$product->reorder_point) {
                    \App\Domains\Inventory\Services\InventoryNotificationService::notifyStockLow(
                        product: $product,
                        currentStock: (float)$totalStock,
                        reorderPoint: (float)$product->reorder_point,
                        warehouseName: $whName
                    );
                }
            }

            return $transaction;
        });
    }
}
