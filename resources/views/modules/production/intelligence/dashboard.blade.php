@extends('layouts.duralux')

@section('title', __('production.manufacturing_intelligence') . ' | SaaS ERP')
@section('page-title', __('production.manufacturing_intelligence'))
@section('breadcrumb', __('production.manufacturing_intelligence'))

@section('page-actions')
    <form method="GET" action="{{ route('production.intelligence.dashboard') }}" class="d-inline me-2">
        <x-ui.filter label="{{ __('production.filter') ?? 'Filter' }}" offset="0, 5">
            <h6 class="fw-bold text-dark fs-12 mb-3"><i class="feather-sliders me-1 text-primary"></i> {{ __('production.filter_options') }}</h6>
            
            <div class="mb-3">
                <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">{{ __('production.col_work_center') }}</label>
                <x-ui.odoo-form-ui type="select" name="work_center_id">
                    <option value="">{{ __('production.all_work_centers') ?? 'All Work Centers' }}</option>
                    @foreach($workCenters as $wc)
                        <option value="{{ $wc->id }}" {{ ($filters['work_center_id'] ?? request('work_center_id')) == $wc->id ? 'selected' : '' }}>{{ $wc->name }}</option>
                    @endforeach
                </x-ui.odoo-form-ui>
            </div>

            <div class="mb-3">
                <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">{{ __('production.col_machine') ?? 'Machine' }}</label>
                <x-ui.odoo-form-ui type="select" name="machine_id">
                    <option value="">{{ __('production.all_machines') }}</option>
                    @foreach($machines ?? [] as $m)
                        <option value="{{ $m->id }}" {{ ($filters['machine_id'] ?? request('machine_id')) == $m->id ? 'selected' : '' }}>{{ $m->name }}</option>
                    @endforeach
                </x-ui.odoo-form-ui>
            </div>

            <div class="mb-3">
                <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">{{ __('production.start_date') }}</label>
                <x-ui.odoo-form-ui type="input" inputType="date" name="date_start" value="{{ $filters['date_start'] ?? request('date_start', today()->toDateString()) }}" />
            </div>

            <div class="mb-3">
                <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">{{ __('production.end_date') }}</label>
                <x-ui.odoo-form-ui type="input" inputType="date" name="date_end" value="{{ $filters['date_end'] ?? request('date_end', today()->toDateString()) }}" />
            </div>

            <div class="d-flex gap-2 justify-content-end mt-4">
                <a href="{{ route('production.intelligence.dashboard', ['reset' => 1]) }}" class="btn btn-sm btn-light border">{{ __('production.reset') }}</a>
                <button type="submit" class="btn btn-sm btn-primary">{{ __('production.apply_filters') }}</button>
            </div>
        </x-ui.filter>
    </form>
    <a href="{{ route('production.intelligence.work-centers') }}" class="btn btn-outline-secondary me-2">
        <i class="feather-cpu me-1"></i> Work Centers
    </a>
    <a href="{{ route('production.intelligence.analytics') }}" class="btn btn-outline-secondary me-2">
        <i class="feather-trending-up me-1"></i> Analytics
    </a>
    <button type="button" class="btn btn-primary me-2" data-bs-toggle="modal" data-bs-target="#customizeDashboardModal">
        <i class="feather-sliders me-1"></i>{{ __('production.save_layout_preferences') }}
    </button>
    <a href="{{ route('production.intelligence.dashboard', ['reset' => 1]) }}" class="btn btn-secondary">
        <i class="feather-rotate-cw me-1"></i>{{ __('production.reset') }}
    </a>
@endsection

@section('content')
    @php
        $enabledWidgets = is_array($prefs['widgets'] ?? null) && !empty($prefs['widgets'])
            ? $prefs['widgets']
            : ['today_oee', 'today_production', 'today_downtime', 'utilization_charts', 'andon_overview', 'scrap_rejects'];
    @endphp

    <div class="erp-single-panel bg-white p-4 rounded shadow-sm">

        {{-- Widget Grid --}}
        <div class="row g-4" id="executive-widgets">
            {{-- Today's OEE Metric card --}}
            @if(in_array('today_oee', $enabledWidgets, true))
                <div class="col-md-4" data-widget="today_oee">
                    <div class="card border border-light h-100 shadow-sm">
                        <div class="card-body">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h6 class="text-uppercase text-muted fw-bold mb-0">{{ __('production.overall_equipment_effectiveness') }}</h6>
                                <span class="badge {{ $oeeKpi['status'] === 'Above Target' ? 'bg-soft-success text-success' : 'bg-soft-danger text-danger' }}">
                                    {{ __('production.status_' . Str::snake(Str::lower($oeeKpi['status']))) != 'production.status_' . Str::snake(Str::lower($oeeKpi['status'])) ? __('production.status_' . Str::snake(Str::lower($oeeKpi['status']))) : $oeeKpi['status'] }}
                                </span>
                            </div>
                            <h2 class="fw-bold text-dark mb-2">{{ format_decimal($oeeKpi['current_value'], 2) }}%</h2>
                            <div class="text-muted fs-13">
                                {{ __('production.target') }}: <strong>{{ format_decimal($oeeKpi['target_value'], 2) }}%</strong> | 
                                {{ __('production.variance') }}: <span class="{{ $oeeKpi['variance'] >= 0 ? 'text-success fw-bold' : 'text-danger fw-bold' }}">{{ $oeeKpi['variance'] >= 0 ? '+' : '' }}{{ format_decimal($oeeKpi['variance'], 2) }}%</span>
                            </div>
                            <div class="mt-3">
                                <x-ui.progress-bar :value="$oeeKpi['current_value']" color="primary" height="6px" />
                            </div>
                        </div>
                    </div>
                </div>
            @endif

            {{-- Today's Production quantity card --}}
            @if(in_array('today_production', $enabledWidgets, true))
                <div class="col-md-4" data-widget="today_production">
                    <div class="card border border-light h-100 shadow-sm">
                        <div class="card-body">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h6 class="text-uppercase text-muted fw-bold mb-0">{{ __('production.production_volume') }}</h6>
                                <span class="badge bg-soft-info text-info">{{ __('production.steady') }}</span>
                            </div>
                            <h2 class="fw-bold text-dark mb-2">{{ format_decimal($data['production_summary']['actual_quantity'], 4) }}</h2>
                            <div class="text-muted fs-13">
                                {{ __('production.planned') }}: <strong>{{ format_decimal($data['production_summary']['planned_quantity'], 4) }}</strong> |
                                {{ __('production.adherence') }}: <strong>{{ format_decimal($data['production_summary']['schedule_adherence'], 2) }}%</strong>
                            </div>
                            <div class="mt-3">
                                <x-ui.progress-bar :value="$data['production_summary']['schedule_adherence']" color="info" height="6px" />
                            </div>
                        </div>
                    </div>
                </div>
            @endif

            {{-- Today's Downtime card --}}
            @if(in_array('today_downtime', $enabledWidgets, true))
                <div class="col-md-4" data-widget="today_downtime">
                    <div class="card border border-light h-100 shadow-sm">
                        <div class="card-body">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h6 class="text-uppercase text-muted fw-bold mb-0">{{ __('production.todays_downtime') }}</h6>
                                <span class="badge {{ $downtimeKpi['status'] === 'Above Target' ? 'bg-soft-success text-success' : 'bg-soft-danger text-danger' }}">
                                    {{ __('production.status_' . Str::snake(Str::lower($downtimeKpi['status']))) != 'production.status_' . Str::snake(Str::lower($downtimeKpi['status'])) ? __('production.status_' . Str::snake(Str::lower($downtimeKpi['status']))) : $downtimeKpi['status'] }}
                                </span>
                            </div>
                            <h2 class="fw-bold text-dark mb-2">{{ format_decimal($downtimeKpi['current_value'], 2) }}%</h2>
                            <div class="text-muted fs-13">
                                {{ __('production.target_limit') }}: <strong>{{ format_decimal($downtimeKpi['target_value'], 2) }}%</strong> |
                                {{ __('production.variance') }}: <span class="{{ $downtimeKpi['variance'] <= 0 ? 'text-success fw-bold' : 'text-danger fw-bold' }}">{{ $downtimeKpi['variance'] >= 0 ? '+' : '' }}{{ format_decimal($downtimeKpi['variance'], 2) }}%</span>
                            </div>
                            <div class="mt-3">
                                <x-ui.progress-bar :value="$downtimeKpi['current_value']" color="danger" height="6px" />
                            </div>
                        </div>
                    </div>
                </div>
            @endif

            {{-- Real OEE Pillars (Availability, Performance, Quality, Throughput) --}}
            @if(in_array('today_oee', $enabledWidgets, true) || in_array('oee_pillars', $enabledWidgets, true))
                <div class="col-md-12" data-widget="oee_pillars">
                    <div class="card border border-light shadow-sm">
                        <div class="card-body">
                            <h6 class="text-uppercase text-muted fw-bold mb-3">OEE Pillars &amp; Throughput vs Target</h6>
                            <div class="row g-3 text-center">
                                <div class="col-6 col-md-3">
                                    <div class="p-3 bg-light rounded border">
                                        <div class="fs-11 text-uppercase text-muted fw-bold">{{ __('production.kpi_label_availability') }}</div>
                                        <div class="fs-4 fw-bold text-info my-1">{{ format_decimal($availabilityKpi['current_value'], 2) }}%</div>
                                        <div class="fs-12 text-muted">{{ __('production.target') }}: {{ format_decimal($availabilityKpi['target_value'], 2) }}%</div>
                                    </div>
                                </div>
                                <div class="col-6 col-md-3">
                                    <div class="p-3 bg-light rounded border">
                                        <div class="fs-11 text-uppercase text-muted fw-bold">{{ __('production.kpi_label_performance') }}</div>
                                        <div class="fs-4 fw-bold text-primary my-1">{{ format_decimal($performanceKpi['current_value'], 2) }}%</div>
                                        <div class="fs-12 text-muted">{{ __('production.target') }}: {{ format_decimal($performanceKpi['target_value'], 2) }}%</div>
                                    </div>
                                </div>
                                <div class="col-6 col-md-3">
                                    <div class="p-3 bg-light rounded border">
                                        <div class="fs-11 text-uppercase text-muted fw-bold">{{ __('production.kpi_label_quality') }}</div>
                                        <div class="fs-4 fw-bold text-success my-1">{{ format_decimal($qualityKpi['current_value'], 2) }}%</div>
                                        <div class="fs-12 text-muted">{{ __('production.target') }}: {{ format_decimal($qualityKpi['target_value'], 2) }}%</div>
                                    </div>
                                </div>
                                <div class="col-6 col-md-3">
                                    <div class="p-3 bg-light rounded border">
                                        <div class="fs-11 text-uppercase text-muted fw-bold">{{ __('production.kpi_label_throughput') }}</div>
                                        <div class="fs-4 fw-bold text-dark my-1">{{ format_decimal($throughputKpi['current_value'], 2) }} /hr</div>
                                        <div class="fs-12 text-muted">{{ __('production.target') }}: {{ format_decimal($throughputKpi['target_value'], 2) }} /hr</div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            @endif

            {{-- Quality, scrap and rejects stats --}}
            @if(in_array('scrap_rejects', $enabledWidgets, true))
                <div class="col-md-6" data-widget="scrap_rejects">
                    <div class="card border border-light shadow-sm">
                        <div class="card-body">
                            <h6 class="text-uppercase text-muted fw-bold mb-3">{{ __('production.yield_waste_analysis') }}</h6>
                            <div class="row text-center mb-3">
                                <div class="col">
                                    <div class="text-muted fs-11 text-uppercase">{{ __('production.yield_rate') }}</div>
                                    <h4 class="fw-bold text-success">{{ format_decimal($data['scrap_stats']['yield'], 2) }}%</h4>
                                </div>
                                <div class="col">
                                    <div class="text-muted fs-11 text-uppercase">{{ __('production.scrap_rate') }}</div>
                                    <h4 class="fw-bold text-danger">{{ format_decimal($data['scrap_stats']['scrap_rate'], 2) }}%</h4>
                                </div>
                                <div class="col">
                                    <div class="text-muted fs-11 text-uppercase">{{ __('production.rejects_rate') }}</div>
                                    <h4 class="fw-bold text-warning">{{ format_decimal($data['scrap_stats']['reject_rate'], 2) }}%</h4>
                                </div>
                            </div>
                            <div class="text-muted fs-13">
                                {{ __('production.target_scrap_limit') }}: <strong>{{ format_decimal($scrapKpi['target_value'], 2) }}%</strong> |
                                {{ __('production.variance') }}: <span class="{{ $scrapKpi['variance'] <= 0 ? 'text-success fw-bold' : 'text-danger fw-bold' }}">{{ $scrapKpi['variance'] >= 0 ? '+' : '' }}{{ format_decimal($scrapKpi['variance'], 2) }}%</span>
                            </div>
                        </div>
                    </div>
                </div>
            @endif

            {{-- Six Big Losses breakdown chart --}}
            <div class="col-md-6">
                <div class="card border border-light shadow-sm">
                    <div class="card-body">
                        <h6 class="text-uppercase text-muted fw-bold mb-3">{{ __('production.oee_loss_analysis') }}</h6>
                        
                        @php
                            $losses = $data['six_big_losses'] ?? [
                                'equipment_failure_minutes' => 0,
                                'setup_adjustment_minutes' => 0,
                                'minor_stops_minutes' => 0,
                                'reduced_speed_minutes' => 0,
                                'startup_rejects_count' => 0,
                                'production_rejects_count' => 0,
                            ];
                            $maxMins = max(1, $losses['equipment_failure_minutes'] + $losses['setup_adjustment_minutes'] + $losses['minor_stops_minutes'] + $losses['reduced_speed_minutes']);
                            $maxUnits = max(1, $losses['startup_rejects_count'] + $losses['production_rejects_count']);
                        @endphp
                        
                        <div class="space-y-3">
                            <div>
                                <div class="d-flex justify-content-between fs-12 mb-1">
                                    <span>{{ __('production.equipment_failure_breakdowns') }}</span>
                                    <strong>{{ format_duration((float) $losses['equipment_failure_minutes']) }}</strong>
                                </div>
                                <x-ui.progress-bar :value="($losses['equipment_failure_minutes'] / $maxMins) * 100" color="danger" height="5px" />
                            </div>
                            <div class="mt-2">
                                <div class="d-flex justify-content-between fs-12 mb-1">
                                    <span>{{ __('production.setup_adjustment') }}</span>
                                    <strong>{{ format_duration((float) $losses['setup_adjustment_minutes']) }}</strong>
                                </div>
                                <x-ui.progress-bar :value="($losses['setup_adjustment_minutes'] / $maxMins) * 100" color="warning" height="5px" />
                            </div>
                            <div class="mt-2">
                                <div class="d-flex justify-content-between fs-12 mb-1">
                                    <span>{{ __('production.minor_stops_idling') }}</span>
                                    <strong>{{ format_duration((float) $losses['minor_stops_minutes']) }}</strong>
                                </div>
                                <x-ui.progress-bar :value="($losses['minor_stops_minutes'] / $maxMins) * 100" color="info" height="5px" />
                            </div>
                            <div class="mt-2">
                                <div class="d-flex justify-content-between fs-12 mb-1">
                                    <span>{{ __('production.reduced_speed_losses') }}</span>
                                    <strong>{{ format_duration((float) $losses['reduced_speed_minutes']) }}</strong>
                                </div>
                                <x-ui.progress-bar :value="($losses['reduced_speed_minutes'] / $maxMins) * 100" color="primary" height="5px" />
                            </div>
                            <div class="mt-2">
                                <div class="d-flex justify-content-between fs-12 mb-1">
                                    <span>{{ __('production.startup_rejects') }}</span>
                                    <strong>{{ format_decimal($losses['startup_rejects_count'], 4) }}</strong>
                                </div>
                                <x-ui.progress-bar :value="($losses['startup_rejects_count'] / $maxUnits) * 100" color="secondary" height="5px" />
                            </div>
                            <div class="mt-2">
                                <div class="d-flex justify-content-between fs-12 mb-1">
                                    <span>{{ __('production.production_rejects') }}</span>
                                    <strong>{{ format_decimal($losses['production_rejects_count'], 4) }}</strong>
                                </div>
                                <x-ui.progress-bar :value="($losses['production_rejects_count'] / $maxUnits) * 100" color="dark" height="5px" />
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Asset Utilizations charts --}}
            @if(in_array('utilization_charts', $enabledWidgets, true))
                <div class="col-md-12" data-widget="utilization_charts">
                    <div class="card border border-light shadow-sm">
                        <div class="card-body">
                            <h6 class="text-uppercase text-muted fw-bold mb-3">{{ __('production.asset_capacity_utilizations') }}</h6>
                            <div class="row text-center">
                                <div class="col-md-4">
                                    <div class="fs-13 text-muted">{{ __('production.machine_utilization') }}</div>
                                    <h3 class="fw-bold text-dark mt-1">{{ format_decimal($data['utilizations']['machine_utilization'], 2) }}%</h3>
                                    <div class="mt-2">
                                        <x-ui.progress-bar :value="$data['utilizations']['machine_utilization']" color="primary" height="5px" />
                                    </div>
                                </div>
                                <div class="col-md-4">
                                    <div class="fs-13 text-muted">{{ __('production.operator_utilization') }}</div>
                                    <h3 class="fw-bold text-dark mt-1">{{ format_decimal($data['utilizations']['operator_utilization'], 2) }}%</h3>
                                    <div class="mt-2">
                                        <x-ui.progress-bar :value="$data['utilizations']['operator_utilization']" color="success" height="5px" />
                                    </div>
                                </div>
                                <div class="col-md-4">
                                    <div class="fs-13 text-muted">{{ __('production.work_center_utilization') }}</div>
                                    <h3 class="fw-bold text-dark mt-1">{{ format_decimal($data['utilizations']['work_center_utilization'], 2) }}%</h3>
                                    <div class="mt-2">
                                        <x-ui.progress-bar :value="$data['utilizations']['work_center_utilization']" color="warning" height="5px" />
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            @endif

            {{-- Andon overview panel --}}
            @if(in_array('andon_overview', $enabledWidgets, true))
                @php
                    $andon = $data['andon_counts'] ?? ['Running' => 0, 'Idle' => 0, 'Setup' => 0, 'Breakdown' => 0, 'Maintenance' => 0, 'Offline' => 0];
                @endphp
                <div class="col-md-12" data-widget="andon_overview">
                    <div class="card border border-light shadow-sm">
                        <div class="card-body">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h6 class="text-uppercase text-muted fw-bold mb-0">{{ __('production.andon_summary') }}</h6>
                                <a href="{{ route('production.intelligence.andon') }}" class="btn btn-xs btn-outline-primary">{{ __('production.open_live_board') }}</a>
                            </div>
                            <div class="row text-center g-2">
                                <div class="col">
                                    <div class="p-2 bg-soft-success text-success rounded fw-bold">{{ __('production.running') }}: {{ $andon['Running'] ?? 0 }}</div>
                                </div>
                                <div class="col">
                                    <div class="p-2 bg-soft-warning text-warning rounded fw-bold">{{ __('production.idle') }}: {{ $andon['Idle'] ?? 0 }}</div>
                                </div>
                                <div class="col">
                                    <div class="p-2 bg-soft-primary text-primary rounded fw-bold">{{ __('production.setup') }}: {{ $andon['Setup'] ?? 0 }}</div>
                                </div>
                                <div class="col">
                                    <div class="p-2 bg-soft-danger text-danger rounded fw-bold">{{ __('production.breakdown') }}: {{ $andon['Breakdown'] ?? 0 }}</div>
                                </div>
                                <div class="col">
                                    <div class="p-2 bg-soft-secondary text-secondary rounded fw-bold">{{ __('production.maintenance') }}: {{ $andon['Maintenance'] ?? 0 }}</div>
                                </div>
                                <div class="col">
                                    <div class="p-2 bg-soft-dark text-dark rounded fw-bold">{{ __('production.offline') }}: {{ $andon['Offline'] ?? 0 }}</div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            @endif
        </div>
    </div>

    {{-- Widget Customization Modal using <x-ui.modal> --}}
    <x-ui.modal id="customizeDashboardModal" :title="__('production.save_layout_preferences')" :showFooter="true">
        @php
            $availableWidgets = [
                'today_oee'          => __('production.overall_equipment_effectiveness'),
                'today_production'   => __('production.production_volume'),
                'today_downtime'     => __('production.todays_downtime'),
                'oee_pillars'        => 'OEE Pillars & Throughput',
                'scrap_rejects'      => __('production.yield_waste_analysis'),
                'utilization_charts' => __('production.asset_capacity_utilizations'),
                'andon_overview'     => __('production.andon_summary'),
            ];
        @endphp
        <div class="mb-3">
            <label class="form-label fw-bold text-muted fs-12 text-uppercase mb-2">Visible Dashboard Widgets</label>
            <div class="row g-2">
                @foreach($availableWidgets as $wKey => $wLabel)
                    <div class="col-md-6">
                        <div class="form-check">
                            <input class="form-check-input pref-widget-checkbox" type="checkbox" value="{{ $wKey }}" id="pref_{{ $wKey }}" @checked(in_array($wKey, $enabledWidgets, true))>
                            <label class="form-check-label" for="pref_{{ $wKey }}">{{ $wLabel }}</label>
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
        <div class="form-check pt-3 border-top">
            <input class="form-check-input" type="checkbox" id="pref_save_filters" @checked(!empty($prefs['default_filters']))>
            <label class="form-check-label" for="pref_save_filters">
                Save current Work Center &amp; Machine filters as my default view
            </label>
        </div>

        <x-slot name="footer">
            <button type="button" class="btn btn-light-brand" data-bs-dismiss="modal">{{ __('production.cancel') }}</button>
            <button type="button" class="btn btn-primary" id="btn-save-dashboard-prefs" onclick="saveDashboardPrefs()">{{ __('production.save_config') }}</button>
        </x-slot>
    </x-ui.modal>

    <script>
        function saveDashboardPrefs() {
            const widgets = Array.from(document.querySelectorAll('.pref-widget-checkbox:checked'))
                .map(el => el.value);
            const saveFilters = document.getElementById('pref_save_filters')?.checked;
            const defaultFilters = saveFilters ? {
                work_center_id: @json($filters['work_center_id'] ?? request('work_center_id')) || null,
                machine_id: @json($filters['machine_id'] ?? request('machine_id')) || null
            } : {};

            fetch("{{ route('production.intelligence.dashboard.preferences') }}", {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    "X-CSRF-TOKEN": "{{ csrf_token() }}",
                    "Accept": "application/json"
                },
                body: JSON.stringify({
                    dashboard_type: "executive",
                    widgets: widgets.length ? widgets : ['today_oee'],
                    default_filters: defaultFilters,
                    layout: "grid"
                })
            })
            .then(async res => {
                const data = await res.json();
                if (!res.ok) throw new Error(data.message || 'Validation failed');
                window.location.reload();
            })
            .catch(err => {
                console.error(err);
                alert(err.message || 'Failed to save preferences.');
            });
        }
    </script>
@endsection
