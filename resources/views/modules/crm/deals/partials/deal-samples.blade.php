{{-- Samples tab of the deal page: every sample sent to this deal's customer. The "Request sample" box is deal-sample-modal.blade.php
     (kept outside the tab area so the modal is not hidden behind its backdrop). A lead has no samples of its own: it is converted
     to a deal first, then the samples are recorded here. Needs $deal with samples.product, samples.uom, samples.requestedBy loaded. --}}
@php
    $sampleQty = fn ($q) => rtrim(rtrim(number_format((float) $q, 4, '.', ''), '0'), '.');
@endphp

<div class="card border shadow-sm mb-4" style="border-radius: 4px; border-color: #e2e8f0 !important; background-color: #ffffff;" id="sectionSamples">
    <div class="card-body p-4">
        <div class="d-flex justify-content-between align-items-center mb-3 border-bottom pb-2">
            <h5 class="fw-bold text-dark mb-0 fs-16"><i class="feather-package text-primary me-2"></i>Samples sent to the customer</h5>
            @can('update', $deal)
                <button type="button" class="btn btn-sm btn-primary px-3" data-bs-toggle="modal" data-bs-target="#dealSampleModal">
                    <i class="feather-plus me-1"></i>Request sample
                </button>
            @endcan
        </div>

        @if ($deal->samples->isEmpty())
            <div class="text-center py-4 text-muted border border-dashed rounded-3 bg-white fs-12">
                <i class="feather-package fs-24 mb-1 d-block opacity-50"></i>
                No sample recorded on this deal yet.
            </div>
        @else
            @foreach ($deal->samples as $sample)
                @php
                    $sampleBadge = ['Requested' => 'warning', 'Sent' => 'info', 'Accepted' => 'success', 'Rejected' => 'danger'][$sample->status] ?? 'primary';
                @endphp
                <div class="border rounded-3 p-3 mb-2 d-flex flex-wrap justify-content-between align-items-start gap-3 bg-white">
                    <div class="flex-grow-1" style="min-width: 240px;">
                        <div class="d-flex align-items-center gap-2 flex-wrap mb-1">
                            <span class="fw-bold text-dark fs-13">{{ $sample->product?->name ?? '—' }}</span>
                            <span class="badge bg-soft-{{ $sampleBadge }} text-{{ $sampleBadge }}">{{ $sample->status }}</span>
                            @if ($sample->requires_coa)
                                <span class="badge bg-soft-success text-success">With CoA</span>
                            @endif
                        </div>
                        <div class="text-muted fs-12">
                            Quantity: <strong class="text-dark">{{ $sample->quantity === null ? '—' : $sampleQty($sample->quantity) . ' ' . $sample->uom?->code }}</strong>
                            <span class="mx-1">·</span>Requested: <strong class="text-dark">{{ $sample->requested_on?->format('d M Y') }}</strong>
                            <span class="mx-1">·</span>Sent: <strong class="text-dark">{{ $sample->sent_on?->format('d M Y') ?? '—' }}</strong>
                            @if ($sample->requestedBy)
                                <span class="mx-1">·</span>By: <strong class="text-dark">{{ $sample->requestedBy->name }}</strong>
                            @endif
                        </div>
                        @if ($sample->notes)
                            <div class="fs-12 text-secondary mt-1" style="word-break: break-word;">{{ $sample->notes }}</div>
                        @endif
                    </div>

                    @can('update', $deal)
                        <div class="d-flex align-items-center gap-1 flex-shrink-0">
                            @foreach ([['Requested', 'Sent', 'Mark as sent', 'btn-info'], ['Sent', 'Accepted', 'Accept', 'btn-success'], ['Sent', 'Rejected', 'Reject', 'btn-outline-danger']] as [$from, $to, $label, $btnClass])
                                @if ($sample->status === $from)
                                    <form method="POST" action="{{ route('crm.deals.samples.status', [$deal, $sample]) }}">
                                        @csrf
                                        @method('PATCH')
                                        <input type="hidden" name="status" value="{{ $to }}">
                                        <button type="submit" class="btn btn-sm {{ $btnClass }} px-3 py-1 fs-12 text-nowrap">{{ $label }}</button>
                                    </form>
                                @endif
                            @endforeach
                            <form method="POST" action="{{ route('crm.deals.samples.destroy', [$deal, $sample]) }}" onsubmit="return confirm('Remove this sample from the deal?');">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn btn-sm btn-light border text-danger px-2 py-1" title="Remove sample"><i class="feather-trash-2"></i></button>
                            </form>
                        </div>
                    @endcan
                </div>
            @endforeach
        @endif
    </div>
</div>
