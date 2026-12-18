<?php

// Standalone QC module sidebar entries. See App\Core\Navigation\MenuRegistry.

$qcPermissions = [
    'production.intelligence.view',
    'production.mes.execute',
    'production.order.create',
    'production.order.update',
    'production.machine.manage',
];

return [
    [
        'section' => 'production', 'order' => 60, 'app' => 'qc',
        'label' => 'qc.logs', 'default' => 'QC Entry Logs', 'icon' => 'feather-check-square',
        'route' => 'qc.logs.index',
        'permission' => $qcPermissions,
        'active_routes' => ['qc.logs.*'],
    ],
    [
        'section' => 'production', 'order' => 70, 'app' => 'qc',
        'label' => 'qc.parameters', 'default' => 'QC Parameters', 'icon' => 'feather-sliders',
        'route' => 'qc.parameters.index',
        'permission' => $qcPermissions,
        'active_routes' => ['qc.parameters.*'],
    ],
    [
        'section' => 'production', 'order' => 80, 'app' => 'qc',
        'label' => 'qc.report', 'default' => 'QC Report', 'icon' => 'feather-bar-chart-2',
        'route' => 'qc.reports.index',
        'permission' => $qcPermissions,
        'active_routes' => ['qc.reports.*'],
    ],
];
