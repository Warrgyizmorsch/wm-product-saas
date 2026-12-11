@props([
    'party' => null,
    'status' => null,
    'compact' => false,
])

@php
    $resolved = $status ?? ($party ? $party->resolveSelfCompanyStatus() : null);
@endphp

@if($resolved && ($resolved['is_self_company'] ?? false))
    @if($resolved['found'] ?? false)
        <span class="badge bg-soft-info text-info border border-info-subtle fs-10 px-2 py-0.5 fw-semibold d-inline-flex align-items-center gap-1"
              title="Self Company: {{ $resolved['target_name'] }}">
            <i class="feather-repeat fs-10"></i>
            <span>Self Company{{ (!$compact && !empty($resolved['target_name'])) ? ': ' . $resolved['target_name'] : '' }}</span>
        </span>
    @else
        <span class="badge bg-soft-danger text-danger border border-danger-subtle fs-10 px-2 py-0.5 fw-semibold d-inline-flex align-items-center gap-1"
              title="{{ $resolved['warning'] ?? 'Self company not found in database' }}">
            <i class="feather-alert-triangle fs-10"></i>
            <span>Company Not Found</span>
        </span>
    @endif
@endif
