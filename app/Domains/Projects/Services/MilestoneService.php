<?php

namespace App\Domains\Projects\Services;

use App\Domains\Projects\Events\MilestoneCompleted;
use App\Domains\Projects\Models\Milestone;
use App\Domains\Projects\Models\Project;
use App\Domains\Projects\Repositories\MilestoneRepositoryInterface;
use App\Domains\Projects\Repositories\TaskDependencyRepositoryInterface;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MilestoneService
{
    public const HEALTH_ON_TRACK = 'on_track';
    public const HEALTH_AT_RISK = 'at_risk';
    public const HEALTH_OFF_TRACK = 'off_track';
    public const HEALTH_BLOCKED = 'blocked';
    public const HEALTH_NOT_APPLICABLE = 'not_applicable';

    /**
     * How many percentage points a milestone may lag behind its expected
     * (date-based) pace before it's considered "at risk" rather than "on track".
     */
    private const AT_RISK_PACE_THRESHOLD = 15;

    public function __construct(
        private readonly MilestoneRepositoryInterface $milestones,
        private readonly TaskDependencyRepositoryInterface $dependencies,
        private readonly ActivityLogService $activity,
        private readonly ProjectMemberService $members,
    ) {
    }

    public function list(Project $project): Collection
    {
        return $this->milestones->getForProject($project->id);
    }

    public function paginateAll(array $filters, int $perPage = 10): LengthAwarePaginator
    {
        return $this->milestones->paginateAll($filters, $perPage);
    }

    public function find(int $id): ?Milestone
    {
        return $this->milestones->find($id);
    }

    public function create(Project $project, array $data): Milestone
    {
        return DB::transaction(function () use ($project, $data) {
            $data['project_id'] = $project->id;
            $data['tenant_id'] = $project->tenant_id;
            $data['company_id'] = $data['company_id'] ?? $project->company_id;
            $data['branch_id'] = $data['branch_id'] ?? $project->branch_id;
            if (isset($data['billing_percentage']) && $data['billing_percentage'] !== '' && (!isset($data['billing_amount']) || (float)$data['billing_amount'] <= 0)) {
                $budget = (float) ($project->budget_amount ?? 0);
                $data['billing_amount'] = $budget > 0 ? round(((float)$data['billing_percentage'] / 100) * $budget, 2) : 0;
            } elseif (isset($data['billing_amount']) && $data['billing_amount'] !== '' && (float) $data['billing_amount'] > 0) {
                $data['billing_amount'] = convert_to_base((float) $data['billing_amount']);
            }
            unset($data['billing_percentage']);

            if (array_key_exists('billing_amount', $data) && ($data['billing_amount'] === '' || $data['billing_amount'] === null)) {
                $data['billing_amount'] = 0;
            }
            if (isset($data['status']) && $data['status'] === Milestone::STATUS_COMPLETED && (!isset($data['completion_percentage']) || (int)$data['completion_percentage'] < 100)) {
                $data['completion_percentage'] = 100;
            }

            $milestone = $this->milestones->create($data);

            if ($milestone->owner_id) {
                $this->members->ensureCollaborator($project, $milestone->owner_id);
            }

            $this->activity->record(
                $project,
                'milestone.created',
                "Milestone '{$milestone->name}' created",
                null,
                $milestone,
            );

            return $milestone;
        });
    }

    public function update(Milestone $milestone, array $data): Milestone
    {
        $oldStatus = $milestone->status;
        $newStatus = $data['status'] ?? $oldStatus;

        return DB::transaction(function () use ($milestone, $data, $oldStatus, $newStatus) {
            $project = $milestone->project;
            if (isset($data['billing_percentage']) && $data['billing_percentage'] !== '' && (!isset($data['billing_amount']) || (float)$data['billing_amount'] <= 0)) {
                $budget = (float) ($project->budget_amount ?? 0);
                $data['billing_amount'] = $budget > 0 ? round(((float)$data['billing_percentage'] / 100) * $budget, 2) : 0;
            } elseif (isset($data['billing_amount']) && $data['billing_amount'] !== '' && (float) $data['billing_amount'] > 0) {
                $data['billing_amount'] = convert_to_base((float) $data['billing_amount']);
            }
            unset($data['billing_percentage']);

            if (array_key_exists('billing_amount', $data) && ($data['billing_amount'] === '' || $data['billing_amount'] === null)) {
                $data['billing_amount'] = 0;
            }
            if ($newStatus === Milestone::STATUS_COMPLETED && (!isset($data['completion_percentage']) || (int)$data['completion_percentage'] < 100)) {
                $data['completion_percentage'] = 100;
            }
            $milestone = $this->milestones->update($milestone->id, $data);

            if ($milestone->owner_id) {
                $this->members->ensureCollaborator($project, $milestone->owner_id);
            }

            if ($newStatus !== $oldStatus && $newStatus === Milestone::STATUS_COMPLETED) {
                $this->activity->record(
                    $project,
                    'milestone.completed',
                    "Milestone '{$milestone->name}' completed",
                    null,
                    $milestone,
                    ['old_status' => $oldStatus, 'new_status' => $newStatus],
                );

                $actor = auth()->user() ?? $project?->manager ?? $project?->owner ?? User::first();
                if ($actor) {
                    event(new MilestoneCompleted($milestone, $actor));
                }
            } else {
                $this->activity->record(
                    $project,
                    'milestone.updated',
                    "Milestone '{$milestone->name}' updated",
                    null,
                    $milestone,
                );
            }

            return $milestone;
        });
    }

    /**
     * Update a single field on a milestone (inline-edit). Kept independent of
     * update()'s completion-activity branching, since none of the fields using
     * this path today participate in that workflow.
     */
    public function updateField(Milestone $milestone, string $field, mixed $value): mixed
    {
        $oldStatus = $milestone->status;

        return DB::transaction(function () use ($milestone, $field, $value, $oldStatus) {
            $project = $milestone->project;
            $milestone = $this->milestones->update($milestone->id, [$field => $value]);

            if ($field === 'owner_id' && $milestone->owner_id) {
                $this->members->ensureCollaborator($project, $milestone->owner_id);
            }

            if ($field === 'status' && $value === Milestone::STATUS_COMPLETED) {
                $milestone = $this->milestones->update($milestone->id, ['completion_percentage' => 100]);
            }

            if ($field === 'status' && $value === Milestone::STATUS_COMPLETED && $oldStatus !== Milestone::STATUS_COMPLETED) {
                $this->activity->record(
                    $project,
                    'milestone.completed',
                    "Milestone '{$milestone->name}' completed",
                    null,
                    $milestone,
                    ['old_status' => $oldStatus, 'new_status' => $value],
                );

                $actor = auth()->user() ?? $project?->manager ?? $project?->owner ?? User::first();
                if ($actor) {
                    event(new MilestoneCompleted($milestone, $actor));
                }
            } else {
                $this->activity->record(
                    $project,
                    'milestone.updated',
                    "Milestone '{$milestone->name}' updated",
                    null,
                    $milestone,
                );
            }

            return $milestone->{$field};
        });
    }

    public function delete(Milestone $milestone, string $taskAction = 'unlink'): bool
    {
        if ($milestone->is_invoiced) {
            throw ValidationException::withMessages([
                'milestone' => 'Cannot delete a milestone that has already been invoiced.',
            ]);
        }

        return DB::transaction(function () use ($milestone, $taskAction) {
            $project = $milestone->project;

            if ($taskAction === 'delete') {
                $taskService = app(TaskService::class);
                foreach ($milestone->tasks as $task) {
                    $taskService->delete($task);
                }
                foreach ($milestone->taskLists as $taskList) {
                    $taskList->delete();
                }
            } else {
                $milestone->tasks()->update(['milestone_id' => null]);
                $milestone->taskLists()->update(['milestone_id' => null]);
            }

            $this->activity->record(
                $project,
                'milestone.deleted',
                "Milestone '{$milestone->name}' deleted",
                $taskAction === 'delete' ? 'Associated tasks were deleted' : 'Associated tasks were unlinked',
                $milestone,
            );

            return $this->milestones->delete($milestone->id);
        });
    }

    /**
     * Derive a milestone's schedule health, independent of its workflow `status`.
     *
     * Draft/On Hold/Completed/Closed milestones, and any milestone missing a
     * start or due date, are "not applicable" — health only judges active,
     * dated work. Among active/dated milestones: an open dependency on an
     * incomplete task makes it "blocked"; being past due while incomplete
     * makes it "off track"; running materially behind the expected date-based
     * pace makes it "at risk"; otherwise it's "on track".
     *
     * @return array{state: string, reason: ?string}
     */
    public function resolveHealth(Milestone $milestone, ?bool $hasOpenDependencies = null): array
    {
        $inactiveStatuses = [
            Milestone::STATUS_DRAFT,
            Milestone::STATUS_ON_HOLD,
            Milestone::STATUS_COMPLETED,
            Milestone::STATUS_CLOSED,
        ];

        if (in_array($milestone->status, $inactiveStatuses, true)) {
            return ['state' => self::HEALTH_NOT_APPLICABLE, 'reason' => null];
        }

        if (! $milestone->start_date || ! $milestone->due_date) {
            return ['state' => self::HEALTH_NOT_APPLICABLE, 'reason' => null];
        }

        $isBlocked = $hasOpenDependencies ?? $this->dependencies->hasOpenDependenciesForMilestone($milestone->id);

        if ($isBlocked) {
            return ['state' => self::HEALTH_BLOCKED, 'reason' => 'Waiting on an incomplete dependency'];
        }

        $today = Carbon::today();
        $completion = $milestone->completion_percentage ?? 0;

        if ($today->gt($milestone->due_date) && $completion < 100) {
            $daysOverdue = (int) $milestone->due_date->diffInDays($today);

            return [
                'state' => self::HEALTH_OFF_TRACK,
                'reason' => 'Overdue by '.$daysOverdue.' day'.($daysOverdue === 1 ? '' : 's'),
            ];
        }

        $totalSpan = (int) $milestone->start_date->diffInDays($milestone->due_date);

        if ($totalSpan > 0) {
            $elapsed = min(max((int) $milestone->start_date->diffInDays($today, false), 0), $totalSpan);
            $expectedProgress = ($elapsed / $totalSpan) * 100;

            if ($completion < $expectedProgress - self::AT_RISK_PACE_THRESHOLD) {
                $behindBy = (int) round($expectedProgress - $completion);

                return [
                    'state' => self::HEALTH_AT_RISK,
                    'reason' => $behindBy.'% behind expected pace',
                ];
            }
        }

        return ['state' => self::HEALTH_ON_TRACK, 'reason' => null];
    }

    /**
     * Summarize a project's milestones for the KPI strip: status counts plus
     * a task-weighted Overall Progress. Overall Progress is deliberately
     * sum(completed tasks) / sum(total tasks) across milestones, not an
     * average of each milestone's own percentage — an average would let a
     * small, near-finished milestone misrepresent the whole project.
     *
     * Expects $milestones to already carry `tasks_count`/`completed_tasks_count`
     * (see MilestoneRepository::getForProject) — this method runs no queries.
     *
     * @return array{total: int, overdue: int, active: int, completed: int, overall_progress: int}
     */
    public function buildKpiSummary(Collection $milestones): array
    {
        $today = Carbon::today();

        $overdue = $milestones->filter(function (Milestone $milestone) use ($today) {
            return $milestone->due_date
                && $today->gt($milestone->due_date)
                && ! in_array($milestone->status, [Milestone::STATUS_COMPLETED, Milestone::STATUS_CLOSED], true);
        })->count();

        $totalTasks = (int) $milestones->sum('eligible_tasks_count');
        if ($totalTasks === 0 && (int) $milestones->sum('tasks_count') > 0) {
            // fallback if eligible_tasks_count was not eager loaded
            $totalTasks = (int) $milestones->sum('tasks_count');
        }
        $completedTasks = (int) $milestones->sum('completed_tasks_count');

        return [
            'total' => $milestones->count(),
            'overdue' => $overdue,
            'active' => $milestones->where('status', Milestone::STATUS_ACTIVE)->count(),
            'completed' => $milestones->where('status', Milestone::STATUS_COMPLETED)->count(),
            'overall_progress' => $totalTasks > 0 ? (int) round(($completedTasks / $totalTasks) * 100) : 0,
        ];
    }

    /**
     * Recalculate milestone completion percentage based on non-cancelled tasks:
     * eligible = all milestone tasks where status != Cancelled
     * progress = completed eligible / total eligible * 100
     * If there are zero eligible tasks, progress is 0%.
     */
    public function recalculateProgress(int|Milestone|null $milestone): int
    {
        if (! $milestone) {
            return 0;
        }

        $model = is_int($milestone) ? $this->find($milestone) : $milestone;
        if (! $model) {
            return 0;
        }

        $tasks = \App\Domains\Projects\Models\Task::query()
            ->where('milestone_id', $model->id)
            ->get(['id', 'status']);

        $eligibleTasks = $tasks->where('status', '!=', \App\Domains\Projects\Models\Task::STATUS_CANCELLED);
        $totalEligible = $eligibleTasks->count();
        $completedCount = $eligibleTasks->where('status', \App\Domains\Projects\Models\Task::STATUS_COMPLETED)->count();

        $percentage = $totalEligible > 0 ? (int) round(($completedCount / $totalEligible) * 100) : 0;

        if ($percentage === 100 && $totalEligible > 0 && $model->status !== Milestone::STATUS_COMPLETED) {
            $this->milestones->update($model->id, [
                'completion_percentage' => 100,
                'status'                => Milestone::STATUS_COMPLETED,
            ]);
            $model->completion_percentage = 100;
            $model->status = Milestone::STATUS_COMPLETED;

            $project = $model->project ?? Project::find($model->project_id);
            $actor = auth()->user() ?? $project?->manager ?? $project?->owner ?? User::first();
            if ($actor) {
                event(new MilestoneCompleted($model, $actor));
            }
        } elseif ($model->completion_percentage !== $percentage) {
            $this->milestones->update($model->id, [
                'completion_percentage' => $percentage,
            ]);
            $model->completion_percentage = $percentage;
        }

        return $percentage;
    }
}
