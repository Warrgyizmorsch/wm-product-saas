<?php

namespace App\Domains\Inventory\Services;

use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\ScrapDisposal;
use App\Domains\Inventory\Models\ScrapDisposalAllocation;
use App\Domains\Inventory\Models\ScrapDisposalLine;
use App\Domains\Inventory\Models\ScrapStock;
use App\Domains\Sales\Services\SalesInvoiceCreationService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ScrapDisposalService
{
    public function __construct(
        private readonly SalesInvoiceCreationService $invoiceCreator,
    ) {}

    /**
     * Create a Scrap Disposal memo or Scrap Sale (linked to a Draft Sales Invoice with no Sales Order).
     *
     * Enforces live cross-row sum validation per scrap_stock_id inside a locked DB transaction.
     */
    public function createDisposal(int $tenantId, array $data, int $userId): ScrapDisposal
    {
        $mode = (string) ($data['mode'] ?? ScrapDisposal::MODE_DISPOSED);
        if (!in_array($mode, [ScrapDisposal::MODE_SOLD, ScrapDisposal::MODE_DISPOSED], true)) {
            throw new InvalidArgumentException('Invalid disposal mode. Expected sold or disposed.');
        }

        $isSold = $mode === ScrapDisposal::MODE_SOLD;
        $customerId = $isSold ? (int) ($data['customer_id'] ?? 0) : null;
        if ($isSold && $customerId <= 0) {
            throw new InvalidArgumentException('Customer selection is required to generate a Draft Sales Invoice.');
        }

        $linesInput = $data['lines'] ?? [];
        if (empty($linesInput)) {
            throw new InvalidArgumentException('Add at least one product line with allocated scrap batches.');
        }

        return DB::transaction(function () use ($tenantId, $data, $userId, $mode, $isSold, $customerId, $linesInput) {
            $companyId = $data['company_id'] ?? company_id();
            $branchId = $data['branch_id'] ?? branch_id();
            $taxType = $isSold ? (string) ($data['tax_type'] ?? 'item_wise_tax') : 'without_tax';
            $gstType = $isSold ? (string) ($data['gst_type'] ?? 'cgst_sgst') : 'cgst_sgst';

            // Collect all referenced scrap_stock_ids and aggregate requested qty per batch
            $batchTotals = [];
            $preparedLines = [];

            foreach ($linesInput as $lineIdx => $line) {
                $rowNum = $lineIdx + 1;
                $productId = (int) ($line['product_id'] ?? 0);
                if ($productId <= 0) {
                    throw new InvalidArgumentException("Row #{$rowNum}: please select a product.");
                }

                $allocs = array_values(array_filter(
                    $line['allocations'] ?? [],
                    fn ($a) => isset($a['scrap_stock_id']) && (float) ($a['quantity'] ?? 0) > 0
                ));

                if (empty($allocs)) {
                    throw new InvalidArgumentException("Row #{$rowNum}: please allocate at least one scrap batch.");
                }

                $lineRate = $isSold ? round(max(0.0, (float) ($line['unit_price'] ?? 0)), 4) : 0.0;
                $lineTaxRate = ($isSold && $taxType === 'item_wise_tax') ? round(max(0.0, (float) ($line['tax_rate'] ?? 0)), 4) : 0.0;

                $lineQty = 0.0;
                $normalizedAllocs = [];
                foreach ($allocs as $a) {
                    $stockId = (int) $a['scrap_stock_id'];
                    $qty = round((float) $a['quantity'], 4);
                    if ($qty <= 0) {
                        continue;
                    }
                    $batchTotals[$stockId] = round(($batchTotals[$stockId] ?? 0.0) + $qty, 4);
                    $lineQty = round($lineQty + $qty, 4);
                    $normalizedAllocs[] = ['scrap_stock_id' => $stockId, 'quantity' => $qty];
                }

                if ($lineQty <= 0 || empty($normalizedAllocs)) {
                    throw new InvalidArgumentException("Row #{$rowNum}: allocated quantity must be greater than zero.");
                }

                $preparedLines[] = [
                    'row_num' => $rowNum,
                    'product_id' => $productId,
                    'quantity' => $lineQty,
                    'unit_price' => $lineRate,
                    'tax_rate' => $lineTaxRate,
                    'allocations' => $normalizedAllocs,
                ];
            }

            // Lock all referenced scrap batches & validate cross-row combined quantities
            $lockedBatches = ScrapStock::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereIn('id', array_keys($batchTotals))
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($batchTotals as $stockId => $requestedTotal) {
                $batch = $lockedBatches->get($stockId);
                if (!$batch) {
                    throw new InvalidArgumentException("Scrap batch #{$stockId} was not found.");
                }
                if ($requestedTotal > ((float) $batch->remaining_qty + 0.0001)) {
                    throw new InvalidArgumentException(
                        "Batch {$batch->scrap_code}: combined allocated qty (" . $this->fmt($requestedTotal)
                        . ") exceeds remaining available qty (" . $this->fmt((float) $batch->remaining_qty) . ")."
                    );
                }
            }

            // Also ensure each allocated batch belongs to its line's product
            foreach ($preparedLines as $line) {
                foreach ($line['allocations'] as $alloc) {
                    $batch = $lockedBatches->get($alloc['scrap_stock_id']);
                    if ((int) $batch->product_id !== (int) $line['product_id']) {
                        throw new InvalidArgumentException(
                            "Row #{$line['row_num']}: batch {$batch->scrap_code} does not match the selected product."
                        );
                    }
                }
            }

            $disposalNumber = $this->generateNextNumber($tenantId);

            $disposal = ScrapDisposal::create([
                'tenant_id' => $tenantId,
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'disposal_number' => $disposalNumber,
                'mode' => $mode,
                'customer_id' => $customerId,
                'disposal_date' => $data['disposal_date'] ?? now()->toDateString(),
                'due_date' => $isSold ? ($data['due_date'] ?? now()->addDays(15)->toDateString()) : null,
                'payment_terms' => $isSold ? ($data['payment_terms'] ?? null) : null,
                'reason' => !$isSold ? ($data['reason'] ?? null) : null,
                'witnessed_by' => !$isSold ? ($data['witnessed_by'] ?? null) : null,
                'gate_pass_no' => !empty($data['gate_pass_no']) ? trim((string) $data['gate_pass_no']) : null,
                'vehicle_no' => !empty($data['vehicle_no']) ? trim((string) $data['vehicle_no']) : null,
                'tax_type' => $taxType,
                'gst_type' => $gstType,
                'notes' => $data['notes'] ?? null,
                'status' => 'completed',
                'created_by' => $userId,
            ]);

            $totalQty = 0.0;
            $totalCost = 0.0;
            $totalSubtotal = 0.0;
            $totalTax = 0.0;
            $invoiceItems = [];

            $products = Product::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereIn('id', array_unique(array_column($preparedLines, 'product_id')))
                ->get()
                ->keyBy('id');

            foreach ($preparedLines as $lineData) {
                $product = $products->get($lineData['product_id']);
                $lineSubtotal = round($lineData['quantity'] * $lineData['unit_price'], 4);
                $lineTax = round($lineSubtotal * ($lineData['tax_rate'] / 100), 4);
                $lineTotal = round($lineSubtotal + $lineTax, 4);

                $lineCost = 0.0;
                foreach ($lineData['allocations'] as $alloc) {
                    $batch = $lockedBatches->get($alloc['scrap_stock_id']);
                    $lineCost = round($lineCost + ($alloc['quantity'] * (float) $batch->unit_cost), 4);
                }

                $line = ScrapDisposalLine::create([
                    'tenant_id' => $tenantId,
                    'scrap_disposal_id' => $disposal->id,
                    'product_id' => $lineData['product_id'],
                    'uom_id' => $product?->uom_id,
                    'quantity' => $lineData['quantity'],
                    'unit_price' => $lineData['unit_price'],
                    'tax_rate' => $lineData['tax_rate'],
                    'tax_amount' => $lineTax,
                    'subtotal' => $lineSubtotal,
                    'total_amount' => $lineTotal,
                    'estimated_cost' => $lineCost,
                ]);

                $batchCodes = [];
                foreach ($lineData['allocations'] as $alloc) {
                    /** @var ScrapStock $batch */
                    $batch = $lockedBatches->get($alloc['scrap_stock_id']);
                    $allocCost = round($alloc['quantity'] * (float) $batch->unit_cost, 4);
                    $allocRecovery = $isSold ? round($alloc['quantity'] * $lineData['unit_price'], 4) : 0.0;
                    $allocLoss = round($allocCost - $allocRecovery, 4);

                    ScrapDisposalAllocation::create([
                        'tenant_id' => $tenantId,
                        'scrap_disposal_id' => $disposal->id,
                        'scrap_disposal_line_id' => $line->id,
                        'scrap_stock_id' => $batch->id,
                        'quantity' => $alloc['quantity'],
                        'unit_cost' => (float) $batch->unit_cost,
                        'allocated_cost' => $allocCost,
                        'allocated_recovery' => $allocRecovery,
                        'net_loss' => $allocLoss,
                    ]);

                    // Update batch balance & status
                    $batch->disposed_qty = round((float) $batch->disposed_qty + $alloc['quantity'], 4);
                    $batch->remaining_qty = max(0.0, round((float) $batch->initial_qty - $batch->disposed_qty, 4));
                    $batch->status = $batch->remaining_qty <= 0.0001
                        ? ScrapStock::STATUS_DISPOSED
                        : ScrapStock::STATUS_PARTIAL;
                    $batch->save();

                    $batchCodes[] = $batch->scrap_code . ' (' . $this->fmt($alloc['quantity']) . ')';
                }

                $totalQty = round($totalQty + $lineData['quantity'], 4);
                $totalCost = round($totalCost + $lineCost, 4);
                $totalSubtotal = round($totalSubtotal + $lineSubtotal, 4);
                $totalTax = round($totalTax + $lineTax, 4);

                if ($isSold) {
                    $invoiceItems[] = [
                        'product_id' => $lineData['product_id'],
                        'item_name' => $product?->name ?? ('Product #' . $lineData['product_id']),
                        'description' => 'Scrap Sale ' . $disposalNumber . ' — Batches: ' . implode(', ', $batchCodes),
                        'quantity' => $lineData['quantity'],
                        'unit_price' => $lineData['unit_price'],
                        'tax_rate' => $lineData['tax_rate'],
                    ];
                }
            }

            $totalRecovered = round($totalSubtotal + $totalTax, 4);
            $netLoss = round($totalCost - $totalSubtotal, 4);

            $salesInvoiceId = null;
            if ($isSold) {
                $invoiceNotes = "Scrap Sale Ref: {$disposalNumber}";
                if (!empty($disposal->gate_pass_no)) {
                    $invoiceNotes .= " | Gate Pass: {$disposal->gate_pass_no}";
                }
                if (!empty($disposal->vehicle_no)) {
                    $invoiceNotes .= " | Vehicle: {$disposal->vehicle_no}";
                }
                if (!empty($disposal->notes)) {
                    $invoiceNotes .= "\n" . $disposal->notes;
                }

                $invoice = $this->invoiceCreator->createDraftInvoice([
                    'tenant_id' => $tenantId,
                    'company_id' => $companyId,
                    'branch_id' => $branchId,
                    'customer_id' => $customerId,
                    'sales_order_id' => null,
                    'source_type' => 'scrap_sale',
                    'invoice_date' => $disposal->disposal_date?->toDateString() ?? now()->toDateString(),
                    'due_date' => $disposal->due_date?->toDateString() ?? now()->addDays(15)->toDateString(),
                    'payment_terms' => $disposal->payment_terms,
                    'tax_type' => $taxType,
                    'gst_type' => $gstType,
                    'discount_type' => 'without_discount',
                    'notes' => $invoiceNotes,
                    'items' => $invoiceItems,
                ]);
                $salesInvoiceId = $invoice->id;
            }

            $disposal->update([
                'sales_invoice_id' => $salesInvoiceId,
                'total_qty' => $totalQty,
                'total_cost' => $totalCost,
                'subtotal' => $totalSubtotal,
                'tax_amount' => $totalTax,
                'total_recovered' => $totalRecovered,
                'net_loss' => $netLoss,
            ]);

            // Write-Off Memo clears Scrap Inventory immediately; Sale of Scrap clears when Draft Invoice is Posted.
            if (!$isSold && $totalCost > 0) {
                app(\App\Domains\Accounting\Services\ScrapAccountingService::class)
                    ->postScrapDisposalClearing($disposal->fresh(), (string) ($disposal->reason ?? ''));
            }

            return $disposal->load(['lines.product', 'lines.allocations.scrapStock', 'customer', 'invoice']);
        });
    }

    public function restoreScrapDisposal(int $tenantId, int $disposalId, int $userId, string $reasonNote = ''): ScrapDisposal
    {
        return DB::transaction(function () use ($tenantId, $disposalId, $userId, $reasonNote) {
            $disposal = ScrapDisposal::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->with('allocations')
                ->lockForUpdate()
                ->findOrFail($disposalId);

            if ($disposal->status === 'reversed') {
                throw new InvalidArgumentException("Disposal {$disposal->disposal_number} is already reversed.");
            }

            foreach ($disposal->allocations as $alloc) {
                $batch = ScrapStock::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->lockForUpdate()
                    ->find($alloc->scrap_stock_id);
                if (!$batch) {
                    continue;
                }
                $batch->disposed_qty = max(0.0, round((float) $batch->disposed_qty - (float) $alloc->quantity, 4));
                $batch->remaining_qty = max(0.0, round((float) $batch->initial_qty - $batch->disposed_qty, 4));
                $batch->status = $batch->disposed_qty <= 0.0001
                    ? ScrapStock::STATUS_PENDING
                    : ($batch->remaining_qty <= 0.0001 ? ScrapStock::STATUS_DISPOSED : ScrapStock::STATUS_PARTIAL);
                $batch->save();
            }

            $append = trim(($disposal->notes ?? '') . "\nReversed on " . now()->format('Y-m-d H:i') . " by user #{$userId}" . ($reasonNote ? ": {$reasonNote}" : ''));
            $disposal->update([
                'status' => 'reversed',
                'notes' => $append,
            ]);

            if ((float) $disposal->total_cost > 0) {
                app(\App\Domains\Accounting\Services\ScrapAccountingService::class)
                    ->reverseScrapDisposalClearing($disposal, $reasonNote);
            }

            return $disposal->fresh(['allocations.scrapStock', 'invoice']);
        });
    }

    public function generateNextNumber(int $tenantId): string
    {
        $prefix = 'DSP-' . now()->format('Ym') . '-';
        $latest = ScrapDisposal::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('disposal_number', 'like', $prefix . '%')
            ->orderByDesc('id')
            ->value('disposal_number');

        $seq = 1;
        if ($latest && preg_match('/(\d+)$/', (string) $latest, $m)) {
            $seq = ((int) $m[1]) + 1;
        }

        do {
            $num = $prefix . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
            $seq++;
        } while (ScrapDisposal::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('disposal_number', $num)->exists());

        return $num;
    }

    private function fmt(float $n): string
    {
        $rounded = round($n, 4);
        return floor($rounded) == $rounded
            ? number_format($rounded, 0, '.', '')
            : rtrim(rtrim(number_format($rounded, 4, '.', ''), '0'), '.');
    }
}
