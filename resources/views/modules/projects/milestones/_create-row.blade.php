@once
    @push('styles')
        <style>
            .milestone-row-creating {
                background-color: rgba(var(--bs-primary-rgb), 0.04);
                border-left: 3px solid var(--bs-primary);
                animation: milestoneRowSlideIn 150ms ease-out;
            }
            .milestone-row-created-flash {
                animation: milestoneRowFlash 900ms ease-out;
            }
            @keyframes milestoneRowSlideIn {
                from { opacity: 0; transform: translateY(-6px); }
                to { opacity: 1; transform: translateY(0); }
            }
            @keyframes milestoneRowFlash {
                0% { background-color: rgba(var(--bs-success-rgb), 0.12); }
                100% { background-color: transparent; }
            }
        </style>
    @endpush
@endonce

<template id="milestoneCreateRowTemplate" data-store-url="{{ route('projects.milestones.store', $project) }}">
    <div class="milestone-row milestone-row-creating border-bottom py-3 px-2 px-md-3">
        <div class="d-flex align-items-start gap-3">
            <div class="avatar-text avatar-md rounded-circle bg-soft-primary text-primary flex-shrink-0 mt-1">
                <i class="feather-flag"></i>
            </div>

            <div class="flex-grow-1" style="min-width: 0;">
                <div class="d-flex flex-wrap align-items-start gap-2">
                    <div class="flex-grow-1" style="min-width: 200px;">
                        <input type="text" class="form-control form-control-sm odoo-table-input milestone-create-name"
                               placeholder="{{ __('projects.milestone_name') }}" aria-label="{{ __('projects.milestone_name') }}" maxlength="255">
                        <div class="invalid-feedback d-block fs-11 milestone-create-error" data-field="name"></div>
                    </div>

                    <div style="min-width: 180px; width: 200px;">
                        <select class="form-select form-select-sm odoo-table-select milestone-create-owner" data-select2-selector="user" aria-label="{{ __('projects.select_user') }}">
                            <option value="">{{ __('projects.select_user') }}</option>
                            @foreach ($activeMemberOptions as $memberOption)
                                <option value="{{ $memberOption->id }}" data-avatar="{{ $memberOption->avatar_url }}">{{ $memberOption->name }}</option>
                            @endforeach
                        </select>
                        <div class="invalid-feedback d-block fs-11 milestone-create-error" data-field="owner_id"></div>
                    </div>

                    <div style="min-width: 150px; width: 160px;">
                        <input type="date" class="form-control form-control-sm odoo-table-input milestone-create-due-date" aria-label="{{ __('projects.due_date') }}">
                        <div class="invalid-feedback d-block fs-11 milestone-create-error" data-field="due_date"></div>
                    </div>

                    @if (isset($project) && $project->budget_type !== 'Time & Material' && $project->billing_method === 'Project Based' && (float)$project->budget_amount > 0)
                        <div style="min-width: 110px; width: 120px;">
                            <input type="number" step="0.1" min="0" max="100" class="form-control form-control-sm odoo-table-input milestone-create-billing-percentage"
                                   placeholder="Installment %" title="{{ __('projects.installment_percentage') }}" aria-label="{{ __('projects.installment_percentage') }}">
                            <div class="invalid-feedback d-block fs-11 milestone-create-error" data-field="billing_percentage"></div>
                        </div>
                    @elseif (isset($project) && $project->budget_type !== 'Time & Material' && $project->billing_method === 'Milestone Based')
                        <div style="min-width: 130px; width: 140px;">
                            <input type="number" step="0.01" min="0" class="form-control form-control-sm odoo-table-input milestone-create-billing-amount"
                                   placeholder="{{ __('projects.deliverable_price') }}" title="{{ __('projects.deliverable_price') }}" aria-label="{{ __('projects.deliverable_price') }}">
                            <div class="invalid-feedback d-block fs-11 milestone-create-error" data-field="billing_amount"></div>
                        </div>
                    @elseif (isset($project) && $project->budget_type !== 'Time & Material' && $project->billing_method === 'Project Based')
                        <div style="min-width: 130px; width: 140px;">
                            <input type="number" step="0.01" min="0" class="form-control form-control-sm odoo-table-input milestone-create-billing-amount"
                                   placeholder="{{ __('projects.installment_amount') }}" aria-label="{{ __('projects.installment_amount') }}">
                            <div class="invalid-feedback d-block fs-11 milestone-create-error" data-field="billing_amount"></div>
                        </div>
                    @endif

                    <div class="d-flex align-items-center gap-1 flex-shrink-0 pt-1">
                        <button type="button" class="btn btn-sm btn-primary milestone-create-submit" title="{{ __('projects.create') }}">
                            <i class="feather-check"></i>
                        </button>
                        <button type="button" class="btn btn-sm btn-light-brand milestone-create-cancel" title="{{ __('projects.cancel') }}">
                            <i class="feather-x"></i>
                        </button>
                    </div>
                </div>

                <div class="fs-11 text-danger milestone-create-general-error mt-1 d-none"></div>
            </div>
        </div>
    </div>
</template>
