@extends('layouts.duralux')

@section('title', 'Scrap Decided on NCRs | SaaS ERP')
@section('page-title', 'Scrap Register')
@section('breadcrumb', 'Scrap')

@section('content')
    {{-- QU-05: the scrap decided on NCRs. No manual entry and no approval step (Q-3) — scrap is decided on the NCR page. --}}
    <div class="erp-single-panel bg-white">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
            <p class="text-muted fs-12 mb-0"><i class="feather-info me-1"></i>Scrap is decided on the NCR of a failed QC (or of a subcontract receipt). This list shows every unit scrapped that way.</p>
            <a href="{{ route('inventory.scrap.index') }}" class="btn btn-sm btn-primary fw-semibold">
                <i class="feather-trash-2 me-1"></i>Open Scrap Inventory &amp; Disposal
            </a>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle fs-13">
                <thead class="table-light">
                    <tr><th>Date</th><th>NCR</th><th>Production order &amp; product</th><th>Operation</th><th class="text-end">Units</th><th>Reason</th></tr>
                </thead>
                <tbody>
                    @forelse($scraps as $scr)
                        <tr>
                            <td class="text-nowrap">{{ optional($scr->recorded_at ?? $scr->created_at)->format('d/m/Y H:i') }}</td>
                            <td>
                                @if($scr->ncr)
                                    <a href="{{ route('production.ncrs.show', $scr->ncr->id) }}" class="font-monospace text-danger">{{ $scr->ncr->ncr_number }}</a>
                                @else — @endif
                            </td>
                            <td>
                                @if($scr->order)
                                    <a href="{{ route('production.orders.show', $scr->order->id) }}" class="fw-bold text-primary">{{ $scr->order->order_number }}</a>
                                    <div class="text-muted fs-11">{{ $scr->product?->name ?? $scr->order->product?->name }}</div>
                                @else — @endif
                            </td>
                            <td>{{ $scr->operation ? trim($scr->operation->operation_number . ' ' . $scr->operation->name) : 'Whole order (final QC)' }}</td>
                            <td class="text-end font-monospace">{{ qty_format($scr->quantity) }}</td>
                            <td>{{ $scr->reason }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="text-center py-4 text-muted">No scrap decided on NCRs yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <x-ui.pagination :paginator="$scraps" />
    </div>
@endsection
