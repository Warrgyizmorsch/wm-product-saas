<?php

// Dashboard widgets for the common dashboard. See App\Core\Dashboard\WidgetRegistry.

use App\Core\Dashboard\WidgetContext;
use App\Domains\Purchase\Models\VendorBill;
use Illuminate\Support\Facades\DB;

return [
    [
        'key' => 'purchase.pending_bills', 'title' => 'Open Vendor Bills', 'module' => 'purchase', 'permission' => 'purchase.bills.view',
        'type' => 'kpi', 'icon' => 'feather-file-text', 'w' => 3, 'h' => 2,
        'description' => 'Vendor bills not yet paid or cancelled.',
        'data' => function (WidgetContext $c): array {
            $open = VendorBill::query()->whereNotIn(DB::raw('LOWER(status)'), ['paid', 'cancelled']);

            return ['value' => number_format((clone $open)->count()), 'sub' => 'Worth '.number_format((float) (clone $open)->sum('grand_total'), 2), 'tone' => 'warning'];
        },
    ],
];
