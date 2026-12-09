<?php

namespace App\Domains\Inventory\Services;

use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\ProductWarehouseStock;
use App\Domains\Inventory\Models\StockTransaction;
use App\Domains\Inventory\Models\Tank;
use App\Domains\Inventory\Models\SerialNumber;
use App\Domains\Inventory\Models\Batch;
use App\Domains\Inventory\Models\StockReservation;
use App\Domains\Inventory\Events\StockOutflowRecorded;
use Illuminate\Support\Facades\DB;

class StockService
{
    /**
     * Lock the tank row and confirm it belongs to the warehouse. Null tank = warehouse-level stock.
     */
    private static function lockTank(?int $tankId, int $warehouseId): ?Tank
    {
        if (!$tankId) {
            return null;
        }

        $tank = Tank::withoutGlobalScopes()->lockForUpdate()->find($tankId);
        if (!$tank || (int) $tank->warehouse_id !== $warehouseId) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'tank_id' => 'Selected tank does not belong to the selected warehouse.',
            ]);
        }

        return $tank;
    }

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
        array $selectedSerials = []
    ): StockReservation {
        return DB::transaction(function () use ($tenantId, $productId, $warehouseId, $qty, $referenceType, $referenceId, $referenceItemId, $expiresAt, $selectedSerials) {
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
            if ($product && $product->track_serial_number) {
                $query = SerialNumber::query()
                    ->where('tenant_id', $tenantId)
                    ->where('product_id', $productId)
                    ->where('warehouse_id', $warehouseId)
                    ->where('status', 'Available')
                    ->lockForUpdate();

                if (!empty($selectedSerials)) {
                    $query->whereIn('serial_number', $selectedSerials);
                } else {
                    $query->limit((int)$qty);
                }

                $serials = $query->get();

                if ($serials->count() < (int)$qty) {
                    throw new \InvalidArgumentException("Cannot reserve {$qty} serial(s). Only {$serials->count()} available serial(s) found in this warehouse.");
                }

                foreach ($serials as $serial) {
                    $serial->update([
                        'status' => 'Reserved',
                        'material_requirement_item_id' => ($referenceType === 'DeliveryOrder' || $referenceType === 'MaterialRequirement') ? $referenceItemId : $serial->material_requirement_item_id,
                    ]);
                }
            }

            // 2. Adjust batch availability if batch tracked (must have sufficient available physical batch stock)
            if ($product && $product->track_batch) {
                $batches = Batch::query()
                    ->where('tenant_id', $tenantId)
                    ->where('product_id', $productId)
                    ->where('warehouse_id', $warehouseId)
                    ->where('available_qty', '>', 0)
                    ->orderBy('expiry_date', 'asc')
                    ->lockForUpdate()
                    ->get();

                $totalBatchAvail = (float)$batches->sum('available_qty');
                if ($qty > $totalBatchAvail + 0.0001) {
                    throw new \InvalidArgumentException("Cannot reserve {$qty} batch units. Only {$totalBatchAvail} available batch stock found in this warehouse.");
                }

                $remainingToReserve = $qty;
                foreach ($batches as $batch) {
                    if ($remainingToReserve <= 0) break;
                    $avail = (float)$batch->available_qty;
                    if ($avail >= $remainingToReserve) {
                        $batch->decrement('available_qty', $remainingToReserve);
                        $remainingToReserve = 0;
                    } else {
                        $batch->update(['available_qty' => 0]);
                        $remainingToReserve -= $avail;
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

            // Restore batch availability if tracked
            if ($product && $product->track_batch) {
                self::restoreBatchAvailability($tenantId, $productId, $warehouseId, $releaseQty);
            }
        });
    }

    /**
     * Restore available_qty on batches when a reservation is released or consumed prior to outflow.
     */
    public static function restoreBatchAvailability(int $tenantId, int $productId, int $warehouseId, float $qty): void
    {
        if ($qty <= 0) {
            return;
        }

        $batches = Batch::query()
            ->where('tenant_id', $tenantId)
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->orderBy('expiry_date', 'asc')
            ->get();

        $remainingToRestore = $qty;
        foreach ($batches as $batch) {
            if ($remainingToRestore <= 0) {
                break;
            }
            $capacity = max(0.0, (float) $batch->quantity - (float) $batch->available_qty);
            if ($capacity > 0) {
                $restore = min($remainingToRestore, $capacity);
                $batch->increment('available_qty', $restore);
                $remainingToRestore -= $restore;
            }
        }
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
        ?int $tankId = null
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
            $tankId
        ) {
            $product = Product::withoutGlobalScopes()->findOrFail($productId);

            // Tank rules: tank must sit in this warehouse and hold one product at a time.
            if ($tank = self::lockTank($tankId, $warehouseId)) {
                if ($tank->product_id && (int) $tank->product_id !== $productId && $tank->stockQty() > 0.0001) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'tank_id' => "Tank {$tank->code} already holds another product. A tank holds one product at a time.",
                    ]);
                }
                if ((int) $tank->product_id !== $productId) {
                    $tank->update(['product_id' => $productId]);
                }
            }

            // 1. Manage batch details if batch tracking is active
            $batchId = null;
            $batch = null;
            if ($product->track_batch && !empty($batchNumber)) {
                $batch = Batch::query()->where('tenant_id', $tenantId)
                    ->where('product_id', $productId)
                    ->where('warehouse_id', $warehouseId)
                    ->where('batch_number', $batchNumber)
                    ->first();

                if ($batch) {
                    $batch->increment('quantity', $quantity);
                    $batch->increment('available_qty', $quantity);
                    if ($expiryDate) {
                        $batch->update(['expiry_date' => \Carbon\Carbon::parse($expiryDate)]);
                    }
                } else {
                    $batch = Batch::create([
                        'tenant_id' => $tenantId,
                        'product_id' => $productId,
                        'warehouse_id' => $warehouseId,
                        'batch_number' => $batchNumber,
                        'quantity' => $quantity,
                        'available_qty' => $quantity,
                        'manufacturing_date' => $mfgDate ? \Carbon\Carbon::parse($mfgDate) : now(),
                        'expiry_date' => $expiryDate ? \Carbon\Carbon::parse($expiryDate) : now()->addYear(),
                    ]);
                }
                $batchId = $batch->id;
            }

            // 2. Create Inflow Ledger Record
            $transaction = StockTransaction::create([
                'tenant_id' => $tenantId,
                'product_id' => $productId,
                'warehouse_id' => $warehouseId,
                'tank_id' => $tankId,
                'batch_id' => $batchId,
                'type' => 'IN',
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'quantity' => $quantity,
                'unit_cost' => $unitCost,
                'total_value' => $quantity * $unitCost,
                'balance_qty' => $quantity,
            ]);

            // 3. Register Serial Numbers
            $createdSerials = [];
            if (!empty($serialNumbers)) {
                if (!$product->track_serial_number) {
                    $product->update(['track_serial_number' => true]);
                }
                foreach ($serialNumbers as $snString) {
                    $snString = trim((string)$snString);
                    if (empty($snString)) continue;

                    $existingSn = SerialNumber::query()
                        ->where('tenant_id', $tenantId)
                        ->where('product_id', $productId)
                        ->where(function($q) use ($snString) {
                            $q->where('serial_number', $snString)
                              ->orWhere('serial_number', 'like', "%-{$snString}")
                              ->orWhere('serial_number', 'like', "%{$snString}");
                        })
                        ->first();

                    $snKey = $existingSn ? $existingSn->serial_number : $snString;
                    $purchaseRate = ($existingSn && (float)$existingSn->purchase_rate > 0)
                        ? (float)$existingSn->purchase_rate
                        : $unitCost;

                    $createdSerials[] = SerialNumber::query()->updateOrCreate(
                        [
                            'tenant_id' => $tenantId,
                            'product_id' => $productId,
                            'serial_number' => $snKey,
                        ],
                        [
                            'status' => 'Available',
                            'warehouse_id' => $warehouseId,
                            'batch_id' => $batchId,
                            'purchase_rate' => $purchaseRate,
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
        ?int $tankId = null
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
            $tankId
        ) {
            $product = Product::withoutGlobalScopes()->findOrFail($productId);

            // Tank rules: tank must sit in this warehouse and cannot go below its own stock of this product.
            $tank = self::lockTank($tankId, $warehouseId);
            if ($tank) {
                $tankQty = $tank->stockQty($productId);
                if (round($quantity, 4) > round($tankQty, 4)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'tank_id' => "Tank {$tank->code} has only {$tankQty} of '{$product->name}'. Requested: {$quantity}.",
                    ]);
                }
            }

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

            if ($product->track_serial_number) {
                $providedSerials = array_filter($serialNumbers ?? []);
                if (count($providedSerials) < (int)$quantity) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'serial_numbers' => "Product '{$product->name}' is serial-tracked and requires selecting exactly {$quantity} serial number(s). Found: " . count($providedSerials) . "."
                    ]);
                }
            }

            $currentCost = $stock ? (float)$stock->unit_cost : (float)$product->cost_price;

            $calculatedUnitCost = $currentCost;
            $totalCostValue = 0.0;
            $remainingToDeduct = $quantity;

            $allocations = [];
            $decrementedBatches = [];

            // 2. Valuation calculation (FIFO lot depletion vs Weighted Average cost pricing)
            if ($product->inventory_valuation_method === 'FIFO') {
                $inLots = StockTransaction::query()
                    ->where('tenant_id', $tenantId)
                    ->where('product_id', $productId)
                    ->where('warehouse_id', $warehouseId)
                    ->where('type', 'IN')
                    ->where('balance_qty', '>', 0)
                    ->when($tankId, fn ($q) => $q->where('tank_id', $tankId)) // an issue from a tank uses that tank's lots only
                    ->orderBy('created_at', 'asc')
                    ->get();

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

                // Also deplete balance_qty and Batch quantities chronologically for Weighted Average lots
                $inLots = StockTransaction::query()
                    ->where('tenant_id', $tenantId)
                    ->where('product_id', $productId)
                    ->where('warehouse_id', $warehouseId)
                    ->where('type', 'IN')
                    ->where('balance_qty', '>', 0)
                    ->when($tankId, fn ($q) => $q->where('tank_id', $tankId)) // an issue from a tank uses that tank's lots only
                    ->orderBy('created_at', 'asc')
                    ->get();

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
                'tank_id' => $tankId,
                'batch_id' => $outflowBatchId,
                'type' => 'OUT',
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'quantity' => $quantity,
                'unit_cost' => $calculatedUnitCost,
                'total_value' => $totalCostValue,
                'balance_qty' => 0,
            ]);

            // Empty tank has no product.
            if ($tank && $tank->stockQty() <= 0.0001) {
                $tank->update(['product_id' => null]);
            }

            // 4. Update Serial Number Status
            $serialIds = [];
            if ($product->track_serial_number) {
                $statusOut = match ($referenceType) {
                    'StockTransfer' => 'In-Transit',
                    'StockAdjustment' => 'Unavailable',
                    default => 'Sold',
                };

                if (!empty($serialNumbers)) {
                    foreach ($serialNumbers as $snString) {
                        if (empty($snString)) continue;
                        $snRecord = SerialNumber::query()
                            ->where('tenant_id', $tenantId)
                            ->where('product_id', $productId)
                            ->where(function ($q) use ($snString) {
                                $q->where('serial_number', $snString)
                                  ->orWhere('serial_number', 'like', "%-{$snString}")
                                  ->orWhere('serial_number', 'like', "%{$snString}");
                            })
                            ->whereIn('status', ['Available', 'Reserved', 'In-Transit'])
                            ->lockForUpdate()
                            ->first();

                        if ($snRecord) {
                            $snRecord->update([
                                'status' => $statusOut,
                                'stock_transaction_id_out' => $transaction->id,
                            ]);
                            $serialIds[] = $snRecord->id;
                        }
                    }
                } else {
                    $neededCount = (int) round($quantity);
                    if ($neededCount > 0) {
                        $snRecords = SerialNumber::query()
                            ->where('tenant_id', $tenantId)
                            ->where('product_id', $productId)
                            ->where('warehouse_id', $warehouseId)
                            ->where('status', 'Available')
                            ->orderBy('id', 'asc')
                            ->limit($neededCount)
                            ->lockForUpdate()
                            ->get();

                        if ($snRecords->count() < $neededCount) {
                            throw ValidationException::withMessages([
                                'serial_numbers' => "Insufficient available serial numbers in warehouse ({$snRecords->count()} available, {$neededCount} required).",
                            ]);
                        }

                        foreach ($snRecords as $snRecord) {
                            $snRecord->update([
                                'status' => $statusOut,
                                'stock_transaction_id_out' => $transaction->id,
                            ]);
                            $serialIds[] = $snRecord->id;
                        }
                    }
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
