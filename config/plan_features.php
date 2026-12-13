<?php

/*
|--------------------------------------------------------------------------
| Plan features (Zoho-style feature-level gating)
|--------------------------------------------------------------------------
|
| Every feature a plan can leave out, grouped by module for the plan editor
| and the Subscription page comparison table. A feature's key is a
| permission-name prefix ("purchase.returns" covers purchase.returns.view,
| .create, .delete …); 'covers' adds more prefixes for the same feature.
| A permission belongs to the feature with the longest matching prefix.
|
| plans.excluded_features lists the keys a plan does NOT include. Excluded
| features stay view-only — their screens open, but nothing can be created,
| changed, posted or deleted (PlanFeatureGate). Permissions not covered here
| (access, platform, dashboard, audit, settings) are never gated.
|
*/

return [

    // Actions still allowed on an excluded feature (its data stays readable).
    'view_only_actions' => ['view'],

    'groups' => [

        'sales' => [
            'label' => 'Sales',
            'features' => [
                'crm.customers' => ['label' => 'Customer management'],
                'sales.orders' => ['label' => 'Sales orders'],
                'sales.invoices' => ['label' => 'Invoices'],
                'sales.payments' => ['label' => 'Payments received'],
                'sales.returns' => ['label' => 'Sales returns'],
                'sales.dispatches' => ['label' => 'Dispatch'],
                'sales.material_requirements' => ['label' => 'Material requirements', 'covers' => ['inventory.material_requirements']],
            ],
        ],

        'inventory' => [
            'label' => 'Inventory',
            'features' => [
                'inventory.products' => ['label' => 'Products & stock', 'covers' => ['inventory.uoms']],
                'inventory.warehouses' => ['label' => 'Multiple warehouses'],
                'inventory.dispatches' => ['label' => 'Dispatch orders'],
            ],
        ],

        'purchase' => [
            'label' => 'Purchase',
            'features' => [
                'purchase.vendors' => ['label' => 'Vendor management'],
                'purchase.requisitions' => ['label' => 'Purchase requisitions'],
                'purchase.rfqs' => ['label' => 'Requests for quotation'],
                'purchase.orders' => ['label' => 'Purchase orders'],
                'grns' => ['label' => 'Goods receipts'],
                'purchase.bills' => ['label' => 'Bills & three-way match'],
                'purchase.payments' => ['label' => 'Vendor payments'],
                'purchase.advances' => ['label' => 'Vendor advances'],
                'purchase.returns' => ['label' => 'Purchase returns'],
                'purchase.landed_costs' => ['label' => 'Landed costs'],
                'purchase.approvals' => ['label' => 'Purchase approvals'],
            ],
        ],

        'production' => [
            'label' => 'Production',
            'features' => [
                'production.bom' => ['label' => 'Bills of materials'],
                'production.work_center' => ['label' => 'Work centers & machines', 'covers' => ['production.machine']],
                'production.routing' => ['label' => 'Routings'],
                'production.order' => ['label' => 'Production orders'],
                'production.planning' => ['label' => 'Planning & scheduling', 'covers' => ['production.schedule']],
                'production.mes' => ['label' => 'Shop floor (MES)'],
                'production.quality' => ['label' => 'Quality control'],
                'production.cost_adjustment' => ['label' => 'Cost adjustments'],
                'production.intelligence' => ['label' => 'Production intelligence'],
            ],
        ],

        'accounting' => [
            'label' => 'Accounting',
            'features' => [
                'accounting.chart_of_accounts' => ['label' => 'Chart of accounts', 'covers' => ['accounting.ledger_groups']],
                'accounting.journals' => ['label' => 'Manual journals'],
                'accounting.vouchers' => ['label' => 'Payment, receipt & contra vouchers'],
                'accounting.bank_reconciliation' => ['label' => 'Bank reconciliation'],
                'accounting.budgets' => ['label' => 'Budgeting'],
                'accounting.cost_centers' => ['label' => 'Cost centers'],
                'accounting.exchange_rates' => ['label' => 'Multi-currency'],
                'accounting.gst_returns' => ['label' => 'GST returns'],
                'accounting.periods' => ['label' => 'Period & year-end close', 'covers' => ['accounting.fiscal_years']],
                'accounting.approvals' => ['label' => 'Accounting approvals'],
                'accounting.reports' => ['label' => 'Financial reports'],
                'fixed_assets' => ['label' => 'Fixed asset management'],
            ],
        ],

    ],

];
