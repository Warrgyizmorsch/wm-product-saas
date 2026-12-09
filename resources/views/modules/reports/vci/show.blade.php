@extends('layouts.duralux')

@section('title', $report['title'])
@section('page-title', $report['title'])
@section('breadcrumb', $report['code'])

@section('content')
<div class="container-fluid py-4">
    @if (session('success'))
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            {{ session('success') }}
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    @endif

    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
        <div>
            <a href="{{ route('reports.vci.index', ['period' => $selectedPeriod]) }}" class="text-decoration-none small">&larr; Back to VCI Reports</a>
            <h4 class="mb-0 mt-1">
                {{ $report['title'] }}
                @if (!empty($isSnapshot))
                    <span class="badge bg-info text-dark ms-2">Saved Snapshot ({{ $selectedPeriod }})</span>
                @else
                    <span class="badge bg-warning text-dark ms-2">Live Preview ({{ $selectedPeriod }})</span>
                @endif
            </h4>
            <div class="text-muted small">{{ $report['company'] }} &middot; {{ $report['plant'] }} &middot; Period: {{ $report['period'] }}</div>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            @if (empty($isSnapshot))
                <form method="GET" action="{{ route('reports.vci.show', $report['code']) }}" class="d-flex align-items-center gap-1">
                    <input type="month" name="period" value="{{ $selectedPeriod }}" class="form-control form-control-sm" onchange="this.form.submit()">
                </form>
                <form method="POST" action="{{ route('reports.vci.generate-one', $report['code']) }}">
                    @csrf
                    <input type="hidden" name="period" value="{{ $selectedPeriod }}">
                    <button type="submit" class="btn btn-sm btn-primary">Save Snapshot ({{ $selectedPeriod }})</button>
                </form>
                <a href="{{ route('reports.vci.export', [$report['code'], 'pdf', 'period' => $selectedPeriod]) }}" class="btn btn-sm btn-danger">Export PDF</a>
                <a href="{{ route('reports.vci.export', [$report['code'], 'xlsx', 'period' => $selectedPeriod]) }}" class="btn btn-sm btn-success">Export Excel</a>
                <a href="{{ route('reports.vci.export', [$report['code'], 'csv', 'period' => $selectedPeriod]) }}" class="btn btn-sm btn-secondary">Export CSV</a>
            @else
                <a href="{{ route('reports.vci.show', [$report['code'], 'period' => $selectedPeriod]) }}" class="btn btn-sm btn-outline-primary">Switch to Live View</a>
                <a href="{{ route('reports.vci.saved.export', [$snapshotId, 'pdf']) }}" class="btn btn-sm btn-danger">Export PDF</a>
                <a href="{{ route('reports.vci.saved.export', [$snapshotId, 'xlsx']) }}" class="btn btn-sm btn-success">Export Excel</a>
                <a href="{{ route('reports.vci.saved.export', [$snapshotId, 'csv']) }}" class="btn btn-sm btn-secondary">Export CSV</a>
            @endif
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-body py-2 small">
            <strong>Parameters:</strong> {{ $report['parameters'] }} &nbsp;|&nbsp;
            <strong>Run at:</strong> {{ $report['run_at'] }} &nbsp;|&nbsp;
            <strong>Run by:</strong> {{ $report['run_by'] }}
        </div>
    </div>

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
        <div class="card mb-4 shadow-sm">
            <div class="card-header bg-light fw-semibold">{{ $section['title'] }}</div>
            <div class="table-responsive">
                <table class="table table-sm table-striped table-hover mb-0">
                    <thead class="table-light">
                        <tr>
                            @foreach ($section['header'] as $heading)
                                <th class="{{ isset($numericColumns[$loop->index]) ? 'text-end' : '' }}">{{ $heading }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($section['rows'] as $row)
                            <tr>
                                @foreach (array_values($row) as $cell)
                                    <td class="{{ isset($numericColumns[$loop->index]) ? 'text-end' : '' }}">{{ is_float($cell) ? number_format($cell, 2) : (is_int($cell) ? number_format($cell) : ($cell ?? '-')) }}</td>
                                @endforeach
                            </tr>
                        @empty
                            <tr><td colspan="{{ count($section['header']) }}" class="text-muted text-center py-3">No records found for {{ $selectedPeriod }}.</td></tr>
                        @endforelse
                    </tbody>
                    @if (!empty($section['footer']))
                        <tfoot class="table-secondary fw-bold">
                            @foreach ($section['footer'] as $row)
                                <tr>
                                    @foreach (array_values($row) as $cell)
                                        <td class="{{ isset($numericColumns[$loop->index]) ? 'text-end' : '' }}">{{ is_float($cell) ? number_format($cell, 2) : (is_int($cell) ? number_format($cell) : $cell) }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tfoot>
                    @endif
                </table>
            </div>
        </div>
    @endforeach
</div>
@endsection
