<?php

namespace App\Domains\Projects\Services;

use App\Domains\Projects\Models\Milestone;
use App\Domains\Projects\Models\Project;
use App\Domains\Projects\Models\Task;
use App\Domains\Projects\Models\TaskList;
use App\Domains\Projects\Repositories\ProjectRepositoryInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProjectService
{
    /**
     * Allowed forward status transitions — the single source of truth for the
     * operational project lifecycle. Closed and Cancelled are terminal (no outgoing
     * transitions). Formal project closure is excluded from inline transitions and
     * must occur exclusively through ProjectClosureController::close() via #modalCloseProject.
     */
    private const TRANSITIONS = [
        Project::STATUS_DRAFT     => [Project::STATUS_ACTIVE, Project::STATUS_CANCELLED],
        Project::STATUS_ACTIVE    => [Project::STATUS_ON_HOLD, Project::STATUS_COMPLETED, Project::STATUS_CANCELLED],
        Project::STATUS_ON_HOLD   => [Project::STATUS_ACTIVE, Project::STATUS_CANCELLED],
        Project::STATUS_COMPLETED => [],
        Project::STATUS_CLOSED    => [],
        Project::STATUS_CANCELLED => [],
    ];

    public function __construct(
        private readonly ProjectRepositoryInterface $projects,
        private readonly ActivityLogService $activity,
        private readonly ProjectMemberService $members,
    ) {
    }

    public function list(array $filters = [], int $perPage = 10): LengthAwarePaginator
    {
        return $this->projects->getAll($filters, $perPage);
    }

    /**
     * The same filtered, sorted query as list(), unpaginated — for the
     * export flow. Returns a Builder (not an HTTP response) so this stays
     * usable from non-HTTP contexts (e.g. a future queued export or Artisan
     * command) as well as the controller.
     */
    public function exportQuery(array $filters = []): Builder
    {
        return $this->projects->getQuery($filters);
    }

    public function find(int $id): ?Project
    {
        return $this->projects->find($id);
    }

    /**
     * Whether a project may move from one status to another.
     */
    public function canTransition(string $from, string $to): bool
    {
        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    /**
     * Single authoritative transition check, used by both the full project
     * update() path and inline status editing so the two can never drift out
     * of sync. Same-status "changes" are always allowed (no-op). Throws a
     * ValidationException keyed by $errorField otherwise.
     */
    public function assertTransitionAllowed(string $from, string $to, string $errorField = 'status'): void
    {
        if ($from !== $to && !$this->canTransition($from, $to)) {
            throw ValidationException::withMessages([
                $errorField => "A project cannot move from '{$from}' to '{$to}'.",
            ]);
        }
    }

    /**
     * The one authoritative status-change workflow: validates the transition,
     * persists it, and records project.status_changed with old/new metadata.
     * Used directly by inline status editing, and shared (via
     * persistStatusChange()) with update() when a full-form save changes
     * status, so both entry points produce identical audit records for the
     * same action. A same-status "change" is a no-op: no write, no log entry.
     */
    public function changeStatus(Project $project, string $newStatus, string $errorField = 'status'): Project
    {
        $oldStatus = $project->status;

        $this->assertTransitionAllowed($oldStatus, $newStatus, $errorField);

        if ($newStatus === $oldStatus) {
            return $project;
        }

        return DB::transaction(fn () => $this->persistStatusChange($project, [], $oldStatus, $newStatus));
    }

    /**
     * Persists a status change (optionally alongside other field changes from
     * a full-form save) and records the single project.status_changed entry
     * for it. The only place that writes a status change to the database or
     * logs it, so changeStatus() and update() can never disagree about what
     * happened.
     */
    private function persistStatusChange(Project $project, array $otherData, string $oldStatus, string $newStatus): Project
    {
        $project = $this->projects->update($project->id, array_merge($otherData, ['status' => $newStatus]));

        $this->activity->record(
            $project,
            'project.status_changed',
            "Project {$project->project_code} status changed",
            "Status changed from '{$oldStatus}' to '{$newStatus}'",
            $project,
            ['old' => $oldStatus, 'new' => $newStatus],
        );

        return $project;
    }

    /**
     * The statuses a project may be set to next, for building transition-aware
     * status pickers. Includes the current status first (so re-selecting it is
     * always a valid no-op), followed by its allowed forward transitions.
     * Terminal statuses (Closed, Cancelled) return only themselves.
     *
     * @return list<string>
     */
    public function availableStatusTransitions(Project $project): array
    {
        return array_merge([$project->status], self::TRANSITIONS[$project->status] ?? []);
    }

    public function summary(): array
    {
        return [
            'total'  => $this->projects->countAll(),
            'active' => $this->projects->countByStatus(Project::STATUS_ACTIVE),
        ];
    }

    /**
     * Build the dashboard stats (task/milestone/member/hours breakdowns) for a
     * project's details page from collections already loaded by the caller —
     * this performs no additional queries.
     */
    public function dashboardStats(
        Project $project,
        Collection $taskLists,
        Collection $tasksByList,
        Collection $allTasks,
        Collection $milestones,
        Collection $members,
    ): array {
        $inProgressStatuses = [Task::STATUS_IN_PROGRESS, Task::STATUS_REVIEW];

        $totalTasks = $allTasks->count();
        $completedTasks = $allTasks->where('status', Task::STATUS_COMPLETED)->count();
        $cancelledTasks = $allTasks->where('status', Task::STATUS_CANCELLED)->count();
        $eligibleTasks = $allTasks->where('status', '!=', Task::STATUS_CANCELLED)->count();
        $inProgressTasks = $allTasks->whereIn('status', $inProgressStatuses)->count();

        $totalMilestones = $milestones->count();
        $completedMilestones = $milestones->where('status', Milestone::STATUS_COMPLETED)->count();
        $activeMilestones = $milestones->where('status', Milestone::STATUS_ACTIVE)->count();

        $upcomingMilestones = $milestones
            ->whereNotIn('status', [Milestone::STATUS_COMPLETED, Milestone::STATUS_CLOSED])
            ->sortBy('due_date')
            ->take(5)
            ->values();

        $hoursTracked = (float) $allTasks->sum(fn (Task $task) => (float) $task->actual_hours);
        $budgetHours = (float) ($project->budget_hours ?? 0);

        $taskListProgress = $taskLists->mapWithKeys(function (TaskList $taskList) use ($tasksByList) {
            $listTasks = $tasksByList->get($taskList->id, collect());
            $total = $listTasks->count();
            $eligible = $listTasks->where('status', '!=', Task::STATUS_CANCELLED)->count();
            $done = $listTasks->where('status', Task::STATUS_COMPLETED)->count();

            return [$taskList->id => [
                'total'    => $total,
                'eligible' => $eligible,
                'done'     => $done,
                'percent'  => $eligible > 0 ? (int) round($done / $eligible * 100) : 0,
            ]];
        });

        return [
            'tasks' => [
                'total'       => $totalTasks,
                'eligible'    => $eligibleTasks,
                'done'        => $completedTasks,
                'in_progress' => $inProgressTasks,
                'todo'        => max($totalTasks - $completedTasks - $cancelledTasks - $inProgressTasks, 0),
                'percent'     => $eligibleTasks > 0 ? (int) round($completedTasks / $eligibleTasks * 100) : 0,
            ],
            'milestones' => [
                'total'     => $totalMilestones,
                'completed' => $completedMilestones,
                'active'    => $activeMilestones,
                'percent'   => $totalMilestones > 0 ? (int) round($completedMilestones / $totalMilestones * 100) : 0,
                'upcoming'  => $upcomingMilestones,
            ],
            'members' => [
                'total'  => $members->count(),
                'active' => $members->where('is_active', true)->count(),
            ],
            'hours' => [
                'tracked' => $hoursTracked,
                'budget'  => $budgetHours,
                'percent' => $budgetHours > 0 ? (int) round(min($hoursTracked / $budgetHours, 1) * 100) : null,
            ],
            'task_lists' => $taskListProgress,
        ];
    }

    /**
     * SQL-aggregated equivalent of dashboardStats() so project overview pages do
     * not have to hydrate thousands of Task models (and nested relations) into RAM.
     */
    public function dashboardStatsSummary(
        Project $project,
        Collection $taskLists,
        Collection $milestones,
        Collection $members,
    ): array {
        $taskStats = Task::query()
            ->where('project_id', $project->id)
            ->selectRaw(
                'COUNT(*) as total_count, '
                . 'COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as completed_count, '
                . 'COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as cancelled_count, '
                . 'COALESCE(SUM(CASE WHEN status IN (?, ?) THEN 1 ELSE 0 END), 0) as in_progress_count, '
                . 'COALESCE(SUM(actual_hours), 0) as hours_tracked',
                [
                    Task::STATUS_COMPLETED,
                    Task::STATUS_CANCELLED,
                    Task::STATUS_IN_PROGRESS,
                    Task::STATUS_REVIEW,
                ]
            )
            ->first();

        $totalTasks = (int) ($taskStats->total_count ?? 0);
        $completedTasks = (int) ($taskStats->completed_count ?? 0);
        $cancelledTasks = (int) ($taskStats->cancelled_count ?? 0);
        $eligibleTasks = max($totalTasks - $cancelledTasks, 0);
        $inProgressTasks = (int) ($taskStats->in_progress_count ?? 0);

        $totalMilestones = $milestones->count();
        $completedMilestones = $milestones->where('status', Milestone::STATUS_COMPLETED)->count();
        $activeMilestones = $milestones->where('status', Milestone::STATUS_ACTIVE)->count();

        $upcomingMilestones = $milestones
            ->whereNotIn('status', [Milestone::STATUS_COMPLETED, Milestone::STATUS_CLOSED])
            ->sortBy('due_date')
            ->take(5)
            ->values();

        $hoursTracked = (float) ($taskStats->hours_tracked ?? 0.0);
        $budgetHours = (float) ($project->budget_hours ?? 0);

        $taskListAggregates = $taskLists->isNotEmpty()
            ? Task::query()
                ->where('project_id', $project->id)
                ->whereNotNull('task_list_id')
                ->selectRaw(
                    'task_list_id, COUNT(*) as total_count, '
                    . 'COALESCE(SUM(CASE WHEN status != ? THEN 1 ELSE 0 END), 0) as eligible_count, '
                    . 'COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as done_count',
                    [Task::STATUS_CANCELLED, Task::STATUS_COMPLETED]
                )
                ->groupBy('task_list_id')
                ->get()
                ->keyBy('task_list_id')
            : collect();

        $taskListProgress = $taskLists->mapWithKeys(function (TaskList $taskList) use ($taskListAggregates) {
            $row = $taskListAggregates->get($taskList->id);
            $total = (int) ($row->total_count ?? 0);
            $eligible = (int) ($row->eligible_count ?? 0);
            $done = (int) ($row->done_count ?? 0);

            return [$taskList->id => [
                'total'    => $total,
                'eligible' => $eligible,
                'done'     => $done,
                'percent'  => $eligible > 0 ? (int) round($done / $eligible * 100) : 0,
            ]];
        });

        return [
            'tasks' => [
                'total'       => $totalTasks,
                'eligible'    => $eligibleTasks,
                'done'        => $completedTasks,
                'in_progress' => $inProgressTasks,
                'todo'        => max($totalTasks - $completedTasks - $cancelledTasks - $inProgressTasks, 0),
                'percent'     => $eligibleTasks > 0 ? (int) round($completedTasks / $eligibleTasks * 100) : 0,
            ],
            'milestones' => [
                'total'     => $totalMilestones,
                'completed' => $completedMilestones,
                'active'    => $activeMilestones,
                'percent'   => $totalMilestones > 0 ? (int) round($completedMilestones / $totalMilestones * 100) : 0,
                'upcoming'  => $upcomingMilestones,
            ],
            'members' => [
                'total'  => $members->count(),
                'active' => $members->where('is_active', true)->count(),
            ],
            'hours' => [
                'tracked' => $hoursTracked,
                'budget'  => $budgetHours,
                'percent' => $budgetHours > 0 ? (int) round(min($hoursTracked / $budgetHours, 1) * 100) : null,
            ],
            'task_lists' => $taskListProgress,
        ];
    }

    public function getNextProjectCode(?int $tenantId = null, ?int $branchId = null): string
    {
        $tenantId = $tenantId ?? (tenant_id() ?? (app()->bound(\App\Core\Tenant\TenantContext::class) ? app(\App\Core\Tenant\TenantContext::class)->id() : null) ?? 1);
        $branchId = $branchId ?? (branch_id() ?? (app()->bound(\App\Core\Branch\BranchContext::class) ? app(\App\Core\Branch\BranchContext::class)->id() : null));

        $latest = $this->projects->latestCode($tenantId, $branchId);

        $nextSeq = $latest ? intval(str_replace('PRJ-', '', $latest)) + 1 : 1;

        do {
            $candidate = 'PRJ-' . str_pad((string) $nextSeq, 4, '0', STR_PAD_LEFT);
            $exists = Project::withoutGlobalScopes()
                ->withTrashed()
                ->where('tenant_id', $tenantId)
                ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
                ->where('project_code', $candidate)
                ->exists();
            if ($exists) {
                $nextSeq++;
            }
        } while ($exists);

        return $candidate;
    }

    public function create(array $data): Project
    {
        return DB::transaction(function () use ($data) {
            $tenantId = $data['tenant_id'] ?? (tenant_id() ?? (app()->bound(\App\Core\Tenant\TenantContext::class) ? app(\App\Core\Tenant\TenantContext::class)->id() : null) ?? 1);
            $branchId = $data['branch_id'] ?? (branch_id() ?? (app()->bound(\App\Core\Branch\BranchContext::class) ? app(\App\Core\Branch\BranchContext::class)->id() : null));
            $companyId = $data['company_id'] ?? (company_id() ?? (app()->bound(\App\Core\Company\CompanyContext::class) ? app(\App\Core\Company\CompanyContext::class)->id() : null));

            $data['tenant_id'] = $tenantId;
            if ($branchId !== null && empty($data['branch_id'])) {
                $data['branch_id'] = $branchId;
            }
            if ($companyId !== null && empty($data['company_id'])) {
                $data['company_id'] = $companyId;
            }

            $data['project_code'] = $data['project_code'] ?? $this->getNextProjectCode($tenantId, $data['branch_id'] ?? null);
            if (array_key_exists('budget_amount', $data) && $data['budget_amount'] !== null && $data['budget_amount'] !== '') {
                $data['budget_amount'] = convert_to_base((float) $data['budget_amount']);
            }

            $project = $this->projects->create($data);

            $this->members->ensureCollaborator($project, $project->owner_id);
            if ($project->manager_id) {
                $this->members->ensureCollaborator($project, $project->manager_id);
            }

            $this->activity->record(
                $project,
                'project.created',
                "Project {$project->project_code} created",
                "Project '{$project->name}' created with status '{$project->status}'",
                $project,
            );

            return $project;
        });
    }

    public function update(Project $project, array $data): Project
    {
        $oldStatus = $project->status;
        $newStatus = $data['status'] ?? $oldStatus;

        $this->assertTransitionAllowed($oldStatus, $newStatus);

        return DB::transaction(function () use ($project, $data, $oldStatus, $newStatus) {
            if (array_key_exists('budget_amount', $data) && $data['budget_amount'] !== null && $data['budget_amount'] !== '') {
                $data['budget_amount'] = convert_to_base((float) $data['budget_amount']);
            }

            if ($newStatus !== $oldStatus) {
                $otherData = collect($data)->except('status')->all();

                $project = $this->persistStatusChange($project, $otherData, $oldStatus, $newStatus);
            } else {
                $project = $this->projects->update($project->id, $data);

                $this->activity->record(
                    $project,
                    'project.updated',
                    "Project {$project->project_code} updated",
                    "Project '{$project->name}' details updated",
                    $project,
                );
            }

            $this->members->ensureCollaborator($project, $project->owner_id);
            if ($project->manager_id) {
                $this->members->ensureCollaborator($project, $project->manager_id);
            }

            return $project;
        });
    }

    /**
     * Update a single field on a project (inline-edit). Kept independent of
     * update()'s status-transition machinery, since none of the fields using
     * this path today (starting with `name`) participate in that workflow.
     */
    public function updateField(Project $project, string $field, mixed $value): mixed
    {
        return DB::transaction(function () use ($project, $field, $value) {
            $project = $this->projects->update($project->id, [$field => $value]);

            $this->activity->record(
                $project,
                'project.updated',
                "Project {$project->project_code} updated",
                "Project '{$project->name}' details updated",
                $project,
            );

            return $project->{$field};
        });
    }

    public function delete(Project $project): bool
    {
        return DB::transaction(function () use ($project) {
            $this->activity->record(
                $project,
                'project.deleted',
                "Project {$project->project_code} deleted",
                "Project '{$project->name}' was deleted",
                $project,
            );

            return $this->projects->delete($project->id);
        });
    }
}
