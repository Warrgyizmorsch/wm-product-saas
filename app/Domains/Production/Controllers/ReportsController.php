<?php

namespace App\Domains\Production\Controllers;

use App\Http\Controllers\Controller;
use App\Domains\Production\Services\ReportingService;
use App\Domains\Production\Models\Machine;
use App\Domains\Production\Models\ProductionOrder;
use App\Domains\Production\Models\WorkCenter;
use App\Domains\Inventory\Models\Product;
use App\Domains\Production\Exports\ReportExport;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Maatwebsite\Excel\Facades\Excel;
use Barryvdh\DomPDF\Facade\Pdf;

class ReportsController extends Controller
{
    private const PDF_MAX_ROWS = 1000;

    private const REPORT_TITLES = [
        'machine'              => 'Machine Performance & OEE Report',
        'work-center'          => 'Work Center Performance & OEE Report',
        'downtime'             => 'Downtime Breakdown & Events Report',
        'production-orders'    => 'Production Order Summary & Output Report',
        'material-consumption' => 'Material Consumption & Variance Report',
        'cost-variance'        => 'Production Cost & Variance Report',
        'order-detail'         => 'Production Order Detail Report',
        'daily-production'     => 'Daily Production Report',
        'sales-order-tracking' => 'Sales Order Tracking Report (Order-to-Delivery Pipeline)',
    ];

    public function __construct(
        private readonly ReportingService $reportService
    ) {}

    public function index(Request $request)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.intelligence.view'), 403);
        $tenantId = require_tenant_id();
        $machines = Machine::where('tenant_id', $tenantId)->get();
        $workCenters = WorkCenter::where('tenant_id', $tenantId)->get();
        $products = Product::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereIn('type', ['finished_good', 'finished_goods', 'semi_finished', 'semi_finished_goods'])
            ->orderBy('name')
            ->get();
        $materials = Product::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereIn('type', ['raw_material', 'raw_materials', 'consumable', 'consumables', 'semi_finished', 'semi_finished_goods'])
            ->orderBy('name')
            ->get();
        $orders = ProductionOrder::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->orderBy('order_number', 'desc')
            ->take(100)
            ->get(['id', 'order_number']);
        $customers = \App\Domains\CRM\Models\Customer::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->orderBy('name')
            ->get(['id', 'name']);
        $statuses = ProductionOrder::STATUSES;

        return view('modules.production.intelligence.reports', compact('machines', 'workCenters', 'products', 'materials', 'orders', 'customers', 'statuses'));
    }

    public function show(Request $request, string $type)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.intelligence.view'), 403);
        abort_unless(isset(self::REPORT_TITLES[$type]), 404);

        $tenantId = require_tenant_id();
        $filters  = $this->extractFilters($request);

        // order-detail requires a specific order_id — redirect back if missing
        if ($type === 'order-detail' && empty($filters['order_id'])) {
            return redirect()->route('production.intelligence.reports.index')
                ->with('error', 'Please select a Production Order to generate the Order Detail report.');
        }

        $displayTitle = self::REPORT_TITLES[$type];
        $reportData   = $this->resolveReportData($type, $tenantId, $filters);
        $print        = $request->has('print');

        // Preload filter dropdowns and active filter labels cleanly in controller (no DB queries in Blade)
        $filterOptions = [];
        $activeScopeLabels = [];
        if ($type === 'daily-production') {
            $filterOptions = [
                'workCenters' => WorkCenter::where('tenant_id', $tenantId)->orderBy('name')->get(['id', 'name']),
                'machines'    => Machine::where('tenant_id', $tenantId)->orderBy('name')->get(['id', 'name']),
                'orders'      => ProductionOrder::withoutGlobalScopes()->where('tenant_id', $tenantId)->orderBy('order_number', 'desc')->take(100)->get(['id', 'order_number']),
            ];
            if (!empty($filters['work_center_id'])) {
                $activeScopeLabels['work_center'] = $filterOptions['workCenters']->firstWhere('id', (int) $filters['work_center_id'])?->name ?? ('ID #' . $filters['work_center_id']);
            }
            if (!empty($filters['machine_id'])) {
                $activeScopeLabels['machine'] = $filterOptions['machines']->firstWhere('id', (int) $filters['machine_id'])?->name ?? ('ID #' . $filters['machine_id']);
            }
            if (!empty($filters['order_id'])) {
                $activeScopeLabels['order'] = $filterOptions['orders']->firstWhere('id', (int) $filters['order_id'])?->order_number
                    ?? ProductionOrder::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('id', (int) $filters['order_id'])->value('order_number')
                    ?? ('ID #' . $filters['order_id']);
            }
        }

        return view('modules.production.intelligence.reports-detail', compact(
            'reportData', 'type', 'print', 'displayTitle', 'filterOptions', 'activeScopeLabels'
        ));
    }

    public function export(Request $request, string $type)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.intelligence.view'), 403);
        abort_unless(isset(self::REPORT_TITLES[$type]), 404);

        $tenantId = require_tenant_id();
        $filters  = $this->extractFilters($request);

        // order-detail CSV export
        if ($type === 'order-detail') {
            if (empty($filters['order_id'])) {
                abort(400, 'order_id is required for order-detail export.');
            }
            $reportData = $this->reportService->generateOrderDetailReport($tenantId, (int) $filters['order_id']);
            return $this->exportOrderDetail($reportData);
        }

        $reportData = $this->resolveReportData($type, $tenantId, $filters);

        $filename = "report_{$type}_" . now()->format('Ymd_His') . ".csv";

        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ];

        $callback = function() use ($type, $reportData) {
            $file = fopen('php://output', 'w');

            if ($type === 'machine') {
                fputcsv($file, ['Machine Name', 'Code', 'OEE (%)', 'Availability (%)', 'Performance (%)', 'Quality (%)', 'Total Produced', 'Good Quantity', 'Downtime (min)']);
                foreach ($reportData['data'] as $row) {
                    fputcsv($file, [
                        $row['name'],
                        $row['code'],
                        $row['oee'],
                        $row['availability'],
                        $row['performance'],
                        $row['quality'],
                        $row['total_produced'],
                        $row['good_quantity'],
                        $row['downtime_minutes'],
                    ]);
                }
            } elseif ($type === 'work-center') {
                fputcsv($file, ['Work Center Name', 'Code', 'OEE (%)', 'Availability (%)', 'Performance (%)', 'Quality (%)']);
                foreach ($reportData['data'] as $row) {
                    fputcsv($file, [
                        $row['name'],
                        $row['code'],
                        $row['oee'],
                        $row['availability'],
                        $row['performance'],
                        $row['quality'],
                    ]);
                }
            } elseif ($type === 'downtime') {
                fputcsv($file, ['Machine', 'Reason', 'Category', 'Start Time', 'End Time', 'Duration (min)', 'Status']);
                foreach ($reportData['downtimes'] as $row) {
                    fputcsv($file, [
                        $row->machine->name ?? 'Unknown',
                        $row->reason,
                        $row->category,
                        $row->start_time->toDateTimeString(),
                        $row->end_time ? $row->end_time->toDateTimeString() : 'N/A',
                        $row->duration_minutes,
                        ucfirst($row->status),
                    ]);
                }
            } elseif ($type === 'production-orders') {
                fputcsv($file, [
                    'Order Number', 'Product SKU', 'Product Name', 'UOM', 'Status',
                    'Planned Qty', 'Produced Qty', 'Scrapped Qty', 'Rejected Qty',
                    'Completion (%)', 'Yield (%)', 'Start Date', 'End Date'
                ]);
                foreach ($reportData['data'] as $row) {
                    fputcsv($file, [
                        $row['order_number'],
                        $row['product_sku'],
                        $row['product_name'],
                        $row['uom'],
                        ucfirst($row['status']),
                        $this->fmtNum((float) $row['planned_qty']),
                        $this->fmtNum((float) $row['produced_qty']),
                        $this->fmtNum((float) $row['scrapped_qty']),
                        $this->fmtNum((float) $row['rejected_qty']),
                        $row['completion_pct'] . '%',
                        $row['yield_pct'] . '%',
                        $row['start_date'],
                        $row['end_date'],
                    ]);
                }
            } elseif ($type === 'material-consumption') {
                fputcsv($file, [
                    'Order Number', 'Finished Good', 'Consuming Operation', 'Work Center', 'Component SKU', 'Component Name', 'UOM',
                    'Planned Qty', 'Issued Qty', 'Consumed Qty', 'Floor Stock WIP', 'Consumption (%)',
                    'Unit Cost (' . active_currency() . ')', 'Planned Cost (' . active_currency() . ')', 'Consumed Cost (' . active_currency() . ')', 'Issued Cost (' . active_currency() . ')', 'Variance Cost (' . active_currency() . ')'
                ]);
                foreach ($reportData['data'] as $row) {
                    fputcsv($file, [
                        $row['order_number'],
                        $row['finished_good'],
                        $row['operation_name'] ?? 'Intake',
                        $row['work_center'] ?? '',
                        $row['material_sku'],
                        $row['material_name'],
                        $row['uom'],
                        $this->fmtNum((float) $row['planned_qty']),
                        $this->fmtNum((float) $row['issued_qty']),
                        $this->fmtNum((float) ($row['consumed_qty'] ?? 0)),
                        $this->fmtNum((float) ($row['floor_balance'] ?? 0)),
                        ($row['consumption_pct'] ?? 0) . '%',
                        $this->fmtMoney((float) $row['unit_cost']),
                        $this->fmtMoney((float) $row['planned_cost']),
                        $this->fmtMoney((float) ($row['consumed_cost'] ?? 0)),
                        $this->fmtMoney((float) $row['issued_cost']),
                        $this->fmtMoney((float) $row['variance_cost']),
                    ]);
                }
            } elseif ($type === 'cost-variance') {
                fputcsv($file, [
                    'Order Number', 'Product SKU', 'Product Name', 'Status',
                    'Planned Cost (' . active_currency() . ')', 'Actual Material Cost (' . active_currency() . ')', 'Actual Labor Cost (' . active_currency() . ')', 'Actual Machine Cost (' . active_currency() . ')',
                    'Actual Subcontract Cost (' . active_currency() . ')', 'Actual Overhead Cost (' . active_currency() . ')', 'Adjustments (' . active_currency() . ')', 'Actual Total Cost (' . active_currency() . ')', 'Variance Amount (' . active_currency() . ')', 'Variance (%)'
                ]);
                foreach ($reportData['data'] as $row) {
                    fputcsv($file, [
                        $row['order_number'],
                        $row['product_sku'],
                        $row['product_name'],
                        ucfirst($row['status']),
                        $this->fmtMoney((float) $row['planned_cost']),
                        $this->fmtMoney((float) $row['actual_material_cost']),
                        $this->fmtMoney((float) $row['actual_labor_cost']),
                        $this->fmtMoney((float) $row['actual_machine_cost']),
                        $this->fmtMoney((float) ($row['actual_subcontract_cost'] ?? 0)),
                        $this->fmtMoney((float) $row['actual_overhead_cost']),
                        $this->fmtMoney((float) $row['adjustments']),
                        $this->fmtMoney((float) $row['actual_total_cost']),
                        $this->fmtMoney((float) $row['variance_amount']),
                        $row['variance_pct'] . '%',
                    ]);
                }
            } elseif ($type === 'sales-order-tracking') {
                fputcsv($file, [
                    'SR No', 'Sales Person', 'Sale Order No', 'Sale Order Date', 'Customer Name',
                    'Product Description', 'Product SKU', 'SO Qty', 'Customer Delivery Date', 'Status', 'Approval Date',
                    'MO No', 'MO Date', 'Requisition No', 'Indent No', 'Indent Date',
                    'PO No', 'Supplier Name', 'PO Date', 'MO Done Qty', 'MO Done Date',
                    'MO Pending Qty', 'Delivered Qty', 'Delivered Date', 'Pending Qty'
                ]);
                foreach ($reportData['data'] as $row) {
                    fputcsv($file, [
                        $row['sr_no'],
                        $row['sales_person'],
                        $row['sales_order_no'],
                        $row['sales_order_date'],
                        $row['customer_name'],
                        $row['product_name'],
                        $row['product_sku'],
                        $row['so_qty'],
                        $row['customer_delivery_date'],
                        $row['status'],
                        $row['approval_date'],
                        $row['mo_no'],
                        $row['mo_date'],
                        $row['requisition_no'],
                        $row['indent_no'],
                        $row['indent_date'],
                        $row['po_no'],
                        $row['supplier_name'],
                        $row['po_date'],
                        $row['mo_done_qty'],
                        $row['mo_done_date'],
                        $row['mo_pending_qty'],
                        $row['delivered_qty'],
                        $row['delivered_date'],
                        $row['pending_qty'],
                    ]);
                }
            } elseif ($type === 'daily-production') {
                fputcsv($file, [
                    'Date', 'Time', 'Order Number', 'Output Type', 'Stage Role', 'Product SKU', 'Product Name', 'UOM',
                    'Operation Stage', 'Work Center', 'Machine', 'Batch',
                    'Processed Qty', 'Rejected Qty', 'Scrapped Qty', 'Stage Yield (%)',
                    'Run Time (min)', 'Run Time (hrs)', 'Setup Time (min)', 'Operator', 'Remarks'
                ]);
                foreach ($reportData['detailed_logs'] as $row) {
                    fputcsv($file, [
                        $row['date'],
                        $row['time'],
                        $row['order_number'],
                        $row['output_type_label'] ?? strtoupper($row['output_type'] ?? 'FG'),
                        $row['stage_role'] ?? 'Process Stage',
                        $row['product_sku'],
                        $row['product_name'],
                        $row['uom'],
                        $row['operation_name'],
                        $row['work_center'],
                        $row['machine'],
                        $row['batch_number'],
                        $this->fmtNum((float) $row['good_qty']),
                        $this->fmtNum((float) $row['rejected_qty']),
                        $this->fmtNum((float) $row['scrapped_qty']),
                        $row['yield_pct'] . '%',
                        $row['run_minutes'],
                        $row['run_hours'],
                        $row['setup_minutes'],
                        $row['operator'],
                        $row['remarks'],
                    ]);
                }

                // Section: Operational Scrap Log Entries
                if (!empty($reportData['scraps'])) {
                    fputcsv($file, []);
                    fputcsv($file, ['=== OPERATIONAL SCRAP LOG ENTRIES ===']);
                    fputcsv($file, ['Date / Time', 'Order Number', 'Product', 'SKU', 'Operation', 'Work Center', 'Quantity', 'UOM', 'Measurement Type', 'Dimensions', 'Pieces', 'Reason', 'Warehouse', 'Storage Location', 'Operator', 'Stock Posted']);
                    foreach ($reportData['scraps'] as $s) {
                        fputcsv($file, [
                            $s['recorded_at'],
                            $s['order_number'],
                            $s['product_name'],
                            $s['product_sku'],
                            $s['operation'],
                            $s['work_center'],
                            $this->fmtNum((float) $s['quantity']),
                            $s['uom'],
                            $s['measurement_type'],
                            $s['dimensions'],
                            $s['pieces'],
                            $s['reason'],
                            $s['warehouse'],
                            $s['storage_location'],
                            $s['operator'],
                            $s['stock_posted'] ? 'Yes' : 'No',
                        ]);
                    }
                }

                // Section: Reusable Offcut Remnants
                if (!empty($reportData['offcuts'])) {
                    fputcsv($file, []);
                    fputcsv($file, ['=== REUSABLE OFFCUT REMNANTS ===']);
                    fputcsv($file, ['Remnant Code', 'Source Order', 'Product', 'SKU', 'Type', 'Dimensions', 'Available for Reuse', 'Warehouse', 'Location', 'Valuation (' . active_currency() . ')', 'Status', 'Recorded At']);
                    foreach ($reportData['offcuts'] as $r) {
                        fputcsv($file, [
                            $r['remnant_code'],
                            $r['order_number'],
                            $r['product_name'],
                            $r['product_sku'],
                            $r['measurement_type'],
                            $r['dimensions'],
                            $r['available_display'],
                            $r['warehouse'],
                            $r['location'],
                            $this->fmtMoney((float) $r['valuation']),
                            $r['status'],
                            $r['created_at'],
                        ]);
                    }
                }
            }
            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Export the Order Detail report as a multi-section CSV.
     */
    private function exportOrderDetail(array $data): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $order    = $data['order'];
        $filename = 'order_detail_' . ($order['order_number'] ?? 'unknown') . '_' . now()->format('Ymd_His') . '.csv';
        $headers  = [
            'Content-Type'        => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ];

        $callback = function () use ($data, $order) {
            $f = fopen('php://output', 'w');

            // Section 1: Order Header
            fputcsv($f, ['=== ORDER SUMMARY ===']);
            fputcsv($f, ['Order Number', 'Product', 'SKU', 'Status', 'Planned Qty', 'Produced Qty', 'Scrapped Qty', 'Rejected Qty', 'Completion %', 'Yield %', 'Start Date', 'End Date']);
            fputcsv($f, [
                $order['order_number'], $order['product_name'], $order['product_sku'],
                ucfirst(str_replace('_', ' ', $order['status'])),
                $this->fmtNum((float) $order['planned_qty']), $this->fmtNum((float) $order['produced_qty']),
                $this->fmtNum((float) $order['scrapped_qty']), $this->fmtNum((float) $order['rejected_qty']),
                $order['completion_pct'] . '%', $order['yield_pct'] . '%',
                $order['start_date'], $order['end_date'],
            ]);

            // Section 1B: Cost Estimation vs Actual Cost Breakdown
            if (!empty($data['cost_estimation'])) {
                $ce = $data['cost_estimation'];
                fputcsv($f, []);
                fputcsv($f, ['=== COST ESTIMATION VS ACTUAL BREAKDOWN ===']);
                fputcsv($f, ['Cost Element', 'Estimated (Planned) (' . active_currency() . ')', 'Actual Incurred (' . active_currency() . ')', 'Variance (' . active_currency() . ')', 'Status']);
                fputcsv($f, ['Direct Materials', $this->fmtMoney((float) ($ce['estimated']['material_cost'] ?? 0)), $this->fmtMoney((float) ($ce['actual']['material_cost'] ?? 0)), $this->fmtMoney((float) ($ce['variance']['material'] ?? 0)), ($ce['variance']['material'] ?? 0) > 0 ? 'Unfavorable' : 'Favorable']);
                fputcsv($f, ['Direct Labor', $this->fmtMoney((float) ($ce['estimated']['labor_cost'] ?? 0)), $this->fmtMoney((float) ($ce['actual']['labor_cost'] ?? 0)), $this->fmtMoney((float) ($ce['variance']['labor'] ?? 0)), ($ce['variance']['labor'] ?? 0) > 0 ? 'Unfavorable' : 'Favorable']);
                fputcsv($f, ['Machine / Equipment', $this->fmtMoney((float) ($ce['estimated']['machine_cost'] ?? 0)), $this->fmtMoney((float) ($ce['actual']['machine_cost'] ?? 0)), $this->fmtMoney((float) ($ce['variance']['machine'] ?? 0)), ($ce['variance']['machine'] ?? 0) > 0 ? 'Unfavorable' : 'Favorable']);
                fputcsv($f, ['Subcontracting / Job Work', $this->fmtMoney((float) ($ce['estimated']['subcontract_cost'] ?? 0)), $this->fmtMoney((float) ($ce['actual']['subcontract_cost'] ?? 0)), $this->fmtMoney((float) ($ce['variance']['subcontract'] ?? 0)), ($ce['variance']['subcontract'] ?? 0) > 0 ? 'Unfavorable' : 'Favorable']);
                fputcsv($f, ['Factory Overhead', $this->fmtMoney((float) ($ce['estimated']['overhead_cost'] ?? 0)), $this->fmtMoney((float) ($ce['actual']['overhead_cost'] ?? 0)), $this->fmtMoney((float) ($ce['variance']['overhead'] ?? 0)), ($ce['variance']['overhead'] ?? 0) > 0 ? 'Unfavorable' : 'Favorable']);
                if (abs((float) ($ce['actual']['other_cost'] ?? 0)) > 0) {
                    fputcsv($f, ['Other Cost Adjustments', $this->fmtMoney(0), $this->fmtMoney((float) $ce['actual']['other_cost']), $this->fmtMoney((float) $ce['actual']['other_cost']), 'Unfavorable']);
                }
                fputcsv($f, ['Total Production Cost', $this->fmtMoney((float) ($ce['estimated']['total_cost'] ?? 0)), $this->fmtMoney((float) ($ce['actual']['total_cost'] ?? 0)), $this->fmtMoney((float) ($ce['net_variance'] ?? 0)), $ce['variance_status'] ?? '']);
            }

            // Section 2: Operations
            fputcsv($f, []);
            fputcsv($f, ['=== OPERATION STAGES ===']);
            fputcsv($f, ['Seq', 'Operation', 'Work Center', 'Machine', 'Status', 'Produced', 'Rejected', 'Scrapped', 'Setup Plan (min)', 'Setup Act (min)', 'Process Plan (min)', 'Process Act (min)', 'Efficiency %', 'Started At', 'Ended At']);
            foreach ($data['operations'] as $op) {
                fputcsv($f, [
                    $op['sequence'], $op['name'], $op['work_center'], $op['machine'],
                    ucfirst($op['status']), $this->fmtNum((float) $op['qty_produced']), $this->fmtNum((float) $op['qty_rejected']), $this->fmtNum((float) $op['qty_scrapped']),
                    $op['setup_planned'], $op['setup_actual'], $op['process_planned'], $op['process_actual'],
                    $op['efficiency_pct'] !== null ? $op['efficiency_pct'] . '%' : '—',
                    $op['actual_start'] ?? '—', $op['actual_end'] ?? '—',
                ]);
            }

            // Section 3: Materials
            fputcsv($f, []);
            fputcsv($f, ['=== MATERIAL CONSUMPTION & OPERATION ALLOCATION ===']);
            fputcsv($f, ['Material', 'SKU', 'Consuming Operation', 'Work Center', 'UOM', 'Planned Qty', 'Issued Qty', 'Consumed Qty', 'Floor Stock WIP', 'Consumption %', 'Unit Cost (' . active_currency() . ')', 'Planned Cost (' . active_currency() . ')', 'Consumed Cost (' . active_currency() . ')', 'Variance Cost (' . active_currency() . ')']);
            foreach ($data['materials'] as $mat) {
                fputcsv($f, [
                    $mat['material_name'],
                    $mat['material_sku'],
                    $mat['operation_name'] ?? 'Intake',
                    $mat['work_center'] ?? '',
                    $mat['uom'],
                    $this->fmtNum((float) $mat['planned_qty']),
                    $this->fmtNum((float) $mat['issued_qty']),
                    $this->fmtNum((float) ($mat['consumed_qty'] ?? 0)),
                    $this->fmtNum((float) ($mat['floor_balance'] ?? 0)),
                    ($mat['consumption_pct'] ?? 0) . '%',
                    $this->fmtMoney((float) $mat['unit_cost']),
                    $this->fmtMoney((float) $mat['planned_cost']),
                    $this->fmtMoney((float) ($mat['consumed_cost'] ?? 0)),
                    $this->fmtMoney((float) $mat['variance_cost']),
                ]);
            }

            // Section 4: Scrap Events
            fputcsv($f, []);
            fputcsv($f, ['=== SCRAP EVENTS ===']);
            fputcsv($f, ['Product', 'SKU', 'Operation', 'Quantity', 'Measurement Type', 'Dimensions / Length (mm)', 'Pieces', 'Reason', 'Recorded At', 'Stock Posted']);
            foreach ($data['scrap_events'] as $s) {
                $dim = match($s['measurement_type'] ?? '') {
                    'linear' => !empty($s['length']) ? $s['length'] . ' mm' : '',
                    'sheet'  => !empty($s['length']) ? $s['length'] . 'x' . $s['width'] . ' mm' : '',
                    'weight' => !empty($s['weight']) ? $s['weight'] . ' ' . ($s['weight_unit'] ?? 'kg') : '',
                    default  => '',
                };
                fputcsv($f, [
                    $s['product'], $s['product_sku'], $s['operation'],
                    $this->fmtNum((float) $s['quantity']), $s['measurement_type'] ?? 'direct',
                    $dim, $s['pieces'] ?? 1,
                    $s['reason'], $s['recorded_at'],
                    $s['stock_posted'] ? 'Yes' : 'No',
                ]);
            }

            // Section 5: Reusable Offcuts & Remnants
            fputcsv($f, []);
            fputcsv($f, ['=== REUSABLE OFFCUTS & REMNANTS ===']);
            fputcsv($f, ['Remnant Code', 'Product', 'SKU', 'Type', 'Dimensions', 'Available for Reuse', 'Warehouse', 'Location', 'Valuation (' . active_currency() . ')', 'Status', 'Recorded At']);
            foreach ($data['remnants'] ?? [] as $rem) {
                fputcsv($f, [
                    $rem['remnant_code'], $rem['product_name'], $rem['product_sku'],
                    $rem['measurement_type'], $rem['dimensions'], $rem['available_display'],
                    $rem['warehouse'], $rem['location'],
                    $this->fmtMoney((float) $rem['valuation']),
                    $rem['status'], $rem['created_at'],
                ]);
            }

            fclose($f);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Export as Excel (.xlsx) — multi-sheet for order-detail, single-sheet for all others.
     */
    public function exportExcel(Request $request, string $type)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.intelligence.view'), 403);
        abort_unless(isset(self::REPORT_TITLES[$type]), 404);

        $tenantId = require_tenant_id();
        $filters  = $this->extractFilters($request);

        $reportData = $this->resolveReportData($type, $tenantId, $filters);
        $filename   = "report_{$type}_" . now()->format('Ymd_His') . '.xlsx';

        return Excel::download(new ReportExport($type, $reportData), $filename);
    }

    /**
     * Export as PDF using dompdf — uses a dedicated print-clean blade view.
     */
    public function exportPdf(Request $request, string $type)
    {
        abort_unless(auth()->user() && auth()->user()->hasProductionPermission('production.intelligence.view'), 403);
        abort_unless(isset(self::REPORT_TITLES[$type]), 404);

        $tenantId = require_tenant_id();
        $filters  = $this->extractFilters($request);

        $reportData   = $this->resolveReportData($type, $tenantId, $filters);
        $displayTitle = self::REPORT_TITLES[$type];
        $filename     = "report_{$type}_" . now()->format('Ymd_His') . '.pdf';

        // DomPDF materializes DOM/CSS frames in PHP memory; cap detail rows so large datasets cannot OOM.
        $pdfTruncated = null;
        $listKey = match ($type) {
            'downtime'         => 'downtimes',
            'daily-production' => 'detailed_logs',
            default            => 'data',
        };
        if (isset($reportData[$listKey])) {
            $rows = $reportData[$listKey];
            $total = is_countable($rows) ? count($rows) : 0;
            if ($total > self::PDF_MAX_ROWS) {
                $reportData[$listKey] = $rows instanceof \Illuminate\Support\Collection
                    ? $rows->take(self::PDF_MAX_ROWS)
                    : array_slice($rows, 0, self::PDF_MAX_ROWS);
                $pdfTruncated = ['shown' => self::PDF_MAX_ROWS, 'total' => $total];
            }
        }

        $pdf = Pdf::loadView('modules.production.intelligence.reports-pdf', compact('reportData', 'type', 'displayTitle', 'pdfTruncated'))
            ->setPaper('a4', 'landscape')
            ->setOption(['dpi' => 150, 'defaultFont' => 'sans-serif']);

        return $pdf->download($filename);
    }

    private function extractFilters(Request $request): array
    {
        return $request->only([
            'date_start', 'date_end', 'machine_id', 'work_center_id',
            'product_id', 'order_id', 'order_number', 'status', 'material_id', 'customer_id',
        ]);
    }

    private function fmtMoney(float $baseAmount): string
    {
        return $this->fmtNum((float) convert_from_base($baseAmount));
    }

    private function fmtNum(float $val): string
    {
        $formatted = number_format($val, 4, '.', '');
        $trimmed = rtrim(rtrim($formatted, '0'), '.');
        return $trimmed === '-0' || $trimmed === '' ? '0' : $trimmed;
    }

    /**
     * Shared helper — resolves report data for any type/filters combo.
     * Eliminates the duplicated match() blocks across export methods.
     */
    private function resolveReportData(string $type, int $tenantId, array $filters): array
    {
        if ($type === 'order-detail') {
            abort_if(empty($filters['order_id']), 400, 'order_id is required for order-detail export.');
            return $this->reportService->generateOrderDetailReport($tenantId, (int) $filters['order_id']);
        }

        return match ($type) {
            'machine'              => $this->reportService->generateMachineReport($tenantId, $filters),
            'work-center'          => $this->reportService->generateWorkCenterReport($tenantId, $filters),
            'downtime'             => $this->reportService->generateDowntimeReport($tenantId, $filters),
            'production-orders'    => $this->reportService->generateProductionOrderReport($tenantId, $filters),
            'material-consumption' => $this->reportService->generateMaterialConsumptionReport($tenantId, $filters),
            'cost-variance'        => $this->reportService->generateCostVarianceReport($tenantId, $filters),
            'daily-production'     => $this->reportService->generateDailyProductionReport($tenantId, $filters),
            'sales-order-tracking' => $this->reportService->generateSalesOrderTrackingReport($tenantId, $filters),
            default                => abort(404),
        };
    }
}
