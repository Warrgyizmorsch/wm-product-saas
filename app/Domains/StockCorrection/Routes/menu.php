<?php

// Stock Correction sidebar entry (P2-04). See App\Core\Navigation\MenuRegistry.

return [
    [
        'section' => 'supply_chain', 'order' => 15, 'module' => 'inventory',
        'label' => 'stock_correction.stock_corrections', 'default' => 'Stock Corrections', 'icon' => 'feather-repeat',
        'route' => 'stock-corrections.index', 'active_routes' => ['stock-corrections.*'],
    ],
];
