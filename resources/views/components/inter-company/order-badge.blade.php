@props([
    'order',
])

@if($order->is_inter_company)
    @if($order->inter_company_status === 'company_not_found')
        <span class="badge bg-soft-danger text-danger border border-danger-subtle px-1.5 py-0.5 fs-10 fw-bold d-inline-flex align-items-center gap-1 mt-1"
              title="{{ $order->inter_company_warning }}">
            <i class="feather-alert-triangle fs-10"></i>
            <span>Company Not Found</span>
        </span>
    @elseif($order->inter_company_status === 'synced')
        @if($order->inter_company_direction === 'incoming')
            <span class="badge bg-soft-warning text-warning border border-warning-subtle px-1.5 py-0.5 fs-10 fw-bold d-inline-flex align-items-center gap-1 mt-1"
                  title="Auto-generated from {{ $order->inter_company_target_company_name }} ({{ $order->inter_company_linked_order_number }})">
                <i class="feather-repeat fs-10"></i>
                <span>Inter-Co ({{ $order->inter_company_linked_order_number }})</span>
            </span>
            @if($order->inter_company_warning)
                <span class="badge bg-soft-danger text-danger border border-danger-subtle px-1.5 py-0.5 fs-10 fw-bold d-inline-flex align-items-center gap-1 mt-1"
                      title="{{ $order->inter_company_warning }}">
                    <i class="feather-alert-triangle fs-10"></i>
                    <span>Product Not Found</span>
                </span>
            @endif
        @else
            <span class="badge bg-soft-info text-info border border-info-subtle px-1.5 py-0.5 fs-10 fw-bold d-inline-flex align-items-center gap-1 mt-1"
                  title="Replicated to {{ $order->inter_company_target_company_name }} as {{ $order->inter_company_linked_order_number }}">
                <i class="feather-repeat fs-10"></i>
                <span>&rarr; {{ $order->inter_company_linked_order_number }}</span>
            </span>
        @endif
    @endif
@endif
