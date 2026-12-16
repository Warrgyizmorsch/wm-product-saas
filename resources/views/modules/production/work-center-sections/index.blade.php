@extends('layouts.duralux')

@section('title', 'Work Center Sections | SaaS ERP')
@section('page-title', 'Work Center Sections')
@section('breadcrumb', 'Work Center Sections')

@section('page-actions')
    <div class="d-flex align-items-center gap-2">
        <a href="{{ route('production.work-centers.index') }}" class="btn btn-light-brand btn-sm">
            <i class="feather-arrow-left me-1"></i>{{ __('production.work_centers') }}
        </a>
    </div>
@endsection

@section('content')
    <div class="erp-single-panel">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
            <h5 class="fw-bold text-dark mb-0">Work Center Sections</h5>
            <form method="GET" action="{{ route('production.work-center-sections.index') }}" class="d-flex flex-wrap gap-2 ms-auto">
                <input type="text"
                       name="search"
                       value="{{ $filters['search'] ?? '' }}"
                       class="form-control form-control-sm"
                       style="width: 200px;"
                       placeholder="Search code or name...">
                <select name="work_center_id" class="form-select form-select-sm" style="width: 210px;">
                    <option value="">All Work Centers</option>
                    @foreach ($workCenters as $wc)
                        <option value="{{ $wc->id }}" {{ (string) ($filters['work_center_id'] ?? '') === (string) $wc->id ? 'selected' : '' }}>
                            {{ $wc->code ? "{$wc->code} - {$wc->name}" : $wc->name }}
                        </option>
                    @endforeach
                </select>
                <select name="status" class="form-select form-select-sm" style="width: 140px;">
                    <option value="">All Statuses</option>
                    <option value="active" {{ ($filters['status'] ?? '') === 'active' ? 'selected' : '' }}>{{ __('production.active') }}</option>
                    <option value="inactive" {{ ($filters['status'] ?? '') === 'inactive' ? 'selected' : '' }}>{{ __('production.inactive') }}</option>
                </select>
                <button type="submit" class="btn btn-sm btn-primary">Filter</button>
                @if (!empty($filters['search']) || !empty($filters['work_center_id']) || !empty($filters['status']))
                    <a href="{{ route('production.work-center-sections.index') }}" class="btn btn-sm btn-light">Reset</a>
                @endif
            </form>
        </div>

        <div class="table-responsive">
            <x-ui.odoo-form-ui type="table">
                <thead>
                    <tr>
                        <th style="width: 14%">Code</th>
                        <th style="width: 24%">Section Name</th>
                        <th style="width: 24%">Work Center</th>
                        <th style="width: 10%" class="text-center">{{ __('production.machines') }}</th>
                        <th style="width: 12%">{{ __('production.status') }}</th>
                        <th style="width: 16%" class="text-end">{{ __('production.actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($sections as $section)
                        <tr>
                            <td>
                                <a href="{{ route('production.work-center-sections.show', $section->id) }}" class="fw-bold text-primary">
                                    {{ $section->code }}
                                </a>
                            </td>
                            <td>
                                <div class="fw-semibold text-dark">{{ $section->name }}</div>
                                @if ($section->description)
                                    <small class="text-muted">{{ \Illuminate\Support\Str::limit($section->description, 60) }}</small>
                                @endif
                            </td>
                            <td>
                                @if ($section->workCenter)
                                    <a href="{{ route('production.work-centers.show', $section->work_center_id) }}" class="text-dark fw-medium">
                                        {{ $section->workCenter->code ? "{$section->workCenter->code} - {$section->workCenter->name}" : $section->workCenter->name }}
                                    </a>
                                @else
                                    <span class="text-muted">—</span>
                                @endif
                            </td>
                            <td class="text-center">
                                <span class="badge bg-soft-info text-info rounded-pill px-2 py-1 fw-bold">
                                    {{ (int) ($section->machines_count ?? 0) }}
                                </span>
                            </td>
                            <td>
                                @if ($section->status === \App\Domains\Production\Models\WorkCenterSection::STATUS_ACTIVE)
                                    <span class="erp-badge-active">{{ __('production.active') }}</span>
                                @else
                                    <span class="badge bg-soft-danger text-danger rounded-pill px-2 py-1">{{ __('production.inactive') }}</span>
                                @endif
                            </td>
                            <td class="text-end">
                                <a href="{{ route('production.work-center-sections.show', $section->id) }}" class="btn btn-xs btn-light-brand">
                                    View
                                </a>
                                @if ($section->work_center_id)
                                    <a href="{{ route('production.work-centers.show', $section->work_center_id) }}" class="btn btn-xs btn-outline-primary">
                                        Manage in Work Center
                                    </a>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="text-center py-4 text-muted">No work center sections found.</td>
                        </tr>
                    @endforelse
                </tbody>
            </x-ui.odoo-form-ui>
        </div>

        @if ($sections->hasPages())
            <div class="mt-3">
                {{ $sections->links() }}
            </div>
        @endif
    </div>
@endsection
