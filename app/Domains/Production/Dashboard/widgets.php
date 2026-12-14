<?php

// Dashboard widgets for the common dashboard. See App\Core\Dashboard\WidgetRegistry.

use App\Core\Dashboard\WidgetContext;
use App\Domains\Production\Models\Machine;
use App\Domains\Production\Models\PlantProductionEntry;
use App\Domains\Sales\Models\SalesOrder;

return [
    [
        'key' => 'production.open_orders',
        'title' => 'Sales Orders to Produce',
        'module' => 'production',
        'permission' => 'production.intelligence.view',
        'type' => 'kpi',
        'icon' => 'feather-clipboard',
        'w' => 3,
        'h' => 2,
        'description' => 'Confirmed sales orders queued for production.',
        'data' => function (WidgetContext $c): array {
            $count = SalesOrder::query()
                ->whereIn('status', ['Confirmed', 'Processing', 'Partially Dispatched'])
                ->count();

            return ['value' => number_format($count), 'sub' => 'Active SO targets', 'tone' => 'info'];
        },
    ],
    [
        'key' => 'production.daily_output_mt',
        'title' => 'Production Output (MT)',
        'module' => 'production',
        'permission' => 'production.intelligence.view',
        'type' => 'kpi',
        'icon' => 'feather-activity',
        'w' => 3,
        'h' => 2,
        'settings' => ['period' => true],
        'description' => 'Total metric tons logged across plants in the period.',
        'data' => function (WidgetContext $c): array {
            $mt = (float) PlantProductionEntry::query()
                ->whereHas('log', fn ($q) => $q->whereBetween('log_date', [$c->period->from->toDateString(), $c->period->to->toDateString()]))
                ->sum('produced_qty_mt');

            return [
                'value' => rtrim(rtrim(number_format($mt, 3), '0'), '.') . ' MT',
                'sub' => $c->period->label(),
                'tone' => 'success',
            ];
        },
    ],
    [
        'key' => 'production.active_plants',
        'title' => 'Active Plants',
        'module' => 'production',
        'permission' => 'production.intelligence.view',
        'type' => 'kpi',
        'icon' => 'feather-cpu',
        'w' => 3,
        'h' => 2,
        'description' => 'Operational plants available for daily logging.',
        'data' => function (WidgetContext $c): array {
            $active = Machine::query()->where('status', Machine::STATUS_ACTIVE)->count();
            $total = Machine::query()->count();

            return ['value' => number_format($active), 'sub' => "of {$total} total plants", 'tone' => 'primary'];
        },
    ],
];
