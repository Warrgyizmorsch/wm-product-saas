<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $report['title'] }}</title>
    <style>
        @page { margin: 10mm 10mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 8.5px; color: #1e293b; }
        .header { margin-bottom: 8px; border-bottom: 2px solid #0f172a; padding-bottom: 6px; }
        .company { font-size: 14px; font-weight: bold; color: #0f172a; }
        .plant { font-size: 10px; color: #475569; margin-top: 1px; }
        .title { font-size: 11.5px; font-weight: bold; margin-top: 4px; color: #0f172a; }
        table.meta { width: 100%; margin-bottom: 8px; font-size: 8px; }
        table.meta td { padding: 1.5px 8px 1.5px 0; }
        h2 { font-size: 10px; margin: 10px 0 4px; padding-bottom: 2px; border-bottom: 1px solid #94a3b8; color: #0f172a; }
        table.data { width: 100%; border-collapse: collapse; margin-bottom: 8px; }
        table.data th { background: #f1f5f9; text-align: left; padding: 4px 5px; font-size: 7.5px; text-transform: uppercase; border-bottom: 1px solid #cbd5e1; }
        table.data td { padding: 3px 5px; border-bottom: 1px solid #e2e8f0; text-align: left; vertical-align: top; }
        table.data th.num, table.data td.num { text-align: right; white-space: nowrap; }
        table.data tr.footer td { font-weight: bold; background: #f8fafc; border-top: 1.5px solid #64748b; border-bottom: 1.5px solid #64748b; }
        .section { page-break-inside: avoid; }
        .muted { color: #64748b; }
    </style>
</head>
<body>
    <div class="header">
        <div class="company">{{ $report['company'] }}</div>
        <div class="plant">Plant: {{ $report['plant'] }} | GSTIN: {{ $report['gstin'] }}</div>
        <div class="title">{{ $report['title'] }}</div>
    </div>

    <table class="meta">
        <tr>
            <td><strong>Period / As-on:</strong> {{ $report['period'] }}</td>
            <td><strong>Parameters:</strong> {{ $report['parameters'] }}</td>
            <td><strong>Run Date & Time:</strong> {{ $report['run_at'] }}</td>
            <td><strong>Run By:</strong> {{ $report['run_by'] }}</td>
        </tr>
    </table>

    @foreach ($report['sections'] as $section)
        @php
            $numericColumns = [];
            foreach ([...$section['rows'], ...$section['footer']] as $row) {
                foreach (array_values($row) as $index => $cell) {
                    if (is_int($cell) || is_float($cell)) {
                        $numericColumns[$index] = true;
                    }
                }
            }
        @endphp
        <div class="section">
            <h2>{{ $section['title'] }}</h2>
            <table class="data">
                <thead>
                    <tr>
                        @foreach ($section['header'] as $heading)
                            <th class="{{ isset($numericColumns[$loop->index]) ? 'num' : '' }}">{{ $heading }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @forelse ($section['rows'] as $row)
                        <tr>
                            @foreach (array_values($row) as $cell)
                                <td class="{{ isset($numericColumns[$loop->index]) ? 'num' : '' }}">{{ is_float($cell) ? number_format($cell, 2) : (is_int($cell) ? number_format($cell) : ($cell ?? '-')) }}</td>
                            @endforeach
                        </tr>
                    @empty
                        <tr><td colspan="{{ count($section['header']) }}" class="muted">No records found.</td></tr>
                    @endforelse
                    @foreach ($section['footer'] as $row)
                        <tr class="footer">
                            @foreach (array_values($row) as $cell)
                                <td class="{{ isset($numericColumns[$loop->index]) ? 'num' : '' }}">{{ is_float($cell) ? number_format($cell, 2) : (is_int($cell) ? number_format($cell) : $cell) }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endforeach
</body>
</html>
