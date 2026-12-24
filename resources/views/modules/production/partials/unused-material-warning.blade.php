@php
    $unusedItems = collect();
    if ($order && ($order->status === 'completed' || (method_exists($order, 'isCompleted') && $order->isCompleted()))) {
        $checkOp = $order->relationLoaded('operations')
            ? $order->operations->whereNull('rework_order_id')->first()
            : $order->operations()->whereNull('rework_order_id')->first();
        if ($checkOp) {
            $resList = $order->relationLoaded('reservations')
                ? $order->reservations
                : $order->reservations()->with(['product.uom', 'uom'])->get();
            foreach ($resList as $r) {
                if ((float) $r->quantity_issued <= 0) {
                    continue;
                }
                $bal = $checkOp->getMaterialBalance((int) $r->product_id);
                if (($bal['remaining_qty'] ?? 0.0) > 0.0001) {
                    $unusedItems->push([
                        'name' => $r->product?->name ?? ('Product #' . $r->product_id),
                        'qty' => (float) $bal['remaining_qty'],
                        'uom' => $r->uom?->code ?? $r->product?->uom?->code ?? '',
                    ]);
                }
            }
        }
    }
@endphp

@if($unusedItems->isNotEmpty())
    <div class="alert alert-warning border border-warning-subtle d-flex flex-wrap align-items-center justify-content-between gap-2 py-2.5 px-3 mb-3 fs-12">
        <div>
            <i class="feather-alert-triangle me-1.5"></i>
            <strong>Unused issued material remaining:</strong>
            {{ $unusedItems->map(fn ($i) => qty_format($i['qty']) . ' ' . $i['uom'] . ' of ' . $i['name'])->implode(', ') }}.
            Return to store or log as Extra Used / Scrap / Offcut so inventory and WIP cost stay accurate.
        </div>
        <a href="{{ route('production.mes.dashboard') }}" class="btn btn-xs btn-warning text-dark fw-semibold">
            <i class="feather-package me-1"></i>Open MES Disposition
        </a>
    </div>
@endif
