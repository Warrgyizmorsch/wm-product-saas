@extends('layouts.duralux')

@section('title', __('production.live_andon_monitoring_board') . ' | SaaS ERP')
@section('page-title', __('production.live_andon_board'))
@section('breadcrumb', __('production.andon_monitoring'))

@section('page-actions')
    <div class="d-flex align-items-center gap-2">
        <span class="fs-12 text-muted"><i class="feather-clock me-1"></i>{{ __('production.auto_refresh_in') }} <strong id="refresh-countdown">15</strong>s</span>
        <button type="button" class="btn btn-sm btn-dark" id="btn-andon-refresh" onclick="fetchAndonData()">
            <i class="feather-rotate-cw"></i>
        </button>
    </div>
@endsection

@section('content')
    <div class="erp-single-panel bg-white p-4 rounded shadow-sm">
        {{-- Summary Cards using <x-ui.stat-widget> --}}
        <div class="row g-3 mb-4">
            <div class="col-md-2">
                <x-ui.stat-widget :title="__('production.total_machines')" :value="$andonData['total_machines'] ?? 0" icon="feather-cpu" color="dark" variant="compact" id="summary-total" />
            </div>
            <div class="col-md-2">
                <x-ui.stat-widget :title="__('production.running_machines')" :value="$andonData['running_count'] ?? 0" icon="feather-play-circle" color="success" variant="compact" id="summary-running" />
            </div>
            <div class="col-md-2">
                <x-ui.stat-widget :title="__('production.idle_waiting')" :value="$andonData['idle_count'] ?? 0" icon="feather-pause-circle" color="warning" variant="compact" id="summary-idle" />
            </div>
            <div class="col-md-2">
                <x-ui.stat-widget :title="__('production.setup_machines')" :value="$andonData['setup_count'] ?? 0" icon="feather-settings" color="primary" variant="compact" id="summary-setup" />
            </div>
            <div class="col-md-2">
                <x-ui.stat-widget :title="__('production.breakdown_machines')" :value="$andonData['breakdown_count'] ?? 0" icon="feather-alert-triangle" color="danger" variant="compact" id="summary-breakdown" />
            </div>
            <div class="col-md-2">
                <x-ui.stat-widget :title="__('production.avg_shop_floor_oee')" :value="number_format($andonData['avg_oee'] ?? 0, 2) . '%'" icon="feather-pie-chart" color="info" variant="compact" id="summary-oee" />
            </div>
        </div>

        {{-- Board Header Status Badge Legend --}}
        <div class="d-flex flex-wrap gap-3 mb-4 pb-3 border-bottom fs-13">
            <span class="d-flex align-items-center"><span class="badge bg-success me-2 rounded-circle p-1">&nbsp;</span> {{ __('production.running') }}</span>
            <span class="d-flex align-items-center"><span class="badge bg-warning me-2 rounded-circle p-1">&nbsp;</span> {{ __('production.idle_waiting') }}</span>
            <span class="d-flex align-items-center"><span class="badge bg-primary me-2 rounded-circle p-1">&nbsp;</span> {{ __('production.setup') }}</span>
            <span class="d-flex align-items-center"><span class="badge bg-danger me-2 rounded-circle p-1">&nbsp;</span> {{ __('production.breakdown') }}</span>
            <span class="d-flex align-items-center"><span class="badge bg-secondary me-2 rounded-circle p-1">&nbsp;</span> {{ __('production.maintenance_machines') }}</span>
            <span class="d-flex align-items-center"><span class="badge bg-dark me-2 rounded-circle p-1">&nbsp;</span> {{ __('production.offline_machines') }}</span>
        </div>

        {{-- Machine Cards Grid using <x-ui.card> --}}
        <div class="row g-4" id="andon-grid">
            @foreach($andonData['machines'] ?? [] as $m)
                @php
                    $state = strtolower($m['current_state'] ?? 'offline');
                    $cardBorder = match($state) {
                        'running'         => 'border-success',
                        'idle', 'waiting' => 'border-warning',
                        'setup'           => 'border-primary',
                        'breakdown'       => 'border-danger',
                        'maintenance'     => 'border-secondary',
                        default           => 'border-dark',
                    };
                    $stateBg = match($state) {
                        'running'         => 'bg-soft-success text-success',
                        'idle', 'waiting' => 'bg-soft-warning text-warning',
                        'setup'           => 'bg-soft-primary text-primary',
                        'breakdown'       => 'bg-soft-danger text-danger',
                        'maintenance'     => 'bg-soft-secondary text-secondary',
                        default           => 'bg-soft-dark text-dark',
                    };
                    $stateLabelKey = 'production.' . (in_array($state, ['idle', 'waiting'], true) ? 'idle_waiting' : $state);
                @endphp
                <div class="col-md-4 col-lg-3">
                    <x-ui.card class="border border-2 {{ $cardBorder }} shadow-sm h-100 touch-card">
                        <x-slot name="headerAction">
                            <div class="d-flex justify-content-between align-items-center w-100">
                                <span class="fw-bold text-dark font-monospace me-2">{{ $m['code'] }}</span>
                                <span class="badge {{ $stateBg }} text-uppercase fs-10 px-2 py-1">
                                    {{ __($stateLabelKey) != $stateLabelKey ? __($stateLabelKey) : strtoupper($m['current_state']) }}
                                </span>
                            </div>
                        </x-slot>

                        <h5 class="fw-bold text-dark mb-1">{{ $m['name'] }}</h5>
                        <p class="text-muted fs-12 mb-2">{{ __('production.work_center') }}: <strong>{{ $m['work_center_name'] }}</strong></p>

                        <div class="fs-12 text-muted mb-2">
                            <div><i class="feather-user me-1"></i> {{ __('production.operator') }}: <strong>{{ $m['operator_name'] }}</strong></div>
                            <div><i class="feather-file-text me-1"></i> {{ __('production.active_order') }}: <strong>{{ $m['active_order'] }}</strong></div>
                            @if(($m['active_op_name'] ?? '—') !== '—')
                                <div><i class="feather-layers me-1"></i> {{ __('production.active_operation') }}: <strong>{{ $m['active_op_name'] }}</strong></div>
                            @endif
                            <div><i class="feather-cpu me-1"></i> {{ __('production.reason') }}: <strong>{{ $m['current_state_reason'] }}</strong></div>
                        </div>

                        <div class="mt-3 pt-3 border-top d-flex justify-content-between align-items-center">
                            <span class="fs-11 text-muted">{{ __('production.daily_oee') }}</span>
                            <strong class="fs-14 text-primary">{{ number_format($m['today_oee'], 2) }}%</strong>
                        </div>
                    </x-ui.card>
                </div>
            @endforeach
        </div>

        {{-- WC-12 Manual Production Batches Grid --}}
        @if(!empty($andonData['manual_batches']))
            <div class="mt-5 pt-4 border-top" id="andon-manual-section">
                <h6 class="fw-bold text-dark mb-3">
                    <i class="feather-users me-2 text-primary"></i>Manual Production Batches (<span id="summary-manual-batches">{{ $andonData['total_manual_batches'] ?? count($andonData['manual_batches']) }}</span>)
                </h6>
                <div class="row g-3" id="andon-manual-grid">
                    @foreach($andonData['manual_batches'] as $batch)
                        @php
                            $bState = strtolower($batch['current_state'] ?? 'idle');
                            $bClass = $bState === 'running' ? 'bg-soft-success text-success' : ($bState === 'waiting' ? 'bg-soft-info text-info' : 'bg-soft-warning text-warning');
                        @endphp
                        <div class="col-md-4 col-lg-3">
                            <x-ui.card class="border shadow-sm h-100">
                                <x-slot name="headerAction">
                                    <div class="d-flex justify-content-between align-items-center w-100">
                                        <span class="fw-bold text-dark">{{ $batch['batch_name'] }}</span>
                                        <span class="badge {{ $bClass }} text-uppercase fs-10">{{ $batch['current_state'] }}</span>
                                    </div>
                                </x-slot>
                                <div class="fs-12 text-muted">
                                    <div>{{ __('production.work_center') }}: <strong>{{ $batch['work_center_name'] }}</strong> ({{ $batch['section_name'] }})</div>
                                    <div>{{ __('production.shift') }}: <strong>{{ $batch['shift_name'] }}</strong></div>
                                    <div>{{ __('production.operator') }}: <strong>{{ $batch['operator_name'] }}</strong></div>
                                    <div>{{ __('production.active_order') }}: <strong>{{ $batch['active_order'] }}</strong></div>
                                </div>
                            </x-ui.card>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif
    </div>

    <script>
        let count = 15;
        const countdownEl = document.getElementById('refresh-countdown');

        function setStatWidgetValue(id, val) {
            const root = document.getElementById(id);
            if (!root) return;
            const valueEl = root.querySelector('h2, h3, h4, .stat-value');
            if (valueEl) valueEl.textContent = val;
        }

        function escapeHtml(text) {
            const div = document.createElement('div');
            div.textContent = String(text ?? '—');
            return div.innerHTML;
        }

        function badgeStyleForState(state) {
            const s = String(state || 'offline').toLowerCase();
            if (s === 'running') return { border: 'border-success', badge: 'bg-soft-success text-success' };
            if (s === 'idle' || s === 'waiting') return { border: 'border-warning', badge: 'bg-soft-warning text-warning' };
            if (s === 'setup') return { border: 'border-primary', badge: 'bg-soft-primary text-primary' };
            if (s === 'breakdown') return { border: 'border-danger', badge: 'bg-soft-danger text-danger' };
            if (s === 'maintenance') return { border: 'border-secondary', badge: 'bg-soft-secondary text-secondary' };
            return { border: 'border-dark', badge: 'bg-soft-dark text-dark' };
        }

        function fetchAndonData() {
            fetch(@json(route('production.intelligence.andon.data')), {
                headers: { 'Accept': 'application/json' }
            })
            .then(r => r.json())
            .then(data => {
                setStatWidgetValue('summary-total', data.total_machines ?? 0);
                setStatWidgetValue('summary-running', data.running_count ?? 0);
                setStatWidgetValue('summary-idle', data.idle_count ?? 0);
                setStatWidgetValue('summary-setup', data.setup_count ?? 0);
                setStatWidgetValue('summary-breakdown', data.breakdown_count ?? 0);
                setStatWidgetValue('summary-oee', Number(data.avg_oee || 0).toFixed(2) + '%');

                const grid = document.getElementById('andon-grid');
                if (grid && Array.isArray(data.machines)) {
                    grid.innerHTML = data.machines.map(m => {
                        const st = badgeStyleForState(m.current_state);
                        return `<div class="col-md-4 col-lg-3">
                            <div class="card border border-2 ${st.border} shadow-sm h-100 touch-card">
                                <div class="card-header d-flex justify-content-between align-items-center">
                                    <span class="fw-bold text-dark font-monospace me-2">${escapeHtml(m.code)}</span>
                                    <span class="badge ${st.badge} text-uppercase fs-10 px-2 py-1">${escapeHtml(m.current_state)}</span>
                                </div>
                                <div class="card-body">
                                    <h5 class="fw-bold text-dark mb-1">${escapeHtml(m.name)}</h5>
                                    <p class="text-muted fs-12 mb-2">{{ __('production.work_center') }}: <strong>${escapeHtml(m.work_center_name)}</strong></p>
                                    <div class="fs-12 text-muted mb-2">
                                        <div><i class="feather-user me-1"></i> {{ __('production.operator') }}: <strong>${escapeHtml(m.operator_name)}</strong></div>
                                        <div><i class="feather-file-text me-1"></i> {{ __('production.active_order') }}: <strong>${escapeHtml(m.active_order)}</strong></div>
                                        ${m.active_op_name && m.active_op_name !== '—' ? `<div><i class="feather-layers me-1"></i> {{ __('production.active_operation') }}: <strong>${escapeHtml(m.active_op_name)}</strong></div>` : ''}
                                        <div><i class="feather-cpu me-1"></i> {{ __('production.reason') }}: <strong>${escapeHtml(m.current_state_reason)}</strong></div>
                                    </div>
                                    <div class="mt-3 pt-3 border-top d-flex justify-content-between align-items-center">
                                        <span class="fs-11 text-muted">{{ __('production.daily_oee') }}</span>
                                        <strong class="fs-14 text-primary">${Number(m.today_oee || 0).toFixed(2)}%</strong>
                                    </div>
                                </div>
                            </div>
                        </div>`;
                    }).join('');
                }

                const manualGrid = document.getElementById('andon-manual-grid');
                const manualCountEl = document.getElementById('summary-manual-batches');
                if (manualCountEl) manualCountEl.textContent = data.total_manual_batches ?? 0;
                if (manualGrid && Array.isArray(data.manual_batches)) {
                    manualGrid.innerHTML = data.manual_batches.map(b => {
                        const bs = String(b.current_state || 'idle').toLowerCase();
                        const bClass = bs === 'running' ? 'bg-soft-success text-success' : (bs === 'waiting' ? 'bg-soft-info text-info' : 'bg-soft-warning text-warning');
                        return `<div class="col-md-4 col-lg-3">
                            <div class="card border shadow-sm h-100">
                                <div class="card-header d-flex justify-content-between align-items-center">
                                    <span class="fw-bold text-dark">${escapeHtml(b.batch_name)}</span>
                                    <span class="badge ${bClass} text-uppercase fs-10">${escapeHtml(b.current_state)}</span>
                                </div>
                                <div class="card-body fs-12 text-muted">
                                    <div>{{ __('production.work_center') }}: <strong>${escapeHtml(b.work_center_name)}</strong> (${escapeHtml(b.section_name)})</div>
                                    <div>{{ __('production.shift') }}: <strong>${escapeHtml(b.shift_name)}</strong></div>
                                    <div>{{ __('production.operator') }}: <strong>${escapeHtml(b.operator_name)}</strong></div>
                                    <div>{{ __('production.active_order') }}: <strong>${escapeHtml(b.active_order)}</strong></div>
                                </div>
                            </div>
                        </div>`;
                    }).join('');
                }
                count = 15;
                if (countdownEl) countdownEl.innerText = count;
            })
            .catch(() => { /* silently retry on next tick */ });
        }

        setInterval(() => {
            count--;
            if (countdownEl) countdownEl.innerText = count;
            if (count <= 0) {
                count = 15;
                fetchAndonData();
            }
        }, 1000);
    </script>
@endsection
