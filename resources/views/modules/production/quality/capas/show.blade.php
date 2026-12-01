@extends('layouts.duralux')

@section('title', 'CAPA Details | SaaS ERP')
@section('page-title', 'Corrective & Preventive Action (CAPA)')
@section('breadcrumb', 'CAPA Details')

@section('page-actions')
    <a href="{{ route('production.capas.index') }}" class="btn btn-secondary me-2">
        <i class="feather-arrow-left me-2"></i>{{ __('production.back_to_list') }}</a>
    @if($capa->ncr)
        <a href="{{ route('production.ncrs.show', $capa->ncr->id) }}" class="btn btn-outline-danger">
            <i class="feather-alert-triangle me-2"></i>View NCR {{ $capa->ncr->ncr_number }}</a>
    @endif
@endsection

@section('content')
    {{-- QU-04: record only — raised from an NCR with the 5 Whys and corrective / preventive actions; closed with the login password. --}}
    <div class="erp-single-panel bg-white">
        <div class="d-flex justify-content-between align-items-center mb-4 pb-3 border-bottom">
            <div>
                <h4 class="fw-bold text-dark mb-1">CAPA: {{ $capa->capa_number }}</h4>
                <div class="text-muted fs-12">
                    Raised by: <strong class="text-dark">{{ $capa->raiser?->name ?? '—' }}</strong>
                    <span class="mx-2">•</span>
                    Raised on: <strong class="text-dark">{{ optional($capa->created_at)->format('d M Y, H:i') ?? '—' }}</strong>
                </div>
            </div>
            <div>
                @if($capa->status === 'closed')
                    <span class="badge bg-soft-success text-success px-3 py-1.5 rounded-pill text-uppercase">Closed</span>
                @else
                    <span class="badge bg-soft-primary text-primary px-3 py-1.5 rounded-pill text-uppercase">{{ $capa->status }}</span>
                @endif
            </div>
        </div>

        <div class="row g-4">
            {{-- Left Column: Linked NCR & Actions --}}
            <div class="col-md-6 border-end">
                <h5 class="fw-bold text-dark mb-3">NCR &amp; Actions</h5>

                <div class="row erp-form-row mb-2">
                    <div class="col-md-4"><span class="fw-semibold text-muted fs-13">Linked NCR:</span></div>
                    <div class="col-md-8">
                        @if($capa->ncr)
                            <a href="{{ route('production.ncrs.show', $capa->ncr->id) }}" class="font-monospace fw-bold text-danger">
                                {{ $capa->ncr->ncr_number }}
                            </a>
                            <span class="badge bg-soft-secondary text-dark ms-1">{{ $capa->ncr->sourceLabel() }}</span>
                        @else
                            <span class="text-muted">—</span>
                        @endif
                    </div>
                </div>

                @if($capa->ncr?->order)
                    <div class="row erp-form-row mb-2">
                        <div class="col-md-4"><span class="fw-semibold text-muted fs-13">Production Order:</span></div>
                        <div class="col-md-8">
                            <a href="{{ route('production.orders.show', $capa->ncr->order->id) }}" class="fw-bold text-primary">
                                {{ $capa->ncr->order->order_number }}
                            </a>
                            @if($capa->ncr->order->product)
                                <span class="text-muted fs-12 ms-1">({{ $capa->ncr->order->product->name }})</span>
                            @endif
                        </div>
                    </div>
                @endif

                @if($capa->ncr)
                    <div class="row erp-form-row mb-2">
                        <div class="col-md-4"><span class="fw-semibold text-muted fs-13">Operation:</span></div>
                        <div class="col-md-8 text-dark fs-13">
                            {{ $capa->ncr->operation ? trim($capa->ncr->operation->operation_number . ' ' . $capa->ncr->operation->name) : ($capa->ncr->source === 'final_qc' ? 'Whole order (final QC)' : '—') }}
                        </div>
                    </div>
                @endif

                <div class="mt-3 bg-light p-3 rounded border border-dashed mb-3">
                    <span class="fw-semibold text-muted d-block fs-11 text-uppercase mb-1.5">Corrective Action</span>
                    <p class="mb-0 text-dark fs-13">{{ $capa->corrective_action ?: 'None specified.' }}</p>
                </div>

                <div class="bg-light p-3 rounded border border-dashed">
                    <span class="fw-semibold text-muted d-block fs-11 text-uppercase mb-1.5">Preventive Action</span>
                    <p class="mb-0 text-dark fs-13">{{ $capa->preventive_action ?: 'None specified.' }}</p>
                </div>
            </div>

            {{-- Right Column: 5 Whys & Closure --}}
            <div class="col-md-6">
                <h5 class="fw-bold text-dark mb-3">5 Whys</h5>

                <div class="card border border-light shadow-sm mb-4 bg-light">
                    <div class="card-body py-3">
                        @php $whys = $capa->fiveWhys(); @endphp
                        @if(count($whys) > 0)
                            <ol class="fs-13 text-dark mb-0 ps-3">
                                @foreach($whys as $why)
                                    <li class="mb-2">{{ $why }}</li>
                                @endforeach
                            </ol>
                        @else
                            <p class="text-muted fs-12 mb-0">No 5 Whys recorded.</p>
                        @endif
                    </div>
                </div>

                @if($capa->status !== 'closed')
                    <div class="border p-3 rounded border-success bg-light">
                        <h6 class="fw-bold text-success mb-3"><i class="feather-check-circle me-1"></i>Close CAPA</h6>
                        <form method="POST" action="{{ route('production.quality.capas.close', $capa->id) }}">
                            @csrf
                            <div class="mb-3">
                                <label class="form-label text-muted fs-12 fw-semibold">Closing remarks <span class="fw-normal">(optional)</span></label>
                                <textarea name="closing_remarks" class="form-control form-control-sm" rows="2" placeholder="Optional closing notes…">{{ old('closing_remarks') }}</textarea>
                            </div>
                            <div class="mb-3">
                                <label class="form-label text-muted fs-12 fw-semibold">
                                    E-signature (your login password)
                                    <i class="feather-info text-muted ms-1" data-bs-toggle="tooltip" title="Your e-signature is your login password."></i>
                                </label>
                                <input type="password" name="esignature" class="form-control form-control-sm" placeholder="Your login password" autocomplete="current-password" required>
                            </div>
                            <button type="submit" class="btn btn-success btn-sm w-100">Close CAPA</button>
                        </form>
                    </div>
                @else
                    <div class="alert alert-success d-flex align-items-start mb-0 py-3">
                        <i class="feather-check-circle fs-20 me-3 mt-0.5"></i>
                        <div>
                            <strong class="d-block mb-1">Closed</strong>
                            <span class="fs-12 text-success-800 d-block mb-1">
                                Closed by <strong>{{ $capa->closer?->name ?? ('User #' . $capa->closed_by) }}</strong>
                                at {{ optional($capa->closed_at)->format('d M Y, H:i') ?? '—' }}
                            </span>
                            @if($capa->effectiveness_review)
                                <span class="fs-12 text-success-800 d-block mb-1">Closing remarks: <em>{{ $capa->effectiveness_review }}</em></span>
                            @endif
                            <span class="font-monospace text-muted fs-10">E-signature ref: {{ $capa->esignature_closed }}</span>
                        </div>
                    </div>
                @endif
            </div>
        </div>
    </div>
@endsection
