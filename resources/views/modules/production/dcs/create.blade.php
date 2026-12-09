@extends('layouts.duralux')

@section('title', 'Enter Hourly DCS Reading | SaaS ERP')
@section('page-title', 'Enter Hourly DCS Reading')
@section('breadcrumb', 'DCS / Plant Data')

@section('content')
    @php $fmt = fn ($v) => $v === null ? '-' : format_decimal($v, 4, ','); @endphp
    <div class="erp-single-panel bg-white">
        @include('modules.production.dcs._nav', ['active' => 'enter'])

        <form method="POST" action="{{ route('production.dcs.readings.store') }}" id="hourly-form">
            @csrf
            <div class="d-flex justify-content-between align-items-center mb-3 pb-2 border-bottom">
                <div>
                    <h5 class="fw-bold text-dark mb-1">Hourly reading from the plant log</h5>
                    <p class="text-muted fs-12 mb-0">One hour, one value per tag, one quality for the whole record (as the table in PDF 6.3). After saving, the form opens for the next hour.</p>
                </div>
            </div>

            <div class="row g-3 mb-3 fs-13">
                <div class="col-md-3">
                    <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Run reference</label>
                    <input type="text" name="run_reference" list="run-list" value="{{ old('run_reference', $run) }}" class="form-control form-control-sm" placeholder="e.g. CT-2610-01" maxlength="40">
                    <datalist id="run-list">@foreach($runs as $r)<option value="{{ $r }}">@endforeach</datalist>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Production order (optional)</label>
                    <select name="production_order_id" class="form-select form-select-sm">
                        <option value="">Not linked</option>
                        @foreach($orders as $o)<option value="{{ $o->id }}" @selected(old('production_order_id') == $o->id)>{{ $o->order_number }}</option>@endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Date <span class="text-danger">*</span></label>
                    <input type="date" name="reading_date" value="{{ old('reading_date', $date) }}" class="form-control form-control-sm" required>
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Hour <span class="text-danger">*</span></label>
                    <select name="reading_hour" class="form-select form-select-sm" required>
                        @for($h = 0; $h < 24; $h++)
                            <option value="{{ $h }}" @selected((int) old('reading_hour', $hour) === $h)>{{ str_pad($h, 2, '0', STR_PAD_LEFT) }}:00</option>
                        @endfor
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Quality <span class="text-danger">*</span></label>
                    <select name="quality" id="quality" class="form-select form-select-sm" required>
                        <option value="good" @selected(old('quality', 'good') === 'good')>Good</option>
                        <option value="bad" @selected(old('quality') === 'bad')>Bad (record missing)</option>
                    </select>
                </div>
            </div>

            <div class="row g-3 mb-3 fs-13" id="value-fields">
                @foreach($tags as $tag)
                    <div class="col-md-2 col-sm-4">
                        <label class="form-label fw-bold fs-12 text-dark mb-0">{{ $tag->code }} <span class="text-muted fw-normal">{{ $tag->unit }}</span></label>
                        <div class="fs-11 text-muted mb-1">{{ $tag->name }}</div>
                        <input type="number" step="any" name="values[{{ $tag->id }}]" value="{{ old('values.' . $tag->id) }}" class="form-control form-control-sm js-value"
                               data-min="{{ $tag->normal_min }}" data-max="{{ $tag->normal_max }}" placeholder="{{ $tag->normal_min !== null || $tag->normal_max !== null ? $fmt($tag->normal_min) . ' to ' . $fmt($tag->normal_max) : '' }}">
                        <div class="fs-11 text-warning js-hint" style="min-height:14px"></div>
                    </div>
                @endforeach
            </div>

            <div class="alert alert-secondary fs-12 py-2 d-none" id="bad-note">
                Quality Bad records the hour as missing (no values). Fill it later with a substitution on the Hourly Sheet, with a reason code and a supervisor's approval.
            </div>

            <div class="mb-3 fs-13">
                <label class="form-label fw-bold fs-11 text-uppercase text-muted mb-1">Remarks</label>
                <input type="text" name="remarks" value="{{ old('remarks') }}" class="form-control form-control-sm" maxlength="500" placeholder="Optional">
            </div>

            <div class="d-flex justify-content-end gap-2 pt-3 border-top">
                <a href="{{ route('production.dcs.index', ['run' => $run]) }}" class="btn btn-light border px-4">Hourly Sheet</a>
                <button type="submit" class="btn btn-primary px-4"><i class="feather-check me-1"></i> Save and go to next hour</button>
            </div>
        </form>
    </div>
@endsection

@push('scripts')
<script>
    (function () {
        var q = document.getElementById('quality');
        var inputs = document.querySelectorAll('.js-value');
        var note = document.getElementById('bad-note');
        function sync() {
            var bad = q.value === 'bad';
            inputs.forEach(function (i) { i.disabled = bad; if (bad) { i.value = ''; } });
            note.classList.toggle('d-none', !bad);
        }
        q.addEventListener('change', sync);
        inputs.forEach(function (i) {
            i.addEventListener('input', function () {
                var hint = i.parentElement.querySelector('.js-hint');
                var v = parseFloat(i.value), min = parseFloat(i.dataset.min), max = parseFloat(i.dataset.max);
                if (isNaN(v)) { hint.textContent = ''; return; }
                hint.textContent = (!isNaN(min) && v < min) || (!isNaN(max) && v > max) ? 'Outside the normal band' : '';
            });
        });
        sync();
    })();
</script>
@endpush
