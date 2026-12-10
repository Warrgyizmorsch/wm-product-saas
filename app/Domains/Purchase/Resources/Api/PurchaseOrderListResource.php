<?php

namespace App\Domains\Purchase\Resources\Api;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Fields of a Purchase Order that GET /api/purchase/orders returns (BUG-PUR-PERF-01).
 * Deliberately leaves out soft-delete, reminder and tenant/company/branch columns,
 * rejection_reason, notes, freight_terms and other internal workflow data.
 */
class PurchaseOrderListResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                        => $this->id,
            'purchase_order_number'     => $this->purchase_order_number,
            'status'                    => $this->status,
            'date'                      => $this->date,
            'delivery_date'             => $this->delivery_date,
            'reference'                 => $this->reference,
            'supplier_quotation_number' => $this->supplier_quotation_number,
            'source_type'               => $this->source_type,
            'is_subcontract'            => $this->is_subcontract,
            'location'                  => $this->location,
            'gst_type'                  => $this->gst_type,
            'discount_type'             => $this->discount_type,
            'tax_type'                  => $this->tax_type,
            'subtotal'                  => $this->subtotal,
            'discount_amount'           => $this->discount_amount,
            'cgst_amount'               => $this->cgst_amount,
            'sgst_amount'               => $this->sgst_amount,
            'igst_amount'               => $this->igst_amount,
            'tax_amount'                => $this->tax_amount,
            'freight_amount'            => $this->freight_amount,
            'grand_total'               => $this->grand_total,
            'vendor_id'                 => $this->vendor_id,
            'vendor'                    => $this->whenLoaded('vendor'),
            'creator'                   => $this->whenLoaded('creator'),
            'created_at'                => $this->created_at,
        ];
    }
}
