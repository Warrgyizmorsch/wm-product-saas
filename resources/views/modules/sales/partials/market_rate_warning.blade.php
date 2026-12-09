@if (!empty($warnings))
    <div class="alert alert-warning py-2.5 px-3 fs-13 mb-3 d-print-none" @if (!empty($maxWidth)) style="max-width: {{ $maxWidth }}; margin: 0 auto 1rem auto;" @endif>
        <div class="d-flex align-items-start gap-2">
            <i class="feather-alert-triangle text-warning fs-16 mt-0.5 flex-shrink-0"></i>
            <div>
                <strong>Market Rate Mismatch:</strong> The rate on one or more lines does not match the approved weekly market rate.
                <ul class="mb-0 mt-1 ps-3">
                    @foreach ($warnings as $warning)
                        <li>{{ $warning }}</li>
                    @endforeach
                </ul>
            </div>
        </div>
    </div>
@endif
