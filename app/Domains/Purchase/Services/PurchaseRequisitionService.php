<?php

namespace App\Domains\Purchase\Services;

use App\Domains\Purchase\Models\PurchaseRequisition;
use App\Domains\Purchase\Models\PurchaseRequisitionItem;
use App\Domains\Purchase\Models\PurchaseOrder;
use App\Domains\Purchase\Models\PurchaseOrderItem;
use App\Domains\Purchase\Models\PurchaseRfq;
use App\Domains\Purchase\Models\PurchaseRfqItem;
use App\Domains\Purchase\Models\PurchaseRfqVendor;
use App\Domains\Purchase\Repositories\PurchaseRequisitionRepository;
use App\Domains\Inventory\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PurchaseRequisitionService
{
    public function __construct(
        protected PurchaseRequisitionRepository $requisitionRepo
    ) {}

    public function storeRequisition(array $validated, int $tenantId): PurchaseRequisition
    {
        $sourceId = null;
        if ($validated['source_type'] === 'so') {
            $sourceId = $validated['sales_order_id'] ?? null;
        } elseif ($validated['source_type'] === 'mo') {
            $sourceId = $validated['production_order_id'] ?? null;
        } elseif ($validated['source_type'] === 'material_request') {
            $sourceId = $validated['production_requisition_slip_id'] ?? null;
        } elseif ($validated['source_type'] === 'material_requirement') {
            $sourceId = $validated['material_requirement_id'] ?? null;
        } elseif ($validated['source_type'] === 'project') {
            $sourceId = $validated['project_id'] ?? null;
        }

        return DB::transaction(function () use ($validated, $sourceId, $tenantId) {
            $year = now()->format('Y');
            $prefix = "PR-{$year}-";
            $lastPr = PurchaseRequisition::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('requisition_number', 'like', "{$prefix}%")
                ->orderBy('id', 'desc')
                ->first();
            $nextNum = 1;
            if ($lastPr) {
                $lastNumStr = str_replace($prefix, '', $lastPr->requisition_number);
                $nextNum = ((int) $lastNumStr) + 1;
            }
            $requisitionNumber = $prefix . str_pad($nextNum, 6, '0', STR_PAD_LEFT);
            while (PurchaseRequisition::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('requisition_number', $requisitionNumber)->exists()) {
                $nextNum++;
                $requisitionNumber = $prefix . str_pad($nextNum, 6, '0', STR_PAD_LEFT);
            }

            $pr = PurchaseRequisition::create([
                'tenant_id' => $tenantId,
                'company_id' => company_id() ?? auth()->user()?->company_id,
                'branch_id' => branch_id() ?? auth()->user()?->branch_id,
                'requisition_number' => $requisitionNumber,
                'requisition_date' => $validated['requisition_date'],
                'expected_date' => $validated['expected_date'] ?? null,
                'status' => 'Draft',
                'source_type' => $validated['source_type'],
                'source_id' => $sourceId,
                'requisition_slip_number' => $validated['requisition_slip_number'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'requested_by' => auth()->id() ?: 1,
            ]);

            foreach ($validated['items'] as $item) {
                PurchaseRequisitionItem::create([
                    'purchase_requisition_id' => $pr->id,
                    'sales_order_item_id' => $item['sales_order_item_id'] ?? null,
                    'project_task_id' => $item['project_task_id'] ?? null,
                    // Subcontract (Production SF-6): the outsourced operation this job-work line is for (production PRs only)
                    'production_order_operation_id' => $item['production_order_operation_id'] ?? null,
                    'product_id' => $item['product_id'],
                    'warehouse_id' => $item['warehouse_id'] ?? null,
                    'quantity' => $item['quantity'],
                    // amounts already in base (the subcontract button) are not converted twice
                    'estimated_cost' => !empty($item['estimated_cost_is_base'])
                        ? (float) ($item['estimated_cost'] ?? 0)
                        : convert_to_base((float)($item['estimated_cost'] ?? 0)),
                ]);
            }

            return $pr;
        });
    }

    public function updateRequisition(PurchaseRequisition $requisition, array $validated): PurchaseRequisition
    {
        $sourceType = $validated['source_type'] ?? $requisition->source_type;
        $sourceId = $requisition->source_id;

        if (array_key_exists('source_type', $validated)) {
            $sourceId = match ($sourceType) {
                'so' => $validated['sales_order_id'] ?? null,
                'mo' => $validated['production_order_id'] ?? null,
                'material_request' => $validated['production_requisition_slip_id'] ?? null,
                'material_requirement' => $validated['material_requirement_id'] ?? null,
                'project' => $validated['project_id'] ?? null,
                default => null,
            };
        }

        return DB::transaction(function () use ($validated, $sourceType, $sourceId, $requisition) {
            $requisition->update([
                'requisition_date' => $validated['requisition_date'] ?? $requisition->requisition_date,
                'expected_date' => array_key_exists('expected_date', $validated) ? $validated['expected_date'] : $requisition->expected_date,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'requisition_slip_number' => array_key_exists('requisition_slip_number', $validated) ? $validated['requisition_slip_number'] : $requisition->requisition_slip_number,
                'notes' => array_key_exists('notes', $validated) ? $validated['notes'] : $requisition->notes,
            ]);

            if (isset($validated['items'])) {
                $requisition->items()->delete();

                foreach ($validated['items'] as $item) {
                    PurchaseRequisitionItem::create([
                        'purchase_requisition_id' => $requisition->id,
                        'sales_order_item_id' => $item['sales_order_item_id'] ?? null,
                        'project_task_id' => $item['project_task_id'] ?? null,
                        'product_id' => $item['product_id'],
                        'warehouse_id' => $item['warehouse_id'] ?? null,
                        'quantity' => $item['quantity'],
                        'estimated_cost' => convert_to_base((float)($item['estimated_cost'] ?? 0)),
                    ]);
                }
            }

            return $requisition;
        });
    }

    public function createPosFromPendingItems(array $selectedItemIds, string $actionType, int $tenantId): array
    {
        if (empty($selectedItemIds)) {
            throw new \InvalidArgumentException('Please select at least one item.');
        }

        return DB::transaction(function () use ($selectedItemIds, $actionType, $tenantId) {
            $prItems = PurchaseRequisitionItem::whereIn('id', $selectedItemIds)
                ->with(['requisition', 'product'])
                ->get();

            $existingPos = PurchaseOrder::where('tenant_id', $tenantId)
                ->whereNotNull('purchase_requisition_id')
                ->where('status', 'Approved')
                ->with('items')
                ->get();

            $itemsWithQty = [];
            foreach ($prItems as $item) {
                $alreadyOrderedQty = (float) $existingPos
                    ->where('purchase_requisition_id', $item->purchase_requisition_id)
                    ->flatMap(fn($po) => $po->items)
                    ->where('product_id', $item->product_id)
                    ->sum('quantity');

                // Subcontract (Production SF-6): a job-work line counts every PO of its operation that is not cancelled
                // (a Draft PO too), so clicking again cannot create a second PO for the same outsourced operation.
                if ($item->production_order_operation_id) {
                    $alreadyOrderedQty = (float) PurchaseOrderItem::where('production_order_operation_id', $item->production_order_operation_id)
                        ->whereHas('order', fn ($q) => $q->where('tenant_id', $tenantId)->where('status', '!=', 'Cancelled'))
                        ->sum('quantity');
                }

                $pendingQty = max(0.0, (float)$item->quantity - $alreadyOrderedQty);
                if ($pendingQty > 0.0001) {
                    $itemsWithQty[] = [
                        'item' => $item,
                        'qty' => $pendingQty
                    ];
                }
            }

            if (empty($itemsWithQty)) {
                throw new \InvalidArgumentException("The selected items have already been fully ordered.");
            }

            $vendorItems = [];
            foreach ($itemsWithQty as $entry) {
                $item = $entry['item'];
                $qty = $entry['qty'];

                $vendorId = null;
                $subcontractOp = $item->production_order_operation_id
                    ? \App\Domains\Production\Models\ProductionOrderOperation::find($item->production_order_operation_id)
                    : null;
                if ($subcontractOp?->vendor_id) {
                    // Subcontract (Production SF-6): the vendor of the outsourced operation, not the item's preferred vendor
                    $vendorId = $subcontractOp->vendor_id;
                } elseif ($item->product->preferred_vendor_id) {
                    $vendorId = $item->product->preferred_vendor_id;
                } else {
                    $lastPoItem = PurchaseOrderItem::where('tenant_id', $tenantId)
                        ->where('product_id', $item->product_id)
                        ->whereHas('order', function ($q) {
                            $q->where('status', 'Approved');
                        })
                        ->orderBy('id', 'desc')
                        ->first();
                    $vendorId = $lastPoItem?->order?->vendor_id;
                }

                if (!$vendorId) {
                    throw new \InvalidArgumentException("Product '{$item->product->name}' has no supplier assigned. Please assign a supplier for this item in Product Master before creating PO/RFQ.");
                }

                // subcontract job-work lines get a PO of their own (never mixed with stock lines of the same vendor)
                $groupKey = $vendorId . ($item->production_order_operation_id ? '|subcontract' : '');
                $vendorItems[$groupKey][] = [
                    'item' => $item,
                    'qty' => $qty
                ];
            }

            if ($actionType === 'po') {
                $poCount = 0;
                foreach ($vendorItems as $groupKey => $list) {
                    $vendorId = (int) explode('|', (string) $groupKey)[0];
                    $poNumber = app(\App\Domains\Purchase\Repositories\PurchaseOrderRepository::class)->getNextPoNumber($tenantId);

                    $firstPrItem = $list[0]['item'];
                    $defaultWarehouse = Warehouse::find($firstPrItem->warehouse_id);
                    $locationName = $defaultWarehouse?->name ?: '';

                    $isSubcontract = false;
                    $moId = null;
                    $opId = null;
                    if ($firstPrItem->requisition && in_array($firstPrItem->requisition->source_type, ['mo', 'ProductionOrder'])) {
                        $moId = $firstPrItem->requisition->source_id;
                        if ($firstPrItem->production_order_operation_id) {
                            // Subcontract (Production SF-6): the PR line names its outsourced operation
                            $isSubcontract = true;
                            $opId = (int) $firstPrItem->production_order_operation_id;
                        } elseif ($moId && (str_contains((string)$firstPrItem->requisition->notes, 'Subcontract Service') || str_contains((string)$firstPrItem->requisition->notes, 'Subcontract PR'))) {
                            // older subcontract PR without the operation link: only then fall back to the first outsourced op
                            $isSubcontract = true;
                            $opId = \App\Domains\Production\Models\ProductionOrderOperation::where('production_order_id', $moId)
                                ->where('is_external', true)
                                ->value('id');
                        }
                    }

                    $po = PurchaseOrder::create([
                        'tenant_id' => $tenantId,
                        'purchase_order_number' => $poNumber,
                        'purchase_requisition_id' => $firstPrItem->purchase_requisition_id,
                        'source_type' => 'requisition',
                        'is_subcontract' => $isSubcontract,
                        'production_order_id' => $moId,
                        'vendor_id' => $vendorId,
                        'location' => $locationName,
                        'date' => now()->toDateString(),
                        'delivery_date' => $firstPrItem->requisition?->expected_date?->format('Y-m-d'),
                        'discount_type' => 'without_discount',
                        'tax_type' => 'order_wise_tax',
                        'gst_type' => 'cgst_sgst',
                        'status' => 'Draft',
                        'created_by' => auth()->id() ?: 1,
                        'subtotal' => 0,
                        'discount_amount' => 0,
                        'cgst_amount' => 0,
                        'sgst_amount' => 0,
                        'igst_amount' => 0,
                        'tax_amount' => 0,
                        'grand_total' => 0,
                        'notes' => $isSubcontract ? 'Subcontract Service PO generated from Pending Requisitions.' : 'Bulk generated from Pending Requisitions.',
                    ]);

                    $subtotal = 0.0;
                    foreach ($list as $entry) {
                        $item = $entry['item'];
                        $qty = $entry['qty'];
                        $itemOpId = $item->production_order_operation_id ?: $opId;
                        // Subcontract (Production SF-6): a price on the PR wins; a ₹0 item cost must not replace it
                        // A stock-valued unit cost of 0 (item never received yet) must not become a ₹0 PO rate: fall back to the
                        // price on the requisition line, then to the cost price set on the item.
                        $rate = ($isSubcontract && (float) $item->estimated_cost > 0)
                            ? (float) $item->estimated_cost
                            : (float) (
                                (float) ($item->product->unit_cost ?? 0) > 0 ? $item->product->unit_cost
                                : ((float) ($item->estimated_cost ?? 0) > 0 ? $item->estimated_cost : ($item->product->cost_price ?? 0))
                            );
                        $amount = $qty * $rate;
                        $subtotal += $amount;

                        $poItem = PurchaseOrderItem::create([
                            'purchase_order_id' => $po->id,
                            'product_id' => $item->product_id,
                            // Subcontract (Production SF-6): job work is not stock — the bill posts it to 5034 Job Work Charges
                            'line_type' => $isSubcontract ? PurchaseOrderItem::LINE_TYPE_EXPENSE : PurchaseOrderItem::LINE_TYPE_STOCK,
                            'chart_of_account_id' => $isSubcontract ? \App\Domains\Accounting\Models\ChartOfAccount::where('tenant_id', $tenantId)->where('code', '5034')->value('id') : null,
                            'production_order_id' => $moId,
                            'production_order_operation_id' => $isSubcontract ? $itemOpId : null,
                            'requisition_item_allocations' => [
                                [
                                    'pr_item_id' => $item->id,
                                    'quantity' => $qty,
                                ]
                            ],
                            'quantity' => $qty,
                            'rate' => $rate,
                            'amount' => $amount,
                            'total_amount' => $amount,
                        ]);

                        if ($isSubcontract && $itemOpId) {
                            \App\Domains\Production\Models\ProductionOrderOperation::where('id', $itemOpId)
                                ->update(['purchase_order_id' => $po->id, 'purchase_order_item_id' => $poItem->id]);
                        }
                    }

                    $po->update([
                        'subtotal' => $subtotal,
                        'grand_total' => $subtotal,
                    ]);

                    $poCount++;
                }

                return [
                    'type' => 'po',
                    'count' => $poCount,
                    'message' => "Successfully created {$poCount} Draft Purchase Orders for the selected pending requisition items."
                ];

            } elseif ($actionType === 'rfq') {
                $rfqCount = 0;
                foreach ($vendorItems as $groupKey => $list) {
                    $vendorId = (int) explode('|', (string) $groupKey)[0];
                    $year = now()->format('Y');
                    $prefix = "RFQ-{$year}-";
                    $latest = PurchaseRfq::withoutGlobalScopes()
                        ->withTrashed()
                        ->where('tenant_id', $tenantId)
                        ->where('rfq_number', 'like', "{$prefix}%")
                        ->orderBy('id', 'desc')
                        ->first();
                    $nextNum = 1;
                    if ($latest) {
                        $lastNumStr = str_replace($prefix, '', $latest->rfq_number);
                        $nextNum = intval($lastNumStr) + 1;
                    }
                    $rfqNumber = $prefix . str_pad($nextNum, 4, '0', STR_PAD_LEFT);
                    while (PurchaseRfq::withoutGlobalScopes()->withTrashed()->where('tenant_id', $tenantId)->where('rfq_number', $rfqNumber)->exists()) {
                        $nextNum++;
                        $rfqNumber = $prefix . str_pad($nextNum, 4, '0', STR_PAD_LEFT);
                    }

                    $firstPrItem = $list[0]['item'];

                    $rfq = PurchaseRfq::create([
                        'tenant_id' => $tenantId,
                        'rfq_number' => $rfqNumber,
                        'purchase_requisition_id' => $firstPrItem->purchase_requisition_id,
                        'rfq_date' => now()->toDateString(),
                        'status' => 'Draft',
                        'notes' => 'Bulk generated from Pending Requisitions.',
                        'created_by' => auth()->id() ?: 1,
                    ]);

                    foreach ($list as $entry) {
                        $item = $entry['item'];
                        $qty = $entry['qty'];
                        PurchaseRfqItem::create([
                            'purchase_rfq_id' => $rfq->id,
                            'product_id' => $item->product_id,
                            'quantity' => $qty,
                            'estimated_cost' => $item->estimated_cost ?? $item->product->unit_cost ?? 0.00,
                        ]);
                    }

                    PurchaseRfqVendor::create([
                        'tenant_id' => $tenantId,
                        'purchase_rfq_id' => $rfq->id,
                        'vendor_id' => $vendorId,
                        'token' => Str::random(40),
                        'status' => 'Sent',
                    ]);

                    $rfqCount++;
                }

                return [
                    'type' => 'rfq',
                    'count' => $rfqCount,
                    'message' => "Successfully created {$rfqCount} Draft RFQs for the selected pending requisition items."
                ];
            }

            throw new \InvalidArgumentException("Invalid action type.");
        });
    }
}
