@extends('layouts.duralux')

@section('title', 'Edit Plant | SaaS ERP')
@section('page-title', 'Edit Plant')
@section('breadcrumb', $machine->code)

@section('content')
    <div class="erp-single-panel">
        @if ($errors->any())
            <x-ui.toast :auto="true" type="error" title="Validation Failed: {{ $errors->first() }}" />
        @endif

        <form method="POST" action="{{ route('production.plants.update', $machine->id) }}">
            @csrf
            @method('PUT')

            <x-ui.odoo-form-ui type="sheet">
                <div class="d-flex justify-content-between align-items-center mb-4 pb-2 border-bottom">
                    <h4 class="fw-bold text-dark mb-0">Edit Plant: {{ $machine->code }}</h4>
                    <x-ui.button :href="route('production.plants.index')" variant="light" class="border">Back to Plants</x-ui.button>
                </div>

                <div class="row g-4 fs-13 text-dark">
                    <div class="col-md-6">
                        <x-ui.odoo-form-ui type="input" label="Plant Name" name="name" :value="old('name', $machine->name)" :required="true" />
                        <x-ui.odoo-form-ui type="input" label="Plant Code" name="code" :value="old('code', $machine->code)" :required="true" />
                        <x-ui.odoo-form-ui type="input" label="Plant Type" name="machine_type" :value="old('machine_type', $machine->machine_type)" />
                    </div>
                    <div class="col-md-6">
                        <x-ui.odoo-form-ui type="select" label="Company & Branch" name="branch_id">
                            <option value="">Current / Shared Branch</option>
                            @foreach($branches ?? [] as $b)
                                <option value="{{ $b->id }}" @selected(old('branch_id', $machine->branch_id) == $b->id)>{{ $b->company?->company_name ?? 'Company' }} — {{ $b->name }}</option>
                            @endforeach
                        </x-ui.odoo-form-ui>
                        <x-ui.odoo-form-ui type="select" label="Status" name="status" :required="true">
                            @foreach($statuses as $k => $v)
                                <option value="{{ $k }}" @selected(old('status', $machine->status) == $k)>{{ $v }}</option>
                            @endforeach
                        </x-ui.odoo-form-ui>
                        <x-ui.odoo-form-ui type="select" label="Default Warehouse" name="default_warehouse_id">
                            <option value="">Use Default Active Warehouse</option>
                            @foreach($warehouses ?? [] as $wh)
                                <option value="{{ $wh->id }}" @selected(old('default_warehouse_id', $machine->default_warehouse_id) == $wh->id)>{{ $wh->name }}{{ $wh->is_default ? ' (Default)' : '' }}</option>
                            @endforeach
                        </x-ui.odoo-form-ui>
                        <x-ui.odoo-form-ui type="input" label="Capacity (MT/hr, Optional)" name="capacity" inputType="number" step="any" min="0" :value="old('capacity', $machine->capacity)" />
                    </div>
                </div>

                <div class="mt-4 pt-3 border-top d-flex justify-content-end gap-2">
                    <x-ui.button :href="route('production.plants.index')" variant="light" class="border">Cancel</x-ui.button>
                    <x-ui.button type="submit" variant="primary" icon="feather-save">Update Plant</x-ui.button>
                </div>
            </x-ui.odoo-form-ui>
        </form>
    </div>
@endsection
