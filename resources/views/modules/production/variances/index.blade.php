@extends('layouts.duralux')

@section('title', 'Routing Variance & Performance | SaaS ERP')
@section('page-title', 'Routing Variance & Performance')
@section('breadcrumb', 'Performance & Variance')

@section('content')
<div class="erp-single-panel">
    @if (session('success'))
        <x-ui.toast :auto="true" type="success" title="{{ session('success') }}" />
    @endif
    @if (session('warning'))
        <x-ui.toast :auto="true" type="warning" title="{{ session('warning') }}" />
    @endif

    <x-ui.filter
        :action="route('production.variances.index')"
        :resetUrl="route('production.variances.index')"
        :search="$search ?? request('search')"
        searchPlaceholder="Filter by product or operation..."
        class="mb-4"
    />

    <!-- Recommendations Section -->
    <div class="d-flex align-items-center mb-3">
        <h5 class="fw-bold text-dark mb-0"><i class="feather-activity text-primary me-2"></i>Evidence-Based Routing Recommendations</h5>
        <span class="badge bg-soft-primary text-primary ms-2">{{ $recommendations->total() }} Actionable</span>
    </div>

    <x-ui.odoo-form-ui type="table">
        <thead>
            <tr>
                <th style="width: 25%">Recommendation</th>
                <th style="width: 20%">Product / Operation</th>
                <th style="width: 20%">Evidence</th>
                <th style="width: 12%">Sample Size</th>
                <th style="width: 10%">Avg Variance</th>
                <th style="width: 13%" class="text-end">{{ __('production.action') }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse($recommendations as $idx => $rec)
                @php
                    $recVar = (float) ($rec['average_variance_percentage'] ?? 0);
                    $recSign = $recVar > 0 ? '+' : '';
                @endphp
                <tr>
                    <td>
                        <span class="fw-bold d-block text-dark">{{ $rec['title'] }}</span>
                        <span class="text-muted fs-12">{{ $rec['description'] }}</span>
                    </td>
                    <td>
                        <span class="badge bg-soft-secondary text-secondary mb-1">{{ $rec['product_name'] }}</span>
                        <div class="small text-dark font-monospace">{{ $rec['operation_name'] }}</div>
                    </td>
                    <td>
                        <span class="small text-danger font-monospace">{{ $rec['evidence'] }}</span>
                    </td>
                    <td>{{ $rec['sample_size'] }} orders</td>
                    <td>
                        <span class="badge {{ $recVar >= 0 ? 'bg-soft-danger text-danger' : 'bg-soft-success text-success' }}">{{ $recSign }}{{ format_decimal($recVar, 2) }}%</span>
                    </td>
                    <td class="text-end">
                        @can('create', \App\Domains\Production\Models\ProductionEco::class)
                            <button type="button"
                                class="btn btn-sm btn-outline-primary btn-create-variance-eco"
                                data-rec='@json($rec)'>
                                <i class="feather-file-text me-1"></i> {{ __('production.create_draft_eco') }}
                            </button>
                        @else
                            <span class="text-muted small">{{ __('production.view_only') }}</span>
                        @endcan
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="6" class="text-center py-4 text-muted">
                        <i class="feather-check-circle fs-24 mb-2 text-success d-block"></i>
                        No recurring routing variances detected across recent production orders.
                    </td>
                </tr>
            @endforelse
        </tbody>
    </x-ui.odoo-form-ui>

    <x-ui.pagination :paginator="$recommendations" />

    <!-- Recurring Operation Variances -->
    <div class="d-flex align-items-center mt-5 mb-3">
        <h5 class="fw-bold text-dark mb-0"><i class="feather-trending-up text-primary me-2"></i>Recurring Operation Performance Summary</h5>
    </div>

    <x-ui.odoo-form-ui type="table">
        <thead>
            <tr>
                <th>{{ __('production.product') }}</th>
                <th>{{ __('production.operation') }}</th>
                <th>Planned Avg</th>
                <th>Actual Avg</th>
                <th>{{ __('production.variance') }}</th>
                <th>Scrap Count</th>
                <th>Machine Switch Count</th>
            </tr>
        </thead>
        <tbody>
            @forelse($recurringVariances as $var)
                @php
                    $varMin = (float) ($var['average_time_variance'] ?? 0);
                    $varSign = $varMin > 0 ? '+' : ($varMin < 0 ? '-' : '');
                    $varPct = (float) ($var['average_variance_percentage'] ?? 0);
                    $varPctSign = $varPct > 0 ? '+' : '';
                @endphp
                <tr>
                    <td class="fw-bold text-dark">{{ $var['product_name'] }}</td>
                    <td>{{ $var['operation_name'] }}</td>
                    <td>{{ format_duration((float) $var['average_planned_time']) }}</td>
                    <td>{{ format_duration((float) $var['average_actual_time']) }}</td>
                    <td>
                        <span class="fw-bold {{ $varMin > 0 ? 'text-danger' : 'text-success' }}">
                            {{ $varSign }}{{ format_duration(abs($varMin)) }} ({{ $varPctSign }}{{ format_decimal($varPct, 2) }}%)
                        </span>
                    </td>
                    <td>{{ $var['scrap_occurrences'] }}</td>
                    <td>{{ $var['alternate_machine_occurrences'] }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="7" class="text-center py-4 text-muted">
                        No historical operation variance data available.
                    </td>
                </tr>
            @endforelse
        </tbody>
    </x-ui.odoo-form-ui>

    <x-ui.pagination :paginator="$recurringVariances" />
</div>
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.btn-create-variance-eco').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const payload = JSON.parse(this.dataset.rec || '{}');
            const originalHtml = this.innerHTML;
            this.disabled = true;
            this.innerHTML = '<i class="feather-loader me-1"></i> Creating...';

            fetch(@json(route('production.variances.create-eco')), {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || ''
                },
                body: JSON.stringify(payload)
            })
            .then(async (res) => {
                const data = await res.json();
                if (!res.ok || !data.success) {
                    throw new Error(data.message || 'Failed to create draft ECO.');
                }
                if (data.eco && data.eco.id) {
                    window.location.href = @json(url('production/ecos')) + '/' + data.eco.id;
                } else {
                    window.location.reload();
                }
            })
            .catch((err) => {
                this.disabled = false;
                this.innerHTML = originalHtml;
                alert(err.message || 'Unable to create draft ECO.');
            });
        });
    });
});
</script>
@endpush
