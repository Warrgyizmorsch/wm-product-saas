@extends('layouts.duralux')

@section('title', 'Joint Production Runs | SaaS ERP')
@section('page-title', 'Joint Production Runs')
@section('breadcrumb', 'Production')

@section('content')
    @php $fmt = fn ($v) => $v === null ? '-' : format_decimal($v, 4, ','); @endphp
    @if(session('success'))<x-ui.toast :auto="true" type="success" title="{{ session('success') }}" />@endif
    @if(session('error'))<x-ui.toast :auto="true" type="error" title="{{ session('error') }}" />@endif

    <div class="erp-single-panel bg-white">
        <div class="d-flex justify-content-between align-items-center mb-3">
            <p class="text-muted fs-13 mb-0">One input, several outputs by yield %. Material is requested and issued per shift from a tank; each shift's output is posted into its tank.</p>
            <a href="{{ route('production.joint.create') }}" class="btn btn-sm btn-primary"><i class="feather-plus me-1"></i>New joint run</a>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle fs-13 mb-0">
                <thead class="bg-light text-muted">
                    <tr><th>Run</th><th>Input</th><th class="text-end">Planned MT</th><th>Status</th><th>Started</th><th>Completed</th><th class="text-end">Abnormal loss MT</th><th>Variance approval</th><th></th></tr>
                </thead>
                <tbody>
                    @forelse($runs as $run)
                        <tr>
                            <td class="fw-bold text-primary">{{ $run->run_reference }}</td>
                            <td>{{ $run->inputProduct?->name }}</td>
                            <td class="text-end">{{ $fmt($run->planned_input) }}</td>
                            <td><span class="badge bg-soft-{{ $run->status === 'completed' ? 'success' : ($run->status === 'running' ? 'warning' : 'secondary') }} text-{{ $run->status === 'completed' ? 'success' : ($run->status === 'running' ? 'warning' : 'secondary') }}">{{ ucfirst($run->status) }}</span></td>
                            <td>{{ $run->started_at?->format('d M Y H:i') ?? '-' }}</td>
                            <td>{{ $run->completed_at?->format('d M Y H:i') ?? '-' }}</td>
                            <td class="text-end">{{ $run->status === 'completed' ? $fmt($run->abnormal_loss_qty) : '-' }}</td>
                            <td>{{ $run->variance_status === 'none' ? '-' : ucfirst($run->variance_status) }}</td>
                            <td class="text-end"><a href="{{ route('production.joint.show', $run->production_order_id) }}" class="btn btn-sm btn-light-brand">Open</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="text-center text-muted py-4">No joint run yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endsection
