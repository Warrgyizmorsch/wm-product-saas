@props([
    'party' => null,
    'status' => null,
])

@php
    $resolved = $status ?? ($party ? $party->resolveSelfCompanyStatus() : null);
@endphp

@if($resolved && ($resolved['is_self_company'] ?? false))
    @if(!($resolved['found'] ?? false))
        <div class="alert alert-danger border border-danger-subtle d-flex align-items-center gap-3 mb-4 py-2.5 px-3 rounded-3" role="alert">
            <i class="feather-alert-triangle fs-18 text-danger flex-shrink-0"></i>
            <div class="fs-12">
                <strong class="d-block">Self Company Not Found in Database</strong>
                <span>{{ $resolved['warning'] ?? 'The linked tenant company could not be found or was deleted. Orders created for this party will remain in your company with a warning badge and will not auto-generate a counterpart order.' }}</span>
            </div>
        </div>
    @else
        <div class="alert alert-info border border-info-subtle d-flex align-items-center gap-3 mb-4 py-2.5 px-3 rounded-3" role="alert">
            <i class="feather-repeat fs-18 text-info flex-shrink-0"></i>
            <div class="fs-12">
                <strong class="d-block">Internal Self Company Linked: {{ $resolved['target_name'] }}</strong>
                <span>Orders placed against this record are verified against your tenant's company database and automatically replicated as pending approval orders.</span>
            </div>
        </div>
    @endif
@endif
