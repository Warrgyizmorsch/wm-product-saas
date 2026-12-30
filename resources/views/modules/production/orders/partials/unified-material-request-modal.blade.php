{{-- Unified Material Request Modal (opened from BOTH Material Status and Material Requisition tabs — no internal tabs) --}}
<x-ui.modal id="sendMaterialRequestModal" title="Request Materials — {{ $order->order_number }}" size="xl" class="text-start"
    :formAction="route('production.orders.send-material-request', $order->id)">
    <div class="bg-soft-primary p-2.5 rounded mb-3 border border-primary-subtle fs-12 d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div>
            <strong class="text-primary font-monospace">{{ $order->order_number }}</strong>
            <span class="text-muted mx-1">·</span>
            <strong class="text-dark">{{ $order->product?->name }}</strong>
            <span class="text-muted font-monospace fs-11">({{ $order->product?->sku }})</span>
        </div>
        <div class="text-muted fs-11">
            <i class="feather-info me-1 text-info"></i>Quantities auto-classify: <strong>Planned → Replenish → Additional</strong> (no double-requesting reserved or open slips).
        </div>
    </div>

    @if(!isset($materialRequestLines) || $materialRequestLines->isEmpty())
        <div class="text-muted fs-12 fst-italic">{{ __('production.no_planned_materials') }}</div>
    @else
        <div class="d-flex flex-wrap align-items-center gap-3 mb-2">
            <label class="d-flex align-items-center gap-1 fs-12 mb-0 c-pointer">
                <input type="checkbox" class="form-check-input mt-0" id="smrSelectAll"> {{ __('production.select_all') }}
            </label>
            <input type="text" name="notes" class="form-control form-control-sm" style="max-width:340px" maxlength="500"
                placeholder="{{ __('production.note_for_store') }}">
        </div>
        <div class="table-responsive border rounded">
            <table class="table table-sm table-hover align-middle fs-12 mb-0">
                <thead class="bg-light text-uppercase fs-10 fw-semibold text-muted">
                    <tr>
                        <th style="width:36px" class="text-center"></th>
                        <th>Material / Component</th>
                        <th class="text-center" style="width:82px">Planned</th>
                        <th class="text-center" style="width:82px" title="Extra BOM material needed for NCR scrap replenishment">Replenish</th>
                        <th class="text-center" style="width:128px" title="Planned / Replenish / Additional already requested">Already Req.</th>
                        <th class="text-center" style="width:90px" title="Reserved by Inventory Manager, not yet issued">Reserved</th>
                        <th class="text-center" style="width:82px">Issued</th>
                        <th class="text-center" style="width:86px" title="Uncovered need after issued, reserved, and open unissued requests">Shortage</th>
                        <th class="text-center" style="width:115px">Request Qty</th>
                        <th style="width:140px">Notes</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($materialRequestLines as $idx => $smr)
                        @php
                            $smrRes = $smr['reservation'];
                            $uomLabel = $smrRes->uom?->code ?? $smrRes->product?->uom?->code ?? 'PCS';
                            $defaultReqQty = $smr['shortage'] > 0 ? $smr['shortage'] : 0;
                        @endphp
                        <tr>
                            <td class="text-center">
                                <input type="hidden" name="items[{{ $idx }}][product_id]" value="{{ $smr['product_id'] }}">
                                <input type="checkbox" class="form-check-input smr-check" name="items[{{ $idx }}][selected]" value="1"
                                    @checked($defaultReqQty > 0)>
                            </td>
                            <td>
                                <div class="fw-semibold text-dark fs-12">{{ $smrRes->product?->name }}</div>
                                <span class="text-muted font-monospace fs-10">{{ $smrRes->product?->sku }} · {{ $uomLabel }}</span>
                            </td>
                            <td class="text-center font-monospace">{{ qty_format($smr['planned']) }}</td>
                            <td class="text-center font-monospace {{ $smr['replenish'] > 0 ? 'text-warning fw-bold' : 'text-muted' }}">
                                {{ $smr['replenish'] > 0 ? '+' . qty_format($smr['replenish']) : '—' }}
                            </td>
                            <td class="text-center font-monospace fs-11">
                                @if($smr['total_requested'] > 0)
                                    <span class="fw-semibold text-primary">{{ qty_format($smr['total_requested']) }}</span>
                                    <div class="fs-10 text-muted">
                                        @if($smr['requested'] > 0)P:{{ qty_format($smr['requested']) }} @endif
                                        @if($smr['requested_replenish'] > 0)R:{{ qty_format($smr['requested_replenish']) }} @endif
                                        @if($smr['requested_additional'] > 0)A:{{ qty_format($smr['requested_additional']) }} @endif
                                    </div>
                                    @if($smr['requested_open'] > 0)
                                        <span class="badge bg-soft-info text-info fs-9">Open: {{ qty_format($smr['requested_open']) }}</span>
                                    @endif
                                @else
                                    <span class="text-muted">—</span>
                                @endif
                            </td>
                            <td class="text-center font-monospace {{ $smr['reserved'] > 0 ? 'text-info fw-bold' : 'text-muted' }}">
                                {{ $smr['reserved'] > 0 ? qty_format($smr['reserved']) : '—' }}
                            </td>
                            <td class="text-center font-monospace {{ $smr['issued'] > 0 ? 'text-success fw-bold' : 'text-muted' }}">
                                {{ $smr['issued'] > 0 ? qty_format($smr['issued']) : '—' }}
                            </td>
                            <td class="text-center font-monospace fw-bold {{ $smr['shortage'] > 0 ? 'text-danger' : 'text-success' }}">
                                {{ $smr['shortage'] > 0 ? qty_format($smr['shortage']) : '0' }}
                            </td>
                            <td>
                                <input type="number" step="0.0001" min="0" name="items[{{ $idx }}][quantity]"
                                    value="{{ $defaultReqQty > 0 ? $defaultReqQty : 0 }}"
                                    class="form-control form-control-sm text-center font-monospace smr-qty">
                            </td>
                            <td>
                                <input type="text" name="items[{{ $idx }}][notes]" class="form-control form-control-sm"
                                    placeholder="Optional note">
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
    <x-slot name="footer">
        <button type="button" class="btn btn-light-brand" data-bs-dismiss="modal">{{ __('production.cancel') }}</button>
        <button type="submit" class="btn btn-primary fw-bold" id="smrSubmit">
            <i class="feather-send me-1"></i>Send Material Request
        </button>
    </x-slot>
</x-ui.modal>
<script>
    document.addEventListener('DOMContentLoaded', function () {
        const modal = document.getElementById('sendMaterialRequestModal');
        if (!modal) { return; }
        const checks = Array.from(modal.querySelectorAll('.smr-check'));
        const submit = modal.querySelector('#smrSubmit');
        const all = modal.querySelector('#smrSelectAll');
        const refresh = () => { if (submit) { submit.disabled = !checks.some(c => c.checked); } };
        checks.forEach(c => c.addEventListener('change', refresh));
        if (all) { all.addEventListener('change', () => { checks.forEach(c => { c.checked = all.checked; }); refresh(); }); }
        refresh();
    });
</script>
