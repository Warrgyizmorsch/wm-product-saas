@extends('layouts.duralux')

@section('title', "{$section->name} | Work Center Section | SaaS ERP")
@section('page-title', $section->name)
@section('breadcrumb', 'Work Center Section')

@section('page-actions')
    <div class="d-flex align-items-center gap-2">
        <a href="{{ route('production.work-center-sections.index') }}" class="btn btn-light-brand btn-sm">
            <i class="feather-arrow-left me-1"></i>All Sections
        </a>
        @if ($section->work_center_id)
            <a href="{{ route('production.work-centers.show', $section->work_center_id) }}" class="btn btn-primary btn-sm">
                <i class="feather-sliders me-1"></i>Manage in Work Center
            </a>
        @endif
    </div>
@endsection

@section('content')
    @php
        $section->loadMissing(['latestCalculation', 'manualProductions.shift']);
        $snapshot = $section->latestCalculation;
        $shifts = $section->shifts;
        $machines = $section->machines ?? collect();
        $batches = $section->manualProductions ?? collect();
    @endphp

    <div class="card border-0 shadow-sm mb-4">
        <div class="card-body">
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-3">
                <div>
                    <div class="d-flex align-items-center gap-2 mb-1">
                        <span class="badge bg-soft-primary text-primary font-monospace">{{ $section->code }}</span>
                        @if ($section->status === \App\Domains\Production\Models\WorkCenterSection::STATUS_ACTIVE)
                            <span class="erp-badge-active">{{ __('production.active') }}</span>
                        @else
                            <span class="badge bg-soft-danger text-danger rounded-pill px-2 py-1">{{ __('production.inactive') }}</span>
                        @endif
                    </div>
                    <h4 class="fw-bold text-dark mb-1">{{ $section->name }}</h4>
                    @if ($section->workCenter)
                        <div class="text-muted fs-12">
                            Work Center:
                            <a href="{{ route('production.work-centers.show', $section->work_center_id) }}" class="fw-semibold text-primary">
                                {{ $section->workCenter->code ? "{$section->workCenter->code} - {$section->workCenter->name}" : $section->workCenter->name }}
                            </a>
                        </div>
                    @endif
                    @if ($section->description)
                        <p class="text-muted fs-12 mt-2 mb-0">{{ $section->description }}</p>
                    @endif
                </div>

                @if ($snapshot)
                    <div class="d-flex flex-wrap gap-3 text-end">
                        <div class="px-3 py-2 rounded bg-light border">
                            <div class="fs-11 text-muted text-uppercase fw-bold">{{ __('production.capacity_hr') }}</div>
                            <div class="fs-16 fw-bold font-monospace text-dark">{{ number_format((float) ($snapshot->capacity_per_hour ?? 0), 2) }}</div>
                        </div>
                        <div class="px-3 py-2 rounded bg-light border">
                            <div class="fs-11 text-muted text-uppercase fw-bold">{{ __('production.operating_cost_per_hour') }}</div>
                            <div class="fs-16 fw-bold font-monospace text-dark">{{ format_currency((float) ($snapshot->total_cost_per_hour ?? 0)) }}</div>
                        </div>
                        <div class="px-3 py-2 rounded bg-light border">
                            <div class="fs-11 text-muted text-uppercase fw-bold">{{ __('production.wc_labor_cost_per_hour') }}</div>
                            <div class="fs-16 fw-bold font-monospace text-dark">{{ format_currency((float) ($snapshot->labor_cost_per_hour ?? 0)) }}</div>
                        </div>
                    </div>
                @endif
            </div>
        </div>
    </div>

    <div class="row g-4">
        <div class="col-lg-6">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-transparent border-bottom">
                    <h6 class="fw-bold text-dark mb-0">Assigned Shifts ({{ $shifts->count() }})</h6>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th class="ps-3">Shift</th>
                                    <th>Timing</th>
                                    <th>{{ __('production.status') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($shifts as $shift)
                                    <tr>
                                        <td class="ps-3 fw-semibold">{{ $shift->name }}</td>
                                        <td class="font-monospace fs-12 text-muted">
                                            {{ substr((string) $shift->start_time, 0, 5) }} &ndash; {{ substr((string) $shift->end_time, 0, 5) }}
                                        </td>
                                        <td>
                                            @if ($shift->active ?? true)
                                                <span class="badge bg-soft-success text-success">{{ __('production.active') }}</span>
                                            @else
                                                <span class="badge bg-soft-secondary text-secondary">{{ __('production.inactive') }}</span>
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="3" class="text-center py-3 text-muted">No shifts assigned.</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-lg-6">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-transparent border-bottom">
                    <h6 class="fw-bold text-dark mb-0">{{ __('production.machines') }} ({{ $machines->count() }})</h6>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th class="ps-3">Code</th>
                                    <th>Machine</th>
                                    <th>{{ __('production.status') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($machines as $machine)
                                    <tr>
                                        <td class="ps-3 font-monospace fw-semibold">{{ $machine->code }}</td>
                                        <td>
                                            <a href="{{ route('production.machines.show', $machine->id) }}" class="text-dark fw-medium">
                                                {{ $machine->name }}
                                            </a>
                                        </td>
                                        <td>
                                            <span class="badge bg-soft-secondary text-secondary">{{ ucfirst(str_replace('_', ' ', (string) $machine->status)) }}</span>
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="3" class="text-center py-3 text-muted">No machines assigned to this section.</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-12">
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-transparent border-bottom">
                    <h6 class="fw-bold text-dark mb-0">Manual Production Batches ({{ $batches->count() }})</h6>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th class="ps-3">Batch Name</th>
                                    <th>Shift</th>
                                    <th class="text-end">Capacity / Hr</th>
                                    <th>{{ __('production.status') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($batches as $batch)
                                    <tr>
                                        <td class="ps-3 fw-semibold">{{ $batch->batch_name }}</td>
                                        <td>{{ $batch->shift?->name ?? '—' }}</td>
                                        <td class="text-end font-monospace">{{ number_format((float) ($batch->manual_capacity_per_hour ?? 0), 2) }}</td>
                                        <td>
                                            @if ($batch->active)
                                                <span class="badge bg-soft-success text-success">{{ __('production.active') }}</span>
                                            @else
                                                <span class="badge bg-soft-secondary text-secondary">{{ __('production.inactive') }}</span>
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="4" class="text-center py-3 text-muted">No manual production batches configured.</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
