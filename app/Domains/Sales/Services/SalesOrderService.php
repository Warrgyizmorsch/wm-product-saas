<?php

namespace App\Domains\Sales\Services;

use App\Domains\Sales\Models\SalesOrder;
use App\Domains\Sales\Repositories\SalesOrderRepository;
use App\Domains\Inventory\Models\Product;
use App\Domains\CRM\Models\Quotation;
use App\Domains\CRM\Models\Lead;
use App\Domains\CRM\Models\CrmDeal;
use App\Domains\CRM\Models\Customer;
use App\Domains\HRMS\Models\Company;
use App\Models\GstConfiguration;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Collection;

class SalesOrderService
{
    public function __construct(
        private readonly SalesOrderRepository $salesOrders,
    ) {
    }

    public function latest(): Collection
    {
        return $this->salesOrders->latest();
    }

    public function find(int $id): ?SalesOrder
    {
        return $this->salesOrders->find($id);
    }

    public function getNextSalesOrderNumber(): string
    {
        $tenantId = tenant_id() ?? auth()->user()?->tenant_id ?? 1;
        $year = now()->format('Y');

        // Fetch all order numbers (including soft-deleted) for this tenant matching current year
        $allNumbers = SalesOrder::withTrashed()
            ->withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where(function ($q) use ($year) {
                $q->where('sales_order_number', 'like', "{$year}-%")
                  ->orWhere('sales_order_number', 'like', "SO-{$year}-%");
            })
            ->pluck('sales_order_number');

        $maxNum = 0;
        foreach ($allNumbers as $soNum) {
            $cleanNum = preg_replace('/^(SO-)?' . $year . '-/i', '', $soNum);
            if (is_numeric($cleanNum)) {
                $intVal = intval($cleanNum);
                if ($intVal > $maxNum) {
                    $maxNum = $intVal;
                }
            }
        }

        $nextNum = $maxNum + 1;
        $nextFormatted = str_pad($nextNum, 4, '0', STR_PAD_LEFT);
        $nextDbNumber = "{$year}-{$nextFormatted}";

        // Ensure uniqueness against both raw DB format (YYYY-XXXX) and model format (SO-YYYY-XXXX), including soft-deleted rows
        while (SalesOrder::withTrashed()
            ->withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where(function ($q) use ($nextDbNumber) {
                $q->where('sales_order_number', $nextDbNumber)
                  ->orWhere('sales_order_number', "SO-{$nextDbNumber}");
            })
            ->exists()) {
            $nextNum++;
            $nextFormatted = str_pad($nextNum, 4, '0', STR_PAD_LEFT);
            $nextDbNumber = "{$year}-{$nextFormatted}";
        }

        return "SO-{$nextDbNumber}";
    }

    public function create(array $data, array $items): SalesOrder
    {
        return DB::transaction(function () use ($data, $items) {
            if (empty($data['sales_order_number'])) {
                $data['sales_order_number'] = $this->getNextSalesOrderNumber();
            }

            $taxMode = $data['tax_mode'] ?? 'exclusive';
            $discountType = $data['discount_type'] ?? 'item_wise';
            $taxType = $data['tax_type'] ?? 'item_wise_tax';
            $orderTaxRate = floatval($data['order_tax_rate'] ?? 0);

            // Auto-resolve gst_type if empty and tax_type is not without_tax
            if (empty($data['gst_type']) && $taxType !== 'without_tax' && !empty($data['customer_id'])) {
                $data['gst_type'] = $this->resolveGstType((int)$data['customer_id'], $data['company_id'] ?? null, $data['tenant_id'] ?? null);
            }

            $subtotal = 0;
            $rawLines = [];

            foreach ($items as $item) {
                $qty = intval($item['quantity'] ?? 0);
                $price = convert_to_base((float)($item['unit_price'] ?? 0));
                $taxRate = ($taxType === 'item_wise_tax') ? floatval($item['tax_rate'] ?? 0) : 0;
                $lineDiscount = ($discountType === 'item_wise') ? convert_to_base((float)($item['discount'] ?? 0)) : 0;
                $productId = !empty($item['product_id']) ? intval($item['product_id']) : null;
                $warehouseId = !empty($item['warehouse_id']) ? intval($item['warehouse_id']) : null;

                $lineGross = $qty * $price;
                $subtotal += $lineGross;

                $rawLines[] = [
                    'product_id' => $productId,
                    'warehouse_id' => $warehouseId,
                    'item' => $item,
                    'qty' => $qty,
                    'price' => $price,
                    'tax_rate' => $taxRate,
                    'line_discount' => $lineDiscount,
                    'line_gross' => $lineGross,
                ];
            }

            $discountVal = 0;
            if ($discountType === 'item_wise') {
                foreach ($rawLines as $rl) {
                    $discountVal += floatval($rl['line_discount'] ?? 0);
                }
            } elseif ($discountType === 'order_wise') {
                $discountVal = convert_to_base((float)($data['discount'] ?? 0));
            }
            $this->assertDiscountWithinSubtotal($discountType, $discountVal, $subtotal, $rawLines);

            $tax = 0;
            $itemsData = [];

            foreach ($rawLines as $rl) {
                $lineGross = $rl['line_gross'];
                $taxRate = $rl['tax_rate'];
                $qty = $rl['qty'];
                $price = $rl['price'];
                $productId = $rl['product_id'];
                $warehouseId = $rl['warehouse_id'];
                $item = $rl['item'];

                $lineDisc = ($discountType === 'item_wise') 
                    ? $rl['line_discount'] 
                    : (($subtotal > 0 && $discountVal > 0) ? ($lineGross / $subtotal) * $discountVal : 0);

                if ($taxMode === 'inclusive') {
                    $lineNet = max(0, $lineGross - $lineDisc);
                    $lineBase = ($taxRate > 0 && $taxType === 'item_wise_tax') ? round($lineNet / (1 + ($taxRate / 100)), 4) : $lineNet;
                    $itemTax = ($taxType === 'item_wise_tax') ? ($lineNet - $lineBase) : 0;
                    $tax += $itemTax;
                    $amount = $lineGross - ($discountType === 'item_wise' ? $lineDisc : 0);
                } else {
                    $lineTaxable = max(0, $lineGross - $lineDisc);
                    $itemTax = ($taxType === 'item_wise_tax') ? ($lineTaxable * ($taxRate / 100)) : 0;
                    $tax += $itemTax;
                    $amount = $lineGross - ($discountType === 'item_wise' ? $lineDisc : 0);
                }

                $itemName = $item['item_name'] ?? 'Product/Service';
                if ($productId) {
                    $product = Product::find($productId);
                    if ($product) {
                        $itemName = $product->name;
                    }
                }

                $itemsData[] = [
                    'product_id' => $productId,
                    'warehouse_id' => $warehouseId,
                    'item_name' => $itemName,
                    'description' => $item['description'] ?? null,
                    'quantity' => $qty,
                    'unit_price' => $price,
                    'tax_rate' => $taxRate,
                    'discount' => ($discountType === 'item_wise') ? $rl['line_discount'] : 0,
                    'amount' => $amount,
                ];
            }

            if ($taxType === 'order_wise_tax') {
                $taxableAmount = max(0, $subtotal - $discountVal);
                if ($taxMode === 'inclusive') {
                    $tax = ($orderTaxRate > 0) ? ($taxableAmount - ($taxableAmount / (1 + ($orderTaxRate / 100)))) : 0;
                } else {
                    $tax = $taxableAmount * ($orderTaxRate / 100);
                }
            } elseif ($taxType === 'without_tax') {
                $tax = 0;
            }

            $tax = round($tax, 2);

            $freightTerms = $data['freight_terms'] ?? 'To Pay';
            $freightAmount = convert_to_base((float)($data['freight_amount'] ?? $data['shipping_charges'] ?? 0));
            $adjustment = convert_to_base((float)($data['adjustment'] ?? 0));

            $effectiveFreight = ($freightTerms === 'To Be Billed') ? $freightAmount : 0;
            $totalTax = $tax;

            if ($taxMode === 'inclusive') {
                $totalAmount = max(0, $subtotal - $discountVal) + $effectiveFreight + $adjustment;
            } else {
                $taxableSubtotal = max(0, $subtotal - $discountVal);
                $totalAmount = $taxableSubtotal + $totalTax + $effectiveFreight + $adjustment;
            }

            $data['tax_mode'] = $taxMode;
            $data['freight_terms'] = $freightTerms;
            $data['freight_amount'] = $freightAmount;
            $data['shipping_charges'] = $freightAmount;
            $data['discount'] = $discountVal;
            $data['subtotal'] = $subtotal;
            $data['tax'] = $totalTax;
            $data['adjustment'] = $adjustment;
            $data['total_amount'] = max(0, $totalAmount);

            $salesOrder = $this->salesOrders->create($data);
            $salesOrder->items()->createMany($itemsData);

            if (!empty($data['quotation_id'])) {
                $quotation = Quotation::find($data['quotation_id']);
                if ($quotation) {
                    $quotation->update(['status' => 'Converted']);
                    if ($quotation->lead_id) {
                        $lead = Lead::find($quotation->lead_id);
                        if ($lead) {
                            $lead->update([
                                'status' => 'Converted',
                                'is_customer' => true,
                                'converted_at' => now(),
                            ]);
                        }
                    }
                    if ($quotation->crm_deal_id) {
                        $deal = CrmDeal::find($quotation->crm_deal_id);
                        if ($deal) {
                            $deal->update([
                                'stage' => 'Won',
                                'probability' => 100,
                                'estimated_value' => $salesOrder->total_amount,
                            ]);
                        }
                    }
                }
            }

            return $salesOrder;
        });
    }

    public function update(SalesOrder $salesOrder, array $data, array $items): SalesOrder
    {
        if ($salesOrder->status !== 'Draft') {
            throw new \Exception('Only Draft Sales Orders can be updated.');
        }

        return DB::transaction(function () use ($salesOrder, $data, $items) {
            $taxMode = $data['tax_mode'] ?? $salesOrder->tax_mode ?? 'exclusive';
            $discountType = $data['discount_type'] ?? $salesOrder->discount_type ?? 'item_wise';
            $taxType = $data['tax_type'] ?? $salesOrder->tax_type ?? 'item_wise_tax';
            $orderTaxRate = floatval($data['order_tax_rate'] ?? $salesOrder->order_tax_rate ?? 0);

            // Auto-resolve gst_type if empty and tax_type is not without_tax
            if (empty($data['gst_type']) && $taxType !== 'without_tax') {
                $customerId = $data['customer_id'] ?? $salesOrder->customer_id;
                if ($customerId) {
                    $data['gst_type'] = $this->resolveGstType((int)$customerId, $data['company_id'] ?? $salesOrder->company_id, $data['tenant_id'] ?? $salesOrder->tenant_id);
                }
            }

            $subtotal = 0;
            $rawLines = [];

            foreach ($items as $item) {
                $qty = intval($item['quantity'] ?? 0);
                $price = convert_to_base((float)($item['unit_price'] ?? 0));
                $taxRate = ($taxType === 'item_wise_tax') ? floatval($item['tax_rate'] ?? 0) : 0;
                $lineDiscount = ($discountType === 'item_wise') ? convert_to_base((float)($item['discount'] ?? 0)) : 0;
                $productId = !empty($item['product_id']) ? intval($item['product_id']) : null;
                $warehouseId = !empty($item['warehouse_id']) ? intval($item['warehouse_id']) : null;

                $lineGross = $qty * $price;
                $subtotal += $lineGross;

                $rawLines[] = [
                    'product_id' => $productId,
                    'warehouse_id' => $warehouseId,
                    'item' => $item,
                    'qty' => $qty,
                    'price' => $price,
                    'tax_rate' => $taxRate,
                    'line_discount' => $lineDiscount,
                    'line_gross' => $lineGross,
                ];
            }

            $discountVal = 0;
            if ($discountType === 'item_wise') {
                foreach ($rawLines as $rl) {
                    $discountVal += floatval($rl['line_discount'] ?? 0);
                }
            } elseif ($discountType === 'order_wise') {
                $discountVal = convert_to_base((float)($data['discount'] ?? 0));
            }
            $this->assertDiscountWithinSubtotal($discountType, $discountVal, $subtotal, $rawLines);

            $tax = 0;
            $itemsData = [];

            foreach ($rawLines as $rl) {
                $lineGross = $rl['line_gross'];
                $taxRate = $rl['tax_rate'];
                $qty = $rl['qty'];
                $price = $rl['price'];
                $productId = $rl['product_id'];
                $warehouseId = $rl['warehouse_id'];
                $item = $rl['item'];

                $lineDisc = ($discountType === 'item_wise') 
                    ? $rl['line_discount'] 
                    : (($subtotal > 0 && $discountVal > 0) ? ($lineGross / $subtotal) * $discountVal : 0);

                if ($taxMode === 'inclusive') {
                    $lineNet = max(0, $lineGross - $lineDisc);
                    $lineBase = ($taxRate > 0 && $taxType === 'item_wise_tax') ? round($lineNet / (1 + ($taxRate / 100)), 4) : $lineNet;
                    $itemTax = ($taxType === 'item_wise_tax') ? ($lineNet - $lineBase) : 0;
                    $tax += $itemTax;
                    $amount = $lineGross - ($discountType === 'item_wise' ? $lineDisc : 0);
                } else {
                    $lineTaxable = max(0, $lineGross - $lineDisc);
                    $itemTax = ($taxType === 'item_wise_tax') ? ($lineTaxable * ($taxRate / 100)) : 0;
                    $tax += $itemTax;
                    $amount = $lineGross - ($discountType === 'item_wise' ? $lineDisc : 0);
                }

                $itemName = $item['item_name'] ?? 'Product/Service';
                if ($productId) {
                    $product = Product::find($productId);
                    if ($product) {
                        $itemName = $product->name;
                    }
                }

                $itemsData[] = [
                    'product_id' => $productId,
                    'warehouse_id' => $warehouseId,
                    'item_name' => $itemName,
                    'description' => $item['description'] ?? null,
                    'quantity' => $qty,
                    'unit_price' => $price,
                    'tax_rate' => $taxRate,
                    'discount' => ($discountType === 'item_wise') ? $rl['line_discount'] : 0,
                    'amount' => $amount,
                ];
            }

            if ($taxType === 'order_wise_tax') {
                $taxableAmount = max(0, $subtotal - $discountVal);
                if ($taxMode === 'inclusive') {
                    $tax = ($orderTaxRate > 0) ? ($taxableAmount - ($taxableAmount / (1 + ($orderTaxRate / 100)))) : 0;
                } else {
                    $tax = $taxableAmount * ($orderTaxRate / 100);
                }
            } elseif ($taxType === 'without_tax') {
                $tax = 0;
            }

            $tax = round($tax, 2);

            $freightTerms = $data['freight_terms'] ?? $salesOrder->freight_terms ?? 'To Pay';
            $freightAmount = convert_to_base((float)($data['freight_amount'] ?? $data['shipping_charges'] ?? 0));
            $adjustment = convert_to_base((float)($data['adjustment'] ?? 0));

            $effectiveFreight = ($freightTerms === 'To Be Billed') ? $freightAmount : 0;
            $totalTax = $tax;

            if ($taxMode === 'inclusive') {
                $totalAmount = max(0, $subtotal - $discountVal) + $effectiveFreight + $adjustment;
            } else {
                $taxableSubtotal = max(0, $subtotal - $discountVal);
                $totalAmount = $taxableSubtotal + $totalTax + $effectiveFreight + $adjustment;
            }

            $data['tax_mode'] = $taxMode;
            $data['freight_terms'] = $freightTerms;
            $data['freight_amount'] = $freightAmount;
            $data['shipping_charges'] = $freightAmount;
            $data['discount'] = $discountVal;
            $data['subtotal'] = $subtotal;
            $data['tax'] = $totalTax;
            $data['adjustment'] = $adjustment;
            $data['total_amount'] = max(0, $totalAmount);

            $salesOrder->update($data);
            $salesOrder->items()->delete();
            $salesOrder->items()->createMany($itemsData);

            return $salesOrder;
        });
    }

    public function delete(SalesOrder $salesOrder): bool
    {
        return $salesOrder->delete();
    }

    /**
     * Resolve GST type (cgst_sgst for Intra-state, igst for Inter-state)
     * based on active company GST number starting 2 digits vs customer GSTIN starting 2 digits.
     */
    public function resolveGstType(Customer|int $customer, ?int $companyId = null, ?int $tenantId = null): string
    {
        if (is_numeric($customer)) {
            $customer = Customer::find($customer);
        }
        if (!$customer) {
            return 'cgst_sgst';
        }

        $tenantId ??= $customer->tenant_id ?? (tenant_id() ?? auth()->user()?->tenant_id ?? 1);

        $company = null;
        if ($companyId) {
            $company = Company::find($companyId);
        }
        if (!$company && function_exists('company') && company()) {
            $company = company();
        }
        if (!$company && function_exists('current_company_id') && current_company_id()) {
            $company = Company::find(current_company_id());
        }
        if (!$company) {
            $company = Company::where('tenant_id', $tenantId)->first();
        }

        // Active company GST number (or tax_number / gstin / GstConfiguration seller_gstin)
        $companyGst = strtoupper(trim((string) ($company?->gst_number ?? $company?->tax_number ?? $company?->gstin ?? '')));
        if (empty($companyGst)) {
            $gstConfig = GstConfiguration::getForCurrentContext();
            if ($gstConfig && $gstConfig->seller_gstin) {
                $companyGst = strtoupper(trim((string) $gstConfig->seller_gstin));
            }
        }

        $customerGst = strtoupper(trim((string) ($customer->gstin ?? $customer->tax_number ?? '')));

        $cleanCompanyGst = preg_replace('/[^0-9A-Za-z]/', '', $companyGst);
        $cleanCustomerGst = preg_replace('/[^0-9A-Za-z]/', '', $customerGst);

        $companyPrefix = substr($cleanCompanyGst, 0, 2);
        $customerPrefix = substr($cleanCustomerGst, 0, 2);

        // 1. Primary rule: Compare first 2 digits of company GST and customer GSTIN
        if (!empty($companyPrefix) && !empty($customerPrefix)) {
            return ($companyPrefix === $customerPrefix) ? 'cgst_sgst' : 'igst';
        }

        // 2. Fallback: Compare state names if GST numbers are not available
        $companyState = strtolower(trim((string) ($company?->state ?? '')));
        $customerState = strtolower(trim((string) ($customer->billing_state ?? $customer->state ?? '')));
        if (!empty($companyState) && !empty($customerState)) {
            return ($companyState === $customerState) ? 'cgst_sgst' : 'igst';
        }

        return 'cgst_sgst';
    }

    private function assertDiscountWithinSubtotal(string $discountType, float $discountVal, float $subtotal, array $rawLines): void
    {
        if ($discountType === 'order_wise' && $discountVal > ($subtotal + 0.0001)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'discount' => ['Order-wise discount cannot exceed the order subtotal.'],
            ]);
        }

        if ($discountType === 'item_wise') {
            foreach ($rawLines as $idx => $rl) {
                $lineDiscount = (float) ($rl['line_discount'] ?? 0);
                $lineGross = (float) ($rl['line_gross'] ?? 0);
                if ($lineDiscount > ($lineGross + 0.0001)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        "items.{$idx}.discount" => ['Item discount cannot exceed line subtotal.'],
                    ]);
                }
            }
        }
    }
}
