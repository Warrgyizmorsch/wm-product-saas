<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Scrap Gate Pass — {{ $disposal->disposal_number }}</title>
    <style>
        body { font-family: system-ui, -apple-system, Segoe UI, Roboto, sans-serif; color: #111827; margin: 24px; font-size: 13px; }
        .sheet { max-width: 820px; margin: 0 auto; border: 1px solid #d1d5db; padding: 24px; }
        .header { display: flex; justify-content: space-between; align-items: flex-start; border-bottom: 2px solid #111827; padding-bottom: 12px; margin-bottom: 16px; }
        h1 { font-size: 20px; margin: 0 0 4px; }
        .muted { color: #6b7280; font-size: 12px; }
        .grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 8px 24px; margin-bottom: 16px; }
        table { width: 100%; border-collapse: collapse; margin-top: 8px; }
        th, td { border: 1px solid #d1d5db; padding: 8px; text-align: left; }
        th { background: #f3f4f6; font-size: 11px; text-transform: uppercase; letter-spacing: .03em; }
        .text-right { text-align: right; }
        .mono { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; }
        .sigs { display: grid; grid-template-columns: repeat(3, 1fr); gap: 24px; margin-top: 48px; text-align: center; }
        .sig-line { border-top: 1px solid #111827; padding-top: 6px; font-size: 12px; color: #374151; }
        .no-print { text-align: right; max-width: 820px; margin: 0 auto 12px; }
        @media print { .no-print { display: none; } body { margin: 0; } .sheet { border: none; padding: 0; } }
    </style>
</head>
<body>
@php
    $fmtQty = fn($v) => rtrim(rtrim(number_format((float)$v, 4, '.', ''), '0'), '.') ?: '0';
@endphp
<div class="no-print">
    <button onclick="window.print()" style="padding:6px 14px;cursor:pointer;">Print Gate Pass</button>
</div>
<div class="sheet">
    <div class="header">
        <div>
            <h1>SCRAP GATE PASS</h1>
            <div class="muted">{{ $disposal->mode === 'sold' ? 'Sale of Scrap' : 'Disposal / Write-Off Memo' }}</div>
        </div>
        <div style="text-align:right;">
            <div class="mono" style="font-size:16px;font-weight:700;">{{ $disposal->disposal_number }}</div>
            <div class="muted">Date: {{ $disposal->disposal_date?->format('d/m/Y') }}</div>
            <div class="muted">Status: {{ $disposal->isDispatched() ? 'Dispatched' : 'Pending Pickup' }}</div>
        </div>
    </div>

    <div class="grid">
        <div><strong>{{ $disposal->mode === 'sold' ? 'Buyer / Customer:' : 'Disposal Reason:' }}</strong> {{ $disposal->mode === 'sold' ? ($disposal->customer?->name ?? '—') : ($disposal->reason ?? '—') }}</div>
        <div><strong>Gate Pass #:</strong> {{ $disposal->gate_pass_no ?: '—' }}</div>
        <div><strong>Vehicle #:</strong> {{ $disposal->vehicle_no ?: '—' }}</div>
        <div><strong>Invoice #:</strong> {{ $disposal->invoice?->invoice_number ?: '—' }}</div>
        <div><strong>Prepared By:</strong> {{ $disposal->creator?->name ?? 'System' }}</div>
        <div><strong>Dispatched At:</strong> {{ $disposal->dispatched_at ? $disposal->dispatched_at->format('d/m/Y H:i') : '—' }}</div>
    </div>

    <table>
        <thead>
            <tr>
                <th>#</th>
                <th>Product</th>
                <th>Scrap Batches</th>
                <th class="text-right">Quantity</th>
            </tr>
        </thead>
        <tbody>
            @foreach($disposal->lines as $idx => $line)
                @php $uom = $line->product?->uom?->code ?? ''; @endphp
                <tr>
                    <td>{{ $idx + 1 }}</td>
                    <td>{{ $line->product?->name ?? ('Product #' . $line->product_id) }}</td>
                    <td class="mono">
                        @foreach($line->allocations as $alloc)
                            {{ $alloc->scrapStock?->scrap_code ?? ('#' . $alloc->scrap_stock_id) }} ({{ $fmtQty($alloc->quantity) }}){{ !$loop->last ? ', ' : '' }}
                        @endforeach
                    </td>
                    <td class="text-right mono"><strong>{{ $fmtQty($line->quantity) }} {{ $uom }}</strong></td>
                </tr>
            @endforeach
        </tbody>
    </table>

    @if($disposal->notes)
        <p style="margin-top:16px;"><strong>Notes:</strong> {{ $disposal->notes }}</p>
    @endif

    <div class="sigs">
        <div class="sig-line">Prepared By</div>
        <div class="sig-line">Security / Gate Officer</div>
        <div class="sig-line">Receiver / Driver Signature</div>
    </div>
</div>
</body>
</html>
