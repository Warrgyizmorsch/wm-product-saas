@extends('layouts.duralux')

@section('title', 'DCS Tags | SaaS ERP')
@section('page-title', 'DCS Tags')
@section('breadcrumb', 'DCS / Plant Data')

@section('page-actions')
    <a href="{{ route('production.dcs.tags.create') }}" class="btn btn-primary"><i class="feather-plus me-2"></i>New Tag</a>
@endsection

@section('content')
    @php $fmt = fn ($v) => $v === null ? '-' : format_decimal($v, 4, ','); @endphp
    <div class="erp-single-panel bg-white">
        @include('modules.production.dcs._nav', ['active' => 'tags'])
        <p class="text-muted fs-12">The instrument list of PDF 6.3. Each tag points to the instrument already loaded as a machine, so calibration and maintenance stay on the machine.</p>
        <div class="table-responsive">
            <table class="table table-hover align-middle fs-13 mb-0">
                <thead class="bg-light text-muted">
                    <tr><th>Tag</th><th>Parameter</th><th>Machine</th><th>Product</th><th>Normal band</th><th>Alarm low / high</th><th>Calibration factor</th><th>Hourly sheet</th><th>Status</th><th></th></tr>
                </thead>
                <tbody>
                    @forelse($tags as $t)
                        <tr>
                            <td class="fw-bold text-primary">{{ $t->code }}<div class="fs-11 text-muted fw-normal">{{ $t->name }}</div></td>
                            <td>{{ $t->parameterLabel() }} <span class="text-muted">({{ $t->unit }})</span></td>
                            <td>{{ $t->machine?->code ?? '-' }}</td>
                            <td>{{ $t->product?->name ?? '-' }}</td>
                            <td>{{ $fmt($t->normal_min) }} to {{ $fmt($t->normal_max) }}</td>
                            <td>{{ $fmt($t->alarm_low) }} / {{ $fmt($t->alarm_high) }}</td>
                            <td>{{ $fmt($t->correction_factor) }}@if($t->correction_effective_from && (float) $t->correction_factor !== 1.0)<div class="fs-11 text-muted">from {{ $t->correction_effective_from->format('d M Y') }}</div>@endif</td>
                            <td>{!! $t->in_hourly_sheet ? '<span class="badge bg-soft-success text-success">Yes</span>' : '<span class="badge bg-soft-secondary text-muted">No</span>' !!}</td>
                            <td>{!! $t->is_active ? '<span class="badge bg-soft-success text-success">Active</span>' : '<span class="badge bg-soft-secondary text-muted">Inactive</span>' !!}</td>
                            <td class="text-end"><a href="{{ route('production.dcs.tags.edit', $t->id) }}" class="btn btn-outline-secondary btn-xs"><i class="feather-edit-2"></i></a></td>
                        </tr>
                    @empty
                        <tr><td colspan="10" class="text-center text-muted py-4">No tag yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endsection
