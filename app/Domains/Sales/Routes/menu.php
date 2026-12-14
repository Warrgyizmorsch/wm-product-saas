<?php

// Sales sidebar entries. See App\Core\Navigation\MenuRegistry.

return [
    [
        'section' => 'supply_chain', 'order' => 5, 'app' => 'sales', 'module' => 'sales',
        'label' => 'ui.sales', 'default' => 'Sales', 'icon' => 'feather-shopping-cart',
        'children' => [
            ['label' => 'crm.customers_sidebar', 'default' => 'Customers', 'route' => 'crm.customers.index', 'app' => 'sales', 'module' => 'sales', 'permission' => 'crm.customers.view'],
            ['label' => 'crm.sales_orders', 'default' => 'Sales Orders', 'route' => 'sales.orders.index', 'permission' => 'sales.orders.view'],
            ['label' => 'inventory.dispatch_orders', 'default' => 'Dispatch Orders', 'route' => 'sales.dispatches.index', 'permission' => ['sales.dispatches.view', 'inventory.dispatches.view', 'inventory.warehouses.manage'], 'active_routes' => ['sales.dispatches.*', 'inventory.dispatches.*']],
            ['label' => 'inventory.transporters_master', 'default' => 'Transporters Master', 'route' => 'sales.transporters.index', 'permission' => ['sales.dispatches.view', 'sales.orders.view', 'inventory.dispatches.view', 'inventory.warehouses.manage'], 'active_routes' => ['sales.transporters.*', 'platform.transporters.*', 'inventory.transporters.*']],
            ['label' => 'crm.invoices', 'default' => 'Invoices', 'route' => 'sales.invoices.index', 'permission' => 'sales.invoices.view'],
            ['label' => 'crm.receipts_payments', 'default' => 'Receipts (Payments)', 'route' => 'sales.payments.index', 'permission' => 'sales.payments.view'],
            ['label' => 'crm.sales_returns', 'default' => 'Sales Returns', 'route' => 'sales.returns.index', 'permission' => 'sales.returns.view'],
            ['label' => 'crm.sales_settings', 'default' => 'Sales Settings', 'route' => 'sales.settings.index', 'permission' => 'sales.orders.view'],
        ],
    ],
];

