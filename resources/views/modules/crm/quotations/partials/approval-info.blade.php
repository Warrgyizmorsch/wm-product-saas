{{-- The (i) icon next to a quotation's status: who has to approve it (decided by its discount) or who approved it.
     Needs $quotation. The text comes from QuotationApprovalService::describe(). --}}
@if ($quotation->status !== 'Draft' || $quotation->approval_role)
    <i class="feather-info text-muted ms-1 fs-13" style="cursor: help;" title="{{ $quotation->approval_info }}" data-bs-toggle="tooltip" data-bs-placement="top"></i>
@endif
