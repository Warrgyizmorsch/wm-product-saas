@extends('layouts.duralux')

@section('title', 'New QC Entry Sheet | SaaS ERP')
@section('page-title', 'New QC Entry Sheet')
@section('breadcrumb', 'New QC Entry')

@section('page-actions')
    <div class="d-flex align-items-center gap-2">
        <x-ui.button :href="route('qc.parameters.index')" variant="light" class="border" icon="feather-sliders">
            QC Parameters
        </x-ui.button>
        <x-ui.button :href="route('qc.logs.index')" variant="light" class="border">Back to Logs</x-ui.button>
    </div>
@endsection

@section('content')
    <div class="erp-single-panel">
        @if ($errors->any())
            <x-ui.toast :auto="true" type="error" title="Validation Failed: {{ $errors->first() }}" />
        @endif

        @if($parameters->isEmpty())
            <div class="alert alert-warning d-flex justify-content-between align-items-center">
                <span>No active QC parameters found. Please create at least one QC parameter (e.g., Whiteness, Mesh, Moisture) first.</span>
                <a href="{{ route('qc.parameters.index') }}" class="btn btn-sm btn-primary">Add QC Parameters</a>
            </div>
        @else
            <form method="POST" action="{{ route('qc.logs.store') }}" id="qcEntryForm">
                @csrf

                <div class="card border mb-4">
                    <div class="card-header bg-light py-2">
                        <h6 class="fw-bold mb-0 fs-13"><i class="feather-file-text me-1 text-primary"></i>QC Sheet Header</h6>
                    </div>
                    <div class="card-body">
                        <div class="row g-3">
                            <div class="col-md-2">
                                <label class="form-label fs-12 fw-semibold">Test Date <span class="text-danger">*</span></label>
                                <input type="date" name="test_date" class="form-control form-control-sm" value="{{ old('test_date', now()->toDateString()) }}" required>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label fs-12 fw-semibold">QC Against <span class="text-danger">*</span></label>
                                <select name="source_type" id="qcSourceType" class="form-select form-select-sm" required>
                                    <option value="batch" @selected(old('source_type', 'batch') === 'batch')>Existing Production Batch</option>
                                    <option value="in_production" @selected(old('source_type') === 'in_production')>Product in Production (No Batch Logged Yet)</option>
                                </select>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label fs-12 fw-semibold">Time Slot Mode <span class="text-danger">*</span></label>
                                <select name="entry_mode" id="qcEntryMode" class="form-select form-select-sm" required>
                                    <option value="hourly" @selected(old('entry_mode', 'hourly') === 'hourly')>Hourly</option>
                                    <option value="shift" @selected(old('entry_mode') === 'shift')>Per Shift</option>
                                    <option value="daily" @selected(old('entry_mode') === 'daily')>End of Day</option>
                                </select>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label fs-12 fw-semibold">Inspector Name</label>
                                <input type="text" name="inspector_name" class="form-control form-control-sm" value="{{ old('inspector_name') }}" placeholder="Optional">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label fs-12 fw-semibold">Sheet Remarks</label>
                                <input type="text" name="remarks" class="form-control form-control-sm" value="{{ old('remarks') }}" placeholder="Optional notes...">
                            </div>
                        </div>

                        {{-- Existing Batch Picker --}}
                        <div class="row g-3 mt-1" id="batchSourceWrap">
                            <div class="col-md-6">
                                <label class="form-label fs-12 fw-semibold">Select Production Batch <span class="text-danger">*</span></label>
                                <select name="plant_production_entry_id" id="qcBatchSelect" class="form-select form-select-sm" data-searchable="true" data-no-ajax="true">
                                    <option value="">Select Batch...</option>
                                    @foreach($batches as $b)
                                        <option value="{{ $b->id }}" @selected(old('plant_production_entry_id', $preselectedBatchId) == $b->id)>
                                            {{ $b->batch_number }} — {{ $b->product?->name }} ({{ $b->log?->plant?->name ?? 'Plant' }}, {{ $b->log?->log_date?->format('d M') }})
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                        </div>

                        {{-- In-Production Product Picker --}}
                        <div class="row g-3 mt-1 d-none" id="inProductionSourceWrap">
                            <div class="col-md-4">
                                <label class="form-label fs-12 fw-semibold">Product in Production <span class="text-danger">*</span></label>
                                <select name="product_id" id="qcProductSelect" class="form-select form-select-sm" data-searchable="true" data-no-ajax="true">
                                    <option value="">Select Product...</option>
                                    @foreach($products as $prod)
                                        <option value="{{ $prod->id }}" @selected(old('product_id') == $prod->id)>{{ $prod->name }} ({{ $prod->sku }})</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fs-12 fw-semibold">Plant (Optional)</label>
                                <select name="plant_id" id="qcPlantSelect" class="form-select form-select-sm">
                                    <option value="">Select Plant...</option>
                                    @foreach($plants as $plant)
                                        <option value="{{ $plant->id }}" @selected(old('plant_id') == $plant->id)>{{ $plant->name }} ({{ $plant->code }})</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fs-12 fw-semibold">Batch Number (Optional)</label>
                                <input type="text" name="batch_number" class="form-control form-control-sm font-monospace" value="{{ old('batch_number') }}" placeholder="If known before EOD log">
                            </div>
                        </div>
                    </div>
                </div>

                {{-- Excel-Style Dynamic Grid --}}
                <div class="card border">
                    <div class="card-header bg-light py-2 d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <div>
                            <h6 class="fw-bold mb-0 fs-13"><i class="feather-grid me-1 text-primary"></i>QC Excel Entry Grid</h6>
                            <small class="text-muted">Build parameter columns across the top and enter readings per time slot / shift on the left.</small>
                        </div>
                        <div class="d-flex gap-2">
                            <button type="button" class="btn btn-sm btn-light border" id="addParamColBtn">
                                <i class="feather-plus me-1"></i>Add Parameter Column
                            </button>
                            <button type="button" class="btn btn-sm btn-soft-primary" id="addGridRowBtn">
                                <i class="feather-plus me-1"></i>Add Time / Shift Row
                            </button>
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-bordered align-middle mb-0" id="qcExcelTable">
                            <thead class="table-light">
                                <tr id="qcHeaderRow">
                                    <th style="min-width: 190px;" id="qcSlotHeaderLabel">Time Slot</th>
                                    {{-- Dynamic Parameter Column Headers rendered by JS --}}
                                    <th style="min-width: 170px;" id="qcRemarksHeader">Row Remarks</th>
                                    <th style="width: 60px;" class="text-center">Row</th>
                                </tr>
                            </thead>
                            <tbody id="qcGridBody">
                                {{-- Dynamic Rows rendered by JS --}}
                            </tbody>
                        </table>
                    </div>
                    <div class="card-footer bg-white d-flex justify-content-end gap-2 py-3">
                        <x-ui.button :href="route('qc.logs.index')" variant="light" class="border">Cancel</x-ui.button>
                        <button type="submit" class="btn btn-primary px-4">
                            <i class="feather-save me-1"></i>Save QC Sheet
                        </button>
                    </div>
                </div>
            </form>
        @endif
    </div>
@endsection

@push('scripts')
@if($parameters->isNotEmpty())
@php
    $paramsJson = $parameters->map(fn ($p) => [
        'id' => $p->id,
        'name' => $p->name,
        'type' => $p->type,
        'unit' => $p->unit,
    ])->values();

    $shiftsJson = $shifts->map(fn ($s) => [
        'id' => $s->id,
        'name' => $s->name,
    ])->values();
@endphp
<script>
document.addEventListener('DOMContentLoaded', function () {
    const ALL_PARAMS = @json($paramsJson);
    const ALL_SHIFTS = @json($shiftsJson);
    const PARAM_MAP = Object.fromEntries(ALL_PARAMS.map(p => [String(p.id), p]));

    const sourceTypeEl = document.getElementById('qcSourceType');
    const batchWrap = document.getElementById('batchSourceWrap');
    const inProdWrap = document.getElementById('inProductionSourceWrap');
    const batchSelect = document.getElementById('qcBatchSelect');
    const productSelect = document.getElementById('qcProductSelect');

    function syncSourceToggle() {
        const isBatch = sourceTypeEl.value === 'batch';
        batchWrap.classList.toggle('d-none', !isBatch);
        inProdWrap.classList.toggle('d-none', isBatch);
        batchSelect.required = isBatch;
        productSelect.required = !isBatch;
    }
    sourceTypeEl.addEventListener('change', syncSourceToggle);
    syncSourceToggle();

    const entryModeEl = document.getElementById('qcEntryMode');
    const slotHeaderLabel = document.getElementById('qcSlotHeaderLabel');
    const headerRow = document.getElementById('qcHeaderRow');
    const remarksHeader = document.getElementById('qcRemarksHeader');
    const gridBody = document.getElementById('qcGridBody');

    // Start with 1 default parameter column (user can change/remove/add)
    let activeColumns = [String(ALL_PARAMS[0].id)];
    let rowCounter = 0;

    function buildParamSelectOptions(selectedId) {
        return ALL_PARAMS.map(p => {
            const unitText = p.unit ? ` (${p.unit})` : '';
            const sel = String(p.id) === String(selectedId) ? 'selected' : '';
            return `<option value="${p.id}" ${sel}>${p.name}${unitText}</option>`;
        }).join('');
    }

    function renderHeaders() {
        headerRow.querySelectorAll('.qc-param-th').forEach(th => th.remove());

        activeColumns.forEach((paramId, colIdx) => {
            const th = document.createElement('th');
            th.className = 'qc-param-th';
            th.style.minWidth = '185px';
            th.dataset.colIdx = String(colIdx);

            const removeHidden = activeColumns.length <= 1 ? 'd-none' : '';
            th.innerHTML = `
                <div class="d-flex align-items-center gap-1">
                    <select name="parameter_ids[]" class="form-select form-select-sm fw-semibold qc-col-param-select" data-col-idx="${colIdx}" required>
                        ${buildParamSelectOptions(paramId)}
                    </select>
                    <button type="button" class="btn btn-xs btn-light border text-danger qc-remove-col-btn ${removeHidden}" data-col-idx="${colIdx}" title="Remove Column">&times;</button>
                </div>
            `;
            headerRow.insertBefore(th, remarksHeader);
        });
    }

    function buildCellInputHtml(rowIdx, paramId, currentVal = '') {
        const param = PARAM_MAP[String(paramId)];
        if (!param) return '';

        if (param.type === 'pass_fail') {
            return `
                <select name="rows[${rowIdx}][values][${param.id}]" class="form-select form-select-sm qc-cell-input">
                    <option value="">-- Select --</option>
                    <option value="Pass" ${currentVal === 'Pass' ? 'selected' : ''}>Pass</option>
                    <option value="Fail" ${currentVal === 'Fail' ? 'selected' : ''}>Fail</option>
                </select>
            `;
        }

        return `<input type="number" step="any" name="rows[${rowIdx}][values][${param.id}]" class="form-control form-control-sm font-monospace qc-cell-input" value="${currentVal}" placeholder="Enter reading">`;
    }

    function buildSlotCellHtml(rowIdx) {
        const mode = entryModeEl.value;
        if (mode === 'shift') {
            const shiftOptions = ALL_SHIFTS.map(s => `<option value="${s.id}">${s.name}</option>`).join('');
            return `
                <select name="rows[${rowIdx}][shift_id]" class="form-select form-select-sm qc-shift-select" required>
                    <option value="">Select Shift...</option>
                    ${shiftOptions}
                </select>
            `;
        }
        if (mode === 'daily') {
            return `<input type="text" name="rows[${rowIdx}][slot_label]" class="form-control form-control-sm fw-semibold" value="End of Day" required>`;
        }
        const defaultHour = String(9 + (rowIdx % 12)).padStart(2, '0') + ':00';
        return `<input type="text" name="rows[${rowIdx}][slot_label]" class="form-control form-control-sm font-monospace" value="${defaultHour}" placeholder="e.g., 10:00 AM" required>`;
    }

    function addRow() {
        const rowIdx = rowCounter++;
        const tr = document.createElement('tr');
        tr.className = 'qc-grid-row';
        tr.dataset.rowIdx = String(rowIdx);

        let cellsHtml = `<td class="qc-slot-cell">${buildSlotCellHtml(rowIdx)}</td>`;
        activeColumns.forEach((paramId, colIdx) => {
            cellsHtml += `<td class="qc-val-cell" data-col-idx="${colIdx}">${buildCellInputHtml(rowIdx, paramId)}</td>`;
        });
        cellsHtml += `
            <td><input type="text" name="rows[${rowIdx}][remarks]" class="form-control form-control-sm" placeholder="Optional..."></td>
            <td class="text-center"><button type="button" class="btn btn-xs btn-light border text-danger qc-remove-row-btn">&times;</button></td>
        `;
        tr.innerHTML = cellsHtml;
        gridBody.appendChild(tr);
        syncRowDeleteButtons();
    }

    function syncRowDeleteButtons() {
        const rows = gridBody.querySelectorAll('.qc-grid-row');
        rows.forEach(r => {
            const btn = r.querySelector('.qc-remove-row-btn');
            if (btn) btn.classList.toggle('d-none', rows.length <= 1);
        });
    }

    function syncSlotMode() {
        const mode = entryModeEl.value;
        slotHeaderLabel.textContent = mode === 'shift' ? 'Shift' : (mode === 'daily' ? 'Entry Slot' : 'Time Slot');
        gridBody.querySelectorAll('.qc-grid-row').forEach(tr => {
            const rowIdx = tr.dataset.rowIdx;
            tr.querySelector('.qc-slot-cell').innerHTML = buildSlotCellHtml(rowIdx);
        });
    }

    entryModeEl.addEventListener('change', syncSlotMode);

    document.getElementById('addParamColBtn').addEventListener('click', function () {
        const unused = ALL_PARAMS.find(p => !activeColumns.includes(String(p.id)));
        if (!unused) {
            alert('All configured QC parameters are already added as columns.');
            return;
        }
        const colIdx = activeColumns.length;
        activeColumns.push(String(unused.id));
        renderHeaders();

        gridBody.querySelectorAll('.qc-grid-row').forEach(tr => {
            const rowIdx = tr.dataset.rowIdx;
            const td = document.createElement('td');
            td.className = 'qc-val-cell';
            td.dataset.colIdx = String(colIdx);
            td.innerHTML = buildCellInputHtml(rowIdx, unused.id);
            const remarksTd = tr.children[tr.children.length - 2];
            tr.insertBefore(td, remarksTd);
        });
    });

    document.getElementById('addGridRowBtn').addEventListener('click', addRow);

    headerRow.addEventListener('change', function (e) {
        if (!e.target.classList.contains('qc-col-param-select')) return;
        const colIdx = parseInt(e.target.dataset.colIdx, 10);
        const newParamId = e.target.value;

        // Prevent duplicate parameter column in the same sheet
        const duplicateIdx = activeColumns.findIndex((id, idx) => idx !== colIdx && String(id) === String(newParamId));
        if (duplicateIdx !== -1) {
            alert('This parameter is already selected in another column.');
            e.target.value = activeColumns[colIdx];
            return;
        }

        activeColumns[colIdx] = String(newParamId);
        gridBody.querySelectorAll('.qc-grid-row').forEach(tr => {
            const rowIdx = tr.dataset.rowIdx;
            const cellTd = tr.querySelector(`.qc-val-cell[data-col-idx="${colIdx}"]`);
            if (cellTd) {
                cellTd.innerHTML = buildCellInputHtml(rowIdx, newParamId);
            }
        });
    });

    headerRow.addEventListener('click', function (e) {
        const btn = e.target.closest('.qc-remove-col-btn');
        if (!btn || activeColumns.length <= 1) return;
        const colIdx = parseInt(btn.dataset.colIdx, 10);
        activeColumns.splice(colIdx, 1);
        renderHeaders();

        gridBody.querySelectorAll('.qc-grid-row').forEach(tr => {
            const targetTd = tr.querySelector(`.qc-val-cell[data-col-idx="${colIdx}"]`);
            if (targetTd) targetTd.remove();
            tr.querySelectorAll('.qc-val-cell').forEach((td, i) => {
                td.dataset.colIdx = String(i);
            });
        });
    });

    gridBody.addEventListener('click', function (e) {
        const btn = e.target.closest('.qc-remove-row-btn');
        if (!btn) return;
        const rows = gridBody.querySelectorAll('.qc-grid-row');
        if (rows.length > 1) {
            btn.closest('.qc-grid-row').remove();
            syncRowDeleteButtons();
        }
    });

    renderHeaders();
    addRow();
});
</script>
@endif
@endpush
