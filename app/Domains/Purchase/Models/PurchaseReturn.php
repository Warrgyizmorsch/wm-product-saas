<?php

namespace App\Domains\Purchase\Models;

use App\Core\Database\BaseModel;
use App\Domains\Inventory\Models\Vendor;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PurchaseReturn extends BaseModel
{
    use BelongsToCompany, BelongsToBranch;

    protected $fillable = [
        'tenant_id',
        'company_id',
        'branch_id',
        'vendor_id',
        'purchase_order_id',
        'goods_receipt_note_id',
        'vendor_bill_id',
        'return_number',
        'return_date',
        'status',
        'total_amount',
        'total_refund_amount',
        'reason',
        'stock_effect', // false = goods rejected at the gate, never in stock: approving takes no stock out (Weighbridge module)
    ];

    protected $casts = [
        'stock_effect' => 'boolean',
    ];

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'vendor_id');
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    public function goodsReceiptNote(): BelongsTo
    {
        return $this->belongsTo(GoodsReceiptNote::class, 'goods_receipt_note_id');
    }

    public function vendorBill(): BelongsTo
    {
        return $this->belongsTo(VendorBill::class, 'vendor_bill_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseReturnItem::class);
    }

    /**
     * Validate that requested return quantities do not exceed remaining GRN accepted quantities.
     */
    public static function validateReturnQuantitiesAgainstGrn(int $tenantId, ?int $grnId, array $items): ?string
    {
        if (!$grnId) {
            return null;
        }

        $grn = GoodsReceiptNote::where('tenant_id', $tenantId)->with('items')->find($grnId);
        if (!$grn) {
            return 'Linked Goods Receipt Note not found.';
        }

        $acceptedByProduct = [];
        foreach ($grn->items as $grnItem) {
            $pid = (int) $grnItem->product_id;
            $qty = (float) ($grnItem->accepted_qty > 0 ? $grnItem->accepted_qty : $grnItem->received_qty);
            $acceptedByProduct[$pid] = ($acceptedByProduct[$pid] ?? 0.0) + $qty;
        }

        $alreadyReturnedByProduct = [];
        $existingItems = PurchaseReturnItem::whereHas('purchaseReturn', function ($q) use ($tenantId, $grnId) {
            $q->where('tenant_id', $tenantId)
                ->where('goods_receipt_note_id', $grnId)
                ->where('status', '!=', 'Cancelled');
        })->get();

        foreach ($existingItems as $existing) {
            $pid = (int) $existing->product_id;
            $alreadyReturnedByProduct[$pid] = ($alreadyReturnedByProduct[$pid] ?? 0.0) + (float) $existing->quantity;
        }

        $requestedByProduct = [];
        foreach ($items as $item) {
            $pid = (int) ($item['product_id'] ?? 0);
            $requestedByProduct[$pid] = ($requestedByProduct[$pid] ?? 0.0) + (float) ($item['quantity'] ?? 0);
        }

        foreach ($requestedByProduct as $pid => $requestedQty) {
            $accepted = $acceptedByProduct[$pid] ?? 0.0;
            $alreadyReturned = $alreadyReturnedByProduct[$pid] ?? 0.0;
            $remaining = max(0.0, round($accepted - $alreadyReturned, 4));

            if ($requestedQty > ($remaining + 0.0001)) {
                return "Return quantity ({$requestedQty}) exceeds remaining returnable GRN accepted quantity ({$remaining}) for product ID {$pid}.";
            }
        }

        return null;
    }

    /**
     * Compute return base, proportional GST from linked Vendor Bill, and refund total.
     */
    public static function calculateTotalsWithTax(int $tenantId, ?int $billId, array $items, bool $convertToBase = false): array
    {
        $bill = $billId
            ? VendorBill::where('tenant_id', $tenantId)->with('items')->find($billId)
            : null;
        $isRcmBill = $bill && str_starts_with((string) $bill->gst_type, 'rcm');

        $totalBase = 0.0;
        $totalTax = 0.0;
        $lineTotals = [];

        foreach ($items as $idx => $item) {
            $qty = (float) ($item['quantity'] ?? 0);
            $rawPrice = (float) ($item['unit_price'] ?? 0);
            $unitPrice = $convertToBase ? convert_to_base($rawPrice) : $rawPrice;
            $lineBase = $qty * $unitPrice;
            $totalBase += $lineBase;

            $lineTax = 0.0;
            if ($bill && !$isRcmBill) {
                $billItem = $bill->items->where('product_id', $item['product_id'] ?? null)->first();
                $taxRate = (float) ($billItem?->tax_percentage ?? $billItem?->tax_rate ?? 0);
                if ($taxRate > 0) {
                    $lineTax = round(($lineBase * $taxRate) / 100, 2);
                    $totalTax += $lineTax;
                }
            }

            $lineTotals[$idx] = [
                'unit_price' => $unitPrice,
                'total_amount' => round($lineBase + $lineTax, 4),
            ];
        }

        $grandTotal = round($totalBase + $totalTax, 2);

        return [
            'total_base'   => round($totalBase, 2),
            'total_tax'    => round($totalTax, 2),
            'total_refund' => $grandTotal,
            'lines'        => $lineTotals,
        ];
    }
}
