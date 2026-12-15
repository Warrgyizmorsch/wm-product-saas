<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>{{ $displayTitle }}</title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: DejaVu Sans, sans-serif;
            font-size: 9pt;
            color: #1e293b;
            background: #fff;
            padding: 10mm 8mm;
        }

        /* ── Header ──────────────────────────────────── */
        .report-header {
            border-bottom: 2px solid #1e293b;
            padding-bottom: 6px;
            margin-bottom: 10px;
        }
        .report-header h1 { font-size: 14pt; font-weight: bold; color: #1e293b; }
        .report-header .meta { font-size: 8pt; color: #64748b; margin-top: 4px; }
        .report-header table { width: 100%; }
        .report-header td.right { text-align: right; font-size: 8pt; color: #64748b; vertical-align: top; }

        /* ── Section heading ──────────────────────────── */
        .section-title {
            font-size: 10pt;
            font-weight: bold;
            color: #fff;
            background-color: #1e293b;
            padding: 4px 8px;
            margin: 12px 0 4px 0;
        }

        /* ── Tables ───────────────────────────────────── */
        table.data-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 8pt;
            margin-bottom: 4px;
        }
        table.data-table thead th {
            background-color: #334155;
            color: #fff;
            padding: 4px 5px;
            text-align: left;
            border: 1px solid #475569;
            font-weight: bold;
            white-space: nowrap;
        }
        table.data-table tbody td {
            padding: 3px 5px;
            border: 1px solid #cbd5e1;
            vertical-align: middle;
        }
        table.data-table tbody tr:nth-child(even) td {
            background-color: #f8fafc;
        }
        table.data-table .text-right { text-align: right; }
        table.data-table .text-center { text-align: center; }
        .mono { font-family: monospace; }
        .sub { color: #64748b; font-size: 7.5pt; }
        .val-ok { color: #16a34a; font-weight: bold; }
        .val-bad { color: #dc2626; font-weight: bold; }
        .val-blue { color: #2563eb; font-weight: bold; }
        .val-muted { color: #94a3b8; }

        /* ── KPI strip ────────────────────────────────── */
        .kpi-strip {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 10px;
        }
        .kpi-strip td {
            border: 1px solid #cbd5e1;
            padding: 5px 8px;
            text-align: center;
            background: #f8fafc;
        }
        .kpi-strip .kpi-label {
            font-size: 7pt;
            color: #64748b;
            text-transform: uppercase;
            font-weight: bold;
        }
        .kpi-strip .kpi-value {
            font-size: 13pt;
            font-weight: bold;
            color: #1e293b;
        }
        .kpi-strip .kpi-value.success { color: #16a34a; }
        .kpi-strip .kpi-value.danger  { color: #dc2626; }
        .kpi-strip .kpi-value.primary { color: #2563eb; }
        .kpi-strip .kpi-value.warning { color: #d97706; }

        /* ── Badges ───────────────────────────────────── */
        .badge {
            display: inline-block;
            padding: 2px 5px;
            border-radius: 3px;
            font-size: 7.5pt;
            font-weight: bold;
        }
        .badge-success { background: #dcfce7; color: #15803d; border: 1px solid #86efac; }
        .badge-primary { background: #dbeafe; color: #1d4ed8; border: 1px solid #93c5fd; }
        .badge-info    { background: #e0f2fe; color: #0369a1; border: 1px solid #7dd3fc; }
        .badge-warning { background: #fef3c7; color: #92400e; border: 1px solid #fcd34d; }
        .badge-danger  { background: #fee2e2; color: #b91c1c; border: 1px solid #fca5a5; }
        .badge-dark    { background: #f1f5f9; color: #334155; border: 1px solid #94a3b8; }

        /* ── WIP banner ───────────────────────────────── */
        .wip-banner {
            background: #dbeafe;
            border: 1px solid #93c5fd;
            padding: 5px 8px;
            border-radius: 4px;
            font-size: 8.5pt;
            margin-bottom: 8px;
            color: #1d4ed8;
        }

        /* ── Page break ───────────────────────────────── */
        .page-break { page-break-after: always; }

        /* ── Footer line ──────────────────────────────── */
        .footer {
            position: fixed;
            bottom: 6mm;
            left: 8mm;
            right: 8mm;
            font-size: 7pt;
            color: #94a3b8;
            border-top: 1px solid #e2e8f0;
            padding-top: 3px;
        }
        .footer table { width: 100%; }
        .footer td.right { text-align: right; }
    </style>
</head>
<body>

{{-- Fixed footer on every page --}}
<div class="footer">
    <table>
        <tr>
            <td>SaaS ERP — Manufacturing Intelligence</td>
            <td class="right">Generated: {{ now()->format('d M Y, H:i') }}</td>
        </tr>
    </table>
</div>

{{-- ── Report Header ──────────────────────────────────────── --}}
<div class="report-header">
    <table>
        <tr>
            <td>
                <h1>{{ $displayTitle }}</h1>
                <div class="meta">SaaS Enterprise Manufacturing Intelligence &amp; Analytics</div>
            </td>
            <td class="right">
                @if($type !== 'order-detail')
                    Period: {{ $reportData['period_start'] }} → {{ $reportData['period_end'] }}<br>
                @endif
                Generated: {{ now()->format('d M Y, H:i') }}
            </td>
        </tr>
    </table>
</div>

@if(!empty($pdfTruncated))
    <div class="wip-banner">
        Showing first {{ number_format($pdfTruncated['shown']) }} of {{ number_format($pdfTruncated['total']) }} records in PDF export. Use CSV or Excel export for the full dataset.
    </div>
@endif

{{-- ════════════════════════════════════════════════════════
     ORDER DETAIL
     ════════════════════════════════════════════════════════ --}}
@if($type === 'order-detail')
    @php
        $order = $reportData['order'];
        $statusBadgeClass = match($order['status']) {
            'completed'   => 'badge-success',
            'in_progress' => 'badge-primary',
            'released'    => 'badge-info',
            'closed'      => 'badge-dark',
            'cancelled'   => 'badge-danger',
            default       => 'badge-dark',
        };
    @endphp

    {{-- Order identity --}}
    <table style="width:100%; margin-bottom:8px;">
        <tr>
            <td>
                <strong style="font-size:12pt;">{{ $order['order_number'] }}</strong>
                <span class="badge {{ $statusBadgeClass }}" style="margin-left:6px;">{{ ucfirst(str_replace('_', ' ', $order['status'])) }}</span>
            </td>
            <td style="text-align:right; font-size:8pt; color:#64748b;">
                Created by {{ $order['created_by'] }}<br>
                Planned: {{ $order['start_date'] }} → {{ $order['end_date'] }}
                @if($order['actual_start']) <br>Actual: {{ $order['actual_start'] }} → {{ $order['actual_end'] ?? 'In Progress' }} @endif
            </td>
        </tr>
        <tr>
            <td colspan="2" style="color:#64748b; font-size:8.5pt; padding-top:2px;">
                {{ $order['product_name'] }} &nbsp;|&nbsp; <span style="font-family:monospace;">{{ $order['product_sku'] }}</span>
            </td>
        </tr>
    </table>

    {{-- KPI Strip --}}
    <table class="kpi-strip">
        <tr>
            <td><div class="kpi-label">Planned Qty</div><div class="kpi-value">{{ number_format($order['planned_qty'], 2) }}</div><div style="font-size:7pt;color:#94a3b8;">{{ $order['uom'] }}</div></td>
            <td><div class="kpi-label">Produced</div><div class="kpi-value success">{{ number_format($order['produced_qty'], 2) }}</div><div style="font-size:7pt;color:#94a3b8;">{{ $order['uom'] }}</div></td>
            <td><div class="kpi-label">Scrapped</div><div class="kpi-value {{ $order['scrapped_qty'] > 0 ? 'danger' : '' }}">{{ number_format($order['scrapped_qty'], 2) }}</div><div style="font-size:7pt;color:#94a3b8;">{{ $order['uom'] }}</div></td>
            <td><div class="kpi-label">Rejected</div><div class="kpi-value {{ $order['rejected_qty'] > 0 ? 'warning' : '' }}">{{ number_format($order['rejected_qty'], 2) }}</div><div style="font-size:7pt;color:#94a3b8;">{{ $order['uom'] }}</div></td>
            <td><div class="kpi-label">Completion</div><div class="kpi-value primary">{{ $order['completion_pct'] }}%</div></td>
            <td><div class="kpi-label">Yield</div><div class="kpi-value {{ $order['yield_pct'] >= 95 ? 'success' : ($order['yield_pct'] >= 80 ? 'warning' : 'danger') }}">{{ $order['yield_pct'] }}%</div></td>
        </tr>
    </table>

    {{-- WIP Banner --}}
    @if(!empty($reportData['wip_locations']))
        <div class="wip-banner">
            &#9679; Current WIP Location:
            @foreach($reportData['wip_locations'] as $wip)
                <strong>{{ $wip['operation'] }}</strong>@if($wip['work_center'] !== '—') @ {{ $wip['work_center'] }} @endif
                &mdash; <strong>{{ format_decimal($wip['available'], 4) }}</strong>@if(!$loop->last), @endif
            @endforeach
        </div>
    @endif

    {{-- {{ __('production.cost_estimation_vs_actual') }} --}}
    @if(!empty($reportData['cost_estimation']))
        @php
            $est = $reportData['cost_estimation'];
            $var = (float) ($est['net_variance'] ?? 0);
        @endphp
        <div class="section-title">{{ __('production.cost_estimation_vs_actual') }}</div>
        <table class="data-table" style="margin-bottom: 10px;">
            <thead>
                <tr>
                    <th>Cost Element</th>
                    <th class="text-right">{{ __('production.estimated_planned') }} ({{ active_currency_symbol() }})</th>
                    <th class="text-right">{{ __('production.actual_incurred') }} ({{ active_currency_symbol() }})</th>
                    <th class="text-right">Variance ({{ active_currency_symbol() }})</th>
                    <th class="text-right">{{ __('production.variance_status') }}</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td style="font-weight:600;">{{ __('production.direct_material_cost') }}</td>
                    <td class="text-right">{{ format_currency($est['estimated']['material_cost'] ?? 0, 4) }}</td>
                    <td class="text-right">{{ format_currency($est['actual']['material_cost'] ?? 0, 4) }}</td>
                    <td class="text-right" style="{{ ($est['variance']['material'] ?? 0) > 0 ? 'color:#dc2626;font-weight:bold' : 'color:#16a34a' }}">
                        {{ ($est['variance']['material'] ?? 0) > 0 ? '+' : '' }}{{ format_currency($est['variance']['material'] ?? 0, 4) }}
                    </td>
                    <td class="text-right">{{ ($est['variance']['material'] ?? 0) > 0 ? 'Unfavorable' : 'Favorable' }}</td>
                </tr>
                <tr>
                    <td style="font-weight:600;">{{ __('production.direct_labor_cost') }}</td>
                    <td class="text-right">{{ format_currency($est['estimated']['labor_cost'] ?? 0, 4) }}</td>
                    <td class="text-right">{{ format_currency($est['actual']['labor_cost'] ?? 0, 4) }}</td>
                    <td class="text-right" style="{{ ($est['variance']['labor'] ?? 0) > 0 ? 'color:#dc2626;font-weight:bold' : 'color:#16a34a' }}">
                        {{ ($est['variance']['labor'] ?? 0) > 0 ? '+' : '' }}{{ format_currency($est['variance']['labor'] ?? 0, 4) }}
                    </td>
                    <td class="text-right">{{ ($est['variance']['labor'] ?? 0) > 0 ? 'Unfavorable' : 'Favorable' }}</td>
                </tr>
                <tr>
                    <td style="font-weight:600;">{{ __('production.machine_equipment_cost') }}</td>
                    <td class="text-right">{{ format_currency($est['estimated']['machine_cost'] ?? 0, 4) }}</td>
                    <td class="text-right">{{ format_currency($est['actual']['machine_cost'] ?? 0, 4) }}</td>
                    <td class="text-right" style="{{ ($est['variance']['machine'] ?? 0) > 0 ? 'color:#dc2626;font-weight:bold' : 'color:#16a34a' }}">
                        {{ ($est['variance']['machine'] ?? 0) > 0 ? '+' : '' }}{{ format_currency($est['variance']['machine'] ?? 0, 4) }}
                    </td>
                    <td class="text-right">{{ ($est['variance']['machine'] ?? 0) > 0 ? 'Unfavorable' : 'Favorable' }}</td>
                </tr>
                <tr>
                    <td style="font-weight:600;">{{ __('production.subcontract_cost') }}</td>
                    <td class="text-right">{{ format_currency($est['estimated']['subcontract_cost'] ?? 0, 4) }}</td>
                    <td class="text-right">{{ format_currency($est['actual']['subcontract_cost'] ?? 0, 4) }}</td>
                    <td class="text-right" style="{{ ($est['variance']['subcontract'] ?? 0) > 0 ? 'color:#dc2626;font-weight:bold' : 'color:#16a34a' }}">
                        {{ ($est['variance']['subcontract'] ?? 0) > 0 ? '+' : '' }}{{ format_currency($est['variance']['subcontract'] ?? 0, 4) }}
                    </td>
                    <td class="text-right">{{ ($est['variance']['subcontract'] ?? 0) > 0 ? 'Unfavorable' : 'Favorable' }}</td>
                </tr>
                <tr>
                    <td style="font-weight:600;">{{ __('production.factory_overhead') }}</td>
                    <td class="text-right">{{ format_currency($est['estimated']['overhead_cost'] ?? 0, 4) }}</td>
                    <td class="text-right">{{ format_currency($est['actual']['overhead_cost'] ?? 0, 4) }}</td>
                    <td class="text-right" style="{{ ($est['variance']['overhead'] ?? 0) > 0 ? 'color:#dc2626;font-weight:bold' : 'color:#16a34a' }}">
                        {{ ($est['variance']['overhead'] ?? 0) > 0 ? '+' : '' }}{{ format_currency($est['variance']['overhead'] ?? 0, 4) }}
                    </td>
                    <td class="text-right">{{ ($est['variance']['overhead'] ?? 0) > 0 ? 'Unfavorable' : 'Favorable' }}</td>
                </tr>
                @if(abs((float) ($est['actual']['other_cost'] ?? 0)) > 0)
                    <tr>
                        <td style="font-weight:600;">{{ __('production.other_uncategorized_expenses') }}</td>
                        <td class="text-right">{{ format_currency(0, 4) }}</td>
                        <td class="text-right">{{ format_currency($est['actual']['other_cost'] ?? 0, 4) }}</td>
                        <td class="text-right" style="color:#dc2626;font-weight:bold">+{{ format_currency($est['actual']['other_cost'] ?? 0, 4) }}</td>
                        <td class="text-right">Unfavorable</td>
                    </tr>
                @endif
            </tbody>
            <tfoot>
                <tr style="background:#f1f5f9; font-weight:bold;">
                    <td>{{ __('production.total_production_cost') }}:</td>
                    <td class="text-right">{{ format_currency($est['estimated']['total_cost'] ?? 0, 4) }}</td>
                    <td class="text-right" style="color:#2563eb;">{{ format_currency($est['actual']['total_cost'] ?? 0, 4) }}</td>
                    <td class="text-right" style="{{ $var > 0 ? 'color:#dc2626' : ($var < 0 ? 'color:#16a34a' : '') }}">
                        {{ $var > 0 ? '+' : '' }}{{ format_currency($var, 4) }}
                    </td>
                    <td class="text-right" style="{{ $var > 0 ? 'color:#dc2626' : ($var < 0 ? 'color:#16a34a' : '') }}">
                        {{ $est['variance_status'] ?? ($var > 0 ? 'OVER BUDGET' : 'UNDER BUDGET') }}
                    </td>
                </tr>
            </tfoot>
        </table>
    @endif

    {{-- Operations --}}
    <div class="section-title">{{ __('production.operation_stages') }}</div>
    <table class="data-table">
        <thead>
            <tr>
                <th>Seq</th><th>Operation</th><th>Work Center</th><th>Machine</th><th>Status</th>
                <th class="text-right">Produced</th><th class="text-right">Rejected</th><th class="text-right">Scrapped</th>
                <th class="text-right">Setup<br>Plan/Act (min)</th><th class="text-right">Process<br>Plan/Act (min)</th>
                <th>Started</th><th>Ended</th>
            </tr>
        </thead>
        <tbody>
            @forelse($reportData['operations'] as $op)
                @php
                    $opClass = match($op['status']) {
                        'completed'   => 'badge-success',
                        'running'     => 'badge-primary',
                        'paused'      => 'badge-warning',
                        'ready'       => 'badge-info',
                        default       => 'badge-dark',
                    };
                @endphp
                <tr>
                    <td class="text-center" style="font-family:monospace; color:#64748b;">{{ $op['sequence'] }}</td>
                    <td>
                        {{ $op['name'] }}
                        @if($op['is_external']) <span class="badge badge-warning" style="font-size:6.5pt;">Ext</span> @endif
                        @if($op['quality_required']) <span class="badge badge-info" style="font-size:6.5pt;">QC</span> @endif
                    </td>
                    <td>{{ $op['work_center'] }}</td>
                    <td style="color:#64748b;">{{ $op['machine'] }}</td>
                    <td><span class="badge {{ $opClass }}">{{ ucfirst(str_replace('_', ' ', $op['status'])) }}</span></td>
                    <td class="text-right" style="color:#16a34a; font-weight:bold;">{{ number_format($op['qty_produced'], 2) }}</td>
                    <td class="text-right" style="{{ $op['qty_rejected'] > 0 ? 'color:#d97706;font-weight:bold' : 'color:#94a3b8' }}">{{ number_format($op['qty_rejected'], 2) }}</td>
                    <td class="text-right" style="{{ $op['qty_scrapped'] > 0 ? 'color:#dc2626;font-weight:bold' : 'color:#94a3b8' }}">{{ number_format($op['qty_scrapped'], 2) }}</td>
                    <td class="text-right">
                        <span style="color:#94a3b8;">{{ number_format($op['setup_planned'], 0) }}</span> /
                        <span style="{{ $op['setup_actual'] > $op['setup_planned'] && $op['setup_planned'] > 0 ? 'color:#dc2626;font-weight:bold' : '' }}">{{ number_format($op['setup_actual'], 0) }}</span>
                    </td>
                    <td class="text-right">
                        <span style="color:#94a3b8;">{{ number_format($op['process_planned'], 0) }}</span> /
                        <span style="{{ $op['process_actual'] > $op['process_planned'] && $op['process_planned'] > 0 ? 'color:#dc2626;font-weight:bold' : '' }}">{{ number_format($op['process_actual'], 0) }}</span>
                    </td>
                    <td style="font-size:7.5pt; color:#64748b;">{{ $op['actual_start'] ?? '—' }}</td>
                    <td style="font-size:7.5pt; color:#64748b;">{{ $op['actual_end'] ?? '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="12" class="text-center" style="color:#94a3b8; padding:8px;">{{ __('production.no_routing_operations_found') }}</td></tr>
            @endforelse
        </tbody>
    </table>

    {{-- Materials --}}
    <div class="section-title">{{ __('production.material_consumption_operation_allocation') }}</div>
    <table class="data-table">
        <thead>
            <tr>
                <th>Material</th><th>Consuming Op</th><th>UOM</th>
                <th class="text-right">Planned</th><th class="text-right">Issued</th>
                <th class="text-right">Consumed</th><th class="text-right">Floor WIP</th>
                <th class="text-right">Prog%</th>
                <th class="text-right">Unit Cost ({{ active_currency_symbol() }})</th><th class="text-right">Planned Cost ({{ active_currency_symbol() }})</th><th class="text-right">Consumed Cost ({{ active_currency_symbol() }})</th><th class="text-right">Var Cost ({{ active_currency_symbol() }})</th>
            </tr>
        </thead>
        <tbody>
            @forelse($reportData['materials'] as $mat)
                <tr>
                    <td style="font-weight:600;">
                        {{ $mat['material_name'] }}
                        <div style="font-family:monospace; color:#64748b; font-size:7pt;">{{ $mat['material_sku'] }}</div>
                    </td>
                    <td>
                        <span style="font-weight:600;">{{ $mat['operation_name'] ?? 'Intake' }}</span>
                        @if(!empty($mat['work_center']))
                            <div style="color:#64748b; font-size:6.5pt;">{{ $mat['work_center'] }}</div>
                        @endif
                    </td>
                    <td class="text-center">{{ $mat['uom'] }}</td>
                    <td class="text-right">{{ number_format($mat['planned_qty'], 2) }}</td>
                    <td class="text-right" style="color:#2563eb;">{{ number_format($mat['issued_qty'], 2) }}</td>
                    <td class="text-right" style="color:#16a34a; font-weight:bold;">{{ number_format($mat['consumed_qty'] ?? 0, 2) }}</td>
                    <td class="text-right" style="{{ ($mat['floor_balance'] ?? 0) > 0 ? 'color:#d97706; font-weight:bold;' : 'color:#94a3b8;' }}">
                        {{ number_format($mat['floor_balance'] ?? 0, 2) }}
                    </td>
                    <td class="text-right">{{ $mat['consumption_pct'] ?? 0 }}%</td>
                    <td class="text-right" style="color:#64748b;">{{ format_decimal(convert_from_base((float) $mat['unit_cost']), 4) }}</td>
                    <td class="text-right">{{ format_decimal(convert_from_base((float) $mat['planned_cost']), 4) }}</td>
                    <td class="text-right" style="color:#16a34a;">{{ format_decimal(convert_from_base((float) ($mat['consumed_cost'] ?? 0)), 4) }}</td>
                    <td class="text-right" style="{{ $mat['variance_cost'] > 0 ? 'color:#dc2626;font-weight:bold' : ($mat['variance_cost'] < 0 ? 'color:#16a34a;font-weight:bold' : 'color:#94a3b8') }}">
                        {{ $mat['variance_cost'] > 0 ? '+' : '' }}{{ format_decimal(convert_from_base((float) $mat['variance_cost']), 4) }}
                    </td>
                </tr>
            @empty
                <tr><td colspan="12" class="text-center" style="color:#94a3b8; padding:8px;">{{ __('production.no_material_records_found') }}</td></tr>
            @endforelse
        </tbody>
        @if(!empty($reportData['materials']))
            @php $ms = $reportData['material_summary']; $vc = (float) ($ms['variance_cost'] ?? 0); @endphp
            <tfoot>
                <tr style="background:#f1f5f9; font-weight:bold;">
                    <td colspan="9" class="text-right" style="border:1px solid #cbd5e1; padding:3px 5px; color:#334155;">Totals:</td>
                    <td class="text-right" style="border:1px solid #cbd5e1; padding:3px 5px;">{{ format_decimal(convert_from_base((float) $ms['total_planned_cost']), 4) }}</td>
                    <td class="text-right" style="border:1px solid #cbd5e1; padding:3px 5px; color:#16a34a;">{{ format_decimal(convert_from_base((float) ($ms['total_consumed_cost'] ?? 0)), 4) }}</td>
                    <td class="text-right" style="border:1px solid #cbd5e1; padding:3px 5px; {{ $vc > 0 ? 'color:#dc2626' : ($vc < 0 ? 'color:#16a34a' : '') }}">
                        {{ $vc > 0 ? '+' : '' }}{{ format_decimal(convert_from_base($vc), 4) }}
                    </td>
                </tr>
            </tfoot>
        @endif
    </table>

    {{-- Scrap Events --}}
    <div class="section-title">Scrap Events ({{ count($reportData['scrap_events']) }})</div>
    @if(empty($reportData['scrap_events']))
        <p style="color:#16a34a; font-size:8.5pt; padding:5px 0;">&#10003; No scrap events recorded for this order.</p>
    @else
        <table class="data-table">
            <thead>
                <tr><th>{{ __('production.scrapped_item') }}</th><th>SKU</th><th>Operation</th><th class="text-right">Scrap Qty / Dimensions</th><th>Reason</th><th>{{ __('production.recorded_at') }}</th><th>{{ __('production.stock_posted') }}</th></tr>
            </thead>
            <tbody>
                @foreach($reportData['scrap_events'] as $s)
                    <tr>
                        <td style="font-weight:600;">{{ $s['product'] }}</td>
                        <td style="font-family:monospace; color:#64748b;">{{ $s['product_sku'] }}</td>
                        <td style="color:#64748b;">{{ $s['operation'] }}</td>
                        <td class="text-right" style="color:#dc2626; font-weight:bold;">
                            @if(($s['measurement_type'] ?? '') === 'linear' && !empty($s['length']))
                                {{ number_format($s['length'], 1) }} mm
                                @if(($s['pieces'] ?? 1) > 1) ({{ $s['pieces'] }} pcs) @endif
                                <div style="font-size:6.5pt; color:#64748b; font-weight:normal;">{{ number_format($s['quantity'], 3) }} canonical</div>
                            @elseif(($s['measurement_type'] ?? '') === 'sheet' && !empty($s['length']))
                                {{ number_format($s['length'], 0) }} &times; {{ number_format($s['width'], 0) }} mm
                                <div style="font-size:6.5pt; color:#64748b; font-weight:normal;">{{ number_format($s['quantity'], 3) }} canonical</div>
                            @elseif(($s['measurement_type'] ?? '') === 'weight' && !empty($s['weight']))
                                {{ number_format($s['weight'], 3) }} {{ $s['weight_unit'] ?? 'kg' }}
                                <div style="font-size:6.5pt; color:#64748b; font-weight:normal;">{{ number_format($s['quantity'], 3) }} canonical</div>
                            @else
                                {{ number_format($s['quantity'], 2) }}
                                @if(!empty($s['pieces']) && $s['pieces'] > 1) ({{ $s['pieces'] }} pcs) @endif
                            @endif
                        </td>
                        <td>{{ $s['reason'] }}</td>
                        <td style="color:#64748b; font-size:7.5pt;">{{ $s['recorded_at'] }}</td>
                        <td class="text-center">
                            @if($s['stock_posted'])
                                <span class="badge badge-success">{{ __('production.posted') }}</span>
                            @else
                                <span class="badge badge-warning">Pending</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    {{-- Reusable Offcuts & Remnants --}}
    <div class="section-title">Reusable Offcuts & Remnants ({{ count($reportData['remnants'] ?? []) }})</div>
    @if(empty($reportData['remnants']))
        <p style="color:#64748b; font-size:8.5pt; padding:5px 0;">No reusable offcuts or remnants recorded for this order.</p>
    @else
        <table class="data-table">
            <thead>
                <tr>
                    <th>Remnant Code</th>
                    <th>Product / Material</th>
                    <th>Type</th>
                    <th>Physical Measurements</th>
                    <th class="text-right">Available for Reuse</th>
                    <th>Warehouse / Location</th>
                    <th class="text-right">Valuation ({{ active_currency_symbol() }})</th>
                    <th class="text-center">Status</th>
                </tr>
            </thead>
            <tbody>
                @foreach($reportData['remnants'] as $rem)
                    <tr>
                        <td style="font-family:monospace; font-weight:bold;">{{ $rem['remnant_code'] }}</td>
                        <td>
                            <span style="font-weight:600;">{{ $rem['product_name'] }}</span><br>
                            <span style="font-family:monospace; font-size:6.5pt; color:#64748b;">{{ $rem['product_sku'] }}</span>
                        </td>
                        <td style="text-transform:uppercase; font-size:7pt;">{{ $rem['measurement_type'] }}</td>
                        <td style="font-weight:600;">{{ $rem['dimensions'] }}</td>
                        <td class="text-right" style="color:#16a34a; font-weight:bold;">{{ $rem['available_display'] }}</td>
                        <td>
                            {{ $rem['warehouse'] }}
                            @if($rem['location'] !== '—')<br><small style="color:#64748b;">{{ $rem['location'] }}</small>@endif
                        </td>
                        <td class="text-right">{{ format_currency($rem['valuation'], 4) }}</td>
                        <td class="text-center" style="text-transform:uppercase; font-size:7pt;">{{ str_replace('_', ' ', $rem['status']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

{{-- ════════════════════════════════════════════════════════
     ALL OTHER REPORT TYPES (flat single-table)
     ════════════════════════════════════════════════════════ --}}
@elseif($type === 'machine')
    <table class="data-table">
        <thead><tr><th>Machine Code</th><th>Machine Name</th><th class="text-right">OEE %</th><th class="text-right">Availability %</th><th class="text-right">Performance %</th><th class="text-right">Quality %</th><th class="text-right">Total Produced</th><th class="text-right">Downtime (min)</th></tr></thead>
        <tbody>
            @forelse($reportData['data'] as $r)
                <tr>
                    <td style="font-family:monospace;">{{ $r['code'] }}</td><td style="font-weight:600;">{{ $r['name'] }}</td>
                    <td class="text-right" style="font-weight:bold; color:#2563eb;">{{ number_format($r['oee'], 2) }}%</td>
                    <td class="text-right">{{ number_format($r['availability'], 2) }}%</td>
                    <td class="text-right">{{ number_format($r['performance'], 2) }}%</td>
                    <td class="text-right" style="color:#16a34a;">{{ number_format($r['quality'], 2) }}%</td>
                    <td class="text-right">{{ number_format($r['total_produced'], 0) }}</td>
                    <td class="text-right" style="{{ $r['downtime_minutes'] > 0 ? 'color:#dc2626;font-weight:bold' : 'color:#94a3b8' }}">{{ number_format($r['downtime_minutes'], 0) }}</td>
                </tr>
            @empty
                <tr><td colspan="8" class="text-center" style="color:#94a3b8; padding:8px;">{{ __('production.no_production_orders_found') }}</td></tr>
            @endforelse
        </tbody>
    </table>

@elseif($type === 'work-center')
    <table class="data-table">
        <thead><tr><th>Code</th><th>Work Center</th><th class="text-right">OEE %</th><th class="text-right">Availability %</th><th class="text-right">Performance %</th><th class="text-right">Quality %</th></tr></thead>
        <tbody>
            @forelse($reportData['data'] as $r)
                <tr>
                    <td style="font-family:monospace;">{{ $r['code'] }}</td><td style="font-weight:600;">{{ $r['name'] }}</td>
                    <td class="text-right" style="font-weight:bold; color:#2563eb;">{{ number_format($r['oee'], 2) }}%</td>
                    <td class="text-right">{{ number_format($r['availability'], 2) }}%</td>
                    <td class="text-right">{{ number_format($r['performance'], 2) }}%</td>
                    <td class="text-right" style="color:#16a34a;">{{ number_format($r['quality'], 2) }}%</td>
                </tr>
            @empty
                <tr><td colspan="6" class="text-center" style="color:#94a3b8; padding:8px;">{{ __('production.no_production_orders_found') }}</td></tr>
            @endforelse
        </tbody>
    </table>

@elseif($type === 'downtime')
    <table class="data-table">
        <thead><tr><th>Machine</th><th>Category</th><th>Reason</th><th>{{ __('production.started_at') }}</th><th>{{ __('production.resolved_at') }}</th><th class="text-right">{{ __('production.duration_min') }}</th></tr></thead>
        <tbody>
            @forelse($reportData['downtimes'] as $d)
                <tr>
                    <td style="font-weight:600;">{{ $d->machine->name ?? '—' }}</td>
                    <td><span class="badge badge-danger">{{ $d->category }}</span></td>
                    <td>{{ $d->reason ?? '—' }}</td>
                    <td style="color:#64748b; font-size:7.5pt;">{{ $d->start_time }}</td>
                    <td style="color:#64748b; font-size:7.5pt;">{{ $d->end_time ?? 'Unresolved' }}</td>
                    <td class="text-right" style="color:#dc2626; font-weight:bold;">{{ number_format($d->duration_minutes ?? 0, 0) }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="text-center" style="color:#94a3b8; padding:8px;">{{ __('production.no_downtime_events_found') }}</td></tr>
            @endforelse
        </tbody>
    </table>

@elseif($type === 'production-orders')
    <table class="data-table">
        <thead><tr><th>Order Number</th><th>Product / SKU</th><th>Status</th><th class="text-right">Planned</th><th class="text-right">Produced</th><th class="text-right">Scrapped</th><th class="text-right">{{ __('production.completion_pct') }}</th><th class="text-right">{{ __('production.yield_pct') }}</th><th>Start</th><th>End</th></tr></thead>
        <tbody>
            @forelse($reportData['data'] as $r)
                @php
                    $sc = match($r['status']) { 'completed' => 'badge-success', 'in_progress' => 'badge-primary', 'released' => 'badge-info', 'draft' => 'badge-dark', 'locked' => 'badge-dark', default => 'badge-dark' };
                @endphp
                <tr>
                    <td class="mono" style="font-weight:bold;">{{ $r['order_number'] }}</td>
                    <td>{{ $r['product_name'] }}<br><span class="mono sub">{{ $r['product_sku'] }}</span></td>
                    <td><span class="badge {{ $sc }}">{{ ucfirst(str_replace('_',' ',$r['status'])) }}</span></td>
                    <td class="text-right">{{ number_format($r['planned_qty'], 2) }}</td>
                    <td class="text-right val-ok">{{ number_format($r['produced_qty'], 2) }}</td>
                    <td class="text-right {{ $r['scrapped_qty'] > 0 ? 'val-bad' : 'val-muted' }}">{{ number_format($r['scrapped_qty'], 2) }}</td>
                    <td class="text-right val-blue">{{ $r['completion_pct'] }}%</td>
                    <td class="text-right">{{ $r['yield_pct'] }}%</td>
                    <td class="sub">{{ $r['start_date'] }}</td>
                    <td class="sub">{{ $r['end_date'] }}</td>
                </tr>
            @empty
                <tr><td colspan="10" class="text-center" style="color:#94a3b8; padding:8px;">No production orders found.</td></tr>
            @endforelse
        </tbody>
    </table>

@elseif($type === 'material-consumption')
    @if(!empty($reportData['summary']))
        @php
            $sum = $reportData['summary'];
            $varCost = $sum['total_variance_cost'] ?? 0;
        @endphp
        <table class="kpi-strip" style="margin-bottom: 8px;">
            <tr>
                <td><div class="kpi-label">{{ __('production.total_line_items') }}</div><div class="kpi-value">{{ $sum['items_count'] ?? count($reportData['data']) }}</div></td>
                <td><div class="kpi-label">Planned Cost</div><div class="kpi-value primary">{{ number_format($sum['total_planned_cost'] ?? 0, 2) }}</div></td>
                <td><div class="kpi-label">{{ __('production.store_issued_qty') }}</div><div class="kpi-value">{{ number_format($sum['total_issued_cost'] ?? 0, 2) }}</div></td>
                <td><div class="kpi-label">{{ __('production.actually_consumed') }}</div><div class="kpi-value success">{{ number_format($sum['total_consumed_cost'] ?? 0, 2) }}</div></td>
                <td><div class="kpi-label">{{ __('production.floor_wip_stock') }}</div><div class="kpi-value warning">{{ number_format($sum['total_floor_stock_cost'] ?? 0, 2) }}</div></td>
                <td><div class="kpi-label">{{ __('production.variance_cost') }}</div><div class="kpi-value {{ $varCost > 0 ? 'danger' : ($varCost < 0 ? 'success' : '') }}">{{ $varCost > 0 ? '+' : '' }}{{ number_format($varCost, 2) }}</div></td>
            </tr>
        </table>
    @endif

    <table class="data-table">
        <thead>
            <tr>
                <th>Order</th>
                <th>{{ __('production.finished_good') }}</th>
                <th>{{ __('production.consuming_operation') }}</th>
                <th>{{ __('production.material_sku') }}</th>
                <th>UOM</th>
                <th class="text-right">Planned</th>
                <th class="text-right">Issued</th>
                <th class="text-right">Consumed</th>
                <th class="text-right">Floor WIP</th>
                <th class="text-right">Prog%</th>
                <th class="text-right">Planned Cost ({{ active_currency_symbol() }})</th>
                <th class="text-right">Consumed Cost ({{ active_currency_symbol() }})</th>
                <th class="text-right">Var Cost ({{ active_currency_symbol() }})</th>
            </tr>
        </thead>
        <tbody>
            @forelse($reportData['data'] as $r)
                <tr>
                    <td style="font-family:monospace; font-weight:bold;">{{ $r['order_number'] }}</td>
                    <td>{{ $r['finished_good'] }}</td>
                    <td>
                        <span style="font-weight:600;">{{ $r['operation_name'] ?? 'Intake' }}</span>
                        @if(!empty($r['work_center']))
                            <div style="color:#64748b; font-size:6.5pt;">{{ $r['work_center'] }}</div>
                        @endif
                    </td>
                    <td>{{ $r['material_name'] }}<br><span style="font-family:monospace; color:#64748b; font-size:7pt;">{{ $r['material_sku'] }}</span></td>
                    <td class="text-center">{{ $r['uom'] }}</td>
                    <td class="text-right">{{ format_decimal($r['planned_qty'], 4) }}</td>
                    <td class="text-right" style="color:#2563eb; font-weight:bold;">{{ format_decimal($r['issued_qty'], 4) }}</td>
                    <td class="text-right" style="color:#16a34a; font-weight:bold;">{{ format_decimal($r['consumed_qty'] ?? 0, 4) }}</td>
                    <td class="text-right" style="{{ ($r['floor_balance'] ?? 0) > 0 ? 'color:#d97706; font-weight:bold;' : 'color:#94a3b8;' }}">
                        {{ format_decimal($r['floor_balance'] ?? 0, 4) }}
                    </td>
                    <td class="text-right">{{ $r['consumption_pct'] ?? 0 }}%</td>
                    <td class="text-right">{{ format_decimal(convert_from_base((float) $r['planned_cost']), 4) }}</td>
                    <td class="text-right" style="color:#16a34a;">{{ format_decimal(convert_from_base((float) ($r['consumed_cost'] ?? 0)), 4) }}</td>
                    <td class="text-right" style="{{ $r['variance_cost'] > 0 ? 'color:#dc2626;font-weight:bold' : ($r['variance_cost'] < 0 ? 'color:#16a34a;font-weight:bold' : 'color:#94a3b8') }}">
                        {{ $r['variance_cost'] > 0 ? '+' : '' }}{{ format_decimal(convert_from_base((float) $r['variance_cost']), 4) }}
                    </td>
                </tr>
            @empty
                <tr><td colspan="13" class="text-center" style="color:#94a3b8; padding:8px;">{{ __('production.no_material_records_found') }}</td></tr>
            @endforelse
        </tbody>
        @if(!empty($reportData['summary']))
            @php $s = $reportData['summary']; $vc = (float) ($s['total_variance_cost'] ?? 0); @endphp
            <tfoot>
                <tr style="background:#f1f5f9; font-weight:bold;">
                    <td colspan="10" class="text-right" style="border:1px solid #cbd5e1; padding:3px 5px; color:#334155;">Totals:</td>
                    <td class="text-right" style="border:1px solid #cbd5e1; padding:3px 5px;">{{ format_decimal(convert_from_base((float) $s['total_planned_cost']), 4) }}</td>
                    <td class="text-right" style="border:1px solid #cbd5e1; padding:3px 5px; color:#16a34a;">{{ format_decimal(convert_from_base((float) ($s['total_consumed_cost'] ?? 0)), 4) }}</td>
                    <td class="text-right" style="border:1px solid #cbd5e1; padding:3px 5px; {{ $vc > 0 ? 'color:#dc2626' : ($vc < 0 ? 'color:#16a34a' : '') }}">
                        {{ $vc > 0 ? '+' : '' }}{{ format_decimal(convert_from_base($vc), 4) }}
                    </td>
                </tr>
            </tfoot>
        @endif
    </table>

@elseif($type === 'cost-variance')
    <table class="data-table">
        <thead><tr><th>Order</th><th>Product / SKU</th><th>Status</th><th class="text-right">Planned ({{ active_currency_symbol() }})</th><th class="text-right">Mat</th><th class="text-right">Labor</th><th class="text-right">Machine</th><th class="text-right">Subc</th><th class="text-right">OH</th><th class="text-right">Adj</th><th class="text-right">{{ __('production.actual_total') }} ({{ active_currency_symbol() }})</th><th class="text-right">Variance ({{ active_currency_symbol() }})</th><th class="text-right">Var%</th></tr></thead>
        <tbody>
            @forelse($reportData['data'] as $r)
                <tr>
                    <td style="font-family:monospace; font-weight:bold;">{{ $r['order_number'] }}</td>
                    <td>{{ $r['product_name'] }}<br><span style="font-family:monospace; color:#64748b; font-size:7.5pt;">{{ $r['product_sku'] }}</span></td>
                    <td><span class="badge badge-dark">{{ ucfirst(str_replace('_',' ',$r['status'])) }}</span></td>
                    <td class="text-right">{{ format_decimal(convert_from_base((float) $r['planned_cost']), 4) }}</td>
                    <td class="text-right">{{ format_decimal(convert_from_base((float) $r['actual_material_cost']), 4) }}</td>
                    <td class="text-right">{{ format_decimal(convert_from_base((float) $r['actual_labor_cost']), 4) }}</td>
                    <td class="text-right">{{ format_decimal(convert_from_base((float) $r['actual_machine_cost']), 4) }}</td>
                    <td class="text-right">{{ format_decimal(convert_from_base((float) ($r['actual_subcontract_cost'] ?? 0)), 4) }}</td>
                    <td class="text-right">{{ format_decimal(convert_from_base((float) $r['actual_overhead_cost']), 4) }}</td>
                    <td class="text-right" style="{{ $r['adjustments'] > 0 ? 'color:#d97706;font-weight:bold' : 'color:#94a3b8' }}">{{ format_decimal(convert_from_base((float) $r['adjustments']), 4) }}</td>
                    <td class="text-right" style="font-weight:bold;">{{ format_decimal(convert_from_base((float) $r['actual_total_cost']), 4) }}</td>
                    <td class="text-right" style="{{ $r['variance_amount'] > 0 ? 'color:#dc2626;font-weight:bold' : ($r['variance_amount'] < 0 ? 'color:#16a34a;font-weight:bold' : 'color:#94a3b8') }}">{{ $r['variance_amount'] > 0 ? '+' : '' }}{{ format_decimal(convert_from_base((float) $r['variance_amount']), 4) }}</td>
                    <td class="text-right" style="{{ $r['variance_pct'] > 0 ? 'color:#dc2626;font-weight:bold' : ($r['variance_pct'] < 0 ? 'color:#16a34a;font-weight:bold' : 'color:#94a3b8') }}">{{ $r['variance_pct'] > 0 ? '+' : '' }}{{ $r['variance_pct'] }}%</td>
                </tr>
            @empty
                <tr><td colspan="13" class="text-center" style="color:#94a3b8; padding:8px;">{{ __('production.no_production_cost_records_found') }}</td></tr>
            @endforelse
        </tbody>
    </table>

@elseif($type === 'sales-order-tracking')
    {{-- KPI Summary Ribbon --}}
    <table style="width:100%; border-collapse: collapse; margin-bottom: 12px;">
        <tr>
            <td style="width:16.6%; background:#f8fafc; border:1px solid #cbd5e1; padding:6px; text-align:center;">
                <span style="font-size:7pt; text-transform:uppercase; color:#64748b; display:block;">Total Orders</span>
                <strong style="font-size:11pt; color:#0f172a;">{{ number_format($reportData['total_orders'] ?? 0) }}</strong>
            </td>
            <td style="width:16.6%; background:#f8fafc; border:1px solid #cbd5e1; padding:6px; text-align:center;">
                <span style="font-size:7pt; text-transform:uppercase; color:#64748b; display:block;">{{ __('production.total_ordered_qty') }}</span>
                <strong style="font-size:11pt; color:#2563eb;">{{ number_format($reportData['total_ordered_qty'] ?? 0, 1) }}</strong>
            </td>
            <td style="width:16.6%; background:#f8fafc; border:1px solid #cbd5e1; padding:6px; text-align:center;">
                <span style="font-size:7pt; text-transform:uppercase; color:#64748b; display:block;">Produced (MO)</span>
                <strong style="font-size:11pt; color:#16a34a;">{{ number_format($reportData['total_produced_qty'] ?? 0, 1) }}</strong>
            </td>
            <td style="width:16.6%; background:#f8fafc; border:1px solid #cbd5e1; padding:6px; text-align:center;">
                <span style="font-size:7pt; text-transform:uppercase; color:#64748b; display:block;">{{ __('production.delivered_qty') }}</span>
                <strong style="font-size:11pt; color:#0d9488;">{{ number_format($reportData['total_delivered_qty'] ?? 0, 1) }}</strong>
            </td>
            <td style="width:16.6%; background:#f8fafc; border:1px solid #cbd5e1; padding:6px; text-align:center;">
                <span style="font-size:7pt; text-transform:uppercase; color:#64748b; display:block;">{{ __('production.pending_delivery') }}</span>
                <strong style="font-size:11pt; color:#dc2626;">{{ number_format($reportData['total_pending_qty'] ?? 0, 1) }}</strong>
            </td>
            <td style="width:16.6%; background:#f8fafc; border:1px solid #cbd5e1; padding:6px; text-align:center;">
                <span style="font-size:7pt; text-transform:uppercase; color:#64748b; display:block;">{{ __('production.fulfillment_rate') }}</span>
                <strong style="font-size:11pt; color:#7c3aed;">{{ $reportData['fulfillment_pct'] ?? 0 }}%</strong>
            </td>
        </tr>
    </table>

    <table class="data-table" style="font-size: 6.5pt;">
        <thead>
            <tr>
                <th style="width:20px;">SR</th>
                <th>{{ __('production.sales_person') }}</th>
                <th>SO No / Date</th>
                <th>Customer</th>
                <th>{{ __('production.product_description') }}</th>
                <th class="text-right">{{ __('production.so_qty') }}</th>
                <th>{{ __('production.target_date') }}</th>
                <th>{{ __('production.status') }}</th>
                <th>MO No / Date</th>
                <th>Requisition / Indent</th>
                <th>PO / Vendor</th>
                <th class="text-right">{{ __('production.mo_done') }}</th>
                <th class="text-right">MO Pend</th>
                <th class="text-right">{{ __('production.delivered_qty') }}</th>
                <th class="text-right">Pending</th>
            </tr>
        </thead>
        <tbody>
            @forelse($reportData['data'] as $r)
                @php
                    $moBadge = match($r['mo_color']) { 'success' => 'badge-success', 'warning' => 'badge-warning', default => 'badge-danger' };
                    $delBadge = match($r['delivery_color']) { 'success' => 'badge-success', 'warning' => 'badge-warning', default => 'badge-danger' };
                @endphp
                <tr>
                    <td class="text-center">{{ $r['sr_no'] }}</td>
                    <td>{{ $r['sales_person'] }}</td>
                    <td style="font-weight:bold; font-family:monospace;">
                        {{ $r['sales_order_no'] }}<br>
                        <span style="font-weight:normal; color:#64748b; font-size:6pt;">{{ $r['sales_order_date'] }}</span>
                    </td>
                    <td style="font-weight:600;">{{ $r['customer_name'] }}</td>
                    <td>
                        {{ $r['product_name'] }}<br>
                        <span style="font-family:monospace; color:#64748b; font-size:6pt;">{{ $r['product_sku'] }}</span>
                    </td>
                    <td class="text-right" style="font-weight:bold;">{{ number_format($r['so_qty'], 1) }}</td>
                    <td style="color:#64748b;">{{ $r['customer_delivery_date'] }}</td>
                    <td><span class="badge badge-dark">{{ $r['status'] }}</span></td>
                    <td>
                        @if($r['mo_no'] !== '—')
                            <strong style="font-family:monospace;">{{ $r['mo_no'] }}</strong><br>
                            <span class="badge {{ $moBadge }}">{{ $r['mo_status'] }}</span>
                        @else
                            <span class="badge badge-danger">{{ __('production.not_started') }}</span>
                        @endif
                    </td>
                    <td style="font-size:6pt;">
                        Req: {{ $r['requisition_no'] }}<br>
                        Indent: {{ $r['indent_no'] }}
                    </td>
                    <td style="font-size:6pt;">
                        PO: {{ $r['po_no'] }}<br>
                        {{ $r['supplier_name'] }}
                    </td>
                    <td class="text-right" style="color:#16a34a; font-weight:bold;">{{ number_format($r['mo_done_qty'], 1) }}</td>
                    <td class="text-right" style="{{ $r['mo_pending_qty'] > 0 ? 'color:#dc2626; font-weight:bold;' : 'color:#64748b;' }}">{{ number_format($r['mo_pending_qty'], 1) }}</td>
                    <td class="text-right" style="font-weight:bold; color:#0d9488;">{{ number_format($r['delivered_qty'], 1) }}</td>
                    <td class="text-right" style="{{ $r['pending_qty'] > 0 ? 'color:#dc2626; font-weight:bold;' : 'color:#16a34a;' }}">
                        <span class="badge {{ $delBadge }}">{{ number_format($r['pending_qty'], 1) }}</span>
                    </td>
                </tr>
            @empty
                <tr><td colspan="15" class="text-center" style="color:#94a3b8; padding:8px;">{{ __('production.no_sales_orders_found') }}</td></tr>
            @endforelse
        </tbody>
    </table>

{{-- ════════════════════════════════════════════════════════
     DAILY PRODUCTION REPORT (DPR)
     ════════════════════════════════════════════════════════ --}}
@elseif($type === 'daily-production')
    {{-- KPI strip --}}
    <table class="kpi-strip">
        <tr>
            <td>
                <div class="kpi-label">{{ __('production.finished_goods_produced') ?? 'FG Produced' }}</div>
                <div class="kpi-value success">{{ number_format($reportData['summary']['fg_produced'] ?? 0, 0) }}</div>
            </td>
            <td>
                <div class="kpi-label">{{ __('production.sfg_intermediate_output') ?? 'SFG Output' }}</div>
                <div class="kpi-value primary">{{ number_format($reportData['summary']['sfg_produced'] ?? 0, 0) }}</div>
            </td>
            <td>
                <div class="kpi-label">{{ __('production.component_output') ?? 'Component' }}</div>
                <div class="kpi-value" style="color:#0284c7;">{{ number_format($reportData['summary']['component_produced'] ?? 0, 0) }}</div>
            </td>
            <td>
                <div class="kpi-label">{{ __('production.finished_goods_yield') ?? 'FG Yield' }}</div>
                <div class="kpi-value primary">{{ number_format($reportData['summary']['fg_yield_pct'] ?? 100, 1) }}%</div>
            </td>
            <td>
                <div class="kpi-label">{{ __('production.total_rejected') ?? 'Rejected' }}</div>
                <div class="kpi-value warning">{{ number_format($reportData['summary']['total_rejected'] ?? 0, 0) }}</div>
            </td>
            <td>
                <div class="kpi-label">{{ __('production.total_scrapped') ?? 'Scrapped' }}</div>
                <div class="kpi-value danger">{{ number_format($reportData['summary']['total_scrapped'] ?? 0, 2) }}</div>
            </td>
            <td>
                <div class="kpi-label">{{ __('production.total_run_hours') ?? 'Run Time' }}</div>
                <div class="kpi-value">{{ number_format($reportData['summary']['total_run_hours'] ?? 0, 1) }}h</div>
            </td>
            <td>
                <div class="kpi-label">{{ __('production.operation_events') ?? 'Events Logged' }}</div>
                <div class="kpi-value">{{ number_format($reportData['summary']['total_events_count'] ?? 0, 0) }}</div>
            </td>
            <td>
                <div class="kpi-label">Reusable Offcuts</div>
                <div class="kpi-value" style="color:#059669;">{{ number_format($reportData['summary']['total_offcuts_count'] ?? 0, 0) }}</div>
            </td>
        </tr>
    </table>

    {{-- Section 1: Product Output by Category --}}
    @if(!empty($reportData['product_outputs']))
        <div class="section-title">{{ __('production.product_output_summary') ?? 'Product Output by Stage' }}</div>
        <table class="data-table">
            <thead>
                <tr>
                    <th>Output Type</th>
                    <th>Product Name</th>
                    <th>SKU</th>
                    <th class="text-right">Completed Output</th>
                    <th class="text-center">UOM</th>
                    <th class="text-right">In-Process WIP</th>
                    <th class="text-right">Rejected</th>
                    <th class="text-right">Scrapped</th>
                    <th class="text-center">Yield %</th>
                </tr>
            </thead>
            <tbody>
                @foreach($reportData['product_outputs'] as $pOut)
                    <tr>
                        <td style="font-weight:bold;">{{ $pOut['output_type_label'] }}</td>
                        <td>{{ $pOut['product_name'] }}</td>
                        <td style="font-family:monospace; font-size:7pt;">{{ $pOut['product_sku'] }}</td>
                        <td class="text-right" style="font-weight:bold; color:#16a34a;">{{ number_format($pOut['output_qty'], 2) }}</td>
                        <td class="text-center">{{ $pOut['uom'] }}</td>
                        <td class="text-right" style="color:#64748b;">{{ number_format($pOut['in_process_qty'], 2) }}</td>
                        <td class="text-right" style="{{ $pOut['rejected_qty'] > 0 ? 'color:#d97706;' : 'color:#94a3b8;' }}">{{ number_format($pOut['rejected_qty'], 2) }}</td>
                        <td class="text-right" style="{{ $pOut['scrapped_qty'] > 0 ? 'color:#dc2626;' : 'color:#94a3b8;' }}">{{ number_format($pOut['scrapped_qty'], 2) }}</td>
                        <td class="text-center">{{ number_format($pOut['yield_pct'], 1) }}%</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    {{-- Section 2: Date-wise Daily Output Summary --}}
    <div class="section-title">{{ __('production.daily_output_summary') ?? 'Daily Output Summary' }}</div>
    <table class="data-table">
        <thead>
            <tr>
                <th>Date</th>
                <th class="text-center">Active Orders</th>
                <th class="text-right">FG Output</th>
                <th class="text-right">SFG Output</th>
                <th class="text-right">Component</th>
                <th class="text-center">Events</th>
                <th class="text-right">Rejected</th>
                <th class="text-right">Scrapped</th>
                <th class="text-center">FG Yield %</th>
                <th class="text-right">Run (hrs)</th>
                <th class="text-right">Setup (hrs)</th>
            </tr>
        </thead>
        <tbody>
            @forelse($reportData['daily_breakdown'] as $day)
                <tr>
                    <td style="font-weight:bold;">{{ \Carbon\Carbon::parse($day['date'])->format('d M Y, D') }}</td>
                    <td class="text-center">{{ $day['active_orders_count'] }}</td>
                    <td class="text-right" style="font-weight:bold; color:#16a34a;">{{ number_format($day['fg_output'], 2) }}</td>
                    <td class="text-right" style="font-weight:600; color:#2563eb;">{{ number_format($day['sfg_output'], 2) }}</td>
                    <td class="text-right" style="font-weight:600; color:#0284c7;">{{ number_format($day['component_output'], 2) }}</td>
                    <td class="text-center" style="color:#64748b;">{{ $day['operation_events_count'] }}</td>
                    <td class="text-right" style="{{ $day['rejected_qty'] > 0 ? 'color:#d97706;' : 'color:#94a3b8;' }}">{{ number_format($day['rejected_qty'], 2) }}</td>
                    <td class="text-right" style="{{ $day['scrapped_qty'] > 0 ? 'color:#dc2626;' : 'color:#94a3b8;' }}">{{ number_format($day['scrapped_qty'], 2) }}</td>
                    <td class="text-center">{{ number_format($day['fg_yield_pct'], 1) }}%</td>
                    <td class="text-right">{{ number_format($day['run_hours'], 2) }}</td>
                    <td class="text-right" style="color:#64748b;">{{ number_format($day['setup_hours'], 2) }}</td>
                </tr>
            @empty
                <tr><td colspan="11" class="text-center" style="color:#94a3b8; padding:8px;">{{ __('production.no_daily_production_records') ?? 'No production activity found for the selected filters.' }}</td></tr>
            @endforelse
        </tbody>
        @if(!empty($reportData['daily_breakdown']))
            <tfoot>
                <tr style="background:#f1f5f9; font-weight:bold;">
                    <td>Total / Period Aggregate</td>
                    <td class="text-center">{{ $reportData['summary']['active_orders_count'] ?? 0 }} orders</td>
                    <td class="text-right" style="color:#16a34a;">{{ number_format($reportData['summary']['fg_produced'], 2) }}</td>
                    <td class="text-right" style="color:#2563eb;">{{ number_format($reportData['summary']['sfg_produced'], 2) }}</td>
                    <td class="text-right" style="color:#0284c7;">{{ number_format($reportData['summary']['component_produced'], 2) }}</td>
                    <td class="text-center">{{ $reportData['summary']['total_events_count'] ?? 0 }}</td>
                    <td class="text-right" style="color:#d97706;">{{ number_format($reportData['summary']['total_rejected'], 2) }}</td>
                    <td class="text-right" style="color:#dc2626;">{{ number_format($reportData['summary']['total_scrapped'], 2) }}</td>
                    <td class="text-center" style="color:#2563eb;">{{ number_format($reportData['summary']['fg_yield_pct'], 1) }}%</td>
                    <td class="text-right">{{ number_format($reportData['summary']['total_run_hours'], 2) }}</td>
                    <td class="text-right">{{ number_format($reportData['summary']['total_setup_hours'], 2) }}</td>
                </tr>
            </tfoot>
        @endif
    </table>

    {{-- Section 3: Work Center & Machine Performance Breakdown --}}
    <div class="section-title">{{ __('production.work_center_machine_breakdown') ?? 'Work Center & Machine Breakdown' }}</div>
    <table class="data-table">
        <thead>
            <tr>
                <th>Work Center</th>
                <th>Machine</th>
                <th class="text-right">Units Processed</th>
                <th class="text-right">Rejected</th>
                <th class="text-right">Scrapped</th>
                <th class="text-center">Stage Yield %</th>
                <th class="text-right">Run Time (hrs)</th>
                <th class="text-right">Setup Time (hrs)</th>
                <th class="text-center">Events</th>
            </tr>
        </thead>
        <tbody>
            @forelse($reportData['work_center_breakdown'] as $wcRow)
                <tr>
                    <td style="font-weight:600;">{{ $wcRow['work_center_name'] }}</td>
                    <td style="font-weight:600;">{{ $wcRow['machine_name'] }}</td>
                    <td class="text-right" style="font-weight:bold;">{{ number_format($wcRow['good_qty'], 2) }}</td>
                    <td class="text-right" style="{{ $wcRow['rejected_qty'] > 0 ? 'color:#d97706;' : 'color:#94a3b8;' }}">{{ number_format($wcRow['rejected_qty'], 2) }}</td>
                    <td class="text-right" style="{{ $wcRow['scrapped_qty'] > 0 ? 'color:#dc2626;' : 'color:#94a3b8;' }}">{{ number_format($wcRow['scrapped_qty'], 2) }}</td>
                    <td class="text-center">{{ number_format($wcRow['yield_pct'], 1) }}%</td>
                    <td class="text-right">{{ number_format($wcRow['run_hours'], 2) }}</td>
                    <td class="text-right" style="color:#64748b;">{{ number_format($wcRow['setup_hours'], 2) }}</td>
                    <td class="text-center" style="color:#64748b;">{{ $wcRow['events_count'] ?? 1 }}</td>
                </tr>
            @empty
                <tr><td colspan="9" class="text-center" style="color:#94a3b8; padding:8px;">{{ __('production.no_daily_production_records') ?? 'No production activity found for the selected filters.' }}</td></tr>
            @endforelse
        </tbody>
        @if(!empty($reportData['work_center_breakdown']))
            <tfoot>
                <tr style="background:#f1f5f9; font-weight:bold;">
                    <td colspan="2">Total Processed Across Machines</td>
                    <td class="text-right">{{ number_format($reportData['summary']['total_event_quantity_processed'] ?? 0, 2) }}</td>
                    <td class="text-right" style="color:#d97706;">{{ number_format($reportData['summary']['total_rejected'], 2) }}</td>
                    <td class="text-right" style="color:#dc2626;">{{ number_format($reportData['summary']['total_scrapped'], 2) }}</td>
                    <td class="text-center" style="color:#2563eb;">{{ number_format($reportData['summary']['overall_yield_pct'], 1) }}%</td>
                    <td class="text-right">{{ number_format($reportData['summary']['total_run_hours'], 2) }}</td>
                    <td class="text-right">{{ number_format($reportData['summary']['total_setup_hours'], 2) }}</td>
                    <td class="text-center">{{ $reportData['summary']['total_events_count'] ?? 0 }}</td>
                </tr>
            </tfoot>
        @endif
    </table>

    {{-- Section 4: Detailed Events Log --}}
    <div class="section-title">{{ __('production.detailed_production_events') ?? 'Operation / Production Event Log' }}</div>
    <table class="data-table">
        <thead>
            <tr>
                <th>Date / Time</th>
                <th>Order #</th>
                <th>Type</th>
                <th>Stage Role</th>
                <th>Product</th>
                <th>Operation</th>
                <th>Work Center</th>
                <th>Machine</th>
                <th class="text-right">Processed</th>
                <th class="text-right">Rej</th>
                <th class="text-right">Scrap</th>
                <th class="text-right">Run (m)</th>
                <th>Operator</th>
            </tr>
        </thead>
        <tbody>
            @forelse($reportData['detailed_logs'] as $log)
                <tr>
                    <td style="font-size:7pt; white-space:nowrap;">{{ $log['date'] }} {{ $log['time'] }}</td>
                    <td style="font-weight:bold; font-family:monospace;">{{ $log['order_number'] }}</td>
                    <td style="font-size:7pt; font-weight:bold;">{{ $log['output_type_label'] ?? 'FG' }}</td>
                    <td style="font-size:6pt; color:{{ ($log['is_terminal'] ?? false) ? '#16a34a' : '#64748b' }};">{{ $log['stage_role'] ?? 'Process Stage' }}</td>
                    <td>
                        {{ $log['product_name'] }}<br>
                        <span style="font-size:6pt; color:#64748b; font-family:monospace;">{{ $log['product_sku'] }}</span>
                    </td>
                    <td style="font-size:7pt;">{{ $log['operation_name'] }}</td>
                    <td style="font-size:7pt;">{{ $log['work_center'] }}</td>
                    <td style="font-size:7pt; font-family:monospace;">{{ $log['machine'] }}</td>
                    <td class="text-right" style="font-weight:bold;">{{ number_format($log['good_qty'], 1) }}</td>
                    <td class="text-right" style="{{ $log['rejected_qty'] > 0 ? 'color:#d97706;' : 'color:#94a3b8;' }}">{{ number_format($log['rejected_qty'], 1) }}</td>
                    <td class="text-right" style="{{ $log['scrapped_qty'] > 0 ? 'color:#dc2626;' : 'color:#94a3b8;' }}">{{ number_format($log['scrapped_qty'], 1) }}</td>
                    <td class="text-right">{{ number_format($log['run_minutes'], 0) }}</td>
                    <td style="font-size:7pt; color:#64748b;">{{ $log['operator'] }}</td>
                </tr>
            @empty
                <tr><td colspan="13" class="text-center" style="color:#94a3b8; padding:8px;">{{ __('production.no_daily_production_records') ?? 'No production activity found for the selected filters.' }}</td></tr>
            @endforelse
        </tbody>
    </table>

    {{-- Section 5: Operational Scrap Log Entries --}}
    @if(!empty($reportData['scraps']))
        <div class="section-title">Operational Scrap Log Entries ({{ count($reportData['scraps']) }})</div>
        <table class="data-table">
            <thead>
                <tr>
                    <th>Date / Time</th>
                    <th>Order #</th>
                    <th>Product / Material</th>
                    <th>Operation</th>
                    <th>Work Center</th>
                    <th class="text-right">Scrap Qty / Dimensions</th>
                    <th>Reason</th>
                    <th>Scrap Storage Location</th>
                    <th>Operator</th>
                    <th class="text-center">Status</th>
                </tr>
            </thead>
            <tbody>
                @foreach($reportData['scraps'] as $scr)
                    <tr>
                        <td style="font-size:7pt; white-space:nowrap;">{{ $scr['recorded_at'] }}</td>
                        <td style="font-family:monospace; font-weight:bold;">{{ $scr['order_number'] }}</td>
                        <td>
                            <span style="font-weight:600;">{{ $scr['product_name'] }}</span><br>
                            <span style="font-family:monospace; font-size:6.5pt; color:#64748b;">{{ $scr['product_sku'] }}</span>
                        </td>
                        <td style="font-size:7pt;">{{ $scr['operation'] }}</td>
                        <td style="font-size:7pt;">{{ $scr['work_center'] }}</td>
                        <td class="text-right">
                            @if(!empty($scr['dimensions']))
                                <span style="font-weight:600; color:#dc2626;">{{ $scr['dimensions'] }}</span><br>
                                <span style="font-size:6.5pt; color:#64748b;">{{ number_format($scr['quantity'], 3) }} {{ $scr['uom'] }}</span>
                            @else
                                <span style="font-weight:bold; color:#dc2626;">{{ number_format($scr['quantity'], 2) }} {{ $scr['uom'] }}</span>
                                @if(($scr['pieces'] ?? 1) > 1)<br><small style="color:#64748b;">({{ $scr['pieces'] }} pcs)</small>@endif
                            @endif
                        </td>
                        <td style="color:#dc2626;">{{ $scr['reason'] }}</td>
                        <td>
                            {{ $scr['warehouse'] }}
                            @if($scr['storage_location'] !== '—')<br><small style="color:#64748b;">{{ $scr['storage_location'] }}</small>@endif
                        </td>
                        <td style="font-size:7pt; color:#64748b;">{{ $scr['operator'] }}</td>
                        <td class="text-center" style="font-size:7pt;">
                            @if(($scr['disposal_status'] ?? '') === 'approved' || !empty($scr['stock_posted']))
                                <span style="color:#16a34a; font-weight:bold;">APPROVED</span>
                            @elseif(($scr['disposal_status'] ?? '') === 'pending_approval')
                                <span style="color:#d97706; font-weight:bold;">PENDING</span>
                            @else
                                <span style="color:#64748b;">RECORDED</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    {{-- Section 6: Reusable Offcut Remnants --}}
    @if(!empty($reportData['offcuts']))
        <div class="section-title">Reusable Offcut Remnants Placed in Storage ({{ count($reportData['offcuts']) }})</div>
        <table class="data-table">
            <thead>
                <tr>
                    <th>Remnant Code</th>
                    <th>Order #</th>
                    <th>Product / Material</th>
                    <th>Type</th>
                    <th>Dimensions</th>
                    <th class="text-right">Available</th>
                    <th>Warehouse / Location</th>
                    <th class="text-right">Valuation</th>
                    <th class="text-center">Status</th>
                </tr>
            </thead>
            <tbody>
                @foreach($reportData['offcuts'] as $off)
                    <tr>
                        <td style="font-family:monospace; font-weight:bold;">{{ $off['remnant_code'] }}</td>
                        <td style="font-family:monospace;">{{ $off['order_number'] }}</td>
                        <td>
                            <span style="font-weight:600;">{{ $off['product_name'] }}</span><br>
                            <span style="font-family:monospace; font-size:6.5pt; color:#64748b;">{{ $off['product_sku'] }}</span>
                        </td>
                        <td style="text-transform:uppercase; font-size:7pt;">{{ $off['measurement_type'] }}</td>
                        <td style="font-weight:600;">{{ $off['dimensions'] }}</td>
                                <td class="text-right" style="color:#16a34a; font-weight:bold;">{{ $off['available_display'] }}</td>
                        <td>
                            {{ $off['warehouse'] }}
                            @if($off['location'] !== '—')<br><small style="color:#64748b;">{{ $off['location'] }}</small>@endif
                        </td>
                        <td class="text-right">{{ format_currency($off['valuation'], 4) }}</td>
                        <td class="text-center" style="text-transform:uppercase; font-size:7pt;">{{ str_replace('_', ' ', $off['status']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
@endif

</body>
</html>
