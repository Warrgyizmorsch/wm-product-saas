<?php

namespace App\Domains\Inventory\Controllers;

use App\Http\Controllers\Controller;
use App\Domains\Inventory\Models\StockAdjustment;
use App\Domains\Inventory\Models\StockAdjustmentItem;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Services\StockService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use App\Exports\StockAdjustmentExport;
use Maatwebsite\Excel\Facades\Excel;

class StockAdjustmentController extends Controller
{
    /**
     * Export Stock Adjustments to Excel with custom columns and active query filters
     */
    public function export(Request $request)
    {
        $this->authorize('viewAny', StockAdjustment::class);
        $tenantId = current_tenant_id() ?? tenant_id() ?? auth()->user()?->tenant_id ?? 1;

        return Excel::download(
            new StockAdjustmentExport($tenantId, $request->all()),
            'stock_adjustments_export_' . date('Y-m-d_His') . '.xlsx'
        );
    }

    public function index(Request $request)
    {
        $this->authorize('viewAny', StockAdjustment::class);

        $tenantId = current_tenant_id() ?? tenant_id() ?? 1;

        $query = StockAdjustment::query()
            ->with(['warehouse', 'creator', 'items.product'])
            ->where('tenant_id', $tenantId);

        if ($request->filled('reason')) {
            $query->where('reason', $request->reason);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('warehouse_id')) {
            $query->where('warehouse_id', $request->warehouse_id);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where('adjustment_number', 'LIKE', "%{$search}%");
        }

        $sortBy = $request->input('sort_by', 'created_at');
        $sortOrder = $request->input('sort_order', 'desc');

        if (in_array($sortBy, ['adjustment_number', 'adjustment_date', 'status', 'created_at'])) {
            $query->orderBy($sortBy, $sortOrder === 'asc' ? 'asc' : 'desc');
        } else {
            $query->orderBy('created_at', 'desc');
        }

        $adjustments = $query->paginate(15);
        $warehouses = Warehouse::where('tenant_id', $tenantId)->get();

        return view('modules.inventory.adjustments.index', compact('adjustments', 'warehouses'));
    }

    public function create()
    {
        $this->authorize('create', StockAdjustment::class);

        $tenantId = current_tenant_id() ?? tenant_id() ?? 1;
        $warehouses = Warehouse::where('tenant_id', $tenantId)->get();
        $products = Product::where('tenant_id', $tenantId)->orderBy('name')->get();

        return view('modules.inventory.adjustments.create', compact('warehouses', 'products'));
    }

    public function store(Request $request)
    {
        $this->authorize('create', StockAdjustment::class);

        $tenantId = current_tenant_id() ?? tenant_id() ?? 1;

        $validated = $request->validate([
            'warehouse_id' => [
                'required',
                Rule::exists('warehouses', 'id')->where('tenant_id', $tenantId),
            ],
            'adjustment_date' => 'required|date',
            'reason' => 'required|in:Damaged,Expired,Stock Count Variance,Theft/Loss,Scrap,Sample,Other',
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.product_id' => [
                'required',
                Rule::exists('products', 'id')->where('tenant_id', $tenantId),
            ],
            'items.*.type' => 'required|in:Addition,Deduction',
            'items.*.quantity' => 'required|numeric|gt:0',
            'items.*.unit_cost' => 'nullable|numeric|min:0',
            'items.*.batch_id' => 'nullable',
            'items.*.batch_number' => 'nullable|string',
            'items.*.expiry_date' => 'nullable|date',
            'items.*.serial_numbers' => 'nullable',
        ]);

        // Validate available stock + batch/serial requirements for Addition and Deduction items
        foreach ($validated['items'] as $item) {
            $product = Product::where('tenant_id', $tenantId)->find($item['product_id']);
            $prodName = $product ? $product->name : 'Product #' . $item['product_id'];
            $snArr = [];
            if (!empty($item['serial_numbers'])) {
                $snArr = is_array($item['serial_numbers'])
                    ? array_values(array_filter(array_map('trim', $item['serial_numbers'])))
                    : array_values(array_filter(array_map('trim', preg_split('/[\r\n,;]+/', (string) $item['serial_numbers']))));
            }
            if ($product && $product->track_batch && empty($item['batch_id']) && empty(trim((string) ($item['batch_number'] ?? '')))) {
                return back()->withInput()->with('error', "Product '{$prodName}' is batch-tracked. Please select or enter a batch number.");
            }
            if ($product && $product->track_serial_number) {
                $isCont = StockService::isContinuousUom($product);
                if (empty($snArr)) {
                    return back()->withInput()->with('error', "Product '{$prodName}' is serial-tracked. Please provide serial number(s).");
                }
                if (!$isCont && count($snArr) < (int) ceil((float) $item['quantity'])) {
                    return back()->withInput()->with('error', "Product '{$prodName}' requires " . ((int) ceil((float) $item['quantity'])) . " serial number(s).");
                }
            }
            if ($item['type'] === 'Deduction') {
                $stock = \App\Domains\Inventory\Models\ProductWarehouseStock::where('tenant_id', $tenantId)
                    ->where('product_id', $item['product_id'])
                    ->where('warehouse_id', $validated['warehouse_id'])
                    ->first();
                $availQty = $stock ? (float)$stock->available_qty : 0.0;
                if ((float)$item['quantity'] > ($availQty + 0.0001)) {
                    return back()->withInput()->with('error', "Cannot deduct {$item['quantity']} units of '{$prodName}'. Only {$availQty} units available in selected warehouse.");
                }
            }
        }

        $adjustment = DB::transaction(function () use ($validated, $tenantId) {
            $adjNumber = 'ADJ-' . strtoupper(uniqid());

            $adjustment = StockAdjustment::create([
                'tenant_id' => $tenantId,
                'company_id' => company_id() ?? auth()->user()?->company_id,
                'branch_id' => branch_id() ?? auth()->user()?->branch_id,
                'adjustment_number' => $adjNumber,
                'warehouse_id' => $validated['warehouse_id'],
                'adjustment_date' => $validated['adjustment_date'],
                'reason' => $validated['reason'],
                'status' => 'Draft',
                'notes' => $validated['notes'] ?? null,
                'created_by' => Auth::id(),
            ]);

            foreach ($validated['items'] as $item) {
                $product = Product::where('tenant_id', $tenantId)->find($item['product_id']);
                $unitCost = isset($item['unit_cost']) && $item['unit_cost'] > 0 
                    ? convert_to_base((float)$item['unit_cost']) 
                    : (float)($product?->cost_price ?? 0);
                $total = (float)$item['quantity'] * $unitCost;

                // Handle batch creation or linking for Addition items
                $batchId = $item['batch_id'] ?? null;
                if (!$batchId && !empty($item['batch_number'])) {
                    $batchNumber = trim($item['batch_number']);
                    $batch = \App\Domains\Inventory\Models\Batch::firstOrCreate(
                        [
                            'tenant_id' => $tenantId,
                            'product_id' => $item['product_id'],
                            'warehouse_id' => $validated['warehouse_id'],
                            'batch_number' => $batchNumber,
                        ],
                        [
                            'quantity' => 0,
                            'available_qty' => 0,
                            'manufacturing_date' => null,
                            'expiry_date' => ($product?->track_expiry && !empty($item['expiry_date'])) ? \Carbon\Carbon::parse($item['expiry_date']) : null,
                        ]
                    );
                    $batchId = $batch->id;
                }

                // Handle serial numbers parsing
                $serialNumbers = null;
                if (!empty($item['serial_numbers'])) {
                    if (is_array($item['serial_numbers'])) {
                        $serialNumbers = array_values(array_filter(array_map('trim', $item['serial_numbers'])));
                    } else {
                        $serialNumbers = array_values(array_filter(array_map('trim', preg_split('/[\r\n,;]+/', (string)$item['serial_numbers']))));
                    }
                }

                StockAdjustmentItem::create([
                    'stock_adjustment_id' => $adjustment->id,
                    'product_id' => $item['product_id'],
                    'type' => $item['type'],
                    'quantity' => $item['quantity'],
                    'unit_cost' => $unitCost,
                    'total_amount' => $total,
                    'batch_id' => $batchId,
                    'serial_numbers' => $serialNumbers,
                ]);
            }

            return $adjustment;
        });

        \App\Domains\Inventory\Services\InventoryNotificationService::notifyAdjustmentPending($adjustment);

        return redirect()->route('inventory.adjustments.index')->with('success', 'Stock Adjustment Created successfully.');
    }

    public function show(StockAdjustment $adjustment)
    {
        $this->authorize('view', $adjustment);

        $adjustment->load(['warehouse', 'creator', 'approver', 'items.product', 'items.batch']);
        return view('modules.inventory.adjustments.show', compact('adjustment'));
    }

    public function approve(StockAdjustment $adjustment)
    {
        $this->authorize('approve', $adjustment);

        $tenantId = current_tenant_id() ?? tenant_id() ?? 1;

        return DB::transaction(function () use ($adjustment, $tenantId) {
            $lockedAdj = StockAdjustment::where('id', $adjustment->id)->lockForUpdate()->firstOrFail();

            if ($lockedAdj->status !== 'Draft') {
                return back()->with('error', 'Only Draft adjustments can be approved.');
            }

            foreach ($lockedAdj->items as $item) {
                if ($item->type === 'Addition') {
                    $batchNumber = $item->batch?->batch_number;
                    $mfgDate = $item->batch?->manufacturing_date ? $item->batch->manufacturing_date->format('Y-m-d') : null;
                    $expiryDate = $item->batch?->expiry_date ? $item->batch->expiry_date->format('Y-m-d') : null;

                    StockService::recordInflow(
                        tenantId: $tenantId,
                        productId: $item->product_id,
                        warehouseId: $lockedAdj->warehouse_id,
                        quantity: (float)$item->quantity,
                        unitCost: (float)$item->unit_cost,
                        referenceType: 'StockAdjustment',
                        referenceId: $lockedAdj->id,
                        batchNumber: $batchNumber,
                        serialNumbers: $item->serial_numbers ?? [],
                        mfgDate: $mfgDate,
                        expiryDate: $expiryDate
                    );
                } else {
                    StockService::recordOutflow(
                        tenantId: $tenantId,
                        productId: $item->product_id,
                        warehouseId: $lockedAdj->warehouse_id,
                        quantity: (float)$item->quantity,
                        referenceType: 'StockAdjustment',
                        referenceId: $lockedAdj->id,
                        serialNumbers: $item->serial_numbers ?? [],
                        batchId: $item->batch_id
                    );

                    // Route Damaged / Expired / Scrap deductions into the dedicated Scrap Inventory pool
                    if (in_array((string) $lockedAdj->reason, ['Damaged', 'Expired', 'Scrap'], true)) {
                        app(\App\Domains\Inventory\Services\ScrapStockService::class)->register((int) $tenantId, [
                            'company_id' => $lockedAdj->company_id ?? company_id(),
                            'branch_id' => $lockedAdj->branch_id ?? branch_id(),
                            'product_id' => $item->product_id,
                            'origin_type' => \App\Domains\Inventory\Models\ScrapStock::ORIGIN_STOCK_ADJUSTMENT,
                            'origin_id' => $lockedAdj->id,
                            'origin_reference' => $lockedAdj->adjustment_number . ' (' . $lockedAdj->reason . ')',
                            'source_warehouse_id' => $lockedAdj->warehouse_id,
                            'quantity' => (float) $item->quantity,
                            'unit_cost' => (float) $item->unit_cost,
                            'reason' => $lockedAdj->reason . ($lockedAdj->notes ? ': ' . $lockedAdj->notes : ''),
                            'recorded_by' => Auth::id(),
                            'recorded_at' => now(),
                        ]);
                    }
                }
            }

            $lockedAdj->update([
                'status' => 'Approved',
                'approved_by' => Auth::id(),
            ]);

            $journalPosted = $this->postAdjustmentAccountingJournal($lockedAdj, $tenantId);

            \App\Domains\Inventory\Services\InventoryNotificationService::notifyAdjustmentApproved($lockedAdj);

            if (!$journalPosted) {
                return back()->with('warning', 'Stock Adjustment Approved and inventory updated, but accounting journal could not be posted (check Posting Failures).');
            }

            return back()->with('success', 'Stock Adjustment Approved and inventory updated.');
        }, 3);
    }

    protected function postAdjustmentAccountingJournal(StockAdjustment $adjustment, int $tenantId): bool
    {
        try {
            if (!class_exists(\App\Domains\Accounting\Services\JournalService::class) || !class_exists(\App\Domains\Accounting\Services\AccountResolverService::class)) {
                return true;
            }

            $journalService = app(\App\Domains\Accounting\Services\JournalService::class);
            $accountResolver = app(\App\Domains\Accounting\Services\AccountResolverService::class);
            $systemAccounts = app(\App\Domains\Accounting\Services\SystemAccountService::class);
            $failures = app(\App\Domains\Accounting\Services\PostingFailureRecorder::class);

            $reason = (string) ($adjustment->reason ?? 'Other');
            $clearingAcc = $systemAccounts->get(\App\Domains\Accounting\Support\SystemAccount::STOCK_RECONCILIATION_CLEARING, $tenantId)
                ?? $systemAccounts->get(\App\Domains\Accounting\Support\SystemAccount::SUSPENSE, $tenantId);
            $fallbackExpense = $systemAccounts->get(\App\Domains\Accounting\Support\SystemAccount::OTHER_EXPENSE, $tenantId);

            $deductionCounterKey = match ($reason) {
                'Scrap', 'Damaged', 'Expired' => \App\Domains\Accounting\Support\SystemAccount::SCRAP_INVENTORY,
                'Theft/Loss' => \App\Domains\Accounting\Support\SystemAccount::ABNORMAL_INVENTORY_LOSS,
                'Stock Count Variance' => \App\Domains\Accounting\Support\SystemAccount::STOCK_RECONCILIATION_CLEARING,
                'Sample' => \App\Domains\Accounting\Support\SystemAccount::ADVERTISING_MARKETING,
                default => \App\Domains\Accounting\Support\SystemAccount::OTHER_EXPENSE,
            };
            $deductionCounterAcc = $systemAccounts->get($deductionCounterKey, $tenantId) ?? $fallbackExpense;

            $lines = [];
            $totalAmount = 0.0;

            foreach ($adjustment->items as $item) {
                $product = $item->product ?? Product::find($item->product_id);
                $itemAmount = (float)($item->total_amount > 0 ? $item->total_amount : ((float)$item->quantity * (float)$item->unit_cost));
                if ($itemAmount <= 0) continue;

                // Inventory side honors the product's own inventory_account (or parent variant's), falling back to 1200.
                $inventoryAcc = $accountResolver->resolveInventoryAccount($product, $tenantId);

                if ($item->type === 'Addition') {
                    if (!$inventoryAcc || !$clearingAcc) {
                        $failures->record($tenantId, 'StockAdjustment', $adjustment, 'Missing Inventory or Stock Reconciliation Clearing account.');
                        return false;
                    }
                    $lines[] = [
                        'chart_of_account_id' => $inventoryAcc->id,
                        'debit' => $itemAmount,
                        'credit' => 0,
                        'description' => "Stock Adjustment Addition ({$reason}) - {$adjustment->adjustment_number} (" . ($product?->name ?? 'Item') . ")",
                    ];
                    $lines[] = [
                        'chart_of_account_id' => $clearingAcc->id,
                        'debit' => 0,
                        'credit' => $itemAmount,
                        'description' => "Stock Reconciliation Clearing ({$reason}) - {$adjustment->adjustment_number} (" . ($product?->name ?? 'Item') . ")",
                    ];
                } else {
                    if (!$inventoryAcc || !$deductionCounterAcc) {
                        $failures->record($tenantId, 'StockAdjustment', $adjustment, "Missing Inventory or deduction account ({$deductionCounterKey}) for reason '{$reason}'.");
                        return false;
                    }
                    $lines[] = [
                        'chart_of_account_id' => $deductionCounterAcc->id,
                        'debit' => $itemAmount,
                        'credit' => 0,
                        'description' => "Stock Adjustment ({$reason}) - {$adjustment->adjustment_number} (" . ($product?->name ?? 'Item') . ")",
                    ];
                    $lines[] = [
                        'chart_of_account_id' => $inventoryAcc->id,
                        'debit' => 0,
                        'credit' => $itemAmount,
                        'description' => "Inventory Deduction ({$reason}) - {$adjustment->adjustment_number} (" . ($product?->name ?? 'Item') . ")",
                    ];
                }
                $totalAmount += $itemAmount;
            }

            if (!empty($lines) && $totalAmount > 0) {
                $companyId = $adjustment->company_id ?? company_id() ?? auth()->user()?->company_id;
                $branchId = $adjustment->branch_id ?? branch_id() ?? auth()->user()?->branch_id;

                $journalService->postOnce($lines, [
                    'tenant_id' => $tenantId,
                    'company_id' => $companyId,
                    'branch_id' => $branchId,
                    'journal_date' => $adjustment->adjustment_date ?? now(),
                    'source' => defined('\App\Domains\Accounting\Models\Journal::SOURCE_INVENTORY') ? \App\Domains\Accounting\Models\Journal::SOURCE_INVENTORY : 'inventory',
                    'reference_type' => 'StockAdjustment',
                    'reference_id' => $adjustment->id,
                    'memo' => 'Stock adjustment ' . $adjustment->adjustment_number . ' - ' . $reason,
                ]);
            }

            return true;
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("StockAdjustmentController: Accounting journal posting skipped: " . $e->getMessage());
            app(\App\Domains\Accounting\Services\PostingFailureRecorder::class)
                ->record($tenantId, 'StockAdjustment', $adjustment, $e->getMessage());
            return false;
        }
    }

    public function cancel(StockAdjustment $adjustment)
    {
        $this->authorize('delete', $adjustment);

        if ($adjustment->status === 'Approved') {
            return back()->with('error', 'Cannot cancel an approved adjustment.');
        }

        $adjustment->update(['status' => 'Cancelled']);

        \App\Domains\Inventory\Services\InventoryNotificationService::notifyAdjustmentCancelled($adjustment);

        return back()->with('success', 'Stock Adjustment cancelled.');
    }
}
