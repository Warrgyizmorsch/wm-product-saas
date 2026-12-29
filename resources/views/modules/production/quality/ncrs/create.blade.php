@extends('layouts.duralux')

@section('title', 'Log Non-Conformance Report | SaaS ERP')
@section('page-title', 'Log Quality Defect (NCR)')
@section('breadcrumb', 'New NCR')

@push('styles')
    <link rel="stylesheet" href="{{ asset('assets/vendors/css/select2.min.css') }}">
    <link rel="stylesheet" href="{{ asset('assets/vendors/css/select2-theme.min.css') }}">
@endpush

@push('scripts')
    <script src="{{ asset('assets/vendors/js/select2.min.js') }}"></script>
    <script src="{{ asset('assets/vendors/js/select2-active.min.js') }}"></script>
@endpush

@section('content')
    <div class="erp-single-panel bg-white">
        @if ($errors->any())
            <x-ui.toast :auto="true" type="error" title="Validation Failed: {{ $errors->first() }}" />
        @endif

        <form method="POST" action="{{ route('production.ncrs.store') }}">
            @csrf

            <x-ui.odoo-form-ui type="sheet">
                {{-- Header with Close Button --}}
                <div class="d-flex justify-content-between align-items-center mb-4 pb-3 border-bottom">
                    <h4 class="fw-bold text-dark mb-0">Log Quality Non-Conformance Report</h4>
                    <a href="{{ route('production.ncrs.index') }}" class="text-muted hover-danger fs-18">
                        <i class="feather-x"></i>
                    </a>
                </div>

                {{-- Form Fields --}}
                <div class="row g-4 mb-4 fs-13 text-dark">
                    {{-- Left Column --}}
                    <div class="col-md-6 border-end">
                        {{-- QU-03: a manual NCR is raised only against a completed order --}}
                        <x-ui.odoo-form-ui type="select" label="Production Order (completed)" name="production_order_id" id="ncr_order_select" :required="true" :error-text="$errors->first('production_order_id')">
                            <option value="">Select a completed order…</option>
                            @foreach($orders as $order)
                                <option value="{{ $order->id }}" @selected(old('production_order_id', request('production_order_id')) == $order->id)>
                                    {{ $order->order_number }} — {{ $order->product ? trim(($order->product->sku ? $order->product->sku . ' · ' : '') . $order->product->name) : '—' }}
                                </option>
                            @endforeach
                        </x-ui.odoo-form-ui>
                        @if($orders->isEmpty())
                            <div class="text-muted fs-12 mb-3">No completed orders yet — a manual NCR can be raised only against a completed order.</div>
                        @endif

                        <x-ui.odoo-form-ui type="select" label="Related QC record (optional)" name="quality_inspection_id" id="ncr_qc_select" :searchable="false" :error-text="$errors->first('quality_inspection_id')">
                            <option value="">Not linked to a QC record</option>
                        </x-ui.odoo-form-ui>

                        <x-ui.odoo-form-ui type="select" label="Final FG Batch (optional)" name="batch_id" id="ncr_batch_select" :searchable="false">
                            <option value="">— Not specified —</option>
                        </x-ui.odoo-form-ui>

                        <x-ui.odoo-form-ui type="select" label="FG Serial Number (optional)" name="serial_number_id" id="ncr_serial_select" :searchable="false">
                            <option value="">— Not specified —</option>
                        </x-ui.odoo-form-ui>

                        <x-ui.odoo-form-ui type="select" label="Defect Category" name="category" :required="true" :error-text="$errors->first('category')">
                            <option value="material" @selected(old('category') === 'material')>Material Defect</option>
                            <option value="process" @selected(old('category') === 'process')>Process Defect</option>
                            <option value="machine" @selected(old('category') === 'machine')>Machine Failure</option>
                            <option value="human_error" @selected(old('category') === 'human_error')>Operator Mistake</option>
                        </x-ui.odoo-form-ui>

                        <x-ui.odoo-form-ui type="input" inputType="number" label="Quantity affected (optional)" name="quantity" step="any" min="0" :value="old('quantity')" :error-text="$errors->first('quantity')" />
                    </div>

                    {{-- Right Column --}}
                    <div class="col-md-6">
                        <x-ui.odoo-form-ui type="textarea" label="Detailed Defect Description" name="description" placeholder="Describe the non-conformance details, affected quantities, and root cause observations..." rows="6" :required="true" :error-text="$errors->first('description')">{{ old('description') }}</x-ui.odoo-form-ui>
                    </div>
                </div>

                {{-- Footer Action Buttons --}}
                <div class="d-flex gap-2 pt-3 border-top mt-4">
                    <button type="submit" class="btn btn-danger px-4">
                        <i class="feather-alert-triangle me-2"></i>Record Defect Report (NCR)
                    </button>
                    <a href="{{ route('production.ncrs.index') }}" class="btn btn-secondary px-4">{{ __('production.cancel') }}</a>
                </div>
            </x-ui.odoo-form-ui>
        </form>
    </div>

    {{-- QU-03: the QC-record list follows the order picked (that order's performed QC records, final QC first) --}}
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const records = @json($qcRecords);
            const batchesMap = @json($batchesByOrder ?? []);
            const serialsMap = @json($serialsByOrder ?? []);
            const orderSel = document.getElementById('ncr_order_select');
            const qcSel = document.getElementById('ncr_qc_select');
            const batchSel = document.getElementById('ncr_batch_select');
            const snSel = document.getElementById('ncr_serial_select');
            const oldQc = @json((string) old('quality_inspection_id', ''));
            if (!orderSel || !qcSel) return;

            function fillSimple(sel, items, labelKey, placeholder) {
                if (!sel) return;
                sel.innerHTML = '';
                const d = document.createElement('option');
                d.value = '';
                d.textContent = placeholder;
                sel.appendChild(d);
                (items || []).forEach(it => {
                    const o = document.createElement('option');
                    o.value = it.id;
                    o.textContent = it[labelKey];
                    sel.appendChild(o);
                });
            }

            function fillQc() {
                const list = records[orderSel.value] || [];
                qcSel.innerHTML = '';
                const none = document.createElement('option');
                none.value = '';
                none.textContent = list.length ? 'Not linked to a QC record' : (orderSel.value ? 'This order has no performed QC records' : 'Pick the order first');
                qcSel.appendChild(none);
                list.forEach(function (r) {
                    const o = document.createElement('option');
                    o.value = r.id;
                    o.textContent = r.label;
                    if (String(r.id) === oldQc) o.selected = true;
                    qcSel.appendChild(o);
                });
                fillSimple(batchSel, batchesMap[orderSel.value], 'batch_number', '— Not specified —');
                fillSimple(snSel, serialsMap[orderSel.value], 'serial_number', '— Not specified —');
                if (window.jQuery && jQuery(qcSel).hasClass('select2-hidden-accessible')) jQuery(qcSel).trigger('change');
            }

            orderSel.addEventListener('change', fillQc);
            if (window.jQuery) jQuery(orderSel).on('change', fillQc);
            fillQc();
        });
    </script>
@endsection
