@extends('layouts.duralux')

@section('title', 'Work Center OEE & Capacity | SaaS ERP')
@section('page-title', 'Work Center Dashboards')
@section('breadcrumb', 'Work Centers')

@section('content')
    <div class="erp-single-panel bg-white p-4 rounded shadow-sm">
        <h5 class="fw-bold text-dark mb-4"><i class="feather-settings me-2"></i>Real-time Work Center Intelligence</h5>

        <div class="row g-4">
            @forelse($wcSummaries as $wc)
                <div class="col-md-6">
                    <div class="card border border-light h-100 shadow-sm">
                        <div class="card-header bg-light py-3 d-flex justify-content-between align-items-center">
                            <div>
                                <h6 class="fw-bold text-dark mb-0">{{ $wc['work_center_name'] ?? ('Work Center #' . $wc['work_center_id']) }}</h6>
                                @if(!empty($wc['work_center_code']))
                                    <span class="small text-muted font-monospace">{{ $wc['work_center_code'] }}</span>
                                @endif
                            </div>
                            <span class="badge bg-soft-primary text-primary">{{ __('production.status_active') }}</span>
                        </div>
                        <div class="card-body">
                            <div class="row g-3 text-center mb-4">
                                <div class="col-6 col-md-3">
                                    <div class="text-muted fs-11 text-uppercase">{{ __('production.running_machines') }}</div>
                                    <h4 class="fw-bold text-success mt-1">{{ $wc['running_machines'] }}</h4>
                                </div>
                                <div class="col-6 col-md-3">
                                    <div class="text-muted fs-11 text-uppercase">{{ __('production.total_machines') }}</div>
                                    <h4 class="fw-bold text-dark mt-1">{{ $wc['total_machines'] }}</h4>
                                </div>
                                <div class="col-6 col-md-3">
                                    <div class="text-muted fs-11 text-uppercase">OEE %</div>
                                    <h4 class="fw-bold text-primary mt-1">{{ format_decimal($wc['metrics']['oee'] ?? 0, 2) }}%</h4>
                                </div>
                                <div class="col-6 col-md-3">
                                    <div class="text-muted fs-11 text-uppercase">Availability</div>
                                    <h4 class="fw-bold text-info mt-1">{{ format_decimal($wc['metrics']['availability'] ?? 0, 2) }}%</h4>
                                </div>
                            </div>

                            <div class="mb-3">
                                <div class="d-flex justify-content-between fs-12 mb-1">
                                    <span>Average Efficiency (Performance)</span>
                                    <strong>{{ format_decimal($wc['metrics']['performance'] ?? 0, 2) }}%</strong>
                                </div>
                                <x-ui.progress-bar :value="$wc['metrics']['performance'] ?? 0" color="info" height="6px" />
                            </div>

                            <div>
                                <div class="d-flex justify-content-between fs-12 mb-1">
                                    <span>Capacity Load Utilization</span>
                                    <strong>{{ format_decimal($wc['capacity_load_pct'] ?? 0, 2) }}%</strong>
                                </div>
                                <x-ui.progress-bar :value="$wc['capacity_load_pct'] ?? 0" color="warning" height="6px" />
                            </div>
                        </div>
                    </div>
                </div>
            @empty
                <div class="col-12">
                    <div class="alert alert-light border text-center text-muted py-4 mb-0">
                        {{ __('production.no_work_centers_found') }}
                    </div>
                </div>
            @endforelse
        </div>
    </div>
@endsection
