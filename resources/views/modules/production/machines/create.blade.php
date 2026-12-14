@extends('layouts.duralux')

@section('title', 'New Plant | SaaS ERP')
@section('page-title', 'New Plant')
@section('breadcrumb', 'Create Plant')

@section('content')
    <div class="erp-single-panel">
        @if ($errors->any())
            <x-ui.toast :auto="true" type="error" title="Validation Failed: {{ $errors->first() }}" />
        @endif

        <form method="POST" action="{{ route('production.plants.store') }}">
            @csrf

            @if($linkedAsset ?? null)
                <input type="hidden" name="asset_id" value="{{ $linkedAsset->id }}">
            @endif

            <x-ui.odoo-form-ui type="sheet">
                <div class="d-flex justify-content-between align-items-center mb-4 pb-2 border-bottom">
                    <h4 class="fw-bold text-dark mb-0">Add Plant</h4>
                    <x-ui.button :href="route('production.plants.index')" variant="light" class="border">Cancel</x-ui.button>
                </div>

                <div class="row g-4 fs-13 text-dark">
                    <div class="col-md-6">
                        <x-ui.odoo-form-ui type="input" label="Plant Name" name="name" placeholder="e.g., Pulverizer Plant 1" :value="old('name', $linkedAsset->name ?? '')" :required="true" />
                        <x-ui.odoo-form-ui type="input" label="Plant Code" name="code" placeholder="e.g., PLT-01" :value="old('code')" :required="true" />
                        <x-ui.odoo-form-ui type="input" label="Plant Type" name="machine_type" placeholder="e.g., Ball Mill / Pulverizer / Packing Line" :value="old('machine_type')" />
                    </div>
                    <div class="col-md-6">
                        <x-ui.odoo-form-ui type="select" label="Company & Branch" name="branch_id" helper-text="Leaves active branch if omitted.">
                            <option value="">Current / Shared Branch</option>
                            @foreach($branches ?? [] as $b)
                                <option value="{{ $b->id }}" @selected(old('branch_id', branch_id()) == $b->id)>{{ $b->company?->company_name ?? 'Company' }} — {{ $b->name }}</option>
                            @endforeach
                        </x-ui.odoo-form-ui>
                        <x-ui.odoo-form-ui type="select" label="Status" name="status" :required="true">
                            @foreach($statuses as $k => $v)
                                <option value="{{ $k }}" @selected(old('status', 'active') == $k)>{{ $v }}</option>
                            @endforeach
                        </x-ui.odoo-form-ui>
                        <x-ui.odoo-form-ui type="select" label="Default Warehouse" name="default_warehouse_id" helper-text="Used automatically for daily log stock deduction and finished goods receipt.">
                            <option value="">Use Default Active Warehouse</option>
                            @foreach($warehouses ?? [] as $wh)
                                <option value="{{ $wh->id }}" @selected(old('default_warehouse_id') == $wh->id)>{{ $wh->name }}{{ $wh->is_default ? ' (Default)' : '' }}</option>
                            @endforeach
                        </x-ui.odoo-form-ui>
                        <x-ui.odoo-form-ui type="input" label="Capacity (MT/hr, Optional)" name="capacity" inputType="number" step="any" min="0" placeholder="Optional rated capacity" :value="old('capacity')" />
                    </div>
                </div>

                <div class="mt-4 pt-3 border-top d-flex justify-content-end gap-2">
                    <x-ui.button :href="route('production.plants.index')" variant="light" class="border">Cancel</x-ui.button>
                    <x-ui.button type="submit" variant="primary" icon="feather-save">Save Plant</x-ui.button>
                </div>
            </x-ui.odoo-form-ui>
        </form>
    </div>
@endsection
