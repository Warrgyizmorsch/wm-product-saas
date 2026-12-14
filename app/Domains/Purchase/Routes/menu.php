<?php

// Purchase sidebar entries. See App\Core\Navigation\MenuRegistry.

return [
    [
        'section' => 'supply_chain', 'order' => 30,
        'label' => 'ui.purchase', 'default' => 'Purchase', 'icon' => 'feather-truck',
        'children' => [
            ['label' => 'purchase.vendors_suppliers', 'default' => 'Vendors / Suppliers', 'route' => 'purchase.vendors.index', 'permission' => 'purchase.vendors.view'],
            ['label' => 'purchase.landed_cost_vouchers', 'default' => 'Landed Cost Vouchers', 'route' => 'purchase.landed-costs.index', 'permission' => 'purchase.landed_costs.view'],
            ['label' => 'purchase.vendor_bills', 'default' => 'Vendor Bills', 'route' => 'purchase.bills.index', 'permission' => 'purchase.bills.view'],
            ['label' => 'purchase.vendor_payments', 'default' => 'Vendor Payments', 'route' => 'purchase.payments.index', 'permission' => 'purchase.payments.view'],
            ['label' => 'purchase.advance_payments', 'default' => 'Advance Payments', 'route' => 'purchase.advances.index', 'permission' => 'purchase.advances.view'],
            ['label' => 'purchase.purchase_returns', 'default' => 'Purchase Returns', 'route' => 'purchase.returns.index', 'permission' => 'purchase.returns.view'],
        ],
    ],
];
