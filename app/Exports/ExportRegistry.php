<?php

namespace App\Exports;

class ExportRegistry
{
    /**
     * Get all available column definitions (key => Label) for a given export type.
     */
    public static function getColumnsForType(string $type): array
    {
        $normalizedType = str_replace('_', '-', $type);

        return match ($normalizedType) {
            'boms' => BomExport::availableColumns(),
            'routings' => RoutingExport::availableColumns(),
            'work-centers' => WorkCenterExport::availableColumns(),
            'machines' => MachineExport::availableColumns(),
            'orders' => ProductionOrderExport::availableColumns(),
            'wip' => ProductionWipExport::availableColumns(),
            'customers' => CustomerExport::availableColumns(),
            'invoices' => InvoiceExport::availableColumns(),
            'sales-orders' => SalesOrderExport::availableColumns(),
            'dispatches' => DispatchOrderExport::availableColumns(),
            'customer-payments' => CustomerPaymentExport::availableColumns(),
            'sales-returns' => SalesReturnExport::availableColumns(),
            // Purchase
            'vendors' => VendorExport::availableColumns(),
            'vendor-bills' => VendorBillExport::availableColumns(),
            'vendor-payments' => VendorPaymentExport::availableColumns(),
            'purchase-returns' => PurchaseReturnExport::availableColumns(),
            // Inventory
            'products' => ProductExport::availableColumns(),
            'warehouses' => WarehouseExport::availableColumns(),
            'stock-transfers' => StockTransferExport::availableColumns(),
            'stock-adjustments' => StockAdjustmentExport::availableColumns(),
            'stock-transactions' => StockTransactionExport::availableColumns(),
            'batches' => BatchExport::availableColumns(),
            default => [],
        };
    }

    /**
     * Get human-friendly title for the modal.
     */
    public static function getTitleForType(string $type): string
    {
        $normalizedType = str_replace('_', '-', $type);

        return match ($normalizedType) {
            'boms' => 'Bill of Materials (BOM)',
            'routings' => 'Production Routings',
            'work-centers' => 'Work Centers',
            'machines' => 'Production Machines',
            'orders' => 'Production Orders',
            'wip' => 'Work-In-Progress (WIP)',
            'customers' => 'Customer Directory',
            'invoices' => 'Sales Invoices & E-Invoices',
            'sales-orders' => 'Sales Orders',
            'dispatches' => 'Dispatch Orders & Challans',
            'customer-payments' => 'Customer Payment Receipts',
            'sales-returns' => 'Sales Returns & Credit Notes',
            // Purchase
            'vendors' => 'Vendors & Suppliers Directory',
            'vendor-bills' => 'Vendor Bills & Invoices',
            'vendor-payments' => 'Vendor Payment Vouchers',
            'purchase-returns' => 'Purchase Returns & Debit Notes',
            // Inventory
            'products' => 'Products & Item Master',
            'warehouses' => 'Warehouses & Locations',
            'stock-transfers' => 'Inter-Warehouse Stock Transfers',
            'stock-adjustments' => 'Physical Stock Adjustments',
            'stock-transactions' => 'Stock Movement Ledger',
            'batches' => 'Batches & Expiry Tracking',
            default => ucfirst(str_replace('-', ' ', $type)),
        };
    }
}
