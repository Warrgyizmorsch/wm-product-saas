{{--
    P2-01 — the one-time composition(s) of this order: status, approve / reject (permission), Revise after a rejection, every version with
    its lines, and a "Compare with BOM" view per version (hidden until clicked).
--}}
@php
    $order->loadMissing(['compositions.items.material', 'compositions.submitter', 'compositions.decider', 'bom.items.material']);
    $versions = $order->compositions; // newest first
    $current = $versions->firstWhere('id', $order->current_composition_id) ?? $versions->first();
    $bomItems = $order->bom?->items ?? collect();
    $bomBase = (float) ($order->bom?->base_quantity ?: 1);
    $q4 = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.') ?: '0';
    $badge = ['pending' => 'warning', 'approved' => 'success', 'rejected' => 'danger'];
@endphp
@if($order->has_custom_composition && $versions->isNotEmpty())
<div class="card border-warning mb-4" id="composition-panel">
    <div class="card-header bg-soft-warning d-flex align-items-center gap-2 py-2">
        <i class="feather-sliders"></i>
        <span class="fw-bold">{{ __('production.composition_title') }}</span>
        <span class="badge bg-{{ $badge[$current->status] ?? 'secondary' }}">v{{ $current->version }} · {{ __('production.composition_status_' . $current->status) }}</span>
    </div>
    <div class="card-body">
        @if($order->awaitsCompositionDecision())
            <div class="alert alert-warning py-2 fs-12">{{ __('production.composition_waiting') }}</div>
            @can('approveComposition', $order)
                <div class="d-flex flex-wrap gap-3 align-items-start mb-3">
                    <form method="POST" action="{{ route('production.compositions.approve', $current->id) }}" class="d-flex gap-2">
                        @csrf
                        <input type="text" name="note" class="form-control form-control-sm" style="width:260px" placeholder="{{ __('production.composition_note_optional') }}">
                        <button class="btn btn-success btn-sm" onclick="return confirm('{{ __('production.composition_confirm_approve') }}')"><i class="feather-check me-1"></i>{{ __('production.composition_approve') }}</button>
                    </form>
                    <form method="POST" action="{{ route('production.compositions.reject', $current->id) }}" class="d-flex gap-2">
                        @csrf
                        <input type="text" name="note" required class="form-control form-control-sm" style="width:260px" placeholder="{{ __('production.composition_note_required') }}">
                        <button class="btn btn-outline-danger btn-sm"><i class="feather-x me-1"></i>{{ __('production.composition_reject') }}</button>
                    </form>
                </div>
            @endcan
        @elseif($order->compositionRejected())
            <div class="alert alert-danger py-2 fs-12 mb-3">
                <strong>{{ __('production.composition_rejected_note') }}:</strong> {{ $current->decision_note }}
            </div>
            @can('reviseComposition', $order)
                @include('modules.production.orders.partials.composition-modal', [
                    'compMode' => 'revise',
                    'compAction' => route('production.orders.composition.revise', $order->id),
                    'compTargetId' => $order->product_id,
                    'compPrefill' => [
                        'mode' => $current->entry_mode,
                        'reason' => $current->reason,
                        'quantity' => (float) $current->quantity,
                        'items' => $current->items->map(fn ($i) => ['material_id' => $i->material_id, 'percentage' => $i->percentage, 'quantity' => $i->quantity])->values()->all(),
                    ],
                ])
            @endcan
        @elseif($current->isApproved())
            <div class="alert alert-success py-2 fs-12 mb-3">{{ __('production.composition_approved_note') }}</div>
        @endif

        <div class="fw-semibold fs-12 text-uppercase text-muted mb-2">{{ __('production.composition_versions') }}</div>
        @foreach($versions as $v)
            <div class="border rounded mb-2" x-data="{ open: {{ $loop->first ? 'true' : 'false' }}, compare: false }">
                <div class="d-flex align-items-center gap-2 px-3 py-2 bg-light" style="cursor:pointer" @click="open = !open">
                    <strong>v{{ $v->version }}</strong>
                    <span class="badge bg-{{ $badge[$v->status] ?? 'secondary' }}">{{ __('production.composition_status_' . $v->status) }}</span>
                    <span class="fs-12 text-muted">{{ __('production.composition_mode_' . ($v->entry_mode === 'percentage' ? 'pct' : 'manual')) }} · {{ $q4($v->quantity) }} · {{ $v->submitter?->name }} · {{ $v->submitted_at?->format('d M Y H:i') }}</span>
                    <i class="feather-chevron-down ms-auto"></i>
                </div>
                <div class="p-3" x-show="open" x-cloak>
                    <div class="fs-12 mb-2"><strong>{{ __('production.composition_reason') }}:</strong> {{ $v->reason }}</div>
                    @if($v->decided_at)
                        <div class="fs-12 mb-2"><strong>{{ $v->isApproved() ? __('production.composition_status_approved') : __('production.composition_status_rejected') }}:</strong>
                            {{ $v->decider?->name }} · {{ $v->decided_at->format('d M Y H:i') }}@if($v->decision_note) — {{ $v->decision_note }}@endif</div>
                    @endif
                    <table class="table table-sm fs-12 mb-2" x-show="!compare">
                        <thead class="text-muted text-uppercase fs-11"><tr>
                            <th>{{ __('production.component_name') }}</th><th class="text-end">%</th><th class="text-end">{{ __('production.composition_line_qty') }}</th><th class="text-end">kg</th>
                        </tr></thead>
                        <tbody>
                            @foreach($v->items as $it)
                                <tr>
                                    <td>{{ $it->material?->name ?? '#' . $it->material_id }}</td>
                                    <td class="text-end">{{ $it->percentage !== null ? $q4($it->percentage) : '—' }}</td>
                                    <td class="text-end">{{ $q4($it->quantity) }}</td>
                                    <td class="text-end">{{ $q4($it->weight_kg) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    {{-- Compare with the BOM template: scaled to the quantity of this version, primary materials of the BOM --}}
                    @php
                        $scale = (float) $v->quantity / $bomBase;
                        $ids = $bomItems->pluck('material_id')->merge($v->items->pluck('material_id'))->unique();
                    @endphp
                    <table class="table table-sm fs-12 mb-2" x-show="compare" x-cloak>
                        <thead class="text-muted text-uppercase fs-11"><tr>
                            <th>{{ __('production.component_name') }}</th>
                            <th class="text-end">{{ __('production.composition_compare_bom') }}</th>
                            <th class="text-end">{{ __('production.composition_compare_new') }}</th>
                        </tr></thead>
                        <tbody>
                            @foreach($ids as $mid)
                                @php
                                    $b = $bomItems->firstWhere('material_id', $mid);
                                    $n = $v->items->firstWhere('material_id', $mid);
                                    $name = $b?->material?->name ?? $n?->material?->name ?? '#' . $mid;
                                @endphp
                                <tr>
                                    <td>{{ $name }}</td>
                                    <td class="text-end">{{ $b ? $q4((float) $b->quantity * $scale) : '—' }}</td>
                                    <td class="text-end">{{ $n ? $q4($n->quantity) : '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    <button type="button" class="btn btn-xs btn-light border" @click="compare = !compare"
                            x-text="compare ? @js(__('production.composition_hide_compare')) : @js(__('production.composition_show_compare'))"></button>
                </div>
            </div>
        @endforeach
    </div>
</div>
@endif
