<?php

namespace App\Domains\Purchase\Services;

use App\Domains\Purchase\Models\PurchaseRfq;
use App\Domains\Purchase\Models\PurchaseRfqItem;
use App\Domains\Purchase\Models\PurchaseRfqVendor;
use App\Domains\Purchase\Models\PurchaseRfqVendorRate;
use App\Domains\Purchase\Models\PurchaseOrder;
use App\Domains\Purchase\Models\PurchaseOrderItem;
use App\Domains\Purchase\Repositories\PurchaseRfqRepository;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Inventory\Models\Vendor;
use App\Domains\Inventory\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PurchaseRfqService
{
    public function __construct(
        protected PurchaseRfqRepository $rfqRepo
    ) {}

    public function storeRfq(array $validated, int $tenantId): PurchaseRfq
    {
        return DB::transaction(function () use ($validated, $tenantId) {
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

            $rfq = PurchaseRfq::create([
                'tenant_id' => $tenantId,
                'rfq_number' => $rfqNumber,
                'purchase_requisition_id' => $validated['purchase_requisition_id'] ?? null,
                'rfq_date' => $validated['rfq_date'],
                'status' => 'Draft',
                'notes' => $validated['notes'] ?? null,
                'created_by' => auth()->id() ?: 1,
            ]);

            $uniqueVendorIds = [];
            foreach ($validated['items'] as $itemData) {
                $rfqItem = PurchaseRfqItem::create([
                    'purchase_rfq_id' => $rfq->id,
                    'product_id' => $itemData['product_id'],
                    'quantity' => $itemData['quantity'],
                    'estimated_cost' => !empty($itemData['estimated_cost']) ? convert_to_base((float)$itemData['estimated_cost']) : 0.00,
                ]);

                if (isset($itemData['vendor_ids']) && is_array($itemData['vendor_ids'])) {
                    foreach ($itemData['vendor_ids'] as $vendorId) {
                        $uniqueVendorIds[$vendorId] = $vendorId;
                        DB::table('purchase_rfq_item_vendors')->insert([
                            'tenant_id' => $tenantId,
                            'purchase_rfq_item_id' => $rfqItem->id,
                            'vendor_id' => $vendorId,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }
                }
            }

            foreach (array_values($uniqueVendorIds) as $vendorId) {
                PurchaseRfqVendor::create([
                    'tenant_id' => $tenantId,
                    'purchase_rfq_id' => $rfq->id,
                    'vendor_id' => $vendorId,
                    'token' => Str::random(40),
                    'status' => 'Sent',
                ]);
            }

            return $rfq;
        });
    }

    public function updateRfq(PurchaseRfq $rfq, array $validated, int $tenantId): PurchaseRfq
    {
        return DB::transaction(function () use ($validated, $rfq, $tenantId) {
            $rfq->update([
                'purchase_requisition_id' => array_key_exists('purchase_requisition_id', $validated)
                    ? $validated['purchase_requisition_id']
                    : $rfq->purchase_requisition_id,
                'rfq_date' => $validated['rfq_date'] ?? $rfq->rfq_date,
                'notes' => array_key_exists('notes', $validated) ? $validated['notes'] : $rfq->notes,
            ]);

            if (isset($validated['items'])) {
                $rfq->items()->delete();

                $uniqueVendorIds = [];
                foreach ($validated['items'] as $itemData) {
                    $rfqItem = PurchaseRfqItem::create([
                        'purchase_rfq_id' => $rfq->id,
                        'product_id' => $itemData['product_id'],
                        'quantity' => $itemData['quantity'],
                        'estimated_cost' => !empty($itemData['estimated_cost']) ? convert_to_base((float)$itemData['estimated_cost']) : 0.00,
                    ]);

                    if (isset($itemData['vendor_ids']) && is_array($itemData['vendor_ids'])) {
                        foreach ($itemData['vendor_ids'] as $vendorId) {
                            $uniqueVendorIds[$vendorId] = $vendorId;
                            DB::table('purchase_rfq_item_vendors')->insert([
                                'tenant_id' => $tenantId,
                                'purchase_rfq_item_id' => $rfqItem->id,
                                'vendor_id' => $vendorId,
                                'created_at' => now(),
                                'updated_at' => now(),
                            ]);
                        }
                    }
                }

                $existingVendors = $rfq->rfqVendors;
                $newVendorIds = array_values($uniqueVendorIds);

                foreach ($existingVendors as $ev) {
                    if (!in_array($ev->vendor_id, $newVendorIds)) {
                        $ev->delete();
                    }
                }

                $existingVendorIds = $existingVendors->pluck('vendor_id')->toArray();
                foreach ($newVendorIds as $vendorId) {
                    if (!in_array($vendorId, $existingVendorIds)) {
                        PurchaseRfqVendor::create([
                            'tenant_id' => $tenantId,
                            'purchase_rfq_id' => $rfq->id,
                            'vendor_id' => $vendorId,
                            'token' => Str::random(40),
                            'status' => 'Sent',
                        ]);
                    }
                }
            }

            return $rfq;
        });
    }

    public function createPoFromRfq(PurchaseRfq $rfq, array $validated, int $tenantId): PurchaseOrder
    {
        return DB::transaction(function () use ($validated, $rfq, $tenantId) {
            $warehouse = Warehouse::where('tenant_id', $tenantId)
                ->where('name', $validated['location'])
                ->first();
            $warehouseId = $warehouse ? $warehouse->id : null;

            $poNumber = app(\App\Domains\Purchase\Repositories\PurchaseOrderRepository::class)->getNextPoNumber($tenantId);

            $rfqVendor = $rfq->rfqVendors()->where('vendor_id', $validated['vendor_id'])->first();
            $quoteNo = $validated['supplier_quotation_number'] ?? ($rfqVendor?->quotation_number);

            $po = PurchaseOrder::create([
                'tenant_id' => $tenantId,
                'purchase_order_number' => $poNumber,
                'purchase_requisition_id' => $rfq->purchase_requisition_id,
                'source_type' => 'rfq',
                'vendor_id' => $validated['vendor_id'],
                'location' => $validated['location'] ?? null,
                'reference' => $validated['reference'] ?? $rfq->rfq_number,
                'supplier_quotation_number' => $quoteNo,
                'date' => $validated['date'],
                'delivery_date' => $validated['delivery_date'] ?? null,
                'discount_type' => $validated['discount_type'] ?? 'without_discount',
                'tax_type' => $validated['tax_type'] ?? 'item_wise_tax',
                'gst_type' => $validated['gst_type'] ?? null,
                'subtotal' => convert_to_base((float)$validated['subtotal']),
                'discount_amount' => convert_to_base((float)($validated['discount_amount'] ?? 0.00)),
                'cgst_amount' => convert_to_base((float)($validated['cgst_amount'] ?? 0.00)),
                'sgst_amount' => convert_to_base((float)($validated['sgst_amount'] ?? 0.00)),
                'igst_amount' => convert_to_base((float)($validated['igst_amount'] ?? 0.00)),
                'tax_amount' => convert_to_base((float)($validated['tax_amount'] ?? 0.00)),
                'grand_total' => convert_to_base((float)$validated['grand_total']),
                'status' => 'Draft',
                'notes' => $validated['notes'] ?? null,
                'created_by' => auth()->id() ?: 1,
            ]);

            foreach ($validated['items'] as $item) {
                $baseRate = convert_to_base((float)$item['rate']);
                $discAmount = convert_to_base((float)($item['discount_amount'] ?? 0.00));
                $amount = $item['quantity'] * $baseRate;
                $taxAmount = convert_to_base((float)($item['tax_amount'] ?? 0.00));
                $lineTotal = max(0, $amount - $discAmount) + $taxAmount;

                PurchaseOrderItem::create([
                    'purchase_order_id' => $po->id,
                    'product_id' => $item['product_id'],
                    'warehouse_id' => $warehouseId,
                    'quantity' => $item['quantity'],
                    'rate' => $baseRate,
                    'amount' => $amount,
                    'discount_percent' => $item['discount_percent'] ?? 0.00,
                    'discount_amount' => $discAmount,
                    'tax_percent' => $item['tax_percent'] ?? 0.00,
                    'cgst_percent' => $item['cgst_percent'] ?? 0.00,
                    'sgst_percent' => $item['sgst_percent'] ?? 0.00,
                    'igst_percent' => $item['igst_percent'] ?? 0.00,
                    'cgst_amount' => convert_to_base((float)($item['cgst_amount'] ?? 0.00)),
                    'sgst_amount' => convert_to_base((float)($item['sgst_amount'] ?? 0.00)),
                    'igst_amount' => convert_to_base((float)($item['igst_amount'] ?? 0.00)),
                    'tax_amount' => $taxAmount,
                    'total_amount' => $lineTotal,
                ]);
            }

            // Check whether all RFQ items are now ordered across all linked POs
            $rfq->load('items');
            $linkedOrders = PurchaseOrder::where('tenant_id', $tenantId)
                ->where('source_type', 'rfq')
                ->where(function ($q) use ($rfq) {
                    $q->where('reference', $rfq->rfq_number)
                      ->orWhere('reference', 'RFQ: ' . $rfq->rfq_number);
                })
                ->where('status', '!=', 'Cancelled')
                ->with('items')
                ->get();

            $allFullyOrdered = $rfq->items->isNotEmpty();
            foreach ($rfq->items as $rfqItem) {
                $itemOrderedQty = 0;
                foreach ($linkedOrders as $lo) {
                    foreach ($lo->items as $loItem) {
                        if ($loItem->product_id == $rfqItem->product_id) {
                            $itemOrderedQty += (float) $loItem->quantity;
                        }
                    }
                }
                if ($itemOrderedQty < (float) $rfqItem->quantity) {
                    $allFullyOrdered = false;
                    break;
                }
            }

            $newRfqStatus = $allFullyOrdered ? 'Confirmed' : 'Partially Ordered';
            $rfq->update(['status' => $newRfqStatus]);

            return $po;
        });
    }

    /**
     * Item-level savings of one PO, for the savings dashboard modal. Uses the same rate-based
     * math as getSavingsDashboardData() so the modal total matches the row it was opened from.
     */
    public function getPoSavingsDetails(PurchaseOrder $order, int $tenantId): array
    {
        $order->loadMissing(['vendor', 'creator', 'items.product']);

        $rfqNumber = $order->reference ? str_replace('RFQ: ', '', $order->reference) : null;
        $rfq = $rfqNumber
            ? PurchaseRfq::where('tenant_id', $tenantId)->where('rfq_number', $rfqNumber)->with('rfqVendors.rates')->first()
            : null;

        $items = [];
        $totalHighest = 0.0;
        $netSavings = 0.0;

        foreach ($order->items as $item) {
            $qty = (float) $item->quantity;
            $poRate = (float) $item->rate;

            $highestRate = $poRate;
            if ($rfq) {
                $rates = [];
                foreach ($rfq->rfqVendors as $rv) {
                    foreach ($rv->rates as $vRate) {
                        if ((int) $vRate->product_id === (int) $item->product_id && (float) $vRate->rate > 0) {
                            $rates[] = (float) $vRate->rate;
                        }
                    }
                }
                if ($rates) {
                    $highestRate = max($rates);
                }
            }

            if ($highestRate <= $poRate && $item->product?->estimated_cost > $poRate) {
                $highestRate = (float) $item->product->estimated_cost;
            }

            $itemSavings = max(0, ($highestRate * $qty) - ($poRate * $qty));
            $totalHighest += $highestRate * $qty;
            $netSavings += $itemSavings;

            $items[] = [
                'product_name' => $item->product?->name ?? 'Item #' . $item->product_id,
                'sku' => $item->product?->sku ?? '—',
                'highest_rate' => $highestRate,
                'selected_rate' => $poRate,
                'quantity' => $qty,
                'savings' => $itemSavings,
            ];
        }

        return [
            'success' => true,
            'po_number' => $order->purchase_order_number,
            'rfq_number' => $rfqNumber ?: '—',
            'supplier_quotation_number' => $order->supplier_quotation_number ?: '—',
            'vendor_name' => $order->vendor?->name ?? '—',
            'purchaser_name' => $order->creator?->name ?? 'System User',
            'total_amount' => $order->grand_total,
            'highest_quote_total' => $totalHighest,
            'net_savings' => $netSavings,
            'savings_percent' => round($totalHighest > 0 ? ($netSavings / $totalHighest) * 100 : 0, 2),
            'created_date' => $order->date ? $order->date->format('d M Y') : '—',
            'items' => $items,
        ];
    }

    public function getSavingsDashboardData($request, int $tenantId, $user): array
    {
        $isAdmin = in_array($user->role ?? '', ['admin', 'super_admin', 'tenant_owner', 'company_admin']);

        $poQuery = PurchaseOrder::where('tenant_id', $tenantId)
            ->where('source_type', 'rfq')
            ->with(['vendor', 'creator', 'items.product', 'requisition']);

        if (!$isAdmin) {
            $poQuery->where('created_by', $user->id);
        } elseif ($request->filled('purchaser_id')) {
            $poQuery->where('created_by', $request->input('purchaser_id'));
        }

        if ($request->filled('date_from')) {
            $poQuery->whereDate('date', '>=', $request->input('date_from'));
        }
        if ($request->filled('date_to')) {
            $poQuery->whereDate('date', '<=', $request->input('date_to'));
        }
        if ($request->filled('vendor_id')) {
            $poQuery->where('vendor_id', $request->input('vendor_id'));
        }
        if ($request->filled('po_number')) {
            $poQuery->where('purchase_order_number', 'like', '%' . $request->input('po_number') . '%');
        }
        if ($request->filled('rfq_number')) {
            $searchRfq = $request->input('rfq_number');
            $poQuery->where('reference', 'like', '%' . $searchRfq . '%');
        }
        if ($request->filled('product_id')) {
            $productId = $request->input('product_id');
            $poQuery->whereHas('items', function ($q) use ($productId) {
                $q->where('product_id', $productId);
            });
        }
        if ($request->filled('department')) {
            $dept = $request->input('department');
            $poQuery->whereHas('requisition', function ($q) use ($dept) {
                $q->where('department', 'like', '%' . $dept . '%');
            });
        }

        $allOrders = $poQuery->orderBy('id', 'desc')->get();

        $processedOrders = [];
        $totalSavings = 0;
        $totalSpend = 0;
        $highestSingleSavings = 0;
        $bestPurchaserName = 'N/A';
        $purchaserSavings = [];
        $deptSavings = [];
        $vendorStats = [];
        $monthlySavings = array_fill(1, 12, 0);

        foreach ($allOrders as $order) {
            $poTotal = (float) $order->grand_total;
            $totalSpend += $poTotal;

            $rfqNumber = $order->reference ? str_replace('RFQ: ', '', $order->reference) : null;
            $rfq = null;
            if ($rfqNumber) {
                $rfq = PurchaseRfq::where('tenant_id', $tenantId)
                    ->where('rfq_number', $rfqNumber)
                    ->with('rfqVendors.rates')
                    ->first();
            }

            $poHighestQuoteTotal = 0;
            $poSavings = 0;

            foreach ($order->items as $item) {
                $qty = (float) $item->quantity;
                $poRate = (float) $item->rate;

                $highestRate = $poRate;
                if ($rfq) {
                    $allVendorRates = [];
                    foreach ($rfq->rfqVendors as $rv) {
                        foreach ($rv->rates as $vRate) {
                            if ((int)$vRate->product_id === (int)$item->product_id && (float)$vRate->rate > 0) {
                                $allVendorRates[] = (float)$vRate->rate;
                            }
                        }
                    }
                    if (!empty($allVendorRates)) {
                        $highestRate = max($allVendorRates);
                    }
                }

                if ($highestRate <= $poRate && $item->product?->estimated_cost > $poRate) {
                    $highestRate = (float) $item->product->estimated_cost;
                }

                $itemHighestTotal = $highestRate * $qty;
                $poHighestQuoteTotal += $itemHighestTotal;
                $itemSavings = max(0, $itemHighestTotal - ($poRate * $qty));
                $poSavings += $itemSavings;
            }

            $totalSavings += $poSavings;
            if ($poSavings > $highestSingleSavings) {
                $highestSingleSavings = $poSavings;
            }

            $savingPercent = $poHighestQuoteTotal > 0 ? ($poSavings / $poHighestQuoteTotal) * 100 : 0;

            $creatorId = $order->created_by ?: 0;
            $creatorName = $order->creator?->name ?? 'System User';
            if (!isset($purchaserSavings[$creatorId])) {
                $purchaserSavings[$creatorId] = [
                    'id' => $creatorId,
                    'name' => $creatorName,
                    'po_count' => 0,
                    'total_spend' => 0,
                    'total_savings' => 0,
                ];
            }
            $purchaserSavings[$creatorId]['po_count']++;
            $purchaserSavings[$creatorId]['total_spend'] += $poTotal;
            $purchaserSavings[$creatorId]['total_savings'] += $poSavings;

            $deptName = $order->requisition?->department ?? 'General Procurement';
            if (!isset($deptSavings[$deptName])) {
                $deptSavings[$deptName] = [
                    'department' => $deptName,
                    'total_spend' => 0,
                    'total_savings' => 0,
                ];
            }
            $deptSavings[$deptName]['total_spend'] += $poTotal;
            $deptSavings[$deptName]['total_savings'] += $poSavings;

            $vId = $order->vendor_id;
            $vName = $order->vendor?->name ?? 'Unknown Vendor';
            if (!isset($vendorStats[$vId])) {
                $vendorStats[$vId] = [
                    'vendor_id' => $vId,
                    'name' => $vName,
                    'rfqs_won' => 0,
                    'total_spend' => 0,
                    'total_savings' => 0,
                ];
            }
            $vendorStats[$vId]['rfqs_won']++;
            $vendorStats[$vId]['total_spend'] += $poTotal;
            $vendorStats[$vId]['total_savings'] += $poSavings;

            $monthNum = (int) ($order->date ? $order->date->format('n') : now()->format('n'));
            $monthlySavings[$monthNum] += $poSavings;

            $processedOrders[] = [
                'id' => $order->id,
                'order' => $order,
                'po_number' => $order->purchase_order_number,
                'rfq_number' => $rfqNumber ?: ($rfq?->rfq_number ?? '—'),
                'supplier_quotation_number' => $order->supplier_quotation_number ?: '—',
                'purchaser_name' => $creatorName,
                'vendor_name' => $vName,
                'po_amount' => $poTotal,
                'highest_quote_amount' => $poHighestQuoteTotal,
                'savings_amount' => $poSavings,
                'savings_percent' => round($savingPercent, 2),
                'status' => $order->status,
                'date' => $order->date ? $order->date->format('d-M-Y') : '—',
            ];
        }

        uasort($purchaserSavings, fn($a, $b) => $b['total_savings'] <=> $a['total_savings']);
        $topPurchaser = reset($purchaserSavings);
        if ($topPurchaser && $topPurchaser['total_savings'] > 0) {
            $bestPurchaserName = $topPurchaser['name'];
        }

        uasort($vendorStats, fn($a, $b) => $b['total_savings'] <=> $a['total_savings']);
        uasort($deptSavings, fn($a, $b) => $b['total_savings'] <=> $a['total_savings']);

        $avgSavingPercent = ($totalSpend + $totalSavings) > 0 ? ($totalSavings / ($totalSpend + $totalSavings)) * 100 : 0;

        $allPurchasers = User::where('tenant_id', $tenantId)->get(['id', 'name']);
        $allVendors = Vendor::where('tenant_id', $tenantId)->get(['id', 'name']);
        $allProducts = Product::where('tenant_id', $tenantId)->get(['id', 'name', 'sku']);

        return compact(
            'isAdmin',
            'processedOrders',
            'totalSavings',
            'totalSpend',
            'highestSingleSavings',
            'bestPurchaserName',
            'avgSavingPercent',
            'purchaserSavings',
            'deptSavings',
            'vendorStats',
            'monthlySavings',
            'allPurchasers',
            'allVendors',
            'allProducts'
        );
    }
}
