@extends('layouts.duralux')

@section('title', 'QC Sheet #' . $log->id . ' | SaaS ERP')
@section('page-title', 'QC Entry Sheet #' . $log->id)
@section('breadcrumb', 'QC Sheet #' . $log->id)

@section('page-actions')
    <div class="d-flex align-items-center gap-2">
        <x-ui.button :href="route('qc.reports.index', ['test_date' => $log->test_date?->format('Y-m-d'), 'batch_number' => $log->batch_number])" variant="primary" icon="feather-bar-chart-2">
            Open in QC Report
        </x-ui.button>
        <x-ui.button :href="route('qc.logs.index')" variant="light" class="border">Back to Logs</x-ui.button>
    </div>
@endsection

@section('content')
    <div class="erp-single-panel">
        @if (session('success'))
            <x-ui.toast :auto="true" type="success" :title="session('success')" />
        @endif

        <div class="row g-3 mb-4">
            <div class="col-md-3">
                <div class="card border h-100"><div class="card-body">
                    <small class="text-muted text-uppercase fw-bold">Test Date &amp; Mode</small>
                    <div class="fw-bold font-monospace text-dark mt-1">{{ $log->test_date?->format('d M Y') }}</div>
                    <small class="text-primary fw-semibold">{{ $log->entry_mode === 'daily' ? 'End of Day' : ($log->entry_mode === 'shift' ? 'Per Shift' : 'Hourly') }}</small>
                </div></div>
            </div>
            <div class="col-md-3">
                <div class="card border h-100"><div class="card-body">
                    <small class="text-muted text-uppercase fw-bold">Source &amp; Batch</small>
                    <div class="fw-bold text-dark mt-1">{{ $log->source_type === 'batch' ? 'Existing Batch' : 'In-Production Product' }}</div>
                    <small class="font-monospace text-muted">{{ $log->batch_number ?: 'No batch assigned yet' }}</small>
                </div></div>
            </div>
            <div class="col-md-3">
                <div class="card border h-100"><div class="card-body">
                    <small class="text-muted text-uppercase fw-bold">Product &amp; Plant</small>
                    <div class="fw-bold text-dark mt-1">{{ $log->product?->name ?? '—' }}</div>
                    <small class="text-muted">{{ $log->plant?->name ?? '—' }}</small>
                </div></div>
            </div>
            <div class="col-md-3">
                <div class="card border h-100"><div class="card-body">
                    <small class="text-muted text-uppercase fw-bold">Inspector / Remarks</small>
                    <div class="fw-semibold text-dark mt-1">{{ $log->inspector_name ?: '—' }}</div>
                    <small class="text-muted">{{ $log->remarks ?: 'No sheet remarks' }}</small>
                </div></div>
            </div>
        </div>

        <div class="card border">
            <div class="card-header bg-light py-2">
                <h6 class="fw-bold mb-0 fs-13">Excel Readings Grid</h6>
            </div>
            <div class="table-responsive">
                <table class="table table-bordered align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Time Slot / Shift</th>
                            @foreach($parameters as $param)
                                <th class="text-center">
                                    <div>{{ $param->name }}</div>
                                    <div class="fs-10 fw-normal text-muted font-monospace">{{ $param->rangeLabel() }}</div>
                                </th>
                            @endforeach
                            <th>Row Remarks</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($log->rows as $row)
                            @php $valsByParam = $row->values->keyBy('qc_parameter_id'); @endphp
                            <tr>
                                <td class="fw-semibold font-monospace">{{ $row->shift?->name ?? $row->slot_label }}</td>
                                @foreach($parameters as $param)
                                    @php
                                        $cell = $valsByParam->get($param->id);
                                        $passed = $cell ? ($cell->is_passed ?? $param->evaluateValue($cell->value)) : null;
                                        $cellClass = $passed === true
                                            ? 'bg-soft-success text-success fw-bold'
                                            : ($passed === false ? 'bg-soft-danger text-danger fw-bold' : 'text-muted');
                                    @endphp
                                    <td class="text-center font-monospace {{ $cellClass }}">
                                        {{ $cell?->value ?? '—' }}
                                    </td>
                                @endforeach
                                <td class="fs-12 text-muted">{{ $row->remarks ?: '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>
@endsection
