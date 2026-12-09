<?php

// Weighbridge sidebar entries. See App\Core\Navigation\MenuRegistry.

return [
    [
        'section' => 'supply_chain', 'order' => 45, 'app' => 'weighbridge',
        'label' => 'weighbridge.weighbridge', 'default' => 'Weighbridge', 'icon' => 'feather-truck',
        'children' => [
            ['label' => 'weighbridge.tickets', 'default' => 'Weighbridge Tickets', 'route' => 'weighbridge.tickets.index', 'permission' => 'weighbridge.tickets.view', 'active_routes' => ['weighbridge.tickets.*']],
            ['label' => 'weighbridge.new_ticket', 'default' => 'New Ticket', 'route' => 'weighbridge.tickets.create', 'permission' => 'weighbridge.tickets.create'],
            ['label' => 'weighbridge.dispatch_tickets', 'default' => 'Dispatch Tickets', 'route' => 'weighbridge.dispatch.index', 'permission' => 'weighbridge.tickets.view', 'active_routes' => ['weighbridge.dispatch.index', 'weighbridge.dispatch.show']],
            ['label' => 'weighbridge.new_dispatch_ticket', 'default' => 'New Dispatch Ticket', 'route' => 'weighbridge.dispatch.create', 'permission' => 'weighbridge.tickets.create'],
            ['label' => 'weighbridge.receive', 'default' => 'GRN from Tickets', 'route' => 'weighbridge.receive', 'permission' => 'grns.create', 'active_routes' => ['weighbridge.receive*']],
            ['label' => 'weighbridge.return_challans', 'default' => 'Return Challans', 'route' => 'weighbridge.return-challans.index', 'permission' => 'weighbridge.tickets.view', 'active_routes' => ['weighbridge.return-challans.*']],
            ['label' => 'weighbridge.gate_passes', 'default' => 'Gate Passes', 'route' => 'weighbridge.gate-passes.index', 'permission' => 'weighbridge.tickets.view', 'active_routes' => ['weighbridge.gate-passes.*']],
        ],
    ],
];
