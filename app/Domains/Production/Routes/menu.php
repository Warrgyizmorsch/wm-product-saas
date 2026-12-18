<?php

// Production sidebar entries. See App\Core\Navigation\MenuRegistry.

return [
    [
        'section' => 'production', 'order' => 10, 'app' => 'production', 'module' => 'production',
        'label' => 'production.production_dashboard', 'default' => 'Production Dashboard', 'icon' => 'feather-grid',
        'route' => 'production.dashboard',
        'permission' => ['production.intelligence.view', 'production.order.create', 'production.order.update', 'production.mes.execute', 'production.machine.manage'],
        'active_routes' => ['production.dashboard'],
    ],
    [
        'section' => 'production', 'order' => 20, 'app' => 'production', 'module' => 'production',
        'label' => 'production.production_orders', 'default' => 'Sales Orders to Produce', 'icon' => 'feather-clipboard',
        'route' => 'production.orders.index',
        'permission' => ['production.intelligence.view', 'production.order.create', 'production.order.update', 'production.mes.execute'],
        'active_routes' => ['production.orders.*'],
    ],
    [
        'section' => 'production', 'order' => 30, 'app' => 'production', 'module' => 'production',
        'label' => 'production.daily_plant_logs', 'default' => 'Daily Plant Logs', 'icon' => 'feather-edit-3',
        'route' => 'production.logs.index',
        'permission' => ['production.mes.execute', 'production.order.create', 'production.order.update', 'production.intelligence.view'],
        'active_routes' => ['production.logs.*'],
    ],
    [
        'section' => 'production', 'order' => 35, 'app' => 'production', 'module' => 'production',
        'label' => 'production.cost_report', 'default' => 'Cost Report', 'icon' => 'feather-bar-chart-2',
        'route' => 'production.reports.cost',
        'permission' => ['production.intelligence.view', 'production.order.create', 'production.order.update', 'production.mes.execute', 'production.machine.manage'],
        'active_routes' => ['production.reports.*'],
    ],
    [
        'section' => 'production', 'order' => 40, 'app' => 'production', 'module' => 'production',
        'label' => 'production.plants', 'default' => 'Plants', 'icon' => 'feather-cpu',
        'route' => 'production.plants.index',
        'permission' => ['production.machine.manage', 'production.mes.execute', 'production.intelligence.view'],
        'active_routes' => ['production.plants.*', 'production.machines.*'],
    ],
    [
        'section' => 'production', 'order' => 50, 'app' => 'production', 'module' => 'production',
        'label' => 'production.shifts_sidebar', 'default' => 'Shifts', 'icon' => 'feather-clock',
        'route' => 'production.shifts.index',
        'permission' => ['production.mes.execute', 'production.machine.manage'],
        'active_routes' => ['production.shifts.*'],
    ],
];
