@extends('layouts.duralux')

@section('title', 'Raise CAPA | SaaS ERP')
@section('page-title', 'Raise CAPA')
@section('breadcrumb', 'Raise CAPA')

@section('content')
    {{-- QU-04: a CAPA is raised from an NCR — the 5 Whys and a corrective and/or preventive action. A record only. --}}
    <div class="erp-single-panel bg-white">
        @if ($errors->any())
            <div class="alert alert-danger fs-13">{{ $errors->first() }}</div>
        @endif
        <form method="POST" action="{{ route('production.capas.store') }}">
            @csrf
            <input type="hidden" name="ncr_id" value="{{ $ncr->id }}">
            <div class="d-flex justify-content-between align-items-center mb-3 pb-2 border-bottom">
                <h4 class="fw-bold text-dark mb-0">CAPA for NCR <a href="{{ route('production.ncrs.show', $ncr->id) }}" class="font-monospace text-danger">{{ $ncr->ncr_number }}</a></h4>
                <a href="{{ route('production.ncrs.show', $ncr->id) }}" class="btn btn-secondary btn-sm">{{ __('production.cancel') }}</a>
            </div>
            <p class="text-muted fs-12">{{ $ncr->order?->order_number }} · {{ $ncr->operation ? trim($ncr->operation->operation_number . ' ' . $ncr->operation->name) : 'Whole order' }} · {{ $ncr->description }}</p>

            <h6 class="fw-bold mt-3">5 Whys</h6>
            @for($i = 0; $i < 5; $i++)
                <div class="mb-2">
                    <label class="form-label fs-12 text-muted mb-1">Why {{ $i + 1 }}?</label>
                    <input type="text" name="five_whys[]" class="form-control form-control-sm" value="{{ old('five_whys.' . $i) }}" maxlength="500" required>
                </div>
            @endfor

            <h6 class="fw-bold mt-4">Actions <span class="text-muted fw-normal fs-12">(at least one)</span></h6>
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label fs-12 text-muted">Corrective action</label>
                    <textarea name="corrective_action" class="form-control" rows="4" placeholder="Remove the cause of this problem…">{{ old('corrective_action') }}</textarea>
                </div>
                <div class="col-md-6">
                    <label class="form-label fs-12 text-muted">Preventive action</label>
                    <textarea name="preventive_action" class="form-control" rows="4" placeholder="Stop it happening again or elsewhere…">{{ old('preventive_action') }}</textarea>
                </div>
            </div>
            <div class="text-end mt-4">
                <button type="submit" class="btn btn-primary px-4">Raise CAPA</button>
            </div>
        </form>
    </div>
@endsection
