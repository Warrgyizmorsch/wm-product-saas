<?php

namespace App\Domains\QC\Controllers;

use App\Domains\Inventory\Models\Product;
use App\Domains\Production\Models\Machine;
use App\Domains\Production\Models\PlantProductionEntry;
use App\Domains\Production\Models\ProductionShift;
use App\Domains\QC\Models\QcLog;
use App\Domains\QC\Models\QcLogRow;
use App\Domains\QC\Models\QcLogValue;
use App\Domains\QC\Models\QcParameter;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class QcLogController extends Controller
{
    private function authorizeQc(): void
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
    }

    public function index(Request $request): View
    {
        $this->authorizeQc();

        $tenantId = require_tenant_id();

        $logs = QcLog::where('tenant_id', $tenantId)
            ->with(['product:id,name,sku', 'plant:id,name,code', 'rows.values'])
            ->when($request->filled('entry_mode'), fn ($q) => $q->where('entry_mode', $request->entry_mode))
            ->when($request->filled('batch_number'), fn ($q) => $q->where('batch_number', 'like', '%' . trim((string) $request->batch_number) . '%'))
            ->when($request->filled('from_date'), fn ($q) => $q->whereDate('test_date', '>=', $request->from_date))
            ->when($request->filled('to_date'), fn ($q) => $q->whereDate('test_date', '<=', $request->to_date))
            ->orderByDesc('test_date')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        $parametersMap = QcParameter::where('tenant_id', $tenantId)->get()->keyBy('id');

        return view('modules.qc.logs.index', compact('logs', 'parametersMap'));
    }

    public function create(Request $request): View
    {
        $this->authorizeQc();

        $tenantId = require_tenant_id();

        $parameters = QcParameter::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'name', 'type', 'unit']);

        $batches = PlantProductionEntry::where('tenant_id', $tenantId)
            ->whereNotNull('batch_number')
            ->where('batch_number', '!=', '')
            ->with(['product:id,name,sku', 'log:id,plant_id,log_date', 'log.plant:id,name,code'])
            ->orderByDesc('id')
            ->limit(150)
            ->get(['id', 'plant_production_log_id', 'product_id', 'batch_number', 'produced_qty_mt']);

        $products = Product::where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->where('item_type', 'Goods')
            ->whereIn('type', ['finished_good', 'semi_finished'])
            ->orderBy('name')
            ->get(['id', 'name', 'sku', 'parent_id', 'is_family_head']);

        $plants = Machine::where('tenant_id', $tenantId)
            ->where('status', Machine::STATUS_ACTIVE)
            ->orderBy('name')
            ->get(['id', 'name', 'code']);

        $shifts = ProductionShift::where('tenant_id', $tenantId)
            ->where('active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'start_time', 'end_time']);

        $preselectedBatchId = $request->query('entry_id');

        return view('modules.qc.logs.create', compact(
            'parameters',
            'batches',
            'products',
            'plants',
            'shifts',
            'preselectedBatchId'
        ));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeQc();

        $tenantId = require_tenant_id();

        $validated = $request->validate([
            'test_date' => 'required|date',
            'source_type' => 'required|in:batch,in_production',
            'plant_production_entry_id' => ['nullable', 'required_if:source_type,batch', Rule::exists('plant_production_entries', 'id')->where('tenant_id', $tenantId)],
            'product_id' => ['nullable', 'required_if:source_type,in_production', Rule::exists('products', 'id')->where('tenant_id', $tenantId)],
            'plant_id' => ['nullable', Rule::exists('production_machines', 'id')->where('tenant_id', $tenantId)],
            'batch_number' => 'nullable|string|max:64',
            'entry_mode' => 'required|in:hourly,shift,daily',
            'inspector_name' => 'nullable|string|max:120',
            'remarks' => 'nullable|string|max:1000',
            'parameter_ids' => 'required|array|min:1',
            'parameter_ids.*' => ['required', 'integer', Rule::exists('qc_parameters', 'id')->where('tenant_id', $tenantId)],
            'rows' => 'required|array|min:1',
            'rows.*.slot_label' => 'nullable|string|max:100',
            'rows.*.shift_id' => ['nullable', Rule::exists('production_shifts', 'id')->where('tenant_id', $tenantId)],
            'rows.*.remarks' => 'nullable|string|max:500',
            'rows.*.values' => 'nullable|array',
        ]);

        $parameterIds = collect($validated['parameter_ids'])->map(fn ($id) => (int) $id)->unique()->values();
        $parametersById = QcParameter::where('tenant_id', $tenantId)->whereIn('id', $parameterIds)->get()->keyBy('id');

        if ($parametersById->count() !== $parameterIds->count()) {
            throw ValidationException::withMessages([
                'parameter_ids' => 'One or more selected QC parameters are invalid.',
            ]);
        }

        $companyId = company_id();
        $branchId = branch_id();
        $productId = $validated['product_id'] ? (int) $validated['product_id'] : null;
        $plantId = $validated['plant_id'] ? (int) $validated['plant_id'] : null;
        $batchNumber = trim((string) ($validated['batch_number'] ?? '')) ?: null;
        $prodEntryId = null;

        if ($validated['source_type'] === QcLog::SOURCE_BATCH) {
            $prodEntry = PlantProductionEntry::where('tenant_id', $tenantId)
                ->with('log')
                ->findOrFail((int) $validated['plant_production_entry_id']);

            $prodEntryId = $prodEntry->id;
            $batchNumber = $prodEntry->batch_number;
            $productId = $prodEntry->product_id;
            $plantId = $prodEntry->log?->plant_id;
            $companyId = $prodEntry->log?->company_id ?? $companyId;
            $branchId = $prodEntry->log?->branch_id ?? $branchId;
        }

        $shiftsById = ProductionShift::where('tenant_id', $tenantId)->get()->keyBy('id');
        $entryMode = $validated['entry_mode'];

        // Validate every cell value against parameter type (strict Pass/Fail vs numeric)
        $preparedRows = [];
        foreach ($validated['rows'] as $rowIdx => $rowData) {
            $shiftId = ($entryMode === QcLog::MODE_SHIFT && ! empty($rowData['shift_id'])) ? (int) $rowData['shift_id'] : null;
            $slotLabel = trim((string) ($rowData['slot_label'] ?? ''));

            if ($entryMode === QcLog::MODE_SHIFT && $shiftId && isset($shiftsById[$shiftId])) {
                $slotLabel = $shiftsById[$shiftId]->name;
            } elseif ($entryMode === QcLog::MODE_DAILY && $slotLabel === '') {
                $slotLabel = 'End of Day';
            }

            if ($slotLabel === '') {
                throw ValidationException::withMessages([
                    "rows.{$rowIdx}.slot_label" => 'Row #' . ($rowIdx + 1) . ': Please enter a time slot or shift.',
                ]);
            }

            $rawValues = $rowData['values'] ?? [];
            $cellRows = [];
            $hasAnyValue = false;

            foreach ($parameterIds as $paramId) {
                $param = $parametersById[$paramId];
                $rawVal = isset($rawValues[$paramId]) ? trim((string) $rawValues[$paramId]) : '';

                if ($rawVal === '') {
                    continue;
                }

                $hasAnyValue = true;

                if ($param->isPassFail()) {
                    if (! in_array(strtolower($rawVal), ['pass', 'fail'], true)) {
                        throw ValidationException::withMessages([
                            "rows.{$rowIdx}.values.{$paramId}" => "Row #{$rowIdx}: '{$param->name}' only accepts Pass or Fail.",
                        ]);
                    }
                    $normalizedVal = strtolower($rawVal) === 'pass' ? 'Pass' : 'Fail';
                } else {
                    if (! is_numeric($rawVal)) {
                        throw ValidationException::withMessages([
                            "rows.{$rowIdx}.values.{$paramId}" => "Row #{$rowIdx}: '{$param->name}' must be a numeric reading.",
                        ]);
                    }
                    $normalizedVal = $rawVal;
                }

                $cellRows[] = [
                    'qc_parameter_id' => $paramId,
                    'value' => $normalizedVal,
                    'is_passed' => $param->evaluateValue($normalizedVal),
                ];
            }

            if (! $hasAnyValue) {
                throw ValidationException::withMessages([
                    "rows.{$rowIdx}.values" => 'Row #' . ($rowIdx + 1) . ' (' . $slotLabel . '): Enter at least one parameter reading.',
                ]);
            }

            $preparedRows[] = [
                'row_order' => (int) $rowIdx,
                'slot_label' => $slotLabel,
                'shift_id' => $shiftId,
                'remarks' => trim((string) ($rowData['remarks'] ?? '')) ?: null,
                'cells' => $cellRows,
            ];
        }

        $qcLog = DB::transaction(function () use (
            $tenantId,
            $companyId,
            $branchId,
            $validated,
            $prodEntryId,
            $batchNumber,
            $productId,
            $plantId,
            $parameterIds,
            $preparedRows
        ): QcLog {
            $log = QcLog::create([
                'tenant_id' => $tenantId,
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'test_date' => $validated['test_date'],
                'source_type' => $validated['source_type'],
                'plant_production_entry_id' => $prodEntryId,
                'batch_number' => $batchNumber,
                'product_id' => $productId,
                'plant_id' => $plantId,
                'entry_mode' => $validated['entry_mode'],
                'parameter_ids' => $parameterIds->all(),
                'inspector_name' => trim((string) ($validated['inspector_name'] ?? '')) ?: null,
                'remarks' => trim((string) ($validated['remarks'] ?? '')) ?: null,
                'created_by' => Auth::id(),
            ]);

            foreach ($preparedRows as $pRow) {
                $row = QcLogRow::create([
                    'tenant_id' => $tenantId,
                    'qc_log_id' => $log->id,
                    'row_order' => $pRow['row_order'],
                    'slot_label' => $pRow['slot_label'],
                    'shift_id' => $pRow['shift_id'],
                    'remarks' => $pRow['remarks'],
                ]);

                foreach ($pRow['cells'] as $cell) {
                    QcLogValue::create([
                        'tenant_id' => $tenantId,
                        'qc_log_row_id' => $row->id,
                        'qc_parameter_id' => $cell['qc_parameter_id'],
                        'value' => $cell['value'],
                        'is_passed' => $cell['is_passed'],
                    ]);
                }
            }

            return $log;
        });

        return redirect()
            ->route('qc.logs.show', $qcLog->id)
            ->with('success', 'QC sheet saved successfully.');
    }

    public function show(QcLog $log): View
    {
        $this->authorizeQc();
        abort_unless((int) $log->tenant_id === (int) require_tenant_id(), 403);

        $tenantId = (int) $log->tenant_id;
        $log->load(['product', 'plant', 'creator', 'rows.shift', 'rows.values.parameter']);

        $paramIds = collect($log->parameter_ids ?? [])->map(fn ($id) => (int) $id);
        $parameters = QcParameter::withTrashed()
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $paramIds)
            ->get()
            ->sortBy(fn ($p) => $paramIds->search($p->id))
            ->values();

        return view('modules.qc.logs.show', compact('log', 'parameters'));
    }

    public function destroy(QcLog $log): RedirectResponse
    {
        $this->authorizeQc();
        abort_unless((int) $log->tenant_id === (int) require_tenant_id(), 403);

        DB::transaction(function () use ($log): void {
            $rowIds = $log->rows()->pluck('id');
            if ($rowIds->isNotEmpty()) {
                QcLogValue::whereIn('qc_log_row_id', $rowIds)->delete();
                QcLogRow::whereIn('id', $rowIds)->delete();
            }
            $log->delete();
        });

        return redirect()->route('qc.logs.index')->with('success', 'QC sheet deleted.');
    }
}
