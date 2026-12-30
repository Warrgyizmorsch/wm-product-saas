<?php

namespace App\Domains\Sales\Controllers;

use App\Domains\Sales\Repositories\MaterialRequestRepository;
use App\Domains\Sales\Services\MaterialRequestService;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Inventory\Services\StockService;
use App\Domains\Production\Models\ProductionRequisitionSlip;
use App\Domains\Production\Models\ProductionRequisitionSlipItem;
use App\Domains\Purchase\Models\PurchaseRequisitionItem;
use App\Exports\MaterialRequestExport;
use Maatwebsite\Excel\Facades\Excel;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use InvalidArgumentException;

class MaterialRequestController extends Controller
{
    public function __construct(
        private readonly MaterialRequestRepository $requestRepo,
        private readonly MaterialRequestService $requestService,
    ) {}

    private function authorizeMaterialRequest(array $permissions, int $tenantId): void
    {
        $user = auth()->user();
        if (!$user) {
            abort(403, 'Unauthorized action.');
        }

        $access = app(\App\Services\Access\AccessService::class);
        $context = [
            'tenant_id'     => $tenantId,
            'owner_id'      => $user->id,
            'branch_id'     => $user->branch_id,
            'department_id' => $user->department_id,
            'company_id'    => $user->company_id,
        ];

        foreach ($permissions as $perm) {
            if ($access->allows($user, $perm, $context)) {
                return;
            }
        }

        abort(403, 'Unauthorized action.');
    }

    public function index(Request $request)
    {
        $tenantId = require_tenant_id();
        $this->authorizeMaterialRequest([
            'sales.material_requirements.view',
            'inventory.material_requirements.view',
            'inventory.warehouses.manage',
            'inventory.products.view',
        ], $tenantId);
        $slips = $this->requestRepo->getPaginatedSlips($tenantId, $request->all(), 15);

        return view('modules.sales.material-requests.index', compact('slips'));
    }

    /**
     * Export Material Requisition Slips to Excel with custom columns and active query filters
     */
    public function export(Request $request)
    {
        $tenantId = require_tenant_id();
        $this->authorizeMaterialRequest([
            'sales.material_requirements.view',
            'inventory.material_requirements.view',
            'inventory.warehouses.manage',
            'inventory.products.view',
        ], $tenantId);

        return Excel::download(
            new MaterialRequestExport($tenantId, $request->all()),
            'material_requests_export_' . date('Y-m-d_His') . '.xlsx'
        );
    }

    public function show(int $id)
    {
        $tenantId = require_tenant_id();
        $this->authorizeMaterialRequest([
            'sales.material_requirements.view',
            'inventory.material_requirements.view',
            'inventory.warehouses.manage',
            'inventory.products.view',
        ], $tenantId);
        $slip = ProductionRequisitionSlip::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->with(['order.product', 'maintenanceWorkOrder.machine.workCenter', 'items.product', 'items.uom', 'items.warehouse'])
            ->findOrFail($id);

        // Group items by product_id so duplicate items in the same slip merge into a single row
        $items = $slip->items->groupBy('product_id')->map(function ($itemsForProduct) use ($tenantId) {
            $first = $itemsForProduct->first();
            
            $totalPlanned  = (float) $itemsForProduct->sum('quantity_planned');
            $totalReserved = (float) $itemsForProduct->sum('quantity_reserved');
            $totalIssued   = (float) $itemsForProduct->sum('quantity_issued');
            
            $warehouseId = $first->warehouse_id ?? Warehouse::where('tenant_id', $tenantId)->orderByDesc('is_default')->first()?->id;
            $availableStock = $warehouseId ? StockService::getAvailableStock($first->product_id, $warehouseId) : 0.0;

            $item = clone $first;
            $item->id = $first->id;
            $item->all_item_ids = $itemsForProduct->pluck('id')->toArray();
            $item->quantity_planned = $totalPlanned;
            $item->quantity_reserved = $totalReserved;
            $item->quantity_issued = $totalIssued;
            $item->available_stock = $availableStock;

            return $item;
        })->values();

        $warehouses = Warehouse::where('tenant_id', $tenantId)->get();
        $existingPrItems = PurchaseRequisitionItem::where('tenant_id', $tenantId)
            ->whereHas('requisition', function ($q) use ($slip) {
                $q->where('source_type', 'material_request')
                  ->where('source_id', $slip->id)
                  ->where('status', '!=', 'Cancelled');
            })->get();

        $productIds = $items->pluck('product_id')->unique()->values()->all();
        $availableRemnantsByProduct = empty($productIds) ? collect() : \App\Domains\Inventory\Models\InventoryRemnant::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('product_id', $productIds)
            ->whereIn('status', [
                \App\Domains\Inventory\Models\InventoryRemnant::STATUS_AVAILABLE,
                \App\Domains\Inventory\Models\InventoryRemnant::STATUS_PARTIALLY_RESERVED,
            ])
            ->where('current_quantity', '>', 0)
            ->orderBy('id')
            ->get()
            ->groupBy('product_id');

        $batchProductIds = $items->filter(fn ($i) => (bool) ($i->product?->track_batch))->pluck('product_id')->unique()->values()->all();
        $availableBatchesByProduct = empty($batchProductIds) ? collect() : \App\Domains\Inventory\Models\Batch::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereIn('product_id', $batchProductIds)
            ->where('available_qty', '>', 0)
            ->orderByRaw('expiry_date IS NULL, expiry_date ASC')
            ->orderByRaw('manufacturing_date IS NULL, manufacturing_date ASC')
            ->orderBy('id')
            ->get(['id', 'product_id', 'warehouse_id', 'batch_number', 'available_qty', 'expiry_date'])
            ->groupBy('product_id');

        $serialProductIds = $items->filter(fn ($i) => (bool) ($i->product?->track_serial_number))->pluck('product_id')->unique()->values()->all();
        $availableSerialsByProduct = empty($serialProductIds) ? collect() : \App\Domains\Inventory\Models\SerialNumber::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereIn('product_id', $serialProductIds)
            ->whereRaw('LOWER(status) = ?', ['available'])
            ->orderByRaw('expiry_date IS NULL, expiry_date ASC')
            ->orderByRaw('manufacturing_date IS NULL, manufacturing_date ASC')
            ->orderBy('id')
            ->get(['id', 'product_id', 'warehouse_id', 'batch_id', 'serial_number', 'current_quantity', 'expiry_date'])
            ->groupBy('product_id');

        return view('modules.sales.material-requests.show', compact(
            'slip',
            'items',
            'warehouses',
            'existingPrItems',
            'availableRemnantsByProduct',
            'availableBatchesByProduct',
            'availableSerialsByProduct'
        ));
    }

    public function reserve(Request $request, int $itemId)
    {
        $tenantId = require_tenant_id();
        $this->authorizeMaterialRequest([
            'sales.material_requirements.ship',
            'inventory.material_requirements.ship',
            'inventory.warehouses.manage',
            'inventory.products.update',
        ], $tenantId);

        $sourceMode = (string) $request->input('source_mode', 'full');
        $remnantRows = is_array($request->input('remnant_rows')) ? $request->input('remnant_rows') : [];

        if ($sourceMode !== 'remnants') {
            $request->validate([
                'quantity'       => 'required|numeric|min:0.0001',
                'warehouse_id'   => ['nullable', 'integer', \Illuminate\Validation\Rule::exists('warehouses', 'id')->where('tenant_id', $tenantId)],
                'batch_id'       => 'nullable|integer',
                'serial_numbers' => 'nullable',
            ]);
        }

        try {
            $totalReserved = 0.0;
            if (in_array($sourceMode, ['remnants', 'both'], true) && !empty($remnantRows)) {
                $item = ProductionRequisitionSlipItem::where('tenant_id', $tenantId)->findOrFail($itemId);
                $remSvc = app(\App\Domains\Inventory\Services\RemnantInventoryService::class);
                $remTotal = \Illuminate\Support\Facades\DB::transaction(function () use ($remSvc, $tenantId, $item, $remnantRows) {
                    $normalized = $remSvc->validateRemnantSelectionRows($tenantId, (int) $item->product_id, $remnantRows, true);
                    $sum = 0.0;
                    foreach ($normalized as $row) {
                        $remSvc->reserveRemnant($row['remnant']->id, $row['quantity'], $row['length']);
                        $sum = round($sum + $row['quantity'], 4);
                    }
                    if ($sum > 0) {
                        $item->increment('quantity_reserved', $sum);
                    }
                    return $sum;
                });
                $totalReserved = round($totalReserved + $remTotal, 4);
            }

            $fullQty = $sourceMode === 'both'
                ? max(0.0, round((float) $request->input('quantity') - $totalReserved, 4))
                : ($sourceMode === 'full' ? (float) $request->input('quantity') : 0.0);

            if ($fullQty > 0) {
                $batchId = $request->filled('batch_id') ? (int) $request->input('batch_id') : null;
                $rawSerials = $request->input('serial_numbers', []);
                if (is_string($rawSerials)) {
                    $serialNumbers = preg_split('/[\r\n,]+/', $rawSerials) ?: [];
                } elseif (is_array($rawSerials)) {
                    $serialNumbers = $rawSerials;
                } else {
                    $serialNumbers = [];
                }
                $serialNumbers = array_values(array_filter(array_map(fn ($v) => trim((string) $v), $serialNumbers), fn ($v) => $v !== ''));

                $reserved = $this->requestService->reserve(
                    $tenantId,
                    $itemId,
                    $fullQty,
                    $request->input('warehouse_id'),
                    $batchId,
                    $serialNumbers
                );
                $totalReserved = round($totalReserved + $reserved, 4);
            }

            return redirect()->back()->with('success', "Reserved {$totalReserved} units successfully.");
        } catch (InvalidArgumentException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function issue(Request $request, int $itemId)
    {
        $tenantId = require_tenant_id();
        $this->authorizeMaterialRequest([
            'sales.material_requirements.ship',
            'inventory.material_requirements.ship',
            'inventory.warehouses.manage',
            'inventory.products.update',
        ], $tenantId);

        $sourceMode = (string) $request->input('source_mode', 'full');
        $remnantRows = is_array($request->input('remnant_rows')) ? $request->input('remnant_rows') : [];

        if ($sourceMode !== 'remnants') {
            $request->validate([
                'quantity'       => 'required|numeric|min:0.0001',
                'warehouse_id'   => 'nullable|integer',
                'remarks'        => 'nullable|string',
                'batch_id'       => 'nullable|integer',
                'serial_numbers' => 'nullable',
            ]);
        }

        try {
            $totalIssued = 0.0;
            if (in_array($sourceMode, ['remnants', 'both'], true) && !empty($remnantRows)) {
                $item = ProductionRequisitionSlipItem::with('slip')->where('tenant_id', $tenantId)->findOrFail($itemId);
                $remSvc = app(\App\Domains\Inventory\Services\RemnantInventoryService::class);
                $orderId = $item->slip?->production_order_id ? (int) $item->slip->production_order_id : null;
                $remarks = $request->input('remarks');

                $remTotal = \Illuminate\Support\Facades\DB::transaction(function () use ($remSvc, $tenantId, $item, $remnantRows, $orderId, $remarks) {
                    $normalized = $remSvc->validateRemnantSelectionRows($tenantId, (int) $item->product_id, $remnantRows, false);
                    $res = $orderId
                        ? \App\Domains\Production\Models\ProductionOrderReservation::where('tenant_id', $tenantId)
                            ->where('production_order_id', $orderId)
                            ->where('product_id', (int) $item->product_id)
                            ->lockForUpdate()
                            ->first()
                        : null;
                    $order = $orderId
                        ? \App\Domains\Production\Models\ProductionOrder::withoutGlobalScopes()->find($orderId)
                        : null;
                    $sum = 0.0;
                    $sumVal = 0.0;
                    foreach ($normalized as $row) {
                        $consumption = $remSvc->consumeRemnant(
                            $row['remnant']->id,
                            $row['quantity'],
                            $row['length'],
                            $orderId,
                            null,
                            (int) auth()->id(),
                            $remarks
                        );
                        // Bonus Bug #3 fix: log remnant issue on production_order_issues so Issued Materials tab, pool balances, and unit costs stay accurate (zero duplicate GL)
                        if ($orderId) {
                            \App\Domains\Production\Models\ProductionOrderIssue::create([
                                'tenant_id'                => $tenantId,
                                'company_id'               => $order?->company_id ?? company_id(),
                                'branch_id'                => $order?->branch_id ?? branch_id(),
                                'production_order_id'      => $orderId,
                                'reservation_id'           => $res?->id,
                                'requisition_slip_item_id' => $item->id,
                                'product_id'               => (int) $item->product_id,
                                'warehouse_id'             => $row['remnant']->warehouse_id ?? $item->warehouse_id,
                                'inventory_batch_id'       => $row['remnant']->parent_batch_id,
                                'remnant_id'               => $row['remnant']->id,
                                'quantity_issued'          => $row['quantity'],
                                'issue_type'               => in_array($item->line_type ?? $item->slip?->slip_type ?? 'planned', ['ad_hoc', 'scrap_replacement', 'replenishment'], true) ? 'additional' : 'standard',
                                'issued_by'                => (int) auth()->id(),
                                'issued_at'                => now(),
                                'remarks'                  => trim(($remarks ? $remarks . ' · ' : '') . "Remnant {$row['remnant']->remnant_code}"),
                            ]);
                        }
                        $sum = round($sum + $row['quantity'], 4);
                        $sumVal = round($sumVal + (float) ($consumption->total_cost ?? 0.0), 4);
                    }
                    if ($sum > 0) {
                        $item->increment('quantity_issued', $sum);
                        if ((float) $item->quantity_reserved > 0) {
                            $item->quantity_reserved = max(0.0, round((float) $item->quantity_reserved - $sum, 4));
                            $item->save();
                        }
                        if ($res) {
                            $res->quantity_issued = round((float) $res->quantity_issued + $sum, 4);
                            $res->quantity_reserved = max(0.0, round((float) $res->quantity_reserved - $sum, 4));
                            $res->save();
                        }
                        if ($orderId && $sumVal > 0) {
                            app(\App\Domains\Production\Services\ProductionWipService::class)->addMaterialCost($orderId, $sumVal);
                        }
                        if ($orderId) {
                            app(\App\Domains\Production\Services\ProductionReadinessRefresher::class)->forOrder($orderId);
                        }
                    }
                    return $sum;
                });
                $totalIssued = round($totalIssued + $remTotal, 4);
            }

            $fullQty = $sourceMode === 'both'
                ? max(0.0, round((float) $request->input('quantity') - $totalIssued, 4))
                : ($sourceMode === 'full' ? (float) $request->input('quantity') : 0.0);

            if ($fullQty > 0) {
                $batchId = $request->filled('batch_id') ? (int) $request->input('batch_id') : null;
                $rawSerials = $request->input('serial_numbers', []);
                if (is_string($rawSerials)) {
                    $serialNumbers = preg_split('/[\r\n,]+/', $rawSerials) ?: [];
                } elseif (is_array($rawSerials)) {
                    $serialNumbers = $rawSerials;
                } else {
                    $serialNumbers = [];
                }
                $serialNumbers = array_values(array_filter(array_map(fn ($v) => trim((string) $v), $serialNumbers), fn ($v) => $v !== ''));

                $issued = $this->requestService->issue(
                    $tenantId,
                    $itemId,
                    $fullQty,
                    $request->input('warehouse_id'),
                    $request->input('remarks'),
                    $batchId,
                    $serialNumbers
                );
                $totalIssued = round($totalIssued + $issued, 4);
            }

            return redirect()->back()->with('success', "Issued {$totalIssued} units successfully.");
        } catch (InvalidArgumentException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function createPurchaseRequisition(Request $request, int $itemId)
    {
        $tenantId = require_tenant_id();
        $this->authorizeMaterialRequest([
            'sales.material_requirements.ship',
            'inventory.material_requirements.ship',
            'inventory.warehouses.manage',
            'purchase.requisitions.create',
        ], $tenantId);

        try {
            $item = ProductionRequisitionSlipItem::findOrFail($itemId);
            
            // Find all slip items of the same product in this slip to include merged quantities
            $allItemIds = ProductionRequisitionSlipItem::where('production_requisition_slip_id', $item->production_requisition_slip_id)
                ->where('product_id', $item->product_id)
                ->pluck('id')
                ->toArray();

            $pr = $this->requestService->createBulkPurchaseRequisition(
                $tenantId,
                $allItemIds,
                $request->input('warehouse_id'),
                $request->input('notes')
            );
            return redirect()->back()->with('success', "Purchase Requisition {$pr->requisition_number} created successfully.");
        } catch (InvalidArgumentException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function bulkAction(Request $request, int $id)
    {
        $tenantId = require_tenant_id();
        $this->authorizeMaterialRequest([
            'sales.material_requirements.ship',
            'inventory.material_requirements.ship',
            'inventory.warehouses.manage',
            'inventory.products.update',
        ], $tenantId);

        $request->validate([
            'action_type'   => 'required|string|in:reserve,issue,indent',
            'warehouse_id'  => 'nullable|integer',
            'item_ids'      => 'required|array',
            'item_ids.*'    => 'string',
            'action_qtys'   => 'nullable|array',
            'remarks'       => 'nullable|string',
            'notes'         => 'nullable|string',
        ]);
        $actionType  = $request->input('action_type');
        $warehouseId = $request->input('warehouse_id') ? (int) $request->input('warehouse_id') : null;
        $itemIds     = $request->input('item_ids', []);
        $actionQtys  = $request->input('action_qtys', []);
        $remarks     = $request->input('remarks');
        $notes       = $request->input('notes');

        // ── INDENT: Create ONE consolidated PR with all selected items ─────────
        if ($actionType === 'indent') {
            try {
                $expandedItemIds = [];
                foreach ($itemIds as $idStr) {
                    foreach (explode(',', (string) $idStr) as $parsedId) {
                        if (is_numeric($parsedId) && (int)$parsedId > 0) {
                            $expandedItemIds[] = (int)$parsedId;
                        }
                    }
                }
                $expandedItemIds = array_unique($expandedItemIds);

                $pr = $this->requestService->createBulkPurchaseRequisition(
                    $tenantId,
                    $expandedItemIds,
                    $warehouseId,
                    $notes
                );
                $itemCount = count($expandedItemIds);
                return redirect()->back()->with('success', "Purchase Requisition {$pr->requisition_number} created with {$itemCount} item(s) successfully.");
            } catch (InvalidArgumentException $e) {
                return redirect()->back()->with('error', $e->getMessage());
            } catch (\Exception $e) {
                return redirect()->back()->with('error', 'Failed to create Purchase Requisition: ' . $e->getMessage());
            }
        }

        // ── RESERVE / ISSUE: Process each item individually ────────────────────
        $processedCount = 0;
        $errors = [];

        foreach ($itemIds as $idKey) {
            $idStr = (string) $idKey;
            $firstId = (int) explode(',', $idStr)[0];

            if ($firstId <= 0) {
                continue;
            }

            $qty = 0.0;
            if (isset($actionQtys[$idStr])) {
                $qty = (float) $actionQtys[$idStr];
            } elseif (isset($actionQtys[$firstId])) {
                $qty = (float) $actionQtys[$firstId];
            }

            if ($qty <= 0) {
                continue;
            }

            try {
                if ($actionType === 'reserve') {
                    $this->requestService->reserve($tenantId, $firstId, $qty, $warehouseId);
                    $processedCount++;
                } elseif ($actionType === 'issue') {
                    $this->requestService->issue($tenantId, $firstId, $qty, $warehouseId, $remarks);
                    $processedCount++;
                }
            } catch (InvalidArgumentException $e) {
                $errors[] = "Item #{$firstId}: " . $e->getMessage();
            } catch (\Exception $e) {
                $errors[] = "Item #{$firstId}: " . $e->getMessage();
            }
        }

        if ($processedCount > 0) {
            $msg = "Bulk '{$actionType}' processed for {$processedCount} item(s).";
            if (!empty($errors)) {
                $msg .= " Some items failed: " . implode('; ', $errors);
            }
            return redirect()->back()->with('success', $msg);
        }

        return redirect()->back()->with('error', 'No items were processed. ' . implode('; ', $errors));
    }
}
