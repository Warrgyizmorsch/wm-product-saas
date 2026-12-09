@extends('layouts.duralux')

@section('title', 'DCS Alarms | SaaS ERP')
@section('page-title', 'DCS Alarms')
@section('breadcrumb', 'DCS / Plant Data')

@section('content')
    @php $fmt = fn ($v) => $v === null ? '-' : format_decimal($v, 4, ','); @endphp
    <div class="erp-single-panel bg-white">
        @include('modules.production.dcs._nav', ['active' => 'alarms'])

        <div class="alert alert-info fs-12 py-2">
            An alarm is written to the production event log and listed here. It never changes a charge, an output or any other posted quantity (PDF 6.3).
        </div>

        <form method="GET" action="{{ route('production.dcs.alarms.index') }}" class="row g-2 align-items-end mb-3 fs-13">
            <div class="col-md-3">
                <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Run</label>
                <select name="run" class="form-select form-select-sm">
                    <option value="">All runs</option>
                    @foreach($runs as $r)<option value="{{ $r }}" @selected($run === $r)>{{ $r }}</option>@endforeach
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Tag</label>
                <select name="tag_id" class="form-select form-select-sm">
                    <option value="">All tags</option>
                    @foreach($tags as $t)<option value="{{ $t->id }}" @selected(request('tag_id') == $t->id)>{{ $t->code }}</option>@endforeach
                </select>
            </div>
            <div class="col-md-auto"><button class="btn btn-sm btn-primary">Filter</button></div>
        </form>

        <div class="table-responsive mb-3">
            <table class="table table-hover align-middle fs-13 mb-0">
                <thead class="bg-light text-muted">
                    <tr><th>Date and time</th><th>Tag</th><th>Type</th><th>Value</th><th>Limit</th><th>Duration</th><th>Severity</th><th>Run</th><th>Remarks</th><th>Acknowledged</th></tr>
                </thead>
                <tbody>
                    @forelse($alarms as $a)
                        <tr>
                            <td>{{ $a->alarm_at->format('d M Y H:i') }}</td>
                            <td class="fw-bold text-primary">{{ $a->tag?->code }}<div class="fs-11 text-muted fw-normal">{{ $a->tag?->name }}</div></td>
                            <td>{{ ucfirst($a->alarm_type) }}</td>
                            <td class="fw-bold text-danger">{{ $fmt($a->value) }} {{ $a->tag?->unit }}</td>
                            <td>{{ $fmt($a->limit_value) }}</td>
                            <td>{{ $a->duration_minutes }} min</td>
                            <td><span class="badge bg-soft-{{ $a->severity === 'critical' ? 'danger' : ($a->severity === 'warning' ? 'warning' : 'info') }} text-dark">{{ ucfirst($a->severity) }}</span></td>
                            <td>{{ $a->run_reference ?? '-' }}</td>
                            <td>{{ $a->remarks }}</td>
                            <td>
                                @if($a->acknowledged_at)
                                    <span class="fs-11 text-muted">{{ $a->acknowledgedBy?->name }} · {{ $a->acknowledged_at->format('d M H:i') }}</span>
                                @else
                                    <form method="POST" action="{{ route('production.dcs.alarms.acknowledge', $a->id) }}">@csrf<button class="btn btn-xs btn-outline-secondary">Acknowledge</button></form>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="10" class="text-center text-muted py-4">No alarm logged.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <x-ui.pagination :paginator="$alarms" :currentPage="$alarms->currentPage()" :totalPages="$alarms->lastPage()" :totalResults="$alarms->total()" :perPage="$alarms->perPage()" />

        <form method="POST" action="{{ route('production.dcs.alarms.store') }}" id="alarm-form" class="border rounded p-3 mt-4 bg-light fs-13">
            @csrf
            <div class="fw-bold text-dark mb-2">Log an alarm</div>
            <div class="row g-2 align-items-end">
                <div class="col-md-2">
                    <label class="form-label fs-11 text-uppercase text-muted mb-1">Tag *</label>
                    <select name="tag_id" id="alarm-tag" class="form-select form-select-sm" required>
                        <option value="">Select</option>
                        @foreach($tags as $t)<option value="{{ $t->id }}" data-high="{{ $t->alarm_high }}" data-low="{{ $t->alarm_low }}">{{ $t->code }} ({{ $t->unit }})</option>@endforeach
                    </select>
                </div>
                <div class="col-md-2"><label class="form-label fs-11 text-uppercase text-muted mb-1">Date *</label><input type="date" name="alarm_date" class="form-control form-control-sm" value="{{ old('alarm_date') }}" required></div>
                <div class="col-md-1"><label class="form-label fs-11 text-uppercase text-muted mb-1">Time *</label><input type="time" name="alarm_time" class="form-control form-control-sm" value="{{ old('alarm_time') }}" required></div>
                <div class="col-md-1"><label class="form-label fs-11 text-uppercase text-muted mb-1">Minutes *</label><input type="number" min="0" name="duration_minutes" class="form-control form-control-sm" value="{{ old('duration_minutes', 1) }}" required></div>
                <div class="col-md-1">
                    <label class="form-label fs-11 text-uppercase text-muted mb-1">Type *</label>
                    <select name="alarm_type" id="alarm-type" class="form-select form-select-sm"><option value="high">High</option><option value="low">Low</option></select>
                </div>
                <div class="col-md-1"><label class="form-label fs-11 text-uppercase text-muted mb-1">Value *</label><input type="number" step="any" name="value" class="form-control form-control-sm" value="{{ old('value') }}" required></div>
                <div class="col-md-1"><label class="form-label fs-11 text-uppercase text-muted mb-1">Limit</label><input type="number" step="any" name="limit_value" id="alarm-limit" class="form-control form-control-sm" value="{{ old('limit_value') }}"></div>
                <div class="col-md-1">
                    <label class="form-label fs-11 text-uppercase text-muted mb-1">Severity</label>
                    <select name="severity" class="form-select form-select-sm"><option value="warning">Warning</option><option value="critical">Critical</option><option value="info">Info</option></select>
                </div>
                <div class="col-md-2"><label class="form-label fs-11 text-uppercase text-muted mb-1">Run</label><input type="text" name="run_reference" list="alarm-runs" class="form-control form-control-sm" value="{{ old('run_reference', $run) }}" maxlength="40"><datalist id="alarm-runs">@foreach($runs as $r)<option value="{{ $r }}">@endforeach</datalist></div>
                <div class="col-md-5"><input type="text" name="remarks" class="form-control form-control-sm" placeholder="Remarks (optional)" value="{{ old('remarks') }}"></div>
                <div class="col-md-3">
                    <select name="production_order_id" class="form-select form-select-sm"><option value="">Production order: not linked</option>@foreach($orders as $o)<option value="{{ $o->id }}">{{ $o->order_number }}</option>@endforeach</select>
                </div>
                <div class="col-md-2"><button class="btn btn-sm btn-primary w-100">Log alarm</button></div>
            </div>
        </form>
    </div>
@endsection

@push('scripts')
<script>
    (function () {
        var tag = document.getElementById('alarm-tag'), type = document.getElementById('alarm-type'), limit = document.getElementById('alarm-limit');
        function fill() {
            var o = tag.options[tag.selectedIndex];
            if (!o || !o.value) { return; }
            var v = type.value === 'low' ? o.dataset.low : o.dataset.high;
            if (v !== '') { limit.value = v; }
        }
        tag.addEventListener('change', fill);
        type.addEventListener('change', fill);
    })();
</script>
@endpush
