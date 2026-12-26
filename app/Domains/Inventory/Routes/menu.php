<?php

// Inventory sidebar entries. See App\Core\Navigation\MenuRegistry.

return [
    [
        'section' => 'supply_chain', 'order' => 1, 'module' => 'inventory',
        'label' => 'inventory.supply_chain_dashboard', 'default' => 'Supply Chain Dashboard', 'icon' => 'feather-grid',
        'route' => 'supply-chain.dashboard',
        'permission' => 'inventory.products.view',
    ],
    [
        'section' => 'supply_chain', 'order' => 10, 'module' => 'inventory',
        'label' => 'inventory.store', 'default' => 'Store', 'icon' => 'feather-archive',
        'children' => [
            ['label' => 'inventory.material_requirements', 'default' => 'Material Requirements', 'route' => 'inventory.material-requirements.index', 'permission' => ['sales.material_requirements.view', 'inventory.material_requirements.view', 'inventory.warehouses.manage']],
            ['label' => 'inventory.mrp_shortage_analysis', 'default' => 'MRP & Shortage Analysis', 'route' => 'inventory.mrp-shortage.index', 'permission' => ['inventory.warehouses.manage', 'inventory.material_requirements.view', 'production.plans.view']],
            ['label' => 'inventory.material_requests_prod', 'default' => 'Material Requests (Prod)', 'route' => 'inventory.material-requests.index', 'permission' => ['inventory.warehouses.manage', 'inventory.material_requirements.view']],
            ['label' => 'inventory.dispatch_orders', 'default' => 'Dispatch Orders', 'route' => 'inventory.dispatches.index', 'permission' => ['sales.dispatches.view', 'inventory.dispatches.view', 'inventory.warehouses.manage']],
            ['label' => 'inventory.transporters_master', 'default' => 'Transporters Master', 'route' => 'platform.transporters.index', 'permission' => ['sales.dispatches.view', 'sales.orders.view', 'inventory.dispatches.view', 'inventory.warehouses.manage']],
        ],
    ],
    [
        'section' => 'supply_chain', 'order' => 20,
        'label' => 'ui.inventory', 'default' => 'Inventory', 'icon' => 'feather-box',
        'children' => [
            ['label' => 'inventory.products', 'default' => 'Products', 'route' => 'inventory.products.index', 'permission' => 'inventory.products.view'],
            ['label' => 'inventory.warehouses', 'default' => 'Warehouses', 'route' => 'inventory.warehouses.index', 'permission' => 'inventory.warehouses.manage'],
            ['label' => 'inventory.serial_numbers', 'default' => 'Serial Numbers', 'route' => 'inventory.serial-numbers.index', 'permission' => ['inventory.serials.view', 'inventory.warehouses.manage']],
            ['label' => 'inventory.batches_fefo', 'default' => 'Batches (FEFO)', 'route' => 'inventory.batches.index', 'permission' => ['inventory.batches.view', 'inventory.warehouses.manage']],
            ['label' => 'inventory.remnants', 'default' => 'Remnants / Offcuts', 'route' => 'inventory.remnants.index', 'permission' => ['inventory.warehouses.manage', 'inventory.products.view', 'production.plans.view']],
            ['label' => 'inventory.scrap_inventory', 'default' => 'Scrap Inventory', 'route' => 'inventory.scrap.index', 'permission' => ['sales.scrap_invoices.view', 'sales.scrap_invoices.manage', 'inventory.warehouses.manage', 'inventory.products.view', 'production.quality.manage']],
            ['label' => 'inventory.scrap_disposals', 'default' => 'Scrap Disposals & Sales', 'route' => 'inventory.scrap.disposals.index', 'permission' => ['sales.scrap_invoices.view', 'sales.scrap_invoices.manage', 'inventory.warehouses.manage', 'production.quality.manage']],
            ['label' => 'inventory.stock_transfers', 'default' => 'Stock Transfers', 'route' => 'inventory.transfers.index', 'permission' => ['inventory.transfers.view', 'inventory.warehouses.manage']],
            ['label' => 'inventory.stock_adjustments', 'default' => 'Stock Adjustments', 'route' => 'inventory.adjustments.index', 'permission' => ['inventory.adjustments.view', 'inventory.warehouses.manage']],
            ['label' => 'inventory.stock_ledger_history', 'default' => 'Stock Ledger History', 'route' => 'inventory.transactions.index', 'permission' => ['inventory.transactions.view', 'inventory.warehouses.manage']],
            ['label' => 'inventory.stock_reservations', 'default' => 'Stock Reservations', 'route' => 'inventory.reservations.index', 'permission' => ['inventory.reservations.view', 'inventory.warehouses.manage']],
            ['label' => 'inventory.barcode_labels', 'default' => 'Barcode Labels', 'route' => 'inventory.barcodes.index', 'permission' => ['inventory.barcodes.manage', 'inventory.warehouses.manage']],
            ['label' => 'inventory.low_stock_report', 'default' => 'Low Stock Report', 'route' => 'inventory.reports.low-stock', 'permission' => ['inventory.reports.view', 'inventory.warehouses.manage']],
            ['label' => 'inventory.stock_valuation_report', 'default' => 'Stock Valuation Report', 'route' => 'inventory.reports.valuation', 'permission' => ['inventory.reports.view', 'inventory.warehouses.manage']],
        ],
    ],
];
