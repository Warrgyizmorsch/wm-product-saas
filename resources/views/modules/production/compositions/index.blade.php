@extends('layouts.duralux')

@section('title', __('production.composition_approvals') . ' | SaaS ERP')
@section('page-title', __('production.composition_approvals'))
@section('breadcrumb', __('production.composition_approvals'))

@section('content')
<div class="erp-single-panel">
    @if(session('success'))<div class="alert alert-success py-2 fs-12">{{ session('success') }}</div>@endif
    @if(session('error'))<div class="alert alert-danger py-2 fs-12">{{ session('error') }}</div>@endif

    <div class="d-flex align-items-center mb-3">
        <h5 class="fw-bold text-dark mb-0">{{ __('production.composition_approvals') }}</h5>
        <div class="ms-auto btn-group btn-group-sm">
            <a href="{{ route('production.compositions.index') }}" class="btn btn-outline-primary {{ $show === 'pending' ? 'active' : '' }}">{{ __('production.composition_status_pending') }}</a>
            <a href="{{ route('production.compositions.index', ['show' => 'all']) }}" class="btn btn-outline-primary {{ $show === 'all' ? 'active' : '' }}">{{ __('production.composition_all') }}</a>
        </div>
    </div>

    @php $q4 = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.') ?: '0'; @endphp
    <div class="table-responsive">
        <table class="table table-hover align-middle fs-12">
            <thead>
                <tr>
                    <th>{{ __('production.order_number') }}</th>
                    <th>{{ __('production.product') }}</th>
                    <th>{{ __('production.composition_version') }}</th>
                    <th class="text-end">{{ __('production.composition_qty') }}</th>
                    <th>{{ __('production.composition_components') }}</th>
                    <th>{{ __('production.composition_reason') }}</th>
                    <th>{{ __('production.composition_submitted') }}</th>
                    <th>{{ __('production.status') }}</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                @forelse($compositions as $c)
                    <tr>
                        <td><a href="{{ route('production.orders.show', $c->production_order_id) }}" class="fw-bold">{{ $c->order?->order_number }}</a></td>
                        <td>{{ $c->order?->product?->name }}</td>
                        <td>v{{ $c->version }}</td>
                        <td class="text-end">{{ $q4($c->quantity) }}</td>
                        <td>
                            @foreach($c->items as $it)
                                <div>{{ $it->material?->name ?? '#' . $it->material_id }} — {{ $it->percentage !== null ? $q4($it->percentage) . '%' : $q4($it->quantity) }}</div>
                            @endforeach
                        </td>
                        <td><div style="min-width:200px;max-width:280px;white-space:normal;word-break:break-word">{{ $c->reason }}</div></td>
                        <td class="text-nowrap">{{ $c->submitter?->name }}<br><span class="text-muted">{{ $c->submitted_at?->format('d M Y H:i') }}</span></td>
                        <td><span class="badge bg-{{ ['pending' => 'warning', 'approved' => 'success', 'rejected' => 'danger'][$c->status] ?? 'secondary' }}">{{ __('production.composition_status_' . $c->status) }}</span></td>
                        <td class="text-nowrap">
                            <a href="{{ route('production.orders.show', $c->production_order_id) }}#composition-panel" class="btn btn-xs btn-light border">{{ __('production.view') ?: 'View' }}</a>
                            @if($c->order && $c->isPending())
                                @can('approveComposition', $c->order)
                                    <form method="POST" action="{{ route('production.compositions.approve', $c->id) }}" class="d-inline" onsubmit="return confirm('{{ __('production.composition_confirm_approve') }}')">
                                        @csrf <button class="btn btn-xs btn-success">{{ __('production.composition_approve') }}</button>
                                    </form>
                                    <form method="POST" action="{{ route('production.compositions.reject', $c->id) }}" class="d-inline-flex gap-1"
                                          onsubmit="var n = prompt('{{ __('production.composition_note_required') }}'); if (!n) { return false; } this.note.value = n;">
                                        @csrf <input type="hidden" name="note"> <button class="btn btn-xs btn-outline-danger">{{ __('production.composition_reject') }}</button>
                                    </form>
                                @endcan
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="9" class="text-center text-muted py-4">{{ __('production.composition_none') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    {{ $compositions->links() }}
</div>
@endsection
