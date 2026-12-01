@php
    $rowStatusVariant = match ($milestone->status) {
        'Active' => 'success',
        'On Hold' => 'warning',
        'Completed' => 'primary',
        'Closed' => 'dark',
        default => 'secondary',
    };

    $rowHealthVariant = match ($milestone->health_state) {
        'on_track' => 'success',
        'at_risk' => 'warning',
        'off_track' => 'danger',
        'blocked' => 'dark',
        default => 'secondary',
    };

    $rowTasksTotal = (int) ($milestone->tasks_count ?? 0);
    $rowTasksDone = (int) ($milestone->completed_tasks_count ?? 0);

    // Task-weighted progress, mirroring the workspace hero: completion_percentage
    // is only a manually-set field and drifts from actual task completion, so the
    // bar/percentage must derive from the task counts shown alongside it.
    $rowTaskProgress = $rowTasksTotal > 0
        ? (int) round(($rowTasksDone / $rowTasksTotal) * 100)
        : (int) ($milestone->completion_percentage ?? 0);

    $rowJsData = [
        'id' => $milestone->id,
        'updateUrl' => route('projects.milestones.update', [$project, $milestone->id]),
        'deleteUrl' => route('projects.milestones.destroy', [$project, $milestone->id]),
        'name' => $milestone->name,
        'description' => $milestone->description,
        'ownerId' => $milestone->owner_id,
        'ownerName' => $milestone->owner?->name,
        'startDate' => $milestone->start_date?->format('Y-m-d'),
        'dueDate' => $milestone->due_date?->format('Y-m-d'),
        'startDateDisplay' => $milestone->start_date?->format('d/m/Y'),
        'dueDateDisplay' => $milestone->due_date?->format('d/m/Y'),
        'status' => $milestone->status,
        'completionPercentage' => $milestone->completion_percentage,
        'billingAmount' => (float) ($milestone->billing_amount ?? 0),
        'billingPercentage' => $milestone->billing_percentage,
        'isInvoiced' => (bool) $milestone->is_invoiced,
    ];

    $rowCloneJsData = array_merge($rowJsData, [
        'name' => $milestone->name ? $milestone->name . ' ' . __('projects.clone_suffix') : '',
    ]);

    $isFirst = isset($loop) && $loop->first;
    $isLast = isset($loop) && $loop->last;
@endphp

<div class="milestone-row {{ $isLast ? '' : 'border-bottom' }} {{ $isFirst ? 'rounded-top-3' : '' }} {{ $isLast ? 'rounded-bottom-3' : '' }} py-3 px-2 px-md-3">
    {{-- Desktop / tablet dense row --}}
    <div class="d-none d-md-flex align-items-center gap-3">
        <div class="avatar-text avatar-md rounded-circle bg-soft-{{ $rowHealthVariant }} text-{{ $rowHealthVariant }} flex-shrink-0">
            <i class="feather-flag"></i>
        </div>

        <div class="flex-grow-1" style="min-width: 180px; max-width: 260px;">
            <a href="{{ route('projects.milestones.show', [$project, $milestone]) }}" class="fw-semibold text-dark text-truncate d-block text-decoration-none">
                {{ $milestone->name }}
            </a>
            @if ($milestone->owner)
                <div class="fs-11 text-muted text-truncate"><i class="feather-user me-1"></i>{{ $milestone->owner->name }}</div>
            @endif
        </div>

        <div style="min-width: 140px; width: 160px;" class="flex-shrink-0">
            <div class="d-flex justify-content-between fs-11 text-muted mb-1">
                <span>{{ $rowTasksDone }} / {{ $rowTasksTotal }}</span>
                <span class="fw-semibold">{{ $rowTaskProgress }}%</span>
            </div>
            <div class="progress ht-6">
                <div class="progress-bar bg-success" role="progressbar" aria-valuenow="{{ $rowTaskProgress }}" aria-valuemin="0" aria-valuemax="100" aria-label="{{ $milestone->name }} progress" style="width: {{ $rowTaskProgress }}%"></div>
            </div>
        </div>

        <div class="fs-12 text-muted flex-shrink-0" style="min-width: 160px;">
            <div>{{ $milestone->start_date?->format('d/m/Y') ?: '—' }} &rarr; {{ $milestone->due_date?->format('d/m/Y') ?: '—' }}</div>
        </div>

        <div class="flex-shrink-0 d-inline-flex align-items-center gap-1" style="min-width: 110px;">
            <x-ui.badge variant="{{ $rowHealthVariant }}" soft>
                {{ __('projects.health_states.' . $milestone->health_state) }}
            </x-ui.badge>
            @if ($milestone->health_reason)
                <i class="feather-info text-muted fs-12" data-bs-toggle="tooltip" title="{{ $milestone->health_reason }}" style="cursor: pointer;"></i>
            @endif
        </div>

        <div class="flex-shrink-0" style="min-width: 100px;">
            @if ($milestone->status)
                <x-ui.badge variant="{{ $rowStatusVariant }}" soft>
                    {{ __('projects.statuses.' . $milestone->status) }}
                </x-ui.badge>
            @else
                <span class="text-muted">—</span>
            @endif
        </div>

        @if ($project->budget_type !== 'Time & Material' && !in_array($project->billing_method, ['Task Based', 'User Based'], true) && ($project->billing_method === 'Project Based' || $project->billing_method === 'Milestone Based' || (float)$milestone->billing_amount > 0))
            <div class="flex-shrink-0 text-end" style="min-width: 120px;">
                @if ($project->billing_method === 'Project Based' && $milestone->billing_percentage !== null)
                    <div class="fw-bold fs-13 text-dark">{{ $milestone->billing_percentage }}%</div>
                    <div class="fs-11 text-muted">{{ format_currency($milestone->billing_amount ?? 0) }}</div>
                @else
                    <div class="fw-bold fs-12 text-dark">{{ format_currency($milestone->billing_amount ?? 0) }}</div>
                @endif
                @if ($milestone->is_invoiced)
                    @if ($milestone->invoice_id)
                        <a href="{{ route('sales.invoices.show', $milestone->invoice_id) }}" class="badge bg-success-subtle text-success fs-10 text-uppercase text-decoration-none" title="{{ __('projects.view_invoice') }}">
                            <i class="feather-check-circle me-1"></i>{{ __('projects.invoiced') }}
                        </a>
                    @else
                        <span class="badge bg-success-subtle text-success fs-10 text-uppercase">{{ __('projects.invoiced') }}</span>
                    @endif
                @elseif ($milestone->status === 'Completed' && (float)$milestone->billing_amount > 0)
                    <a href="{{ route('projects.show', [$project, 'tab' => 'billing']) }}" class="badge bg-info-subtle text-info fs-10 text-uppercase text-decoration-none" title="{{ __('projects.generate_invoice') }}">
                        <i class="feather-file-text me-1"></i>{{ __('projects.ready_to_invoice') }}
                    </a>
                @elseif ((float)$milestone->billing_amount > 0)
                    <span class="badge bg-secondary-subtle text-dark fs-10 text-uppercase">{{ __('projects.unbilled') }}</span>
                @endif
            </div>
        @elseif ($project->budget_type === 'Time & Material')
            <div class="flex-shrink-0 text-end" style="min-width: 120px;">
                <span class="badge bg-secondary-subtle text-dark border fs-10 text-uppercase">
                    <i class="feather-clock me-1"></i>{{ __('projects.billed_via_timesheets') }}
                </span>
            </div>
        @endif

        @if ($canManageMilestones)
            <div class="flex-shrink-0 ms-auto">
                <x-ui.action-dropdown id="milestoneActions{{ $milestone->id }}">
                    <li>
                        <a class="dropdown-item" href="{{ route('projects.milestones.show', [$project, $milestone]) }}">
                            <i class="feather-eye me-2"></i>{{ __('projects.view_milestone') }}
                        </a>
                    </li>
                    <li>
                        <a class="dropdown-item" href="javascript:void(0);" onclick="openMilestoneModal('edit', @js($rowJsData))">
                            <i class="feather-edit-2 me-2"></i>{{ __('projects.edit_milestone') }}
                        </a>
                    </li>
                    <li>
                        <a class="dropdown-item" href="javascript:void(0);" onclick="openMilestoneModal('add', @js($rowCloneJsData))">
                            <i class="feather-copy me-2"></i>{{ __('projects.clone') }}
                        </a>
                    </li>
                    @if (!$milestone->is_invoiced)
                        <li>
                            <a class="dropdown-item text-danger" href="javascript:void(0);"
                               onclick="openDeleteMilestoneModal('{{ route('projects.milestones.destroy', [$project, $milestone->id]) }}', @js($milestone->name), {{ $rowTasksTotal }})">
                                <i class="feather-trash-2 me-2"></i>{{ __('projects.remove') }}
                            </a>
                        </li>
                    @endif
                </x-ui.action-dropdown>
                <form id="milestoneRowDeleteForm{{ $milestone->id }}" method="POST" action="{{ route('projects.milestones.destroy', [$project, $milestone->id]) }}" class="d-none">
                    @csrf
                    @method('DELETE')
                </form>
            </div>
        @endif
    </div>

    {{-- Mobile stacked layout --}}
    <div class="d-md-none">
        <div class="d-flex align-items-start justify-content-between gap-2">
            <div class="d-flex align-items-start gap-2 flex-grow-1" style="min-width: 0;">
                <div class="avatar-text avatar-sm rounded-circle bg-soft-{{ $rowHealthVariant }} text-{{ $rowHealthVariant }} flex-shrink-0">
                    <i class="feather-flag"></i>
                </div>
                <div class="flex-grow-1" style="min-width: 0;">
                    <a href="{{ route('projects.milestones.show', [$project, $milestone]) }}" class="fw-semibold text-dark text-truncate d-block text-decoration-none">
                        {{ $milestone->name }}
                    </a>
                    @if ($milestone->owner)
                        <div class="fs-11 text-muted text-truncate"><i class="feather-user me-1"></i>{{ $milestone->owner->name }}</div>
                    @endif
                </div>
            </div>
            @if ($canManageMilestones)
                <x-ui.action-dropdown id="milestoneActionsMobile{{ $milestone->id }}">
                    <li>
                        <a class="dropdown-item" href="{{ route('projects.milestones.show', [$project, $milestone]) }}">
                            <i class="feather-eye me-2"></i>{{ __('projects.view_milestone') }}
                        </a>
                    </li>
                    <li>
                        <a class="dropdown-item" href="javascript:void(0);" onclick="openMilestoneModal('edit', @js($rowJsData))">
                            <i class="feather-edit-2 me-2"></i>{{ __('projects.edit_milestone') }}
                        </a>
                    </li>
                    <li>
                        <a class="dropdown-item" href="javascript:void(0);" onclick="openMilestoneModal('add', @js($rowCloneJsData))">
                            <i class="feather-copy me-2"></i>{{ __('projects.clone') }}
                        </a>
                    </li>
                    @if (!$milestone->is_invoiced)
                        <li>
                            <a class="dropdown-item text-danger" href="javascript:void(0);"
                               onclick="openDeleteMilestoneModal('{{ route('projects.milestones.destroy', [$project, $milestone->id]) }}', @js($milestone->name), {{ $rowTasksTotal }})">
                                <i class="feather-trash-2 me-2"></i>{{ __('projects.remove') }}
                            </a>
                        </li>
                    @endif
                </x-ui.action-dropdown>
                <form id="milestoneRowDeleteFormMobile{{ $milestone->id }}" method="POST" action="{{ route('projects.milestones.destroy', [$project, $milestone->id]) }}" class="d-none">
                    @csrf
                    @method('DELETE')
                </form>
            @endif
        </div>

        <div class="mt-2">
            <div class="d-flex justify-content-between fs-11 text-muted mb-1">
                <span>{{ $rowTasksDone }} / {{ $rowTasksTotal }} {{ __('projects.tasks') }}</span>
                <span class="fw-semibold">{{ $rowTaskProgress }}%</span>
            </div>
            <div class="progress ht-6">
                <div class="progress-bar bg-success" role="progressbar" aria-valuenow="{{ $rowTaskProgress }}" aria-valuemin="0" aria-valuemax="100" aria-label="{{ $milestone->name }} progress" style="width: {{ $rowTaskProgress }}%"></div>
            </div>
        </div>

        <div class="d-flex flex-wrap align-items-center gap-2 mt-2">
            <span class="d-inline-flex align-items-center gap-1">
                <x-ui.badge variant="{{ $rowHealthVariant }}" soft>
                    {{ __('projects.health_states.' . $milestone->health_state) }}
                </x-ui.badge>
                @if ($milestone->health_reason)
                    <i class="feather-info text-muted fs-12" data-bs-toggle="tooltip" title="{{ $milestone->health_reason }}" style="cursor: pointer;"></i>
                @endif
            </span>
            @if ($milestone->status)
                <x-ui.badge variant="{{ $rowStatusVariant }}" soft>
                    {{ __('projects.statuses.' . $milestone->status) }}
                </x-ui.badge>
            @endif
            @if (!in_array($project->billing_method, ['Task Based', 'User Based'], true) && ((float)$milestone->billing_amount > 0 || $project->billing_method === 'Project Based' || $project->billing_method === 'Milestone Based'))
                <span class="badge bg-light text-dark border fs-11">
                    @if ($project->billing_method === 'Project Based' && $milestone->billing_percentage !== null)
                        <strong>{{ $milestone->billing_percentage }}%</strong> ({{ format_currency($milestone->billing_amount ?? 0) }})
                    @else
                        {{ format_currency($milestone->billing_amount ?? 0) }}
                    @endif
                    @if ($milestone->is_invoiced)
                        · <span class="text-success">{{ __('projects.invoiced') }}</span>
                    @elseif ($milestone->status === 'Completed' && (float)$milestone->billing_amount > 0)
                        · <span class="text-info">{{ __('projects.ready_to_invoice') }}</span>
                    @endif
                </span>
            @endif
            <span class="fs-11 text-muted">{{ $milestone->start_date?->format('d/m/Y') ?: '—' }} &rarr; {{ $milestone->due_date?->format('d/m/Y') ?: '—' }}</span>
        </div>
    </div>
</div>
