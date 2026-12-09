{{-- Shared header of the DCS screens: flash messages and the tab bar. $active = hourly | enter | summary | alarms | recon | tags --}}
@if(session('success'))
    <x-ui.toast :auto="true" type="success" title="{{ session('success') }}" />
@endif
@if(session('error'))
    <x-ui.toast :auto="true" type="error" title="{{ session('error') }}" />
@endif
@if($errors->any())
    <x-ui.toast :auto="true" type="error" title="{{ $errors->first() }}" />
@endif
@if(session('dcs_warnings'))
    <div class="alert alert-warning fs-13 py-2">
        <div class="fw-bold mb-1"><i class="feather-alert-triangle me-1"></i> Saved, with notes</div>
        <ul class="mb-0 ps-3">
            @foreach(session('dcs_warnings') as $w)
                <li>{{ $w }}</li>
            @endforeach
        </ul>
    </div>
@endif

@php
    $tabs = [
        'hourly'  => ['Hourly Sheet', route('production.dcs.index', ['run' => $run ?? null]), 'feather-clock'],
        'enter'   => ['Enter Reading', route('production.dcs.readings.create', ['run' => $run ?? null]), 'feather-edit-3'],
        'summary' => ['Daily Summary', route('production.dcs.summary', ['run' => $run ?? null]), 'feather-calendar'],
        'alarms'  => ['Alarms', route('production.dcs.alarms.index', ['run' => $run ?? null]), 'feather-bell'],
        'recon'   => ['DCS to ERP (PRD-04)', route('production.dcs.reconciliation', ['run' => $run ?? null]), 'feather-check-circle'],
        'tags'    => ['Tags', route('production.dcs.tags.index'), 'feather-tag'],
    ];
@endphp
<ul class="nav nav-tabs mb-3 fs-13">
    @foreach($tabs as $key => [$label, $url, $icon])
        <li class="nav-item">
            <a class="nav-link {{ ($active ?? '') === $key ? 'active fw-bold' : 'text-muted' }}" href="{{ $url }}">
                <i class="{{ $icon }} me-1"></i>{{ $label }}
            </a>
        </li>
    @endforeach
</ul>
