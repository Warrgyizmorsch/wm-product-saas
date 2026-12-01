<div class="variance-tab-content py-3">
    <!-- Order Summary Cards -->
    <div class="row g-3 mb-4">
        <div class="col-md-3">
            <div class="p-3 bg-light rounded border">
                <div class="text-muted small">{{ __('production.planned_qty') }}</div>
                <div class="fs-4 fw-bold text-dark">{{ format_decimal($analysis['planned_quantity'], 4) }}</div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="p-3 bg-light rounded border">
                <div class="text-muted small">{{ __('production.actual_completed_qty') }}</div>
                <div class="fs-4 fw-bold text-primary">{{ format_decimal($analysis['actual_completed_quantity'], 4) }} (Yield: {{ format_decimal($analysis['yield_percentage'], 2) }}%)</div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="p-3 bg-light rounded border">
                <div class="text-muted small">{{ __('production.scrap_rejected') }}</div>
                <div class="fs-4 fw-bold text-danger">{{ format_decimal($analysis['scrap_quantity'], 4) }} / {{ format_decimal($analysis['rejected_quantity'], 4) }}</div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="p-3 bg-light rounded border">
                <div class="text-muted small">{{ __('production.overall_time_variance') }}</div>
                @php
                    $overallVar = (float) ($analysis['total_time_variance'] ?? 0);
                    $overallSign = $overallVar > 0 ? '+' : ($overallVar < 0 ? '-' : '');
                @endphp
                <div class="fs-4 fw-bold {{ $overallVar > 0 ? 'text-danger' : 'text-success' }}">
                    {{ $overallSign }}{{ format_duration(abs($overallVar)) }}
                </div>
                <span class="badge bg-secondary">{{ $analysis['time_classification'] }}</span>
            </div>
        </div>
    </div>

    <!-- Operation Variance Breakdown -->
    <h6 class="fw-bold mb-3">{{ __('production.operation_breakdown') }}</h6>
    <x-ui.odoo-form-ui type="table">
        <thead>
            <tr>
                <th>{{ __('production.op_hash') }}</th>
                <th>{{ __('production.operation_name') }}</th>
                <th>{{ __('production.planned_duration') }}</th>
                <th>{{ __('production.actual_duration') }}</th>
                <th>{{ __('production.time_variance') }}</th>
                <th>{{ __('production.produced_qty') }}</th>
                <th>Status</th>
            </tr>
        </thead>
        <tbody>
            @foreach($analysis['operations'] as $op)
            @php
                $opVarMin = (float) ($op['total_time_variance'] ?? 0);
                $opVarSign = $opVarMin > 0 ? '+' : ($opVarMin < 0 ? '-' : '');
            @endphp
            <tr>
                <td>{{ $op['operation_number'] }}</td>
                <td>{{ $op['name'] }}</td>
                <td>{{ format_duration((float) $op['planned_total_time']) }}</td>
                <td>{{ format_duration((float) $op['actual_total_time']) }}</td>
                <td>
                    <span class="fw-bold {{ $opVarMin > 0 ? 'text-danger' : 'text-success' }}">
                        {{ $opVarSign }}{{ format_duration(abs($opVarMin)) }}
                    </span>
                </td>
                <td>{{ format_decimal($op['actual_quantity'], 4) }} / {{ format_decimal($op['planned_quantity'], 4) }}</td>
                <td>
                    <span class="badge {{ $op['time_classification'] === 'SIGNIFICANT_VARIANCE' ? 'bg-danger' : ($op['time_classification'] === 'MINOR_VARIANCE' ? 'bg-warning text-dark' : 'bg-success') }}">
                        {{ $op['time_classification'] }}
                    </span>
                </td>
            </tr>
            @endforeach
        </tbody>
    </x-ui.odoo-form-ui>
</div>
