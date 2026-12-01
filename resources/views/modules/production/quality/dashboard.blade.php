@extends('layouts.duralux')

@section('title', __('production.quality_management_dashboard') . ' | SaaS ERP')
@section('page-title', __('production.quality_management_dashboard'))
@section('breadcrumb', __('production.quality_dashboard'))

@section('content')
    <div class="erp-single-panel bg-white p-4 rounded shadow-sm">
        {{-- Row 1: Quality Inspection Metrics --}}
        <div class="row g-4 mb-4">
            <div class="col-md-3">
                <div class="card border border-light shadow-sm text-center">
                    <div class="card-body">
                        <div class="fs-12 text-muted text-uppercase fw-bold">{{ __('production.total_inspections') }}</div>
                        <h2 class="fw-bold text-dark mt-2">{{ number_format($totalInspections) }}</h2>
                        <span class="badge bg-soft-primary text-primary fs-10 mt-1">{{ __('production.all_recorded') }}</span>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card border border-light shadow-sm text-center">
                    <div class="card-body">
                        <div class="fs-12 text-muted text-uppercase fw-bold">{{ __('production.pending_inspections') }}</div>
                        <h2 class="fw-bold text-warning mt-2">{{ number_format($pendingInspections) }}</h2>
                        <span class="badge bg-soft-warning text-warning fs-10 mt-1">{{ __('production.awaiting_audit') }}</span>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card border border-light shadow-sm text-center">
                    <div class="card-body">
                        <div class="fs-12 text-muted text-uppercase fw-bold">{{ __('production.passed_inspections') }}</div>
                        <h2 class="fw-bold text-success mt-2">{{ number_format($passedInspections) }}</h2>
                        <span class="badge bg-soft-success text-success fs-10 mt-1">{{ __('production.met_acceptance') }}</span>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card border border-light shadow-sm text-center">
                    <div class="card-body">
                        <div class="fs-12 text-muted text-uppercase fw-bold">{{ __('production.failed_inspections') }}</div>
                        <h2 class="fw-bold text-danger mt-2">{{ number_format($failedInspections) }}</h2>
                        <span class="badge bg-soft-danger text-danger fs-10 mt-1">{{ __('production.defects_found') }}</span>
                    </div>
                </div>
            </div>
        </div>

        {{-- Row 2: Yield, Exception & Quality Resolution Stats --}}
        <div class="row g-4 mb-4">
            <div class="col-md-3">
                <div class="card border border-light shadow-sm text-center">
                    <div class="card-body">
                        <div class="fs-12 text-muted text-uppercase fw-bold">{{ __('production.first_pass_yield') }}</div>
                        <h2 class="fw-bold text-success mt-2">{{ number_format($fpy, 2) }}%</h2>
                        <span class="badge bg-soft-success text-success fs-10 mt-1">{{ __('production.final_stage_quality_rate') }}</span>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card border border-light shadow-sm text-center">
                    <div class="card-body">
                        <div class="fs-12 text-muted text-uppercase fw-bold">Active NCRs</div>
                        <h2 class="fw-bold text-danger mt-2">{{ number_format($ncrOpen) }}</h2>
                        <span class="badge bg-soft-danger text-danger fs-10 mt-1">Open Non-Conformances (Closed: {{ $ncrClosed }})</span>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card border border-light shadow-sm text-center">
                    <div class="card-body">
                        <div class="fs-12 text-muted text-uppercase fw-bold">{{ __('production.active_capas') }}</div>
                        <h2 class="fw-bold text-primary mt-2">{{ number_format($capaOpen) }}</h2>
                        <span class="badge bg-soft-primary text-primary fs-10 mt-1">Under Action (Verified: {{ $capaClosed }})</span>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card border border-light shadow-sm text-center">
                    <div class="card-body">
                        <div class="fs-12 text-muted text-uppercase fw-bold">Rework & Scrap</div>
                        <h2 class="fw-bold text-dark mt-2">{{ number_format($reworkCount) }} / {{ number_format($scrapCount) }}</h2>
                        <span class="badge bg-soft-secondary text-secondary fs-10 mt-1">Rework Orders / Scrap Items</span>
                    </div>
                </div>
            </div>
        </div>

        {{-- Row 3: Active Inspections & NCR Data Tables --}}
        <div class="row g-4">
            <div class="col-lg-6">
                <div class="card border border-light shadow-sm h-100">
                    <div class="card-header bg-light py-3 d-flex justify-content-between align-items-center">
                        <h6 class="fw-bold text-dark mb-0"><i class="feather-check-circle text-primary me-2"></i> Recent Quality Inspections</h6>
                        <a href="{{ route('production.inspections.index') }}" class="btn btn-sm btn-outline-primary fs-11">View All</a>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <x-ui.odoo-form-ui type="table">
                                <thead>
                                    <tr>
                                        <th>ID</th>
                                        <th>Stage</th>
                                        <th>Order</th>
                                        <th>Result</th>
                                        <th>{{ __('production.status') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse($recentInspections as $insp)
                                        <tr>
                                            <td class="fw-bold text-dark">#{{ $insp->id }}</td>
                                            <td><span class="badge bg-soft-info text-info text-capitalize">{{ $insp->stage }}</span></td>
                                            <td>{{ $insp->order?->order_number ?? 'N/A' }}</td>
                                            <td>
                                                @if($insp->result === 'passed')
                                                    <x-ui.status-badge status="active" text="PASSED" />
                                                @elseif($insp->result === 'failed')
                                                    <x-ui.status-badge status="danger" text="FAILED" />
                                                @else
                                                    <x-ui.status-badge status="draft" text="PENDING" />
                                                @endif
                                            </td>
                                            <td>
                                                <span class="badge bg-soft-primary text-primary text-capitalize">{{ $insp->status ?? 'Draft' }}</span>
                                            </td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="5" class="text-center text-muted py-4">No quality inspections recorded yet.</td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </x-ui.odoo-form-ui>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-lg-6">
                <div class="card border border-light shadow-sm h-100">
                    <div class="card-header bg-light py-3 d-flex justify-content-between align-items-center">
                        <h6 class="fw-bold text-dark mb-0"><i class="feather-alert-triangle text-danger me-2"></i> Active Non-Conformance Reports (NCRs)</h6>
                        <a href="{{ route('production.ncrs.index') }}" class="btn btn-sm btn-outline-danger fs-11">View All</a>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <x-ui.odoo-form-ui type="table">
                                <thead>
                                    <tr>
                                        <th>NCR #</th>
                                        <th>{{ __('production.category') }}</th>
                                        <th>Order</th>
                                        <th>{{ __('production.status') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse($recentNcrs as $ncr)
                                        <tr>
                                            <td class="fw-bold text-dark">{{ $ncr->ncr_number }}</td>
                                            <td><span class="badge bg-soft-warning text-warning text-capitalize">{{ $ncr->category }}</span></td>
                                            <td>{{ $ncr->order?->order_number ?? 'N/A' }}</td>
                                            <td>
                                                @if($ncr->status === 'closed')
                                                    <x-ui.status-badge status="active" label="CLOSED" />
                                                @elseif($ncr->status === 'disposition')
                                                    <x-ui.status-badge status="pending" label="DECIDED" />
                                                @elseif($ncr->status === 'under_review')
                                                    <x-ui.status-badge status="pending" label="UNDER REVIEW" />
                                                @else
                                                    <x-ui.status-badge status="danger" label="OPEN" />
                                                @endif
                                            </td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="4" class="text-center text-muted py-4">No open non-conformance reports.</td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </x-ui.odoo-form-ui>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
