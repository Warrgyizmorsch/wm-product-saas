<?php

namespace App\Domains\QC\Controllers;

use App\Domains\Inventory\Models\Product;
use App\Domains\Production\Models\Machine;
use App\Domains\Production\Models\ProductionShift;
use App\Domains\QC\Models\QcLogRow;
use App\Domains\QC\Models\QcParameter;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class QcReportController extends Controller
{
    public function index(Request $request): View|StreamedResponse
    {
        $user = auth()->user();
        abort_unless(
            $user && (
                $user->hasProductionPermission('production.intelligence.view')
                || $user->hasProductionPermission('production.mes.execute')
                || $user->hasProductionPermission('production.order.create')
                || $user->hasProductionPermission('production.order.update')
                || $user->hasProductionPermission('production.machine.manage')
            ),
            403
        );

        $tenantId = require_tenant_id();

        $rows = QcLogRow::query()
            ->where('tenant_id', $tenantId)
            ->whereHas('log', function ($q) use ($request) {
                $q->whereNull('deleted_at')
                    ->when($request->filled('test_date'), fn ($l) => $l->whereDate('test_date', $request->test_date))
                    ->when($request->filled('from_date'), fn ($l) => $l->whereDate('test_date', '>=', $request->from_date))
                    ->when($request->filled('to_date'), fn ($l) => $l->whereDate('test_date', '<=', $request->to_date))
                    ->when($request->filled('entry_mode'), fn ($l) => $l->where('entry_mode', $request->entry_mode))
                    ->when($request->filled('batch_number'), fn ($l) => $l->where('batch_number', 'like', '%' . trim((string) $request->batch_number) . '%'))
                    ->when($request->filled('plant_id'), fn ($l) => $l->where('plant_id', (int) $request->plant_id))
                    ->when($request->filled('product_id'), function ($l) use ($request) {
                        $pid = (int) $request->product_id;
                        $l->where(function ($sub) use ($pid) {
                            $sub->where('product_id', $pid)
                                ->orWhereHas('product', fn ($p) => $p->where('parent_id', $pid));
                        });
                    });
            })
            ->when($request->filled('shift_id'), fn ($q) => $q->where('shift_id', (int) $request->shift_id))
            ->with([
                'log.product:id,name,sku',
                'log.plant:id,name,code',
                'shift:id,name',
                'values',
            ])
            ->orderByDesc('id')
            ->get()
            ->sortByDesc(fn ($r) => ($r->log?->test_date?->format('Y-m-d') ?? '0000-00-00') . '_' . str_pad((string) $r->log_id, 8, '0', STR_PAD_LEFT) . '_' . str_pad((string) (9999 - $r->row_order), 4, '0', STR_PAD_LEFT))
            ->values();

        // Determine union of all parameters checked across matched rows (ordered by sort_order, id)
        $usedParamIds = $rows
            ->flatMap(fn ($r) => $r->values->pluck('qc_parameter_id'))
            ->unique()
            ->values();

        $columns = QcParameter::withTrashed()
            ->where('tenant_id', $tenantId)
            ->when($usedParamIds->isNotEmpty(), fn ($q) => $q->whereIn('id', $usedParamIds), fn ($q) => $q->whereRaw('1 = 0'))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        if ($request->query('export') === 'csv') {
            $filename = 'qc-report-' . now()->format('Ymd-His') . '.csv';

            return response()->streamDownload(function () use ($rows, $columns): void {
                $out = fopen('php://output', 'w');
                $headers = ['Date', 'Source', 'Batch #', 'Product', 'Plant', 'Mode', 'Time / Shift'];
                foreach ($columns as $col) {
                    $headers[] = $col->name . ' (' . $col->rangeLabel() . ')';
                }
                $headers[] = 'Row Remarks';
                fputcsv($out, $headers);

                foreach ($rows as $row) {
                    $log = $row->log;
                    $valsByParam = $row->values->keyBy('qc_parameter_id');
                    $line = [
                        $log?->test_date?->format('Y-m-d') ?? '',
                        $log?->source_type === 'batch' ? 'Batch' : 'In-Production',
                        $log?->batch_number ?? '',
                        $log?->product?->name ?? '',
                        $log?->plant?->name ?? '',
                        ucfirst((string) ($log?->entry_mode ?? '')),
                        $row->shift?->name ?? $row->slot_label,
                    ];

                    foreach ($columns as $col) {
                        $cell = $valsByParam->get($col->id);
                        if (! $cell) {
                            $line[] = '';
                        } else {
                            $passed = $cell->is_passed ?? $col->evaluateValue($cell->value);
                            $tag = $passed === true ? 'PASS' : ($passed === false ? 'FAIL' : '');
                            $line[] = $cell->value . ($tag ? " [{$tag}]" : '');
                        }
                    }

                    $line[] = $row->remarks ?? '';
                    fputcsv($out, $line);
                }

                fclose($out);
            }, $filename, ['Content-Type' => 'text/csv']);
        }

        $totalChecks = 0;
        $passedChecks = 0;
        $failedChecks = 0;
        $columnsById = $columns->keyBy('id');

        foreach ($rows as $row) {
            foreach ($row->values as $val) {
                $param = $columnsById->get($val->qc_parameter_id);
                $passed = $val->is_passed ?? ($param ? $param->evaluateValue($val->value) : null);
                if ($passed === true) {
                    $totalChecks++;
                    $passedChecks++;
                } elseif ($passed === false) {
                    $totalChecks++;
                    $failedChecks++;
                }
            }
        }

        $shifts = ProductionShift::where('tenant_id', $tenantId)->orderBy('name')->get(['id', 'name']);
        $plants = Machine::where('tenant_id', $tenantId)->orderBy('name')->get(['id', 'name', 'code']);
        $products = Product::where('tenant_id', $tenantId)
            ->whereNull('parent_id')
            ->whereIn('type', ['finished_good', 'semi_finished'])
            ->orderBy('name')
            ->get(['id', 'name']);

        return view('modules.qc.reports.index', compact(
            'rows',
            'columns',
            'columnsById',
            'totalChecks',
            'passedChecks',
            'failedChecks',
            'shifts',
            'plants',
            'products'
        ));
    }
}
