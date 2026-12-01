@extends('layouts.duralux')

@php
    $isEdit = isset($eco) && $eco->exists;
    $pageTitleText = $isEdit ? __('production.eco_edit_title') : __('production.eco_create_title');
    $selectedChangeType = old('change_type', $eco->change_type ?? $prefillChangeType ?? \App\Domains\Production\Models\ProductionEco::CHANGE_TYPE_BOM);
    $selectedBomId = old('current_bom_id', $eco->current_bom_id ?? $prefillBomId ?? '');
    $selectedRoutingId = old('current_routing_id', $eco->current_routing_id ?? $prefillRoutingId ?? '');
    $selectedDueDate = old(
        'effective_date',
        isset($eco->effective_date)
            ? (is_string($eco->effective_date) ? $eco->effective_date : $eco->effective_date->format('Y-m-d'))
            : now()->addDays(7)->format('Y-m-d')
    );
@endphp

@section('title', $pageTitleText . ' | SaaS ERP')
@section('page-title', $pageTitleText)
@section('breadcrumb', 'Engineering Change Orders')

@section('content')
    <div class="erp-single-panel bg-white">
        @if ($errors->any())
            <x-ui.toast :auto="true" type="error" title="Validation Failed: {{ $errors->first() }}" />
        @endif
        @if (session('error'))
            <x-ui.toast :auto="true" type="error" title="{{ session('error') }}" />
        @endif

        <form method="POST" action="{{ $isEdit ? route('production.ecos.update', $eco->id) : route('production.ecos.store') }}">
            @csrf
            @if ($isEdit)
                @method('PUT')
            @endif

            <x-ui.odoo-form-ui type="sheet">
                <div class="d-flex justify-content-between align-items-center mb-3 pb-3 border-bottom">
                    <div>
                        <h4 class="fw-bold text-dark mb-1">
                            {{ $isEdit ? ($pageTitleText . ': ' . $eco->eco_number) : $pageTitleText }}
                        </h4>
                        <p class="text-muted fs-12 mb-0">{{ __('production.eco_create_notice') }}</p>
                    </div>
                    <a href="{{ route('production.ecos.index') }}" class="text-muted hover-danger fs-18">
                        <i class="feather-x"></i>
                    </a>
                </div>

                <div class="row g-4 mb-4 fs-13 text-dark">
                    <div class="col-md-5">
                        <x-ui.odoo-form-ui type="input" label="Rework Order Title" name="title"
                            placeholder="e.g. Create new BOM/Routing version to reduce cycle time"
                            value="{{ old('title', $eco->title ?? '') }}"
                            :required="true" :error-text="$errors->first('title')" />
                    </div>

                    <div class="col-md-4">
                        <x-ui.odoo-form-ui type="select" label="Change Scope" name="change_type" id="eco_change_type" :required="true" :error-text="$errors->first('change_type')">
                            <option value="BOM_CHANGE" {{ $selectedChangeType === 'BOM_CHANGE' ? 'selected' : '' }}>BOM Rework Only</option>
                            <option value="ROUTING_CHANGE" {{ $selectedChangeType === 'ROUTING_CHANGE' ? 'selected' : '' }}>Routing Rework Only</option>
                            <option value="BOM_AND_ROUTING_CHANGE" {{ $selectedChangeType === 'BOM_AND_ROUTING_CHANGE' ? 'selected' : '' }}>BOM &amp; Routing Rework</option>
                        </x-ui.odoo-form-ui>
                    </div>

                    <div class="col-md-3">
                        <x-ui.odoo-form-ui type="date" :label="__('production.eco_due_date')" name="effective_date"
                            value="{{ $selectedDueDate }}" :required="true" :error-text="$errors->first('effective_date')" />
                    </div>

                    <div class="col-md-6" id="bom-target-group">
                        <x-ui.odoo-form-ui type="select" label="BOM Requiring New Version" name="current_bom_id" id="eco_current_bom_id" :error-text="$errors->first('current_bom_id')">
                            <option value="">Select BOM to rework...</option>
                            @foreach($boms as $bom)
                                <option value="{{ $bom->id }}" {{ (string) $selectedBomId === (string) $bom->id ? 'selected' : '' }}>
                                    {{ $bom->bom_number }}{{ $bom->bom_name ? ' - ' . $bom->bom_name : '' }}{{ $bom->product ? ' [' . $bom->product->name . ']' : '' }} (v{{ $bom->version }} &middot; {{ ucfirst($bom->status) }})
                                </option>
                            @endforeach
                        </x-ui.odoo-form-ui>
                    </div>

                    <div class="col-md-6" id="routing-target-group">
                        <x-ui.odoo-form-ui type="select" label="Routing Requiring New Version" name="current_routing_id" id="eco_current_routing_id" :error-text="$errors->first('current_routing_id')">
                            <option value="">Select Routing to rework...</option>
                            @foreach($routings as $routing)
                                <option value="{{ $routing->id }}" {{ (string) $selectedRoutingId === (string) $routing->id ? 'selected' : '' }}>
                                    {{ $routing->routing_number ?: ('#' . $routing->id) }} - {{ $routing->name }} (v{{ $routing->version }} &middot; {{ ucfirst($routing->status) }})
                                </option>
                            @endforeach
                        </x-ui.odoo-form-ui>
                    </div>

                    <div class="col-md-12">
                        <x-ui.odoo-form-ui type="input" label="Reason for New Version" name="reason"
                            placeholder="e.g. Scrap reduction, material substitution, operation time variance"
                            value="{{ old('reason', $eco->reason ?? '') }}" :error-text="$errors->first('reason')" />
                    </div>

                    <div class="col-md-12">
                        <x-ui.odoo-form-ui type="textarea" label="Rework Instructions / Notes" name="description"
                            placeholder="Specify what changes engineering should include in the new BOM/Routing version..."
                            value="{{ old('description', $eco->description ?? '') }}" rows="4" :error-text="$errors->first('description')" />
                    </div>
                </div>

                <div class="d-flex justify-content-end gap-2 mt-4 pt-3 border-top">
                    <a href="{{ route('production.ecos.index') }}" class="btn btn-secondary">{{ __('production.cancel') }}</a>
                    <button type="submit" class="btn btn-primary">
                        <i class="feather-bell me-1"></i>
                        {{ $isEdit ? 'Update Order & Re-notify' : 'Issue Order & Send Notification' }}
                    </button>
                </div>
            </x-ui.odoo-form-ui>
        </form>
    </div>
@endsection

@push('scripts')
<script>
    $(document).ready(function () {
        const $changeType = $('select[name="change_type"]');
        const $bomGroup = $('#bom-target-group');
        const $routingGroup = $('#routing-target-group');
        const $bomSelect = $('select[name="current_bom_id"]');
        const $routingSelect = $('select[name="current_routing_id"]');

        function toggleTargets() {
            const type = String($changeType.val() || 'BOM_CHANGE');
            const showBom = type === 'BOM_CHANGE' || type === 'BOM_AND_ROUTING_CHANGE';
            const showRouting = type === 'ROUTING_CHANGE' || type === 'BOM_AND_ROUTING_CHANGE';

            $bomGroup.toggleClass('d-none', !showBom);
            $routingGroup.toggleClass('d-none', !showRouting);

            $bomSelect.prop('required', showBom);
            $routingSelect.prop('required', showRouting);

            if (showBom && $bomSelect.data('select2')) {
                $bomSelect.next('.select2-container').css('width', '100%');
            }
            if (showRouting && $routingSelect.data('select2')) {
                $routingSelect.next('.select2-container').css('width', '100%');
            }
        }

        $changeType.on('change select2:select', toggleTargets);
        toggleTargets();
    });
</script>
@endpush
