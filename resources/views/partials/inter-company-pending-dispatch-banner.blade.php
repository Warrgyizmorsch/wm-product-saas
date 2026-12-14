@php
    $pendingDispatchList = $pendingDispatchInvoices ?? null;
    if ($pendingDispatchList === null && auth()->check()) {
        $tenantId = (int) (auth()->user()->tenant_id ?? 0);
        if ($tenantId > 0) {
            $activeCompanyId = session('active_company_id') ? (int) session('active_company_id') : null;
            $pendingDispatchList = app(\App\Services\InterCompany\InterCompanyService::class)
                ->pendingDispatchInvoices($tenantId, $activeCompanyId);
        }
    }
    $pendingDispatchList = $pendingDispatchList ?? collect();
@endphp

@if ($pendingDispatchList->isNotEmpty())
    <div class="alert alert-warning border border-warning-subtle shadow-sm rounded-3 mb-3 d-print-none" role="alert">
        <div class="d-flex align-items-start gap-3">
            <div class="flex-shrink-0 mt-0.5 text-warning">
                <i class="feather-alert-triangle fs-20"></i>
            </div>
            <div class="flex-grow-1">
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-1">
                    <h6 class="fw-bold text-dark mb-0 fs-13">
                        Dispatch Order Needed for Auto-Created Inter-Company Sales {{ \Illuminate\Support\Str::plural('Invoice', $pendingDispatchList->count()) }} ({{ $pendingDispatchList->count() }})
                    </h6>
                    <span class="badge bg-warning text-dark fs-10 fw-semibold">Stock Not Yet Deducted</span>
                </div>
                <p class="text-muted fs-12 mb-2">
                    These sales invoices were auto-generated from an inter-company Purchase Invoice. Select the issuing branch and create a Dispatch Order to deduct stock from its warehouse.
                </p>
                <div class="d-flex flex-column gap-1.5">
                    @foreach ($pendingDispatchList as $pInv)
                        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 bg-white bg-opacity-75 border border-warning-subtle rounded-2 px-3 py-2">
                            <div class="fs-12">
                                <a href="{{ route('sales.invoices.show', $pInv->id) }}" class="fw-bold text-primary text-decoration-none me-1">
                                    {{ $pInv->invoice_number }}
                                </a>
                                <span class="text-muted">
                                    • Seller: <strong class="text-dark">{{ $pInv->company?->company_name ?? 'Company' }}</strong>
                                    @if ($pInv->branch)
                                        ({{ $pInv->branch->name }})
                                    @endif
                                    • Buyer: <strong class="text-dark">{{ $pInv->inter_company_target_company_name ?? $pInv->customer?->name ?? '—' }}</strong>
                                    @if ($pInv->inter_company_linked_order_number)
                                        • Source Bill: <span class="font-monospace">{{ $pInv->inter_company_linked_order_number }}</span>
                                    @endif
                                </span>
                                @if ($pInv->inter_company_warning)
                                    <div class="text-muted fs-11 mt-0.5">{{ $pInv->inter_company_warning }}</div>
                                @endif
                            </div>
                            <a href="{{ route('sales.dispatches.create', ['invoice_id' => $pInv->id]) }}" class="btn btn-sm btn-warning fw-semibold text-dark text-nowrap">
                                <i class="feather-truck me-1"></i>Create Dispatch Order
                            </a>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    </div>
@endif
