@props([
    'order',
    'type' => 'sales_order', // 'sales_order' | 'purchase_order'
])

@if($order->is_inter_company)
    @php
        $counterpartLabel = $type === 'sales_order' ? 'Purchase Order' : 'Sales Order';
    @endphp
    @if($order->inter_company_status === 'company_not_found')
        <div class="alert alert-danger border border-danger-subtle d-flex align-items-center gap-3 mb-4 py-2.5 px-3 rounded-3 d-print-none" role="alert">
            <i class="feather-alert-triangle fs-18 text-danger flex-shrink-0"></i>
            <div class="fs-12">
                <strong class="d-block">Warning: Target Company Not Found</strong>
                <span>{{ $order->inter_company_warning ?: ("Target company '{$order->inter_company_target_company_name}' was not found in the database. No automated {$counterpartLabel} was generated.") }}</span>
            </div>
        </div>
    @elseif($order->inter_company_status === 'synced')
        @if($order->inter_company_direction === 'incoming')
            <div class="alert alert-warning border border-warning-subtle d-flex align-items-center gap-3 mb-4 py-2.5 px-3 rounded-3 d-print-none" role="alert">
                <i class="feather-repeat fs-18 text-warning flex-shrink-0"></i>
                <div class="fs-12">
                    <strong class="d-block">Auto-Generated Inter-Company {{ $type === 'sales_order' ? 'Sales Order' : 'Purchase Order' }} ({{ $order->status === 'Draft' ? 'Held for Approval' : $order->status }})</strong>
                    <span>
                        Generated automatically from <strong>{{ $order->inter_company_target_company_name }}</strong>
                        ({{ $order->inter_company_source_type === 'sales_order' ? 'Sales Order' : 'Purchase Order' }}
                        <strong>{{ $order->inter_company_linked_order_number }}</strong>).
                    </span>
                </div>
            </div>
            @if($order->inter_company_warning)
                <div class="alert alert-danger border border-danger-subtle d-flex align-items-center gap-3 mb-4 py-2.5 px-3 rounded-3 d-print-none" role="alert">
                    <i class="feather-alert-triangle fs-18 text-danger flex-shrink-0"></i>
                    <div class="fs-12">
                        <strong class="d-block">Action needed: Product Not Found</strong>
                        <span>{{ $order->inter_company_warning }}</span>
                    </div>
                </div>
            @endif
        @else
            <div class="alert alert-info border border-info-subtle d-flex align-items-center gap-3 mb-4 py-2.5 px-3 rounded-3 d-print-none" role="alert">
                <i class="feather-repeat fs-18 text-info flex-shrink-0"></i>
                <div class="fs-12">
                    <strong class="d-block">Inter-Company Order Replicated</strong>
                    <span>
                        Corresponding {{ $counterpartLabel }}
                        <strong>{{ $order->inter_company_linked_order_number }}</strong>
                        was automatically generated in <strong>{{ $order->inter_company_target_company_name }}</strong> (held for approval).
                    </span>
                </div>
            </div>
        @endif
    @endif
@endif
